<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected bool $turnstileSuccess = true;

    protected function setUp(): void
    {
        parent::setUp();

        // Sanctum only starts a server-side session for stateful origins.
        $this->withHeader('Origin', 'http://localhost');
        $this->withHeader('Referer', 'http://localhost/');
        $this->withCredentials();

        config([
            'services.turnstile.secret_key' => 'test-secret',
            'services.turnstile.verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        ]);

        $this->turnstileSuccess = true;

        Http::fake([
            'https://challenges.cloudflare.com/*' => function () {
                return Http::response([
                    'success' => $this->turnstileSuccess,
                    'error-codes' => $this->turnstileSuccess ? [] : ['invalid-input-response'],
                ]);
            },
        ]);
    }

    protected function fakeTurnstile(bool $success = true): void
    {
        $this->turnstileSuccess = $success;
    }

    protected function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test User',
            'phone' => '09123456789',
            'password' => 'password123',
            'cf-turnstile-response' => 'test-token',
        ], $overrides);
    }

    protected function loginPayload(array $overrides = []): array
    {
        return array_merge([
            'phone' => '09123456789',
            'password' => 'password123',
        ], $overrides);
    }

    protected function createUser(array $attributes = []): User
    {
        return User::factory()->create($attributes);
    }

    protected function createAdmin(array $attributes = []): User
    {
        return User::factory()->admin()->create($attributes);
    }

    protected function createService(): Service
    {
        return Service::create([
            'title' => 'Test Service',
            'price' => 0,
            'is_active' => true,
        ]);
    }

    protected function createTicketWithAttachment(
        User $user,
        string $resultPath = 'tickets/result.pdf',
        string $attachmentPath = 'tickets/upload.pdf',
    ): Ticket {
        $ticket = Ticket::create([
            'tracking_code' => 'TRK-'.Str::upper(Str::random(12)),
            'user_id' => $user->getKey(),
            'service_id' => $this->createService()->getKey(),
            'result_file_path' => $resultPath,
        ]);

        TicketAttachment::create([
            'ticket_id' => $ticket->getKey(),
            'title' => 'Test Attachment',
            'file_path' => $attachmentPath,
        ]);

        return $ticket;
    }

    /**
     * Reuse the encrypted session cookie returned by a response.
     */
    protected function withSessionCookieFrom(TestResponse $response): static
    {
        $cookie = $this->sessionCookieFrom($response);

        if ($cookie !== null) {
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }

        return $this;
    }

    protected function sessionCookieFrom(TestResponse $response): ?Cookie
    {
        $name = (string) config('session.cookie');

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }
}
