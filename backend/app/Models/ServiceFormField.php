<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ServiceFieldType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ServiceFormField extends Model
{
    protected $fillable = [
        'form_version_id',
        'key',
        'label',
        'type',
        'is_required',
        'placeholder',
        'help_text',
        'options',
        'validation',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => ServiceFieldType::class,
            'is_required' => 'boolean',
            'options' => 'array',
            'validation' => 'array',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ServiceFormField $field): void {
            $version = ServiceFormVersion::query()->find($field->form_version_id);

            if (! $version instanceof ServiceFormVersion || ! $version->isMutable()) {
                throw new LogicException('Fields cannot be added to a historical form version.');
            }
        });

        static::updating(function (ServiceFormField $field): void {
            $field->assertVersionIsMutable();

            if ($field->isDirty('form_version_id')) {
                $target = ServiceFormVersion::query()->find($field->form_version_id);

                if (! $target instanceof ServiceFormVersion || ! $target->isMutable()) {
                    throw new LogicException('Fields cannot be moved into a historical form version.');
                }
            }
        });

        static::deleting(function (ServiceFormField $field): void {
            $field->assertVersionIsMutable();
        });
    }

    private function assertVersionIsMutable(): void
    {
        $versionId = $this->getOriginal('form_version_id', $this->form_version_id);
        $version = ServiceFormVersion::query()->find($versionId);

        if (! $version instanceof ServiceFormVersion || ! $version->isMutable()) {
            throw new LogicException('Fields of a historical form version cannot be modified.');
        }
    }

    public function formVersion(): BelongsTo
    {
        return $this->belongsTo(ServiceFormVersion::class, 'form_version_id');
    }
}
