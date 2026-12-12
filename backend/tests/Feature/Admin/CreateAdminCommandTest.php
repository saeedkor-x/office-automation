<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\ApiTestCase;

class CreateAdminCommandTest extends ApiTestCase
{
    public function test_command_creates_the_single_admin_with_a_hashed_password(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Administrator')
            ->expectsQuestion('Phone', '09120000000')
            ->expectsQuestion('Password', 'password123')
            ->expectsQuestion('Confirm password', 'password123')
            ->assertExitCode(0);

        $admin = User::query()->where('phone', '09120000000')->firstOrFail();

        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertTrue($admin->isActive());
        $this->assertSame(1, $admin->admin_marker);
        $this->assertTrue(password_verify('password123', $admin->password));
        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_command_refuses_to_create_a_second_admin(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Administrator')
            ->expectsQuestion('Phone', '09120000000')
            ->expectsQuestion('Password', 'password123')
            ->expectsQuestion('Confirm password', 'password123')
            ->assertExitCode(0);

        $this->artisan('app:create-admin')
            ->expectsOutput('An administrator account already exists.')
            ->assertExitCode(1);

        $this->assertSame(1, User::query()->where('role', 'admin')->count());
    }

    public function test_command_rejects_an_invalid_phone_number(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Administrator')
            ->expectsQuestion('Phone', '08123456789')
            ->expectsQuestion('Password', 'password123')
            ->expectsQuestion('Confirm password', 'password123')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['phone' => '08123456789']);
    }

    public function test_command_rejects_a_password_shortage_or_mismatch(): void
    {
        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Administrator')
            ->expectsQuestion('Phone', '09120000000')
            ->expectsQuestion('Password', 'short')
            ->expectsQuestion('Confirm password', 'short')
            ->assertExitCode(1);

        $this->artisan('app:create-admin')
            ->expectsQuestion('Name', 'Administrator')
            ->expectsQuestion('Phone', '09120000001')
            ->expectsQuestion('Password', 'password123')
            ->expectsQuestion('Confirm password', 'different-password')
            ->assertExitCode(1);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_constraint_prevents_a_second_admin(): void
    {
        $this->createAdmin();

        $this->expectException(UniqueConstraintViolationException::class);

        User::factory()->admin()->create();
    }
}
