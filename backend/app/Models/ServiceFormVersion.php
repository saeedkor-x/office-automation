<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class ServiceFormVersion extends Model
{
    protected $fillable = [
        'service_id',
        'version_number',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceFormVersion $version): void {
            if ($version->isDirty(['service_id', 'version_number'])) {
                throw new LogicException('Form version identity cannot be changed.');
            }

            if (! $version->isMutable()) {
                throw new LogicException('Historical form versions cannot be modified.');
            }
        });

        static::deleting(function (ServiceFormVersion $version): void {
            if (! $version->isMutable()) {
                throw new LogicException('Historical form versions cannot be deleted.');
            }
        });
    }

    /**
     * A version can only be edited while it is the latest version and has no
     * submissions. Once a submission exists the manager clones a new version.
     */
    public function isMutable(): bool
    {
        if ($this->submissions()->exists()) {
            return false;
        }

        $latestVersionNumber = static::query()
            ->where('service_id', $this->getOriginal('service_id', $this->service_id))
            ->max('version_number');

        return (int) $latestVersionNumber === (int) $this->getOriginal('version_number', $this->version_number);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(ServiceFormField::class, 'form_version_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(ServiceSubmission::class, 'form_version_id');
    }
}
