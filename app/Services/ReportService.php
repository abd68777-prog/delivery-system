<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\CaptainPayment;
use App\Models\Order;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The reports (SRS §4.6, screen 11), a fixed number of queries whatever the
 * period. The orders reports are one grouped query over the (status,
 * created_at, ...) index plus one for the names. Orders and payments belong
 * to the work day they were made in, like the orders table: an order at
 * 02:00 counts for the day before.
 */
class ReportService
{
    public function __construct(private readonly WorkDay $workDay) {}

    /**
     * Delivered orders per captain: count, fees and office share. The office
     * share is what the captain owes the office, so over the same orders it
     * equals total_due on the accounting screen.
     *
     * @return array{rows: list<array{captain: array{id: int, name: string, mobile: string}, orders_count: int, fees_total: int, office_share_total: int}>, totals: array{orders_count: int, fees_total: int, office_share_total: int}}
     */
    public function orders(?string $from, ?string $to, ?int $captainId): array
    {
        $groups = $this->period(Order::query(), $from, $to)
            ->where('status', OrderStatus::Delivered)
            ->when($captainId !== null, fn (Builder $q) => $q->where('captain_id', $captainId))
            ->groupBy('captain_id')
            ->selectRaw('captain_id, count(*) as orders_count, sum(fee) as fees_total, sum(office_share) as office_share_total')
            ->toBase()
            ->get();

        $captains = Captain::query()
            ->whereIn('id', $groups->pluck('captain_id'))
            ->get(['id', 'name', 'mobile'])
            ->keyBy('id');

        $rows = $groups
            // A delivered order always has a captain, and captains are never deleted.
            ->map(fn (object $group) => [
                'captain' => [
                    'id' => (int) $group->captain_id,
                    'name' => (string) $captains->get($group->captain_id)?->name,
                    'mobile' => (string) $captains->get($group->captain_id)?->mobile,
                ],
                'orders_count' => (int) $group->orders_count,
                'fees_total' => (int) $group->fees_total,
                'office_share_total' => (int) $group->office_share_total,
            ])
            ->sortBy([['orders_count', 'desc'], ['captain.name', 'asc']])
            ->values();

        return [
            'rows' => $rows->all(),
            'totals' => [
                'orders_count' => (int) $rows->sum('orders_count'),
                'fees_total' => (int) $rows->sum('fees_total'),
                'office_share_total' => (int) $rows->sum('office_share_total'),
            ],
        ];
    }

    /**
     * Cancelled orders per reason, the most frequent first. Reasons with no
     * cancellation in the period are left out.
     *
     * @return array{rows: list<array{cancel_reason: CancelReason, count: int}>, total: int}
     */
    public function cancellations(?string $from, ?string $to): array
    {
        $groups = $this->period(Order::query(), $from, $to)
            ->where('status', OrderStatus::Cancelled)
            ->groupBy('cancel_reason_id')
            ->selectRaw('cancel_reason_id, count(*) as total')
            ->toBase()
            ->get();

        $reasons = CancelReason::query()
            ->whereIn('id', $groups->pluck('cancel_reason_id')->filter())
            ->get()
            ->keyBy('id');

        $rows = $groups
            ->filter(fn (object $group) => isset($reasons[$group->cancel_reason_id]))
            ->map(fn (object $group) => [
                'cancel_reason' => $reasons[$group->cancel_reason_id],
                'count' => (int) $group->total,
            ])
            ->sortBy([['count', 'desc'], [fn (array $a, array $b) => $a['cancel_reason']->id <=> $b['cancel_reason']->id]])
            ->values();

        return ['rows' => $rows->all(), 'total' => (int) $rows->sum('count')];
    }

    /**
     * Absences per captain, the most absent first (then by name), each with
     * its days newest first. An absence is stored on its work day, so the
     * period compares dates directly. A captain marked present again that
     * day still counts the day (returned_at says when they came back).
     *
     * @return list<array{captain: Captain, absent_days: int, absences: Collection<int, CaptainAbsence>}>
     */
    public function absences(?string $from, ?string $to, ?int $captainId): array
    {
        return CaptainAbsence::query()
            ->with(['captain:id,name,mobile', 'recordedBy:id,name'])
            ->when($from !== null, fn (Builder $q) => $q->where('work_day', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('work_day', '<=', $to))
            ->when($captainId !== null, fn (Builder $q) => $q->where('captain_id', $captainId))
            ->orderByDesc('work_day')
            ->get()
            ->groupBy('captain_id')
            ->map(fn (Collection $absences) => [
                'captain' => $absences->first()->captain,
                'absent_days' => $absences->count(),
                'absences' => $absences->values(),
            ])
            ->sortBy([['absent_days', 'desc'], [fn (array $a, array $b) => strcmp($a['captain']->name, $b['captain']->name)]])
            ->values()
            ->all();
    }

    /**
     * Payments received in the period (by work day), newest first, the
     * cancelled ones too (struck through on the screen). total_active is the
     * sum of the ones that still count.
     *
     * @return array{rows: Collection<int, CaptainPayment>, total_active: int}
     */
    public function payments(?string $from, ?string $to, ?int $captainId): array
    {
        $payments = $this->period(CaptainPayment::query(), $from, $to)
            ->with(['captain:id,name,mobile', 'receivedBy:id,name', 'cancelledBy:id,name'])
            ->withCount('lockedOrders')
            ->when($captainId !== null, fn (Builder $q) => $q->where('captain_id', $captainId))
            ->latest('id')
            ->get();

        return [
            'rows' => $payments,
            'total_active' => (int) $payments->where('is_cancelled', false)->sum('amount'),
        ];
    }

    /**
     * @template TModel of Order|CaptainPayment
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function period(Builder $query, ?string $from, ?string $to): Builder
    {
        return $query
            ->when($from !== null, fn (Builder $q) => $q->where('created_at', '>=', $this->workDay->rangeFor((string) $from)[0]))
            ->when($to !== null, fn (Builder $q) => $q->where('created_at', '<', $this->workDay->rangeFor((string) $to)[1]));
    }
}
