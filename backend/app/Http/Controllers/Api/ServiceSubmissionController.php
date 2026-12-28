<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ServiceSubmission\StoreServiceSubmissionRequest;
use App\Http\Resources\ServiceSubmissionResource;
use App\Models\Service;
use App\Services\ServiceSubmissionService;
use Illuminate\Http\JsonResponse;

final class ServiceSubmissionController extends Controller
{
    public function store(
        StoreServiceSubmissionRequest $request,
        Service $service,
        ServiceSubmissionService $submissions,
    ): JsonResponse {
        $version = $request->formVersion();
        abort_if($version === null, 422, 'The submitted form version is not valid.');

        $answers = $request->input('answers', []);
        $files = $request->filesForStorage();

        $submission = $submissions->submit(
            $request->user(),
            $service,
            $version,
            is_array($answers) ? $answers : [],
            $files,
            $request->validated('delivery_method'),
            $request->header('Idempotency-Key'),
            $request->input('files') ?? [],
        );

        return (new ServiceSubmissionResource($submission))
            ->response()
            ->setStatusCode(201);
    }
}
