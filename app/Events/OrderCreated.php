<?php

namespace App\Events;

/**
 * A new order, waiting or with a captain (SRS §6 alert 04).
 */
class OrderCreated extends OfficeBroadcast
{
    public function __construct(public readonly int $orderId) {}

    public function broadcastAs(): string
    {
        return 'order.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return RealtimePayload::order(RealtimePayload::findOrder($this->orderId));
    }
}
