<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceSubmissionResource;
use App\Http\Resources\ServiceSubmissionSummaryResource;
use App\Models\ServiceSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class MyServiceSubmissionController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $submissions = $request->user()
            ->serviceSubmissions()
            ->with(['service', 'formVersion'])
            ->latest()
            ->paginate(15);

        return ServiceSubmissionSummaryResource::collection($submissions);
    }

    public function show(ServiceSubmission $submission): ServiceSubmissionResource
    {
        $this->authorize('view', $submission);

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
