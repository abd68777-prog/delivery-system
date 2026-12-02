<?php

namespace App\Services;

use App\Enums\DeliveryMethod;
use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creating orders (SRS §2.1, §2.2, §2.7, §2.8, §4.4).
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
}
