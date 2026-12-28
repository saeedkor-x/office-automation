<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Tickets\TicketConflict;
use App\Jobs\DeletePrivateFiles;
use App\Models\Ticket;
use App\Models\TicketCorrectionRound;
use App\Models\TicketCorrectionValue;
use App\Models\TicketFile;
use App\Models\User;
use App\Queries\Tickets\UnpaidTickets;
use App\Services\Tickets\TicketEligibility;
use App\Services\Tickets\WaitingRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class UserAccountDeleter
{
    public function delete(User $user): void
    {
        try {
            DB::transaction(function () use ($user) {
                $owner = User::lockForUpdate()->findOrFail($user->id);
                $blocking = UnpaidTickets::references($owner->tickets());
                if ($blocking) {
                    throw new TicketConflict('UNPAID_TICKETS_EXIST', 'برای حذف حساب ابتدا پرونده‌های تسویه‌نشده را بررسی کنید.', ['count' => count($blocking), 'tickets' => $blocking]);
                }
                $paths = [];
                $originalFiles = DB::table('service_submission_files')->whereIn('submission_id', $owner->serviceSubmissions()->select('id'))->get(['disk', 'path']);
                foreach ($originalFiles as $file) {
                    $paths[$file->disk][] = $file->path;
                }
                foreach ($owner->tickets()->orderBy('tickets.id')->lockForUpdate()->get() as $ticket) {
                    $this->removeCase($ticket, $paths);
                }
                DB::table(config('session.table', 'sessions'))->where('user_id', $owner->id)->delete();
                $owner->delete();
                DB::afterCommit(function () use ($paths, $owner) {
                    foreach ($paths as $disk => $files) {
                        DeletePrivateFiles::attempt(array_values(array_unique($files)), $owner->id, $disk);
                    }
                });
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? 0) === 1451 || str_contains($e->getMessage(), 'FOREIGN KEY constraint failed')) {
                throw new TicketConflict('ACCOUNT_REFERENCE_EXISTS', 'یک سابقهٔ وابسته مانع حذف حساب است.');
            }
            throw $e;
        }
    }

    private function removeCase(Ticket $ticket, array &$paths): void
    {
        // Even model deletion hooks see a terminal case. All history and rows
        // below belong to the same hard deletion and are restored on failure.
        if (in_array($ticket->status, TicketEligibility::OPEN, true)) {
            $ticket->status = 'cancelled';
            $ticket->closed_at = now('UTC');
            WaitingRules::update($ticket, null);
            foreach ($ticket->corrections()->whereNull('ended_at')->orderBy('id')->get() as $request) {
                $request->finish();
            }
        }
        $requests = $ticket->corrections()->select('id');
        $rounds = TicketCorrectionRound::whereIn('request_id', $requests);
        $values = TicketCorrectionValue::whereIn('round_id', (clone $rounds)->select('id'));
        $files = TicketFile::whereIn('message_id', $ticket->messages()->select('id'))->orWhereIn('result_id', $ticket->results()->select('id'))->orWhereIn('correction_value_id', (clone $values)->select('id'));
        foreach ((clone $files)->get(['disk', 'path']) as $file) {
            $paths[$file->disk][] = $file->path;
        }
        $files->delete();
        $values->delete();
        $rounds->delete();
        $ticket->messages()->whereNotNull('reply_to_id')->delete();
        $ticket->delete();
    }
}
