<?php

namespace Tests\Feature\Profile;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\ApiTestCase;

class ProfileTest extends ApiTestCase
{
    public function test_current_user_can_be_retrieved_without_sensitive_fields(): void
    {
        $user = $this->createUser(['phone' => '09123456789']);
        $this->actingAs($user);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('phone', '09123456789')
            ->assertJsonPath('role', 'user')
            ->assertJsonPath('is_active', true)
            ->assertJsonMissingPath('password')
            ->assertJsonMissingPath('admin_marker');
    }

    public function test_user_can_update_their_name_without_a_password(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);

        $this->patchJson('/api/profile/name', ['name' => 'New Name'])
            ->assertOk()
            ->assertJsonPath('name', 'New Name');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'New Name',
        ]);
    }

    public function test_name_is_required_and_limited(): void
    {
        $this->actingAs($this->createUser());

        $this->patchJson('/api/profile/name', ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        $this->patchJson('/api/profile/name', ['name' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);
    }

    public function test_phone_update_requires_the_current_password(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->actingAs($user);

        $this->patchJson('/api/profile/phone', ['phone' => '09129999999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->patchJson('/api/profile/phone', [
            'phone' => '09129999999',
            'current_password' => 'wrong-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'phone' => '09123456789',
        ]);
    }

    public function test_user_can_update_their_phone_after_password_confirmation(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->actingAs($user);

        $this->patchJson('/api/profile/phone', [
            'phone' => '+98 912 999 9999',
            'current_password' => 'password123',
        ])
            ->assertOk()
            ->assertJsonPath('phone', '09129999999');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'phone' => '09129999999',
        ]);
    }

    public function test_phone_update_rejects_a_phone_belonging_to_another_user(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->createUser(['phone' => '09129999999']);
        $this->actingAs($user);

        $this->patchJson('/api/profile/phone', [
            'phone' => '09129999999',
            'current_password' => 'password123',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_password_change_requires_current_password_and_confirmation(): void
    {
        $user = $this->createUser(['password' => 'password123']);
        $this->actingAs($user);

        $this->putJson('/api/profile/password', [
            'current_password' => 'wrong-password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'new-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }

    public function test_password_change_invalidates_all_sessions_and_requires_a_new_login(): void
    {
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $this->actingAs($user);

        DB::table('sessions')->insert([
            ['id' => 'profile-session-one', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'profile-session-two', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ]);

        // A password with no uppercase/lowercase/number/symbol mix is valid.
        $this->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'abcdefgh',
            'password_confirmation' => 'abcdefgh',
        ])->assertOk();

        $this->assertGuest('web');
        $this->assertTrue(Hash::check('abcdefgh', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'profile-session-one']);
        $this->assertDatabaseMissing('sessions', ['id' => 'profile-session-two']);

        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'password123',
        ]))->assertUnauthorized();

        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'abcdefgh',
        ]))->assertOk();
    }

    public function test_password_change_fails_without_changing_the_password_when_the_session_driver_is_unsupported(): void
    {
        $user = $this->createUser(['password' => 'password123']);
        $this->actingAs($user);

        config(['session.driver' => 'file']);
        $this->withoutExceptionHandling();

        try {
            $this->putJson('/api/profile/password', [
                'current_password' => 'password123',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

            $this->fail('Expected the password change to fail when sessions cannot be invalidated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('database session driver', $exception->getMessage());
        }

        // The driver check runs before the update, so the stored password is
        // unchanged and the change is not half-applied.
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
        $this->assertFalse(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_password_change_fails_without_changing_the_password_when_the_session_connection_is_mismatched(): void
    {
        $user = $this->createUser(['password' => 'password123']);
        $this->actingAs($user);

        config([
            'database.connections.session_other' => config('database.connections.sqlite'),
            'session.driver' => 'database',
            'session.connection' => 'session_other',
        ]);

        $this->withoutExceptionHandling();

        try {
            $this->putJson('/api/profile/password', [
                'current_password' => 'password123',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

            $this->fail('Expected the password change to fail when the session connection differs.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('match the default database connection', $exception->getMessage());
        }

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
        $this->assertFalse(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_user_can_delete_their_own_account_with_their_password(): void
    {
        Storage::fake('public');

        $user = $this->createUser(['password' => 'password123']);
        $ticket = $this->createTicketWithAttachment($user);

        Storage::disk('public')->put('tickets/result.pdf', 'result');
        Storage::disk('public')->put('tickets/upload.pdf', 'upload');

        $this->actingAs($user);

        $this->deleteJson('/api/profile', [
            'current_password' => 'wrong-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $this->deleteJson('/api/profile', [
            'current_password' => 'password123',
        ])->assertOk();

        $this->assertGuest('web');
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseMissing('ticket_attachments', ['ticket_id' => $ticket->id]);
        Storage::disk('public')->assertMissing('tickets/result.pdf');
        Storage::disk('public')->assertMissing('tickets/upload.pdf');
    }

    public function test_admin_cannot_delete_their_own_account_through_the_profile_flow(): void
    {
        $admin = $this->createAdmin(['password' => 'password123']);
        $this->actingAs($admin);

        $this->deleteJson('/api/profile', [
            'current_password' => 'password123',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }
}
