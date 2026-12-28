<?php

declare(strict_types=1);

namespace App\Http\Resources\Tickets;

use Illuminate\Http\Request;

final class AdminTicketResource extends CustomerTicketResource
{
    public function toArray(Request $request): array
    {
        return parent::toArray($request) + ['customer' => $this->submission->user->only('id', 'phone', 'name')];
    }
}
