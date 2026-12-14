<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\DeliveryMethod;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Enums\OrderTransition;
use App\Events\CaptainStatusChanged;
use App\Events\OrderUpdated;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creating orders and giving them to captains (SRS §2.1, §2.2, §2.4, §2.7,
 * §2.8, §3.4, §4.4).
 *
 * Locks are always taken in the same order so parallel requests wait for
 * each other instead of deadlocking: address, order, captains (by id), then
 * the number counter.
 */
class OrderService
{
    /** MySQL may still pick a deadlock victim under heavy load: retry the whole save. */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly OrderStateMachine $machine,
        private readonly OrderNumberGenerator $numbers,
        private readonly CaptainAssignment $assignment,
        private readonly AddressService $addresses,
        private readonly SettingsService $settings,
        private readonly Idempotency $idempotency,
        private readonly OrderGuard $guard,
        private readonly ActivityLogger $logger,
    ) {}

    /**
     * Save a new order, waiting (01) or with a captain (02), at most once per
     * client_uuid. Everything happens in one transaction: if the captain is
     * refused nothing is saved, the number is not used and the client_uuid
     * stays free for the retry.
     *
     * @param  array{client_uuid: string, customer_id: int, address_id: int, body: string, notes?: string|null, fee?: int|null, captain_id?: int|null, confirm_busy?: bool, delivery_method?: string|null}  $data
     * @return array{0: Order, 1: bool} The order, and whether this call created it.
     */
    public function create(array $data, User $by): array
    {
        return $this->idempotency->once(Order::class, $data['client_uuid'], fn () => DB::transaction(function () use ($data, $by) {
            // Locks are always taken in the same order (address, captain,
            // number counter), so parallel saves wait instead of deadlocking.
            // The address is locked first because the order row references it
            // and it is updated (last_used_at) in the same transaction.
            $address = CustomerAddress::query()->lockForUpdate()->findOrFail($data['address_id']);
            $customer = Customer::query()->findOrFail($data['customer_id']);

            // Fee and office share (with the percentage it was taken at) are
            // fixed on the order now; later changes to the settings do not
            // touch it.
            $defaultFee = $this->settings->defaultFee();
            $fee = $data['fee'] ?? $defaultFee;
            ['share' => $share, 'percent' => $sharePercent] = $this->settings->officeShareFor($fee);

            if ($share > $fee) {
                throw new ApiException(ErrorCode::ShareGreaterThanFee, context: ['fee' => $fee, 'office_share' => $share]);
            }

            $captain = null;
            $deliveryMethod = DeliveryMethod::Print;

            if (($data['captain_id'] ?? null) !== null) {
                $checked = $this->assignment->lockForNewOrder($data['captain_id'], (bool) ($data['confirm_busy'] ?? false));
                $captain = $checked['captain'];

                // A busy captain is out: the invoice goes on WhatsApp.
                if ($checked['open_orders'] > 0) {
                    $deliveryMethod = DeliveryMethod::Whatsapp;
                }
            }

            $order = $this->machine->create([
                'client_uuid' => $data['client_uuid'],
                'number' => $this->numbers->next(),
                'customer_id' => $customer->id,
                'address_id' => $address->id,
                // Copies: editing the customer or the address later never
                // changes this order or its invoice.
                'customer_name' => $customer->name,
                'customer_mobile' => $customer->mobile,
                'address_text' => $address->text,
                'area_id' => $address->area_id,
                'body' => $data['body'],
                'notes' => $data['notes'] ?? null,
                'fee' => $fee,
                'office_share' => $share,
                'share_percent' => $sharePercent,
                'fee_modified' => $fee !== $defaultFee,
                'share_modified' => false,
                'delivery_method' => ($data['delivery_method'] ?? null) ?? $deliveryMethod->value,
                'created_by' => $by->id,
            ], $by, $captain);

            $this->addresses->markUsed($address);

            return $order;
        }, self::DEADLOCK_ATTEMPTS));
    }

    /**
     * Transition 03: give a waiting order to a captain. Two devices giving
     * the last free place of a captain at the same moment: the captain row
     * lock makes the second one see the new count (CAPTAIN_LIMIT_REACHED),
     * and its order stays waiting, unchanged.
     */
    public function assign(Order $order, int $captainId, bool $confirmBusy, ?string $deliveryMethod, User $by): Order
    {
        return DB::transaction(function () use ($order, $captainId, $confirmBusy, $deliveryMethod, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Assign, $by);
            $checked = $this->assignment->lockForNewOrder($captainId, $confirmBusy);

            return $this->machine->apply($locked, OrderTransition::Assign, $by, $checked['captain'], [
                'delivery_method' => $deliveryMethod ?? $this->defaultDeliveryMethod($checked['open_orders'])->value,
            ]);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Transition 04: another captain takes the order, with the same checks.
     * The previous captain becomes available again (end of the queue) when
     * this was their last open order.
     */
    public function reassign(Order $order, int $captainId, bool $confirmBusy, ?string $deliveryMethod, User $by): Order
    {
        return DB::transaction(function () use ($order, $captainId, $confirmBusy, $deliveryMethod, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Reassign, $by);

            if ($locked->captain_id === $captainId) {
                throw ValidationException::withMessages(['captain_id' => __('validation.custom.captain_id.different')]);
            }

            // Both captains, by id: two opposite swaps at the same moment
            // cannot each hold the captain the other one needs.
            Captain::query()->whereKey(array_filter([$locked->captain_id, $captainId]))->orderBy('id')->lockForUpdate()->get();

            $checked = $this->assignment->lockForNewOrder($captainId, $confirmBusy);

            return $this->machine->apply($locked, OrderTransition::Reassign, $by, $checked['captain'], [
                'delivery_method' => $deliveryMethod ?? $this->defaultDeliveryMethod($checked['open_orders'])->value,
            ]);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Transition 05: take the captain off; the order waits again.
     */
    public function unassign(Order $order, User $by): Order
    {
        return DB::transaction(function () use ($order, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Unassign, $by);

            $this->lockCaptainOf($locked);

            return $this->machine->apply($locked, OrderTransition::Unassign, $by);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Transition 06: the captain delivered. closed_at comes from the server
     * clock, so the office share now counts in the captain's balance, and the
     * captain is freed (end of the queue) when this was their last open order.
     */
    public function deliver(Order $order, User $by): Order
    {
        return DB::transaction(function () use ($order, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Deliver, $by);

            $this->lockCaptainOf($locked);

            return $this->machine->apply($locked, OrderTransition::Deliver, $by);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Transition 07 (admin): cancelled with a reason from the active list.
     * The captain is freed when this was their last open order. A cancelled
     * order never counts in the captain's balance (only delivered ones do).
     */
    public function cancel(Order $order, int $reasonId, ?string $note, User $by): Order
    {
        return DB::transaction(function () use ($order, $reasonId, $note, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Cancel, $by);
            $this->lockCaptainOf($locked);

            return $this->machine->apply($locked, OrderTransition::Cancel, $by, changes: [
                'cancel_reason_id' => $reasonId,
                'cancel_note' => $note,
            ]);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Transition 08 (admin): a delivered order back with the same captain,
     * unless a payment counted it (ORDER_LOCKED). Reopening corrects a
     * mistake, so the captain's limit and absence are not checked (the order
     * really was with them); a deactivated captain is refused, because a
     * deactivated captain has no open orders.
     */
    public function reopen(Order $order, User $by): Order
    {
        return DB::transaction(function () use ($order, $by) {
            $locked = $this->lockOrder($order, OrderTransition::Reopen, $by);
            $captain = $this->lockCaptainOf($locked);

            if ($captain !== null && ! $captain->is_active) {
                throw new ApiException(ErrorCode::CaptainInactive, context: ['captain_id' => $captain->id]);
            }

            return $this->machine->apply($locked, OrderTransition::Reopen, $by);
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Edit the text, address, notes, fee or invoice method until the order is
     * final (SRS §2.5, §4.4). A fixed office share stays as it is when the
     * fee changes; a share taken as a percentage follows the new fee.
     * Refused with STALE_ORDER when the order changed since the client read it.
     *
     * @param  array{body?: string, address_id?: int, notes?: string|null, fee?: int, delivery_method?: string}  $changes
     * @return array{0: Order, 1: bool} The order, and whether the captain's invoice must be printed or sent again.
     */
    public function update(Order $order, array $changes, string $clientUpdatedAt): array
    {
        return DB::transaction(function () use ($order, $changes, $clientUpdatedAt) {
            // Same lock order as creating: the address, then the order.
            $address = isset($changes['address_id'])
                ? CustomerAddress::query()->lockForUpdate()->findOrFail($changes['address_id'])
                : null;

            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->ensureFresh($locked, $clientUpdatedAt);

            if ($locked->status->isFinal()) {
                throw new ApiException(ErrorCode::OrderFinal, context: ['status' => $locked->status->value]);
            }

            if (isset($changes['fee']) && $changes['fee'] !== $locked->fee) {
                $this->ensureMoneyEditable($locked);

                // A share taken as a percentage follows the new fee, at the
                // order's own percentage, unless the admin set it by hand.
                if ($locked->share_percent !== null && ! $locked->share_modified) {
                    $changes['office_share'] = Order::percentShare($changes['fee'], $locked->share_percent);
                }

                if (($changes['office_share'] ?? $locked->office_share) > $changes['fee']) {
                    throw new ApiException(ErrorCode::ShareGreaterThanFee, context: ['fee' => $changes['fee'], 'office_share' => $locked->office_share]);
                }

                $changes['fee_modified'] = true;
            }

            if ($address !== null) {
                // A copy: editing the address later never changes this order.
                $changes['address_text'] = $address->text;
                $changes['area_id'] = $address->area_id;
            }

            $locked->forceFill($changes)->save();
            $this->logger->logChanges($locked);

            if ($address !== null && $locked->wasChanged('address_id')) {
                $this->addresses->markUsed($address);
            }

            if ($locked->wasChanged()) {
                event(new OrderUpdated($locked->id, Auth::id()));
            }

            // The captain's card lists the address of each of their orders.
            if ($locked->captain_id !== null && $locked->wasChanged('address_text')) {
                event(new CaptainStatusChanged($locked->captain_id));
            }

            // The captain already has the invoice: it is out of date now.
            $needsReprint = $locked->status === OrderStatus::CaptainWith
                && $locked->wasChanged(['body', 'address_text', 'notes', 'fee', 'delivery_method']);

            return [$locked, $needsReprint];
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The office share of one order (admin): from zero up to the fee. Allowed
     * on a delivered order (it is what the captain owes) unless a payment
     * already counted it; not on a cancelled one.
     */
    public function updateOfficeShare(Order $order, int $share, string $clientUpdatedAt): Order
    {
        return DB::transaction(function () use ($order, $share, $clientUpdatedAt) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->ensureFresh($locked, $clientUpdatedAt);

            if ($locked->status === OrderStatus::Cancelled) {
                throw new ApiException(ErrorCode::OrderFinal, context: ['status' => $locked->status->value]);
            }

            $this->ensureMoneyEditable($locked);

            if ($share > $locked->fee) {
                throw new ApiException(ErrorCode::ShareGreaterThanFee, context: ['fee' => $locked->fee, 'office_share' => $share]);
            }

            if ($share !== $locked->office_share) {
                $locked->forceFill(['office_share' => $share, 'share_modified' => true])->save();
                $this->logger->logChanges($locked, ActivityEvent::ShareUpdated);

                // The share itself is not in the payload (admin only), but
                // updated_at changed: other devices must reload the order.
                event(new OrderUpdated($locked->id, Auth::id()));
            }

            return $locked;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * A payment counted this order: its fee and share are fixed (SRS §4.5).
     */
    private function ensureMoneyEditable(Order $locked): void
    {
        if ($locked->isLocked()) {
            throw new ApiException(ErrorCode::OrderLocked, context: ['payment_id' => $locked->locked_by_payment_id]);
        }
    }

    /**
     * Lock the order and refuse a transition its current status does not
     * allow before any captain is checked.
     */
    private function lockOrder(Order $order, OrderTransition $transition, User $by): Order
    {
        if (! $by->hasPermission($transition->permission())) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
        $this->machine->ensureAllowed($locked, $transition);

        return $locked;
    }

    /**
     * Lock the order's captain row (after the order), so the captain's open
     * orders are counted once this transition is saved.
     */
    private function lockCaptainOf(Order $locked): ?Captain
    {
        return $locked->captain_id === null
            ? null
            : Captain::query()->whereKey($locked->captain_id)->lockForUpdate()->first();
    }

    /**
     * Printed for an available captain (they are at the office), WhatsApp for
     * a busy one (they are out).
     */
    private function defaultDeliveryMethod(int $openOrdersBefore): DeliveryMethod
    {
        return $openOrdersBefore > 0 ? DeliveryMethod::Whatsapp : DeliveryMethod::Print;
    }
}
