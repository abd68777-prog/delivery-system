<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssignOrderRequest;
use App\Http\Requests\CancelOrderRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOfficeShareRequest;
use App\Http\Requests\UpdateOrderRequest;
use App\Http\Resources\OrderDetailResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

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

    /**
     * meta.needs_reprint: the order is with a captain and the invoice they
     * have is now out of date.
     */
    public function update(UpdateOrderRequest $request, Order $order): OrderDetailResource
    {
        [$order, $needsReprint] = $this->orders->update($order, $request->changes(), $request->clientUpdatedAt());

        return (new OrderDetailResource($this->forDetail($order)))->additional(['meta' => ['needs_reprint' => $needsReprint]]);
    }

    /**
     * The office share of one order (admin only).
     */
    public function updateOfficeShare(UpdateOfficeShareRequest $request, Order $order): OrderDetailResource
    {
        $order = $this->orders->updateOfficeShare($order, $request->officeShare(), $request->clientUpdatedAt());

        return new OrderDetailResource($this->forDetail($order));
    }

    /**
     * Transition 03: a waiting order to a captain.
     */
    public function assign(AssignOrderRequest $request, Order $order): OrderDetailResource
    {
        $order = $this->orders->assign($order, $request->captainId(), $request->confirmBusy(), $request->deliveryMethod(), $request->user());

        return new OrderDetailResource($this->forDetail($order));
    }

    /**
     * Transition 04: another captain.
     */
    public function reassign(AssignOrderRequest $request, Order $order): OrderDetailResource
    {
        $order = $this->orders->reassign($order, $request->captainId(), $request->confirmBusy(), $request->deliveryMethod(), $request->user());

        return new OrderDetailResource($this->forDetail($order));
    }

    /**
     * Transition 05: back to the waiting list.
     */
    public function unassign(Request $request, Order $order): OrderDetailResource
    {
        Gate::authorize(Permission::OrdersManage->value);

        return new OrderDetailResource($this->forDetail($this->orders->unassign($order, $request->user())));
    }

    /**
     * Transition 06: delivered, the order is closed.
     */
    public function deliver(Request $request, Order $order): OrderDetailResource
    {
        Gate::authorize(Permission::OrdersDeliver->value);

        return new OrderDetailResource($this->forDetail($this->orders->deliver($order, $request->user())));
    }

    /**
     * Transition 07 (admin).
     */
    public function cancel(CancelOrderRequest $request, Order $order): OrderDetailResource
    {
        $order = $this->orders->cancel($order, $request->reasonId(), $request->note(), $request->user());

        return new OrderDetailResource($this->forDetail($order));
    }

    /**
     * Transition 08 (admin).
     */
    public function reopen(Request $request, Order $order): OrderDetailResource
    {
        Gate::authorize(Permission::OrdersReopen->value);

        return new OrderDetailResource($this->forDetail($this->orders->reopen($order, $request->user())));
    }

    private function forDetail(Order $order): Order
    {
        return Order::query()->with(['captain', 'cancelReason', 'createdBy'])->findOrFail($order->id);
    }
}
