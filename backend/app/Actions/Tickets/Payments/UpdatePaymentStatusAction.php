<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Payments;

use App\Enums\Tickets\EventKind;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketHistory;

final class UpdatePaymentStatusAction
{
    public function execute(Ticket $ticket, User $actor, bool $paid): void
    {
        if ($ticket->is_paid === $paid) {
            return;
        }
        $ticket->is_paid = $paid;
        $ticket->save();
        TicketHistory::record($ticket, $actor, EventKind::PaymentUpdated, ['is_paid' => $paid]);
    }
}
