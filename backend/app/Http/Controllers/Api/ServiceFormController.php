<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ServiceFormResource;
use App\Models\Service;

final class ServiceFormController extends Controller
{
    public function show(Service $service): ServiceFormResource
    {
        abort_unless($service->isPubliclyAvailable(), 404);

        $version = $service->currentFormVersion()->with('fields')->first();

        abort_if($version === null, 404, 'This service does not have a form.');

        $version->setRelation('service', $service);

        return new ServiceFormResource($version);
    }
}
