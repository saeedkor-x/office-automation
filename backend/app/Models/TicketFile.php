<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketFile extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public function message(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class);
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(TicketResult::class);
    }

    public function correctionValue(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionValue::class, 'correction_value_id');
    }
}
