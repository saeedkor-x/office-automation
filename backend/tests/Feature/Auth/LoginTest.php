<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use Tests\Feature\ApiTestCase;

class LoginTest extends ApiTestCase
{
    public function test_user_can_login_with_phone_and_password(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $response = $this->postJson('/api/login', $this->loginPayload());

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.phone', '09123456789')
            ->assertJsonPath('user.role', 'user')
            ->assertJsonMissingPath('token');

        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_can_login_through_the_same_endpoint(): void
    {
        $admin = $this->createAdmin(['phone' => '09120000000', 'password' => 'password123']);

        $response = $this->postJson('/api/login', $this->loginPayload([
            'phone' => '09120000000',
        ]));

        $response->assertOk()
            ->assertJsonPath('user.id', $admin->id)
            ->assertJsonPath('user.role', UserRole::Admin->value)
            ->assertJsonMissingPath('token');
    }

    public function test_login_normalizes_the_phone_number(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->postJson('/api/login', $this->loginPayload([
            'phone' => '+98 912 345 6789',
        ]))->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_login_returns_a_generic_error_for_a_wrong_password(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'wrong-password',
        ]))
            ->assertUnauthorized()
            ->assertJsonPath('message', 'The provided credentials are incorrect.')
            ->assertJsonMissingPath('user');

        $this->assertGuest();
        $this->assertNotNull($user);
    }

    public function test_login_returns_the_same_generic_error_for_an_unknown_phone(): void
    {
        $this->postJson('/api/login', $this->loginPayload([
            'phone' => '09999999999',
            'password' => 'password123',
        ]))
            ->assertUnauthorized()
            ->assertJsonPath('message', 'The provided credentials are incorrect.')
            ->assertJsonMissingPath('user');

        $this->assertGuest();
    }

    public function test_inactive_users_cannot_log_in_and_receive_the_generic_error(): void
    {
        $this->createUser([
            'phone' => '09123456789',
            'password' => 'password123',
            'is_active' => false,
        ]);

        $this->postJson('/api/login', $this->loginPayload())
            ->assertUnauthorized()
            ->assertJsonPath('message', 'The provided credentials are incorrect.')
            ->assertJsonMissingPath('user');

        $this->assertGuest();
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', $this->loginPayload([
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        $response = $this->postJson('/api/login', $this->loginPayload());

        $response->assertTooManyRequests()
            ->assertJsonPath('message', 'Too many login attempts. Please try again later.');

        $this->assertNotNull($response->headers->get('Retry-After'));
        $this->assertGuest();
    }

    public function test_successful_login_clears_the_phone_failure_counter(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        // Four failures from IP A leave both the phone and the IP-A counter at 4.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/login', $this->loginPayload([
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        // A successful login from a different IP clears the phone counter without
        // touching IP A's counter.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2']);

        $this->postJson('/api/login', $this->loginPayload())->assertOk();

        // Five failures from five fresh IPs must all be allowed. If the phone
        // counter had not been cleared, it would already be at 4 and the second
        // of these attempts would be blocked with 429.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.1.0.'.$attempt]);

            $this->postJson('/api/login', $this->loginPayload([
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        // The phone counter is now at 5 again, so the next attempt is blocked.
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1']);

        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'wrong-password',
        ]))->assertTooManyRequests();
    }

    public function test_successful_login_keeps_the_ip_failure_counter(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.2.0.1']);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/login', $this->loginPayload([
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        // The successful login clears the phone counter but intentionally keeps
        // the IP counter at 4.
        $this->postJson('/api/login', $this->loginPayload())->assertOk();

        // The next failure is allowed and exhausts the IP counter.
        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'wrong-password',
        ]))->assertUnauthorized();

        // The retained IP counter now blocks the following attempt.
        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'wrong-password',
        ]))->assertTooManyRequests();
    }

    public function test_login_rate_limit_expires_after_fifteen_minutes(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.3.0.1']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', $this->loginPayload([
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        $this->postJson('/api/login', $this->loginPayload())->assertTooManyRequests();

        $this->travel(15)->minutes();

        $this->postJson('/api/login', $this->loginPayload())->assertOk();
    }

    public function test_login_rate_limit_is_keyed_by_normalized_phone_across_ips(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.1']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/login', $this->loginPayload([
                'phone' => '+98 912 345 6789',
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        // A different IP is still blocked because the normalized phone reached
        // the failure limit on its own counter.
        $this->withServerVariables(['REMOTE_ADDR' => '10.10.10.2']);

        $this->postJson('/api/login', $this->loginPayload())
            ->assertTooManyRequests();
    }

    public function test_login_rate_limit_is_keyed_by_ip_across_phones(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $this->withServerVariables(['REMOTE_ADDR' => '10.20.20.1']);

        foreach ([
            '09120000001',
            '09120000002',
            '09120000003',
            '09120000004',
            '09120000005',
        ] as $phone) {
            $this->postJson('/api/login', $this->loginPayload([
                'phone' => $phone,
                'password' => 'wrong-password',
            ]))->assertUnauthorized();
        }

        // The IP counter is exhausted even though the valid phone's counter
        // has never been incremented.
        $this->postJson('/api/login', $this->loginPayload())
            ->assertTooManyRequests();
    }

    public function test_login_regenerates_the_session_identifier(): void
    {
        $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        $cookieResponse = $this->get('/sanctum/csrf-cookie');
        $cookieResponse->assertNoContent();

        $oldSessionId = session()->getId();

        $this->withSessionCookieFrom($cookieResponse);

        $this->postJson('/api/login', $this->loginPayload())->assertOk();

        $this->assertNotSame($oldSessionId, session()->getId());
        $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
    }
}
