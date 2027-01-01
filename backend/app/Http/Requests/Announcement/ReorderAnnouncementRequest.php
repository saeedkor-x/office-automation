<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ReorderAnnouncementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'announcement_ids' => ['present', 'array', 'list'],
            'announcement_ids.*' => ['required', 'integer:strict', 'min:1', 'distinct:strict'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            // Laravel's associative JSON decoder also turns {"0":1} or {} into a PHP list.
            if ($this->isJson() && ! is_array(json_decode($this->getContent())->announcement_ids ?? null)) {
                $validator->errors()->add('announcement_ids', 'ترتیب باید یک آرایهٔ JSON از شناسه‌ها باشد.');
            }
        }];
    }
}
