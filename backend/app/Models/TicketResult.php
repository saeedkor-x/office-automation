<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketResult extends Model
{
    use UsesUtcTimestamps;

    public const UPDATED_AT = null;

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(TicketFile::class, 'result_id');
    }
}
