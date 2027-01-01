<?php

namespace App\Http\Requests\Announcement;

use App\Support\AnnouncementContentSanitizer;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

final class WriteAnnouncementRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $title = $this->input('title');
        if (is_string($title)) {
            $this->merge(['title' => preg_replace('/^\s+|\s+$/u', '', $title)]);
        }
        $html = $this->input('content');
        if (is_string($html)) {
            if (strlen($html) > config('announcements.max_html_bytes')) {
                throw ValidationException::withMessages(['content' => 'حجم محتوای اطلاعیه بیش از حد مجاز است.']);
            }
            $this->merge(['content' => app(AnnouncementContentSanitizer::class)->clean($html)]);
        }
    }

    public function rules(AnnouncementContentSanitizer $sanitizer): array
    {
        $bounds = config('announcements');

        return [
            'title' => ['bail', 'required', 'string', 'min:'.$bounds['title_min_length'], 'max:'.$bounds['title_max_length'],
                function (string $key, string $value, Closure $fail) {
                    if (strip_tags($value) !== $value || ! preg_match('/[^\s\p{Cf}]/u', $value)) {
                        $fail('عنوان باید متن ساده و قابل نمایش باشد.');
                    }
                }],
            'content' => ['bail', 'required', 'string', function (string $key, string $value, Closure $fail) use ($sanitizer, $bounds) {
                $text = $sanitizer->visibleText($value);
                $length = mb_strlen($text, 'UTF-8');
                if (! preg_match('/[^\s\p{Cf}]/u', $text) || $length < $bounds['content_min_length'] || $length > $bounds['content_max_length']) {
                    $fail('طول متن قابل نمایش اطلاعیه خارج از محدودهٔ مجاز است.');
                }
            }],
            'service_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'move_to_top' => $this->isMethod('PUT') ? ['sometimes', 'boolean'] : ['missing'],
            'sort_order' => 'missing',
            'created_at' => 'missing',
            'updated_at' => 'missing',
            'is_active' => 'missing',
            'image_path' => 'missing',
        ];
    }
}
