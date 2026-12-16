<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Service;
use App\Models\ServiceFormField;
use App\Models\ServiceFormVersion;
use App\Support\FieldDefinitionValidator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Owns the immutable form-version rules.
 *
 * A version is edited in place only while it has no submissions. Once a
 * submission exists, the next change is applied to a clone with the next
 * version number. This is the copy-on-write rule that protects history.
 */
final class ServiceFormManager
{
    public function __construct(
        private readonly FieldDefinitionValidator $fieldValidator,
    ) {}

    public function currentVersion(Service $service): ?ServiceFormVersion
    {
        return $service->currentFormVersion()->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     */
    public function createInitialVersion(Service $service, array $fields): ServiceFormVersion
    {
        $version = $service->formVersions()->create(['version_number' => 1]);
        $sortOrder = 1;

        foreach ($fields as $field) {
            $version->fields()->create([
                ...$this->fieldValidator->normalize($field),
                'key' => $field['key'],
                'sort_order' => $sortOrder++,
            ]);
        }

        return $version->load('fields');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public function addField(Service $service, array $field): ServiceFormField
    {
        return DB::transaction(function () use ($service, $field): ServiceFormField {
            $version = $this->lockedMutableVersion($service);
            $sortOrder = (int) $version->fields()->max('sort_order') + 1;

            return $version->fields()->create([
                ...$this->fieldValidator->normalize($field),
                'key' => $field['key'],
                'sort_order' => $sortOrder,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateField(Service $service, ServiceFormField $field, array $data): ServiceFormField
    {
        return DB::transaction(function () use ($service, $field, $data): ServiceFormField {
            $version = $this->lockedMutableVersion($service);
            $target = $version->fields()->where('key', $field->key)->firstOrFail();

            $target->update($this->fieldValidator->normalize($data));

            return $target->fresh();
        });
    }

    public function deleteField(Service $service, ServiceFormField $field): void
    {
        DB::transaction(function () use ($service, $field): void {
            // Lock before counting so two concurrent deletes cannot both see
            // two fields and leave the form empty.
            $this->lockService($service);
            $current = $service->currentFormVersion()->first();

            if ($current === null) {
                abort(404, 'This service does not have a form yet.');
            }

            if ($current->fields()->count() <= 1) {
                abort(409, 'A service form must keep at least one field.');
            }

            $version = $this->mutableVersion($service, $current);
            $version->fields()->where('key', $field->key)->delete();
        });
    }

    /**
     * @param  list<string>  $keys  Field keys in the desired order.
     * @return Collection<int, ServiceFormField>
     */
    public function reorderFields(Service $service, array $keys): Collection
    {
        return DB::transaction(function () use ($service, $keys): Collection {
            $version = $this->lockedMutableVersion($service);

            foreach ($keys as $index => $key) {
                $version->fields()->where('key', $key)->update(['sort_order' => $index + 1]);
            }

            return $version->fields()->get();
        });
    }

    private function lockedMutableVersion(Service $service): ServiceFormVersion
    {
        $this->lockService($service);

        return $this->mutableVersion($service, $service->currentFormVersion()->first());
    }

    /**
     * The caller must already hold the service row lock.
     */
    private function mutableVersion(Service $service, ?ServiceFormVersion $current): ServiceFormVersion
    {
        if ($current === null) {
            return $service->formVersions()->create(['version_number' => 1]);
        }

        if (! $current->submissions()->exists()) {
            return $current;
        }

        return $this->cloneVersion($current);
    }

    private function cloneVersion(ServiceFormVersion $current): ServiceFormVersion
    {
        $newVersion = $current->service->formVersions()->create([
            'version_number' => $current->version_number + 1,
        ]);

        foreach ($current->fields()->get() as $field) {
            // Read the cast values, not the raw JSON strings, so Eloquent does
            // not double-encode the options/validation columns.
            $newVersion->fields()->create([
                'key' => $field->key,
                'label' => $field->label,
                'type' => $field->type->value,
                'is_required' => $field->is_required,
                'placeholder' => $field->placeholder,
                'help_text' => $field->help_text,
                'options' => $field->options,
                'validation' => $field->validation,
                'sort_order' => $field->sort_order,
            ]);
        }

        return $newVersion->load('fields');
    }

    private function lockService(Service $service): void
    {
        Service::query()->whereKey($service->getKey())->lockForUpdate()->firstOrFail();
    }
}
