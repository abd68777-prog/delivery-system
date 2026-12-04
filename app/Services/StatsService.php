<?php

namespace App\Services;

use App\Enums\CaptainStatus;
use App\Enums\OrderStatus;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\Order;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The admin's statistics page: one period of work days compared with the
 * one just before it. A fixed number of aggregate queries whatever the
 * period (nothing is loaded row by row), over the created_at indexes.
 *
 * An order belongs to the work day it was created in (an order at 02:00
 * counts for the day before), like the reports. The rankings (customers,
 * areas) count the orders that were not cancelled: what was really asked for.
 */
class StatsService
{
    /** The default period: the last 30 work days, today included. */
    public const DEFAULT_DAYS = 30;

    /** The longest period: a year (the daily curve has one entry per day). */
    public const MAX_DAYS = 366;

    private const TOP = 10;

    public function __construct(
        private readonly WorkDay $workDay,
        private readonly SettingsService $settings,
        private readonly CaptainStatusService $statuses,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(?string $from, ?string $to): array
    {
        [$first, $last] = $this->period($from, $to);
        $days = (int) $first->diffInDays($last) + 1;

        [$start, $end] = $this->workDay->rangeBetween($first, $last);
        $previousStart = $this->workDay->rangeFor($first->subDays($days))[0];

        $summary = $this->summary($previousStart, $start, $end);

        return [
            'period' => [
                'from' => $first->toDateString(),
                'to' => $last->toDateString(),
                'days' => $days,
                'previous_from' => $first->subDays($days)->toDateString(),
                'previous_to' => $first->subDay()->toDateString(),
            ],
            'orders' => $summary['current'] + ['previous' => $summary['previous']],
            'daily' => $this->daily($first, $days, $start, $end),
            'hourly' => $this->hourly($start, $end),
            'top_customers' => $this->topCustomers($start, $end),
            'areas' => $this->areas($start, $end),
            'captains' => [
                'counts' => $this->captainCounts(),
                'top' => $this->topCaptains($start, $end),
            ],
            'customers' => $this->customers($start, $end),
        ];
    }

    /**
     * The first and last work days of the period: the last 30 work days by
     * default, and only "from" in the future is that one day.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function period(?string $from, ?string $to): array
    {
        $last = $to !== null ? CarbonImmutable::parse($to) : $this->workDay->current();
        $first = $from !== null ? CarbonImmutable::parse($from) : $last->subDays(self::DEFAULT_DAYS - 1);

        return [$first, $last->max($first)];
    }

    /**
     * Counts, money and average times of the period and of the one before,
     * in one query grouped by period and status.
     *
     * @return array{current: array<string, int>, previous: array<string, int>}
     */
    private function summary(CarbonImmutable $previousStart, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $groups = Order::query()
            ->where('created_at', '>=', $previousStart)
            ->where('created_at', '<', $end)
            ->selectRaw('case when created_at >= ? then 1 else 0 end as is_current', [$start])
            ->selectRaw('status, count(*) as orders, sum(fee) as fees, sum(office_share) as shares')
            ->selectRaw('count(assigned_at) as assigned, sum('.$this->seconds('created_at', 'assigned_at').') as wait_seconds')
            ->selectRaw('sum('.$this->seconds('assigned_at', 'closed_at').') as delivery_seconds')
            ->groupBy('is_current', 'status')
            ->toBase()
            ->get();

        $build = function (bool $current) use ($groups): array {
            $rows = $groups->filter(fn (object $row) => (bool) $row->is_current === $current);
            $of = fn (OrderStatus $status) => $rows->first(fn (object $row) => $row->status === $status->value);

            $total = (int) $rows->sum('orders');
            $delivered = $of(OrderStatus::Delivered);
            $cancelled = (int) ($of(OrderStatus::Cancelled)->orders ?? 0);
            $deliveredCount = (int) ($delivered->orders ?? 0);
            $fees = (int) ($delivered->fees ?? 0);
            $assigned = (int) $rows->sum('assigned');

            return [
                'total' => $total,
                'delivered' => $deliveredCount,
                'cancelled' => $cancelled,
                'open' => $total - $deliveredCount - $cancelled,
                'cancel_rate' => $total === 0 ? 0 : (int) round($cancelled * 100 / $total),
                'fees_total' => $fees,
                'office_share_total' => (int) ($delivered->shares ?? 0),
                'avg_fee' => $deliveredCount === 0 ? 0 : (int) round($fees / $deliveredCount),
                'avg_wait_minutes' => $assigned === 0 ? 0 : (int) round($rows->sum('wait_seconds') / $assigned / 60),
                'avg_delivery_minutes' => $deliveredCount === 0 ? 0 : (int) round(($delivered->delivery_seconds ?? 0) / $deliveredCount / 60),
            ];
        };

        return ['current' => $build(true), 'previous' => $build(false)];
    }

    /**
     * Every work day of the period, the empty ones with zeros.
     *
     * @return list<array{work_day: string, orders: int, delivered: int, cancelled: int}>
     */
    private function daily(CarbonImmutable $first, int $days, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $groups = Order::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw($this->workDayOf('created_at').' as work_day', $this->workDayBindings())
            ->selectRaw('count(*) as orders')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as delivered', [OrderStatus::Delivered->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as cancelled', [OrderStatus::Cancelled->value])
            ->groupBy('work_day')
            ->toBase()
            ->get()
            ->keyBy(fn (object $row) => substr((string) $row->work_day, 0, 10));

        $daily = [];

        for ($i = 0; $i < $days; $i++) {
            $day = $first->addDays($i)->toDateString();
            $row = $groups->get($day);

            $daily[] = [
                'work_day' => $day,
                'orders' => (int) ($row->orders ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'cancelled' => (int) ($row->cancelled ?? 0),
            ];
        }

        return $daily;
    }

    /**
     * The 24 hours of the clock (Damascus time), the empty ones with zeros.
     *
     * @return list<array{hour: int, orders: int}>
     */
    private function hourly(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $groups = Order::query()
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->selectRaw($this->hourOf('created_at').' as hour, count(*) as orders')
            ->groupBy('hour')
            ->toBase()
            ->pluck('orders', 'hour');

        return array_map(fn (int $hour) => ['hour' => $hour, 'orders' => (int) ($groups[$hour] ?? 0)], range(0, 23));
    }

    /**
     * @return list<array{customer: array{id: int, name: string, mobile: string}, orders: int, fees_total: int}>
     */
    private function topCustomers(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->asked($start, $end)
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->groupBy('orders.customer_id', 'customers.name', 'customers.mobile')
            ->selectRaw('orders.customer_id, customers.name, customers.mobile, count(*) as orders, sum(orders.fee) as fees_total')
            ->orderByDesc('orders')
            ->orderBy('orders.customer_id')
            ->limit(self::TOP)
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'customer' => ['id' => (int) $row->customer_id, 'name' => (string) $row->name, 'mobile' => (string) $row->mobile],
                'orders' => (int) $row->orders,
                'fees_total' => (int) $row->fees_total,
            ])
            ->all();
    }

    /**
     * Every area with orders in the period, the most first; the orders whose
     * address had no area in one row with area null.
     *
     * @return list<array{area: array{id: int, name: string}|null, orders: int, share: int}>
     */
    private function areas(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = $this->asked($start, $end)
            ->leftJoin('areas', 'areas.id', '=', 'orders.area_id')
            ->groupBy('orders.area_id', 'areas.name')
            ->selectRaw('orders.area_id, areas.name, count(*) as orders')
            ->orderByDesc('orders')
            ->orderBy('areas.name')
            ->toBase()
            ->get();

        $total = (int) $rows->sum('orders');

        return $rows
            ->map(fn (object $row) => [
                'area' => $row->area_id === null ? null : ['id' => (int) $row->area_id, 'name' => (string) $row->name],
                'orders' => (int) $row->orders,
                'share' => (int) round($row->orders * 100 / $total),
            ])
            ->all();
    }

    /**
     * The captains right now, by computed status (SRS §3.3).
     *
     * @return array{total: int, active: int, inactive: int, available: int, busy: int, full: int, absent: int}
     */
    private function captainCounts(): array
    {
        $statuses = $this->statuses->withStatusData(Captain::query())->get()
            ->map(fn (Captain $captain) => $this->statuses->status($captain)->value)
            ->countBy();

        $count = fn (CaptainStatus $status) => (int) $statuses->get($status->value, 0);

        return [
            'total' => (int) $statuses->sum(),
            'active' => (int) $statuses->sum() - $count(CaptainStatus::Inactive),
            'inactive' => $count(CaptainStatus::Inactive),
            'available' => $count(CaptainStatus::Available),
            'busy' => $count(CaptainStatus::Busy),
            'full' => $count(CaptainStatus::Full),
            'absent' => $count(CaptainStatus::Absent),
        ];
    }

    /**
     * The captains who delivered the most in the period.
     *
     * @return list<array{captain: array{id: int, name: string, mobile: string}, delivered: int, fees_total: int, avg_delivery_minutes: int}>
     */
    private function topCaptains(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return Order::query()
            ->join('captains', 'captains.id', '=', 'orders.captain_id')
            ->where('orders.status', OrderStatus::Delivered)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end)
            ->groupBy('orders.captain_id', 'captains.name', 'captains.mobile')
            ->selectRaw('orders.captain_id, captains.name, captains.mobile, count(*) as delivered, sum(orders.fee) as fees_total')
            ->selectRaw('sum('.$this->seconds('orders.assigned_at', 'orders.closed_at').') as delivery_seconds')
            ->orderByDesc('delivered')
            ->orderBy('captains.name')
            ->limit(self::TOP)
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'captain' => ['id' => (int) $row->captain_id, 'name' => (string) $row->name, 'mobile' => (string) $row->mobile],
                'delivered' => (int) $row->delivered,
                'fees_total' => (int) $row->fees_total,
                'avg_delivery_minutes' => (int) round(($row->delivery_seconds ?? 0) / $row->delivered / 60),
            ])
            ->all();
    }

    /**
     * new: added in the period. active: ordered in the period (cancelled
     * orders left out). returning: ordered more than once in the period.
     *
     * @return array{new: int, active: int, returning: int}
     */
    private function customers(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $perCustomer = $this->asked($start, $end)
            ->groupBy('orders.customer_id')
            ->selectRaw('orders.customer_id, count(*) as orders_count')
            ->toBase();

        $counts = DB::query()->fromSub($perCustomer, 'per_customer')
            ->selectRaw('count(*) as active_count, sum(case when orders_count > 1 then 1 else 0 end) as returning_count')
            ->first();

        return [
            'new' => Customer::query()->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'active' => (int) ($counts->active_count ?? 0),
            'returning' => (int) ($counts->returning_count ?? 0),
        ];
    }

    /**
     * Orders of the period that were not cancelled.
     *
     * @return Builder<Order>
     */
    private function asked(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Order::query()
            ->where('orders.status', '!=', OrderStatus::Cancelled)
            ->where('orders.created_at', '>=', $start)
            ->where('orders.created_at', '<', $end);
    }

    /**
     * Seconds from one column to another (null when either is null).
     */
    private function seconds(string $from, string $to): string
    {
        return $this->isSqlite()
            ? "cast(round((julianday({$to}) - julianday({$from})) * 86400) as integer)"
            : "timestampdiff(second, {$from}, {$to})";
    }

    /**
     * The work day (date) of a moment: the moment moved back by the start of
     * the work day (06:00), so 02:00 falls on the day before.
     */
    private function workDayOf(string $column): string
    {
        return $this->isSqlite()
            ? "date({$column}, ?)"
            : "date(date_sub({$column}, interval ? minute))";
    }

    /**
     * @return list<string|int>
     */
    private function workDayBindings(): array
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->settings->workDayStart()) + [1 => '0']);
        $minutes = $hour * 60 + $minute;

        return [$this->isSqlite() ? "-{$minutes} minutes" : $minutes];
    }

    private function hourOf(string $column): string
    {
        return $this->isSqlite() ? "cast(strftime('%H', {$column}) as integer)" : "hour({$column})";
    }

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }
}
