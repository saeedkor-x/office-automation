<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Corrections;

use App\Enums\Tickets\EventKind;
use App\Enums\Tickets\ItemState;
use App\Exceptions\Tickets\TicketConflict;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\WaitingRules;

final class ReviewValueAction
{
    public function execute(Ticket $ticket, User $admin, int $correction, int $round, int $value, array $input): void
    {
        $request = $ticket->corrections()->lockForUpdate()->findOrFail($correction);
        $revision = $request->rounds()->findOrFail($round)->values()->lockForUpdate()->findOrFail($value);
        $item = $request->items()->lockForUpdate()->findOrFail($revision->item_id);
        if ($request->ended_at || $item->state !== 'pending_review' || $revision->decision || (int) $item->values()->max('id') !== $value) {
            throw new TicketConflict('STALE_REVIEW');
        }
        $revision->forceFill(['decision' => $input['decision'], 'review_note' => $input['feedback'] ?? null, 'reviewed_by' => $admin->id, 'reviewed_at' => now('UTC')])->save();
        $item->state = $input['decision'] === 'accepted' ? ItemState::Accepted->value : ItemState::NeedsCorrection->value;
        $item->save();
        if (! $request->items()->where('state', '<>', 'accepted')->exists()) {
            $request->finish();
        }
        TicketHistory::record($ticket, $admin, EventKind::ValueReviewed, ['value_id' => $value, 'decision' => $input['decision']]);
        WaitingRules::update($ticket, $ticket->corrections()->whereNull('ended_at')->exists() ? 'customer' : 'admin');
    }
}
