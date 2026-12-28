<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    use HasFactory;
    use UsesUtcTimestamps;

    protected $casts = ['is_paid' => 'boolean', 'started_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'waiting_since' => 'immutable_datetime'];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(ServiceSubmission::class, 'submission_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(TicketCorrectionRequest::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(TicketResult::class);
    }
}
