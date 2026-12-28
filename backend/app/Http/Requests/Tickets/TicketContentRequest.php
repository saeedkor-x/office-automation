<?php

declare(strict_types=1);

namespace App\Http\Requests\Tickets;

use App\Support\FieldDefinitionValidator;
use Illuminate\Foundation\Http\FormRequest;

final class TicketContentRequest extends FormRequest
{
    public function rules(): array
    {
        return ['body' => ['required_without:images', 'nullable', 'string', 'max:'.($this->user()->isAdmin() ? config('tickets.admin_text_max') : FieldDefinitionValidator::MAX_TEXT_LENGTH)],
            'images' => ['required_without:body', 'array', 'min:1', 'max:'.config('tickets.max_images')],
            'images.*' => ['required', 'file', 'image', 'dimensions:min_width=1,min_height=1', 'mimes:jpeg,jpg,png', 'max:'.config('tickets.image_kb')],
            'reply_to_id' => [$this->user()->isAdmin() ? 'prohibited' : 'required', 'integer', 'min:1']];
    }
}
