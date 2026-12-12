<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class TurnstileVerifier
{
    public function verify(?string $token, ?string $ipAddress): bool
    {
        $secret = config('services.turnstile.secret_key');

        if (! is_string($secret) || $secret === '' || ! is_string($token) || $token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('services.turnstile.timeout', 5))
                ->post((string) config('services.turnstile.verify_url'), [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $ipAddress,
                ]);
        } catch (Throwable $exception) {
            Log::warning('Turnstile verification request failed.', [
                'exception' => $exception::class,
            ]);

            return false;
        }

        return $response->successful() && $response->json('success') === true;
    }
}
