<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Columns required by Laravel's database session driver and by
     * App\Services\UserSessionManager.
     *
     * @var list<string>
     */
    private const REQUIRED_COLUMNS = [
        'id',
        'user_id',
        'ip_address',
        'user_agent',
        'payload',
        'last_activity',
    ];

    /**
     * @var list<string>
     */
    private const STRING_TYPES = ['varchar', 'char', 'string'];

    /**
     * Text types with enough capacity for Laravel's session storage. TINYTEXT
     * (255 bytes) is deliberately excluded.
     *
     * @var list<string>
     */
    private const TEXT_TYPES = ['text', 'mediumtext', 'longtext', 'clob'];

    /**
     * Integer column types mapped to their relative storage capacity.
     *
     * @var array<string, int>
     */
    private const INTEGER_CAPACITY = [
        'tinyint' => 1,
        'smallint' => 2,
        'int2' => 2,
        'mediumint' => 3,
        'int' => 4,
        'integer' => 4,
        'int4' => 4,
        'serial' => 4,
        'bigint' => 5,
        'int8' => 5,
    ];

    /**
     * @var list<string>
     */
    private const INTEGER_TYPES = [
        'integer',
        'int',
        'tinyint',
        'smallint',
        'mediumint',
        'bigint',
        'int2',
        'int4',
        'int8',
        'serial',
    ];

    public function up(): void
    {
        if (Schema::hasTable('sessions')) {
            $this->assertSessionsTableIsCompatible();

            return;
        }

        Schema::create('sessions', function (Blueprint $table): void {
            // Laravel session IDs are 40 characters, so 191 is enough. Keeping
            // the primary key at 191 characters also fits the legacy 767-byte
            // InnoDB index limit under utf8mb4 (191 * 4 = 764 bytes).
            $table->string('id', 191)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        // Intentionally non-destructive. An equivalent sessions table may have
        // been created by an earlier base migration, and dropping it could
        // remove live sessions. The table is safe to leave in place.
    }

    private function assertSessionsTableIsCompatible(): void
    {
        $columns = $this->columns('sessions');

        $missing = array_values(array_filter(
            self::REQUIRED_COLUMNS,
            fn (string $column): bool => ! array_key_exists($column, $columns)
        ));

        if ($missing !== []) {
            throw new RuntimeException(
                'The existing sessions table is missing required columns: '.implode(', ', $missing).'. Reconcile it before running this migration.'
            );
        }

        $this->assertMinimumStringLength($columns['id'], 'id', 40, nullable: false);
        $this->assertMinimumStringLength($columns['ip_address'], 'ip_address', 45, nullable: true);
        $this->assertUserAgentColumn($columns['user_agent']);
        $this->assertPayloadColumn($columns['payload']);
        $this->assertUserIdColumn($columns['user_id']);
        $this->assertColumnShape($columns['last_activity'], 'last_activity', self::INTEGER_TYPES, nullable: false);

        $indexes = Schema::getIndexes('sessions');

        if (! $this->hasSingleColumnUniqueIndex($indexes, 'id')) {
            throw new RuntimeException(
                'The existing sessions table does not have a primary key or single-column UNIQUE index on id. Laravel cannot store sessions safely without it.'
            );
        }

        if (! $this->hasIndexStartingWith($indexes, 'user_id')) {
            throw new RuntimeException(
                'The existing sessions table has no index starting with user_id. Session invalidation and Laravel session queries require it.'
            );
        }

        if (! $this->hasIndexStartingWith($indexes, 'last_activity')) {
            throw new RuntimeException(
                'The existing sessions table has no index starting with last_activity. Laravel session garbage collection requires it.'
            );
        }
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool}  $column
     * @param  list<string>  $allowedTypes
     */
    private function assertColumnShape(array $column, string $name, array $allowedTypes, bool $nullable): void
    {
        $type = strtolower((string) $column['type_name']);

        if (! in_array($type, $allowedTypes, true)) {
            throw new RuntimeException(
                "The existing sessions.{$name} column has an incompatible type [{$column['type']}]. Reconcile the sessions table before running this migration."
            );
        }

        if ($column['nullable'] !== $nullable) {
            $expected = $nullable ? 'nullable' : 'not nullable';

            throw new RuntimeException(
                "The existing sessions.{$name} column must be {$expected}. Reconcile the sessions table before running this migration."
            );
        }
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool}  $column
     */
    private function assertMinimumStringLength(array $column, string $name, int $minimum, bool $nullable): void
    {
        $this->assertColumnShape($column, $name, self::STRING_TYPES, $nullable);

        $length = $this->declaredLength($column);

        if ($length === null) {
            // SQLite stores VARCHAR without a length because it never
            // enforces declared string lengths. A missing length is therefore
            // not a capacity limitation on that driver.
            if ($this->isSqlite()) {
                return;
            }

            throw new RuntimeException(
                "The length of the existing sessions.{$name} column could not be determined from [{$column['type']}]. Reconcile the sessions table before running this migration."
            );
        }

        if ($length < $minimum) {
            throw new RuntimeException(
                "The existing sessions.{$name} column must hold at least {$minimum} characters; [{$column['type']}] holds {$length}. Reconcile the sessions table before running this migration."
            );
        }
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool}  $column
     */
    private function assertUserAgentColumn(array $column): void
    {
        if ($column['nullable'] !== true) {
            throw new RuntimeException(
                'The existing sessions.user_agent column must be nullable. Reconcile the sessions table before running this migration.'
            );
        }

        $type = strtolower((string) $column['type_name']);

        if (in_array($type, self::TEXT_TYPES, true)) {
            return;
        }

        if (in_array($type, self::STRING_TYPES, true)) {
            $length = $this->declaredLength($column);

            if ($length === null) {
                if ($this->isSqlite()) {
                    return;
                }

                throw new RuntimeException(
                    "The length of the existing sessions.user_agent column could not be determined from [{$column['type']}]. Reconcile the sessions table before running this migration."
                );
            }

            if ($length >= 255) {
                return;
            }

            throw new RuntimeException(
                "The existing sessions.user_agent column must be a text column or hold at least 255 characters; [{$column['type']}] holds {$length}. Reconcile the sessions table before running this migration."
            );
        }

        throw new RuntimeException(
            "The existing sessions.user_agent column has an incompatible type [{$column['type']}]. Laravel expects a text column or a string column of at least 255 characters."
        );
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool}  $column
     */
    private function assertPayloadColumn(array $column): void
    {
        if ($column['nullable'] !== false) {
            throw new RuntimeException(
                'The existing sessions.payload column must be not nullable. Reconcile the sessions table before running this migration.'
            );
        }

        $type = strtolower((string) $column['type_name']);

        if (! in_array($type, self::TEXT_TYPES, true)) {
            throw new RuntimeException(
                "The existing sessions.payload column has an incompatible type [{$column['type']}]. Laravel requires a TEXT, MEDIUMTEXT, LONGTEXT, or CLOB column for the serialized session payload."
            );
        }
    }

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool}  $column
     */
    private function assertUserIdColumn(array $column): void
    {
        $this->assertColumnShape($column, 'user_id', self::INTEGER_TYPES, nullable: true);

        if (! Schema::hasTable('users')) {
            throw new RuntimeException(
                'The users table does not exist, so sessions.user_id compatibility cannot be verified. Run the users migration before this one.'
            );
        }

        $userId = $this->column('users', 'id');

        if ($userId === null) {
            throw new RuntimeException(
                'The users.id column could not be inspected, so sessions.user_id compatibility cannot be verified. Reconcile the schema before running this migration.'
            );
        }

        $userIdType = strtolower((string) $userId['type_name']);

        if (! in_array($userIdType, self::INTEGER_TYPES, true)) {
            throw new RuntimeException(
                "The users.id column has an unsupported type [{$userId['type']}]. sessions.user_id compatibility cannot be verified."
            );
        }

        $userIdCapacity = self::INTEGER_CAPACITY[$userIdType] ?? null;
        $sessionCapacity = self::INTEGER_CAPACITY[strtolower((string) $column['type_name'])] ?? null;

        if ($userIdCapacity === null || $sessionCapacity === null) {
            throw new RuntimeException(
                'The integer capacity of users.id or sessions.user_id could not be determined. Reconcile the schema before running this migration.'
            );
        }

        if ($sessionCapacity < $userIdCapacity) {
            throw new RuntimeException(
                "The existing sessions.user_id column [{$column['type']}] cannot store every users.id value [{$userId['type']}]. Reconcile the sessions table before running this migration."
            );
        }
    }

    /**
     * Extract the declared length from a column definition such as varchar(45).
     *
     * @param  array{type: string}  $column
     */
    private function declaredLength(array $column): ?int
    {
        if (preg_match('/\(\s*(\d+)\s*\)/', strtolower((string) $column['type']), $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    private function isSqlite(): bool
    {
        return Schema::getConnection()->getDriverName() === 'sqlite';
    }

    /**
     * @return array<string, array{name: string, type_name: string, type: string, nullable: bool}>
     */
    private function columns(string $table): array
    {
        $columns = [];

        foreach (Schema::getColumns($table) as $column) {
            $columns[strtolower($column['name'])] = $column;
        }

        return $columns;
    }

    /**
     * @return array{name: string, type_name: string, type: string, nullable: bool}|null
     */
    private function column(string $table, string $column): ?array
    {
        foreach ($this->columns($table) as $definition) {
            if (strcasecmp($definition['name'], $column) === 0) {
                return $definition;
            }
        }

        return null;
    }

    /**
     * @param  list<array{name: string, columns: list<string>, unique: bool, primary: bool}>  $indexes
     */
    private function hasSingleColumnUniqueIndex(array $indexes, string $column): bool
    {
        foreach ($indexes as $index) {
            if (! $index['unique']) {
                continue;
            }

            $columns = array_map('strtolower', $index['columns']);

            if ($columns === [strtolower($column)]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{name: string, columns: list<string>}>  $indexes
     */
    private function hasIndexStartingWith(array $indexes, string $column): bool
    {
        $column = strtolower($column);

        foreach ($indexes as $index) {
            if ($index['columns'] === []) {
                continue;
            }

            if (strtolower((string) $index['columns'][0]) === $column) {
                return true;
            }
        }

        return false;
    }
};
