<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ServiceSubmission;
use App\Models\User;

final class ServiceSubmissionPolicy
{
    public function view(User $user, ServiceSubmission $submission): bool
    {
        return $user->isAdmin() || $submission->user_id === $user->id;
    }
}
