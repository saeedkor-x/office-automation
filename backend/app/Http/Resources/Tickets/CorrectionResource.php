<?php

namespace App\Http\Resources\Tickets;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CorrectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->items->keyBy('id');

        return $this->resource->only('id', 'instructions', 'due_at', 'ended_at', 'created_at') + [
            'overdue' => ! $this->ended_at && $this->due_at->lte(now('UTC')),
            'items' => $items->map(fn ($i) => $i->only('id', 'field_id', 'reason', 'state'))->values(),
            'grants' => $this->grants->map(fn ($g) => $g->only('id', 'revoked_at', 'created_at') + ['used' => $this->rounds->contains('grant_id', $g->id)]),
            'rounds' => $this->rounds->map(fn ($r) => $r->only('id', 'grant_id', 'created_at') + [
                'values' => $r->values->filter(fn ($v) => $items->has($v->item_id))->map(fn ($v) => $v->only('id', 'item_id', 'value', 'decision', 'review_note', 'reviewed_at') +
                    ['files' => TicketFileResource::collection($v->files)])->values(),
            ]),
        ];
    }
}
