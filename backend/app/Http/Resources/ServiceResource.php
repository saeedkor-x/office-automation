<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

final class ServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'conditions' => $this->conditions,
            'image_url' => $this->image_path
                ? Storage::disk('public')->url($this->image_path)
                : null,
            'is_active' => (bool) $this->is_active,
            'is_archived' => $this->trashed(),
            'archived_at' => $this->deleted_at?->toIso8601String(),
            // Preserved legacy catalog fields so existing data/consumers do not
            // lose information after the new module is introduced.
            'price' => (int) $this->price,
            'required_docs' => $this->required_docs ?? [],
            'categories' => CategoryResource::collection($this->whenLoaded('categories')),
            'current_form' => $this->whenLoaded(
                'currentFormVersion',
                fn (): ServiceFormVersionResource => new ServiceFormVersionResource($this->currentFormVersion)
            ),
            'submissions_count' => $this->when(
                isset($this->submissions_count),
                fn (): int => (int) $this->submissions_count
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
