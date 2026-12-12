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
        $user->loadMissing(['tickets.attachments']);

        $filePaths = [];

        foreach ($user->tickets as $ticket) {
            if ($ticket->result_file_path) {
                $filePaths[] = $ticket->result_file_path;
            }

            foreach ($ticket->attachments as $attachment) {
                $filePaths[] = $attachment->file_path;
            }
        }

        DB::transaction(function () use ($user): void {
            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();

            // Existing foreign keys cascade tickets and ticket_attachments.
            $user->delete();
        });

        $filePaths = array_values(array_unique(array_filter($filePaths)));

        if ($filePaths === []) {
            return;
        }

        if (! Storage::disk('public')->delete($filePaths)) {
            Log::warning('Some files belonging to a deleted user could not be removed.', [
                'user_id' => $user->getKey(),
                'file_count' => count($filePaths),
            ]);
        }
    }
}
