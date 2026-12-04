<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * An order in a list (openapi: OrderListItem), with the alerts computed from
 * the server clock and the settings (SRS §6). Load "captain" before.
 *
 * @mixin Order
 */
class OrderListItemResource extends JsonResource
{
    private const EXCERPT_LENGTH = 80;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer_name,
            'customer_mobile' => $this->customer_mobile,
            'address_text' => $this->address_text,
            'body_excerpt' => Str::limit(preg_replace('/\s+/u', ' ', $this->body) ?? '', self::EXCERPT_LENGTH),
            'fee' => $this->fee,
            'fee_modified' => $this->fee_modified,
            'share_modified' => $this->share_modified,
            'captain' => $this->captain === null ? null : [
                'id' => $this->captain->id,
                'name' => $this->captain->name,
                'mobile' => $this->captain->mobile,
            ],
            'delivery_method' => $this->delivery_method,
            'created_at' => $this->created_at,
            'assigned_at' => $this->assigned_at,
            'queued_at' => $this->queued_at,
            'closed_at' => $this->closed_at,
            'alerts' => $this->alerts(),
        ];
    }

    /**
     * @return array{waiting_minutes: int|null, is_waiting_alert: bool, late_minutes: int|null, is_late: bool}
     */
    private function alerts(): array
    {
        $settings = app(SettingsService::class);
        $now = now();

        // Orders made before queued_at existed count from their creation.
        $waiting = $this->status === OrderStatus::New
            ? (int) ($this->queued_at ?? $this->created_at)->diffInMinutes($now, true)
            : null;

        $withCaptain = $this->status === OrderStatus::CaptainWith && $this->assigned_at !== null
            ? (int) $this->assigned_at->diffInMinutes($now, true)
            : null;

        $isLate = $withCaptain !== null && $withCaptain >= $settings->lateAlertMinutes();

        return [
            'waiting_minutes' => $waiting,
            'is_waiting_alert' => $waiting !== null && $waiting >= $settings->waitingAlertMinutes(),
            'late_minutes' => $isLate ? $withCaptain : null,
            'is_late' => $isLate,
        ];
    }
}
