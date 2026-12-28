<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;

/** Compatibility consumer for payloads queued before Tickets v1. */
final class SendAdminTicketSmsJob implements ShouldQueue
{
    public function __unserialize(array $payload): void {}

    public function handle(): void {}
}
