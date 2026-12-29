<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Lifecycle;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketEligibility;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\TicketStateMachine;
use App\Services\Tickets\WaitingRules;
use Illuminate\Validation\ValidationException;

final class TransitionTicketAction
{
    /** Caller holds the owner and ticket locks. */
    public function execute(Ticket $ticket, User $actor, string $command, ?string $reason = null, ?int $version = null): Ticket
    {
        $from = $ticket->status;
        if ($command === 'cancel' && ! $actor->isAdmin() && $ticket->started_at !== null) {
            throw new TicketConflict('ALREADY_STARTED');
        }
        if ($from === 'closed' && $ticket->delivery_method === 'online' && (
            ($command === 'confirm_online' && ! $actor->isAdmin() && $ticket->closure_kind === 'admin_manual')
            || ($command === 'close_manually' && $actor->isAdmin() && $ticket->closure_kind === 'customer_confirmed')
        )) {
            throw new TicketConflict('INVALID_TRANSITION', context: [
                'status' => $from, 'closure_kind' => $ticket->closure_kind, 'current_version' => (int) $ticket->results()->max('version_number'),
            ]);
        }
        $target = app(TicketStateMachine::class)->target($from, $command, $actor->isAdmin());
        if ((in_array($command, ['close_manually', 'reject', 'reopen'], true) || ($command === 'cancel' && $actor->isAdmin())) && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => 'دلیل الزامی است.']);
        }
        if ($command === 'reopen') {
            TicketEligibility::ensureAvailable($ticket->submission->user_id, $ticket->submission->service_id, $ticket->id);
        }
        if ($target === 'ready' && $ticket->corrections()->whereNull('ended_at')->exists()) {
            throw new TicketConflict('UNRESOLVED_CORRECTIONS');
        }
        $latest = (int) $ticket->results()->max('version_number');
        if ($target === 'ready' && $ticket->delivery_method === 'online' && ! $latest) {
            throw new TicketConflict('RESULT_REQUIRED');
        }
        if ($command === 'confirm_in_person' && $ticket->delivery_method !== 'in_person') {
            throw new TicketConflict('WRONG_DELIVERY_METHOD');
        }
        if (in_array($command, ['confirm_online', 'close_manually'], true)) {
            if ($ticket->delivery_method !== 'online') {
                throw new TicketConflict('WRONG_DELIVERY_METHOD');
            }
            if (! $latest || $latest !== $version) {
                throw new TicketConflict('STALE_RESULT', 'نسخهٔ نتیجه تغییر کرده است.', ['current_version' => $latest, 'status' => $from]);
            }
        }
        $ticket->status = $target;
        $terminal = ! in_array($target, TicketEligibility::OPEN, true);
        $ticket->closed_at = $terminal ? now('UTC') : null;
        $ticket->closure_kind = match ($command) {
            'confirm_online' => 'customer_confirmed','confirm_in_person' => 'in_person','close_manually' => 'admin_manual',default => null
        };
        if ($target === 'under_review') {
            $ticket->started_at ??= now('UTC');
        }
        if ($terminal) {
            foreach ($ticket->corrections()->whereNull('ended_at')->orderBy('id')->get() as $correction) {
                $correction->finish();
            }
        }
        WaitingRules::update($ticket, $terminal ? null : (in_array($target, ['ready', 'awaiting_contact'], true) ? 'customer' : 'admin'));
        TicketHistory::record($ticket, $actor, EventKind::from($command), from: $from, to: $target, reason: $reason, public: $command === 'reject');

        return $ticket;
    }
}
