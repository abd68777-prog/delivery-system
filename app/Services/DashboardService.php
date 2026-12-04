<?php

namespace App\Services;

use App\Enums\CaptainStatus;
use App\Enums\OrderStatus;
use App\Http\Resources\CaptainResource;
use App\Http\Resources\OrderListItemResource;
use App\Models\Captain;
use App\Models\Order;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * The operations board (SRS §5.1 screen 02, §3.3): the waiting orders, the
 * captains by status and today's counters, in one response. The frontend
 * also polls it every 30 seconds while the realtime link is down (§3.5).
 *
 * A fixed number of queries whatever the data: the queue (a waiting order has
 * no captain to load), the active captains with their status data
 * (3 queries), and one grouped count over the created_at index. Not cached:
 * it must show the state of this second.
 */
class DashboardService
{
    public function __construct(
        private readonly CaptainStatusService $statuses,
        private readonly WorkDay $workDay,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(Request $request): array
    {
        $workDay = $this->workDay->current();

        return [
            'server_time' => now(),
            'work_day' => $workDay->toDateString(),
            'queue' => OrderListItemResource::collection($this->queue())->resolve($request),
            'captains' => $this->captains($request),
            'today_counts' => $this->todayCounts(),
        ];
    }

    /**
     * Waiting orders (NEW), the oldest first.
     *
     * @return Collection<int, Order>
     */
    private function queue(): Collection
    {
        $orders = Order::query()
            ->where('status', OrderStatus::New)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // A waiting order has no captain: no query for it.
        $orders->each->setRelation('captain', null);

        return $orders;
    }

    /**
     * Active captains: available in queue order, busy and full (fewest open
     * orders first, with their orders and lateness), absent.
     *
     * @return array{available: array<int, mixed>, busy: array<int, mixed>, absent: array<int, mixed>}
     */
    private function captains(Request $request): array
    {
        $captains = $this->statuses->inQueueOrder(
            $this->statuses->withStatusData(Captain::query()->active())->get()
        );

        $groups = ['available' => [], 'busy' => [], 'absent' => []];

        foreach ($captains as $captain) {
            $group = match ($this->statuses->status($captain)) {
                CaptainStatus::Available => 'available',
                CaptainStatus::Busy, CaptainStatus::Full => 'busy',
                default => 'absent',
            };

            $groups[$group][] = (new CaptainResource($captain))->resolve($request);
        }

        return $groups;
    }

    /**
     * Orders created in the current work day (from work_day_start, 06:00,
     * not midnight), by status.
     *
     * @return array<string, int>
     */
    private function todayCounts(): array
    {
        [$start, $end] = $this->workDay->rangeFor($this->workDay->current());

        $counts = Order::query()
            ->toBase()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $result = [];

        foreach (OrderStatus::cases() as $status) {
            $result[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $result;
    }
}
