<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssignOrderRequest;
use App\Http\Requests\CancelOrderRequest;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Requests\UpdateOfficeShareRequest;
use App\Http\Requests\UpdateOrderRequest;
use App\Http\Resources\OrderCollection;
use App\Http\Resources\OrderDetailResource;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Builder;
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
     * The orders table (screen 04), newest first. Each filter uses an index
     * of orders, and the captain is eager loaded: a fixed number of queries
     * whatever the page size. Not cached: orders change from other devices
     * all the time (SRS §3.5).
     */
    public function index(ListOrdersRequest $request, WorkDay $workDay): OrderCollection
    {
        $from = $request->validated('from');
        $to = $request->validated('to');
        $modified = $request->validated('modified');
        $statuses = $request->statuses();

        $orders = Order::query()
            ->with('captain')
            ->when($statuses !== [], fn (Builder $q) => $q->whereIn('status', $statuses))
            ->when($request->has('captain_id'), fn (Builder $q) => $q->where('captain_id', $request->integer('captain_id')))
            ->when($request->has('customer_id'), fn (Builder $q) => $q->where('customer_id', $request->integer('customer_id')))
            ->when($request->has('number'), fn (Builder $q) => $q->where('number', $request->integer('number')))
            ->when(is_string($from), fn (Builder $q) => $q->where('created_at', '>=', $workDay->rangeFor($from)[0]))
            ->when(is_string($to), fn (Builder $q) => $q->where('created_at', '<', $workDay->rangeFor($to)[1]))
            ->when($modified === 'fee', fn (Builder $q) => $q->where('fee_modified', true))
            ->when($modified === 'share', fn (Builder $q) => $q->where('share_modified', true))
            // is_modified = fee_modified or share_modified, kept by the database.
            ->when($modified === 'any', fn (Builder $q) => $q->where('is_modified', true))
            // Newest first. With a period, by created_at (then id) so MySQL
            // reads the created_at index range backwards: ordering by id there
            // scans the table from the newest order down to the period
            // (measured: 131 ms vs 0.05 ms for an old month of 200k orders).
            // created_at grows with id, so the order is the same.
            ->when(is_string($from) || is_string($to), fn (Builder $q) => $q->orderByDesc('created_at'))
            ->orderByDesc('id')
            ->paginate($request->perPage());

        return new OrderCollection($orders);
    }

    /**
     * Screen 05: everything about the order, its status history and the
     * buttons this user may use now.
     */
    public function show(Order $order): OrderDetailResource
    {
        Gate::authorize(Permission::OrdersManage->value);

        return new OrderDetailResource($this->forDetail($order));
    }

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
        return Order::query()->with(['captain', 'area', 'cancelReason', 'createdBy', 'prints.user'])->findOrFail($order->id);
    }
}
