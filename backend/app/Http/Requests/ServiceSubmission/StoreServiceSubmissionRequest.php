<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceSubmission;

use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Support\ServiceSubmissionValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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
            $this->resolvedFiles = app(ServiceSubmissionValidator::class)->validate(
                $fields,
                $this->input('answers', []),
                $this->input('files', []),
                $this->file('files', []),
                $validator
            );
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
}
