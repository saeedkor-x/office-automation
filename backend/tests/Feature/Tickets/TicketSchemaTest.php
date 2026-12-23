<?php

declare(strict_types=1);

namespace Tests\Feature\Tickets;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TicketSchemaTest extends TestCase
{
    private const TABLES = [
        'service_delivery_options',
        'tickets',
        'ticket_events',
        'ticket_messages',
        'ticket_correction_requests',
        'ticket_correction_items',
        'ticket_correction_grants',
        'ticket_correction_rounds',
        'ticket_correction_values',
        'ticket_results',
        'ticket_files',
    ];

    private const NOW = '2026-12-23 09:00:00';

    private Connection $db;

    public function test_ticket_migrations_install_enforce_constraints_and_roll_back_independently(): void
    {
        $this->db = $this->isolatedConnection();
        $files = glob(database_path('migrations/*.php'));
        sort($files);
        $tickets = array_values(array_filter($files, fn (string $file): bool => preg_match('/^2026_12_22_\d{6}_create_/', basename($file)) === 1));
        $parents = array_values(array_diff($files, $tickets));
        $this->assertCount(11, $tickets);

        $this->command('migrate', ['--path' => $parents, '--realpath' => true]);
        $parentHistory = $this->db->table('migrations')->orderBy('id')->pluck('migration')->all();
        $this->assertSame($this->migrationNames($parents), $parentHistory);
        $parentTables = $this->tableNames();

        $this->command('migrate', ['--path' => $tickets, '--realpath' => true]);
        $this->assertSame([...$parentHistory, ...$this->migrationNames($tickets)], $this->db->table('migrations')->orderBy('id')->pluck('migration')->all());
        $this->assertSame($this->sorted([...$parentTables, ...self::TABLES]), $this->tableNames());
        foreach (['ticket_attachments', 'legacy_tickets', 'legacy_ticket_attachments'] as $obsolete) {
            $this->assertNotContains($obsolete, $this->tableNames());
        }
        foreach ([
            '2026_11_01_103238_create_tickets_table',
            '2026_11_01_103244_create_ticket_attachments_table',
            '2026_12_22_000001_preserve_legacy_ticket_tables',
            '2026_12_22_000002_create_tickets_v1_schema',
        ] as $obsolete) {
            $this->assertFalse($this->db->table('migrations')->where('migration', $obsolete)->exists());
        }

        $this->assertSame([
            'id', 'submission_id', 'tracking_code', 'status', 'delivery_method', 'is_paid', 'started_at',
            'waiting_for', 'waiting_since', 'closed_at', 'closure_kind', 'created_at', 'updated_at',
        ], $this->db->getSchemaBuilder()->getColumnListing('tickets'));
        $this->assertForeignKeys();

        [$user, $actor, $service, $version, $field, $submission] = $this->testTicketRules();
        $this->testMessagesCorrectionsResultsAndFiles($user, $actor, $field);

        $this->command('migrate:rollback', ['--step' => 1]);
        $this->assertSame($this->sorted([...$parentTables, ...array_slice(self::TABLES, 0, 10)]), $this->tableNames());
        $this->assertSame(1, $this->db->table('ticket_results')->count());
        $this->command('migrate', ['--path' => [end($tickets)], '--realpath' => true]);
        $this->assertTrue($this->db->getSchemaBuilder()->hasTable('ticket_files'));

        if ($this->sqlite()) {
            // SQLite's DROP implicitly deletes rows. A populated, RESTRICT
            // self-reference therefore requires removing the fixture replies first.
            $this->reject(fn () => $this->db->getSchemaBuilder()->drop('ticket_messages'), '', 'FOREIGN KEY constraint failed');
            $this->assertTrue($this->db->getSchemaBuilder()->hasTable('ticket_messages'));
            $this->assertSame(1, $this->db->table('ticket_messages')->whereNotNull('reply_to_id')->delete());
        }

        $this->assertSame($this->migrationNames($tickets), $this->db->table('migrations')
            ->where('id', '>', count($parentHistory))->orderBy('id')->pluck('migration')->all());
        $this->command('migrate:rollback', ['--step' => count($tickets)]);
        $this->assertSame($parentTables, $this->tableNames());
        $this->assertSame($parentHistory, $this->db->table('migrations')->orderBy('id')->pluck('migration')->all());
        foreach (['users' => $user, 'services' => $service, 'service_form_versions' => $version, 'service_form_fields' => $field, 'service_submissions' => $submission] as $parent => $id) {
            $this->assertTrue($this->db->table($parent)->where('id', $id)->exists());
        }

        $this->command('migrate', ['--path' => $tickets, '--realpath' => true]);
        $this->assertSame($this->sorted([...$parentTables, ...self::TABLES]), $this->tableNames());
        $this->assertSame([...$parentHistory, ...$this->migrationNames($tickets)], $this->db->table('migrations')->orderBy('id')->pluck('migration')->all());
        $this->assertForeignKeys();
    }

