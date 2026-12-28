<?php

namespace Tests\Unit\Tickets;

use App\Enums\Tickets\TicketStatus;
use App\Exceptions\Tickets\TicketConflict;
use App\Services\Tickets\TicketStateMachine;
use PHPUnit\Framework\TestCase;

class TicketStateMachineTest extends TestCase
{
    public function test_all_role_status_and_command_combinations_default_deny(): void
    {
        $rules = [
            'submitted' => ['start_review' => 'under_review', 'cancel' => 'cancelled'],
            'under_review' => ['await_contact' => 'awaiting_contact', 'mark_ready' => 'ready', 'reject' => 'rejected', 'cancel' => 'cancelled'],
            'awaiting_contact' => ['resume' => 'under_review', 'mark_ready' => 'ready', 'reject' => 'rejected', 'cancel' => 'cancelled'],
            'ready' => ['confirm_in_person' => 'closed', 'close_manually' => 'closed', 'cancel' => 'cancelled'],
            'rejected' => ['reopen' => 'under_review'], 'closed' => ['reopen' => 'under_review'],
        ];
        $owner = ['submitted' => ['cancel' => 'cancelled'], 'ready' => ['confirm_online' => 'closed']];
        $commands = ['start_review', 'await_contact', 'resume', 'mark_ready', 'reject', 'cancel', 'reopen', 'confirm_in_person', 'close_manually', 'confirm_online', 'unknown'];
        $machine = new TicketStateMachine;
        foreach ([true, false] as $admin) {
            foreach (TicketStatus::cases() as $state) {
                foreach ($commands as $command) {
                    $expected = ($admin ? $rules : $owner)[$state->value][$command] ?? null;
                    try {
                        $target = $machine->target($state->value, $command, $admin);
                        $this->assertSame($expected, $target);
                    } catch (TicketConflict $e) {
                        $this->assertNull($expected);
                        $this->assertSame('INVALID_TRANSITION', $e->errorCode);
                    }
                }
            }
        }
    }
}
