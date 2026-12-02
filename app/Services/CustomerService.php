<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Adding and editing customers (SRS §2.1). The mobile is already normalized
 * ("09…") and unique: a taken mobile is refused with MOBILE_TAKEN and the
 * name of the customer who has it, so the employee can pick that customer.
 */
class CustomerService
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @param  array{name: string, mobile: string}  $data
     */
    public function create(array $data): Customer
    {
        $this->ensureMobileIsFree($data['mobile']);

        return $this->refusingTakenMobile($data['mobile'], fn () => DB::transaction(function () use ($data) {
            $customer = Customer::create($data);
            $this->logger->logCreated($customer);

            return $customer;
        }));
    }

    /**
     * Old orders keep their own copy of the name and mobile, so they and
     * their invoices do not change.
     *
     * @param  array{name: string, mobile: string}  $data
     */
    public function update(Customer $customer, array $data): Customer
    {
        $this->ensureMobileIsFree($data['mobile'], $customer);

        return $this->refusingTakenMobile($data['mobile'], fn () => DB::transaction(function () use ($customer, $data) {
            $customer->update($data);
            $this->logger->logChanges($customer);

            return $customer;
        }));
    }

    private function ensureMobileIsFree(string $mobile, ?Customer $except = null): void
    {
        $owner = Customer::query()
            ->where('mobile', $mobile)
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->first();

        if ($owner !== null) {
            throw $this->mobileTaken($owner);
        }
    }

    /**
     * Two employees saving the same new mobile at the same moment: the unique
     * index refuses the second one, with the same message.
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     */
    private function refusingTakenMobile(string $mobile, callable $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $e) {
            $owner = Customer::query()->where('mobile', $mobile)->first();

            throw $owner === null ? $e : $this->mobileTaken($owner);
        }
    }

    private function mobileTaken(Customer $owner): ApiException
    {
        return new ApiException(
            ErrorCode::MobileTaken,
            context: ['customer_id' => $owner->id],
            replace: ['name' => $owner->name],
        );
    }
}
