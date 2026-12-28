<?php

namespace Database\Factories;

use App\Models\Service;
use App\Models\ServiceSubmission;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TrackingCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Ticket> */
final class TicketFactory extends Factory
{
    protected $model = Ticket::class;

    public function definition(): array
    {
        return ['submission_id' => function () {
            $service = Service::factory()->create();
            $version = $service->formVersions()->create(['version_number' => 1]);

            return ServiceSubmission::create(['service_id' => $service->id, 'user_id' => User::factory()->create()->id, 'form_version_id' => $version->id])->id;
        }, 'tracking_code' => app(TrackingCode::class)->generate(), 'delivery_method' => 'online', 'status' => 'submitted', 'is_paid' => false, 'waiting_for' => 'admin', 'waiting_since' => now('UTC')];
    }
}
