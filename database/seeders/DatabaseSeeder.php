<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Initial data. Every seeder here is safe to run on each container start.
     */
    public function run(): void
    {
        $this->call([
            SettingsSeeder::class,
            CancelReasonsSeeder::class,
            FirstManagerSeeder::class,
        ]);
    }
}
