<?php

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AnnouncementCompatibilityTest extends TestCase
{
    use ChecksAnnouncementDatabase;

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
        $this->postJson('/api/admin/announcements', $input + ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->postJson('/api/admin/announcements', ['title' => str_repeat('آ', 101)] + $input)->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->assertDatabaseCount('announcements', 3);
        $id = $this->postJson('/api/admin/announcements', $input)->assertCreated()->assertJsonPath('data.sort_order', 1)->json('data.id');
        $url = '/api/admin/announcements/'.$id;
        $this->putJson($url, ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->putJson($url, ['title' => 'تیتر ویرایش‌شده'] + $input)->assertOk()->assertJsonPath('data.sort_order', 1);
        $this->deleteJson($url)->assertNoContent();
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
        $this->getJson('/api/admin/announcements')->assertServiceUnavailable();
        $this->getJson('/api/admin/announcements/'.$hidden)->assertServiceUnavailable();
        $this->putJson('/api/admin/announcements/reorder', ['announcement_ids' => [$hidden, $visible]])->assertServiceUnavailable();
        $this->postJson('/api/admin/announcements', $input)->assertServiceUnavailable();
        $this->putJson('/api/admin/announcements/'.$hidden, ['title' => 'تغییر آزمایشی'])->assertServiceUnavailable();
        $this->deleteJson('/api/admin/announcements/'.$visible)->assertServiceUnavailable();
        $this->deleteJson('/api/admin/announcements/'.$hidden)->assertServiceUnavailable();
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseCount('announcements', 2);
        $this->assertDatabaseHas('announcements', ['id' => $hidden, 'is_active' => false]);
    }
}