    private function isolatedConnection(): Connection
    {
        $this->assertTrue($this->app->environment('testing'));
        $database = getenv('TICKETS_MARIADB_TEST_DATABASE');
        if ($database === false) {
            $name = 'tickets_schema_sqlite';
            config(["database.connections.{$name}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
                'prefix' => '',
            ]]);
            $db = DB::connection($name);
            $this->assertSame('sqlite', $db->getDriverName());
            $this->assertSame('', $db->selectOne('PRAGMA database_list')->file);
            $this->assertSame(1, (int) $db->scalar('PRAGMA foreign_keys'));
            $this->assertSame(0, (int) $db->scalar('PRAGMA ignore_check_constraints'));
        } else {
            $name = 'tickets_schema_mariadb';
            $current = config('database.connections.mariadb');
            $this->assertMatchesRegularExpression('/^tickets_[a-z0-9_]+_test$/D', $database);
            $this->assertSame($database, $current['database']);
            $this->assertSame('127.0.0.1', $current['host']);
            $this->assertEmpty($current['url']);
            $this->assertEmpty($current['unix_socket']);
            $datadir = getenv('TICKETS_MARIADB_TEST_DATADIR');
            $this->assertNotEmpty($datadir);
            config(["database.connections.{$name}" => $current]);
            $db = DB::connection($name);
            $target = $db->selectOne('SELECT DATABASE() AS db, VERSION() AS version, @@datadir AS dir,
                @@foreign_key_checks AS fks, @@check_constraint_checks AS checks');
            $normalize = fn (string $path): string => strtolower(rtrim(str_replace('\\', '/', $path), '/'));
            $this->assertSame($database, $target->db);
            $this->assertStringContainsString('MariaDB', $target->version);
            $this->assertSame($normalize($datadir), $normalize($target->dir));
            $this->assertSame(1, (int) $target->fks);
            $this->assertSame(1, (int) $target->checks);
        }

        $schema = $db->getDriverName() === 'sqlite' ? 'main' : $db->getDatabaseName();
        $this->assertSame([], $db->getSchemaBuilder()->getTables($schema), 'A new empty database is required.');

        return $db;
    }

