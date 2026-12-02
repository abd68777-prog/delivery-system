<?php

namespace App\Services;

use App\Enums\DeliveryMethod;
use App\Enums\ErrorCode;
use App\Enums\OrderTransition;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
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

            // Fee and office share are fixed on the order now; later changes
            // to the settings do not touch it.
            $defaultFee = $this->settings->defaultFee();
            $fee = $data['fee'] ?? $defaultFee;
            $share = $this->settings->defaultOfficeShare();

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
                'body' => $data['body'],
                'notes' => $data['notes'] ?? null,
                'fee' => $fee,
                'office_share' => $share,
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

            if ($locked->captain_id !== null) {
                Captain::query()->whereKey($locked->captain_id)->lockForUpdate()->first();
            }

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

            if ($locked->captain_id !== null) {
                Captain::query()->whereKey($locked->captain_id)->lockForUpdate()->first();
            }

            return $this->machine->apply($locked, OrderTransition::Deliver, $by);
        }, self::DEADLOCK_ATTEMPTS);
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
     * Printed for an available captain (they are at the office), WhatsApp for
     * a busy one (they are out).
     */
    private function defaultDeliveryMethod(int $openOrdersBefore): DeliveryMethod
    {
        return $openOrdersBefore > 0 ? DeliveryMethod::Whatsapp : DeliveryMethod::Print;
    }
}
