<?php

namespace Tests\Feature;

use App\Events\CaptainStatusChanged;
use App\Events\OfficeBroadcast;
use App\Events\OrderCreated;
use App\Events\OrderQueued;
use App\Events\OrderUpdated;
use App\Events\SettingsUpdated;
use App\Events\UserDeactivated;
use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use App\Services\CaptainService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Realtime events to the other devices (SRS §3.5, §6 alerts 01/04/05, §4.3;
 * openapi x-realtime).
 */
class RealtimeTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private const EVENTS = [
        OrderCreated::class,
        OrderQueued::class,
        OrderUpdated::class,
        CaptainStatusChanged::class,
        SettingsUpdated::class,
        UserDeactivated::class,
    ];

    private User $staff;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->staff = User::factory()->linked()->create(['name' => 'سامر']);
        $this->admin = User::factory()->admin()->linked()->create();
        Carbon::setTestNow('2026-12-04 14:30:00');
    }

    #[Test]
    public function a_new_waiting_order_is_created_and_queued_with_the_sound(): void
    {
        Event::fake(self::EVENTS);
        $address = CustomerAddress::factory()->for(Customer::factory())->create();

        $id = $this->actingAsClerkUser($this->staff)->postJson('/api/v1/orders', [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $address->customer_id,
            'address_id' => $address->id,
            'body' => 'ربطة خبز',
        ])->assertCreated()->json('data.id');

        Event::assertDispatchedTimes(OrderCreated::class, 1);
        Event::assertDispatched(OrderCreated::class, fn (OrderCreated $e) => $e->orderId === $id);
        Event::assertDispatched(OrderQueued::class, fn (OrderQueued $e) => $e->orderId === $id && $e->byId === $this->staff->id);
        Event::assertNotDispatched(CaptainStatusChanged::class);
    }

    #[Test]
    public function a_new_order_with_a_captain_is_not_queued_and_the_captain_changes(): void
    {
        Event::fake(self::EVENTS);
        $address = CustomerAddress::factory()->for(Customer::factory())->create();
        $captain = Captain::factory()->create();

        $this->actingAsClerkUser($this->staff)->postJson('/api/v1/orders', [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $address->customer_id,
            'address_id' => $address->id,
            'body' => 'ربطة خبز',
            'captain_id' => $captain->id,
        ])->assertCreated();

        Event::assertDispatched(OrderCreated::class);
        Event::assertNotDispatched(OrderQueued::class);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);
    }

    #[Test]
    public function the_same_client_uuid_twice_sends_the_events_once(): void
    {
        Event::fake(self::EVENTS);
        $address = CustomerAddress::factory()->for(Customer::factory())->create();
        $body = [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $address->customer_id,
            'address_id' => $address->id,
            'body' => 'ربطة خبز',
        ];

        $this->actingAsClerkUser($this->staff)->postJson('/api/v1/orders', $body)->assertCreated();
        $this->actingAsClerkUser($this->staff)->postJson('/api/v1/orders', $body)->assertOk();

        Event::assertDispatchedTimes(OrderCreated::class, 1);
        Event::assertDispatchedTimes(OrderQueued::class, 1);
    }

    #[Test]
    public function assigning_updates_the_order_with_who_did_it_and_the_captain(): void
    {
        Event::fake(self::EVENTS);
        $order = Order::factory()->create();
        $captain = Captain::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $captain->id])
            ->assertOk();

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $order->id && $e->changedById === $this->staff->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);
        Event::assertNotDispatched(OrderQueued::class);
    }

    #[Test]
    public function a_swap_changes_both_captains(): void
    {
        Event::fake(self::EVENTS);
        $from = Captain::factory()->create();
        $to = Captain::factory()->create();
        $order = Order::factory()->withCaptain($from)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/reassign", ['captain_id' => $to->id])
            ->assertOk();

        Event::assertDispatched(OrderUpdated::class);
        Event::assertDispatchedTimes(CaptainStatusChanged::class, 2);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $from->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $to->id);
    }

    #[Test]
    public function an_order_taken_off_its_captain_goes_back_to_the_queue_with_the_sound(): void
    {
        Event::fake(self::EVENTS);
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create();

        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$order->id}/unassign")->assertOk();

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $order->id);
        Event::assertDispatched(OrderQueued::class, fn (OrderQueued $e) => $e->orderId === $order->id && $e->byId === $this->staff->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);
    }

    #[Test]
    public function delivering_cancelling_and_reopening_update_the_order_and_free_the_captain(): void
    {
        $captain = Captain::factory()->create();
        $delivered = Order::factory()->withCaptain($captain)->create();
        $cancelled = Order::factory()->withCaptain(Captain::factory()->create())->create();
        $reason = CancelReason::create(['text' => 'الزبون ألغى']);

        Event::fake(self::EVENTS);
        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$delivered->id}/deliver")->assertOk();
        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $delivered->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);

        Event::fake(self::EVENTS);
        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/orders/{$cancelled->id}/cancel", ['cancel_reason_id' => $reason->id])
            ->assertOk();
        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $cancelled->id && $e->changedById === $this->admin->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $cancelled->captain_id);
        Event::assertNotDispatched(OrderQueued::class);

        Event::fake(self::EVENTS);
        $this->actingAsClerkUser($this->admin)->postJson("/api/v1/orders/{$delivered->id}/reopen")->assertOk();
        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $delivered->id);
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);
    }

    #[Test]
    public function editing_an_order_updates_it_and_the_captain_card_when_the_address_changes(): void
    {
        Event::fake(self::EVENTS);
        $order = Order::factory()->withCaptain()->create();
        $address = CustomerAddress::factory()->create(['customer_id' => $order->customer_id, 'text' => 'المزة، جانب الجامع']);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-04T14:30:00+03:00', 'notes' => 'الطابق الثالث'])
            ->assertOk();
        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $order->id && $e->changedById === $this->staff->id);
        Event::assertNotDispatched(CaptainStatusChanged::class);

        Event::fake(self::EVENTS);
        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-04T14:30:00+03:00', 'address_id' => $address->id])
            ->assertOk();
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $order->captain_id);
    }

    #[Test]
    public function an_edit_that_changes_nothing_or_is_refused_sends_nothing(): void
    {
        $order = Order::factory()->create(['notes' => 'كما هي']);
        Event::fake(self::EVENTS);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-04T14:30:00+03:00', 'notes' => 'كما هي'])
            ->assertOk();

        // Stale: another device changed it since.
        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-04T14:00:00+03:00', 'notes' => 'جديد'])
            ->assertConflict();

        Event::assertNothingDispatched();
    }

    #[Test]
    public function a_new_office_share_updates_the_order(): void
    {
        Event::fake(self::EVENTS);
        $order = Order::factory()->create(['fee' => 200, 'office_share' => 50]);

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['updated_at' => '2026-12-04T14:30:00+03:00', 'office_share' => 70])
            ->assertOk();

        Event::assertDispatched(OrderUpdated::class, fn (OrderUpdated $e) => $e->orderId === $order->id);
    }

    #[Test]
    public function a_refused_assignment_sends_nothing(): void
    {
        Event::fake(self::EVENTS);
        $order = Order::factory()->create();
        $inactive = Captain::factory()->inactive()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/assign", ['captain_id' => $inactive->id])
            ->assertConflict();

        Event::assertNothingDispatched();
    }

    #[Test]
    public function absences_and_captain_changes_update_the_captain_card(): void
    {
        $captain = Captain::factory()->create();
        $as = fn () => $this->actingAsClerkUser($this->admin);
        $changes = [
            fn () => $as()->postJson("/api/v1/captains/{$captain->id}/absent")->assertOk(),
            fn () => $as()->postJson("/api/v1/captains/{$captain->id}/present")->assertOk(),
            fn () => $as()->putJson("/api/v1/captains/{$captain->id}", ['name' => 'أحمد الجديد', 'mobile' => $captain->mobile])->assertOk(),
            fn () => $as()->postJson("/api/v1/captains/{$captain->id}/deactivate")->assertOk(),
            fn () => $as()->postJson("/api/v1/captains/{$captain->id}/activate")->assertOk(),
        ];

        foreach ($changes as $change) {
            Event::fake(self::EVENTS);
            $change();
            Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $captain->id);
        }

        Event::fake(self::EVENTS);
        $new = $as()->postJson('/api/v1/captains', ['name' => 'كابتن جديد', 'mobile' => '0933111222'])->assertCreated()->json('data.id');
        Event::assertDispatched(CaptainStatusChanged::class, fn (CaptainStatusChanged $e) => $e->captainId === $new);

        // Activating an active captain changes nothing.
        Event::fake(self::EVENTS);
        $as()->postJson("/api/v1/captains/{$captain->id}/activate")->assertOk();
        Event::assertNothingDispatched();
    }

    #[Test]
    public function changed_settings_are_sent_and_unchanged_ones_are_not(): void
    {
        Event::fake(self::EVENTS);

        $this->actingAsClerkUser($this->admin)->putJson('/api/v1/settings', ['default_fee' => 175])->assertOk();
        Event::assertDispatchedTimes(SettingsUpdated::class, 1);

        Event::fake(self::EVENTS);
        $this->actingAsClerkUser($this->admin)->putJson('/api/v1/settings', ['default_fee' => 175])->assertOk();
        Event::assertNothingDispatched();
    }

    #[Test]
    public function a_deactivated_user_is_told_on_their_own_channel(): void
    {
        Event::fake(self::EVENTS);

        $this->actingAsClerkUser($this->admin)->postJson("/api/v1/users/{$this->staff->id}/deactivate")->assertOk();

        Event::assertDispatched(UserDeactivated::class, function (UserDeactivated $e) {
            $this->assertEquals([new PrivateChannel("user.{$this->staff->id}")], $e->broadcastOn());
            $this->assertSame(['user_id' => $this->staff->id], $e->broadcastWith());

            return $e->broadcastAs() === 'user.deactivated';
        });
    }

    #[Test]
    public function nothing_is_sent_for_a_change_that_was_rolled_back(): void
    {
        Event::fake(self::EVENTS);

        try {
            DB::transaction(function () {
                app(CaptainService::class)->create(['name' => 'كابتن', 'mobile' => '0933111333']);

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        Event::assertNothingDispatched();
        $this->assertDatabaseMissing('captains', ['mobile' => '0933111333']);
    }

    #[Test]
    public function the_payloads_match_the_contract_and_carry_no_admin_field(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create(['office_share' => 50]);
        $waiting = Order::factory()->create();
        $absent = Captain::factory()->create();
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);

        // Built while the admin is signed in: still nothing for the admin only.
        $this->actingAsClerkUser($this->admin);

        $created = new OrderCreated($order->id);
        $this->assertMatchesOpenApiSchema($created->broadcastWith(), 'OrderListItem');
        $this->assertSame($captain->id, $created->broadcastWith()['captain']['id'] ?? null);

        $queued = (new OrderQueued($waiting->id, $this->staff->id))->broadcastWith();
        $this->assertMatchesOpenApiSchema($queued, 'RealtimeOrderQueued');
        $this->assertTrue($queued['play_sound']);
        $this->assertSame(['id' => $this->staff->id, 'name' => 'سامر'], $queued['by']);
        $this->assertMatchesOpenApiSchema((new OrderQueued($waiting->id, null))->broadcastWith(), 'RealtimeOrderQueued');

        $updated = (new OrderUpdated($order->id, $this->staff->id))->broadcastWith();
        $this->assertMatchesOpenApiSchema($updated, 'RealtimeOrderUpdated');
        $this->assertSame(['id' => $this->staff->id, 'name' => 'سامر'], $updated['changed_by']);
        $this->assertSame('2026-12-04T14:30:00+03:00', json_decode((string) json_encode($updated), true)['updated_at']);

        foreach ([$captain, $absent] as $c) {
            $card = (new CaptainStatusChanged($c->id))->broadcastWith();
            $this->assertMatchesOpenApiSchema($card, 'CaptainWithStatus');
            $this->assertArrayNotHasKey('balance', $card);
        }

        $this->assertMatchesOpenApiSchema((new SettingsUpdated)->broadcastWith(), 'PublicSettings');
        $this->assertMatchesOpenApiSchema((new UserDeactivated(1))->broadcastWith(), 'RealtimeUserDeactivated');

        $this->assertStringNotContainsString('office_share', (string) json_encode([$created->broadcastWith(), $queued, $updated]));
    }

    #[Test]
    public function an_available_captain_is_sent_with_their_place_in_the_queue(): void
    {
        Captain::factory()->create(['last_freed_at' => now()->subMinutes(30)]);
        $second = Captain::factory()->create(['last_freed_at' => now()->subMinutes(10)]);

        $card = (new CaptainStatusChanged($second->id))->broadcastWith();

        $this->assertSame('available', $card['status']->value ?? $card['status']);
        $this->assertSame(2, $card['queue_position']);
    }

    #[Test]
    public function office_events_go_on_the_office_channel_through_the_realtime_queue(): void
    {
        $events = [
            'order.created' => new OrderCreated(1),
            'order.queued' => new OrderQueued(1, null),
            'order.updated' => new OrderUpdated(1, null),
            'captain.status_changed' => new CaptainStatusChanged(1),
            'settings.updated' => new SettingsUpdated,
        ];

        foreach ($events as $name => $event) {
            $this->assertSame($name, $event->broadcastAs());
            $this->assertEquals([new PrivateChannel('office')], $event->broadcastOn());
            $this->assertSame(OfficeBroadcast::QUEUE, $event->broadcastQueue());
        }

        $this->assertSame(OfficeBroadcast::QUEUE, (new UserDeactivated(1))->broadcastQueue());
    }
}
