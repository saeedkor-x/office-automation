<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\Service;
use App\Services\Tickets\DeliveryOptions;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AnnouncementSchemaTest extends TestCase
{
    private const MIGRATION = '2026_11_01_103218_create_announcements_table';

    public function test_install_seed_relations_utc_and_targeted_reinstall(): void
    {
        $db = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        if ($db->getDriverName() === 'sqlite') {
            $this->assertSame(':memory:', $db->getDatabaseName());
            $this->assertEquals(1, $db->selectOne('pragma foreign_keys')->foreign_keys);
        } else {
            $this->assertSame('mariadb', $db->getDriverName());
            $this->assertSame('1', getenv('SERVICES_MARIADB_OPT_IN'));
            $this->assertSame('announcements_phase1_test', getenv('SERVICES_MARIADB_TEST_DATABASE'));
            $this->assertSame('announcements_phase1_test', $db->selectOne('select database() as db')->db);
            $this->assertEquals(1, $db->selectOne('select @@foreign_key_checks as enabled')->enabled);
        }
        $this->assertEmpty(Schema::getTables());
        $this->artisan('migrate', ['--step' => true])->assertSuccessful();
        $this->assertAnnouncementSchema();

        if ($db->getDriverName() === 'mariadb') {
            foreach ([['title' => str_repeat('آ', 101)], ['sort_order' => -1], ['sort_order' => 256]] as $invalid) {
                try {
                    Announcement::factory()->create($invalid);
                    $this->fail('MariaDB must enforce the column bounds.');
                } catch (QueryException $e) {
                    $this->assertContains((string) $e->getCode(), ['22001', '22003']);
                }
            }
        }

        $this->seed(DatabaseSeeder::class);
        $board = Announcement::orderBy('sort_order')->get();
        $this->assertSame([1, 2, 3], $board->pluck('sort_order')->all());
        $this->assertSame(['ساعت پاسخ‌گویی دفتر', 'مدارک ثبت‌نام خودرو', 'راهنمای احراز هویت سجام'], $board->pluck('title')->all());
        $this->assertNull($board[0]->service_id);
        $this->assertDatabaseCount('services', 2);
        foreach ([
            [$board[1], 'ثبت‌نام خودرو (ایران‌خودرو و سایپا)', ['online']],
            [$board[2], 'ثبت‌نام و احراز هویت سجام', []],
        ] as [$announcement, $title, $methods]) {
            $service = $announcement->service()->sole();
            $this->assertSame($title, $service->title);
            $this->assertTrue($service->isPubliclyAvailable());
            $version = $service->currentFormVersion()->firstOrFail();
            $field = $version->fields()->where('key', 'applicant_name')->firstOrFail();
            $this->assertSame('text', $field->type->value);
            $this->assertTrue($field->is_required);
            $this->assertSame($methods, app(DeliveryOptions::class)->methods($service->id));
            if ($db->getDriverName() === 'sqlite') {
                $this->getJson('/api/services/'.$service->id.'/form')->assertOk()
                    ->assertJsonPath('form_version_id', $version->id)
                    ->assertJsonPath('fields.0.key', $field->key)
                    ->assertJsonPath('delivery_methods', $methods);
            }
        }
        $this->assertSame([
            'min_count' => 3, 'max_count' => 5, 'title_min_length' => 3, 'title_max_length' => 100,
            'content_min_length' => 10, 'content_max_length' => 500, 'max_html_bytes' => 16384,
        ], config('announcements'));

        $service = Service::factory()->create();
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:30:00', 'Asia/Tehran'));
        try {
            $item = Announcement::factory()->for($service)->create(['sort_order' => 4]);
            $this->assertSame($item->id, $service->announcements()->sole()->id);
            $this->assertTrue($item->service->is($service));
            $this->travel(1)->hour();
            $item->update(['title' => 'اطلاعیه به‌روزشده']);
            $stored = DB::table('announcements')->find($item->id);
            $this->assertSame('2027-01-05 07:00:00', $stored->created_at);
            $this->assertSame('2027-01-05 08:00:00', $stored->updated_at);
            $this->assertSame('2027-01-05T07:00:00+00:00', $item->fresh()->created_at->toIso8601String());
            $this->assertSame('2027-01-05T08:00:00+00:00', $item->fresh()->updated_at->toIso8601String());
        } finally {
            $this->travelBack();
        }

        app(DeliveryOptions::class)->replace($service, ['online']);
        $removed = Announcement::factory()->for($service)->create();
        $removed->delete();
        $this->assertDatabaseMissing('announcements', ['id' => $removed->id]);
        $this->assertTrue($service->fresh()->is($service));
        $this->assertSame(['online'], app(DeliveryOptions::class)->methods($service->id));
        $service->delete();
        $this->assertSame($service->id, $item->fresh()->service_id);
        $service->forceDelete();
        $this->assertNull($item->fresh()->service_id);

        try {
            Announcement::factory()->create(['service_id' => $service->id]);
            $this->fail('The deleted service must fail FK validation.');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());
        }

        $history = fn () => DB::table('migrations')->where('migration', '!=', self::MIGRATION)->orderBy('id')->get()->toJson();
        $parentData = fn () => DB::table('services')->orderBy('id')->get()->toJson();
        $tables = fn () => array_values(array_diff(Schema::getTableListing(null, false), ['announcements']));
        $before = [$history(), $parentData(), $tables()];
        $path = 'database/migrations/'.self::MIGRATION.'.php';
        $batch = DB::table('migrations')->where('migration', self::MIGRATION)->sole()->batch;
        $this->artisan('migrate:rollback', ['--path' => $path, '--batch' => $batch])->assertSuccessful();
        $this->assertFalse(Schema::hasTable('announcements'));
        $this->assertDatabaseMissing('migrations', ['migration' => self::MIGRATION]);
        $this->assertSame($before, [$history(), $parentData(), $tables()]);
        $this->artisan('migrate', ['--path' => $path])->assertSuccessful();
        $this->assertAnnouncementSchema();
        $this->assertSame(0, Announcement::count());
        $this->assertSame($before, [$history(), $parentData(), $tables()]);
    }

    private function assertAnnouncementSchema(): void
    {
        $columns = collect(Schema::getColumns('announcements'))->keyBy('name');
        $this->assertSame(['id', 'title', 'content', 'service_id', 'sort_order', 'created_at', 'updated_at'], $columns->keys()->all());
        foreach ($columns as $name => $column) {
            $this->assertSame($name === 'service_id', $column['nullable'], $name);
        }
        $this->assertNull($columns['sort_order']['default']);
        $this->assertTrue($columns['id']['auto_increment']);
        $indexes = collect(Schema::getIndexes('announcements'));
        $this->assertCount(2, $indexes);
        $this->assertSame(['id'], $indexes->firstWhere('primary', true)['columns']);
        $index = $indexes->firstWhere('primary', false);
        $this->assertSame(['service_id'], $index['columns']);
        $this->assertFalse($index['unique']);
        $fk = collect(Schema::getForeignKeys('announcements'))->sole();
        $this->assertSame([['service_id'], 'services', ['id'], 'set null'], [$fk['columns'], $fk['foreign_table'], $fk['foreign_columns'], $fk['on_delete']]);
        if (DB::getDriverName() === 'mariadb') {
            $types = $columns->pluck('type')->map(fn ($type) => preg_replace('/(bigint|tinyint)\(\d+\)/', '$1', $type))->all();
            $this->assertSame(['bigint unsigned', 'varchar(100)', 'text', 'bigint unsigned', 'tinyint unsigned', 'datetime', 'datetime'], $types);
        }
    }
}
