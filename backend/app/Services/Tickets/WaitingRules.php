<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Models\Ticket;
use App\Models\TicketCorrectionItem;

final class WaitingRules
{
    public static function update(Ticket $ticket, ?string $next): void
    {
        if ($next !== null && TicketCorrectionItem::whereHas('request', fn ($q) => $q->where('ticket_id', $ticket->id)->whereNull('ended_at'))->where('state', 'pending_review')->exists()) {
            $next = 'admin';
        }
        if ($next === 'customer' && $ticket->status !== 'ready' && $ticket->messages()->latest('id')->value('reply_to_id') !== null) {
            $next = 'admin';
        }
        if ($ticket->waiting_for !== $next) {
            $ticket->waiting_for = $next;
            $ticket->waiting_since = $next === null ? null : now('UTC');
        }
        $ticket->save();
    }
}
