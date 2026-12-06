<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Enums\OrderTransition;
use App\Events\CaptainStatusChanged;
use App\Events\OrderCreated;
use App\Events\OrderQueued;
use App\Events\OrderUpdated;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only way an order changes status (SRS §2.3, §2.4, §2.8): the eight
 * transitions of OrderTransition, each checked for who may do it and for the
 * current status, in a transaction with the order row locked (two devices
 * acting on the same order at the same moment: the second sees the new
 * status and is refused). Every transition is written to the activity log,
 * which is also the order's status history.
 *
 * Business rules around a transition (captain limit, cancel reason, payment
 * lock...) belong to the caller; this class only guards the state.
 *
 * Every transition is broadcast to the office after the commit (openapi
 * x-realtime): the order, the queue sound when it waits again, and the
 * captains whose card changed.
 */
class OrderStateMachine
{
    public function __construct(
        private readonly ActivityLogger $logger,
        private readonly CaptainStatusService $statuses,
    ) {}

    /**
     * Transitions 01 and 02: save a new order, waiting or with a captain.
     *
     * @param  array<string, mixed>  $attributes  Everything but status/captain/assigned_at.
     */
    public function create(array $attributes, User $by, ?Captain $captain = null): Order
    {
        $transition = $captain === null ? OrderTransition::Create : OrderTransition::CreateWithCaptain;
        $this->ensurePermitted($transition, $by);

        return DB::transaction(function () use ($attributes, $transition, $captain, $by) {
            $order = new Order;
            $order->forceFill($attributes + [
                'status' => $transition->to(),
                'captain_id' => $captain?->id,
                'assigned_at' => $captain === null ? null : now(),
                'queued_at' => $captain === null ? now() : null,
            ])->save();

            $this->logger->logCreated($order->refresh(), $by);

            event(new OrderCreated($order->id));

            if ($order->status === OrderStatus::New) {
                event(new OrderQueued($order->id, $by->id));
            }

            if ($captain !== null) {
                event(new CaptainStatusChanged($captain->id));
            }

            return $order;
        });
    }

