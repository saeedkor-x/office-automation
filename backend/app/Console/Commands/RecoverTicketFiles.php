<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Tickets\AccountFileCleanup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RecoverTicketFiles extends Command
{
    protected $signature = 'tickets:recover-files';

    protected $description = 'Process pending encrypted account-file cleanup on the application database';

    public function handle(): int
    {
        // Only this CLI process gets this connection. The default queue and
        // its consumers retain their own connection, table and queue settings.
        config(['queue.connections.ticket-file-recovery' => [
            'driver' => 'database', 'connection' => DB::getDefaultConnection(), 'table' => 'jobs',
            'queue' => AccountFileCleanup::QUEUE, 'retry_after' => 120, 'after_commit' => false,
        ]]);

        return $this->call('queue:work', [
            'connection' => 'ticket-file-recovery', '--queue' => AccountFileCleanup::QUEUE,
            '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 60,
        ]);
    }
}
