<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\UserSessionManager;
use RuntimeException;
use Tests\TestCase;

class UserSessionManagerTest extends TestCase
{
    public function test_invalidate_all_requires_the_database_session_driver(): void
    {
        config(['session.driver' => 'file']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires the database session driver');

        (new UserSessionManager)->invalidateAll(new User);
    }

    public function test_driver_check_rejects_unsupported_drivers_before_any_work(): void
    {
        config(['session.driver' => 'redis']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database session driver');

        (new UserSessionManager)->ensureDatabaseSessionDriver();
    }

    public function test_session_configuration_check_rejects_unsupported_drivers(): void
    {
        config(['session.driver' => 'cookie']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database session driver');

        (new UserSessionManager)->ensureDatabaseSessionConfiguration();
    }

    public function test_null_session_connection_resolves_to_the_default_connection(): void
    {
        config([
            'session.driver' => 'database',
            'session.connection' => null,
        ]);

        (new UserSessionManager)->ensureDatabaseSessionConfiguration();

        $this->addToAssertionCount(1);
    }

    public function test_matching_explicit_session_connection_is_accepted(): void
    {
        config([
            'session.driver' => 'database',
            'session.connection' => config('database.default'),
        ]);

        (new UserSessionManager)->ensureDatabaseSessionConfiguration();

        $this->addToAssertionCount(1);
    }

    public function test_a_different_effective_session_connection_is_rejected(): void
    {
        $this->useSeparateSessionConnection();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('match the default database connection');

        (new UserSessionManager)->ensureDatabaseSessionConfiguration();
    }

    private function useSeparateSessionConnection(): void
    {
        config([
            'database.connections.session_other' => config('database.connections.sqlite'),
            'session.driver' => 'database',
            'session.connection' => 'session_other',
        ]);
    }
}
