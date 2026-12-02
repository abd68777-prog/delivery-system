<?php

namespace App\Services;

use App\Enums\CaptainStatus;
use App\Enums\OrderStatus;
use App\Models\Captain;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * The queue (SRS §3.4): available captains, the longest waiting since they
 * were last freed first. A captain who never had an order waits since they
 * were added. last_freed_at is set by captainFreed() when the last open order
 * of a captain is closed (delivered, cancelled, unassigned or moved).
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

    /**
     * The assignment picker (SRS §3.3, §3.4): available captains in queue
     * order, then busy ones (fewest open orders first), then full ones
     * (shown locked). Absent and deactivated captains are left out.
     * A fixed number of queries, whatever the number of captains.
     *
     * @return Collection<int, Captain>
     */
    public function selectable(): Collection
    {
        $captains = $this->withStatusData(Captain::query()->active())->get()
            ->reject(fn (Captain $captain) => $this->status($captain) === CaptainStatus::Absent);

        return $this->inQueueOrder($captains);
    }

    /**
     * Sort captains for picking and number the available ones (queue_position
     * 1, 2, 3...). Others keep queue_position null.
     *
     * @param  Collection<int, Captain>  $captains
     * @return Collection<int, Captain>
     */
    public function inQueueOrder(Collection $captains): Collection
    {
        $rank = [
            CaptainStatus::Available->value => 0,
            CaptainStatus::Busy->value => 1,
            CaptainStatus::Full->value => 2,
            CaptainStatus::Absent->value => 3,
            CaptainStatus::Inactive->value => 4,
        ];

        $sorted = $captains->sort(function (Captain $a, Captain $b) use ($rank) {
            $statusA = $this->status($a);
            $statusB = $this->status($b);

            return [$rank[$statusA->value], $this->tieBreaker($a, $statusA), $a->id]
                <=> [$rank[$statusB->value], $this->tieBreaker($b, $statusB), $b->id];
        })->values();

        $position = 0;

        foreach ($sorted as $captain) {
            $captain->queue_position = $this->status($captain) === CaptainStatus::Available ? ++$position : null;
        }

        return $sorted;
    }

    /**
     * Since when an available captain has been waiting for an order.
     */
    public function waitingSince(Captain $captain): Carbon
    {
        return $captain->last_freed_at ?? $captain->created_at;
    }

    /**
     * Call after an order leaves CAPTAIN_WITH (delivered, cancelled,
     * unassigned, moved to another captain), inside the same transaction:
     * when that was the captain's last open order, they join the end of the
     * queue now.
     */
    public function captainFreed(Captain $captain): void
    {
        $stillBusy = Order::query()
            ->where('captain_id', $captain->id)
            ->where('status', OrderStatus::CaptainWith)
            ->exists();

        if (! $stillBusy) {
            $captain->forceFill(['last_freed_at' => now()])->saveQuietly();
        }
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

    /**
     * Available: the longest waiting first. Busy: the fewest open orders first.
     */
    private function tieBreaker(Captain $captain, CaptainStatus $status): int
    {
        return match ($status) {
            CaptainStatus::Available => $this->waitingSince($captain)->getTimestamp(),
            CaptainStatus::Busy, CaptainStatus::Full => $this->openOrdersCount($captain),
            default => 0,
        };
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
