<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceSubmission;

use App\Enums\ServiceFieldType;
use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Support\FieldDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;

final class StoreServiceSubmissionRequest extends FormRequest
{
    private ?ServiceFormVersion $resolvedVersion = null;

    /** @var Collection<int, ServiceFormField>|null */
    private ?Collection $resolvedFields = null;

    /** @var array<string, list<UploadedFile>> */
    private array $resolvedFiles = [];

    public function authorize(): bool
    {
        $service = $this->route('service');

        // Inactive, archived, and category-hidden services behave as if they
        // are not in the public catalog. This runs before validation and
        // returns a clean 404.
        abort_unless(
            $service instanceof Service && $service->isPubliclyAvailable(),
            404
        );

        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'form_version_id' => ['required', 'integer', 'min:1'],
            'answers' => ['nullable', 'array'],
            'files' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('form_version_id')) {
                return;
            }

            $service = $this->route('service');

            if (! $service instanceof Service) {
                return;
            }

            $version = $service->currentFormVersion;

            if ($version === null) {
                $validator->errors()->add('form_version_id', 'This service does not have a form.');

                return;
            }

            if ((int) $this->input('form_version_id') !== $version->id) {
                $validator->errors()->add(
                    'form_version_id',
                    'The form has changed. Reload the form and submit again.'
                );

                return;
            }

            $fields = $version->fields()->get();
            $this->resolvedVersion = $version;
            $this->resolvedFields = $fields;

