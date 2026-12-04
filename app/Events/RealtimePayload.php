<?php

namespace App\Events;

use App\Http\Resources\OrderListItemResource;
use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Builds the realtime payloads, when the event is sent (the state after the
 * commit).
 */
final class RealtimePayload
{
    public static function findOrder(int $orderId): Order
    {
        return Order::query()->with('captain')->findOrFail($orderId);
    }

    /**
     * The order as the lists show it (openapi OrderListItem).
     *
     * @return array<string, mixed>
     */
    public static function order(Order $order): array
    {
        return (new OrderListItemResource($order))->resolve(self::noUser());
    }

    /**
     * Resources are resolved for no signed-in user: one channel serves both
     * roles, so a field the resources add for the admin (balance) is never
     * sent, even when the event is sent inside the admin's request (a sync
     * queue in development).
     */
    public static function noUser(): Request
    {
        return Request::create('/');
    }
}
