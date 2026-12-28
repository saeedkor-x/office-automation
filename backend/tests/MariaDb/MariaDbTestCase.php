<?php

declare(strict_types=1);

namespace Tests\MariaDb;

use App\Models\Category;
use App\Models\Service;
use App\Models\ServiceSubmission;
use App\Models\User;
use App\Services\ServiceCatalogManager;
use App\Services\Tickets\DeliveryOptions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PDO;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

abstract class MariaDbTestCase extends TestCase
{
    /** @var list<int> */
    protected array $createdCategoryIds = [];

    /** @var list<int> */
    protected array $createdServiceIds = [];

    /** @var list<int> */
    protected array $createdVersionIds = [];

    /** @var list<int> */
    protected array $createdSubmissionIds = [];

    /** @var list<int> */
    protected array $createdUserIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $expectedDatabase = getenv('SERVICES_MARIADB_TEST_DATABASE');

        $this->assertIsString($expectedDatabase);
        $this->assertSame('mariadb', config('database.default'));
        $this->assertSame($expectedDatabase, DB::connection()->getDatabaseName());
        $this->assertNotSame('pishkhan_db', strtolower((string) DB::connection()->getDatabaseName()));

        foreach ([
            'users',
            'categories',
            'services',
            'category_service',
            'service_form_versions',
            'service_form_fields',
            'service_submissions',
            'service_submission_answers',
            'service_submission_files',
        ] as $table) {
            if (! Schema::hasTable($table)) {
                $this->fail(
                    "Missing table [{$table}] in isolated MariaDB test database [{$expectedDatabase}]. "
                    .'Prepare it with migrations before running the opt-in MariaDB suite.'
                );
            }
        }

