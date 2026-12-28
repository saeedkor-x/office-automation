<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Exceptions\Tickets\TicketConflict;

final class TicketStateMachine
{
    private const REVIEW = ['under_review', 'awaiting_contact'];

    private const ADMIN = [
        'start_review' => [['submitted'], 'under_review'], 'await_contact' => [['under_review'], 'awaiting_contact'],
        'resume' => [['awaiting_contact'], 'under_review'], 'mark_ready' => [self::REVIEW, 'ready'],
        'reject' => [self::REVIEW, 'rejected'], 'cancel' => [TicketEligibility::OPEN, 'cancelled'],
        'reopen' => [['closed', 'rejected'], 'under_review'], 'confirm_in_person' => [['ready'], 'closed'],
        'close_manually' => [['ready'], 'closed'],
    ];

    private const OWNER = ['cancel' => [['submitted'], 'cancelled'], 'confirm_online' => [['ready'], 'closed']];

    public function target(string $status, string $command, bool $admin): string
    {
        $rule = ($admin ? self::ADMIN : self::OWNER)[$command] ?? null;
        if (! $rule || ! in_array($status, $rule[0], true)) {
            throw new TicketConflict('INVALID_TRANSITION');
        }

        return $rule[1];
    }
}
