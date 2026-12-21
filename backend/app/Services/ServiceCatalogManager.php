<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Models\Service;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Coordinates the multi-step catalog writes: service row + categories +
 * initial form. Keeping this out of the controller makes the transaction and
 * image-cleanup rules easy to test and reuse.
 */
final class ServiceCatalogManager
{
    private const IMAGE_DISK = 'public';

    private const IMAGE_DIRECTORY = 'services/images';

    public function __construct(
        private readonly ServiceFormManager $forms,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $fields
     */
    public function create(array $data, array $fields, ?UploadedFile $image): Service
    {
        $newImagePath = $this->storeImage($image);

        try {
            $service = DB::transaction(function () use ($data, $fields, $newImagePath): Service {
                $service = Service::create([
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'conditions' => $data['conditions'] ?? null,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'price' => (int) ($data['price'] ?? 0),
                    'required_docs' => $data['required_docs'] ?? null,
                    'image_path' => $newImagePath,
                ]);

                $this->syncCategories($service, $data['category_ids']);
                $this->forms->createInitialVersion($service, $fields);

                return $service;
            });
        } catch (Throwable $exception) {
            $this->deleteImage($newImagePath);

            throw $exception;
        }

        return $service->load(['categories', 'currentFormVersion.fields']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Service $service, array $data, ?UploadedFile $image): Service
    {
        $oldImagePath = $service->image_path;
        $newImagePath = $this->storeImage($image);
        $removeImage = (bool) ($data['remove_image'] ?? false);

        try {
            DB::transaction(function () use ($service, $data, $newImagePath, $removeImage): void {
                // Match the service-first locking order used by form edits and
                // submissions so category assignment and deletion serialize.
                $lockedService = Service::query()
                    ->whereKey($service->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $updates = Arr::only($data, ['title', 'description', 'conditions', 'price', 'required_docs']);

                if (array_key_exists('is_active', $data)) {
                    $updates['is_active'] = (bool) $data['is_active'];
                }

                if ($newImagePath !== null) {
                    $updates['image_path'] = $newImagePath;
                } elseif ($removeImage) {
                    $updates['image_path'] = null;
                }

                if ($updates !== []) {
                    $lockedService->update($updates);
                }

                if (array_key_exists('category_ids', $data)) {
                    $this->syncCategories($lockedService, $data['category_ids']);
                }
            });
        } catch (Throwable $exception) {
            $this->deleteImage($newImagePath);

            throw $exception;
        }

        // Only remove the old file after the database change has committed.
        if ($oldImagePath !== null && $oldImagePath !== $service->fresh()->image_path) {
            $this->deleteImage($oldImagePath);
        }

        return $service->fresh()->load(['categories', 'currentFormVersion.fields']);
    }

    /**
     * Lock the selected categories before syncing so a concurrent category
     * deletion cannot make the pivot insert fail with a raw foreign-key error.
     * Category rows are locked in ascending id order to match submission reads.
     *
     * @param  array<int, int|string>  $categoryIds
     */
    private function syncCategories(Service $service, array $categoryIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $categoryIds)));

        $existingIds = Category::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if (count($existingIds) !== count($ids)) {
            throw ValidationException::withMessages([
                'category_ids' => 'One or more selected categories no longer exist.',
            ]);
        }

        $service->categories()->sync($ids);
    }

    private function storeImage(?UploadedFile $image): ?string
    {
        if ($image === null) {
            return null;
        }

        $path = $image->store(self::IMAGE_DIRECTORY, self::IMAGE_DISK);

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Unable to store the service image.');
        }

        return $path;
    }

    private function deleteImage(?string $path): bool
    {
        if ($path === null || $path === '') {
            return true;
        }

        try {
            $deleted = Storage::disk(self::IMAGE_DISK)->delete($path);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        if (! $deleted) {
            Log::warning('Unable to delete a service image from storage.', [
                'disk' => self::IMAGE_DISK,
                'path' => $path,
            ]);
        }

        return (bool) $deleted;
    }
}
