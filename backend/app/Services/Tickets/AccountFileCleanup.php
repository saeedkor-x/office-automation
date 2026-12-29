<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use App\Jobs\CleanDeletedAccountFiles;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

final class AccountFileCleanup
{
    public const QUEUE = 'ticket-file-cleanup';

    public function record(Connection $database, string $disk, array $paths, int $owner): void
    {
        if ($database->transactionLevel() < 1 || ! app()->bound(Encrypter::class)) {
            throw new ServiceUnavailableHttpException(null, 'ثبت ایمن پاک‌سازی فایل در دسترس نیست.');
        }

        // Bind to the exact open transaction even if the application's worker
        // normally uses sync, Redis or a different database connection.
        if ($database->getDriverName() !== 'sqlite') {
            $engine = in_array($database->getDriverName(), ['mysql', 'mariadb'], true)
                ? $database->selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$database->getTablePrefix().'jobs'], false)?->engine
                : null;
            if (strtolower((string) $engine) !== 'innodb') {
                throw new ServiceUnavailableHttpException(null, 'جدول تراکنشی صف پاک‌سازی در دسترس نیست.');
            }
        }
        $queue = new DatabaseQueue($database, 'jobs', self::QUEUE);
        $queue->setContainer(app());
        $queue->setConnectionName('database');
        foreach (array_chunk($paths, 200) as $batch) {
            $job = new CleanDeletedAccountFiles($disk, $batch);
            try {
                $id = $queue->push($job->beforeCommit());
                if (! $id || ! $database->table('jobs')->useWritePdo()->where('queue', self::QUEUE)->where('id', $id)->exists()) {
                    throw new \RuntimeException('Cleanup job was not persisted.');
                }
            } catch (Throwable) {
                throw new ServiceUnavailableHttpException(null, 'ثبت کار پاک‌سازی ممکن نشد؛ حذف حساب انجام نشد.');
            }
            $database->afterCommit(function () use ($database, $job, $id, $owner, $disk, $batch) {
                try {
                    $job->handle();
                    $database->table('jobs')->where('queue', self::QUEUE)->whereNull('reserved_at')->where('id', $id)->delete();
                } catch (Throwable) {
                    // The encrypted row remains available to the recovery worker.
                    Log::warning('Some files belonging to a deleted user could not be removed.', [
                        'user_id' => $owner, 'disk' => $disk, 'file_count' => count($batch),
                    ]);
                }
            });
        }
    }
}
