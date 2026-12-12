<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class UserSessionManager
{
    /**
     * Fail before any sensitive change begins when sessions cannot be
     * invalidated with the configured driver.
     */
    public function ensureDatabaseSessionDriver(): void
    {
        $driver = (string) config('session.driver');

        if ($driver !== 'database') {
            throw new RuntimeException(
                "UserSessionManager requires the database session driver; [{$driver}] is configured."
            );
        }
    }

    /**
     * The application stores users and sessions in one database. Resolve the
     * effective connection the same way Laravel's session manager does, so a
     * null SESSION_CONNECTION is allowed only when it resolves to the default.
     */
    public function ensureDatabaseSessionConfiguration(): void
    {
        $this->ensureDatabaseSessionDriver();

        $default = DB::getDefaultConnection();
        $session = $this->sessionConnection()->getName();

        if ($session !== $default) {
            throw new RuntimeException(
                "UserSessionManager requires the session connection [{$session}] to match the default database connection [{$default}]. Users and sessions must share one database connection."
            );
        }
    }

    public function invalidateAll(User $user): void
    {
        $this->ensureDatabaseSessionConfiguration();

        $this->sessionConnection()
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->delete();
    }

    public function logoutCurrent(Request $request): void
    {
        Auth::guard('web')->logout();

        if (! $request->hasSession()) {
            return;
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Resolve the connection Laravel uses for database sessions.
     */
    private function sessionConnection(): Connection
    {
        return DB::connection(config('session.connection'));
    }
}
