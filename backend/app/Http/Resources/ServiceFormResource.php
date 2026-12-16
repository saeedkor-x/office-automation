<?php

declare(strict_types=1);

namespace App\Http\Resources;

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
            'form_version_id' => $this->id,
            'version_number' => (int) $this->version_number,
            'fields' => ServiceFormFieldResource::collection($this->whenLoaded('fields')),
        ];
    }
}
