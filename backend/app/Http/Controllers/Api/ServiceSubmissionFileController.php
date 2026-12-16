<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ServiceSubmission;
use App\Models\ServiceSubmissionFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ServiceSubmissionFileController extends Controller
{
    public function download(ServiceSubmission $submission, ServiceSubmissionFile $file): StreamedResponse
    {
        // The policy allows the submission owner or an administrator. The
        // admin routes add the admin middleware on top of this check.
        $this->authorize('view', $submission);

        // Never trust a file id from another submission, even if the caller is
        // otherwise allowed to view this submission.
        abort_unless($file->submission_id === $submission->id, 404);

        $disk = Storage::disk($file->disk);

        abort_unless($disk->exists($file->path), 404);

        return $disk->download(
            $file->path,
            $file->original_name,
            ['Content-Type' => $file->mime_type ?: 'application/octet-stream']
        );
    }
}
