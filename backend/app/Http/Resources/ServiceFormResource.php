<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Tickets\DeliveryOptions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ServiceFormResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'service' => [
                'id' => $this->service->id,
                'title' => $this->service->title,
            ],
            'delivery_methods' => app(DeliveryOptions::class)->methods($this->service->id),
            'form_version_id' => $this->id,
            'version_number' => (int) $this->version_number,
            'fields' => ServiceFormFieldResource::collection($this->whenLoaded('fields')),
        ];
    }
}