    private function testTicketRules(): array
    {
        $user = $this->insert('users', ['name' => 'Test owner', 'phone' => '09120000001', 'password' => 'fixture']);
        $actor = $this->insert('users', ['name' => 'Test actor', 'phone' => '09120000002', 'password' => 'fixture']);
        $service = $this->insert('services', ['title' => 'Test service']);
        $version = $this->insert('service_form_versions', ['service_id' => $service, 'version_number' => 1]);
        $field = $this->insert('service_form_fields', ['form_version_id' => $version, 'key' => 'test', 'label' => 'Test', 'type' => 'text', 'sort_order' => 1]);
        $submission = fn (): int => $this->insert('service_submissions', ['user_id' => $user, 'service_id' => $service, 'form_version_id' => $version]);
        $one = $submission();
        $two = $submission();
        $three = $submission();

        $this->db->table('service_delivery_options')->insert(['service_id' => $service, 'method' => 'online']);
        $this->reject(fn () => $this->db->table('service_delivery_options')->insert(['service_id' => $service, 'method' => 'ONLINE']), 'ck_v1_delivery_method');
        $this->insert('tickets', ['submission_id' => $one, 'tracking_code' => 'PK-SYNTHETIC-1', 'delivery_method' => 'online'], mutable: true);
        $this->insert('tickets', ['submission_id' => $two, 'tracking_code' => 'PK-SYNTHETIC-2', 'delivery_method' => 'in_person'], mutable: true);
        $this->db->table('service_delivery_options')->where('service_id', $service)->delete();

        $ticket = $this->db->table('tickets')->where('submission_id', $one)->first();
        $this->assertSame('online', $ticket->delivery_method);
        $this->assertSame('submitted', $ticket->status);
        $this->assertSame(0, (int) $ticket->is_paid);
        $this->reject(fn () => $this->insert('tickets', ['submission_id' => $one, 'tracking_code' => 'PK-SYNTHETIC-3', 'delivery_method' => 'online'], mutable: true), 'uq_v1_ticket_submission', 'tickets.submission_id');
        $this->reject(fn () => $this->insert('tickets', ['submission_id' => $three, 'tracking_code' => 'PK-SYNTHETIC-1', 'delivery_method' => 'online'], mutable: true), 'uq_v1_ticket_tracking', 'tickets.tracking_code');

        $update = fn (array $values): int => $this->db->table('tickets')->where('id', $ticket->id)->update($values);
        foreach ([
            ['ck_v1_ticket_status', ['status' => 'SUBMITTED']],
            ['ck_v1_ticket_delivery', ['delivery_method' => 'invalid']],
            ['ck_v1_ticket_paid', ['is_paid' => 2]],
            ['ck_v1_ticket_waiting', ['waiting_for' => 'admin']],
            ['ck_v1_ticket_waiting', ['waiting_since' => self::NOW]],
            ['ck_v1_ticket_waiting', ['waiting_for' => 'other', 'waiting_since' => self::NOW]],
            ['ck_v1_ticket_waiting', ['status' => 'rejected', 'closed_at' => self::NOW, 'waiting_for' => 'admin', 'waiting_since' => self::NOW]],
            ['ck_v1_ticket_closed_at', ['status' => 'cancelled']],
            ['ck_v1_ticket_closed_at', ['closed_at' => self::NOW]],
            ['ck_v1_ticket_closure', ['status' => 'closed', 'closed_at' => self::NOW]],
            ['ck_v1_ticket_closure', ['status' => 'closed', 'closed_at' => self::NOW, 'closure_kind' => 'in_person']],
            ['ck_v1_ticket_closure', ['status' => 'rejected', 'closed_at' => self::NOW, 'closure_kind' => 'customer_confirmed']],
        ] as [$constraint, $values]) {
            $this->reject(fn () => $update($values), $constraint);
        }

        $update(['status' => 'awaiting_contact', 'waiting_for' => 'customer', 'waiting_since' => self::NOW]);
        $update(['status' => 'closed', 'closed_at' => self::NOW, 'closure_kind' => 'admin_manual', 'waiting_for' => null, 'waiting_since' => null]);
        $this->assertSame('admin_manual', $this->db->table('tickets')->where('id', $ticket->id)->value('closure_kind'));

        return [$user, $actor, $service, $version, $field, $one];
    }

