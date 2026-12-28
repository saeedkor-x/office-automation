<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TicketCorrectionGrant extends Model
{
    use UsesUtcTimestamps;

    protected $casts = ['revoked_at' => 'immutable_datetime'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionRequest::class, 'request_id');
    }

    public function round(): HasOne
    {
        return $this->hasOne(TicketCorrectionRound::class, 'grant_id');
    }
}
