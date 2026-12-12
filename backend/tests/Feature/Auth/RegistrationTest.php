<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ApiTestCase;

class RegistrationTest extends ApiTestCase
{
    public function test_user_can_register_with_only_public_fields(): void
    {
        $response = $this->postJson('/api/register', $this->registrationPayload([
            // These must never be accepted from a public client.
            'role' => 'admin',
            'is_active' => false,
        ]));

        $response->assertCreated()
            ->assertJsonPath('user.name', 'Test User')
            ->assertJsonPath('user.phone', '09123456789')
            ->assertJsonPath('user.role', 'user')
            ->assertJsonPath('user.is_active', true)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('token');

        $this->assertDatabaseHas('users', [
            'phone' => '09123456789',
            'role' => 'user',
            'is_active' => 1,
        ]);

        $user = User::query()->where('phone', '09123456789')->firstOrFail();
        $this->assertTrue(password_verify('password123', $user->password));

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                && $request['secret'] === 'test-secret'
                && $request['response'] === 'test-token';
        });
    }

    public function test_registration_requires_a_turnstile_token(): void
    {
        $payload = $this->registrationPayload();
        unset($payload['cf-turnstile-response']);

        $this->postJson('/api/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertDatabaseMissing('users', ['phone' => '09123456789']);
    }

    public function test_registration_fails_when_turnstile_verification_fails(): void
    {
        $this->fakeTurnstile(false);

        $this->postJson('/api/register', $this->registrationPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cf-turnstile-response']);

        $this->assertDatabaseMissing('users', ['phone' => '09123456789']);
    }

    public function test_registration_rejects_a_duplicate_phone(): void
    {
        $this->createUser(['phone' => '09123456789']);

        $this->postJson('/api/register', $this->registrationPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);

        $this->assertSame(1, User::query()->where('phone', '09123456789')->count());
    }

    public function test_registration_rejects_an_invalid_mobile_number(): void
    {
        $this->postJson('/api/register', $this->registrationPayload([
            'phone' => '08123456789',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_registration_requires_a_password_of_at_least_eight_characters(): void
    {
        $this->postJson('/api/register', $this->registrationPayload([
            'password' => 'short',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_international_phone_format_is_normalized_before_storage(): void
    {
        $this->postJson('/api/register', $this->registrationPayload([
            'phone' => '+98 912 345 6789',
        ]))->assertCreated();

        $this->assertDatabaseHas('users', ['phone' => '09123456789']);
    }

    public function test_persian_digits_are_normalized_before_storage(): void
    {
        $this->postJson('/api/register', $this->registrationPayload([
            'phone' => '۰۹۱۲۳۴۵۶۷۸۹',
        ]))->assertCreated();

        $this->assertDatabaseHas('users', ['phone' => '09123456789']);
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/register', $this->registrationPayload([
                'phone' => '0912345678'.$attempt,
            ]))->assertCreated();
        }

        $this->postJson('/api/register', $this->registrationPayload([
            'phone' => '09123456786',
        ]))
            ->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many registration attempts. Please try again later.');
    }
}
