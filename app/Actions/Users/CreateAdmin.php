<?php

namespace App\Actions\Users;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Creates an admin who signs in with Clerk using this email. No password is
 * stored anywhere: Clerk handles sign-in.
 *
 * If the email already belongs to a user, they become an active admin.
 */
class CreateAdmin
{
    /**
     * @return array{user: User, created: bool}
     */
    public function handle(string $email, ?string $name = null): array
    {
        $email = Str::lower(trim($email));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = User::create([
                'email' => $email,
                'name' => filled($name) ? trim($name) : null,
                'role' => UserRole::Admin,
                'is_active' => true,
            ]);

            return ['user' => $user, 'created' => true];
        }

        $user->update(['role' => UserRole::Admin, 'is_active' => true]);

        return ['user' => $user, 'created' => false];
    }
}
