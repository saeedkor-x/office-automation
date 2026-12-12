<?php

namespace App\Policies;

use App\Models\User;

final class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, User $target): bool
    {
        return $user->isAdmin();
    }

    public function deactivate(User $user, User $target): bool
    {
        return $this->managesUser($user, $target);
    }

    public function activate(User $user, User $target): bool
    {
        return $this->managesUser($user, $target);
    }

    public function delete(User $user, User $target): bool
    {
        return $this->managesUser($user, $target);
    }

    public function resetPassword(User $user, User $target): bool
    {
        return $this->managesUser($user, $target);
    }

    private function managesUser(User $user, User $target): bool
    {
        return $user->isAdmin()
            && ! $user->is($target)
            && ! $target->isAdmin();
    }
}
