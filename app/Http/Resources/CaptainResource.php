<?php

namespace App\Http\Resources;

use App\Enums\CaptainStatus;
use App\Enums\Permission;
use App\Models\Captain;
use App\Models\Order;
use App\Services\BalanceService;
use App\Services\CaptainStatusService;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A captain with the computed status (openapi: CaptainWithStatus). Load it
 * with CaptainStatusService::withStatusData() / load().
 *
 * The balance is sent to the admin only (accounting.manage), and only when
 * the query added it (BalanceService::withAccount() / load()). queue_position
 * is set when the list went through CaptainStatusService::inQueueOrder().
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
            'queue_position' => $this->resource->queue_position,
            'waiting_since' => $status === CaptainStatus::Available ? $statuses->waitingSince($this->resource) : null,
            'current_orders' => $this->resource->openOrders->map(fn (Order $order) => [
                'id' => $order->id,
                'number' => $order->number,
                'address_text' => $order->address_text,
                'assigned_at' => $order->assigned_at,
                'late_minutes' => $statuses->minutesWithCaptain($order),
                'is_late' => $statuses->isLate($order),
            ])->values(),
            'absence' => $this->currentAbsence === null ? null : new AbsenceResource($this->currentAbsence),
            'balance' => $this->when(
                $request->user()?->hasPermission(Permission::AccountingManage) === true && array_key_exists('total_due', $this->resource->getAttributes()),
                fn () => app(BalanceService::class)->balance($this->resource),
            ),
        ];
    }
}
