<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\Tickets\Lifecycle\CreateTicketAction;
use App\Exceptions\Tickets\TicketConflict;
use App\Jobs\DeletePrivateFiles;
use App\Models\Service;
use App\Models\ServiceFormVersion;
use App\Models\ServiceSubmission;
use App\Models\User;
use App\Queries\Tickets\SubmissionReplay;
use App\Services\Tickets\DeliveryOptions;
use App\Services\Tickets\RequestFingerprint;
use App\Services\Tickets\TicketEligibility;
use App\Services\Tickets\WeeklyQuota;
use App\Support\ServiceSubmissionValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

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
        string $deliveryMethod,
        ?string $clientKey = null,
        array $rawFiles = [],
    ): ServiceSubmission {
        $storedPaths = [];
        $metadata = $clientKey === null ? [] : [
            'key_hash' => hash('sha256', $clientKey),
            'fingerprint' => RequestFingerprint::make([
                $version->id, $deliveryMethod, $answers, RequestFingerprint::fileGroups($files), $rawFiles,
            ]),
        ];

        $submission = DB::transaction(function () use (
            $user,
            $service,
            $version,
            $answers,
            $files,
            $deliveryMethod, $metadata, $rawFiles, &$storedPaths,
        ): ServiceSubmission {
            DB::afterRollBack(function () use (&$storedPaths) {
                DeletePrivateFiles::attempt($storedPaths);
                $storedPaths = [];
            });
            // Serialize submission creation per user. This lock is always
            // acquired before the service/version/field/category locks so
            // concurrent requests for one user cannot both pass the count.
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedUser->isActive() && ! $lockedUser->isAdmin(), 403);
            if ($metadata !== []) {
                $event = app(SubmissionReplay::class)->find($user->id, $service->id, $metadata['key_hash']);
                if ($event) {
                    if ($event->details['fingerprint'] !== $metadata['fingerprint']) {
                        throw new TicketConflict('IDEMPOTENCY_CONFLICT', 'کلید قبلاً با ورودی دیگری ثبت شده است.');
                    }

                    return $event->ticket->submission;
                }
            }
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
                $rawFiles,
                $files,
                $resubmittedValidator
            );

            if ($resubmittedValidator->errors()->isNotEmpty()) {
                throw ValidationException::withMessages(
                    $resubmittedValidator->errors()->toArray()
                );
            }

            app(DeliveryOptions::class)->requireEnabled($service->id, $deliveryMethod);
            TicketEligibility::ensureAvailable($user->id, $service->id);
            $quota = app(WeeklyQuota::class);
            if (! $quota->available($user->id)) {
                $quota->exhausted();
            }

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
                        $directory = self::FILE_DIRECTORY.'/'.$lockedService->id;
                        $name = (string) Str::uuid().'.'.$file->extension();
                        $path = $directory.'/'.$name;
                        $storedPaths[] = $path;
                        if ($file->storeAs($directory, $name, self::FILE_DISK) !== $path) {
                            throw new RuntimeException('Unable to store the submitted file.');
                        }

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
                    'value' => $this->submissionValidator->normalizeAnswerValue($field, $answers[$field->key]),
                ]);
            }

            app(CreateTicketAction::class)->execute($submission, $lockedUser, $deliveryMethod, $metadata);

            return $submission;
        });

        return $submission->load([
            'service',
            'user',
            'formVersion.fields',
            'answers.field',
            'files.field', 'ticket',
        ]);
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
}
