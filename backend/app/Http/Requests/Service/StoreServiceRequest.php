<?php

declare(strict_types=1);

namespace App\Http\Requests\Service;

use App\Support\FieldDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'conditions' => ['nullable', 'string'],
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer', 'distinct', 'exists:categories,id'],
            'is_active' => ['sometimes', 'boolean'],
            'image' => ['sometimes', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'price' => ['sometimes', 'integer', 'min:0'],
            'required_docs' => ['nullable', 'array'],
            'required_docs.*' => ['string', 'max:255'],
            'fields' => ['required', 'array', 'min:1'],
        ];

        $rules = array_merge($rules, FieldDefinitionValidator::rules('fields.*'));

        // Keys must be unique inside the initial form. The database also has a
        // unique index, but this gives a clean validation message.
        $rules['fields.*.key'][] = 'distinct';

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fields = $this->input('fields', []);

            if (! is_array($fields)) {
                return;
            }

            $definitionValidator = app(FieldDefinitionValidator::class);

            foreach ($fields as $index => $field) {
                if (is_array($field)) {
                    $definitionValidator->validate($field, 'fields.'.$index, $validator);
                }
            }
        });
    }
}
