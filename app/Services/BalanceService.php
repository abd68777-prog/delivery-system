<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Captain;
use App\Models\CaptainPayment;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The captain's account (SRS §4.5), computed on every read and never stored:
 *
 *     balance = sum of office_share of their DELIVERED orders
 *             - sum of their payments that are not cancelled
 *
 * Cancelled orders and cancelled payments never count. Loaded as subqueries
 * of the captains query, so a list costs the same queries as one captain,
 * and each sum reads only an index (orders: status, captain_id, office_share).
 */
class BalanceService
{
    /**
     * Add total_due, total_paid and delivered_orders_count to a captains query.
     *
     * @param  Builder<Captain>  $query
     * @return Builder<Captain>
     */
    public function withAccount(Builder $query): Builder
    {
        return $query
            ->withSum(['orders as total_due' => $this->delivered(...)], 'office_share')
            ->withCount(['orders as delivered_orders_count' => $this->delivered(...)])
            ->withSum(['payments as total_paid' => $this->notCancelled(...)], 'amount');
    }

    /**
     * The same for a captain already loaded.
     */
    public function load(Captain $captain): Captain
    {
        return $captain
            ->loadSum(['orders as total_due' => $this->delivered(...)], 'office_share')
            ->loadCount(['orders as delivered_orders_count' => $this->delivered(...)])
            ->loadSum(['payments as total_paid' => $this->notCancelled(...)], 'amount');
    }

    /**
     * @return array{total_due: int, total_paid: int, balance: int, delivered_orders_count: int}
     */
    public function account(Captain $captain): array
    {
        $due = (int) $captain->total_due;
        $paid = (int) $captain->total_paid;

        return [
            'total_due' => $due,
            'total_paid' => $paid,
            'balance' => $due - $paid,
            'delivered_orders_count' => (int) $captain->delivered_orders_count,
        ];
    }

    public function balance(Captain $captain): int
    {
        return $this->account($captain)['balance'];
    }

    /**
     * @param  Builder<Order>|HasMany<Order, Captain>  $query
     */
    private function delivered(Builder|HasMany $query): void
    {
        $query->where('status', OrderStatus::Delivered);
    }

    /**
     * @param  Builder<CaptainPayment>|HasMany<CaptainPayment, Captain>  $query
     */
    private function notCancelled(Builder|HasMany $query): void
    {
        $query->where('is_cancelled', false);
    }
}
