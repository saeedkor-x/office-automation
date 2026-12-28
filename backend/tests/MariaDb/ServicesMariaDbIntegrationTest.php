<?php

declare(strict_types=1);

namespace Tests\MariaDb;

use App\Models\Service;
use App\Models\ServiceFormVersion;
use App\Services\ServiceFormManager;
use App\Services\ServiceSubmissionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class ServicesMariaDbIntegrationTest extends MariaDbTestCase
{
    public function test_json_columns_innodb_and_multiple_files_round_trip_on_mariadb(): void
    {
        $database = (string) DB::connection()->getDatabaseName();

        foreach ([
            'services',
            'categories',
            'category_service',
            'service_form_versions',
            'service_form_fields',
            'service_submissions',
            'service_submission_answers',
            'service_submission_files',
        ] as $table) {
            $engine = DB::table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $database)
                ->where('TABLE_NAME', $table)
                ->value('ENGINE');

            $this->assertSame('InnoDB', $engine, "Expected InnoDB for table [{$table}].");
        }

        $user = $this->createTestUser();
        $category = $this->createTestCategory(['title' => 'MariaDB JSON Category']);
        $service = $this->createTestService(
            [$category->id],
            [
                $this->fieldDefinition('full_name', [
                    'validation' => ['min_length' => 2, 'max_length' => 50],
                ]),
                $this->fieldDefinition('interests', [
                    'type' => 'checkbox',
                    'options' => [
                        ['value' => 'books', 'label' => 'Books'],
                        ['value' => 'music', 'label' => 'Music'],
                    ],
                    'validation' => ['min_selections' => 1, 'max_selections' => 2],
                ]),
                $this->fieldDefinition('documents', [
                    'type' => 'file',
                    'validation' => [
                        'allowed_mimes' => ['png'],
                        'min_files' => 1,
                        'max_files' => 2,
                        'max_size_mb' => 1,
                    ],
                ]),
            ],
            ['required_docs' => ['Identification document', 'Proof of address']]
        );

        $version = $service->currentFormVersion()->firstOrFail();
        $fields = $version->fields()->get()->keyBy('key');

        $submission = app(ServiceSubmissionService::class)->submit(
            $user,
            $service,
            $version,
            [
                'full_name' => 'Jane Doe',
                'interests' => ['books', 'music'],
            ],
            [
                'documents' => [
                    $this->fakePng('first.png'),
                    $this->fakePng('second.png'),
                ],
            ],
            'online',
        );
        $this->trackSubmission($submission);

        $this->assertSame(2, $submission->files()->count());
        $this->assertSame(2, DB::table('service_submission_files')->where('submission_id', $submission->id)->count());
        $this->assertSame(1, DB::table('service_submission_files')->where('submission_id', $submission->id)->where('original_name', 'first.png')->count());
        $this->assertSame(1, DB::table('service_submission_files')->where('submission_id', $submission->id)->where('original_name', 'second.png')->count());

        foreach ($submission->files as $file) {
            Storage::disk('local')->assertExists($file->path);
        }

        $this->assertSame(1, (int) DB::selectOne(
            'SELECT JSON_VALID(required_docs) AS valid FROM services WHERE id = ?',
            [$service->id]
        )->valid);
        $this->assertSame(1, (int) DB::selectOne(
            'SELECT JSON_VALID(options) AS valid FROM service_form_fields WHERE id = ?',
            [$fields['interests']->id]
        )->valid);
        $this->assertSame(1, (int) DB::selectOne(
            'SELECT JSON_VALID(validation) AS valid FROM service_form_fields WHERE id = ?',
            [$fields['full_name']->id]
        )->valid);
        $this->assertSame(1, (int) DB::selectOne(
            'SELECT JSON_VALID(value) AS valid FROM service_submission_answers WHERE submission_id = ? AND field_id = ?',
            [$submission->id, $fields['interests']->id]
        )->valid);

        $answer = $submission->answers()->where('field_id', $fields['interests']->id)->firstOrFail();
        $this->assertSame(['books', 'music'], $answer->value);
        $this->assertSame('books', $fields['interests']->fresh()->options[0]['value']);
    }

    public function test_foreign_keys_restrict_version_deletion_and_cascade_user_submission_rows(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        $category = $this->createTestCategory();
        $service = $this->createTestService([$category->id], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('documents', [
                'type' => 'file',
                'validation' => [
                    'allowed_mimes' => ['png'],
                    'min_files' => 1,
                    'max_files' => 1,
                    'max_size_mb' => 1,
                ],
            ]),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();
        $field = $version->fields()->where('key', 'full_name')->firstOrFail();

        $ownerSubmission = app(ServiceSubmissionService::class)->submit(
            $owner,
            $service,
            $version,
            ['full_name' => 'Owner'],
            ['documents' => [$this->fakePng('owner.png')]],
            'online',
        );
        $this->trackSubmission($ownerSubmission);

        $otherSubmission = app(ServiceSubmissionService::class)->submit(
            $other,
            $service,
            $version,
            ['full_name' => 'Other'],
            ['documents' => [$this->fakePng('other.png')]],
            'online',
        );
        $this->trackSubmission($otherSubmission);

        $this->assertDatabaseHas('service_submission_answers', ['submission_id' => $ownerSubmission->id]);
        $this->assertDatabaseHas('service_submission_files', ['submission_id' => $ownerSubmission->id]);

        $versionDeleteBlocked = false;

        try {
            DB::table('service_form_versions')->where('id', $version->id)->delete();
        } catch (QueryException) {
            $versionDeleteBlocked = true;
        }

        $this->assertTrue($versionDeleteBlocked, 'Deleting a form version referenced by a submission must be restricted by FK.');
        $this->assertDatabaseHas('service_form_versions', ['id' => $version->id]);

        $fieldDeleteBlocked = false;

        try {
            DB::table('service_form_fields')->where('id', $field->id)->delete();
        } catch (QueryException) {
            $fieldDeleteBlocked = true;
        }

        $this->assertTrue($fieldDeleteBlocked, 'Deleting a field referenced by a submission answer must be restricted by FK.');
        $this->assertDatabaseHas('service_form_fields', ['id' => $field->id]);

        $serviceDeleteBlocked = false;

        try {
            DB::table('services')->where('id', $service->id)->delete();
        } catch (QueryException) {
            $serviceDeleteBlocked = true;
        }

        $this->assertTrue($serviceDeleteBlocked, 'Deleting a service referenced by a submission must be restricted by FK.');
        $this->assertDatabaseHas('services', ['id' => $service->id]);

        // Direct user deletion exercises the database cascade path used when
        // an account is removed.
        DB::table('users')->where('id', $owner->id)->delete();

        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('service_submissions', ['id' => $ownerSubmission->id]);
        $this->assertDatabaseMissing('service_submission_answers', ['submission_id' => $ownerSubmission->id]);
        $this->assertDatabaseMissing('service_submission_files', ['submission_id' => $ownerSubmission->id]);

        $this->assertDatabaseHas('service_submissions', ['id' => $otherSubmission->id, 'user_id' => $other->id]);
        $this->assertDatabaseHas('service_submission_answers', ['submission_id' => $otherSubmission->id]);
        $this->assertDatabaseHas('service_submission_files', ['submission_id' => $otherSubmission->id]);
    }

    public function test_copy_on_write_form_versioning_preserves_history_on_mariadb(): void
    {
        $user = $this->createTestUser();
        $category = $this->createTestCategory();
        $service = $this->createTestService([$category->id], [
            $this->fieldDefinition('full_name'),
            $this->fieldDefinition('choice', [
                'type' => 'select',
                'options' => [
                    ['value' => 'a', 'label' => 'A'],
                    ['value' => 'b', 'label' => 'B'],
                ],
            ]),
        ]);

        $versionOne = $service->currentFormVersion()->firstOrFail();
        $oldChoice = $versionOne->fields()->where('key', 'choice')->firstOrFail();

        $submission = app(ServiceSubmissionService::class)->submit(
            $user,
            $service,
            $versionOne,
            ['full_name' => 'Jane Doe', 'choice' => 'a'],
            [],
            'online',
        );
        $this->trackSubmission($submission);

        $updatedField = app(ServiceFormManager::class)->updateField(
            $service,
            $oldChoice,
            [
                'label' => 'Updated choice',
                'type' => 'select',
                'is_required' => true,
                'options' => [
                    ['value' => 'c', 'label' => 'C'],
                    ['value' => 'd', 'label' => 'D'],
                ],
                'validation' => null,
            ]
        );
        $this->trackVersion((int) $updatedField->form_version_id);

        $this->assertNotSame($versionOne->id, $updatedField->form_version_id);
        $this->assertSame(2, ServiceFormVersion::query()->where('service_id', $service->id)->count());

        $oldSnapshot = ServiceFormVersion::query()->with('fields')->findOrFail($versionOne->id);
        $oldFieldSnapshot = $oldSnapshot->fields->firstWhere('key', 'choice');
        $this->assertSame('Choice', $oldFieldSnapshot->label);
        $this->assertSame('a', $oldFieldSnapshot->options[0]['value']);

        $submission->refresh();
        $this->assertSame($versionOne->id, $submission->form_version_id);
        $storedAnswer = $submission->answers()->whereHas('field', fn ($query) => $query->where('key', 'choice'))->firstOrFail();
        $this->assertSame('a', $storedAnswer->value);

        $versionTwo = ServiceFormVersion::query()->with('fields')->findOrFail($updatedField->form_version_id);
        $newChoice = $versionTwo->fields->firstWhere('key', 'choice');
        $this->assertSame('Updated choice', $newChoice->label);
        $this->assertSame(['c', 'd'], array_column($newChoice->options, 'value'));
    }

    public function test_concurrent_form_edit_and_submission_serialize_on_the_service_lock(): void
    {
        $user = $this->createTestUser();
        $category = $this->createTestCategory();
        $service = $this->createTestService([$category->id], [
            $this->fieldDefinition('full_name'),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $marker = $this->temporaryMarkerPath();
        $process = null;
        $inTransaction = false;

        try {
            DB::beginTransaction();
            $inTransaction = true;

            // Hold the service lock while the child process starts submitting.
            Service::query()->whereKey($service->getKey())->lockForUpdate()->firstOrFail();

            $process = $this->startWorker([
                'task' => 'submit',
                'service_id' => $service->id,
                'version_id' => $version->id,
                'user_id' => $user->id,
                'answers' => ['full_name' => 'Jane Doe'],
            ], $marker);

            $this->waitForWorkerLockWait($process, $marker);
            $this->assertTrue(
                $process->isRunning(),
                'The submission worker should still be blocked on the locked service row.'
            );

            // This in-place edit becomes visible only when the outer
            // transaction commits. The waiting worker must validate against
            // these exact current fields after acquiring the lock.
            $newField = app(ServiceFormManager::class)->addField($service, [
                'key' => 'concurrent_required',
                'label' => 'Concurrent required',
                'type' => 'text',
                'is_required' => true,
            ]);
            $this->assertSame($version->id, $newField->form_version_id);

            DB::commit();
            $inTransaction = false;

            $process->wait();
            $this->assertSame(
                0,
                $process->getExitCode(),
                'Worker failed: '.$process->getErrorOutput().' '.$process->getOutput()
            );

            $result = $this->decodeWorkerOutput($process);
            $this->assertSame('validation_error', $result['outcome'] ?? null, json_encode($result));
            $this->assertArrayHasKey('answers.concurrent_required', $result['errors'] ?? []);
            $this->assertSame(DB::connection()->getDatabaseName(), $result['database'] ?? null);

            $this->assertSame(
                0,
                DB::table('service_submissions')->where('service_id', $service->id)->count(),
                'The stale submission must not be persisted after revalidation.'
            );
        } finally {
            if ($inTransaction) {
                DB::rollBack();
            }

            if ($process instanceof Process && $process->isRunning()) {
                $process->stop(0);
            }

            if (is_file($marker)) {
                @unlink($marker);
            }
        }
    }

    public function test_concurrent_category_delete_and_service_attachment_return_clean_validation_error(): void
    {
        $firstCategory = $this->createTestCategory(['title' => 'MariaDB First Category']);
        $secondCategory = $this->createTestCategory(['title' => 'MariaDB Second Category']);
        $service = $this->createTestService(
            [$firstCategory->id],
            [$this->fieldDefinition('full_name')],
            ['title' => 'MariaDB Category Race Service']
        );

        $marker = $this->temporaryMarkerPath();
        $process = null;
        $inTransaction = false;

        try {
            DB::beginTransaction();
            $inTransaction = true;

            // Hold the category row lock so the attachment worker waits. Then
            // delete the category before the worker can attach it to the
            // service; the worker must return a validation error, not a raw FK
            // failure.
            DB::table('categories')->where('id', $secondCategory->id)->lockForUpdate()->first();

            $process = $this->startWorker([
                'task' => 'update_service_categories',
                'service_id' => $service->id,
                'category_ids' => [$firstCategory->id, $secondCategory->id],
            ], $marker);

            $this->waitForWorkerLockWait($process, $marker);
            $this->assertTrue(
                $process->isRunning(),
                'The category attachment worker should still be blocked on the locked category row.'
            );

            DB::table('categories')->where('id', $secondCategory->id)->delete();

            DB::commit();
            $inTransaction = false;

            $process->wait();
            $this->assertSame(
                0,
                $process->getExitCode(),
                'Worker failed: '.$process->getErrorOutput().' '.$process->getOutput()
            );

            $result = $this->decodeWorkerOutput($process);
            $this->assertSame('validation_error', $result['outcome'] ?? null, json_encode($result));
            $this->assertArrayHasKey('category_ids', $result['errors'] ?? []);
            $this->assertSame(DB::connection()->getDatabaseName(), $result['database'] ?? null);

            $this->assertDatabaseMissing('categories', ['id' => $secondCategory->id]);
            $this->assertDatabaseHas('services', ['id' => $service->id]);
            $this->assertSame(
                [$firstCategory->id],
                DB::table('category_service')
                    ->where('service_id', $service->id)
                    ->orderBy('category_id')
                    ->pluck('category_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all()
            );
        } finally {
            if ($inTransaction) {
                DB::rollBack();
            }

            if ($process instanceof Process && $process->isRunning()) {
                $process->stop(0);
            }

            if (is_file($marker)) {
                @unlink($marker);
            }
        }
    }

    public function test_concurrent_submissions_for_the_same_user_cannot_both_pass_the_weekly_limit(): void
    {
        config(['service_submissions.weekly_limit' => 1]);

        $user = $this->createTestUser();
        $category = $this->createTestCategory();
        $service = $this->createTestService([$category->id], [
            $this->fieldDefinition('full_name'),
        ]);
        $version = $service->currentFormVersion()->firstOrFail();

        $another = $this->createTestService([$category->id], [$this->fieldDefinition('full_name')]);
        $markerOne = $this->temporaryMarkerPath();
        $markerTwo = $this->temporaryMarkerPath();
        $processOne = null;
        $processTwo = null;
        $inTransaction = false;

        try {
            DB::beginTransaction();
            $inTransaction = true;

            // Hold the user row lock so both child submissions queue on the
            // quota serialization point before either can count this user's
            // current-week submissions.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first();

            $payload = [
                'task' => 'submit',
                'service_id' => $service->id,
                'version_id' => $version->id,
                'user_id' => $user->id,
                'answers' => ['full_name' => 'Jane Doe'],
            ];
            $processOne = $this->startWorker($payload, $markerOne);
            $payload['service_id'] = $another->id;
            $payload['version_id'] = $another->currentFormVersion->id;
            $processTwo = $this->startWorker($payload, $markerTwo);

            $this->waitForWorkerLockWait($processOne, $markerOne);
            $this->waitForWorkerLockWait($processTwo, $markerTwo);
            $this->assertTrue(
                $processOne->isRunning(),
                'The first submission worker should still be blocked on the locked user row.'
            );
            $this->assertTrue(
                $processTwo->isRunning(),
                'The second submission worker should still be blocked on the locked user row.'
            );

            DB::commit();
            $inTransaction = false;

            $processOne->wait();
            $processTwo->wait();

            foreach ([$processOne, $processTwo] as $process) {
                $this->assertSame(
                    0,
                    $process->getExitCode(),
                    'Worker failed: '.$process->getErrorOutput().' '.$process->getOutput()
                );
            }

            $first = $this->decodeWorkerOutput($processOne);
            $second = $this->decodeWorkerOutput($processTwo);
            $outcomes = [$first['outcome'] ?? null, $second['outcome'] ?? null];
            sort($outcomes);

            $this->assertSame(['created', 'quota_exceeded'], $outcomes, json_encode([$first, $second]));
            $rejected = ($first['outcome'] ?? null) === 'quota_exceeded' ? $first : $second;
            $this->assertSame(429, $rejected['status'] ?? null);
            $this->assertSame(1, $rejected['limit'] ?? null);
            $this->assertStringContainsString('weekly limit of 1 service submission', $rejected['message'] ?? '');
            $this->assertSame(DB::connection()->getDatabaseName(), $rejected['database'] ?? null);

            $this->assertSame(
                1,
                DB::table('service_submissions')->where('user_id', $user->id)->count(),
                'Exactly one concurrent submission may consume the single weekly slot.'
            );
        } finally {
            if ($inTransaction) {
                DB::rollBack();
            }

            foreach ([$processOne, $processTwo] as $process) {
                if ($process instanceof Process && $process->isRunning()) {
                    $process->stop(0);
                }
            }

            foreach ([$markerOne, $markerTwo] as $marker) {
                if (is_file($marker)) {
                    @unlink($marker);
                }
            }
        }
    }

    private function temporaryMarkerPath(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'services_maria_'.bin2hex(random_bytes(8));
    }
}
