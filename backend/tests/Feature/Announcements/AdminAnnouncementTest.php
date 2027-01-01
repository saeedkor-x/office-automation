<?php

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AdminAnnouncementTest extends TestCase
{
    use ChecksAnnouncementDatabase;

    private const URL = '/api/admin/announcements';

    private const INPUT = ['title' => 'عنوان اطلاعیه', 'content' => '<p>محتوای اطلاعیه برای دفتر</p>'];

    public static function roles(): array
    {
        return [['guest', 401], ['customer', 403], ['inactive', 403]];
    }

    #[DataProvider('roles')]
    public function test_all_routes_authorize_before_record_lookup(string $role, int $status): void
    {
        if ($role !== 'guest') {
            $user = $role === 'inactive' ? User::factory()->admin()->inactive()->create() : User::factory()->create();
            $this->actingAs($user);
        }
        foreach ([['GET', ''], ['GET', '/999'], ['POST', ''], ['PUT', '/reorder'], ['PUT', '/999'], ['DELETE', '/999']] as [$method, $suffix]) {
            $this->json($method, self::URL.$suffix, self::INPUT)->assertStatus($status);
        }
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_only_the_six_admin_routes_can_manage_the_board(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $id = Announcement::factory()->create()->id;
        $before = $this->snapshot();
        $public = '/api/announcements';
        $this->postJson($public, self::INPUT)->assertMethodNotAllowed();
        $this->putJson("$public/$id", self::INPUT)->assertNotFound();
        $this->deleteJson("$public/$id")->assertNotFound();
        $this->getJson(self::URL.'/wrong')->assertNotFound();
        $this->getJson(self::URL.'/reorder')->assertMethodNotAllowed();
        $this->postJson(self::URL.'/'.$id)->assertMethodNotAllowed();
        $this->getJson(self::URL.'/999')->assertNotFound();
        $this->putJson(self::URL.'/999', self::INPUT)->assertNotFound();
        $this->putJson(self::URL.'/999', [])->assertNotFound();
        $this->deleteJson(self::URL.'/999')->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_bootstrap_capacity_floor_and_explicit_json_contract(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson(self::URL)->assertExactJson(['data' => []]);
        $this->putJson(self::URL.'/reorder', ['announcement_ids' => []])->assertExactJson(['data' => []]);
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $row = $this->postJson(self::URL, self::INPUT)->assertCreated()->json('data');
            $this->assertSame(['id', 'title', 'content', 'service_id', 'sort_order', 'created_at', 'updated_at'], array_keys($row));
            $this->assertIsInt($row['id']);
            $this->assertSame(1, $row['sort_order']);
            $this->assertNull($row['service_id']);
            foreach (['created_at', 'updated_at'] as $key) {
                $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/D', $row[$key]);
            }
            $this->getJson(self::URL.'/'.$row['id'])->assertExactJson(['data' => $row]);
            array_unshift($ids, $row['id']);
            $list = $this->getJson(self::URL)->assertOk()->json('data');
            $this->assertSame($ids, array_column($list, 'id'));
            $this->assertSame(range(1, $i), array_column($list, 'sort_order'));
            $this->getJson('/api/announcements')->assertOk()->assertJsonCount($i < 3 ? 0 : $i);
            if ($i < 3) {
                $before = $this->snapshot();
                $this->deleteJson(self::URL.'/'.$row['id'])->assertConflict()->assertJsonPath('code', 'ANNOUNCEMENT_MIN_REQUIRED');
                $this->assertSame($before, $this->snapshot());
            }
        }
        $before = $this->snapshot();
        $this->postJson(self::URL, self::INPUT)->assertConflict()->assertJsonPath('code', 'ANNOUNCEMENT_LIMIT_REACHED')->assertJsonPath('limit', 5);
        $this->assertSame($before, $this->snapshot());
        foreach (array_slice($ids, 1, 2) as $id) {
            $this->deleteJson(self::URL.'/'.$id)->assertNoContent();
        }
        $this->assertSame([1, 2, 3], Announcement::orderBy('sort_order')->pluck('sort_order')->all());
        $before = $this->snapshot();
        $this->deleteJson(self::URL.'/'.$ids[0])->assertConflict()->assertJsonPath('code', 'ANNOUNCEMENT_MIN_REQUIRED')->assertJsonPath('limit', 3);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_service_links_can_be_retained_detached_or_replaced(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::factory()->admin()->create());
        $service = Announcement::where('sort_order', 3)->sole()->service;
        $this->assertTrue($service->isPubliclyAvailable());
        $this->getJson('/api/services/'.$service->id.'/form')->assertJsonPath('delivery_methods', []);
        $id = $this->postJson(self::URL, self::INPUT + ['service_id' => $service->id])->assertCreated()
            ->assertJsonPath('data.service_id', $service->id)->json('data.id');
        $service->delete();
        $url = self::URL.'/'.$id;
        $this->putJson($url, self::INPUT)->assertOk()->assertJsonPath('data.service_id', $service->id);
        $this->putJson($url, self::INPUT + ['service_id' => null])->assertOk()->assertJsonPath('data.service_id', null);
        foreach ([$service->id, 999999] as $invalid) {
            $this->putJson($url, self::INPUT + ['service_id' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('service_id');
            $this->postJson(self::URL, self::INPUT + ['service_id' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('service_id');
        }
        $this->assertSame(2, Service::withTrashed()->count());
    }

    public function test_search_ordering_and_atomic_changes_on_irregular_positions(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->freezeTime();
        [$a,$b,$c] = Announcement::factory()->count(3)->sequence(
            ['sort_order' => 8, 'title' => 'خبر نخست', 'content' => '<p>بخش <em>نمونه</em></p>'],
            ['sort_order' => 4, 'title' => 'خبر دوم', 'content' => '<a href="https://example.org/only-url">متن پیوند</a>'],
            ['sort_order' => 4, 'title' => 'عنوان نمونه', 'content' => '<p>توضیحات دیگر دفتر</p>']
        )->create();
        $published = $a->created_at->toISOString();
        $before = $this->snapshot();
        $list = fn ($query) => array_column($this->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json('data'), 'id');
        $this->assertSame([$b->id, $c->id, $a->id], $list([]));
        $this->assertSame([$c->id, $b->id, $a->id], $list(['sort' => 'published_desc']));
        $this->assertSame([$c->id, $a->id], $list(['q' => ' نمونه ']));
        $this->assertSame([$b->id], $list(['q' => 'متن پیوند']));
        foreach (['only-url', 'href', '<em>'] as $q) {
            $this->assertSame([], $list(['q' => $q]));
        }
        $this->getJson(self::URL.'?q[]=x&sort=bad')->assertUnprocessable()->assertJsonValidationErrors(['q', 'sort']);
        $this->assertSame($before, $this->snapshot());
        $this->putJson(self::URL.'/'.$a->id, self::INPUT)->assertOk()->assertJsonPath('data.sort_order', 3);
        $this->putJson(self::URL.'/'.$a->id, self::INPUT + ['move_to_top' => true])->assertOk()->assertJsonPath('data.sort_order', 1)
            ->assertJsonPath('data.created_at', $published);
        $ids = [$c->id, $b->id, $a->id];
        $url = self::URL.'/reorder';
        $this->assertSame($ids, array_column($this->putJson($url, ['announcement_ids' => $ids])->assertOk()->json('data'), 'id'));
        $before = $this->snapshot();
        $this->travel(1)->hour();
        $this->putJson($url, ['announcement_ids' => $ids])->assertOk();
        foreach ([[$a->id, $a->id], ['x'], ['1'], [-1], [false], ['odd' => $a->id], 'bad'] as $bad) {
            $this->putJson($url, ['announcement_ids' => $bad])->assertUnprocessable();
        }
        $this->putJson($url, ['announcement_ids' => (object) $ids])->assertUnprocessable()->assertJsonValidationErrors('announcement_ids');
        foreach ([[], [$a->id], [...$ids, 9999], [$a->id, $b->id, 9999]] as $stale) {
            $this->putJson($url, ['announcement_ids' => $stale])->assertConflict()->assertJsonPath('code', 'ANNOUNCEMENT_ORDER_CONFLICT');
        }
        $this->assertSame($before, $this->snapshot());
        $new = $this->postJson(self::URL, self::INPUT)->assertCreated()->json('data.id');
        $this->deleteJson(self::URL.'/'.$c->id)->assertNoContent();
        $this->putJson($url, ['announcement_ids' => $ids])->assertConflict()->assertJsonPath('code', 'ANNOUNCEMENT_ORDER_CONFLICT');
        $this->assertSame([$new, $b->id, $a->id], $list([]));
    }

    public function test_over_capacity_board_is_read_without_deletion_and_repairs_positions_on_edit(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $rows = Announcement::factory()->count(6)->create(['sort_order' => 8]);
        $first = $rows->first();
        $first->forceFill(['created_at' => now()->addDay()])->save();
        $this->getJson(self::URL.'?sort=published_desc')->assertOk()->assertJsonPath('data.0.id', $first->id)->assertJsonCount(6, 'data');
        $this->getJson(self::URL.'?q='.str_repeat('q', 101))->assertUnprocessable()->assertJsonValidationErrors('q');
        $before = $this->snapshot();
        $this->postJson(self::URL, self::INPUT)->assertConflict();
        $this->assertSame($before, $this->snapshot());
        $this->putJson(self::URL.'/'.$first->id, self::INPUT)->assertOk();
        $list = $this->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame($rows->modelKeys(), array_column($list, 'id'));
        $this->assertSame(range(1, 6), array_column($list, 'sort_order'));
    }

    public function test_mid_reorder_failure_rolls_back_and_next_request_succeeds(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        [$a,$b,$c] = Announcement::factory()->count(3)->sequence(['sort_order' => 1], ['sort_order' => 2], ['sort_order' => 3])->create();
        $before = $this->snapshot();
        // The first UPDATE succeeds. The second hits this synthetic DB failure.
        DB::statement("CREATE TEMP TRIGGER fail_position BEFORE UPDATE ON announcements WHEN NEW.id = $a->id BEGIN SELECT RAISE(ABORT, 'fixture'); END");
        $ids = ['announcement_ids' => [$c->id, $a->id, $b->id]];
        $this->putJson(self::URL.'/reorder', $ids)->assertInternalServerError();
        $this->assertSame($before, $this->snapshot());
        DB::statement('DROP TRIGGER fail_position');
        $this->putJson(self::URL.'/reorder', $ids)->assertOk()->assertJsonPath('data.0.id', $c->id);
    }

    private function snapshot(): array
    {
        return DB::table('announcements')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
}
