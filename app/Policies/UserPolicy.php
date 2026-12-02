<?php

namespace App\Policies;

use App\Models\User;

/**
 * Only managers can see and manage users.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isManager();
    }

    public function create(User $user): bool
    {
        return $user->isManager();
    }

    public function update(User $user, User $model): bool
    {
        return $user->isManager();
    }
}
