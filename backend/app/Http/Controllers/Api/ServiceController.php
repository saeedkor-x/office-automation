<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceResource;
use App\Models\Service;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ServiceController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $services = Service::query()
            ->publiclyVisible()
            ->with(['categories' => fn ($query) => $query->where('categories.is_active', true)])
            ->latest()
            ->get();

        return ServiceResource::collection($services);
    }

    public function show(Service $service): ServiceResource
    {
        abort_unless($service->isPubliclyAvailable(), 404);

        $service->load(['categories' => fn ($query) => $query->where('categories.is_active', true)]);

        return new ServiceResource($service);
    }
}
