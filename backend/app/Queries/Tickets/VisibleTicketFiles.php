<?php

namespace App\Queries\Tickets;

use App\Models\Ticket;
use App\Models\TicketFile;

final class VisibleTicketFiles
{
    public function find(Ticket $ticket, int $id, bool $admin): TicketFile
    {
        // Check the current result and both correction parent chains in the same SQL read.
        return TicketFile::whereKey($id)->where(function ($parents) use ($ticket, $admin) {
            $parents->whereHas('message', fn ($q) => $q->where('ticket_id', $ticket->id))
                ->orWhereHas('correctionValue', fn ($q) => $q
                    ->join('ticket_correction_rounds as r', 'r.id', '=', 'ticket_correction_values.round_id')
                    ->join('ticket_correction_items as i', 'i.id', '=', 'ticket_correction_values.item_id')
                    ->whereColumn('i.request_id', 'r.request_id')
                    ->join('ticket_correction_requests as cr', 'cr.id', '=', 'r.request_id')
                    ->where('cr.ticket_id', $ticket->id))
                ->orWhereHas('result', function ($q) use ($ticket, $admin) {
                    $q->where('ticket_id', $ticket->id);
                    if (! $admin) {
                        $q->where('version_number', fn ($sub) => $sub->from('ticket_results')->selectRaw('max(version_number)')->where('ticket_id', $ticket->id));
                    }
                });
        })->firstOrFail();
    }
}
