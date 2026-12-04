<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerRequest;
use App\Http\Requests\ListCustomersRequest;
use App\Http\Requests\LookupCustomerRequest;
use App\Http\Resources\CustomerCollection;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Customers (SRS §2.1, screens 06 and 07), for both roles.
 */
class CustomerController extends Controller
{
    /** A search with at least this many digits also matches part of the mobile. */
    private const MIN_MOBILE_DIGITS = 3;

    public function __construct(private readonly CustomerService $customers) {}

    /**
     * Search by part of the name or of the mobile, newest first.
     */
    public function index(ListCustomersRequest $request): CustomerCollection
    {
        $search = $request->search();

        $customers = Customer::query()
            ->withOrdersCount()
            ->when($search !== '', fn (Builder $query) => $this->search($query, $search))
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return new CustomerCollection($customers);
    }

    /**
     * The new order screen: the customer with their visible addresses, the
     * last used first; or 404 CUSTOMER_NOT_FOUND so the name field shows.
     * Uses the unique index on mobile (well under a second, SRS §7).
     */
    public function lookup(LookupCustomerRequest $request): CustomerResource
    {
        $mobile = $request->mobile();

        $customer = Customer::query()->withOrdersCount()->where('mobile', $mobile)->first()
            ?? throw new ApiException(ErrorCode::CustomerNotFound, context: ['normalized_mobile' => $mobile]);

        return new CustomerResource($this->withAddresses($customer));
    }

    public function store(CustomerRequest $request): JsonResponse
    {
        $customer = $this->customers->create($request->customer());

        return (new CustomerResource($this->fresh($customer)))->response()->setStatusCode(201);
    }

    /**
     * The customer's file: name, mobile and addresses. Their orders come from
     * GET /orders?customer_id=.
     */
    public function show(Request $request, Customer $customer): CustomerResource
    {
        Gate::authorize(Permission::CustomersManage->value);

        return new CustomerResource($this->fresh($customer, $request->boolean('include_hidden_addresses')));
    }

    public function update(CustomerRequest $request, Customer $customer): CustomerResource
    {
        $customer = $this->customers->update($customer, $request->customer());

        return new CustomerResource($this->fresh($customer));
    }

    /**
     * @param  Builder<Customer>  $query
     */
    private function search(Builder $query, string $search): void
    {
        $normalized = PhoneNormalizer::normalize($search);
        $digits = $this->nationalDigits($search);
        $escaped = addcslashes($search, '%_\\');

        $query->where(function (Builder $query) use ($normalized, $digits, $escaped) {
            $query->where('name', 'like', "%{$escaped}%");

            if ($normalized !== null) {
                $query->orWhere('mobile', $normalized);
            } elseif (strlen($digits) >= self::MIN_MOBILE_DIGITS) {
                $query->orWhere('mobile', 'like', "%{$digits}%");
            }
        });
    }

    /**
     * The digits of a partial mobile in the stored form: "+963 944 12" -> "094412".
     */
    private function nationalDigits(string $search): string
    {
        $digits = (string) preg_replace('/\D/', '', PhoneNormalizer::westernDigits($search));

        foreach (['00963', '963'] as $code) {
            if (str_starts_with($digits, $code) && strlen($digits) > strlen($code)) {
                $rest = substr($digits, strlen($code));

                return str_starts_with($rest, '0') ? $rest : '0'.$rest;
            }
        }

        return $digits;
    }

    private function fresh(Customer $customer, bool $withHidden = false): Customer
    {
        $customer = Customer::query()->withOrdersCount()->findOrFail($customer->id);

        return $this->withAddresses($customer, $withHidden);
    }

    private function withAddresses(Customer $customer, bool $withHidden = false): Customer
    {
        $addresses = $withHidden
            ? $customer->addresses()->with('area')->byLastUse()->get()
            : $customer->visibleAddresses()->with('area')->get();

        return $customer->setRelation('addresses', $addresses);
    }
}
