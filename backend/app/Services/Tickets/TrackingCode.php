<?php

declare(strict_types=1);

namespace App\Services\Tickets;

use Illuminate\Support\Str;

class TrackingCode
{
    /**
     * Keyed requests can be found via the unique tracking index. The external
     * code is opaque, even when two users choose the same short request key.
     */
    public function keyedCandidates(int $owner, int $service, string $keyHash, bool $includePrevious = false): array
    {
        $keys = [config('app.key')];
        if ($includePrevious) {
            array_push($keys, ...config('app.previous_keys', []));
        }
        $codes = [];
        foreach (array_unique($keys) as $secret) {
            for ($slot = 0; $slot < 4; $slot++) {
                $digest = hash_hmac('sha256', "ticket/submission/$owner/$service/$keyHash/$slot", $secret);
                $codes[] = 'K'.strtoupper(substr($digest, 0, 30));
            }
        }

        return $codes;
    }

    public function generate(): string
    {
        return Str::upper(Str::random(20));
    }
}