    private function testMessagesCorrectionsResultsAndFiles(int $user, int $actor, int $field): void
    {
        [$one, $two] = $this->db->table('tickets')->orderBy('id')->pluck('id')->all();
        $event = $this->insert('ticket_events', ['ticket_id' => $one, 'actor_id' => $actor, 'kind' => 'test', 'details' => '{"tested":true}']);
        $this->assertSame('internal', $this->db->table('ticket_events')->where('id', $event)->value('visibility'));
        $this->db->table('users')->where('id', $actor)->delete();
        $this->assertNull($this->db->table('ticket_events')->where('id', $event)->value('actor_id'));
        $this->reject(fn () => $this->insert('ticket_events', ['ticket_id' => $one, 'kind' => 'test', 'visibility' => 'PUBLIC']), 'ck_v1_event_visibility');

        $message = fn (int $ticket, ?int $reply = null): int => $this->insert('ticket_messages', ['ticket_id' => $ticket, 'sender_id' => $user, 'reply_to_id' => $reply, 'body' => 'Fixture'], mutable: true);
        $first = $message($one);
        $this->reject(fn () => $message($two, $first), 'fk_v1_msg_reply', 'FOREIGN KEY constraint failed');
        $message($one, $first);
        $this->reject(fn () => $message($one, $first), 'uq_v1_msg_single_reply', 'ticket_messages.reply_to_id');

        $request = fn (int $ticket): int => $this->insert('ticket_correction_requests', ['ticket_id' => $ticket, 'requested_by' => $user, 'instructions' => 'Fixture', 'due_at' => self::NOW], mutable: true);
        $a = $request($one);
        $b = $request($two);
        $grant = $this->insert('ticket_correction_grants', ['request_id' => $a, 'granted_by' => $user], mutable: true);
        $round = fn (int $request, ?int $grant, string $key): int => $this->insert('ticket_correction_rounds', ['request_id' => $request, 'grant_id' => $grant, 'client_key' => $key]);
        $this->reject(fn () => $round($b, $grant, 'wrong-request'), 'fk_v1_cr_round_grant', 'FOREIGN KEY constraint failed');
        $r = $round($a, $grant, 'first');
        $this->reject(fn () => $round($a, $grant, 'second'), 'uq_v1_cr_round_grant', 'ticket_correction_rounds.grant_id');
        $this->reject(fn () => $round($a, null, 'first'), 'uq_v1_cr_round_key', 'ticket_correction_rounds.request_id, ticket_correction_rounds.client_key');
        $round($a, null, 'FIRST');

        $item = fn (): int => $this->insert('ticket_correction_items', ['request_id' => $a, 'field_id' => $field, 'reason' => 'Fixture', 'state' => 'requested'], mutable: true);
        $i = $item();
        $this->reject($item, 'uq_v1_cr_item_field', 'ticket_correction_items.request_id, ticket_correction_items.field_id');
        $value = fn (): int => $this->insert('ticket_correction_values', ['round_id' => $r, 'item_id' => $i, 'value' => '"fixed"'], mutable: true);
        $v = $value();
        $this->reject($value, 'uq_v1_cr_value_round_item', 'ticket_correction_values.round_id, ticket_correction_values.item_id');

        $result = fn (int|float $version): int => $this->insert('ticket_results', ['ticket_id' => $one, 'published_by' => $user, 'version_number' => $version]);
        $this->reject(fn () => $result(0), 'ck_v1_result_positive_version');
        if ($this->sqlite()) {
            $this->reject(fn () => $result(1.5), 'ck_v1_result_positive_version');
            $this->reject(fn () => $result(4294967296), 'ck_v1_result_positive_version');
        }
        $file = fn (array $parents, string $path, int|float $size = 1): int => $this->insert('ticket_files', [
            ...$parents, 'disk' => 'private', 'path' => $path, 'original_name' => 'fixture.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => $size,
        ]);
        $published = $result(1);
        $this->reject(fn () => $result(1), 'uq_v1_result_ticket_version', 'ticket_results.ticket_id, ticket_results.version_number');
        $this->reject(fn () => $file([], 'missing'), 'ck_v1_file_one_parent');
        $this->reject(fn () => $file(['result_id' => $published, 'message_id' => $first], 'multiple'), 'ck_v1_file_one_parent');
        $this->reject(fn () => $file(['result_id' => 999999], 'nonexistent'), 'fk_v1_file_result', 'FOREIGN KEY constraint failed');
        $this->reject(fn () => $file(['result_id' => $published], 'negative', -1), "Out of range value for column 'size_bytes'", 'ck_v1_file_size');
        if ($this->sqlite()) {
            $this->reject(fn () => $file(['result_id' => $published], 'fractional', 1.5), 'ck_v1_file_size');
        }

        $file(['result_id' => $published], 'test.pdf');
        $file(['message_id' => $first], 'message.pdf');
        $file(['correction_value_id' => $v], 'correction.pdf');
        $this->reject(fn () => $file(['message_id' => $first], 'test.pdf'), 'uq_v1_file_disk_path', 'ticket_files.disk, ticket_files.path');
        $this->reject(fn () => $this->db->table('ticket_results')->where('id', $published)->delete(), 'fk_v1_file_result', 'FOREIGN KEY constraint failed');
        $this->assertSame(3, $this->db->table('ticket_files')->count());
    }

