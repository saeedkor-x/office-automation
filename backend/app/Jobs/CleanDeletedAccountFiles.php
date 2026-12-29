<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class CleanDeletedAccountFiles implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $backoff = 300;

    public function __construct(private string $disk, private array $paths) {}

    public function handle(): void
    {
        try {
            $unreferenced = $this->paths;
            foreach (['service_submission_files', 'ticket_files'] as $table) {
                $live = DB::table($table)->useWritePdo()->where('disk', $this->disk)->whereIn('path', $unreferenced)->pluck('path')->all();
                $unreferenced = array_values(array_diff($unreferenced, $live));
            }
            if (! $unreferenced) {
                return;
            }
            $ok = Storage::disk($this->disk)->delete($unreferenced);
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            throw new RuntimeException('Private file cleanup requires retry.');
        }
    }
}
