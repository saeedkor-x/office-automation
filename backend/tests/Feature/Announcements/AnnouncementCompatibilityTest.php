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

    public function test_existing_routes_accept_new_schema_and_preserve_public_order(): void
    {
        [$first, $second, $third] = Announcement::factory()->count(3)->sequence(
            ['sort_order' => 2], ['sort_order' => 1], ['sort_order' => 1]
        )->create();

        $this->assertSame([$second->id, $third->id, $first->id],
            array_column($this->getJson('/api/announcements')->assertOk()->json(), 'id'));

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
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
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
        $this->getJson('/api/announcements')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $visible);
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson('/api/announcements', $input)->assertServiceUnavailable();
        $this->putJson('/api/announcements/'.$hidden, $input)->assertServiceUnavailable();
        $this->assertDatabaseCount('announcements', 2);
        $this->assertDatabaseHas('announcements', ['id' => $hidden, 'is_active' => false]);
    }
}
