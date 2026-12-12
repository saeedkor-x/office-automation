<?php

namespace Tests\Feature\Auth;

use Tests\Feature\ApiTestCase;

class AuthorizationTest extends ApiTestCase
{
    public function test_guests_cannot_access_authenticated_endpoints(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->patchJson('/api/profile/name', ['name' => 'Name'])->assertUnauthorized();
        $this->getJson('/api/admin/users')->assertUnauthorized();
    }

    public function test_regular_users_cannot_access_admin_user_management(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $this->actingAs($user);

        $this->getJson('/api/admin/users')->assertForbidden();
        $this->getJson('/api/admin/users/'.$other->id)->assertForbidden();
        $this->patchJson('/api/admin/users/'.$other->id.'/deactivate')->assertForbidden();
        $this->putJson('/api/admin/users/'.$other->id.'/password', [
            'password' => 'new-password',
        ])->assertForbidden();
        $this->deleteJson('/api/admin/users/'.$other->id)->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $other->id, 'is_active' => 1]);
    }

    public function test_inactive_users_cannot_access_authenticated_endpoints(): void
    {
        $user = $this->createUser(['is_active' => false]);
        $this->actingAs($user);

        $this->getJson('/api/me')->assertForbidden();
        $this->assertGuest('web');
    }
}
