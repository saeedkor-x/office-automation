<?php

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AnnouncementCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing') && ! app()->configurationIsCached(),
            'Announcement tests require the uncached testing environment.');

        $config = config('database.connections.sqlite');
        $this->assertTrue(config('database.default') === 'sqlite'
            && ($config['driver'] ?? null) === 'sqlite'
            && ($config['database'] ?? null) === ':memory:'
            && in_array($config['url'] ?? null, [null, ''], true)
            && ! isset($config['read']) && ! isset($config['write']),
            'Announcement tests require plain SQLite :memory: before refreshing the database.');

        $connection = DB::connection();
        $this->assertTrue($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:'
            && $connection->selectOne("select file from pragma_database_list where name = 'main'", [], false)?->file === '',
            'Resolved announcement test connection is not SQLite :memory:.');
    }

    public function test_existing_routes_accept_new_schema_and_preserve_public_order(): void
    {
        [$first, $second, $third] = Announcement::factory()->count(3)->sequence(
            ['sort_order' => 2], ['sort_order' => 1], ['sort_order' => 1]
        )->create();

        $board = $this->getJson('/api/announcements')->assertOk()->json();
        $this->assertSame([$second->id, $third->id, $first->id], array_column($board, 'id'));
        foreach ($board as $announcement) {
            $this->assertArrayNotHasKey('is_active', $announcement);
            $this->assertArrayNotHasKey('image_path', $announcement);
        }

        $this->actingAs(User::factory()->admin()->create());
        $input = ['title' => 'خبر جدید', 'content' => 'محتوای اطلاعیه برای خوانندگان دفتر'];
        $this->postJson('/api/announcements', $input + ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->postJson('/api/announcements', ['title' => str_repeat('آ', 101)] + $input)->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->assertDatabaseCount('announcements', 3);
        $id = $this->postJson('/api/announcements', $input)->assertCreated()->assertJsonPath('announcement.sort_order', 3)->json('announcement.id');
        $url = '/api/announcements/'.$id;
        $this->putJson($url, ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->putJson($url, ['title' => 'تیتر ویرایش‌شده'])->assertOk()->assertJsonPath('announcement.sort_order', 3);
        $this->deleteJson($url)->assertOk();
        $this->assertDatabaseMissing('announcements', ['id' => $id]);
    }

    public function test_old_schema_still_hides_inactive_news_and_blocks_incompatible_writes(): void
    {
        Schema::drop('announcements');
        Schema::create('announcements', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->text('content');
            $table->string('image_path')->nullable();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        $input = ['title' => 'اطلاعیه دفتر', 'content' => 'متن کامل خبر دفتر'];
        $visible = DB::table('announcements')->insertGetId($input + ['is_active' => true]);
        $hidden = DB::table('announcements')->insertGetId($input + ['is_active' => false]);
        $snapshot = fn () => DB::table('announcements')->orderBy('id')->get()->toJson();
        $before = $snapshot();
        $this->getJson('/api/announcements')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $visible)->assertJsonPath('0.is_active', true);
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson('/api/announcements', $input)->assertServiceUnavailable();
        $this->putJson('/api/announcements/'.$hidden, ['title' => 'تغییر آزمایشی'])->assertServiceUnavailable();
        $this->deleteJson('/api/announcements/'.$visible)->assertServiceUnavailable();
        $this->deleteJson('/api/announcements/'.$hidden)->assertServiceUnavailable();
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseCount('announcements', 2);
        $this->assertDatabaseHas('announcements', ['id' => $hidden, 'is_active' => false]);
    }
}
