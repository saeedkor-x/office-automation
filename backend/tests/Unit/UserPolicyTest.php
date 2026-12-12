<?php

namespace Tests\Unit;

use App\Enums\UserRole;
use App\Models\User;
use App\Policies\UserPolicy;
use PHPUnit\Framework\TestCase;

class UserPolicyTest extends TestCase
{
    public function test_admin_cannot_reset_their_own_password(): void
    {
        $admin = $this->user(1, UserRole::Admin);

        $this->assertFalse((new UserPolicy)->resetPassword($admin, $admin));
    }

    public function test_admin_cannot_reset_another_admin_password(): void
    {
        $admin = $this->user(1, UserRole::Admin);
        $otherAdmin = $this->user(2, UserRole::Admin);

        $this->assertFalse((new UserPolicy)->resetPassword($admin, $otherAdmin));
    }

    public function test_admin_can_reset_a_normal_user_password(): void
    {
        $admin = $this->user(1, UserRole::Admin);
        $user = $this->user(2, UserRole::User);

        $this->assertTrue((new UserPolicy)->resetPassword($admin, $user));
    }

    public function test_normal_user_cannot_reset_passwords(): void
    {
        $user = $this->user(1, UserRole::User);
        $target = $this->user(2, UserRole::User);

        $this->assertFalse((new UserPolicy)->resetPassword($user, $target));
    }

    private function user(int $id, UserRole $role): User
    {
        return (new User)->forceFill([
            'id' => $id,
            'role' => $role,
        ]);
    }
}
