<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceField;

use App\Models\Service;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ReorderServiceFieldsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'field_ids' => ['required', 'array', 'min:1'],
            'field_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $service = $this->route('service');
            $version = $service instanceof Service ? $service->currentFormVersion : null;

            if ($version === null) {
                $validator->errors()->add('field_ids', 'This service does not have a form yet.');

                return;
            }

            $currentIds = $version->fields()->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
            $submittedIds = collect($this->input('field_ids', []))
                ->map(fn ($id): int => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($currentIds !== $submittedIds) {
                $validator->errors()->add(
                    'field_ids',
                    'The reorder list must contain every field of the current form exactly once.'
                );
            }
        });
    }
}
