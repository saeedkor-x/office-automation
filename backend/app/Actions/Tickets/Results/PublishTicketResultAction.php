<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Results;

use App\Actions\Tickets\Lifecycle\TransitionTicketAction;
use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketResult;
use App\Models\User;
use App\Services\Tickets\PrivateFiles;
use App\Services\Tickets\TicketHistory;

final class PublishTicketResultAction
{
    public function execute(Ticket $ticket, User $admin, array $data, array &$paths): TicketResult
    {
        if ($ticket->delivery_method !== 'online' || ! in_array($ticket->status, ['under_review', 'awaiting_contact', 'ready'], true)) {
            throw new TicketConflict('RESULT_NOT_ALLOWED');
        }
        if ($ticket->corrections()->whereNull('ended_at')->exists()) {
            throw new TicketConflict('UNRESOLVED_CORRECTIONS');
        }
        $result = new TicketResult;
        $result->forceFill(['version_number' => 1 + (int) $ticket->results()->max('version_number'), 'published_by' => $admin->id, 'body' => $data['body'] ?? null, 'created_at' => now('UTC')]);
        $ticket->results()->save($result);
        app(PrivateFiles::class)->attach($result, $data['images'] ?? [], $paths);
        TicketHistory::record($ticket, $admin, EventKind::ResultPublished, ['version' => $result->version_number]);
        if ($ticket->status !== 'ready') {
            app(TransitionTicketAction::class)->execute($ticket, $admin, 'mark_ready');
        }

        return $result;
    }
}