    /**
     * Transitions 03-08 on an existing order.
     *
     * @param  array<string, mixed>  $changes  Extra fields of this transition (e.g. cancel_reason_id).
     */
    public function apply(Order $order, OrderTransition $transition, User $by, ?Captain $captain = null, array $changes = []): Order
    {
        if ($transition->createsOrder()) {
            throw new LogicException('Use OrderStateMachine::create() for transition '.$transition->number().'.');
        }

        $this->ensurePermitted($transition, $by);

        return DB::transaction(function () use ($order, $transition, $by, $captain, $changes) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $this->ensureAllowed($locked, $transition);

            $previousCaptainId = $locked->captain_id;
            $before = $locked->attributesToArray();

            $locked->forceFill($this->fieldsFor($transition, $locked, $captain) + $changes + [
                'status' => $transition->to(),
            ])->save();

            // The changed fields, and always the status (a reassignment keeps
            // CAPTAIN_WITH), so every line of the status history has both ends.
            $keys = array_flip(array_unique([...array_keys($locked->getChanges()), 'status']));
            unset($keys['updated_at']);
            $this->logger->log(
                $locked,
                $transition->event(),
                array_intersect_key($before, $keys),
                array_intersect_key($locked->attributesToArray(), $keys),
                $by,
            );

            if ($transition->releasesCaptain() && $previousCaptainId !== null) {
                $previous = Captain::query()->find($previousCaptainId);

                if ($previous !== null && ($locked->captain_id !== $previousCaptainId || $locked->status !== OrderStatus::CaptainWith)) {
                    $this->statuses->captainFreed($previous);
                }
            }

            $order->setRawAttributes($locked->getAttributes(), true);

            $this->broadcast($locked, $by, [$previousCaptainId, $locked->captain_id]);

            return $locked;
        });
    }

    /**
     * Whether the transition is allowed from the order's current status
     * (permission aside).
     */
    public function allows(Order $order, OrderTransition $transition): bool
    {
        return in_array($order->status, $transition->fromStatuses(), true)
            && ! ($transition === OrderTransition::Reopen && $this->isLocked($order));
    }

    /**
     * The transitions a user may do on the order now (for allowed_actions).
     *
     * @return list<OrderTransition>
     */
    public function available(Order $order, User $user): array
    {
        return array_values(array_filter(
            OrderTransition::cases(),
            fn (OrderTransition $t) => ! $t->createsOrder() && $user->hasPermission($t->permission()) && $this->allows($order, $t),
        ));
    }

    /**
     * The order's status history, oldest first, from the activity log.
     *
     * @return Collection<int, array{event: ActivityEvent, from_status: OrderStatus|null, to_status: OrderStatus, captain_id: int|null, user_id: int, at: Carbon}>
     */
    public function history(Order $order): Collection
    {
        $events = array_map(fn (OrderTransition $t) => $t->event(), OrderTransition::cases());

        return ActivityLog::query()
            ->where('entity_type', EntityType::Order)
            ->where('entity_id', $order->id)
            ->whereIn('event', array_unique($events, SORT_REGULAR))
            ->orderBy('id')
            ->get()
            ->map(function (ActivityLog $log) {
                $after = $log->after ?? [];
                $before = $log->before ?? [];
                $to = OrderStatus::from((string) ($after['status'] ?? $before['status'] ?? ''));

                return [
                    'event' => $log->event,
                    'from_status' => isset($before['status']) ? OrderStatus::from((string) $before['status']) : null,
                    'to_status' => $to,
                    'captain_id' => array_key_exists('captain_id', $after) ? $this->intOrNull($after['captain_id']) : null,
                    // Every transition is logged with who did it (create/apply take $by).
                    'user_id' => $log->user_id ?? throw new LogicException("Order transition log {$log->id} has no user."),
                    'at' => $log->created_at,
                ];
            })
            ->values();
    }

    /**
     * Sent after the commit (nothing for a transition that was rolled back).
     *
     * @param  list<int|null>  $captainIds  The captains before and after the transition.
     */
    private function broadcast(Order $order, User $by, array $captainIds): void
    {
        event(new OrderUpdated($order->id, $by->id));

        if ($order->status === OrderStatus::New) {
            event(new OrderQueued($order->id, $by->id));
        }

        foreach (array_unique(array_filter($captainIds)) as $captainId) {
            event(new CaptainStatusChanged($captainId));
        }
    }

    private function ensurePermitted(OrderTransition $transition, User $by): void
    {
        if (! $by->hasPermission($transition->permission())) {
            throw new ApiException(ErrorCode::Forbidden);
        }
    }

    /**
     * Refuse a transition the current status does not allow (INVALID_TRANSITION),
     * or a reopen of a payment-locked order (ORDER_LOCKED).
     */
    public function ensureAllowed(Order $order, OrderTransition $transition): void
    {
        if (! in_array($order->status, $transition->fromStatuses(), true)) {
            throw new ApiException(
                ErrorCode::InvalidTransition,
                context: ['status' => $order->status->value, 'transition' => $transition->value],
                replace: ['status' => $order->status->label()],
            );
        }

        if ($transition === OrderTransition::Reopen && $this->isLocked($order)) {
            throw new ApiException(ErrorCode::OrderLocked, context: ['payment_id' => $order->locked_by_payment_id]);
        }
    }

    /**
     * The fields each transition sets besides the status.
     *
     * @return array<string, mixed>
     */
    private function fieldsFor(OrderTransition $transition, Order $order, ?Captain $captain): array
    {
        return match ($transition) {
            OrderTransition::Assign, OrderTransition::Reassign => [
                'captain_id' => $captain->id ?? throw new LogicException('Transition '.$transition->number().' needs a captain.'),
                'assigned_at' => now(),
            ],
            // Back to the queue: the waiting alert counts from now.
            OrderTransition::Unassign => ['captain_id' => null, 'assigned_at' => null, 'queued_at' => now()],
            OrderTransition::Deliver, OrderTransition::Cancel => ['closed_at' => now()],
            // Back with the same captain, counted as with them from now.
            OrderTransition::Reopen => ['closed_at' => null, 'assigned_at' => now()],
            default => [],
        };
    }

    private function isLocked(Order $order): bool
    {
        return $order->locked_by_payment_id !== null;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
