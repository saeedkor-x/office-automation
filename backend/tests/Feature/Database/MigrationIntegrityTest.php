<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MigrationIntegrityTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------------
    // Users upgrade migration
    // ---------------------------------------------------------------------

    public function test_users_upgrade_accepts_an_existing_compatible_admin_marker(): void
    {
        $this->runUsersUpgrade();

        $this->assertTrue(Schema::hasColumn('users', 'admin_marker'));
        $this->assertTrue($this->hasSingleColumnUniqueIndex('users', 'admin_marker'));
    }

    public function test_users_upgrade_adds_a_missing_admin_marker_with_a_unique_index(): void
    {
        $this->dropColumn('users', 'admin_marker');

        $this->assertFalse(Schema::hasColumn('users', 'admin_marker'));

        $this->runUsersUpgrade();

        $this->assertTrue(Schema::hasColumn('users', 'admin_marker'));
        $this->assertTrue($this->hasSingleColumnUniqueIndex('users', 'admin_marker'));
    }

    public function test_users_upgrade_rejects_an_admin_marker_without_a_unique_index(): void
    {
        $this->dropIndexOn('users', 'admin_marker');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('single-column UNIQUE index');

        $this->runUsersUpgrade();
    }

    public function test_users_upgrade_rejects_an_incompatible_admin_marker_definition(): void
    {
        $this->dropColumn('users', 'admin_marker');

        Schema::table('users', function (Blueprint $table): void {
            $table->string('admin_marker')->nullable()->unique();
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('incompatible type');

        $this->runUsersUpgrade();
    }

    public function test_users_upgrade_rejects_unknown_roles_before_modifying_the_schema(): void
    {
        $this->dropColumn('users', 'is_active');
        $this->dropColumn('users', 'admin_marker');

        // The test schema represents the enum as a SQLite CHECK constraint.
        // Bypass it so the migration's own data validation is what rejects the
        // unknown value.
        DB::statement('PRAGMA ignore_check_constraints = ON');

        try {
            DB::table('users')->insert([
                'name' => 'Unknown Role',
                'phone' => '09120000001',
                'role' => 'superadmin',
                'password' => Hash::make('password123'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('PRAGMA ignore_check_constraints = OFF');
        }

        try {
            $this->runUsersUpgrade();
            $this->fail('Expected the users upgrade to reject unknown role values.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unknown role values', $exception->getMessage());
        }

        // Preflight failed, so no schema modification may have run.
        $this->assertFalse(Schema::hasColumn('users', 'is_active'));
        $this->assertFalse(Schema::hasColumn('users', 'admin_marker'));
    }

    public function test_users_upgrade_rejects_multiple_admins_before_modifying_the_schema(): void
    {
        $this->dropColumn('users', 'is_active');

        DB::table('users')->insert([
            [
                'name' => 'Admin One',
                'phone' => '09120000002',
                'role' => 'admin',
                'password' => Hash::make('password123'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Admin Two',
                'phone' => '09120000003',
                'role' => 'admin',
                'password' => Hash::make('password123'),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        try {
            $this->runUsersUpgrade();
            $this->fail('Expected the users upgrade to reject multiple admins.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('More than one admin', $exception->getMessage());
        }

        // Preflight failed, so no schema modification may have run.
        $this->assertFalse(Schema::hasColumn('users', 'is_active'));
    }

    // ---------------------------------------------------------------------
    // Sessions migration
    // ---------------------------------------------------------------------

    public function test_sessions_migration_accepts_a_compatible_table(): void
    {
        $this->runSessionsUpgrade();

        $this->assertTrue(Schema::hasTable('sessions'));
    }

    public function test_sessions_migration_rejects_a_table_missing_a_required_column(): void
    {
        $this->dropColumn('sessions', 'user_agent');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('user_agent');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_an_id_without_uniqueness(): void
    {
        Schema::drop('sessions');

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id', 191);
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('UNIQUE index on id');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_a_table_without_a_user_id_index(): void
    {
        $this->dropIndexOn('sessions', 'user_id');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('index starting with user_id');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_a_table_without_a_last_activity_index(): void
    {
        $this->dropIndexOn('sessions', 'last_activity');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('index starting with last_activity');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_a_nullable_payload(): void
    {
        Schema::table('sessions', function (Blueprint $table): void {
            $table->longText('payload')->nullable()->change();
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sessions.payload column must be not nullable');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_an_id_shorter_than_forty_characters(): void
    {
        $this->createSessionsTable(idLength: 20);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sessions.id column must hold at least 40 characters');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_rejects_an_ip_address_shorter_than_forty_five_characters(): void
    {
        $this->createSessionsTable(ipLength: 15);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sessions.ip_address column must hold at least 45 characters');

        $this->runSessionsUpgrade();
    }

    public function test_sessions_migration_validation_is_non_destructive(): void
    {
        $this->createSessionsTable(idLength: 20);

        DB::table('sessions')->insert([
            'id' => 'existing-session',
            'user_id' => null,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => time(),
        ]);

        try {
            $this->runSessionsUpgrade();
            $this->fail('Expected the sessions upgrade to reject a short id column.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('sessions.id column must hold at least 40 characters', $exception->getMessage());
        }

        $this->assertDatabaseHas('sessions', ['id' => 'existing-session']);
        $this->assertSame('varchar(20)', strtolower((string) $this->column('sessions', 'id')['type']));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function runUsersUpgrade(): void
    {
        $migration = require base_path('database/migrations/2026_12_07_000000_upgrade_users_table_for_authentication.php');
        $migration->up();
    }

    private function runSessionsUpgrade(): void
    {
        $migration = require base_path('database/migrations/2026_12_07_000001_create_sessions_table.php');
        $migration->up();
    }

    private function createSessionsTable(int $idLength = 191, int $ipLength = 45): void
    {
        Schema::drop('sessions');

        // Use raw SQL because Laravel's SQLite grammar drops string lengths.
        // The raw definitions let the migration's length checks be exercised.
        DB::statement(sprintf(
            'CREATE TABLE sessions (id VARCHAR(%d) NOT NULL PRIMARY KEY, user_id INTEGER NULL, ip_address VARCHAR(%d) NULL, user_agent TEXT NULL, payload TEXT NOT NULL, last_activity INTEGER NOT NULL)',
            $idLength,
            $ipLength
        ));

        DB::statement('CREATE INDEX sessions_user_id_index ON sessions (user_id)');
        DB::statement('CREATE INDEX sessions_last_activity_index ON sessions (last_activity)');
    }

    /**
     * @return array{name: string, type_name: string, type: string, nullable: bool, default: mixed}|null
     */
    private function column(string $table, string $column): ?array
    {
        foreach (Schema::getColumns($table) as $definition) {
            if (strcasecmp($definition['name'], $column) === 0) {
                return $definition;
            }
        }

        return null;
    }

    private function dropColumn(string $table, string $column): void
    {
        // SQLite refuses to drop an indexed column, so remove the supporting
        // indexes first. This mirrors what a production operator would have to
        // do as well before re-running the migration.
        $this->dropIndexOn($table, $column);

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropColumn($column);
        });
    }

    private function dropIndexOn(string $table, string $column): void
    {
        $column = strtolower($column);

        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary']) {
                continue;
            }

            $columns = array_map('strtolower', $index['columns']);

            if (in_array($column, $columns, true)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                    $blueprint->dropIndex($index['name']);
                });
            }
        }
    }

    private function hasSingleColumnUniqueIndex(string $table, string $column): bool
    {
        $column = strtolower($column);

        foreach (Schema::getIndexes($table) as $index) {
            if (! $index['unique']) {
                continue;
            }

            if (array_map('strtolower', $index['columns']) === [$column]) {
                return true;
            }
        }

        return false;
    }
}
