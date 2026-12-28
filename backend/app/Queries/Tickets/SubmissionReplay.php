<?php

declare(strict_types=1);

namespace App\Queries\Tickets;

use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Services\Tickets\TrackingCode;

final class SubmissionReplay
{
    public function find(int $owner, int $service, string $keyHash): ?TicketEvent
    {
        $codes = app(TrackingCode::class)->keyedCandidates($owner, $service, $keyHash, true);
        $ids = Ticket::whereIn('tracking_code', $codes)
            ->whereHas('submission', fn ($s) => $s->where('user_id', $owner)->where('service_id', $service))
            ->pluck('id');

        return TicketEvent::whereIn('ticket_id', $ids)->where('kind', 'created')->where('details->key_hash', $keyHash)->first();
    }
}
