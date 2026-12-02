<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Creates the first manager from FIRST_MANAGER_EMAIL. Safe to run more than once.
 */
class FirstManagerSeeder extends Seeder
{
    public function run(): void
    {
        $email = config('auth.first_manager.email');

        if (blank($email)) {
            $this->command?->warn('FIRST_MANAGER_EMAIL is not set; skipping the first manager.');

            return;
        }

        $user = User::query()->firstOrCreate(
            ['email' => Str::lower(trim($email))],
            [
                'name' => config('auth.first_manager.name'),
                'role' => UserRole::Manager,
                'is_active' => true,
            ],
        );

        $this->command?->info("First manager: {$user->email}");
    }
}
