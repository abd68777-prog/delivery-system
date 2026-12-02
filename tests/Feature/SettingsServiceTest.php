<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SettingsServiceTest extends TestCase
{
    use RefreshDatabase;

    private SettingsService $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->settings = app(SettingsService::class);
    }

    #[Test]
    public function it_reads_typed_values(): void
    {
        $this->assertSame(150, $this->settings->defaultFee());
        $this->assertSame(0, $this->settings->defaultOfficeShare());
        $this->assertSame(2, $this->settings->maxOpenOrdersPerCaptain());
        $this->assertSame('06:00', $this->settings->workDayStart());
        $this->assertFalse($this->settings->invoiceShowOldCurrency());
        $this->assertTrue($this->settings->alertSoundEnabled());
        $this->assertSame(10, $this->settings->waitingAlertMinutes());
        $this->assertSame(60, $this->settings->lateAlertMinutes());
        $this->assertNull($this->settings->officeName());
    }

    #[Test]
    public function a_missing_key_falls_back_to_the_default(): void
    {
        Setting::query()->where('key', 'late_alert_minutes')->delete();
        $this->settings->flush();

        $this->assertSame(60, $this->settings->lateAlertMinutes());
    }

    #[Test]
    public function updating_writes_and_logs_only_the_changed_keys(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $this->settings->all(); // warm the cache

        $changed = $this->settings->update([
            'default_fee' => 200,
            'max_open_orders_per_captain' => 2, // unchanged
            'office_name' => 'مكتب التوصيل',
        ]);

        $this->assertSame(['default_fee' => 200, 'office_name' => 'مكتب التوصيل'], $changed);

        // The cache is fresh after the change.
        $this->assertSame(200, $this->settings->defaultFee());
        $this->assertSame('مكتب التوصيل', app(SettingsService::class)->officeName());

        $this->assertSame($admin->id, Setting::query()->where('key', 'default_fee')->value('updated_by'));
        $this->assertNull(Setting::query()->where('key', 'max_open_orders_per_captain')->value('updated_by'));

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Settings, $log->entity_type);
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame(['default_fee' => 150, 'office_name' => null], $log->before);
        $this->assertSame(['default_fee' => 200, 'office_name' => 'مكتب التوصيل'], $log->after);
        $this->assertSame($admin->id, $log->user_id);
    }

    #[Test]
    public function an_update_without_changes_writes_nothing(): void
    {
        $this->assertSame([], $this->settings->update(['default_fee' => 150]));
        $this->assertSame(0, ActivityLog::query()->count());
    }
}
