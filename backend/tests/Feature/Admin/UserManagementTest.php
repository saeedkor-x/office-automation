<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\ApiTestCase;

class UserManagementTest extends ApiTestCase
{
    public function test_admin_can_list_and_view_users(): void
    {
        $admin = $this->createAdmin();
        $first = $this->createUser();
        $second = $this->createUser();

        $this->actingAs($admin);

        $this->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/admin/users/'.$second->id)
            ->assertOk()
            ->assertJsonPath('id', $second->id)
            ->assertJsonPath('phone', $second->phone)
            ->assertJsonMissingPath('password');
    }

    public function test_admin_can_deactivate_and_reactivate_a_user(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);
        $ticket = $this->createTicketWithAttachment($user);

        DB::table('sessions')->insert([
            ['id' => 'deactivate-session-one', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'deactivate-session-two', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($admin);

        $this->patchJson('/api/admin/users/'.$user->id.'/deactivate')
            ->assertOk()
            ->assertJsonPath('is_active', false);

        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_active' => 0]);
        $this->assertDatabaseMissing('sessions', ['id' => 'deactivate-session-one']);
        $this->assertDatabaseMissing('sessions', ['id' => 'deactivate-session-two']);

        // Deactivation preserves business data.
        $this->assertDatabaseHas('tickets', ['id' => $ticket->id]);

        $this->postJson('/api/login', $this->loginPayload())
            ->assertUnauthorized();

        $this->patchJson('/api/admin/users/'.$user->id.'/activate')
            ->assertOk()
            ->assertJsonPath('is_active', true);

        // Old sessions remain invalid; a fresh login is required.
        $this->assertDatabaseMissing('sessions', ['id' => 'deactivate-session-one']);
        $this->assertDatabaseMissing('sessions', ['id' => 'deactivate-session-two']);

        $this->postJson('/api/login', $this->loginPayload())->assertOk();
    }

    public function test_admin_can_delete_a_user_and_related_data(): void
    {
        Storage::fake('public');

        $admin = $this->createAdmin();
        $user = $this->createUser();
        $ticket = $this->createTicketWithAttachment($user);

        Storage::disk('public')->put('tickets/result.pdf', 'result');
        Storage::disk('public')->put('tickets/upload.pdf', 'upload');

        DB::table('sessions')->insert([
            'id' => 'delete-session',
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => time(),
        ]);

        $this->actingAs($admin);

        $this->deleteJson('/api/admin/users/'.$user->id)->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('tickets', ['id' => $ticket->id]);
        $this->assertDatabaseMissing('ticket_attachments', ['ticket_id' => $ticket->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'delete-session']);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);

        Storage::disk('public')->assertMissing('tickets/result.pdf');
        Storage::disk('public')->assertMissing('tickets/upload.pdf');
    }

    public function test_admin_password_reset_invalidates_all_sessions(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['phone' => '09123456789', 'password' => 'password123']);

        DB::table('sessions')->insert([
            ['id' => 'reset-session-one', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'reset-session-two', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $this->actingAs($admin);

        $this->putJson('/api/admin/users/'.$user->id.'/password', [
            'password' => 'new-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));

        $this->assertDatabaseMissing('sessions', ['id' => 'reset-session-one']);
        $this->assertDatabaseMissing('sessions', ['id' => 'reset-session-two']);

        $this->postJson('/api/login', $this->loginPayload())
            ->assertUnauthorized();

        $this->postJson('/api/login', $this->loginPayload([
            'password' => 'new-password',
        ]))->assertOk();
    }

    public function test_admin_password_reset_fails_without_changing_the_password_when_the_session_driver_is_unsupported(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['password' => 'password123']);

        config(['session.driver' => 'file']);

        $this->actingAs($admin);
        $this->withoutExceptionHandling();

        try {
            $this->putJson('/api/admin/users/'.$user->id.'/password', [
                'password' => 'new-password',
            ]);

            $this->fail('Expected the password reset to fail when sessions cannot be invalidated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('database session driver', $exception->getMessage());
        }

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
        $this->assertFalse(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_admin_password_reset_fails_without_changing_the_password_when_the_session_connection_is_mismatched(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser(['password' => 'password123']);

        $this->actingAs($admin);

        // Resolve the guard before changing the session connection so the test
        // exercises the controller's guard, not the session middleware.
        config([
            'database.connections.session_other' => config('database.connections.sqlite'),
            'session.driver' => 'database',
            'session.connection' => 'session_other',
        ]);

        $this->withoutExceptionHandling();

        try {
            $this->putJson('/api/admin/users/'.$user->id.'/password', [
                'password' => 'new-password',
            ]);

            $this->fail('Expected the password reset to fail when the session connection differs.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('match the default database connection', $exception->getMessage());
        }

        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
        $this->assertFalse(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_admin_cannot_deactivate_or_delete_themselves(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin);

        $this->patchJson('/api/admin/users/'.$admin->id.'/deactivate')
            ->assertForbidden();

        $this->deleteJson('/api/admin/users/'.$admin->id)
            ->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $admin->id,
            'is_active' => 1,
        ]);
    }

    public function test_admin_cannot_reset_their_own_password_through_admin_endpoint(): void
    {
        $admin = $this->createAdmin(['password' => 'password123']);
        $this->actingAs($admin);

        $this->putJson('/api/admin/users/'.$admin->id.'/password', [
            'password' => 'new-password',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('password123', $admin->fresh()->password));
    }

    public function test_deactivation_is_atomic_when_session_invalidation_fails(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();

        config(['session.driver' => 'file']);

        $this->actingAs($admin);
        $this->withoutExceptionHandling();

        try {
            $this->patchJson('/api/admin/users/'.$user->id.'/deactivate');
            $this->fail('Expected deactivation to fail when sessions cannot be invalidated.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('database session driver', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'is_active' => 1,
        ]);
    }

    public function test_deactivation_fails_without_changing_the_user_when_the_session_connection_differs(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();

        $this->actingAs($admin);

        // Resolve the guard before changing the session connection so the test
        // exercises the controller's guard, not the session middleware.
        config([
            'database.connections.session_other' => config('database.connections.sqlite'),
            'session.driver' => 'database',
            'session.connection' => 'session_other',
        ]);

        $this->withoutExceptionHandling();

        try {
            $this->patchJson('/api/admin/users/'.$user->id.'/deactivate');
            $this->fail('Expected deactivation to fail when the session connection differs.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('match the default database connection', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'is_active' => 1,
        ]);
    }

    public function test_admin_password_reset_requires_a_minimum_length(): void
    {
        $admin = $this->createAdmin();
        $user = $this->createUser();
        $this->actingAs($admin);

        $this->putJson('/api/admin/users/'.$user->id.'/password', [
            'password' => 'short',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }
}
