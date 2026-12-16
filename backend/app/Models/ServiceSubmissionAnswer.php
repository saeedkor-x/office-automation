<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceSubmissionAnswer extends Model
{
    protected $fillable = [
        'submission_id',
        'field_id',
        'value',
    ];

    protected function casts(): array
    {
        // "json" keeps scalar answers (strings/numbers) scalar and keeps
        // multi-select answers as arrays.
        return [
            'value' => 'json',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ServiceSubmission::class, 'submission_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(ServiceFormField::class, 'field_id');
    }
}
