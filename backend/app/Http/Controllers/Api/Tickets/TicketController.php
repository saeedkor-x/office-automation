<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Tickets;

use App\Enums\Tickets\ClosureKind;
use App\Enums\Tickets\DeliveryMethod;
use App\Enums\Tickets\TicketStatus;
use App\Enums\Tickets\WaitingParty;
use App\Http\Resources\ServiceSubmissionResource;
use App\Http\Resources\Tickets\AdminTicketResource;
use App\Http\Resources\Tickets\CustomerTicketResource;
use App\Http\Resources\Tickets\TicketFileResource;
use App\Models\Ticket;
use App\Queries\Tickets\ApprovedCorrections;
use App\Queries\Tickets\TicketQueue;
use App\Queries\Tickets\UnpaidTickets;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

final class TicketController
{
    public function index(Request $request, TicketQueue $queue): mixed
    {
        $data = $request->validate(['search' => 'sometimes|string|max:100', 'status' => ['sometimes', Rule::enum(TicketStatus::class)],
            'is_paid' => 'sometimes|boolean', 'delivery_method' => ['sometimes', Rule::enum(DeliveryMethod::class)], 'closure_kind' => ['sometimes', Rule::enum(ClosureKind::class)],
            'waiting_for' => ['sometimes', Rule::enum(WaitingParty::class)], 'overdue' => 'sometimes|boolean', 'sort' => 'sometimes|in:oldest_waiting', 'per_page' => 'sometimes|integer|min:1|max:100']);
        [$page,$counts] = $queue->page($request->user(), $data);
        $resource = $request->user()->isAdmin() ? AdminTicketResource::class : CustomerTicketResource::class;

        return $resource::collection($page)->additional(['status_counts' => $counts]);
    }

    public function show(Request $request, Ticket $ticket): array
    {
        $actor = $request->user();
        $ticket->load('submission.service', 'submission.formVersion.fields', 'submission.answers.field', 'submission.files.field')->loadCount(['messages as unread_count' => fn ($q) => $q->whereNull('read_at')->where('sender_id', '<>', $actor->id)]);
        $resource = $actor->isAdmin() ? new AdminTicketResource($ticket) : new CustomerTicketResource($ticket);
        $approved = app(ApprovedCorrections::class)->forTicket($ticket)
            ->map(fn ($value) => [
                'field_id' => $value->item->field_id,
                'value_id' => $value->id,
                'value' => $value->value,
                'files' => TicketFileResource::collection($value->files),
            ])->values();

        return ['data' => $resource->resolve($request) + ['original' => ServiceSubmissionResource::forTicket($ticket->submission), 'approved_corrections' => $approved,
            'rejection_reason' => $ticket->status === 'rejected' ? $ticket->events()->where('kind', 'reject')->where('visibility', 'public')->latest('id')->value('reason') : null]];
    }

    public function history(Request $request, Ticket $ticket): mixed
    {
        $q = $ticket->events();
        if (! $request->user()->isAdmin()) {
            $q->where('visibility', 'public');
        }

        return $q->orderByDesc('id')->paginate(25)->through(function ($event) use ($request) {
            $data = $event->only('id', 'kind', 'reason', 'from_status', 'to_status', 'created_at');
            if ($request->user()->isAdmin()) {
                $data += $event->only('actor_id', 'visibility');
                $data['details'] = Arr::only($event->details ?? [], ['old', 'new', 'request_id', 'round_id', 'value_id', 'decision', 'grant_id', 'version', 'message_id', 'is_paid']);
            }

            return $data;
        });
    }

    public function unpaid(Request $request, UnpaidTickets $query): mixed
    {
        $data = $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);

        return $query->customers((int) ($data['per_page'] ?? 25));
    }
}
