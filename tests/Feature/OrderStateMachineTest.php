<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Enums\OrderTransition;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The order state machine (SRS §2.3, §2.4, §2.8): transitions 01-08 only.
 */
class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private OrderStateMachine $machine;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->machine = app(OrderStateMachine::class);
        $this->admin = User::factory()->admin()->create();
        $this->staff = User::factory()->create();
    }

    #[Test]
    public function t01_a_new_order_without_a_captain_waits(): void
    {
        $this->actingAs($this->staff);
        $order = $this->machine->create($this->newOrderAttributes(), $this->staff);

        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertNull($order->captain_id);
        $this->assertLogged($order, ActivityEvent::Created);
    }

    #[Test]
    public function t02_a_new_order_with_a_captain_is_with_the_captain(): void
    {
        $this->actingAs($this->staff);
        $captain = Captain::factory()->create();
        $order = $this->machine->create($this->newOrderAttributes(), $this->staff, $captain);

        $this->assertSame(OrderStatus::CaptainWith, $order->status);
        $this->assertSame($captain->id, $order->captain_id);
        $this->assertNotNull($order->assigned_at);
        $this->assertLogged($order, ActivityEvent::Created);
    }

    #[Test]
    public function t03_assign_a_waiting_order(): void
    {
        $order = Order::factory()->create();
        $captain = Captain::factory()->create();

        $order = $this->apply($order, OrderTransition::Assign, $this->staff, $captain);

        $this->assertSame(OrderStatus::CaptainWith, $order->status);
        $this->assertSame($captain->id, $order->captain_id);
        $log = $this->assertLogged($order, ActivityEvent::Assigned);
        $this->assertSame('NEW', $log->before['status'] ?? null);
        $this->assertSame('CAPTAIN_WITH', $log->after['status'] ?? null);
        $this->assertSame($captain->id, $log->after['captain_id'] ?? null);
    }

    #[Test]
    public function t04_reassign_frees_the_previous_captain_when_it_was_their_last_order(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');
        $old = Captain::factory()->create();
        $new = Captain::factory()->create();
        $order = Order::factory()->withCaptain($old)->create();

        $order = $this->apply($order, OrderTransition::Reassign, $this->staff, $new);

        $this->assertSame(OrderStatus::CaptainWith, $order->status);
        $this->assertSame($new->id, $order->captain_id);
        $this->assertSame('2026-12-02 15:00:00', $old->fresh()?->last_freed_at?->toDateTimeString());
        $this->assertLogged($order, ActivityEvent::Reassigned);
    }

    #[Test]
    public function t05_unassign_sends_the_order_back_to_waiting(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create();
        Order::factory()->withCaptain($captain)->create(); // still busy with another order

        $order = $this->apply($order, OrderTransition::Unassign, $this->staff);

        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertNull($order->captain_id);
        $this->assertNull($order->assigned_at);
        $this->assertNull($captain->fresh()?->last_freed_at, 'still has an open order');
        $this->assertLogged($order, ActivityEvent::Unassigned);
    }

    #[Test]
    public function t06_deliver_closes_the_order_and_frees_the_captain(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->withCaptain($captain)->create();

        $order = $this->apply($order, OrderTransition::Deliver, $this->staff);

        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertSame($captain->id, $order->captain_id, 'the captain stays on the delivered order');
        $this->assertNotNull($order->closed_at);
        $this->assertNotNull($captain->fresh()?->last_freed_at);
        $this->assertLogged($order, ActivityEvent::Delivered);
    }

    #[Test]
    public function t07_cancel_from_waiting_or_from_a_captain(): void
    {
        $reason = CancelReason::create(['text' => 'الزبون ألغى']);
        $waiting = Order::factory()->create();
        $captain = Captain::factory()->create();
        $withCaptain = Order::factory()->withCaptain($captain)->create();

        foreach ([$waiting, $withCaptain] as $order) {
            $order = $this->apply($order, OrderTransition::Cancel, $this->admin, changes: ['cancel_reason_id' => $reason->id, 'cancel_note' => 'اتصل']);

            $this->assertSame(OrderStatus::Cancelled, $order->status);
            $this->assertSame($reason->id, $order->cancel_reason_id);
            $this->assertNotNull($order->closed_at);
            $this->assertLogged($order, ActivityEvent::Cancelled);
        }

        $this->assertNotNull($captain->fresh()?->last_freed_at);
    }

    #[Test]
    public function t08_reopen_a_delivered_order_with_the_same_captain(): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->delivered($captain)->create();

        $order = $this->apply($order, OrderTransition::Reopen, $this->admin);

        $this->assertSame(OrderStatus::CaptainWith, $order->status);
        $this->assertSame($captain->id, $order->captain_id);
        $this->assertNull($order->closed_at);
        $this->assertLogged($order, ActivityEvent::Reopened);
    }

    /**
     * Every (status, transition) pair the table does not allow.
     *
     * @return iterable<string, array{OrderStatus, OrderTransition}>
     */
    public static function forbiddenTransitions(): iterable
    {
        foreach (OrderStatus::cases() as $status) {
            foreach (OrderTransition::cases() as $transition) {
                if (! $transition->createsOrder() && ! in_array($status, $transition->fromStatuses(), true)) {
                    yield "{$status->value} -> {$transition->value}" => [$status, $transition];
                }
            }
        }
    }

    #[Test]
    #[DataProvider('forbiddenTransitions')]
    public function a_transition_outside_the_table_is_refused_naming_the_current_status(OrderStatus $status, OrderTransition $transition): void
    {
        $captain = Captain::factory()->create();
        $order = Order::factory()->create([
            'status' => $status,
            'captain_id' => $status === OrderStatus::New ? null : $captain->id,
        ]);

        try {
            $this->apply($order, $transition, $this->admin, Captain::factory()->create());
            $this->fail("{$status->value} -> {$transition->value} should be refused");
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::InvalidTransition, $e->errorCode);
            $this->assertSame('لا يمكن تنفيذ هذا الإجراء: الطلب بحالة «'.$status->label().'».', $e->getMessage());
            $this->assertSame($status->value, $e->context['status'] ?? null);
        }

        $this->assertSame($status, $order->fresh()?->status);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function final_states_only_leave_by_reopening_a_delivered_order(): void
    {
        $this->assertSame([OrderTransition::Reopen], array_values(array_filter(
            OrderTransition::cases(),
            fn (OrderTransition $t) => in_array(OrderStatus::Delivered, $t->fromStatuses(), true),
        )));
        $this->assertSame([], array_values(array_filter(
            OrderTransition::cases(),
            fn (OrderTransition $t) => in_array(OrderStatus::Cancelled, $t->fromStatuses(), true),
        )));
    }

    #[Test]
    public function a_delivered_order_counted_in_a_payment_cannot_be_reopened(): void
    {
        $captain = Captain::factory()->create();
        $paymentId = DB::table('captain_payments')->insertGetId([
            'captain_id' => $captain->id, 'amount' => 1000, 'received_by' => $this->admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = Order::factory()->delivered($captain)->create(['locked_by_payment_id' => $paymentId]);

        try {
            $this->apply($order, OrderTransition::Reopen, $this->admin);
            $this->fail('A locked order should not be reopened');
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::OrderLocked, $e->errorCode);
        }

        $this->assertSame(OrderStatus::Delivered, $order->fresh()?->status);
    }

    #[Test]
    public function each_transition_needs_its_permission(): void
    {
        $captain = Captain::factory()->create();

        // Staff: create, assign, reassign, unassign, deliver. Not cancel or reopen.
        $this->assertRefusedFor($this->staff, Order::factory()->create(), OrderTransition::Cancel);
        $this->assertRefusedFor($this->staff, Order::factory()->delivered($captain)->create(), OrderTransition::Reopen);

        $order = $this->apply(Order::factory()->withCaptain($captain)->create(), OrderTransition::Deliver, $this->staff);
        $this->assertSame(OrderStatus::Delivered, $order->status);
    }

    #[Test]
    public function the_transitions_available_to_a_user_follow_status_and_permission(): void
    {
        $captain = Captain::factory()->create();
        $withCaptain = Order::factory()->withCaptain($captain)->create();
        $delivered = Order::factory()->delivered($captain)->create();

        $this->assertSame(
            [OrderTransition::Reassign, OrderTransition::Unassign, OrderTransition::Deliver],
            $this->machine->available($withCaptain, $this->staff),
        );
        $this->assertSame(
            [OrderTransition::Reassign, OrderTransition::Unassign, OrderTransition::Deliver, OrderTransition::Cancel],
            $this->machine->available($withCaptain, $this->admin),
        );
        $this->assertSame([], $this->machine->available($delivered, $this->staff));
        $this->assertSame([OrderTransition::Reopen], $this->machine->available($delivered, $this->admin));
    }

    #[Test]
    public function the_status_history_comes_from_the_log(): void
    {
        $this->actingAs($this->staff);
        $first = Captain::factory()->create();
        $second = Captain::factory()->create();

        $order = $this->machine->create($this->newOrderAttributes(), $this->staff);
        $order = $this->machine->apply($order, OrderTransition::Assign, $this->staff, $first);
        $order = $this->machine->apply($order, OrderTransition::Reassign, $this->staff, $second);
        $order = $this->machine->apply($order, OrderTransition::Deliver, $this->staff);

        $history = $this->machine->history($order);

        $this->assertSame(
            [
                ['created', null, 'NEW', null],
                ['assigned', 'NEW', 'CAPTAIN_WITH', $first->id],
                ['reassigned', 'CAPTAIN_WITH', 'CAPTAIN_WITH', $second->id],
                ['delivered', 'CAPTAIN_WITH', 'DELIVERED', null],
            ],
            $history->map(fn (array $item) => [
                $item['event']->value,
                $item['from_status']?->value,
                $item['to_status']->value,
                $item['captain_id'],
            ])->all(),
        );
        $this->assertTrue($history->every(fn (array $item) => $item['user_id'] === $this->staff->id));
    }

    #[Test]
    public function a_transition_without_a_session_still_names_who_did_it(): void
    {
        // A job or a console command: nobody is authenticated, the user is $by.
        $this->assertNull(auth()->user());

        $order = $this->machine->create($this->newOrderAttributes(), $this->staff);
        $order = $this->machine->apply($order, OrderTransition::Assign, $this->admin, Captain::factory()->create());

        $this->assertSame(
            [$this->staff->id, $this->admin->id],
            ActivityLog::query()->where('entity_id', $order->id)->orderBy('id')->pluck('user_id')->all(),
        );
        $this->assertSame([$this->staff->id, $this->admin->id], $this->machine->history($order)->pluck('user_id')->all());
    }

    #[Test]
    public function each_log_line_carries_the_order_number(): void
    {
        $order = Order::factory()->create(['number' => 1042]);

        $this->apply($order, OrderTransition::Assign, $this->staff, Captain::factory()->create());

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Order, $log->entity_type);
        $this->assertSame(1042, $log->order_number);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function apply(Order $order, OrderTransition $transition, User $by, ?Captain $captain = null, array $changes = []): Order
    {
        $this->actingAs($by);

        return $this->machine->apply($order, $transition, $by, $captain, $changes);
    }

    private function assertRefusedFor(User $user, Order $order, OrderTransition $transition): void
    {
        try {
            $this->apply($order, $transition, $user);
            $this->fail("{$transition->value} should need {$transition->permission()->value}");
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::Forbidden, $e->errorCode);
        }
    }

    private function assertLogged(Order $order, ActivityEvent $event): ActivityLog
    {
        $log = ActivityLog::query()->where('entity_id', $order->id)->where('event', $event)->sole();
        $this->assertSame(EntityType::Order, $log->entity_type);

        return $log;
    }

    /**
     * @return array<string, mixed>
     */
    private function newOrderAttributes(): array
    {
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->for($customer)->create();

        return [
            'number' => 1,
            'customer_id' => $customer->id,
            'address_id' => $address->id,
            'customer_name' => $customer->name,
            'customer_mobile' => $customer->mobile,
            'address_text' => $address->text,
            'body' => 'طلب',
            'fee' => 150,
            'created_by' => $this->staff->id,
        ];
    }
}
