<?php

namespace App\Http\Resources;

use App\Models\CaptainPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One payment (openapi: Payment); a cancelled one is shown struck through.
 * Load "captain", "receivedBy", "cancelledBy" and withCount("lockedOrders").
 *
 * @mixin CaptainPayment
 */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // captain_id and received_by are NOT NULL with foreign keys: always set.
            'captain' => ['id' => $this->captain->id, 'name' => $this->captain->name, 'mobile' => $this->captain->mobile],
            'amount' => $this->amount,
            'received_by' => ['id' => $this->receivedBy->id, 'name' => $this->receivedBy->name],
            'note' => $this->note,
            'paid_at' => $this->created_at,
            'locked_orders_count' => (int) $this->locked_orders_count,
            'is_cancelled' => $this->is_cancelled,
            'cancel_reason' => $this->cancel_reason,
            'cancelled_by' => $this->cancelledBy === null ? null : ['id' => $this->cancelledBy->id, 'name' => $this->cancelledBy->name],
            'cancelled_at' => $this->cancelled_at,
        ];
    }
}
