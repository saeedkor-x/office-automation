<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tickets;

use App\Actions\Tickets\Lifecycle\TransitionTicketAction;
use App\Actions\Tickets\Payments\UpdatePaymentStatusAction;
use App\Enums\Tickets\EventKind;
use App\Models\Ticket;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\TicketMutation;
use Illuminate\Http\Request;

final class LifecycleController
{
    public function transition(Request $request, Ticket $ticket, TicketMutation $mutation, TransitionTicketAction $transition): array
    {
        $command = $request->route()->defaults['command'] ?? null;
        $data = $request->validate(['action' => [$command === null ? 'required' : 'prohibited', 'in:start_review,await_contact,resume,mark_ready,reject,cancel,reopen,confirm_in_person'],
            'reason' => ['nullable', 'string', 'max:4000'], 'expected_version' => [in_array($command, ['confirm_online', 'close_manually'], true) ? 'required' : 'sometimes', 'integer', 'min:1']]);
        $actor = $request->user();
        $updated = $mutation->run($ticket, $actor, $actor->isAdmin(), fn ($t) => $transition->execute($t, $actor, $command ?? $data['action'], $data['reason'] ?? null, isset($data['expected_version']) ? (int) $data['expected_version'] : null));

        return ['data' => $updated->only('id', 'status', 'closure_kind', 'waiting_for', 'is_paid')];
    }

    public function payment(Request $request, Ticket $ticket, TicketMutation $mutation, UpdatePaymentStatusAction $action): array
    {
        $request->validate(['is_paid' => ['required', 'boolean']]);
        $mutation->run($ticket, $request->user(), true, fn ($t) => $action->execute($t, $request->user(), $request->boolean('is_paid')));

        return ['data' => ['is_paid' => $request->boolean('is_paid')]];
    }

    public function log(Request $request, Ticket $ticket, TicketMutation $mutation): mixed
    {
        $data = $request->validate(['kind' => 'required|in:note,call,visit', 'reason' => 'required|string|max:4000']);
        $event = $mutation->run($ticket, $request->user(), true, fn ($t) => TicketHistory::record($t, $request->user(), EventKind::from($data['kind']), reason: $data['reason']));

        return response()->json(['data' => ['id' => $event->id]], 201);
    }
}
