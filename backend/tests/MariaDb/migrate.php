<?php

declare(strict_types=1);

/**
 * Migrate the isolated, opt-in MariaDB test database only.
 *
 * This script does not create a database. It reuses the same strict guard as
 * the MariaDB test suite and refuses to target production/development DBs.
 */

require __DIR__.'/bootstrap.php';

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$backend = dirname(__DIR__, 2);
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expectedDatabase = (string) getenv('SERVICES_MARIADB_TEST_DATABASE');
$actualDatabase = (string) DB::connection()->getDatabaseName();

if ($actualDatabase !== $expectedDatabase || strtolower($actualDatabase) === 'pishkhan_db') {
    fwrite(STDERR, "Refusing to migrate: connected to [{$actualDatabase}] instead of isolated test database [{$expectedDatabase}].\n");
    exit(1);
}

echo "Migrating isolated MariaDB test database: {$actualDatabase}\n";

$exitCode = Artisan::call('migrate', ['--force' => true]);
echo Artisan::output();

exit($exitCode);
