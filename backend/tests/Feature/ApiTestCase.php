<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\User;
use App\Services\ServiceCatalogManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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

    protected function createCategory(array $attributes = []): Category
    {
        return Category::create(array_merge([
            'title' => 'Test Category',
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    protected function fieldDefinition(string $key, array $overrides = []): array
    {
        return array_merge([
            'key' => $key,
            'label' => ucfirst(str_replace('_', ' ', $key)),
            'type' => 'text',
            'is_required' => true,
        ], $overrides);
    }

    /**
     * Build a real 1x1 PNG without the GD extension (which is not required by
     * this project's test environment).
     */
    protected function fakePng(string $name = 'image.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
            )
        );
    }

    /**
     * Build a catalog service with a real version-1 form using production
     * business logic. Tests that need a legacy service without a form should
     * use createService() instead.
     *
     * @param  array<int, array<string, mixed>>  $fields
     */
    protected function createServiceWithForm(array $attributes = [], array $fields = []): Service
    {
        if (! array_key_exists('category_ids', $attributes)) {
            $attributes['category_ids'] = [$this->createCategory()->id];
        }

        return app(ServiceCatalogManager::class)->create(
            array_merge([
                'title' => 'Test Service',
                'is_active' => true,
            ], $attributes),
            $fields !== [] ? $fields : [$this->fieldDefinition('full_name')],
            null,
        );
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
