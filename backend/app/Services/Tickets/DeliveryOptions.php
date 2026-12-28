<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DeliveryOptions
{
    public function methods(int $serviceId): array
    {
        return DB::table('service_delivery_options')->where('service_id', $serviceId)->orderBy('method')->pluck('method')->all();
    }

    public function requireEnabled(int $serviceId, string $method): void
    {
        $enabled = DB::table('service_delivery_options')->where('service_id', $serviceId)->orderBy('method')->lockForUpdate()->pluck('method')->all();
        if (! in_array($method, $enabled, true)) {
            throw ValidationException::withMessages(['delivery_method' => $enabled === [] ? 'مدیر باید ابتدا روش تحویل این خدمت را فعال کند.' : 'روش تحویل انتخابی فعال نیست.']);
        }
    }

    public function replace(Service $service, array $methods): array
    {
        return DB::transaction(function () use ($service, $methods) {
            Service::query()->lockForUpdate()->findOrFail($service->id);
            DB::table('service_delivery_options')->where('service_id', $service->id)->delete();
            foreach ($methods as $method) {
                DB::table('service_delivery_options')->insert(['service_id' => $service->id, 'method' => $method]);
            }

            return $this->methods($service->id);
        });
    }
}
