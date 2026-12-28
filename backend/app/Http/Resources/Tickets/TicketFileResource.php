<?php

namespace App\Http\Resources\Tickets;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class TicketFileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->resource->only('id', 'original_name', 'mime_type', 'size_bytes');
    }
}
