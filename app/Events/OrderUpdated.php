<?php

namespace App\Events;

use App\Models\User;

/**
 * Any change to an order: edit, office share, assign, swap, unassign,
 * deliver, cancel, reopen. A device with the order open compares updated_at
 * and shows "edited on another device" (SRS §6 alert 05).
 */
class OrderUpdated extends OfficeBroadcast
{
    public function __construct(
        public readonly int $orderId,
        public readonly ?int $changedById,
    ) {}

    public function broadcastAs(): string
    {
        return 'order.updated';
    }

    /**
     * @return array{order: array<string, mixed>, changed_by: array{id: int, name: string|null}|null, updated_at: mixed}
     */
    public function broadcastWith(): array
    {
        $order = RealtimePayload::findOrder($this->orderId);
        $user = $this->changedById === null ? null : User::query()->find($this->changedById, ['id', 'name']);

        return [
            'order' => RealtimePayload::order($order),
            'changed_by' => $user === null ? null : ['id' => $user->id, 'name' => $user->name],
            'updated_at' => $order->updated_at,
        ];
    }
}
