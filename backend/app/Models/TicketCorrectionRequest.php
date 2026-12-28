<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TicketCorrectionRequest extends Model
{
    use UsesUtcTimestamps;

    protected $casts = ['ended_at' => 'immutable_datetime', 'due_at' => 'immutable_datetime'];

    public function finish(): void
    {
        $this->ended_at = now('UTC');
        $this->save();
        $this->grants()->whereNull('revoked_at')->whereDoesntHave('round')->update(['revoked_at' => now('UTC')]);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(TicketCorrectionItem::class, 'request_id');
    }

    public function rounds(): HasMany
    {
        return $this->hasMany(TicketCorrectionRound::class, 'request_id');
    }

    public function grants(): HasMany
    {
        return $this->hasMany(TicketCorrectionGrant::class, 'request_id');
    }
}
