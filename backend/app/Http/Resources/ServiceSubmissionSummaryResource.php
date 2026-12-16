<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ServiceSubmissionSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'service' => [
                'id' => $this->service->id,
                'title' => $this->service->title,
            ],
            'form_version' => [
                'id' => $this->formVersion->id,
                'version_number' => (int) $this->formVersion->version_number,
            ],
            'submitted_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
