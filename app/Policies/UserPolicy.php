<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Users are managed by whoever has users.manage (the admin, SRS §4.2).
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(Permission::UsersManage);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(Permission::UsersManage);
    }

    public function update(User $user, User $model): bool
    {
        return $user->hasPermission(Permission::UsersManage);
    }
}
