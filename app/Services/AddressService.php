<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerAddress;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A customer's addresses (SRS §2.1): free text with an optional label, as
 * many as needed. Never deleted: hiding removes an address from the pickers
 * and keeps it on old orders (which also keep their own copy of the text).
 */
class AddressService
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @param  array{text: string, label?: string|null, area_id?: int|null}  $data
     */
    public function create(Customer $customer, array $data): CustomerAddress
    {
        return DB::transaction(function () use ($customer, $data) {
            $address = $customer->addresses()->create($data);
            $this->logger->logCreated($address->refresh());

            return $address;
        });
    }

    /**
     * @param  array{text: string, label?: string|null, area_id?: int|null}  $data
     */
    public function update(CustomerAddress $address, array $data): CustomerAddress
    {
        return DB::transaction(function () use ($address, $data) {
            $address->update($data);
            $this->logger->logChanges($address);

            return $address;
        });
    }

    /**
     * Hide from the pickers. Hiding a hidden address changes nothing.
     */
    public function hide(CustomerAddress $address): CustomerAddress
    {
        return DB::transaction(function () use ($address) {
            $address->update(['is_hidden' => true]);
            $this->logger->logChanges($address);

            return $address;
        });
    }

    /**
     * Called when an order is saved on this address, inside the order's
     * transaction: the address moves to the top of the customer's list.
     * Not logged on its own (the order is).
     */
    public function markUsed(CustomerAddress $address, ?CarbonInterface $at = null): void
    {
        $address->forceFill(['last_used_at' => $at ?? now()])->saveQuietly();
    }
}
