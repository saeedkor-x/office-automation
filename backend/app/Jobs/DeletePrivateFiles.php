<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class DeletePrivateFiles implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(private array $paths, private string $disk = 'local') {}

    public static function attempt(array $paths, ?int $userId = null, string $disk = 'local'): void
    {
        if (! $paths) {
            return;
        }
        try {
            (new self($paths, $disk))->handle();
        } catch (Throwable) {
            Log::warning('Some files belonging to a deleted user could not be removed.', ['user_id' => $userId, 'disk' => $disk, 'file_count' => count($paths)]);
            if (config('queue.default') !== 'sync') {
                try {
                    self::dispatch($paths, $disk);
                } catch (Throwable) {
                    Log::error('Unable to enqueue private file cleanup.');
                }
            }
        }
    }

    public function handle(): void
    {
        if (! Storage::disk($this->disk)->delete($this->paths)) {
            throw new RuntimeException('Private file cleanup failed.');
        }
    }
}
