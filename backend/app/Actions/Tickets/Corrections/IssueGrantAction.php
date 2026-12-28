<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketCorrectionGrant;
use App\Models\User;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\WeeklyQuota;

final class IssueGrantAction
{
    public function execute(Ticket $ticket, User $actor, int $id): TicketCorrectionGrant
    {
        $request = $ticket->corrections()->lockForUpdate()->findOrFail($id);
        if ($request->ended_at || $request->due_at->lte(now('UTC'))) {
            throw new TicketConflict('CORRECTION_ENDED_OR_OVERDUE');
        }
        if (app(WeeklyQuota::class)->available($ticket->submission->user_id)) {
            throw new TicketConflict('ORDINARY_QUOTA_AVAILABLE', 'سهمیهٔ عادی هنوز باقی است.');
        }
        $grant = new TicketCorrectionGrant;
        $grant->granted_by = $actor->id;
        $request->grants()->save($grant);
        TicketHistory::record($ticket, $actor, EventKind::GrantIssued, ['grant_id' => $grant->id]);

        return $grant;
    }
}
