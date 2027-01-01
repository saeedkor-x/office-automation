<?php

namespace Tests\Feature\Announcements;

use App\Models\Announcement;
use App\Models\User;
use Tests\TestCase;

final class AnnouncementContentTest extends TestCase
{
    use ChecksAnnouncementDatabase;

    public function test_unicode_and_original_byte_limits_apply_to_create_and_edit(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $base = '/api/admin/announcements';
        $input = ['title' => 'خبر', 'content' => str_repeat('ب', 10)];
        $id = $this->postJson($base, $input)->assertCreated()->json('data.id');
        $url = "$base/$id";
        foreach ([2, 3, 100, 101] as $length) {
            $response = $this->putJson($url, ['title' => str_repeat('ژ', $length)] + $input);
            if ($length === 2 || $length === 101) {
                $response->assertUnprocessable()->assertJsonValidationErrors('title');
            } else {
                $response->assertOk()->assertJsonPath('data.title', str_repeat('ژ', $length));
            }
        }
        foreach ([9, 10, 500, 501] as $length) {
            $response = $this->putJson($url, ['content' => '<p>'.str_repeat('آ', $length).'</p>'] + $input);
            if ($length === 9 || $length === 501) {
                $response->assertUnprocessable()->assertJsonValidationErrors('content');
            } else {
                $response->assertOk();
            }
        }
        foreach ([16383, 16384, 16385] as $bytes) {
            $html = str_pad('<p>'.str_repeat('آ', 10).'</p>', $bytes, ' ');
            $response = $this->putJson($url, ['content' => $html] + $input);
            if ($bytes > 16384) {
                $response->assertUnprocessable()->assertJsonValidationErrors('content');
            } else {
                $response->assertOk();
            }
        }
        foreach (['<p>&nbsp;</p>', '<em> </em>', []] as $empty) {
            $this->postJson($base, ['content' => $empty] + $input)->assertUnprocessable()->assertJsonValidationErrors('content');
        }
        foreach (['<b>عنوان</b>', '   ', []] as $title) {
            $this->postJson($base, ['title' => $title] + $input)->assertUnprocessable()->assertJsonValidationErrors('title');
        }
        $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['title', 'content']);
        foreach (['sort_order', 'created_at', 'updated_at', 'is_active', 'image_path'] as $key) {
            $this->postJson($base, $input + [$key => 1])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->assertDatabaseCount('announcements', 1);
    }

    public function test_html_allowlist_links_persian_text_and_stored_response_agree(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $url = '/api/admin/announcements';
        $input = '<h2>خبر دفتر</h2><p style="color:red" onclick="unused">می‌روم &amp; '
            .'<a href="/services/1">فرم</a><br><a href="https://example.org/path">راهنما</a></p>'
            .'<ul><li><strong>خبر</strong></li></ul><a href="mailto:unused@example.org">تماس</a>'
            .'<a href="//example.org/other">سایت</a><img src="/image"><form><input></form>';
        $data = $this->postJson($url, ['title' => 'خبر امروز', 'content' => $input])->assertCreated()->json('data');
        $html = $data['content'];
        foreach (['<h2>', '<p>', '<br', '<li>', '<strong>', 'href="/services/1"', 'href="https://example.org/path"', 'می‌روم', '&amp;'] as $allowed) {
            $this->assertStringContainsString($allowed, $html);
        }
        foreach (['<img', '<form', '<input', 'style=', 'onclick=', 'mailto:', '//example.org/other'] as $removed) {
            $this->assertStringNotContainsString($removed, $html);
        }
        $this->assertSame($html, Announcement::findOrFail($data['id'])->content);
        $this->getJson($url.'/'.$data['id'])->assertJsonPath('data.content', $html);
        // Four letters + a block boundary + four letters is nine visible code points.
        $this->putJson($url.'/'.$data['id'], ['title' => 'خبر امروز', 'content' => '<p>سلام</p><p>سلام</p>'])
            ->assertUnprocessable()->assertJsonValidationErrors('content');
        // ZWNJ is preserved and counted; adjacent inline elements do not add spaces.
        $text = '<p>می‌روم</p><p>ب<em>ب</em>ب</p>';
        $this->putJson($url.'/'.$data['id'], ['title' => 'خبر امروز', 'content' => $text])->assertOk();
        $this->getJson($url.'?'.http_build_query(['q' => 'می‌روم ببب']))->assertJsonPath('data.0.id',$data['id']);
    }
}
