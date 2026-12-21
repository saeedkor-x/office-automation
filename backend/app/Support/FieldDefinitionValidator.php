<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ServiceFieldType;
use App\Models\ServiceFormField;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Central validation for admin-configured field definitions.
 *
 * Keeping this in one class avoids two copies of the same rules: the nested
 * "create service with fields" request and the single-field endpoints both
 * use the exact same configuration checks.
 */
final class FieldDefinitionValidator
{
    /**
     * Only safe, commonly needed document/image types are accepted.
     * This whitelist is deliberately narrow so an admin cannot configure a
     * field that accepts executable or active content.
     *
     * @var list<string>
     */
    public const ALLOWED_FILE_MIMES = [
        'jpg',
        'jpeg',
        'png',
        'webp',
        'pdf',
        'doc',
        'docx',
    ];

    public const MAX_FILE_SIZE_MB = 20;

    public const MAX_TEXT_LENGTH = 20000;

    public const MAX_FILES_PER_FIELD = 20;

    public const MAX_FILES_PER_SUBMISSION = 50;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = ''): array
    {
        $p = $prefix === '' ? '' : $prefix.'.';

        return [
            $p.'key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            $p.'label' => ['required', 'string', 'max:255'],
            $p.'type' => ['required', Rule::enum(ServiceFieldType::class)],
            $p.'is_required' => ['sometimes', 'boolean'],
            $p.'placeholder' => ['nullable', 'string', 'max:255'],
            $p.'help_text' => ['nullable', 'string', 'max:2000'],
            $p.'options' => ['nullable', 'array', 'max:100'],
            $p.'options.*' => ['array'],
            $p.'options.*.value' => ['required', 'string', 'max:100'],
            $p.'options.*.label' => ['required', 'string', 'max:255'],
            $p.'validation' => ['nullable', 'array'],
        ];
    }

    /**
     * Validate the type-specific parts of one field definition.
     *
     * @param  array<string, mixed>  $field
     */
    public function validate(array $field, string $prefix, Validator $validator): void
    {
        $type = $this->type($field);

        if ($type === null) {
            // The basic "type" rule already produced the useful error.
            return;
        }

        $attribute = $prefix === '' ? '' : $prefix.'.';
        $options = $this->nonEmptyOptions($field['options'] ?? null);
        $validation = $this->nonEmptyConfig($field['validation'] ?? null);

        if ($options !== null) {
            $this->validateOptionShape($options, $attribute.'options', $validator);
        }

        if ($type->hasOptions()) {
            if ($options === null) {
                $validator->errors()->add(
                    $attribute.'options',
                    'Options are required for select, radio, and checkbox fields.'
                );
            }

            if ($type === ServiceFieldType::Checkbox) {
                $this->validateCheckboxConfiguration(
                    $validation,
                    $attribute.'validation',
                    $validator,
                    $options === null ? null : count($options)
                );
            } elseif ($validation !== null) {
                $validator->errors()->add(
                    $attribute.'validation',
                    'Select and radio fields do not accept extra validation configuration.'
                );
            }

            return;
        }

        if ($options !== null) {
            $validator->errors()->add(
                $attribute.'options',
                'Options are only allowed for select, radio, and checkbox fields.'
            );
        }

        match ($type) {
            ServiceFieldType::File => $this->validateFileConfiguration(
                $validation,
                $attribute.'validation',
                $validator,
                (bool) ($field['is_required'] ?? false)
            ),
            ServiceFieldType::Number => $this->validateNumberConfiguration($validation, $attribute.'validation', $validator),
            ServiceFieldType::Text, ServiceFieldType::Textarea => $this->validateTextConfiguration(
                $validation,
                $attribute.'validation',
                $validator
            ),
            default => null,
        };
    }

    /**
     * Keep only the configuration that belongs to the selected type.
     * This prevents stale options/validation values after a type change.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    public function normalize(array $field): array
    {
        $type = ServiceFieldType::from((string) $field['type']);
        $options = $this->nonEmptyOptions($field['options'] ?? null);
        $validation = $this->nonEmptyConfig($field['validation'] ?? null);

        return [
            'label' => $field['label'],
            'type' => $type->value,
            'is_required' => (bool) ($field['is_required'] ?? false),
            'placeholder' => $field['placeholder'] ?? null,
            'help_text' => $field['help_text'] ?? null,
            'options' => $type->hasOptions()
                ? array_map(
                    fn (array $option): array => [
                        'value' => (string) $option['value'],
                        'label' => (string) $option['label'],
                    ],
                    $options ?? []
                )
                : null,
            'validation' => $this->normalizeValidation($type, $validation),
        ];
    }

    /**
     * @return list<string>
     */
    public function fileMimes(ServiceFormField $field): array
    {
        $mimes = $field->validation['allowed_mimes'] ?? self::ALLOWED_FILE_MIMES;

        return array_values(array_intersect($mimes, self::ALLOWED_FILE_MIMES)) ?: self::ALLOWED_FILE_MIMES;
    }

    /**
     * Laravel's "max" rule for uploaded files is expressed in kilobytes, while
     * admins configure this value in megabytes.
     */
    public function fileMaxKb(ServiceFormField $field): int
    {
        $maxMb = (int) ($field->validation['max_size_mb'] ?? 5);

        return max(1, $maxMb) * 1024;
    }

    public function fileMinFiles(ServiceFormField $field): int
    {
        return max(0, (int) ($field->validation['min_files'] ?? 0));
    }

    public function fileMaxFiles(ServiceFormField $field): int
    {
        return min(
            max(1, (int) ($field->validation['max_files'] ?? 1)),
            $this->maxFilesPerField()
        );
    }

    public function maxFilesPerField(): int
    {
        return max(
            1,
            (int) config('service_submissions.limits.max_files_per_field', self::MAX_FILES_PER_FIELD)
        );
    }

    public function maxFilesPerSubmission(): int
    {
        return max(
            1,
            (int) config('service_submissions.limits.max_files_per_submission', self::MAX_FILES_PER_SUBMISSION)
        );
    }

    public function checkboxMinSelections(ServiceFormField $field): int
    {
        return max(0, (int) ($field->validation['min_selections'] ?? 0));
    }

    public function checkboxMaxSelections(ServiceFormField $field): int
    {
        return max(1, (int) ($field->validation['max_selections'] ?? 1));
    }

    /**
     * @return list<string>
     */
    public function optionValues(ServiceFormField $field): array
    {
        return array_map(
            fn (array $option): string => (string) $option['value'],
            $field->options ?? []
        );
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function type(array $field): ?ServiceFieldType
    {
        $type = $field['type'] ?? null;

        if ($type instanceof ServiceFieldType) {
            return $type;
        }

        return ServiceFieldType::tryFrom((string) $type);
    }

    /**
     * @param  array<int, mixed>  $options
     */
    private function validateOptionShape(array $options, string $attribute, Validator $validator): void
    {
        $values = [];

        foreach ($options as $index => $option) {
            if (! is_array($option)) {
                $validator->errors()->add("{$attribute}.{$index}", 'Each option must be an object with value and label.');

                continue;
            }

            $extraKeys = array_diff(array_keys($option), ['value', 'label']);

            if ($extraKeys !== []) {
                $validator->errors()->add("{$attribute}.{$index}", 'Options may only contain value and label.');
            }

            $value = (string) ($option['value'] ?? '');

            if (in_array($value, $values, true)) {
                $validator->errors()->add("{$attribute}.{$index}.value", 'Option values must be unique.');
            }

            $values[] = $value;
        }
    }

    /**
     * @param  array<string, mixed>|null  $validation
     */
    private function validateFileConfiguration(
        ?array $validation,
        string $attribute,
        Validator $validator,
        bool $isRequired,
    ): void {
        if ($validation === null) {
            $validator->errors()->add(
                $attribute,
                'File fields require allowed_mimes, min_files, max_files, and max_size_mb configuration.'
            );

            return;
        }

        $this->rejectUnknownKeys(
            $validation,
            ['allowed_mimes', 'min_files', 'max_files', 'max_size_mb'],
            $attribute,
            $validator
        );

        $minFiles = $validation['min_files'] ?? null;
        $maxFiles = $validation['max_files'] ?? null;
        $maxSizeMb = $validation['max_size_mb'] ?? null;

        if (! $this->isIntegerValue($minFiles)) {
            $validator->errors()->add($attribute.'.min_files', 'The minimum file count must be an integer.');
        } elseif ((int) $minFiles < 0) {
            $validator->errors()->add($attribute.'.min_files', 'The minimum file count may not be negative.');
        }

        if (! $this->isIntegerValue($maxFiles)) {
            $validator->errors()->add($attribute.'.max_files', 'The maximum file count must be an integer.');
        } elseif ((int) $maxFiles < 1) {
            $validator->errors()->add($attribute.'.max_files', 'The maximum file count must be at least 1.');
        } elseif ((int) $maxFiles > $this->maxFilesPerField()) {
            $validator->errors()->add(
                $attribute.'.max_files',
                'The maximum file count may not exceed '.$this->maxFilesPerField().'.'
            );
        }

        if ($this->isIntegerValue($minFiles) && $this->isIntegerValue($maxFiles)
            && (int) $minFiles > (int) $maxFiles) {
            $validator->errors()->add(
                $attribute.'.min_files',
                'The minimum file count cannot be greater than the maximum.'
            );
        }

        if ($isRequired && $this->isIntegerValue($minFiles) && (int) $minFiles < 1) {
            // A required upload field must ask for at least one file. Rejecting
            // the inconsistent configuration is safer than silently overriding
            // the admin's configured minimum.
            $validator->errors()->add(
                $attribute.'.min_files',
                'A required file field must have a minimum file count of at least 1.'
            );
        }

        if (! $this->isIntegerValue($maxSizeMb)) {
            $validator->errors()->add($attribute.'.max_size_mb', 'The maximum file size must be an integer.');
        } elseif ((int) $maxSizeMb < 1 || (int) $maxSizeMb > self::MAX_FILE_SIZE_MB) {
            $validator->errors()->add(
                $attribute.'.max_size_mb',
                'The maximum file size must be between 1 and '.self::MAX_FILE_SIZE_MB.' MB.'
            );
        }

        $mimes = $validation['allowed_mimes'] ?? null;

        if (! is_array($mimes) || $mimes === []) {
            $validator->errors()->add($attribute.'.allowed_mimes', 'At least one allowed file type is required.');

            return;
        }

        if (count($mimes) > 10) {
            $validator->errors()->add($attribute.'.allowed_mimes', 'At most 10 allowed file types may be configured.');
        }

        $seen = [];

        foreach ($mimes as $index => $mime) {
            $normalized = is_string($mime) ? strtolower($mime) : null;

            if ($normalized === null || ! in_array($normalized, self::ALLOWED_FILE_MIMES, true)) {
                $validator->errors()->add(
                    $attribute.".allowed_mimes.{$index}",
                    'Allowed file types must be one of: '.implode(', ', self::ALLOWED_FILE_MIMES).'.'
                );

                continue;
            }

            if (in_array($normalized, $seen, true)) {
                $validator->errors()->add(
                    $attribute.".allowed_mimes.{$index}",
                    'Allowed file types must be unique.'
                );
            }

            $seen[] = $normalized;
        }
    }

    /**
     * @param  array<string, mixed>|null  $validation
     */
    private function validateCheckboxConfiguration(
        ?array $validation,
        string $attribute,
        Validator $validator,
        ?int $optionCount,
    ): void {
        if ($validation === null) {
            $validator->errors()->add(
                $attribute,
                'Multiple-select fields require min_selections and max_selections configuration.'
            );

            return;
        }

        $this->rejectUnknownKeys(
            $validation,
            ['min_selections', 'max_selections'],
            $attribute,
            $validator
        );

        $min = $validation['min_selections'] ?? null;
        $max = $validation['max_selections'] ?? null;

        if (! $this->isIntegerValue($min)) {
            $validator->errors()->add($attribute.'.min_selections', 'The minimum selection count must be an integer.');
        } elseif ((int) $min < 0) {
            $validator->errors()->add($attribute.'.min_selections', 'The minimum selection count may not be negative.');
        }

        if (! $this->isIntegerValue($max)) {
            $validator->errors()->add($attribute.'.max_selections', 'The maximum selection count must be an integer.');
        } elseif ((int) $max < 1) {
            $validator->errors()->add($attribute.'.max_selections', 'The maximum selection count must be at least 1.');
        }

        if ($this->isIntegerValue($min) && $this->isIntegerValue($max) && (int) $min > (int) $max) {
            $validator->errors()->add(
                $attribute.'.min_selections',
                'The minimum selection count cannot be greater than the maximum.'
            );
        }

        if ($optionCount !== null && $this->isIntegerValue($max) && (int) $max > $optionCount) {
            $validator->errors()->add(
                $attribute.'.max_selections',
                'The maximum selection count cannot exceed the number of options.'
            );
        }

        if ($optionCount !== null && $this->isIntegerValue($min) && (int) $min > $optionCount) {
            $validator->errors()->add(
                $attribute.'.min_selections',
                'The minimum selection count cannot exceed the number of options.'
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $validation
     */
    private function validateNumberConfiguration(?array $validation, string $attribute, Validator $validator): void
    {
        if ($validation === null) {
            return;
        }

        $this->rejectUnknownKeys($validation, ['min', 'max'], $attribute, $validator);

        foreach (['min', 'max'] as $key) {
            if (array_key_exists($key, $validation) && ! is_numeric($validation[$key])) {
                $validator->errors()->add("{$attribute}.{$key}", 'The '.$key.' value must be numeric.');
            }
        }

        if (is_numeric($validation['min'] ?? null) && is_numeric($validation['max'] ?? null)
            && (float) $validation['min'] > (float) $validation['max']) {
            $validator->errors()->add($attribute.'.min', 'The minimum value cannot be greater than the maximum.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $validation
     */
    private function validateTextConfiguration(?array $validation, string $attribute, Validator $validator): void
    {
        if ($validation === null) {
            return;
        }

        $this->rejectUnknownKeys($validation, ['min_length', 'max_length'], $attribute, $validator);

        foreach (['min_length', 'max_length'] as $key) {
            if (! array_key_exists($key, $validation)) {
                continue;
            }

            if (! $this->isIntegerValue($validation[$key]) || (int) $validation[$key] < 0) {
                $validator->errors()->add("{$attribute}.{$key}", 'The '.$key.' value must be a non-negative integer.');

                continue;
            }

            if ((int) $validation[$key] > self::MAX_TEXT_LENGTH) {
                $label = $key === 'min_length' ? 'minimum' : 'maximum';
                $validator->errors()->add(
                    "{$attribute}.{$key}",
                    'The '.$label.' length may not exceed '.self::MAX_TEXT_LENGTH.' characters.'
                );
            }
        }

        if ($this->isIntegerValue($validation['min_length'] ?? null)
            && $this->isIntegerValue($validation['max_length'] ?? null)
            && (int) $validation['min_length'] > (int) $validation['max_length']) {
            $validator->errors()->add($attribute.'.min_length', 'The minimum length cannot be greater than the maximum.');
        }
    }

    private function isIntegerValue(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && ctype_digit($value));
    }

    /**
     * @param  array<string, mixed>  $validation
     * @param  list<string>  $allowed
     */
    private function rejectUnknownKeys(array $validation, array $allowed, string $attribute, Validator $validator): void
    {
        foreach (array_keys($validation) as $key) {
            if (! in_array($key, $allowed, true)) {
                $validator->errors()->add(
                    $attribute.'.'.$key,
                    'This validation option is not supported for the selected field type.'
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $validation
     * @return array<string, mixed>|null
     */
    private function normalizeValidation(ServiceFieldType $type, ?array $validation): ?array
    {
        if ($validation === null) {
            return null;
        }

        return match ($type) {
            ServiceFieldType::File => [
                'max_size_mb' => (int) $validation['max_size_mb'],
                'min_files' => (int) $validation['min_files'],
                'max_files' => (int) $validation['max_files'],
                'allowed_mimes' => array_values(array_unique(array_map(
                    'strtolower',
                    array_map(static fn (mixed $mime): string => (string) $mime, $validation['allowed_mimes'])
                ))),
            ],
            ServiceFieldType::Number => array_filter([
                'min' => array_key_exists('min', $validation) && $validation['min'] !== null
                    ? $this->normalizeNumber($validation['min'])
                    : null,
                'max' => array_key_exists('max', $validation) && $validation['max'] !== null
                    ? $this->normalizeNumber($validation['max'])
                    : null,
            ], fn (mixed $value): bool => $value !== null),
            ServiceFieldType::Text, ServiceFieldType::Textarea => array_filter([
                'min_length' => array_key_exists('min_length', $validation) && $validation['min_length'] !== null
                    ? (int) $validation['min_length']
                    : null,
                'max_length' => array_key_exists('max_length', $validation) && $validation['max_length'] !== null
                    ? (int) $validation['max_length']
                    : null,
            ], fn (mixed $value): bool => $value !== null),
            ServiceFieldType::Checkbox => [
                'min_selections' => (int) $validation['min_selections'],
                'max_selections' => (int) $validation['max_selections'],
            ],
            default => null,
        };
    }

    private function normalizeNumber(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return (float) $value;
    }

    /**
     * @return array<int, mixed>|null
     */
    private function nonEmptyOptions(mixed $value): ?array
    {
        return is_array($value) && $value !== [] ? array_values($value) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nonEmptyConfig(mixed $value): ?array
    {
        return is_array($value) && $value !== [] ? $value : null;
    }
}
