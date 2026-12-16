<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceSubmissionResource;
use App\Http\Resources\ServiceSubmissionSummaryResource;
use App\Models\ServiceSubmission;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ServiceSubmissionController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $submissions = ServiceSubmission::query()
            ->with(['service', 'user', 'formVersion'])
            ->latest()
            ->paginate(15);

        return ServiceSubmissionSummaryResource::collection($submissions);
    }

    public function show(ServiceSubmission $submission): ServiceSubmissionResource
    {
        $submission->load([
            'service',
            'user',
            'formVersion.fields',
            'answers.field',
            'files.field',
        ]);

        return new ServiceSubmissionResource($submission);
    }
}
