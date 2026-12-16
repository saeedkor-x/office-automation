<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Models\ServiceSubmission;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Persists a validated submission and its private files.
 *
 * Validation of answer values happens in StoreServiceSubmissionRequest. This
 * service still re-checks the current form version inside the transaction so a
 * form edit racing with submission cannot attach answers to the wrong version.
 */
final class ServiceSubmissionService
{
    private const FILE_DISK = 'local';

    private const FILE_DIRECTORY = 'service-submissions';

    /**
     * @param  array<string, mixed>  $answers
     * @param  array<string, list<UploadedFile>>  $files
     */
    public function submit(
        User $user,
        Service $service,
        ServiceFormVersion $version,
        array $answers,
        array $files,
    ): ServiceSubmission {
        $storedPaths = [];

        try {
            $submission = DB::transaction(function () use (
                $user,
                $service,
                $version,
                $answers,
                $files,
                &$storedPaths,
            ): ServiceSubmission {
                $lockedService = Service::query()
                    ->whereKey($service->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedService->is_active || $lockedService->trashed() || ! $lockedService->hasActiveCategory()) {
                    abort(404);
                }

                $currentVersionId = $lockedService->currentFormVersion()->value('id');

                if ($currentVersionId !== $version->id) {
                    throw ValidationException::withMessages([
                        'form_version_id' => 'The form has changed. Reload the form and submit again.',
                    ]);
                }

                $submission = ServiceSubmission::create([
                    'service_id' => $lockedService->id,
                    'user_id' => $user->id,
                    'form_version_id' => $version->id,
                ]);

                foreach ($version->fields()->get() as $field) {
                    if ($field->type->isFile()) {
                        $fieldFiles = array_values(array_filter(
                            (array) ($files[$field->key] ?? []),
                            fn (mixed $file): bool => $file instanceof UploadedFile
                        ));

                        if ($fieldFiles === []) {
                            continue;
                        }

                        $submission->answers()->create([
                            'field_id' => $field->id,
                            'value' => null,
                        ]);

                        foreach ($fieldFiles as $file) {
                            $path = $file->store(
                                self::FILE_DIRECTORY.'/'.$lockedService->id,
                                self::FILE_DISK
                            );

                            if ($path === false) {
                                throw new RuntimeException('Unable to store the submitted file.');
                            }

                            $storedPaths[] = $path;

                            $submission->files()->create([
                                'field_id' => $field->id,
                                'disk' => self::FILE_DISK,
                                'path' => $path,
                                'original_name' => basename($file->getClientOriginalName()),
                                'mime_type' => $file->getMimeType(),
                                'size_bytes' => $file->getSize(),
                            ]);
                        }

                        continue;
                    }

                    if (! array_key_exists($field->key, $answers)) {
                        continue;
                    }

                    $submission->answers()->create([
                        'field_id' => $field->id,
                        'value' => $this->normalizeAnswerValue($field, $answers[$field->key]),
                    ]);
                }

                return $submission;
            });
        } catch (Throwable $exception) {
            // File storage is not part of the database transaction.
            if ($storedPaths !== []) {
                Storage::disk(self::FILE_DISK)->delete($storedPaths);
            }

            throw $exception;
        }

        return $submission->load([
            'service',
            'user',
            'formVersion.fields',
            'answers.field',
            'files.field',
        ]);
    }

    private function normalizeAnswerValue(ServiceFormField $field, mixed $value): mixed
    {
        if ($field->type->isMultiValued()) {
            return array_values(array_map(fn (mixed $item): mixed => $item, (array) $value));
        }

        return $value;
    }
}
