<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketCorrectionRequest;
use App\Models\User;
use App\Services\Tickets\TicketHistory;
use Carbon\CarbonImmutable;

final class ChangeDeadlineAction
{
    public function execute(Ticket $ticket, User $actor, int $id, CarbonImmutable $deadline): TicketCorrectionRequest
    {
        $request = $ticket->corrections()->lockForUpdate()->findOrFail($id);
        if ($request->ended_at) {
            throw new TicketConflict('CORRECTION_ENDED');
        }
        if ($deadline->lte(now('UTC'))) {
            throw new TicketConflict('DEADLINE_PASSED');
        }
        $previous = $request->due_at;
        $request->due_at = $deadline->utc();
        $request->save();
        TicketHistory::record($ticket, $actor, EventKind::DeadlineChanged, [
            'request_id' => $id, 'old' => $previous->toIso8601String(), 'new' => $request->due_at->toIso8601String(),
        ]);

        return $request;
    }
}
