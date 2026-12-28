<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketCorrectionValue extends Model
{
    use UsesUtcTimestamps;

    protected $casts = ['reviewed_at' => 'immutable_datetime', 'value' => 'json'];

    public function round(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionRound::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionItem::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(TicketFile::class, 'correction_value_id');
    }
}
