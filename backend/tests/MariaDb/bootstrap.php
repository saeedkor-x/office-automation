<?php

declare(strict_types=1);

/**
 * Bootstrap for the opt-in Services MariaDB integration suite.
 *
 * It refuses to run unless an explicit, isolated test database is configured.
 * It never creates a database and never falls back to the application's
 * default DB_DATABASE (which may be the production/development database).
 */
$backend = dirname(__DIR__, 2);

if (getenv('SERVICES_MARIADB_OPT_IN') !== '1') {
    fwrite(STDERR, "MariaDB Services integration suite is opt-in. Set SERVICES_MARIADB_OPT_IN=1 and an isolated SERVICES_MARIADB_TEST_DATABASE.\n");
    exit(1);
}

$testDatabase = getenv('SERVICES_MARIADB_TEST_DATABASE');

if (! is_string($testDatabase) || $testDatabase === '') {
    fwrite(STDERR, "SERVICES_MARIADB_TEST_DATABASE is required for the MariaDB integration suite.\n");
    exit(1);
}

$nameIsSafe = preg_match('/^[A-Za-z0-9_]+$/', $testDatabase) === 1
    && preg_match('/_(test|testing)$/i', $testDatabase) === 1
    && ! str_contains(strtolower($testDatabase), 'pishkhan_db');

if (! $nameIsSafe) {
    fwrite(STDERR, "Refusing to run MariaDB integration tests: SERVICES_MARIADB_TEST_DATABASE must be an isolated database whose name ends in _test or _testing and does not reference pishkhan_db.\n");
    exit(1);
}

$environment = [
    'APP_ENV' => 'testing',
    'APP_MAINTENANCE_DRIVER' => 'file',
    'BCRYPT_ROUNDS' => '4',
    'BROADCAST_CONNECTION' => 'null',
    'CACHE_STORE' => 'array',
    'DB_CONNECTION' => 'mariadb',
    'DB_HOST' => (string) (getenv('SERVICES_MARIADB_TEST_HOST') ?: '127.0.0.1'),
    'DB_PORT' => (string) (getenv('SERVICES_MARIADB_TEST_PORT') ?: '3306'),
    'DB_DATABASE' => $testDatabase,
    'DB_USERNAME' => (string) (getenv('SERVICES_MARIADB_TEST_USERNAME') ?: 'root'),
    'DB_PASSWORD' => (string) (getenv('SERVICES_MARIADB_TEST_PASSWORD') ?: ''),
    'DB_URL' => '',
    'FILESYSTEM_DISK' => 'local',
    'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'SESSION_DRIVER' => 'array',
];

foreach ($environment as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require_once $backend.'/vendor/autoload.php';
