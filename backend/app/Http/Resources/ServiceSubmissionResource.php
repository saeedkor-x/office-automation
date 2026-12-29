<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ServiceFieldType;
use App\Models\ServiceSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

final class ServiceSubmissionResource extends JsonResource
{
    private bool $includeHistoricalRules = false;

    public static function forTicket(ServiceSubmission $submission): self
    {
        $resource = new self($submission);
        $resource->includeHistoricalRules = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $answersByField = $this->answers->keyBy('field_id');
        $filesByField = $this->files->groupBy('field_id');

        return [
            'id' => $this->id,
            'service' => [
                'id' => $this->service->id,
                'title' => $this->service->title,
            ],
            'user' => $this->whenLoaded('user', fn (): array => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'phone' => $this->user->phone,
            ]),
            'form_version' => [
                'id' => $this->formVersion->id,
                'version_number' => (int) $this->formVersion->version_number,
            ],
            'ticket' => $this->whenLoaded('ticket', fn () => $this->ticket->only('id', 'tracking_code', 'status', 'delivery_method')),
            'submitted_at' => $this->created_at?->toIso8601String(),
            'fields' => $this->formVersion->fields->map(function ($field) use ($answersByField, $filesByField): array {
                $fieldFiles = $field->type === ServiceFieldType::File
                    ? ($filesByField->get($field->id) ?? collect())
                    : collect();

                return [
                    ...($this->includeHistoricalRules ? [
                        'field_id' => $field->id,
                        'validation' => Arr::only($field->validation ?? [], ['min_length', 'max_length', 'min', 'max', 'min_selections', 'max_selections', 'allowed_mimes', 'min_files', 'max_files', 'max_size_mb']),
                    ] : []),
                    'key' => $field->key,
                    'label' => $field->label,
                    'type' => $field->type->value,
                    'is_required' => (bool) $field->is_required,
                    'options' => $field->options ?? [],
                    'value' => $answersByField->get($field->id)?->value,
                    'files' => $fieldFiles
                        ->map(fn ($file): ServiceSubmissionFileResource => new ServiceSubmissionFileResource($file))
                        ->values()
                        ->all(),
                ];
            })->all(),
        ];
    }
}
