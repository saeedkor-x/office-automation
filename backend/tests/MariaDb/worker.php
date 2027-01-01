<?php

declare(strict_types=1);

use App\Exceptions\ServiceSubmissionWeeklyLimitException;
use App\Models\Service;
use App\Models\ServiceFormVersion;
use App\Models\User;
use App\Services\ServiceCatalogManager;
use App\Services\ServiceSubmissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/bootstrap.php';

$backend = dirname(__DIR__, 2);
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$rawPayload = $argv[1] ?? '';
$decoded = base64_decode($rawPayload, true);

if ($decoded === false) {
    fwrite(STDERR, "Invalid worker payload.\n");
    exit(1);
}

/** @var array<string, mixed> $payload */
$payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);

$marker = $payload['marker'] ?? null;

if (is_string($marker) && $marker !== '') {
    $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    file_put_contents($marker, json_encode([
        'connection_id' => $connectionId,
        'pid' => getmypid(),
    ], JSON_THROW_ON_ERROR));
}

// The parent parses only the final JSON line from stdout.
try {
    $task = (string) ($payload['task'] ?? '');

    if (in_array($task, ['ticket_http', 'announcement_http'], true)) {
        $identity = DB::selectOne('select database() as db, @@datadir as dir, @@bind_address as addr');
        if ($identity->db !== getenv('SERVICES_MARIADB_TEST_DATABASE') || $identity->addr !== '127.0.0.1' || ! getenv('TICKETS_TEST_DATADIR') || ! realpath(getenv('TICKETS_TEST_DATADIR')) || realpath($identity->dir) !== realpath(getenv('TICKETS_TEST_DATADIR'))) {
            throw new LogicException('Expected disposable Tickets server.');
        }
        config(['session.driver' => 'database', 'session.connection' => DB::getDefaultConnection()]);
        Auth::guard('sanctum')->setUser(User::findOrFail($payload['actor']));
        $request = Request::create($payload['uri'], $payload['method'], [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($payload['body'], JSON_THROW_ON_ERROR));
        $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
        $body = json_decode($response->getContent(), true);
        if ($task === 'announcement_http') {
            echo json_encode(['status' => $response->getStatusCode(), 'code' => $body['code'] ?? null,
                'id' => $body['data']['id'] ?? null, 'database' => $identity->db], JSON_THROW_ON_ERROR);
            exit(0);
        }
        echo json_encode(['status' => $response->getStatusCode(), 'code' => $body['code'] ?? null, 'database' => $identity->db,
            'closure' => array_intersect_key($body ?? [], array_flip(['status', 'closure_kind', 'current_version'])),
            'extra_fields' => count(array_diff(array_keys($body ?? []), ['status', 'closure_kind', 'current_version', 'code', 'message'])),
            'contains_private_reason' => str_contains($response->getContent(), 'Synthetic private handover note'),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }
    if ($task === 'submit') {
        $service = Service::query()->findOrFail((int) $payload['service_id']);
        $version = ServiceFormVersion::query()->findOrFail((int) $payload['version_id']);
        $user = User::query()->findOrFail((int) $payload['user_id']);
        $answers = is_array($payload['answers'] ?? null) ? $payload['answers'] : [];

        $submission = app(ServiceSubmissionService::class)->submit(
            $user,
            $service,
            $version,
            $answers,
            [],
            'online',
        );

        echo json_encode([
            'outcome' => 'created',
            'submission_id' => $submission->getKey(),
            'database' => DB::connection()->getDatabaseName(),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($task === 'update_service_categories') {
        $service = Service::query()->findOrFail((int) $payload['service_id']);
        $categoryIds = array_map('intval', is_array($payload['category_ids'] ?? null) ? $payload['category_ids'] : []);

        $updated = app(ServiceCatalogManager::class)->update(
            $service,
            ['category_ids' => $categoryIds],
            null
        );

        echo json_encode([
            'outcome' => 'updated',
            'service_id' => $updated->getKey(),
            'category_ids' => $updated->categories->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'database' => DB::connection()->getDatabaseName(),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    throw new InvalidArgumentException('Unknown worker task: '.$task);
} catch (ServiceSubmissionWeeklyLimitException $exception) {
    echo json_encode([
        'outcome' => 'quota_exceeded',
        'status' => 429,
        'limit' => $exception->limit,
        'message' => $exception->getMessage(),
        'database' => DB::connection()->getDatabaseName(),
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (ValidationException $exception) {
    echo json_encode([
        'outcome' => 'validation_error',
        'errors' => $exception->errors(),
        'database' => DB::connection()->getDatabaseName(),
    ], JSON_THROW_ON_ERROR);
    exit(0);
} catch (Throwable $exception) {
    echo json_encode([
        'outcome' => 'exception',
        'class' => $exception::class,
        'message' => $exception->getMessage(),
        'database' => DB::connection()->getDatabaseName(),
    ], JSON_THROW_ON_ERROR);
    exit(1);
}
