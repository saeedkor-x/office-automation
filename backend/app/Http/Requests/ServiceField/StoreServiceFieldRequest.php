<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceField;

use App\Models\Service;
use App\Support\FieldDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreServiceFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = FieldDefinitionValidator::rules();
        $service = $this->route('service');

        if ($service instanceof Service) {
            $versionId = $service->currentFormVersion?->id;

            if ($versionId !== null) {
                $rules['key'][] = Rule::unique('service_form_fields', 'key')
                    ->where(fn ($query) => $query->where('form_version_id', $versionId));
            }
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            app(FieldDefinitionValidator::class)->validate($this->all(), '', $validator);
        });
    }
}
