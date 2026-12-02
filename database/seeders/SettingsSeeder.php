<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * The initial settings of SRS §4.7 (config/settings.php).
 *
 * Runs on every container start, so it only adds missing keys and never
 * overwrites a value the admin changed.
 */
class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array<string, mixed> $defaults */
        $defaults = config('settings.defaults');
        $existing = Setting::query()->pluck('key')->all();

        foreach ($defaults as $key => $value) {
            if (! in_array($key, $existing, true)) {
                Setting::create(['key' => $key, 'value' => $value]);
            }
        }
    }
}
