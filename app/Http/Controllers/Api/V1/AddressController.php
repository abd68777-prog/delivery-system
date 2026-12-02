<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\AddressRequest;
use App\Http\Resources\AddressResource;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Services\AddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * A customer's addresses (SRS §2.1, screen 07), for both roles. No delete.
 */
class AddressController extends Controller
{
    public function __construct(private readonly AddressService $addresses) {}

    public function store(AddressRequest $request, Customer $customer): JsonResponse
    {
        $address = $this->addresses->create($customer, $request->address());

        return (new AddressResource($address))->response()->setStatusCode(201);
    }

    public function update(AddressRequest $request, CustomerAddress $address): AddressResource
    {
        return new AddressResource($this->addresses->update($address, $request->address()));
    }

    public function hide(CustomerAddress $address): AddressResource
    {
        Gate::authorize(Permission::CustomersManage->value);

        return new AddressResource($this->addresses->hide($address));
    }
}
