<?php

namespace App\Http\Resources\Tickets;

use App\Models\TicketCorrectionRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

final class CorrectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->items->keyBy('id');

        return $this->resource->only('id', 'instructions', 'due_at', 'ended_at', 'created_at') + [
            'overdue' => ! $this->ended_at && $this->due_at->lte(now('UTC')),
            'items' => $items->map(fn ($i) => $i->only('id', 'field_id', 'reason', 'state'))->values(),
            'grants' => $this->grants->map(fn ($g) => $g->only('id', 'revoked_at', 'created_at') + ['used' => (bool) $g->used]),
            ...($this->resource->relationLoaded('rounds')
                ? ['rounds' => $this->rounds->map(fn ($round) => self::roundData($round, $items))]
                : ['rounds_count' => (int) $this->rounds_count]),
        ];
    }

    public static function roundData(TicketCorrectionRound $round, Collection $items): array
    {
        return $round->only('id', 'grant_id', 'created_at') + [
            'values' => $round->values->filter(fn ($v) => $items->has($v->item_id))->map(fn ($v) => $v->only('id', 'item_id', 'value', 'decision', 'review_note', 'reviewed_at')
                + ['files' => TicketFileResource::collection($v->files)])->values(),
        ];
    }
}
