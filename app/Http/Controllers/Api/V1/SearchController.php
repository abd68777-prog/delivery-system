<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\QuickSearchRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\OrderListItemResource;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Http\JsonResponse;

/**
 * Quick search by order number or mobile (SRS §5.2). Exact lookups on unique
 * indexes only (orders.number, customers.mobile, then orders.customer_id):
 * no LIKE, so it stays fast however many orders there are (§7: under a
 * second). Not cached: orders change from other devices all the time.
 */
class SearchController extends Controller
{
    private const LIMIT = 10;

    public function __invoke(QuickSearchRequest $request): JsonResponse
    {
        $orders = collect();
        $customers = collect();

        $number = $request->orderNumber();

        if ($number !== null) {
            $orders = Order::query()->with('captain')->where('number', $number)->get();
        }

        $mobile = $request->mobile();

        if ($mobile !== null) {
            $customers = Customer::query()->withOrdersCount()->where('mobile', $mobile)->get();

            $customer = $customers->first();

            if ($customer !== null) {
                $orders = $orders->merge(
                    Order::query()->with('captain')
                        ->where('customer_id', $customer->id)
                        ->orderByDesc('id')
                        ->limit(self::LIMIT)
                        ->get()
                )->unique('id')->values();
            }
        }

        return response()->json(['data' => [
            'orders' => OrderListItemResource::collection($orders->take(self::LIMIT)),
            'customers' => CustomerResource::collection($customers),
        ]]);
    }
}
