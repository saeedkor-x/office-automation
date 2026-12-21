<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceField;

use App\Enums\ServiceFieldType;
use App\Models\ServiceFormField;
use App\Support\FieldDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateServiceFieldRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Field updates replace the definition, but missing keys are filled from
     * the current definition so PATCH behaves predictably. The key itself is
     * intentionally immutable: changing it would break clients and is not
     * needed for the rename case.
     */
    protected function prepareForValidation(): void
    {
        $field = $this->route('field');

        if (! $field instanceof ServiceFormField) {
            return;
        }

        $currentType = $field->type;
        $requestedType = $this->has('type')
            ? ServiceFieldType::tryFrom((string) $this->input('type'))
            : $currentType;
        $typeChanged = $requestedType !== null && $requestedType !== $currentType;

        $options = $this->has('options')
            ? $this->input('options')
            : ($typeChanged && ! ($currentType->hasOptions() && $requestedType->hasOptions())
                ? null
                : $field->options);

        $validation = $this->has('validation')
            ? $this->input('validation')
            : ($typeChanged && ! $this->sameValidationShape($currentType, $requestedType)
                ? null
                : $field->validation);

        $this->merge([
            'label' => $this->has('label') ? $this->input('label') : $field->label,
            'type' => $this->has('type') ? $this->input('type') : $currentType->value,
            'is_required' => $this->has('is_required') ? $this->input('is_required') : $field->is_required,
            'placeholder' => $this->has('placeholder') ? $this->input('placeholder') : $field->placeholder,
            'help_text' => $this->has('help_text') ? $this->input('help_text') : $field->help_text,
            'options' => $options,
            'validation' => $validation,
        ]);
    }

    private function sameValidationShape(ServiceFieldType $oldType, ServiceFieldType $newType): bool
    {
        if ($oldType === $newType) {
            return true;
        }

        return in_array($oldType, [ServiceFieldType::Text, ServiceFieldType::Textarea], true)
            && in_array($newType, [ServiceFieldType::Text, ServiceFieldType::Textarea], true);
    }

    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(ServiceFieldType::class)],
            'is_required' => ['sometimes', 'boolean'],
            'placeholder' => ['nullable', 'string', 'max:255'],
            'help_text' => ['nullable', 'string', 'max:2000'],
            'options' => ['nullable', 'array', 'max:100'],
            'options.*' => ['array'],
            'options.*.value' => ['required', 'string', 'max:100'],
            'options.*.label' => ['required', 'string', 'max:255'],
            'validation' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            app(FieldDefinitionValidator::class)->validate($this->all(), '', $validator);
        });
    }
}
