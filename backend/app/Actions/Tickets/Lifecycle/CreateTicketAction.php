<?php

declare(strict_types=1);

namespace App\Actions\Tickets\Lifecycle;

use App\Enums\Tickets\EventKind;
use App\Models\ServiceSubmission;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketHistory;
use App\Services\Tickets\TrackingCode;
use Illuminate\Database\UniqueConstraintViolationException;

final class CreateTicketAction
{
    public function __construct(private TrackingCode $codes) {}

    public function execute(ServiceSubmission $submission, User $actor, string $method, array $metadata): Ticket
    {
        $candidates = isset($metadata['key_hash']) ? $this->codes->keyedCandidates($actor->id, $submission->service_id, $metadata['key_hash']) : [];
        for ($attempt = 1; ; $attempt++) {
            $ticket = new Ticket;
            $ticket->forceFill(['submission_id' => $submission->id, 'delivery_method' => $method, 'tracking_code' => $candidates[$attempt - 1] ?? $this->codes->generate(),
                'status' => 'submitted', 'is_paid' => false, 'waiting_for' => 'admin', 'waiting_since' => now('UTC')]);
            try {
                $ticket->save();
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4 || (! str_contains($e->getMessage(), 'uq_v1_ticket_tracking') && ! str_contains($e->getMessage(), 'tickets.tracking_code'))) {
                    throw $e;
                }
            }
        }
        TicketHistory::record($ticket, $actor, EventKind::Created, $metadata, to: 'submitted');

        return $ticket;
    }
}
