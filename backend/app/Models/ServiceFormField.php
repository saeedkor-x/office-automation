<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ServiceFieldType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceFormField extends Model
{
    protected $fillable = [
        'form_version_id',
        'key',
        'label',
        'type',
        'is_required',
        'placeholder',
        'help_text',
        'options',
        'validation',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => ServiceFieldType::class,
            'is_required' => 'boolean',
            'options' => 'array',
            'validation' => 'array',
            'sort_order' => 'integer',
        ];
    }

    public function formVersion(): BelongsTo
    {
        return $this->belongsTo(ServiceFormVersion::class, 'form_version_id');
    }
}
