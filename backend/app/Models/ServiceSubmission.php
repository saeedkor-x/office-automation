<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ServiceSubmission extends Model
{
    protected $fillable = [
        'service_id',
        'user_id',
        'form_version_id',
    ];

    public function ticket(): HasOne
    {
        return $this->hasOne(Ticket::class, 'submission_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function formVersion(): BelongsTo
    {
        return $this->belongsTo(ServiceFormVersion::class, 'form_version_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ServiceSubmissionAnswer::class, 'submission_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(ServiceSubmissionFile::class, 'submission_id');
    }
}
