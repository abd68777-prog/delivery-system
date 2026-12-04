<?php

namespace Tests\Feature;

use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The alerts "waiting for a captain" and "late" (SRS §6, alerts 02 and 03;
 * durations from the settings §4.7), from the server clock at their limits.
 */
class OrderAlertsTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private Captain $captain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class); // waiting 10, late 60
        $this->staff = User::factory()->linked()->create();
        $this->captain = Captain::factory()->create();
        $this->travelTo(Carbon::parse('2026-12-04 15:00:00', 'Asia/Damascus'));
    }

    #[Test]
    public function a_waiting_order_alerts_once_it_has_waited_the_full_ten_minutes(): void
    {
        $id = $this->createOrder();

        $this->travelTo(Carbon::parse('2026-12-04 15:09:59', 'Asia/Damascus'));
        $this->assertWaiting($id, 9, false);

        $this->travelTo(Carbon::parse('2026-12-04 15:10:00', 'Asia/Damascus'));
        $this->assertWaiting($id, 10, true);
    }

    #[Test]
    public function an_order_alerts_late_once_it_has_been_with_the_captain_sixty_minutes(): void
    {
        $id = $this->createOrder(['captain_id' => $this->captain->id]);

        $this->travelTo(Carbon::parse('2026-12-04 15:59:59', 'Asia/Damascus'));
        $this->assertLate($id, null, false);

        $this->travelTo(Carbon::parse('2026-12-04 16:00:00', 'Asia/Damascus'));
        $this->assertLate($id, 60, true);
    }

    #[Test]
    public function an_order_taken_back_from_its_captain_waits_from_that_moment(): void
    {
        $id = $this->createOrder(); // queued 15:00

        $this->travelTo(Carbon::parse('2026-12-04 15:20:00', 'Asia/Damascus'));
        $this->asStaff()->postJson("/api/v1/orders/{$id}/assign", ['captain_id' => $this->captain->id])->assertOk();

        $this->travelTo(Carbon::parse('2026-12-04 15:50:00', 'Asia/Damascus'));
        $this->asStaff()->postJson("/api/v1/orders/{$id}/unassign")
            ->assertOk()
            ->assertJsonPath('data.queued_at', '2026-12-04T15:50:00+03:00')
            ->assertJsonPath('data.alerts.waiting_minutes', 0)
            ->assertJsonPath('data.alerts.is_waiting_alert', false)
            ->assertJsonPath('data.alerts.is_late', false);

        $this->travelTo(Carbon::parse('2026-12-04 16:00:00', 'Asia/Damascus'));
        $this->assertWaiting($id, 10, true);
    }

    #[Test]
    public function the_durations_come_from_the_settings(): void
    {
        $waiting = $this->createOrder();
        $late = $this->createOrder(['captain_id' => $this->captain->id]);

        $this->setSetting('waiting_alert_minutes', 3);
        $this->setSetting('late_alert_minutes', 5);

        $this->travelTo(Carbon::parse('2026-12-04 15:05:00', 'Asia/Damascus'));
        $this->assertWaiting($waiting, 5, true);
        $this->assertLate($late, 5, true);
    }

    #[Test]
    public function a_closed_order_has_no_alert(): void
    {
        $id = $this->createOrder(['captain_id' => $this->captain->id]);
        $this->asStaff()->postJson("/api/v1/orders/{$id}/deliver")->assertOk();

        $this->travelTo(Carbon::parse('2026-12-04 18:00:00', 'Asia/Damascus'));

        $this->asStaff()->getJson("/api/v1/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.alerts', [
                'waiting_minutes' => null,
                'is_waiting_alert' => false,
                'late_minutes' => null,
                'is_late' => false,
            ]);
    }

    /**
     * The same values on the board, the orders list and the order's page,
     * with the server time to count from.
     */
    private function assertWaiting(int $id, int $minutes, bool $alert): void
    {
        $this->asStaff()->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.server_time', now()->toIso8601String())
            ->assertJsonPath('data.queue.0.id', $id)
            ->assertJsonPath('data.queue.0.alerts.waiting_minutes', $minutes)
            ->assertJsonPath('data.queue.0.alerts.is_waiting_alert', $alert);

        $this->asStaff()->getJson('/api/v1/orders?status=NEW')
            ->assertOk()
            ->assertHeader('X-Server-Time', now()->toIso8601String())
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.alerts.waiting_minutes', $minutes)
            ->assertJsonPath('data.0.alerts.is_waiting_alert', $alert);

        $this->asStaff()->getJson("/api/v1/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.alerts.waiting_minutes', $minutes)
            ->assertJsonPath('data.alerts.is_waiting_alert', $alert);
    }

    /**
     * The same values on the board (captain's card), the orders list and the
     * captain's file.
     */
    private function assertLate(int $id, ?int $minutes, bool $late): void
    {
        $this->asStaff()->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.captains.busy.0.current_orders.0.id', $id)
            ->assertJsonPath('data.captains.busy.0.current_orders.0.is_late', $late);

        $this->asStaff()->getJson('/api/v1/orders?status=CAPTAIN_WITH')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.alerts.late_minutes', $minutes)
            ->assertJsonPath('data.0.alerts.is_late', $late);

        $this->asStaff()->getJson("/api/v1/captains/{$this->captain->id}")
            ->assertOk()
            ->assertJsonPath('data.open_orders.0.id', $id)
            ->assertJsonPath('data.open_orders.0.alerts.late_minutes', $minutes)
            ->assertJsonPath('data.open_orders.0.alerts.is_late', $late);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createOrder(array $overrides = []): int
    {
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->create(['customer_id' => $customer->id]);

        return (int) $this->asStaff()->postJson('/api/v1/orders', $overrides + [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'address_id' => $address->id,
            'body' => 'طلب',
        ])->assertCreated()->json('data.id');
    }

    private function asStaff(): static
    {
        return $this->actingAsClerkUser($this->staff);
    }

    private function setSetting(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
        app(SettingsService::class)->flush();
    }
}
