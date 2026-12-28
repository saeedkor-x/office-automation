<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Enums\Tickets\EventKind;
use App\Enums\Tickets\Visibility;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\User;

final class TicketHistory
{
    public static function record(Ticket $ticket, User $actor, EventKind $kind, array $details = [], ?string $from = null, ?string $to = null, ?string $reason = null, bool $public = false): TicketEvent
    {
        $event = new TicketEvent;
        $event->forceFill(['actor_id' => $actor->id, 'kind' => $kind->value, 'visibility' => $public ? Visibility::Public->value : Visibility::Internal->value,
            'details' => $details ?: null, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'created_at' => now('UTC')]);
        $ticket->events()->save($event);

        return $event;
    }
}
