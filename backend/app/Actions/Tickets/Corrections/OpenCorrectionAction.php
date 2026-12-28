<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\TicketCorrectionItem;
use App\Models\TicketCorrectionRequest;
use App\Models\User;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\WaitingRules;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class OpenCorrectionAction
{
    public function execute(Ticket $ticket, User $actor, array $data): TicketCorrectionRequest
    {
        if (! in_array($ticket->status, ['under_review', 'awaiting_contact'], true)) {
            throw new TicketConflict('CORRECTION_NOT_ALLOWED');
        }
        if (isset($data['due_at']) && CarbonImmutable::parse($data['due_at'])->lte(now('UTC'))) {
            throw new TicketConflict('DEADLINE_PASSED');
        }
        $fields = array_column($data['items'], 'field_id');
        if ($ticket->submission->formVersion->fields()->whereKey($fields)->count() !== count($fields)) {
            throw ValidationException::withMessages(['items' => 'فیلد باید متعلق به نسخهٔ اصلی فرم باشد.']);
        }
        if (TicketCorrectionItem::whereHas('request', fn ($q) => $q->where('ticket_id', $ticket->id)->whereNull('ended_at'))->whereIn('field_id', $fields)->exists()) {
            throw new TicketConflict('FIELD_ALREADY_REQUESTED');
        }
        $correction = new TicketCorrectionRequest;
        $correction->forceFill(['requested_by' => $actor->id, 'instructions' => $data['instructions'], 'due_at' => isset($data['due_at']) ? CarbonImmutable::parse($data['due_at'])->utc() : now('UTC')->addDay()]);
        $ticket->corrections()->save($correction);
        foreach ($data['items'] as $input) {
            $item = new TicketCorrectionItem;
            $item->forceFill(['field_id' => $input['field_id'], 'reason' => $input['reason'], 'state' => 'needs_correction']);
            $correction->items()->save($item);
        }
        TicketHistory::record($ticket, $actor, EventKind::CorrectionRequested, ['request_id' => $correction->id]);
        WaitingRules::update($ticket, 'customer');

        return $correction;
    }
}
