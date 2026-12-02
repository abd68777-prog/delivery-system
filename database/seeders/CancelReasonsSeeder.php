<?php

namespace Database\Seeders;

use App\Models\CancelReason;
use Illuminate\Database\Seeder;

/**
 * The five initial cancellation reasons (SRS §2.5), texts in lang/ar/defaults.php.
 *
 * Seeded only into an empty table, so reasons the admin renamed or
 * deactivated are never added back.
 */
class CancelReasonsSeeder extends Seeder
{
    public function run(): void
    {
        if (CancelReason::query()->exists()) {
            return;
        }

        /** @var list<string> $reasons */
        $reasons = trans('defaults.cancel_reasons', [], 'ar');

        foreach ($reasons as $text) {
            CancelReason::create(['text' => $text, 'is_active' => true]);
        }
    }
}
