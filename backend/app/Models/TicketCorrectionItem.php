<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketCorrectionItem extends Model
{
    use UsesUtcTimestamps;

    public function request(): BelongsTo
    {
        return $this->belongsTo(TicketCorrectionRequest::class, 'request_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(ServiceFormField::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(TicketCorrectionValue::class, 'item_id');
    }
}
