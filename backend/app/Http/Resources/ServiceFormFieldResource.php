<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ServiceFormFieldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'form_version_id' => $this->form_version_id,
            'version_number' => $this->when(
                $this->relationLoaded('formVersion'),
                fn (): int => $this->formVersion->version_number
            ),
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type->value,
            'is_required' => (bool) $this->is_required,
            'placeholder' => $this->placeholder,
            'help_text' => $this->help_text,
            'options' => $this->options ?? [],
            'validation' => $this->validation ?? [],
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
