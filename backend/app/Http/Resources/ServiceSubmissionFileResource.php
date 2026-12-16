<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ServiceSubmissionFileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $route = $request->is('api/admin/*')
            ? 'admin.service-submissions.files.download'
            : 'service-submissions.files.download';

        return [
            'id' => $this->id,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => (int) $this->size_bytes,
            // Private disk/path values are intentionally omitted. Files are
            // only served through the authenticated download endpoint.
            'download_url' => route($route, [
                'submission' => $this->submission_id,
                'file' => $this->id,
            ]),
        ];
    }
}
