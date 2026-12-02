<?php

namespace App\Services;

use App\Enums\CaptainStatus;
use App\Enums\OrderStatus;
use App\Models\Captain;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The computed status of a captain (SRS §3.3): never stored, so it always
 * matches the orders and absences.
 *
 *   inactive  deactivated
 *   absent    absent in the current work day (not marked present again)
 *   full      open orders = max_open_orders_per_captain (or more, after the limit was lowered)
 *   busy      open orders below the limit
 *   available no open order
 *
 * The queue order of the selectable list comes with task 18.
 */
class CaptainStatusService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Load what status() needs, in a fixed number of queries for any number
     * of captains.
     *
     * @param  Builder<Captain>  $query
     * @return Builder<Captain>
     */
    public function withStatusData(Builder $query): Builder
    {
        return $query->withOpenOrdersCount()->with(['currentAbsence.recordedBy', 'openOrders']);
    }

    public function load(Captain $captain): Captain
    {
        return $captain->loadCount(['orders as open_orders_count' => fn ($q) => $q->where('status', OrderStatus::CaptainWith)])
            ->load(['currentAbsence.recordedBy', 'openOrders']);
    }

    public function status(Captain $captain): CaptainStatus
    {
        if (! $captain->is_active) {
            return CaptainStatus::Inactive;
        }

        if ($captain->currentAbsence?->isOngoing()) {
            return CaptainStatus::Absent;
        }

        $open = $this->openOrdersCount($captain);

        return match (true) {
            $open >= $this->settings->maxOpenOrdersPerCaptain() => CaptainStatus::Full,
            $open > 0 => CaptainStatus::Busy,
            default => CaptainStatus::Available,
        };
    }

    /**
     * Can be picked for an assignment now: present, active and below the limit.
     */
    public function isSelectable(Captain $captain): bool
    {
        return in_array($this->status($captain), [CaptainStatus::Available, CaptainStatus::Busy], true);
    }

    public function openOrdersCount(Captain $captain): int
    {
        return (int) ($captain->open_orders_count ?? $captain->openOrders()->count());
    }

    /**
     * Minutes since the order was given to the captain.
     */
    public function minutesWithCaptain(Order $order, ?Carbon $now = null): int
    {
        return $order->assigned_at === null ? 0 : (int) $order->assigned_at->diffInMinutes($now ?? now(), true);
    }

    /**
     * Late: with the captain for at least late_alert_minutes (SRS §6, alert 02).
     */
    public function isLate(Order $order): bool
    {
        return $this->minutesWithCaptain($order) >= $this->settings->lateAlertMinutes();
    }
}
