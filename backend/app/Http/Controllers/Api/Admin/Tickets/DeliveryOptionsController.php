<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin\Tickets;

use App\Models\Service;
use App\Services\Tickets\DeliveryOptions;
use Illuminate\Http\Request;

final class DeliveryOptionsController
{
    public function show(Service $service, DeliveryOptions $options): array
    {
        return ['data' => $options->methods($service->id)];
    }

    public function update(Request $request, Service $service, DeliveryOptions $options): array
    {
        $data = $request->validate(['methods' => ['present', 'array', 'list', 'max:2'], 'methods.*' => ['required', 'distinct', 'in:online,in_person']]);

        return ['data' => $options->replace($service, $data['methods'])];
    }
}
