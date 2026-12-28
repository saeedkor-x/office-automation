<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\UsesUtcTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TicketMessage extends Model
{
    use UsesUtcTimestamps;

    protected $casts = ['read_at' => 'immutable_datetime'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class, 'reply_to_id');
    }

    public function reply(): HasOne
    {
        return $this->hasOne(TicketMessage::class, 'reply_to_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(TicketFile::class, 'message_id');
    }
}
