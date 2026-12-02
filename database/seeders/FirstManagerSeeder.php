<?php

namespace Database\Seeders;

use App\Actions\Users\CreateAdmin;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Creates the first manager from FIRST_MANAGER_EMAIL (used by Docker on start).
 * Same as `php artisan app:create-admin`. Safe to run more than once; never
 * touches an existing user, so an admin's later changes are kept.
 */
class FirstManagerSeeder extends Seeder
{
    public function run(CreateAdmin $createAdmin): void
    {
        $email = config('auth.first_manager.email');

        if (blank($email)) {
            $this->command?->warn('FIRST_MANAGER_EMAIL is not set; skipping the first manager. Use: php artisan app:create-admin <email>');

            return;
        }

        if (User::query()->where('email', strtolower(trim($email)))->exists()) {
            return;
        }

        $user = $createAdmin->handle($email, config('auth.first_manager.name'))['user'];

        $this->command?->info("First manager: {$user->email}");
    }
}
