<?php

namespace Tests\Feature\Database;

use App\Models\CancelReason;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InitialDataTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function db_seed_gives_the_initial_settings_of_the_srs(): void
    {
        $this->seed();

        $this->assertSame([
            'alert_sound_enabled' => true,
            'default_fee' => 150,
            'default_office_share' => 0,
            'invoice_show_old_currency' => false,
            'late_alert_minutes' => 60,
            'max_open_orders_per_captain' => 2,
            'office_logo_path' => null,
            'office_name' => null,
            'office_phone' => null,
            'office_share_mode' => 'fixed',
            'office_share_percent' => 10,
            'waiting_alert_minutes' => 10,
            'work_day_start' => '06:00',
        ], Setting::query()->orderBy('key')->pluck('value', 'key')->all());
    }

    #[Test]
    public function db_seed_gives_the_five_cancel_reasons(): void
    {
        $this->seed();

        $this->assertSame(
            ['الزبون ألغى', 'لا رد', 'الغرض غير متوفر', 'طلب مكرر', 'غير ذلك'],
            CancelReason::query()->orderBy('id')->pluck('text')->all(),
        );
        $this->assertSame(5, CancelReason::query()->where('is_active', true)->count());
    }

    #[Test]
    public function seeding_again_never_overwrites_what_the_admin_changed(): void
    {
        $this->seed();

        Setting::query()->where('key', 'default_fee')->update(['value' => json_encode(200)]);
        Setting::query()->where('key', 'office_phone')->delete(); // a key missing after an upgrade
        CancelReason::query()->first()?->update(['text' => 'سبب معدّل', 'is_active' => false]);

        $this->seed();

        $this->assertSame(200, Setting::query()->where('key', 'default_fee')->value('value'));
        $this->assertTrue(Setting::query()->where('key', 'office_phone')->exists());
        $this->assertSame(5, CancelReason::query()->count());
        $this->assertSame('سبب معدّل', CancelReason::query()->orderBy('id')->value('text'));
    }

    #[Test]
    public function the_first_manager_seeder_keeps_an_existing_users_role(): void
    {
        config(['auth.first_manager.email' => 'boss@example.com']);
        $this->seed();

        User::query()->where('email', 'boss@example.com')->update(['is_active' => false]);
        $this->seed();

        $this->assertFalse(User::query()->where('email', 'boss@example.com')->value('is_active'));
    }

    #[Test]
    public function no_password_is_written_in_the_seeders_or_commands(): void
    {
        $files = array_merge(
            glob(base_path('database/seeders/*.php')) ?: [],
            glob(base_path('app/Console/Commands/*.php')) ?: [],
            glob(base_path('app/Actions/Users/*.php')) ?: [],
        );

        foreach ($files as $file) {
            $this->assertDoesNotMatchRegularExpression('/[\'"]password[\'"]\s*=>|Hash::make|bcrypt\(/i', file_get_contents($file), $file);
        }
    }
}
