<?php

declare(strict_types=1);

namespace App\Queries\Tickets;

use App\Models\Ticket;
use App\Models\TicketCorrectionValue;
use Illuminate\Support\Collection;

final class ApprovedCorrections
{
    /** The newest accepted revision for each original form field. */
    public function forTicket(Ticket $ticket): Collection
    {
        $latest = TicketCorrectionValue::query()
            ->join('ticket_correction_items as i', 'i.id', '=', 'ticket_correction_values.item_id')
            ->join('ticket_correction_rounds as r', 'r.id', '=', 'ticket_correction_values.round_id')
            ->join('ticket_correction_requests as cr', 'cr.id', '=', 'r.request_id')
            ->whereColumn('i.request_id', 'cr.id')->where('cr.ticket_id', $ticket->id)
            ->where('decision', 'accepted')->groupBy('i.field_id')
            ->selectRaw('max(ticket_correction_values.id)');

        return TicketCorrectionValue::whereIn('id', $latest)->with('item', 'files')->orderBy('item_id')->get();
    }
}
