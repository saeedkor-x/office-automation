<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ServiceFieldType;
use App\Models\ServiceFormField;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;

/**
 * Shared validation for service submission answers and files.
 *
 * The HTTP request runs it before the controller for a fast 422 response, and
 * the submission service runs it again inside the transaction after locking
 * the current form definitions. Keeping one implementation guarantees both
 * stages enforce exactly the same rules.
 */
final class ServiceSubmissionValidator
{
    public function __construct(
        private readonly FieldDefinitionValidator $definitionValidator,
    ) {}

    /**
     * @param  Collection<int, ServiceFormField>  $fields
     * @return array<string, list<UploadedFile>> Normalized files for file fields
     *                                           that actually contain uploads.
     */
    public function validate(
        Collection $fields,
        mixed $answersInput,
        mixed $rawFilesInput,
        mixed $uploadedFilesInput,
        Validator $validator,
    ): array {
        $this->validateUnknownKeys(
            $validator,
            $fields,
            $answersInput,
            $rawFilesInput,
            $uploadedFilesInput
        );

        return $this->validateFieldAnswers(
            $validator,
            $fields,
            $answersInput,
            $rawFilesInput,
            $uploadedFilesInput
        );
    }

    public function normalizeAnswerValue(ServiceFormField $field, mixed $value): mixed
    {
        if ($field->type === ServiceFieldType::Number) {
            if (is_int($value) || is_float($value)) {
                return $value;
            }

            if (is_string($value) && is_numeric($value)) {
                return $value + 0;
            }

            return $value;
        }

        if ($field->type->isMultiValued()) {
            return array_values(array_map(fn (mixed $item): mixed => $item, (array) $value));
        }

        return $value;
    }

    /**
     * @param  Collection<int, ServiceFormField>  $fields
     */
    private function validateUnknownKeys(
        Validator $validator,
        Collection $fields,
        mixed $answersInput,
        mixed $rawFilesInput,
        mixed $uploadedFilesInput,
    ): void {
        $fieldsByKey = $fields->keyBy('key');
        $answers = is_array($answersInput) ? $answersInput : [];

        foreach (array_keys($answers) as $key) {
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

        $rawInput = is_array($rawFilesInput) ? $rawFilesInput : [];
        $uploaded = is_array($uploadedFilesInput) ? $uploadedFilesInput : [];
        $fileKeys = array_merge(array_keys($rawInput), array_keys($uploaded));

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
     * @return array<string, list<UploadedFile>>
     */
    private function validateFieldAnswers(
        Validator $validator,
        Collection $fields,
        mixed $answersInput,
        mixed $rawFilesInput,
        mixed $uploadedFilesInput,
    ): array {
        $answers = is_array($answersInput) ? $answersInput : [];
        $resolvedFiles = [];

        foreach ($fields as $field) {
            if ($field->type->isFile()) {
                $files = $this->normalizeUploadedFiles(
                    $validator,
                    $field,
                    $rawFilesInput,
                    $uploadedFilesInput
                );

                if ($files !== []) {
                    $resolvedFiles[$field->key] = $files;
                }

                $this->validateFileAnswer($validator, $field, $files);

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
                    $value
                ),
                ServiceFieldType::Checkbox => $this->validateCheckboxAnswer(
                    $validator,
                    $field,
                    $value
                ),
                default => null,
            };
        }

        $totalFiles = array_sum(array_map('count', $resolvedFiles));
        $maxTotalFiles = $this->definitionValidator->maxFilesPerSubmission();

        if ($totalFiles > $maxTotalFiles) {
            $validator->errors()->add(
                'files',
                "No more than {$maxTotalFiles} files may be uploaded per submission."
            );
        }

        return $resolvedFiles;
    }

    /**
     * @return list<UploadedFile>
     */
    private function normalizeUploadedFiles(
        Validator $validator,
        ServiceFormField $field,
        mixed $rawFilesInput,
        mixed $uploadedFilesInput,
    ): array {
        $rawInput = is_array($rawFilesInput) ? $rawFilesInput : [];
        $uploaded = is_array($uploadedFilesInput) ? $uploadedFilesInput : [];
        $rawValue = $uploaded[$field->key] ?? null;

        if ($rawValue === null) {
            if (array_key_exists($field->key, $rawInput)) {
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
    ): void {
        $count = count($files);
        $minFiles = $this->definitionValidator->fileMinFiles($field);
        $maxFiles = $this->definitionValidator->fileMaxFiles($field);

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

        $mimes = implode(',', $this->definitionValidator->fileMimes($field));
        $maxKb = $this->definitionValidator->fileMaxKb($field);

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
        $min = is_numeric($min) ? (int) $min : null;
        $max = is_numeric($max)
            ? min((int) $max, FieldDefinitionValidator::MAX_TEXT_LENGTH)
            : FieldDefinitionValidator::MAX_TEXT_LENGTH;

        if ($min !== null && $length < $min) {
            $validator->errors()->add('answers.'.$field->key, "The value must be at least {$min} characters.");
        }

        if ($length > $max) {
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
    ): void {
        if (! is_string($value) || ! in_array($value, $this->definitionValidator->optionValues($field), true)) {
            $validator->errors()->add('answers.'.$field->key, 'The selected option is invalid.');
        }
    }

    private function validateCheckboxAnswer(
        Validator $validator,
        ServiceFormField $field,
        mixed $value,
    ): void {
        if (! is_array($value) || ! array_is_list($value)) {
            $validator->errors()->add('answers.'.$field->key, 'The value must be a list of selected options.');

            return;
        }

        $allowed = $this->definitionValidator->optionValues($field);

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
        $min = $this->definitionValidator->checkboxMinSelections($field);
        $max = $this->definitionValidator->checkboxMaxSelections($field);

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
