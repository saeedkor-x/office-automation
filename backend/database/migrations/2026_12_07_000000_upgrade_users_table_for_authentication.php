<?php

use App\Support\EnumDefinition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Role values this migration knows how to migrate.
     *
     * @var list<string>
     */
    private const KNOWN_ROLES = ['customer', 'user', 'admin'];

    /**
     * Column types accepted for users.role. MySQL/MariaDB reports "enum" or
     * "varchar"; SQLite reports "varchar" for an enum column.
     *
     * @var list<string>
     */
    private const ROLE_TYPES = ['enum', 'varchar', 'char', 'string', 'text'];

    /**
     * Integer column types accepted for users.admin_marker. The type name is
     * normalised by Laravel's schema introspection for each driver.
     *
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

    /**
     * The raw users.role column definition, when it was inspected.
     */
    private string $roleDefinition = '';

    /**
     * Whether users.role is an ENUM column.
     */
    private bool $roleIsEnum = false;

    /**
     * The declared members of the users.role ENUM, if any.
     *
     * @var list<string>
     */
    private array $roleEnumMembers = [];

    public function up(): void
    {
        // DDL is not transactional on MySQL/MariaDB, so every check that can
        // be performed against the original schema must run before the first
        // schema modification. Otherwise a failed check could leave a
        // partially upgraded table behind.
        $this->preflight();

        if (! Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('is_active')->default(true)->index();
            });
        }

        if (! Schema::hasColumn('users', 'admin_marker')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unsignedTinyInteger('admin_marker')->nullable()->unique();
            });
        }

        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->convertCustomerRoleToUser();
        }

        DB::table('users')
            ->where('role', 'admin')
            ->whereNull('admin_marker')
            ->update(['admin_marker' => 1]);
    }

    public function down(): void
    {
        // Intentionally non-destructive. The current base users migration owns
        // the is_active and admin_marker columns, and this migration cannot
        // distinguish installations where it added them. The original
        // "customer" role values cannot be reconstructed either. Dropping
        // columns or reverting the enum could break a running installation.
    }

    /**
     * Validate the original schema and data before any DDL runs.
     */
    private function preflight(): void
    {
        if (! Schema::hasTable('users')) {
            throw new RuntimeException(
                'The users table does not exist. Run the base users migration before this authentication upgrade.'
            );
        }

        if (! Schema::hasColumn('users', 'role')) {
            throw new RuntimeException(
                'The users table does not contain a role column. Reconcile the production schema before running this migration.'
            );
        }

        $this->assertRoleColumnIsCompatible();
        $this->assertRoleValuesAreKnown();
        $this->assertAdminMarkerIsCompatible();
        $this->assertAdminMarkerValuesAreKnown();
        $this->assertThereIsAtMostOneAdmin();
    }

    private function assertRoleColumnIsCompatible(): void
    {
        $column = $this->column('users', 'role');

        if ($column === null) {
            throw new RuntimeException(
                'The users.role column could not be inspected. Reconcile the production schema before running this migration.'
            );
        }

        $type = strtolower((string) $column['type_name']);

        if (! in_array($type, self::ROLE_TYPES, true)) {
            throw new RuntimeException(
                "The users.role column has an unsupported type [{$column['type']}]. Expected a string or enum column before this migration can run."
            );
        }

        $this->roleDefinition = (string) $column['type'];
        $this->roleIsEnum = $type === 'enum';

        if (! $this->roleIsEnum) {
            return;
        }

        try {
            $members = EnumDefinition::members($this->roleDefinition);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException(
                'The users.role ENUM definition could not be parsed safely: '.$exception->getMessage().' Reconcile the schema before running this migration.',
                0,
                $exception
            );
        }

        $unsupported = array_values(array_diff($members, self::KNOWN_ROLES));

        if ($unsupported !== []) {
            throw new RuntimeException(
                'The users.role ENUM declares unsupported values: '.implode(', ', $unsupported).'. Only '.implode(', ', self::KNOWN_ROLES).' are supported. Reconcile the schema before running this migration.'
            );
        }

        $this->roleEnumMembers = $members;
    }

    private function assertRoleValuesAreKnown(): void
    {
        $hasUnknownRoles = DB::table('users')
            ->whereNull('role')
            ->orWhereNotIn('role', self::KNOWN_ROLES)
            ->exists();

        if ($hasUnknownRoles) {
            throw new RuntimeException(
                'The users table contains NULL or unknown role values. Expected only: '.implode(', ', self::KNOWN_ROLES).'. Resolve them before running this migration.'
            );
        }
    }

    private function assertAdminMarkerIsCompatible(): void
    {
        // A missing column is fine: this migration creates it with the correct
        // nullable UNIQUE definition.
        if (! Schema::hasColumn('users', 'admin_marker')) {
            return;
        }

        $column = $this->column('users', 'admin_marker');

        if ($column === null) {
            throw new RuntimeException(
                'The users.admin_marker column could not be inspected. Reconcile the production schema before running this migration.'
            );
        }

        $type = strtolower((string) $column['type_name']);

        if (! in_array($type, self::INTEGER_TYPES, true)) {
            throw new RuntimeException(
                "The users.admin_marker column has an incompatible type [{$column['type']}]. It must be an integer column so the nullable single-admin marker works."
            );
        }

        if (! $column['nullable']) {
            throw new RuntimeException(
                'The users.admin_marker column must be nullable so normal users can store NULL.'
            );
        }

        $default = $column['default'];
        // MariaDB/MySQL schema introspection reports an explicit NULL default
        // as the string "NULL" on some Laravel/driver combinations.
        $defaultIsNull = $default === null
            || (is_string($default) && strtoupper(trim($default)) === 'NULL');

        if (! $defaultIsNull) {
            throw new RuntimeException(
                'The users.admin_marker column must default to NULL. A non-NULL default would break normal-user inserts and the single-admin invariant.'
            );
        }

        if (! $this->hasSingleColumnUniqueIndex('users', 'admin_marker')) {
            throw new RuntimeException(
                'The users.admin_marker column must have a single-column UNIQUE index. Without it the single-admin invariant is not enforced by the database.'
            );
        }
    }

    private function assertAdminMarkerValuesAreKnown(): void
    {
        if (! Schema::hasColumn('users', 'admin_marker')) {
            return;
        }

        $hasInconsistentMarker = DB::table('users')
            ->whereNotNull('admin_marker')
            ->where(function ($query): void {
                $query->where('admin_marker', '!=', 1)
                    ->orWhere('role', '!=', 'admin');
            })
            ->exists();

        if ($hasInconsistentMarker) {
            throw new RuntimeException(
                'The users.admin_marker column contains a value other than 1 or marks a non-admin row. Resolve the marker values before running this migration.'
            );
        }
    }

    private function assertThereIsAtMostOneAdmin(): void
    {
        if (DB::table('users')->where('role', 'admin')->count() > 1) {
            throw new RuntimeException(
                'More than one admin exists. Resolve the duplicate admins before running this migration.'
            );
        }
    }

    private function convertCustomerRoleToUser(): void
    {
        // The declared ENUM members were already validated during preflight, so
        // no unsupported value can be dropped by the ALTER statements below.
        $enumContainsCustomer = $this->roleIsEnum && in_array('customer', $this->roleEnumMembers, true);
        $hasCustomerRows = DB::table('users')->where('role', 'customer')->exists();

        if (! $enumContainsCustomer && ! $hasCustomerRows) {
            return;
        }

        // Only touch the enum definition when it actually still references the
        // legacy value. A varchar column with "customer" rows is migrated with
        // a plain data update instead of an unnecessary type change.
        if ($enumContainsCustomer) {
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('customer', 'user', 'admin') NOT NULL DEFAULT 'customer'");
        }

        DB::table('users')->where('role', 'customer')->update(['role' => 'user']);

        if ($this->roleIsEnum) {
            DB::statement("ALTER TABLE `users` MODIFY `role` ENUM('user', 'admin') NOT NULL DEFAULT 'user'");
        }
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

    private function hasSingleColumnUniqueIndex(string $table, string $column): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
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
};
