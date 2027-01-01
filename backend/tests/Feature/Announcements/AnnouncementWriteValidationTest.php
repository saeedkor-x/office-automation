<?php

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\Service;
use App\Models\User;
use App\Support\AnnouncementContentSanitizer;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AnnouncementWriteValidationTest extends TestCase
{
    use ChecksAnnouncementDatabase;

    private const URL = '/api/admin/announcements';

    private const INPUT = ['title' => 'اطلاعیه جدید', 'content' => '<p>راهنمای ثبت‌نام</p>'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
    }

    public static function invalidServiceIds(): iterable
    {
        foreach (['POST', 'PUT'] as $method) {
            foreach ([
                'true' => true, 'false' => false, 'numeric string' => '1',
                'fraction' => 1.5, 'whole float' => 1.0, 'zero' => 0, 'negative' => -1,
                'array' => [1], 'object' => (object) ['id' => 1], 'empty string' => '', 'whitespace' => ' ',
                'archived' => 3, 'missing' => 9999,
            ] as $name => $value) {
                yield "$method $name" => [$method, $value];
            }
        }
    }

    #[DataProvider('invalidServiceIds')]
    public function test_rejected_service_id_leaves_every_row_unchanged(string $method, mixed $value): void
    {
        Service::factory()->create(['id' => 1]);
        $current = Service::factory()->create(['id' => 2]);
        Service::factory()->create(['id' => 3])->delete();
        Announcement::factory()->create(['sort_order' => 1]);
        $target = Announcement::factory()->for($current)->create(['sort_order' => 2]);
        $before = $this->snapshot();
        $url = $method === 'PUT' ? self::URL.'/'.$target->id : self::URL;
        $input = self::INPUT + ['service_id' => $value];
        if ($method === 'PUT') {
            $input['move_to_top'] = true;
        }
        $this->json($method, $url, $input, [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_null_omitted_and_positive_integer_keep_distinct_relationship_semantics(): void
    {
        $service = Service::factory()->create();
        foreach ([[], ['service_id' => null]] as $independent) {
            $this->postJson(self::URL, self::INPUT + $independent)->assertCreated()->assertJsonPath('data.service_id', null);
        }
        $id = $this->postJson(self::URL, self::INPUT + ['service_id' => $service->id])->assertCreated()
            ->assertJsonPath('data.service_id', $service->id)->json('data.id');
        $url = self::URL.'/'.$id;
        $this->putJson($url, self::INPUT + ['service_id' => null])->assertOk()->assertJsonPath('data.service_id', null);
        $this->putJson($url, self::INPUT + ['service_id' => $service->id])->assertOk()->assertJsonPath('data.service_id', $service->id);
        $service->delete();
        $this->putJson($url, ['title' => 'تغییر عنوان'] + self::INPUT)->assertOk()->assertJsonPath('data.service_id', $service->id);
        $this->assertDatabaseHas('announcements', ['id' => $id, 'service_id' => $service->id]);
    }

    public static function writeMethods(): array
    {
        return [['POST'], ['PUT']];
    }

    #[DataProvider('writeMethods')]
    public function test_raw_bytes_and_visible_length_on_both_writes(string $method): void
    {
        $limit = config('announcements.max_html_bytes');
        $target = Announcement::factory()->create();
        $url = $method === 'PUT' ? self::URL.'/'.$target->id : self::URL;
        foreach ([
            [str_pad(self::INPUT['content'], $limit - 1), true],
            [str_pad(self::INPUT['content'], $limit), true],
            [str_pad(self::INPUT['content'], $limit + 1), false],
            ['<p>&nbsp;</p>', false],
            [str_repeat('ب', 9), false], [str_repeat('ب', 10), true],
            [str_repeat('ب', 500), true], [str_repeat('ب', 501), false],
        ] as [$raw, $valid]) {
            $before = $this->snapshot();
            $response = $this->json($method, $url, ['content' => $raw] + self::INPUT);
            if ($valid) {
                $data = $response->assertStatus($method === 'POST' ? 201 : 200)->json('data');
                $this->assertSame(app(AnnouncementContentSanitizer::class)->clean($raw), $data['content']);
                $this->assertDatabaseHas('announcements', ['id' => $data['id'], 'content' => $data['content']]);
            } else {
                $response->assertUnprocessable()->assertJsonValidationErrors('content');
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    /** The purifier encodes the query separator as &amp;, adding exactly four bytes. */
    private function linkWithRawBytes(int $bytes): string
    {
        $template = '<p><a href="/guide?x=%s&page=2">راهنمای ثبت‌نام</a></p>';

        return sprintf($template, str_repeat('a', $bytes - strlen(sprintf($template, ''))));
    }

    #[DataProvider('writeMethods')]
    public function test_clean_html_at_limit_is_accepted_and_one_extra_byte_is_rejected(string $method): void
    {
        $limit = config('announcements.max_html_bytes');
        $sanitizer = app(AnnouncementContentSanitizer::class);
        $target = Announcement::factory()->create();
        $url = $method === 'PUT' ? self::URL.'/'.$target->id : self::URL;
        foreach ([$limit, $limit + 1] as $expectedBytes) {
            $raw = $this->linkWithRawBytes($expectedBytes - 4);
            $clean = $sanitizer->clean($raw);
            $this->assertSame($expectedBytes - 4, strlen($raw));
            $this->assertLessThanOrEqual($limit, strlen($raw));
            $this->assertSame($expectedBytes, strlen($clean));
            $this->assertSame('راهنمای ثبت‌نام', $sanitizer->visibleText($clean));
            $before = $this->snapshot();
            $response = $this->json($method, $url, ['content' => $raw] + self::INPUT);
            if ($expectedBytes === $limit) {
                $id = $response->assertStatus($method === 'POST' ? 201 : 200)->assertJsonPath('data.content', $clean)->json('data.id');
                $this->assertDatabaseHas('announcements', ['id' => $id, 'content' => $clean]);
            } else {
                $response->assertUnprocessable()->assertJsonValidationErrors('content');
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_returned_content_at_the_byte_limit_can_be_resubmitted_unchanged(): void
    {
        $raw = $this->linkWithRawBytes(config('announcements.max_html_bytes') - 4);
        $expected = app(AnnouncementContentSanitizer::class)->clean($raw);
        $id = $this->postJson(self::URL, ['content' => $raw] + self::INPUT)->assertCreated()->json('data.id');
        $url = self::URL.'/'.$id;
        $content = $this->getJson($url)->assertOk()->json('data.content');
        $this->assertSame($expected, $content);
        $this->assertSame(config('announcements.max_html_bytes'), strlen($content));
        $this->putJson($url, ['content' => $content] + self::INPUT)->assertOk()->assertJsonPath('data.content', $expected);
        $this->assertDatabaseHas('announcements', ['id' => $id, 'content' => $expected]);
    }

    private function snapshot(): array
    {
        return DB::table('announcements')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
}
