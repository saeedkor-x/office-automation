<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Service extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'title',
        'description',
        'conditions',
        'required_docs',
        'price',
        'image_path',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'required_docs' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function tickets(): HasManyThrough
    {
        return $this->hasManyThrough(Ticket::class, ServiceSubmission::class, 'service_id', 'submission_id');
    }

    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class)->withTimestamps();
    }

    public function formVersions(): HasMany
    {
        return $this->hasMany(ServiceFormVersion::class);
    }

    /**
     * The latest form version is always the editable/public version.
     * Older versions remain only as historical snapshots for submissions.
     */
    public function currentFormVersion(): HasOne
    {
        return $this->hasOne(ServiceFormVersion::class)->latestOfMany('version_number');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(ServiceSubmission::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * A service is public only when it is active, not archived, and at least
     * one of its categories is active. A service whose categories are all
     * inactive disappears from the public catalog without being archived or
     * having its associated services/categories mutated.
     */
    public function scopePubliclyVisible(Builder $query): void
    {
        $query->active()
            ->whereNull('deleted_at')
            ->whereHas('categories', fn (Builder $categories): Builder => $categories->active());
    }

    public function hasActiveCategory(): bool
    {
        return $this->categories()
            ->where('categories.is_active', true)
            ->exists();
    }

    public function isPubliclyAvailable(): bool
    {
        return $this->is_active && ! $this->trashed() && $this->hasActiveCategory();
    }

    public function isArchived(): bool
    {
        return $this->trashed();
    }
}
