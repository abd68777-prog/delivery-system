<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\OrderDetailResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;

/**
 * Orders (SRS §2, screen 03).
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * 201 with the new order; 200 with the same order when this client_uuid
     * was already used (a retry), without creating anything.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        [$order, $created] = $this->orders->create($request->order(), $request->user());

        return (new OrderDetailResource($this->forDetail($order)))
            ->response()
            ->setStatusCode($created ? 201 : 200);
    }

    private function forDetail(Order $order): Order
    {
        return Order::query()->with(['captain', 'cancelReason', 'createdBy'])->findOrFail($order->id);
    }
}
