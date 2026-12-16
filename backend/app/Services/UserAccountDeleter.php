<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class UserAccountDeleter
{
    public function delete(User $user): void
    {
        $user->loadMissing(['tickets.attachments', 'serviceSubmissions.files']);

        /** @var array<string, list<string>> $filesByDisk */
        $filesByDisk = [];

        foreach ($user->tickets as $ticket) {
            if ($ticket->result_file_path) {
                $filesByDisk['public'][] = $ticket->result_file_path;
            }

            foreach ($ticket->attachments as $attachment) {
                $filesByDisk['public'][] = $attachment->file_path;
            }
        }

        // Service submissions may contain sensitive personal documents. They
        // live on the private "local" disk and are removed after the database
        // transaction commits.
        foreach ($user->serviceSubmissions as $submission) {
            foreach ($submission->files as $file) {
                $filesByDisk[$file->disk][] = $file->path;
            }
        }

        DB::transaction(function () use ($user): void {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();

            // Deleting the user cascades to service_submissions (cascadeOnDelete),
            // then to submission answers and file metadata. Ticket cascades are
            // existing behaviour and remain unchanged.
            $user->delete();
        });

        // File storage is not part of the database transaction. Files are only
        // deleted after a successful commit, so a failed database deletion
        // cannot leave rows pointing at missing files. If a filesystem delete
        // fails after commit, the database rows are already gone and the
        // failure is logged for later cleanup.
        foreach ($filesByDisk as $disk => $paths) {
            $paths = array_values(array_unique(array_filter($paths)));

            if ($paths === []) {
                continue;
            }

            try {
                $deleted = Storage::disk($disk)->delete($paths);
            } catch (\Throwable $exception) {
                // The database rows are already gone. Do not fail the account
                // deletion response because of a filesystem problem; keep the
                // details in the log so an operator can clean up leftovers.
                report($exception);

                continue;
            }

            if (! $deleted) {
                Log::warning('Some files belonging to a deleted user could not be removed.', [
                    'user_id' => $user->getKey(),
                    'disk' => $disk,
                    'file_count' => count($paths),
                ]);
            }
        }
    }
}
