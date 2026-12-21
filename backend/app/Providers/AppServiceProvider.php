<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Keep the existing API contract where a single user object is returned
        // directly instead of being wrapped in a "data" key.
        JsonResource::withoutWrapping();

        RateLimiter::for('registration', function (Request $request) {
            return Limit::perMinute(5)
                ->by($request->ip())
                ->response(fn () => response()->json([
                    'message' => 'Too many registration attempts. Please try again later.',
                ], 429));
        });

        RateLimiter::for('service-submissions', function (Request $request) {
            $maxAttempts = max(
                1,
                (int) config('service_submissions.rate_limit.max_attempts', 10)
            );
            $decayMinutes = max(
                1,
                (int) config('service_submissions.rate_limit.decay_minutes', 1)
            );
            $userId = $request->user()?->getAuthIdentifier();
            $key = $userId !== null ? 'user:'.$userId : 'ip:'.$request->ip();

            return Limit::perMinute($maxAttempts, $decayMinutes)
                ->by($key)
                ->response(fn (Request $request, array $headers) => response()->json([
                    'message' => 'Too many submission attempts. Please try again later.',
                ], 429, $headers));
        });
    }
}