        Storage::fake('local');
        config([
            'service_submissions.rate_limit.max_attempts' => 10,
            'service_submissions.rate_limit.decay_minutes' => 1,
            'service_submissions.weekly_limit' => 30,
            'service_submissions.limits.max_files_per_field' => 20,
            'service_submissions.limits.max_files_per_submission' => 50,
        ]);
    }

    protected function tearDown(): void
    {
        $cleanupFailure = null;

        try {
            $this->cleanupCreatedRows();
        } catch (Throwable $exception) {
            $cleanupFailure = $exception;
        }

        try {
            parent::tearDown();
        } finally {
            if ($cleanupFailure !== null) {
                throw $cleanupFailure;
            }
        }
    }

    protected function createTestUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $this->createdUserIds[] = (int) $user->getKey();

        return $user;
    }

    protected function createTestCategory(array $attributes = []): Category
    {
        $category = Category::create(array_merge([
            'title' => 'MariaDB Test Category',
            'is_active' => true,
        ], $attributes));
        $this->createdCategoryIds[] = (int) $category->getKey();

        return $category;
    }

    /**
     * @param  list<int>  $categoryIds
     * @param  list<array<string, mixed>>  $fields
     */
    protected function createTestService(array $categoryIds, array $fields, array $attributes = []): Service
    {
        $service = app(ServiceCatalogManager::class)->create(
            array_merge([
                'title' => 'MariaDB Test Service',
                'is_active' => true,
                'category_ids' => $categoryIds,
            ], $attributes),
            $fields,
            null
        );

        app(DeliveryOptions::class)->replace($service, ['online']);
        $this->trackService($service);

        return $service;
    }

    protected function trackService(Service $service): void
    {
        $this->createdServiceIds[] = (int) $service->getKey();

        foreach ($service->formVersions()->pluck('id') as $versionId) {
            $this->createdVersionIds[] = (int) $versionId;
        }
    }

    protected function trackVersion(int $versionId): void
    {
        $this->createdVersionIds[] = $versionId;
    }

    protected function trackSubmission(ServiceSubmission $submission): void
    {
        $this->createdSubmissionIds[] = (int) $submission->getKey();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function fieldDefinition(string $key, array $overrides = []): array
    {
        return array_merge([
            'key' => $key,
            'label' => ucfirst(str_replace('_', ' ', $key)),
            'type' => 'text',
            'is_required' => true,
        ], $overrides);
    }

    protected function fakePng(string $name = 'image.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
            )
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function startWorker(array $payload, string $markerPath): Process
    {
        $payload['marker'] = $markerPath;
        $encoded = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));

        $environment = [];

        foreach (getenv() as $key => $value) {
            if (is_string($value)) {
                $environment[$key] = $value;
            }
        }

        $environment['SERVICES_MARIADB_OPT_IN'] = '1';
        $environment['SERVICES_MARIADB_TEST_DATABASE'] = (string) getenv('SERVICES_MARIADB_TEST_DATABASE');
        $environment['SERVICES_MARIADB_TEST_HOST'] = (string) getenv('SERVICES_MARIADB_TEST_HOST');
        $environment['SERVICES_MARIADB_TEST_PORT'] = (string) getenv('SERVICES_MARIADB_TEST_PORT');
        $environment['SERVICES_MARIADB_TEST_USERNAME'] = (string) getenv('SERVICES_MARIADB_TEST_USERNAME');
        $environment['SERVICES_MARIADB_TEST_PASSWORD'] = (string) getenv('SERVICES_MARIADB_TEST_PASSWORD');
        $environment['SERVICE_SUBMISSION_WEEKLY_LIMIT'] = (string) config('service_submissions.weekly_limit');

        $process = new Process(
            [PHP_BINARY, base_path('tests/MariaDb/worker.php'), $encoded],
            base_path(),
            $environment,
            null,
            30
        );

        $process->start();

        return $process;
    }

    /**
     * Wait until the worker has reached the intended InnoDB row-lock wait.
     *
     * A time-based sleep would be racy: the parent could commit before the
     * worker even issues its locking SELECT. The worker writes its MySQL
     * connection id to the marker after connecting, and the parent polls
     * SHOW ENGINE INNODB STATUS until that connection's transaction block is
     * in LOCK WAIT.
     *
     * The status check deliberately uses a separate, read-only PDO connection
     * and SHOW ENGINE INNODB STATUS rather than information_schema.INNODB_TRX.
     * On MariaDB 10.4, querying INNODB_TRX from another session can omit a
     * blocked read-only transaction even though SHOW ENGINE INNODB STATUS
     * reports it as LOCK WAIT.
     */
    protected function waitForWorkerLockWait(Process $process, string $markerPath, float $timeoutSeconds = 10.0): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $connectionId = null;
        $statusPdo = $this->statusConnection();

        try {
            while (true) {
                if (is_file($markerPath)) {
                    $rawMarker = @file_get_contents($markerPath);

                    if (is_string($rawMarker) && $rawMarker !== '') {
                        $decodedMarker = json_decode($rawMarker, true);

                        if (is_array($decodedMarker) && isset($decodedMarker['connection_id'])) {
                            $connectionId = (int) $decodedMarker['connection_id'];
                        }
                    }
                }

                if ($connectionId !== null && $connectionId > 0) {
                    $engineStatus = (string) ($statusPdo->query('SHOW ENGINE INNODB STATUS')->fetch()['Status'] ?? '');

                    foreach (preg_split('/^---TRANSACTION/m', $engineStatus) ?: [] as $transactionBlock) {
                        if (preg_match('/MySQL thread id '.$connectionId.',/', $transactionBlock) === 1
                            && preg_match('/\bLOCK WAIT\b/', $transactionBlock) === 1) {
                            return;
                        }
                    }
                }

                if (! $process->isRunning()) {
                    $this->fail(
                        'MariaDB worker exited before reaching the row-lock wait. '
                        .'stderr: '.$process->getErrorOutput()
                        .' stdout: '.$process->getOutput()
                    );
                }

                if (microtime(true) > $deadline) {
                    $processState = $connectionId !== null && $connectionId > 0
                        ? $statusPdo->query(
                            'SELECT STATE AS process_state, INFO AS process_info FROM information_schema.PROCESSLIST WHERE ID = '.(int) $connectionId
                        )->fetch()
                        : null;
                    $engineStatus = (string) ($statusPdo->query('SHOW ENGINE INNODB STATUS')->fetch()['Status'] ?? '');
                    $transactionsSection = str_contains($engineStatus, 'TRANSACTIONS')
                        ? substr($engineStatus, strpos($engineStatus, 'TRANSACTIONS'), 2500)
                        : substr($engineStatus, 0, 2500);

                    $this->fail(
                        'Timed out waiting for MariaDB worker to enter LOCK WAIT. '
                        .'connection_id='.var_export($connectionId, true)
                        .' process_state='.json_encode($processState)
                        .' engine='.$transactionsSection
                        .' marker='.(is_file($markerPath) ? (string) @file_get_contents($markerPath) : 'missing')
                    );
                }

                usleep(25_000);
            }
        } finally {
            $statusPdo = null;
        }
    }

    private function statusConnection(): PDO
    {
        $config = config('database.connections.mariadb');
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'] ?? '127.0.0.1',
            $config['port'] ?? 3306,
            $config['database'],
            $config['charset'] ?? 'utf8mb4'
        );

        return new PDO(
            $dsn,
            $config['username'] ?? null,
            $config['password'] ?? null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeWorkerOutput(Process $process): array
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", trim($process->getOutput()))),
            static fn (string $line): bool => $line !== ''
        ));

        $lastLine = $lines === [] ? '' : (string) end($lines);

        try {
            $decoded = json_decode($lastLine, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->fail(
                'Worker did not return JSON. exit='.$process->getExitCode()
                .' stdout='.$process->getOutput()
                .' stderr='.$process->getErrorOutput()
            );
        }

        $this->assertIsArray($decoded);

        return $decoded;
    }

    protected function cleanupCreatedRows(): void
    {
        if (! function_exists('app') || ! app()->bound('db')) {
            return;
        }

        $serviceIds = array_values(array_unique(array_filter($this->createdServiceIds)));
        $versionIds = array_values(array_unique(array_filter($this->createdVersionIds)));

        if ($serviceIds !== []) {
            $serviceVersionIds = DB::table('service_form_versions')
                ->whereIn('service_id', $serviceIds)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
            $versionIds = array_values(array_unique(array_merge($versionIds, $serviceVersionIds)));
        }

        $submissionIds = array_values(array_unique(array_filter($this->createdSubmissionIds)));

        if ($serviceIds !== []) {
            $serviceSubmissionIds = DB::table('service_submissions')
                ->whereIn('service_id', $serviceIds)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
            $submissionIds = array_values(array_unique(array_merge($submissionIds, $serviceSubmissionIds)));
        }

        if ($versionIds !== []) {
            $fieldIds = DB::table('service_form_fields')
                ->whereIn('form_version_id', $versionIds)
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($fieldIds !== []) {
                // A submission created by a failed concurrency worker can be
                // removed before its fields are removed (field FK is RESTRICT).
                $submissionIds = array_values(array_unique(array_merge(
                    $submissionIds,
                    DB::table('service_submission_answers')->whereIn('field_id', $fieldIds)->pluck('submission_id')->map(static fn (mixed $id): int => (int) $id)->all(),
                    DB::table('service_submission_files')->whereIn('field_id', $fieldIds)->pluck('submission_id')->map(static fn (mixed $id): int => (int) $id)->all()
                )));
            }
        } else {
            $fieldIds = [];
        }

        if ($submissionIds !== []) {
            DB::table('service_submission_files')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('service_submission_answers')->whereIn('submission_id', $submissionIds)->delete();
            DB::table('service_submissions')->whereIn('id', $submissionIds)->delete();
        }

        if ($versionIds !== []) {
            $fieldIds = array_values(array_unique(array_merge(
                $fieldIds,
                DB::table('service_form_fields')->whereIn('form_version_id', $versionIds)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all()
            )));

            if ($fieldIds !== []) {
                DB::table('service_form_fields')->whereIn('id', $fieldIds)->delete();
            }

            DB::table('service_form_versions')->whereIn('id', $versionIds)->delete();
        }

        $categoryIds = array_values(array_unique(array_filter($this->createdCategoryIds)));

        if ($serviceIds !== [] || $categoryIds !== []) {
            $pivot = DB::table('category_service');

            if ($serviceIds !== []) {
                $pivot->whereIn('service_id', $serviceIds);
            }

            if ($categoryIds !== []) {
                $pivot->orWhereIn('category_id', $categoryIds);
            }

            $pivot->delete();
        }

        if ($serviceIds !== []) {
            DB::table('services')->whereIn('id', $serviceIds)->delete();
        }

        if ($categoryIds !== []) {
            DB::table('categories')->whereIn('id', $categoryIds)->delete();
        }

        $userIds = array_values(array_unique(array_filter($this->createdUserIds)));

        if ($userIds !== []) {
            DB::table('service_submissions')->whereIn('user_id', $userIds)->delete();
            DB::table('users')->whereIn('id', $userIds)->delete();
        }
    }
}
