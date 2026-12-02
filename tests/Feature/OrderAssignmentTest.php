<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Assign, reassign and unassign (SRS §2.4 03-05, §2.5, §2.8, §3.4, §6 06).
 */
class OrderAssignmentTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class); // limit 2
        $this->staff = User::factory()->linked()->create();
    }

    #[Test]
    public function a_waiting_order_is_assigned_to_an_available_captain(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $order = Order::factory()->create();
        $captain = Captain::factory()->create(['name' => 'أحمد']);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $captain->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'CAPTAIN_WITH')
            ->assertJsonPath('data.captain.name', 'أحمد')
            ->assertJsonPath('data.assigned_at', '2026-12-02T15:00:00+03:00')
            ->assertJsonPath('data.delivery_method', 'print')
            ->assertJsonPath('data.status_history.0.event', 'assigned');

        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Assigned)->count());
    }

    #[Test]
    public function the_last_place_goes_to_the_first_request_and_the_second_order_stays_waiting(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->withCaptain($captain)->create(); // 1 of 2
        $first = Order::factory()->create();
        $second = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$first->id}/assign", ['captain_id' => $captain->id, 'confirm_busy' => true])
            ->assertOk();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$second->id}/assign", ['captain_id' => $captain->id, 'confirm_busy' => true])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'الكابتن وصل للحد، اختر غيره.',
                'code' => 'CAPTAIN_LIMIT_REACHED',
                'context' => ['captain_id' => $captain->id, 'open_orders' => 2, 'max_open_orders' => 2],
            ]);

        $second->refresh();
        $this->assertSame('NEW', $second->status->value);
        $this->assertNull($second->captain_id);
    }

    #[Test]
    public function a_busy_captain_needs_a_confirmation_showing_his_current_address(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->withCaptain($captain)->create(['number' => 77, 'address_text' => 'حي الميدان']);
        $order = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $captain->id])
            ->assertConflict()
            ->assertJsonPath('code', 'CAPTAIN_BUSY_CONFIRM_REQUIRED')
            ->assertJsonPath('message', 'معه طلب إلى حي الميدان، إضافة طلب ثانٍ؟')
            ->assertJsonPath('context.current_orders', [['number' => 77, 'address_text' => 'حي الميدان']]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $captain->id, 'confirm_busy' => true])
            ->assertOk()
            ->assertJsonPath('data.delivery_method', 'whatsapp');
    }

    #[Test]
    public function absent_and_deactivated_captains_are_refused(): void
    {
        $order = Order::factory()->create();
        $absent = Captain::factory()->create();
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);
        $inactive = Captain::factory()->inactive()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $absent->id])
            ->assertConflict()->assertJsonPath('code', 'CAPTAIN_ABSENT');

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $inactive->id])
            ->assertConflict()->assertJsonPath('code', 'CAPTAIN_INACTIVE');

        $this->assertSame('NEW', $order->fresh()?->status->value);
    }

    #[Test]
    public function an_order_that_is_not_waiting_cannot_be_assigned(): void
    {
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => Captain::factory()->create()->id])
            ->assertConflict()
            ->assertJsonPath('code', 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'لا يمكن تنفيذ هذا الإجراء: الطلب بحالة «مع الكابتن».');
    }

    #[Test]
    public function reassigning_frees_the_previous_captain_when_it_was_his_last_order(): void
    {
        Carbon::setTestNow('2026-12-02 16:00:00');
        $old = Captain::factory()->create(['last_freed_at' => '2026-12-02 09:00:00']);
        $new = Captain::factory()->create(['name' => 'سامر']);
        $order = Order::factory()->withCaptain($old)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/reassign", ['captain_id' => $new->id])
            ->assertOk()
            ->assertJsonPath('data.captain.name', 'سامر')
            ->assertJsonPath('data.status_history.0.event', 'reassigned');

        $this->assertSame('2026-12-02 16:00:00', $old->fresh()?->last_freed_at?->toDateTimeString());
    }

    #[Test]
    public function reassigning_keeps_the_previous_captain_busy_when_he_has_other_orders(): void
    {
        $old = Captain::factory()->create(['last_freed_at' => '2026-12-02 09:00:00']);
        Order::factory()->withCaptain($old)->create();
        $order = Order::factory()->withCaptain($old)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/reassign", ['captain_id' => Captain::factory()->create()->id])
            ->assertOk();

        $this->assertSame('2026-12-02 09:00:00', $old->fresh()?->last_freed_at?->toDateTimeString());
    }

    #[Test]
    public function reassigning_follows_the_same_rules_for_the_new_captain(): void
    {
        $full = Captain::factory()->create();
        Order::factory()->withCaptain($full)->count(2)->create();
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/reassign", ['captain_id' => $full->id, 'confirm_busy' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'CAPTAIN_LIMIT_REACHED');

        $this->assertNotSame($full->id, $order->fresh()?->captain_id);
    }

    #[Test]
    public function reassigning_to_the_same_captain_is_refused(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/reassign", ['captain_id' => $captain->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.captain_id.0', 'الطلب مع هذا الكابتن أصلًا، اختر كابتنًا آخر.');
    }

    #[Test]
    public function unassigning_sends_the_order_back_to_waiting_and_frees_the_captain(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/unassign")
            ->assertOk()
            ->assertJsonPath('data.status', 'NEW')
            ->assertJsonPath('data.captain', null)
            ->assertJsonPath('data.assigned_at', null)
            ->assertJsonPath('data.actions.assign', true);

        $this->assertNotNull($captain->fresh()?->last_freed_at);
        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Unassigned)->count());
    }

    #[Test]
    public function a_waiting_order_cannot_be_unassigned(): void
    {
        $order = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/unassign")
            ->assertConflict()
            ->assertJsonPath('code', 'INVALID_TRANSITION');
    }

    #[Test]
    public function the_captain_is_required_and_must_exist(): void
    {
        $order = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonPath('errors.captain_id.0', 'قيمة الكابتن المختارة غير موجودة.');

        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/orders/999999/assign', ['captain_id' => Captain::factory()->create()->id])
            ->assertNotFound();
    }
}
