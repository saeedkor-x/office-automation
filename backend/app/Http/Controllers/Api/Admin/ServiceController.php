<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Service\StoreServiceRequest;
use App\Http\Requests\Service\UpdateServiceRequest;
use App\Http\Requests\Service\UpdateServiceStatusRequest;
use App\Http\Resources\ServiceResource;
use App\Models\Service;
use App\Services\ServiceCatalogManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ServiceController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $services = Service::query()
            ->withTrashed()
            ->with('categories')
            ->withCount('submissions')
            ->latest()
            ->paginate(15);

        return ServiceResource::collection($services);
    }

    public function store(
        StoreServiceRequest $request,
        ServiceCatalogManager $catalog,
    ): JsonResponse {
        $service = $catalog->create(
            $request->validated(),
            $request->validated('fields'),
            $request->file('image'),
        );

        return (new ServiceResource($service))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Service $service): ServiceResource
    {
        $service->load(['categories', 'currentFormVersion.fields']);
        $service->loadCount('submissions');

        return new ServiceResource($service);
    }

    public function update(
        UpdateServiceRequest $request,
        Service $service,
        ServiceCatalogManager $catalog,
    ): ServiceResource {
        $service = $catalog->update($service, $request->validated(), $request->file('image'));

        return new ServiceResource($service);
    }

    public function updateStatus(
        UpdateServiceStatusRequest $request,
        Service $service,
    ): ServiceResource {
        $service->update(['is_active' => (bool) $request->validated('is_active')]);
        $service->load(['categories', 'currentFormVersion.fields']);

        return new ServiceResource($service);
    }

    public function destroy(Service $service): JsonResponse
    {
        // Soft delete = archive. Submissions, answers, files, and form versions
        // stay untouched for retention and future ticket work.
        $service->delete();

        return response()->json([
            'message' => 'Service archived.',
        ]);
    }
}
