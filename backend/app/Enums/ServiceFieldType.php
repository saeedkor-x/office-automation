<?php

declare(strict_types=1);

namespace App\Enums;

enum ServiceFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Textarea = 'textarea';
    case Select = 'select';
    case Radio = 'radio';
    case Checkbox = 'checkbox';
    case File = 'file';

    /**
     * Selectable types store a list of allowed {value, label} options.
     */
    public function hasOptions(): bool
    {
        return in_array($this, [self::Select, self::Radio, self::Checkbox], true);
    }

    /**
     * Checkbox answers are arrays of selected option values.
     */
    public function isMultiValued(): bool
    {
        return $this === self::Checkbox;
    }

    public function isFile(): bool
    {
        return $this === self::File;
    }
}
