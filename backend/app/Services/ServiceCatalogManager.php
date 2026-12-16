<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Service;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $newImagePath = $image?->store(self::IMAGE_DIRECTORY, self::IMAGE_DISK);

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

                $service->categories()->sync($data['category_ids']);
                $this->forms->createInitialVersion($service, $fields);

                return $service;
            });
        } catch (Throwable $exception) {
            if ($newImagePath !== null) {
                Storage::disk(self::IMAGE_DISK)->delete($newImagePath);
            }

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
        $newImagePath = $image?->store(self::IMAGE_DIRECTORY, self::IMAGE_DISK);
        $removeImage = (bool) ($data['remove_image'] ?? false);

        try {
            DB::transaction(function () use ($service, $data, $newImagePath, $removeImage): void {
                $updates = Arr::only($data, ['title', 'description', 'conditions', 'price', 'required_docs']);

                if ($newImagePath !== null) {
                    $updates['image_path'] = $newImagePath;
                } elseif ($removeImage) {
                    $updates['image_path'] = null;
                }

                if ($updates !== []) {
                    $service->update($updates);
                }

                if (array_key_exists('category_ids', $data)) {
                    $service->categories()->sync($data['category_ids']);
                }
            });
        } catch (Throwable $exception) {
            if ($newImagePath !== null) {
                Storage::disk(self::IMAGE_DISK)->delete($newImagePath);
            }

            throw $exception;
        }

        // Only remove the old file after the database change has committed.
        if ($oldImagePath !== null && $oldImagePath !== $service->fresh()->image_path) {
            Storage::disk(self::IMAGE_DISK)->delete($oldImagePath);
        }

        return $service->fresh()->load(['categories', 'currentFormVersion.fields']);
    }
}
