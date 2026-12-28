<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

final class TicketPolicy
{
    public function own(User $user, Ticket $ticket): bool
    {
        return (int) $ticket->submission?->user_id === (int) $user->id && ! $user->isAdmin();
    }

    public function manage(User $user, Ticket $ticket): bool
    {
        return $user->isAdmin();
    }
}