    private function assertForeignKeys(): void
    {
        $expected = [
            'service_delivery_options' => [
                [['service_id'], 'services', ['id'], 'cascade', 'restrict'],
            ],
            'tickets' => [
                [['submission_id'], 'service_submissions', ['id'], 'cascade', 'restrict'],
            ],
            'ticket_events' => [
                [['ticket_id'], 'tickets', ['id'], 'cascade', 'restrict'],
                [['actor_id'], 'users', ['id'], 'set null', 'restrict'],
            ],
            'ticket_messages' => [
                [['ticket_id'], 'tickets', ['id'], 'cascade', 'restrict'],
                [['sender_id'], 'users', ['id'], 'restrict', 'restrict'],
                [['ticket_id', 'reply_to_id'], 'ticket_messages', ['ticket_id', 'id'], 'restrict', 'restrict'],
            ],
            'ticket_correction_requests' => [
                [['ticket_id'], 'tickets', ['id'], 'cascade', 'restrict'],
                [['requested_by'], 'users', ['id'], 'restrict', 'restrict'],
            ],
            'ticket_correction_items' => [
                [['request_id'], 'ticket_correction_requests', ['id'], 'cascade', 'restrict'],
                [['field_id'], 'service_form_fields', ['id'], 'restrict', 'restrict'],
            ],
            'ticket_correction_grants' => [
                [['request_id'], 'ticket_correction_requests', ['id'], 'cascade', 'restrict'],
                [['granted_by'], 'users', ['id'], 'restrict', 'restrict'],
            ],
            'ticket_correction_rounds' => [
                [['request_id'], 'ticket_correction_requests', ['id'], 'cascade', 'restrict'],
                [['request_id', 'grant_id'], 'ticket_correction_grants', ['request_id', 'id'], 'restrict', 'restrict'],
            ],
            'ticket_correction_values' => [
                [['round_id'], 'ticket_correction_rounds', ['id'], 'cascade', 'restrict'],
                [['item_id'], 'ticket_correction_items', ['id'], 'restrict', 'restrict'],
                [['reviewed_by'], 'users', ['id'], 'set null', 'restrict'],
            ],
            'ticket_results' => [
                [['ticket_id'], 'tickets', ['id'], 'cascade', 'restrict'],
                [['published_by'], 'users', ['id'], 'restrict', 'restrict'],
            ],
            'ticket_files' => [
                [['message_id'], 'ticket_messages', ['id'], 'restrict', 'restrict'],
                [['correction_value_id'], 'ticket_correction_values', ['id'], 'restrict', 'restrict'],
                [['result_id'], 'ticket_results', ['id'], 'restrict', 'restrict'],
            ],
        ];

        foreach ($expected as $table => $keys) {
            $actual = [];
            foreach ($this->db->getSchemaBuilder()->getForeignKeys($table) as $key) {
                if ($this->sqlite()) {
                    $this->assertContains($key['foreign_schema'], ['main', null]);
                } else {
                    $this->assertSame($this->db->getDatabaseName(), $key['foreign_schema']);
                }
                $actual[] = [$key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete'], $key['on_update']];
            }
            $byColumns = fn (array $left, array $right): int => $left[0] <=> $right[0];
            usort($keys, $byColumns);
            usort($actual, $byColumns);
            $this->assertSame($keys, $actual, $table);
        }
    }

    private function insert(string $table, array $values, bool $mutable = false): int
    {
        $values['created_at'] = self::NOW;
        if ($mutable) {
            $values['updated_at'] = self::NOW;
        }

        return $this->db->table($table)->insertGetId($values);
    }

    private function reject(callable $operation, string $mariaDbError, ?string $sqliteError = null): void
    {
        try {
            $operation();
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                $this->sqlite() && $sqliteError !== null ? $sqliteError : $mariaDbError,
                $exception->getPrevious()->getMessage()
            );

            return;
        }

        $this->fail("Operation did not reach the expected constraint {$mariaDbError}.");
    }

    private function sqlite(): bool
    {
        return $this->db->getDriverName() === 'sqlite';
    }

    private function command(string $command, array $options): void
    {
        $result = Artisan::call($command, [...$options, '--database' => $this->db->getName()]);
        $this->assertSame(0, $result, Artisan::output());
    }

    private function migrationNames(array $files): array
    {
        return array_map(fn (string $file): string => basename($file, '.php'), $files);
    }

    private function tableNames(): array
    {
        $schema = $this->sqlite() ? 'main' : $this->db->getDatabaseName();

        return $this->sorted(array_column($this->db->getSchemaBuilder()->getTables($schema), 'name'));
    }

    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
