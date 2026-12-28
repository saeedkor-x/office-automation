<?php

declare(strict_types=1);

namespace App\Http\Resources\Tickets;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->only('id', 'tracking_code', 'status', 'delivery_method', 'is_paid', 'waiting_for', 'waiting_since', 'started_at', 'closed_at', 'closure_kind', 'created_at', 'unread_count')
            + ['submission_id' => $this->submission_id, 'service_title' => $this->submission->service->title];
    }
}
