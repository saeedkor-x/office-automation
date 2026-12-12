<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Feature\ApiTestCase;

class SessionBehaviorTest extends ApiTestCase
{
    public function test_logout_invalidates_only_the_current_device_session(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);

        $response = $this->getJson('/api/me')->assertOk();
        $currentSessionId = session()->getId();

        DB::table('sessions')->insert([
            'id' => 'other-device-session',
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->withSessionCookieFrom($response);

        $this->postJson('/api/logout')->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => $currentSessionId]);
        $this->assertDatabaseHas('sessions', [
            'id' => 'other-device-session',
            'user_id' => $user->id,
        ]);
    }

    public function test_logout_does_not_invalidate_another_users_session(): void
    {
        $user = $this->createUser();
        $otherUser = $this->createUser();

        DB::table('sessions')->insert([
            'id' => 'other-user-session',
            'user_id' => $otherUser->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($user);

        $this->postJson('/api/logout')->assertOk();

        $this->assertDatabaseHas('sessions', [
            'id' => 'other-user-session',
            'user_id' => $otherUser->id,
        ]);
    }

    public function test_multiple_devices_can_log_in_at_the_same_time(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        // Each request represents a separate device because no session cookie
        // is reused between the two logins.
        $this->postJson('/api/login', $this->loginPayload())->assertOk();
        $this->postJson('/api/login', $this->loginPayload())->assertOk();

        $this->assertSame(
            2,
            DB::table('sessions')->where('user_id', $user->id)->count()
        );
    }

    public function test_deactivation_invalidates_a_real_session_and_reactivation_does_not_restore_it(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->createAdmin(['phone' => '09120000000', 'password' => 'password123']);

        $userCookie = $this->loginAs('09123456789');

        // The real session cookie authenticates the user.
        $this->resetHttpState();
        $this->withUnencryptedCookie($userCookie->getName(), $userCookie->getValue());
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);

        // Sign in as an admin with its own real session cookie.
        $adminCookie = $this->loginAs('09120000000');

        $this->resetHttpState();
        $this->withUnencryptedCookie($adminCookie->getName(), $adminCookie->getValue());
        $this->patchJson('/api/admin/users/'.$user->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('is_active', false);

        // The deleted session is rejected even though the cookie is unchanged.
        $this->resetHttpState();
        $this->withUnencryptedCookie($userCookie->getName(), $userCookie->getValue());
        $this->getJson('/api/me')->assertUnauthorized();

        // Reactivate the account with the still-valid admin session.
        $this->resetHttpState();
        $this->withUnencryptedCookie($adminCookie->getName(), $adminCookie->getValue());
        $this->patchJson('/api/admin/users/'.$user->id.'/activate')
            ->assertOk()
            ->assertJsonPath('is_active', true);

        // Reactivation must not restore the old session.
        $this->resetHttpState();
        $this->withUnencryptedCookie($userCookie->getName(), $userCookie->getValue());
        $this->getJson('/api/me')->assertUnauthorized();

        // A fresh login is required and produces a working session.
        $freshCookie = $this->loginAs('09123456789');

        $this->resetHttpState();
        $this->withUnencryptedCookie($freshCookie->getName(), $freshCookie->getValue());
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_deactivation_invalidates_all_real_device_sessions(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->createAdmin(['phone' => '09120000000', 'password' => 'password123']);

        $firstCookie = $this->loginAs('09123456789');
        $secondCookie = $this->loginAs('09123456789');

        $this->assertNotSame($firstCookie->getValue(), $secondCookie->getValue());
        $this->assertSame(2, DB::table('sessions')->where('user_id', $user->id)->count());

        foreach ([$firstCookie, $secondCookie] as $cookie) {
            $this->resetHttpState();
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
            $this->getJson('/api/me')
                ->assertOk()
                ->assertJsonPath('id', $user->id);
        }

        $adminCookie = $this->loginAs('09120000000');

        $this->resetHttpState();
        $this->withUnencryptedCookie($adminCookie->getName(), $adminCookie->getValue());
        $this->patchJson('/api/admin/users/'.$user->id.'/deactivate')->assertOk();

        foreach ([$firstCookie, $secondCookie] as $cookie) {
            $this->resetHttpState();
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
            $this->getJson('/api/me')->assertUnauthorized();
        }

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
    }

    private function loginAs(string $phone): Cookie
    {
        $this->resetHttpState();
        $this->withUnencryptedCookie((string) config('session.cookie'), '');

        $response = $this->postJson('/api/login', $this->loginPayload([
            'phone' => $phone,
        ]))->assertOk();

        $cookie = $this->sessionCookieFrom($response);
        $this->assertNotNull($cookie);

        return $cookie;
    }

    /**
     * Forget the in-memory auth and session driver instances so each simulated
     * request starts from its cookie, as it would in a real HTTP request.
     */
    private function resetHttpState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }

    public function test_session_configuration_matches_the_requirements(): void
    {
        $this->assertSame(10080, (int) config('session.lifetime'));
        $this->assertFalse((bool) config('session.expire_on_close'));
        $this->assertSame(['web'], config('sanctum.guard'));
        $this->assertTrue((bool) config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }

    public function test_user_model_does_not_support_bearer_tokens(): void
    {
        $this->assertFalse(method_exists(User::class, 'createToken'));
        $this->assertNotContains(
            HasApiTokens::class,
            class_uses_recursive(User::class)
        );
    }
}
