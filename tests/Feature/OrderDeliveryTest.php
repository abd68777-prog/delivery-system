<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Delivered: the order is closed (SRS §2.3, §2.4 06, §3.4).
 */
class OrderDeliveryTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->staff = User::factory()->linked()->create();
    }

    #[Test]
    public function staff_closes_the_order_with_the_server_time(): void
    {
        Carbon::setTestNow('2026-12-02 17:30:00');
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/deliver")
            ->assertOk()
            ->assertJsonPath('data.status', 'DELIVERED')
            ->assertJsonPath('data.closed_at', '2026-12-02T17:30:00+03:00')
            ->assertJsonPath('data.captain.id', $order->captain_id)
            ->assertJsonPath('data.status_history.0.event', 'delivered')
            ->assertJsonPath('data.actions.deliver', false);

        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Delivered)->count());
    }

    #[Test]
    public function the_captain_is_freed_and_goes_to_the_end_of_the_queue(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $samer = Captain::factory()->create(['name' => 'سامر', 'last_freed_at' => '2026-12-02 08:00:00']);
        $ahmad = Captain::factory()->create(['name' => 'أحمد', 'last_freed_at' => '2026-12-02 09:00:00']);
        $order = Order::factory()->withCaptain($samer)->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertJsonPath('data.*.name', ['أحمد', 'سامر'])
            ->assertJsonPath('data.*.status', ['available', 'busy']);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/deliver")
            ->assertOk();

        $this->assertSame('2026-12-02 10:00:00', $samer->fresh()?->last_freed_at?->toDateTimeString());

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertJsonPath('data.*.id', [$ahmad->id, $samer->id])
            ->assertJsonPath('data.*.status', ['available', 'available'])
            ->assertJsonPath('data.*.queue_position', [1, 2]);
    }

    #[Test]
    public function a_captain_with_another_open_order_stays_busy(): void
    {
        $captain = Captain::factory()->create(['last_freed_at' => '2026-12-02 09:00:00']);
        Order::factory()->withCaptain($captain)->create();
        $order = Order::factory()->withCaptain($captain)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/deliver")
            ->assertOk();

        $this->assertSame('2026-12-02 09:00:00', $captain->fresh()?->last_freed_at?->toDateTimeString());
    }

    #[Test]
    public function only_an_order_with_a_captain_can_be_delivered(): void
    {
        $waiting = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$waiting->id}/deliver")
            ->assertConflict()
            ->assertJsonPath('code', 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'لا يمكن تنفيذ هذا الإجراء: الطلب بحالة «جديد».');

        $delivered = Order::factory()->withCaptain()->create();
        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$delivered->id}/deliver")->assertOk();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$delivered->id}/deliver")
            ->assertConflict()
            ->assertJsonPath('code', 'INVALID_TRANSITION');

        $this->assertNull($waiting->fresh()?->closed_at);
        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Delivered)->count());
    }

    #[Test]
    public function an_unknown_order_is_not_found(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/orders/999999/deliver')
            ->assertNotFound();
    }
}
