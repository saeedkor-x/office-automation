<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Enums\Tickets\TicketStatus;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;

final class TicketEligibility
{
    public const OPEN = [TicketStatus::Submitted->value, TicketStatus::UnderReview->value, TicketStatus::AwaitingContact->value, TicketStatus::Ready->value];

    public static function ensureAvailable(int $owner, int $service, ?int $except = null): void
    {
        $existing = Ticket::whereHas('submission', fn ($q) => $q->where('user_id', $owner)->where('service_id', $service))
            ->whereIn('status', self::OPEN)->when($except, fn ($q) => $q->where('id', '<>', $except))->first();
        if ($existing) {
            throw new TicketConflict('OPEN_TICKET_EXISTS', 'برای این خدمت یک پروندهٔ باز وجود دارد.', ['ticket' => $existing->only('id', 'tracking_code', 'status')]);
        }
    }
}
