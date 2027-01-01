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
            $this->validateHtmlSize($html);
            $clean = app(AnnouncementContentSanitizer::class)->clean($html);
            $this->validateHtmlSize($clean);
            $this->merge(['content' => $clean]);
        }
    }

    private function validateHtmlSize(string $html): void
    {
        if (strlen($html) > config('announcements.max_html_bytes')) {
            throw ValidationException::withMessages(['content' => 'حجم محتوای اطلاعیه بیش از حد مجاز است.']);
        }
    }

    public function rules(AnnouncementContentSanitizer $sanitizer): array
    {
        $bounds = config('announcements');
        $serviceId = $this->input('service_id');
        if ($serviceId === null && $this->isJson() && $this->has('service_id')) {
            // ConvertEmptyStringsToNull also turns the invalid JSON string "" into null.
            $serviceId = json_decode($this->getContent())->service_id ?? null;
        }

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
            'service_id' => ['sometimes', $serviceId === null ? 'nullable' : 'required', 'integer:strict', 'min:1'],
            'move_to_top' => $this->isMethod('PUT') ? ['sometimes', 'boolean'] : ['missing'],
            'sort_order' => 'missing',
            'created_at' => 'missing',
            'updated_at' => 'missing',
            'is_active' => 'missing',
            'image_path' => 'missing',
        ];
    }
}
