<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\TurnstileVerifier;
use App\Services\UserSessionManager;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const LOGIN_DECAY_SECONDS = 900;

    private const INVALID_CREDENTIALS_MESSAGE = 'The provided credentials are incorrect.';

    public function register(RegisterRequest $request, TurnstileVerifier $turnstile): JsonResponse
    {
        if (! $turnstile->verify((string) $request->input('cf-turnstile-response'), $request->ip())) {
            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'The security check failed. Please try again.',
            ]);
        }

        $data = $request->validated();

        $user = new User;
        $user->name = $data['name'];
        $user->phone = $data['phone'];
        $user->password = $data['password'];
        $user->role = UserRole::User;
        $user->is_active = true;

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'phone' => 'The phone number has already been taken.',
            ]);
        }

        return response()->json([
            'message' => 'Registration successful.',
            'user' => new UserResource($user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json([
                'message' => 'A stateful session is required.',
            ], 400);
        }

        $phone = PhoneNumber::normalize((string) $request->input('phone'));
        $ipKey = 'login:ip:'.$request->ip();
        $phoneKey = 'login:phone:'.$phone;

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_LOGIN_ATTEMPTS)
            || RateLimiter::tooManyAttempts($phoneKey, self::MAX_LOGIN_ATTEMPTS)) {
            return $this->tooManyLoginAttemptsResponse($ipKey, $phoneKey);
        }

        // Always authenticate through the session guard explicitly. The default
        // guard can be switched to "sanctum" by a previous authenticated request
        // (for example under a long-lived worker or in integration tests).
        $authenticated = PhoneNumber::isValid($phone)
            && Auth::guard('web')->attempt([
                'phone' => $phone,
                'password' => (string) $request->input('password'),
                'is_active' => true,
            ]);

        if (! $authenticated) {
            RateLimiter::hit($ipKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($phoneKey, self::LOGIN_DECAY_SECONDS);

            return response()->json([
                'message' => self::INVALID_CREDENTIALS_MESSAGE,
            ], 401);
        }

        // A successful login proves the phone/password pair, so the phone
        // counter can be reset. Keep the IP counter to prevent a known valid
        // account from being used to bypass the per-IP brute-force limit.
        RateLimiter::clear($phoneKey);

        // Prevent session fixation by issuing a new ID and removing the old row.
        $request->session()->regenerate(true);

        return response()->json([
            'message' => 'Login successful.',
            'user' => new UserResource(Auth::guard('web')->user()),
        ]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request, UserSessionManager $sessions): JsonResponse
    {
        $sessions->logoutCurrent($request);

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    private function tooManyLoginAttemptsResponse(string $ipKey, string $phoneKey): JsonResponse
    {
        $retryAfter = max(
            RateLimiter::availableIn($ipKey),
            RateLimiter::availableIn($phoneKey),
            1
        );

        return response()->json([
            'message' => 'Too many login attempts. Please try again later.',
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