            $this->validateUnknownKeys($validator, $fields);
            $this->validateFieldAnswers($validator, $fields);
        });
    }

    public function formVersion(): ?ServiceFormVersion
    {
        return $this->resolvedVersion;
    }

    /**
     * @return Collection<int, ServiceFormField>
     */
    public function fields(): Collection
    {
        return $this->resolvedFields ?? collect();
    }

    /**
     * Validated uploads grouped by field key. Every value is a list so a
     * file-upload field can store multiple files.
     *
     * @return array<string, list<UploadedFile>>
     */
    public function filesForStorage(): array
    {
        return $this->resolvedFiles;
    }

    /**
     * @param  Collection<int, ServiceFormField>  $fields
     */
    private function validateUnknownKeys(Validator $validator, Collection $fields): void
    {
        $fieldsByKey = $fields->keyBy('key');
        $answers = $this->input('answers', []);

        foreach (array_keys(is_array($answers) ? $answers : []) as $key) {
            $key = (string) $key;

            if (! $fieldsByKey->has($key)) {
                $validator->errors()->add('answers.'.$key, 'Unknown field identifier.');

                continue;
            }

            if ($fieldsByKey->get($key)->type->isFile()) {
                $validator->errors()->add(
                    'answers.'.$key,
                    'Files must be submitted through the files map, not answers.'
                );
            }
        }

        $rawInput = $this->input('files', []);
        $uploaded = $this->file('files', []);
        $fileKeys = [];

        if (is_array($rawInput)) {
            $fileKeys = array_merge($fileKeys, array_keys($rawInput));
        }

        if (is_array($uploaded)) {
            $fileKeys = array_merge($fileKeys, array_keys($uploaded));
        }

        foreach (array_unique($fileKeys) as $key) {
            $key = (string) $key;

            if (! $fieldsByKey->has($key)) {
                $validator->errors()->add('files.'.$key, 'Unknown field identifier.');

                continue;
            }

            if (! $fieldsByKey->get($key)->type->isFile()) {
                $validator->errors()->add('files.'.$key, 'Only file fields accept uploaded files.');
            }
        }
    }

    /**
     * @param  Collection<int, ServiceFormField>  $fields
     */
    private function validateFieldAnswers(Validator $validator, Collection $fields): void
    {
        $answers = $this->input('answers', []);
        $answers = is_array($answers) ? $answers : [];
        $definitionValidator = app(FieldDefinitionValidator::class);

        foreach ($fields as $field) {
            if ($field->type->isFile()) {
                $files = $this->normalizeUploadedFiles($validator, $field);
                $this->resolvedFiles[$field->key] = $files;
                $this->validateFileAnswer($validator, $field, $files, $definitionValidator);

                continue;
            }

            $hasAnswer = array_key_exists($field->key, $answers);
            $value = $answers[$field->key] ?? null;

            if (! $hasAnswer || $this->isBlank($value)) {
                if ($field->is_required) {
                    $validator->errors()->add('answers.'.$field->key, 'This field is required.');
                }

                continue;
            }

            match ($field->type) {
                ServiceFieldType::Text, ServiceFieldType::Textarea => $this->validateTextAnswer(
                    $validator,
                    $field,
                    $value
                ),
                ServiceFieldType::Number => $this->validateNumberAnswer($validator, $field, $value),
                ServiceFieldType::Select, ServiceFieldType::Radio => $this->validateSingleChoiceAnswer(
                    $validator,
                    $field,
                    $value,
                    $definitionValidator
                ),
                ServiceFieldType::Checkbox => $this->validateCheckboxAnswer(
                    $validator,
                    $field,
                    $value,
                    $definitionValidator
                ),
                default => null,
            };
        }
    }

    /**
     * @return list<UploadedFile>
     */
    private function normalizeUploadedFiles(Validator $validator, ServiceFormField $field): array
    {
        $rawInput = $this->input('files', []);
        $uploaded = $this->file('files', []);
        $rawValue = is_array($uploaded) ? ($uploaded[$field->key] ?? null) : null;

        if ($rawValue === null) {
            if (is_array($rawInput) && array_key_exists($field->key, $rawInput)) {
                $rawFieldValue = $rawInput[$field->key];

                if ($rawFieldValue !== null && $rawFieldValue !== '' && $rawFieldValue !== []) {
                    $validator->errors()->add(
                        'files.'.$field->key,
                        'Only uploaded files are accepted for this field.'
                    );
                }
            }

            return [];
        }

        if ($rawValue instanceof UploadedFile) {
            return [$rawValue];
        }

        if (! is_array($rawValue)) {
            $validator->errors()->add(
                'files.'.$field->key,
                'The file input must be an uploaded file or a list of uploaded files.'
            );

            return [];
        }

        $files = [];

        foreach ($rawValue as $item) {
            if (! $item instanceof UploadedFile) {
                $validator->errors()->add(
                    'files.'.$field->key,
                    'The file input must contain uploaded files only.'
                );

                return [];
            }

            $files[] = $item;
        }

        return array_values($files);
    }

    /**
     * @param  list<UploadedFile>  $files
     */
    private function validateFileAnswer(
        Validator $validator,
        ServiceFormField $field,
        array $files,
        FieldDefinitionValidator $definitionValidator,
    ): void {
        $count = count($files);
        $minFiles = $definitionValidator->fileMinFiles($field);
        $maxFiles = $definitionValidator->fileMaxFiles($field);

        if ($count === 0) {
            if ($field->is_required) {
                $validator->errors()->add('files.'.$field->key, 'This file is required.');
            }

            // Optional upload fields must accept zero files even when a
            // minimum count is configured for supplied uploads.
            return;
        }

        if ($count < $minFiles) {
            $validator->errors()->add(
                'files.'.$field->key,
                "At least {$minFiles} files must be uploaded."
            );
        }

        if ($count > $maxFiles) {
            $validator->errors()->add(
                'files.'.$field->key,
                "No more than {$maxFiles} files may be uploaded."
            );
        }

        $mimes = implode(',', $definitionValidator->fileMimes($field));
        $maxKb = $definitionValidator->fileMaxKb($field);

        foreach ($files as $file) {
            $fileValidator = ValidatorFacade::make(
                ['file' => $file],
                ['file' => ['file', 'mimes:'.$mimes, 'max:'.$maxKb]]
            );

            foreach ($fileValidator->errors()->all() as $message) {
                $validator->errors()->add('files.'.$field->key, $message);
            }
        }
    }

    private function validateTextAnswer(Validator $validator, ServiceFormField $field, mixed $value): void
    {
        if (! is_string($value)) {
            $validator->errors()->add('answers.'.$field->key, 'The value must be text.');

            return;
        }

        $length = mb_strlen($value);
        $min = $field->validation['min_length'] ?? null;
        $max = $field->validation['max_length'] ?? null;

        if (is_int($min) && $length < $min) {
            $validator->errors()->add('answers.'.$field->key, "The value must be at least {$min} characters.");
        }

        if (is_int($max) && $length > $max) {
            $validator->errors()->add('answers.'.$field->key, "The value may not exceed {$max} characters.");
        }
    }

    private function validateNumberAnswer(Validator $validator, ServiceFormField $field, mixed $value): void
    {
        if (is_bool($value) || ! is_numeric($value)) {
            $validator->errors()->add('answers.'.$field->key, 'The value must be a number.');

            return;
        }

        $number = (float) $value;
        $min = $field->validation['min'] ?? null;
        $max = $field->validation['max'] ?? null;

        if (is_numeric($min) && $number < (float) $min) {
            $validator->errors()->add('answers.'.$field->key, "The value must be at least {$min}.");
        }

        if (is_numeric($max) && $number > (float) $max) {
            $validator->errors()->add('answers.'.$field->key, "The value may not exceed {$max}.");
        }
    }

    private function validateSingleChoiceAnswer(
        Validator $validator,
        ServiceFormField $field,
        mixed $value,
        FieldDefinitionValidator $definitionValidator,
    ): void {
        if (! is_string($value) || ! in_array($value, $definitionValidator->optionValues($field), true)) {
            $validator->errors()->add('answers.'.$field->key, 'The selected option is invalid.');
        }
    }

    private function validateCheckboxAnswer(
        Validator $validator,
        ServiceFormField $field,
        mixed $value,
        FieldDefinitionValidator $definitionValidator,
    ): void {
        if (! is_array($value) || ! array_is_list($value)) {
            $validator->errors()->add('answers.'.$field->key, 'The value must be a list of selected options.');

            return;
        }

        $allowed = $definitionValidator->optionValues($field);

        foreach ($value as $selected) {
            if (! is_string($selected) || ! in_array($selected, $allowed, true)) {
                $validator->errors()->add('answers.'.$field->key, 'One or more selected options are invalid.');
                break;
            }
        }

        if (count($value) !== count(array_unique($value, SORT_REGULAR))) {
            $validator->errors()->add('answers.'.$field->key, 'Selected options must be unique.');
        }

        $count = count($value);
        $min = $definitionValidator->checkboxMinSelections($field);
        $max = $definitionValidator->checkboxMaxSelections($field);

        if ($count < $min) {
            $validator->errors()->add(
                'answers.'.$field->key,
                "At least {$min} options must be selected."
            );
        }

        if ($count > $max) {
            $validator->errors()->add(
                'answers.'.$field->key,
                "No more than {$max} options may be selected."
            );
        }
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null
            || (is_string($value) && trim($value) === '')
            || (is_array($value) && $value === []);
    }
}
