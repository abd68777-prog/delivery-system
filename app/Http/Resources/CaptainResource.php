<?php

namespace App\Http\Resources;

use App\Enums\CaptainStatus;
use App\Models\Captain;
use App\Models\Order;
use App\Services\CaptainStatusService;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A captain with the computed status (openapi: CaptainWithStatus). Load it
 * with CaptainStatusService::withStatusData() / load().
 *
 * The balance (admin only) is added with the accounting task; the queue
 * position of available captains with task 18.
 *
 * @mixin Captain
 */
class CaptainResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statuses = app(CaptainStatusService::class);
        $status = $statuses->status($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'mobile' => $this->mobile,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'last_freed_at' => $this->last_freed_at,
            'whatsapp_url' => PhoneNormalizer::whatsappUrl($this->mobile),
            'status' => $status,
            'open_orders_count' => $statuses->openOrdersCount($this->resource),
            'selectable' => $statuses->isSelectable($this->resource),
            'queue_position' => null,
            'waiting_since' => $status === CaptainStatus::Available ? $this->last_freed_at : null,
            'current_orders' => $this->resource->openOrders->map(fn (Order $order) => [
                'id' => $order->id,
                'number' => $order->number,
                'address_text' => $order->address_text,
                'assigned_at' => $order->assigned_at,
                'late_minutes' => $statuses->minutesWithCaptain($order),
                'is_late' => $statuses->isLate($order),
            ])->values(),
            'absence' => $this->currentAbsence === null ? null : new AbsenceResource($this->currentAbsence),
        ];
    }
}
