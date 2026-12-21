<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ServiceFieldType;
use App\Exceptions\ServiceSubmissionWeeklyLimitException;
use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Models\ServiceSubmission;
use App\Models\User;
use App\Support\ServiceSubmissionValidator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Persists a validated submission and its private files.
 *
 * Answers and files are validated once in StoreServiceSubmissionRequest for an
 * early 422 response and again inside the transaction against the service's
 * locked current form fields. An admin edit that lands between HTTP validation
 * and this transaction therefore cannot persist a submission against stale or
 * incomplete field definitions.
 */
final class ServiceSubmissionService
{
    private const FILE_DISK = 'local';

    private const FILE_DIRECTORY = 'service-submissions';

    public function __construct(
        private readonly ServiceSubmissionValidator $submissionValidator,
    ) {}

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
                // Serialize submission creation per user. This lock is always
                // acquired before the service/version/field/category locks so
                // concurrent requests for one user cannot both pass the count.
                $lockedUser = User::query()
                    ->whereKey($user->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedService = Service::query()
                    ->whereKey($service->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedService->is_active || $lockedService->trashed()) {
                    abort(404);
                }

                // Lock the current version and its fields in the same
                // service-first order used by ServiceFormManager. Locking
                // reads also guarantee we see the latest committed definitions
                // after waiting for a concurrent form edit.
                $currentVersion = ServiceFormVersion::query()
                    ->where('service_id', $lockedService->getKey())
                    ->orderByDesc('version_number')
                    ->lockForUpdate()
                    ->first();

                $lockedFields = $currentVersion === null
                    ? collect()
                    : $currentVersion->fields()->lockForUpdate()->get();

                if (! $this->lockedActiveCategoryExists($lockedService)) {
                    abort(404);
                }

                if ($currentVersion === null || $currentVersion->id !== $version->id) {
                    throw ValidationException::withMessages([
                        'form_version_id' => 'The form has changed. Reload the form and submit again.',
                    ]);
                }

                $resubmittedValidator = ValidatorFacade::make([], []);
                $validatedFiles = $this->submissionValidator->validate(
                    $lockedFields,
                    $answers,
                    [],
                    $files,
                    $resubmittedValidator
                );

                if ($resubmittedValidator->errors()->isNotEmpty()) {
                    throw ValidationException::withMessages(
                        $resubmittedValidator->errors()->toArray()
                    );
                }

                $this->ensureWeeklyQuotaAvailable($lockedUser);

                $submission = ServiceSubmission::create([
                    'service_id' => $lockedService->id,
                    'user_id' => $user->id,
                    'form_version_id' => $currentVersion->id,
                ]);

                foreach ($lockedFields as $field) {
                    if ($field->type->isFile()) {
                        $fieldFiles = $validatedFiles[$field->key] ?? [];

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
            $this->deleteStoredFiles($storedPaths);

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

    /**
     * The caller must already hold the user's row lock and be inside the
     * submission transaction. Counting against the table directly also keeps
     * hidden/soft-deleted rows in the quota if the model gains soft deletes.
     */
    private function ensureWeeklyQuotaAvailable(User $lockedUser): void
    {
        $limit = max(
            1,
            (int) config('service_submissions.weekly_limit', 30)
        );
        $timezone = (string) config('app.timezone', 'UTC');
        $weekStart = CarbonImmutable::now($timezone)
            ->startOfWeek(CarbonInterface::MONDAY)
            ->startOfDay();
        $weekEnd = $weekStart->addWeek();

        $currentWeekCount = DB::table('service_submissions')
            ->where('user_id', $lockedUser->getKey())
            ->where('created_at', '>=', $weekStart->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $weekEnd->format('Y-m-d H:i:s'))
            ->count();

        if ($currentWeekCount >= $limit) {
            throw new ServiceSubmissionWeeklyLimitException($limit);
        }
    }

    private function normalizeAnswerValue(ServiceFormField $field, mixed $value): mixed
    {
        if ($field->type === ServiceFieldType::Number) {
            if (is_int($value) || is_float($value)) {
                return $value;
            }

            if (is_string($value) && is_numeric($value)) {
                return $value + 0;
            }

            return $value;
        }

        if ($field->type->isMultiValued()) {
            return array_values(array_map(fn (mixed $item): mixed => $item, (array) $value));
        }

        return $value;
    }

    /**
     * Lock the service's category rows so deactivation/status changes cannot
     * commit between this check and the submission insert.
     */
    private function lockedActiveCategoryExists(Service $service): bool
    {
        $categories = DB::table('category_service')
            ->join('categories', 'categories.id', '=', 'category_service.category_id')
            ->where('category_service.service_id', $service->getKey())
            ->orderBy('categories.id')
            ->lockForUpdate()
            ->get(['categories.id', 'categories.is_active']);

        return $categories->contains(fn (object $category): bool => (bool) $category->is_active);
    }

    /**
     * @param  list<string>  $storedPaths
     */
    private function deleteStoredFiles(array $storedPaths): void
    {
        if ($storedPaths === []) {
            return;
        }

        try {
            $deleted = Storage::disk(self::FILE_DISK)->delete($storedPaths);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        if (! $deleted) {
            Log::warning('Unable to delete stored submission files after a failed submission.', [
                'disk' => self::FILE_DISK,
                'file_count' => count($storedPaths),
            ]);
        }
    }
}
