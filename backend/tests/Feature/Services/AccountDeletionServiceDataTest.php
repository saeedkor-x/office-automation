<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\ServiceFormVersion;
use App\Models\ServiceSubmission;
use App\Models\ServiceSubmissionAnswer;
use App\Models\ServiceSubmissionFile;
use App\Models\User;
use App\Services\UserAccountDeleter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Feature\ApiTestCase;

class AccountDeletionServiceDataTest extends ApiTestCase
{
    public function test_deleting_a_user_via_profile_removes_only_their_submissions_and_files(): void
    {
        Storage::fake('local');

        $owner = $this->createUser(['password' => 'password123']);
        $other = $this->createUser();
        $service = $this->submissionService();

        $ownerSubmission = $this->submitFile($owner, $service, 'owner-id.png');
        $otherSubmission = $this->submitFile($other, $service, 'other-id.png');

        $ownerFile = ServiceSubmissionFile::query()->where('submission_id', $ownerSubmission->id)->firstOrFail();
        $otherFile = ServiceSubmissionFile::query()->where('submission_id', $otherSubmission->id)->firstOrFail();

        Storage::disk('local')->assertExists($ownerFile->path);
        Storage::disk('local')->assertExists($otherFile->path);

        $this->assertDatabaseHas('service_submission_answers', ['submission_id' => $ownerSubmission->id]);
        $this->assertDatabaseHas('service_submission_answers', ['submission_id' => $otherSubmission->id]);

        $this->actingAs($owner)
            ->deleteJson('/api/profile', ['current_password' => 'password123'])
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('service_submissions', ['id' => $ownerSubmission->id]);
        $this->assertDatabaseMissing('service_submission_files', ['id' => $ownerFile->id]);
        $this->assertDatabaseMissing('service_submission_answers', ['submission_id' => $ownerSubmission->id]);
        $this->assertSame(0, ServiceSubmissionAnswer::query()->where('submission_id', $ownerSubmission->id)->count());
        Storage::disk('local')->assertMissing($ownerFile->path);

        // The other user's data, the service, and its form version remain intact.
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('service_submissions', ['id' => $otherSubmission->id, 'user_id' => $other->id]);
        $this->assertDatabaseHas('service_submission_files', ['id' => $otherFile->id]);
        $this->assertDatabaseHas('service_submission_answers', ['submission_id' => $otherSubmission->id]);
        Storage::disk('local')->assertExists($otherFile->path);
        $this->assertDatabaseHas('services', ['id' => $service->id]);
        $this->assertSame(1, ServiceFormVersion::query()->where('service_id', $service->id)->count());

        // No submission was orphaned with a null user_id.
        $this->assertSame(0, ServiceSubmission::query()->whereNull('user_id')->count());
    }

    public function test_admin_deleting_a_user_removes_their_submissions_and_files(): void
    {
        Storage::fake('local');

        $admin = $this->createAdmin();
        $target = $this->createUser();
        $other = $this->createUser();
        $service = $this->submissionService();

        $targetSubmission = $this->submitFile($target, $service, 'target-id.png');
        $otherSubmission = $this->submitFile($other, $service, 'other-id.png');

        $targetFile = ServiceSubmissionFile::query()->where('submission_id', $targetSubmission->id)->firstOrFail();
        $otherFile = ServiceSubmissionFile::query()->where('submission_id', $otherSubmission->id)->firstOrFail();

        $this->actingAs($admin)
            ->deleteJson('/api/admin/users/'.$target->id)
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseMissing('service_submissions', ['id' => $targetSubmission->id]);
        $this->assertDatabaseMissing('service_submission_files', ['id' => $targetFile->id]);
        $this->assertDatabaseMissing('service_submission_answers', ['submission_id' => $targetSubmission->id]);
        Storage::disk('local')->assertMissing($targetFile->path);

        $this->assertDatabaseHas('service_submissions', ['id' => $otherSubmission->id, 'user_id' => $other->id]);
        $this->assertDatabaseHas('service_submission_files', ['id' => $otherFile->id]);
        Storage::disk('local')->assertExists($otherFile->path);
    }

    public function test_account_deletion_succeeds_and_logs_when_a_file_cannot_be_removed_after_commit(): void
    {
        $fakeDisk = Storage::fake('local');
        $target = $this->createUser();
        $service = $this->submissionService();
        $submission = $this->submitFile($target, $service, 'target-id.png');
        $file = ServiceSubmissionFile::query()->where('submission_id', $submission->id)->firstOrFail();

        $fakeDisk->assertExists($file->path);

        $failingDisk = Mockery::mock(Filesystem::class);
        $failingDisk->shouldReceive('delete')->once()->andReturn(false);
        Storage::set('local', $failingDisk);
        Log::spy();

        app(UserAccountDeleter::class)->delete($target);

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseMissing('service_submissions', ['id' => $submission->id]);
        $this->assertDatabaseMissing('service_submission_files', ['id' => $file->id]);
        $this->assertDatabaseHas('services', ['id' => $service->id]);

        $pending = DB::table('jobs')->where('queue', 'ticket-file-cleanup')->sole();
        $command = json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'];
        $this->assertStringNotContainsString(basename($file->path), $pending->payload);
        Storage::set('local', $fakeDisk);
        unserialize(decrypt($command))->handle();
        $fakeDisk->assertMissing($file->path);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Some files belonging to a deleted user could not be removed.'
                && $context['user_id'] === $target->id
                && $context['disk'] === 'local'
                && $context['file_count'] === 1);
    }

    private function submissionService()
    {
        return $this->createServiceWithForm([], [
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
    }

    private function submitFile(User $user, $service, string $fileName): ServiceSubmission
    {
        $version = $service->currentFormVersion()->firstOrFail();

        $response = $this->actingAs($user)
            ->post('/api/services/'.$service->id.'/submissions', [
                'delivery_method' => 'online',
                'form_version_id' => $version->id,
                'files' => [
                    'documents' => [$this->fakePng($fileName)],
                ],
            ])
            ->assertCreated();

        $submission = ServiceSubmission::query()->findOrFail($response->json('id'));
        $submission->ticket()->update(['is_paid' => true]);

        return $submission;
    }
}
