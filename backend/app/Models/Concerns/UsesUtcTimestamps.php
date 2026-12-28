<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Date;

/** Tickets migrations store timezone-less DATETIME values as UTC instants. */
trait UsesUtcTimestamps
{
    public function freshTimestamp()
    {
        return Date::now('UTC');
    }

    protected function asDateTime($value)
    {
        if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d+)?$/D', $value)) {
            return Date::parse($value, 'UTC');
        }

        return parent::asDateTime($value)->utc();
    }
}
