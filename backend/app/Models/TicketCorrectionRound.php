<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketCorrectionRound extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public function request(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionRequest::class, 'request_id');
    }

    public function grant(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionGrant::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(TicketCorrectionValue::class, 'round_id');
    }
}
