<?php

namespace App\Console\Commands;

use App\Actions\Users\CreateAdmin;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('app:create-admin {email : The email the admin signs in with (Clerk)} {--name= : The display name}')]
#[Description('Create an admin (or make an existing user an active admin). No password: sign-in is through Clerk.')]
class CreateAdminCommand extends Command
{
    public function handle(CreateAdmin $createAdmin): int
    {
        $email = trim((string) $this->argument('email'));
        $name = $this->option('name');

        $validator = Validator::make(
            ['email' => $email, 'name' => $name],
            ['email' => ['required', 'email:rfc', 'max:255'], 'name' => ['nullable', 'string', 'max:100']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        ['user' => $user, 'created' => $created] = $createAdmin->handle($email, is_string($name) ? $name : null);

        $this->info($created
            ? "Admin created: {$user->email}. They can now sign in with Clerk using this email."
            : "{$user->email} already existed and is now an active admin.");

        return self::SUCCESS;
    }
}
