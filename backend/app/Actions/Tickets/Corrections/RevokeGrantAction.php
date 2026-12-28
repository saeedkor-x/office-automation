<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketHistory;

final class RevokeGrantAction
{
    public function execute(Ticket $ticket, User $actor, int $requestId, int $grantId): void
    {
        $grant = $ticket->corrections()->findOrFail($requestId)->grants()->lockForUpdate()->findOrFail($grantId);
        if ($grant->revoked_at || $grant->round()->exists()) {
            throw new TicketConflict('GRANT_UNAVAILABLE');
        }
        $grant->revoked_at = now('UTC');
        $grant->save();
        TicketHistory::record($ticket, $actor, EventKind::GrantRevoked, ['grant_id' => $grantId]);
    }
}
