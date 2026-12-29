<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceSubmission;

use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Queries\Tickets\SubmissionReplay;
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

        abort_unless($service instanceof Service, 404);
        $actor = $this->user();
        if (! $actor || $actor->isAdmin()) {
            return false;
        }
        if (! $service->isPubliclyAvailable()) {
            $key = $this->header('Idempotency-Key');
            abort_unless(is_string($key) && strlen($key) <= 64 && app(SubmissionReplay::class)->find($actor->id, $service->id, hash('sha256', $key)), 404);
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'form_version_id' => ['required', 'integer', 'min:1'],
            'delivery_method' => ['required', 'in:online,in_person'],
            'answers' => ['nullable', 'array'],
            'files' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $key = $this->header('Idempotency-Key');
            if ($key !== null && ! preg_match('/^[!-~]{1,64}$/D', $key)) {
                $validator->errors()->add('Idempotency-Key', 'کلید نامعتبر است.');
            }
            if ($validator->errors()->hasAny(['form_version_id', 'files', 'answers', 'Idempotency-Key'])) {
                return;
            }

            $service = $this->route('service');

            if (! $service instanceof Service) {
                return;
            }

            $version = $key === null ? $service->currentFormVersion : $service->formVersions()->find($this->input('form_version_id'));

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

            $this->resolvedVersion = $version;
            // A replay may refer to old field definitions. Validate a new keyed
            // operation under the service lock after checking its stored fingerprint.
            if ($key !== null) {
                $this->resolvedFiles = $this->file('files', []);

                return;
            }
            $fields = $version->fields()->get();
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
