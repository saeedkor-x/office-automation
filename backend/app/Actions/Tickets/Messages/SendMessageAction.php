<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Messages;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Tickets\PrivateFiles;
use App\Services\Tickets\TicketEligibility;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\WaitingRules;

final class SendMessageAction
{
    public function execute(Ticket $ticket, User $actor, array $data, array &$paths): TicketMessage
    {
        if (! in_array($ticket->status, TicketEligibility::OPEN, true)) {
            throw new TicketConflict('TICKET_ENDED');
        }
        $parent = null;
        if (! $actor->isAdmin()) {
            $parent = $ticket->messages()->whereNull('reply_to_id')->whereHas('sender', fn ($q) => $q->where('role', 'admin'))->lockForUpdate()->findOrFail($data['reply_to_id']);
            if ($parent->reply()->exists()) {
                throw new TicketConflict('ALREADY_REPLIED');
            }
        }
        $message = new TicketMessage;
        $message->forceFill(['sender_id' => $actor->id, 'reply_to_id' => $parent?->id, 'body' => $data['body'] ?? null]);
        $ticket->messages()->save($message);
        app(PrivateFiles::class)->attach($message, $data['images'] ?? [], $paths);
        TicketHistory::record($ticket, $actor, EventKind::Message, ['message_id' => $message->id]);
        WaitingRules::update($ticket, $actor->isAdmin() ? 'customer' : 'admin');

        return $message;
    }
}
