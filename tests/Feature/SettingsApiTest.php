<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\OfficeShareMode;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The settings screen (SRS §4.7, screen 12) and the public settings.
 */
class SettingsApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->admin = User::factory()->admin()->linked()->create(['name' => 'المدير']);
        $this->staff = User::factory()->linked()->create();
    }

    #[Test]
    public function an_admin_reads_all_settings(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/settings')
            ->assertOk()
            ->assertExactJson(['data' => [
                'office_name' => null,
                'office_phone' => null,
                'office_logo_url' => null,
                'default_fee' => 150,
                'default_office_share' => 0,
                'office_share_mode' => 'fixed',
                'office_share_percent' => 10,
                'max_open_orders_per_captain' => 2,
                'work_day_start' => '06:00',
                'invoice_show_old_currency' => false,
                'alert_sound_enabled' => true,
                'waiting_alert_minutes' => 10,
                'late_alert_minutes' => 60,
                'updated_by' => null,
                'updated_at' => null,
            ]]);
    }

    #[Test]
    public function an_admin_changes_settings_and_only_the_changes_are_logged(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/settings', [
                'office_name' => ' مكتب التوصيل ',
                'default_fee' => '200',
                'max_open_orders_per_captain' => 3,
                'work_day_start' => '06:00', // unchanged
                'alert_sound_enabled' => false,
                'unknown_key' => 'ignored',
            ])
            ->assertOk()
            ->assertJsonPath('data.office_name', 'مكتب التوصيل')
            ->assertJsonPath('data.default_fee', 200)
            ->assertJsonPath('data.max_open_orders_per_captain', 3)
            ->assertJsonPath('data.alert_sound_enabled', false)
            ->assertJsonPath('data.updated_by', ['id' => $this->admin->id, 'name' => 'المدير'])
            ->assertJsonPath('data.updated_at', fn ($value) => is_string($value))
            ->assertJsonMissingPath('data.unknown_key');

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Settings, $log->entity_type);
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertEquals(
            ['office_name' => null, 'default_fee' => 150, 'max_open_orders_per_captain' => 2, 'alert_sound_enabled' => true],
            $log->before,
        );
        $this->assertEquals(
            ['office_name' => 'مكتب التوصيل', 'default_fee' => 200, 'max_open_orders_per_captain' => 3, 'alert_sound_enabled' => false],
            $log->after,
        );
    }

    #[Test]
    public function the_admin_switches_the_office_share_to_a_percentage_of_the_fee(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/settings', ['office_share_mode' => 'percent', 'office_share_percent' => '15'])
            ->assertOk()
            ->assertJsonPath('data.office_share_mode', 'percent')
            ->assertJsonPath('data.office_share_percent', 15);

        $log = ActivityLog::query()->sole();
        $this->assertEquals(['office_share_mode' => 'fixed', 'office_share_percent' => 10], $log->before);
        $this->assertEquals(['office_share_mode' => 'percent', 'office_share_percent' => 15], $log->after);
        $this->assertSame(OfficeShareMode::Percent, app(SettingsService::class)->officeShareMode());
    }

    #[Test]
    public function saving_the_same_values_writes_no_log(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/settings', ['default_fee' => 150, 'work_day_start' => '06:00'])
            ->assertOk();

        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function invalid_values_are_refused_in_arabic(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/settings', [
                'max_open_orders_per_captain' => 6,
                'default_fee' => 150.5,
                'default_office_share' => -1,
                'work_day_start' => '6:00',
                'waiting_alert_minutes' => 0,
                'alert_sound_enabled' => 'maybe',
                'office_share_mode' => 'half',
                'office_share_percent' => 101,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.max_open_orders_per_captain.0', 'يجب أن تكون قيمة الحد الأقصى للطلبات المفتوحة لكل كابتن بين 1 و 5.')
            ->assertJsonPath('errors.work_day_start.0', 'اكتب بداية يوم العمل بالشكل HH:MM، مثل 06:00.')
            ->assertJsonPath('errors.office_share_mode.0', 'قيمة طريقة حساب حصة المكتب المختارة غير صالحة.')
            ->assertJsonPath('errors.office_share_percent.0', 'يجب أن تكون قيمة نسبة حصة المكتب من الأجرة بين 0 و 100.')
            ->assertJsonValidationErrors(['default_fee', 'default_office_share', 'waiting_alert_minutes', 'alert_sound_enabled'], 'errors');

        $this->assertSame(2, app(SettingsService::class)->maxOpenOrdersPerCaptain());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function lowering_the_limit_does_not_touch_orders_already_assigned(): void
    {
        $captainId = $this->captainWithOpenOrders(2);

        $this->actingAsClerkUser($this->admin)
            ->putJson('/api/v1/settings', ['max_open_orders_per_captain' => 1])
            ->assertOk();

        $this->assertSame(1, app(SettingsService::class)->maxOpenOrdersPerCaptain());
        $this->assertSame(2, DB::table('orders')->where('captain_id', $captainId)->where('status', 'CAPTAIN_WITH')->count());
    }

    #[Test]
    public function an_admin_uploads_the_office_logo(): void
    {
        Storage::fake('public');

        $response = $this->actingAsClerkUser($this->admin)
            ->post('/api/v1/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 300)], ['Accept' => 'application/json'])
            ->assertOk();

        $path = app(SettingsService::class)->officeLogoPath();
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $response->assertJsonPath('data.office_logo_url', Storage::disk('public')->url($path));
        $this->assertMatchesOpenApi($response); // multipart: not through json()

        // Staff see it too, for the sidebar and the sign-in screen.
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/settings/public')
            ->assertJsonPath('data.office_logo_url', Storage::disk('public')->url($path));

        $log = ActivityLog::query()->sole();
        $this->assertSame(['office_logo_path' => $path], $log->after);
    }

    #[Test]
    public function the_logo_must_be_a_small_png_or_jpg(): void
    {
        Storage::fake('public');

        $this->actingAsClerkUser($this->admin)
            ->post('/api/v1/settings/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.logo.0', 'يجب أن يكون الشعار ملفاً من نوع: png, jpg, jpeg.');

        $this->actingAsClerkUser($this->admin)
            ->post('/api/v1/settings/logo', ['logo' => UploadedFile::fake()->image('logo.jpg')->size(3000)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.logo.0', 'يجب ألا يتجاوز حجم الشعار 2048 كيلوبايت.');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function staff_cannot_read_or_change_the_settings(): void
    {
        Storage::fake('public');

        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/settings')
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->staff)->putJson('/api/v1/settings', ['default_fee' => 1])
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->staff)
            ->post('/api/v1/settings/logo', ['logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(150, app(SettingsService::class)->defaultFee());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function both_roles_read_the_public_settings_without_the_office_share(): void
    {
        foreach ([$this->admin, $this->staff] as $user) {
            $this->actingAsClerkUser($user)
                ->getJson('/api/v1/settings/public')
                ->assertOk()
                ->assertExactJson(['data' => [
                    'office_name' => null,
                    'office_logo_url' => null,
                    'default_fee' => 150,
                    'max_open_orders_per_captain' => 2,
                    'work_day_start' => '06:00',
                    'alert_sound_enabled' => true,
                    'waiting_alert_minutes' => 10,
                    'late_alert_minutes' => 60,
                ]]);
        }
    }

    #[Test]
    public function the_settings_need_sign_in(): void
    {
        $this->getJson('/api/v1/settings/public')->assertUnauthorized();
    }

    /**
     * A captain with $count orders out for delivery (no Order model yet).
     */
    private function captainWithOpenOrders(int $count): int
    {
        $now = now();
        $customerId = DB::table('customers')->insertGetId(['name' => 'زبون', 'mobile' => '0911111111', 'created_at' => $now, 'updated_at' => $now]);
        $addressId = DB::table('customer_addresses')->insertGetId(['customer_id' => $customerId, 'text' => 'العنوان', 'created_at' => $now, 'updated_at' => $now]);
        $captainId = DB::table('captains')->insertGetId(['name' => 'كابتن', 'mobile' => '0922222222', 'created_at' => $now, 'updated_at' => $now]);

        for ($number = 1; $number <= $count; $number++) {
            DB::table('orders')->insert([
                'number' => $number,
                'customer_id' => $customerId,
                'address_id' => $addressId,
                'customer_name' => 'زبون',
                'customer_mobile' => '0911111111',
                'address_text' => 'العنوان',
                'body' => 'طلب',
                'fee' => 150,
                'captain_id' => $captainId,
                'status' => 'CAPTAIN_WITH',
                'assigned_at' => $now,
                'created_by' => $this->admin->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $captainId;
    }
}
