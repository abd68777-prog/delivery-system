<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Order;
use App\Support\WorkDay;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Whether a captain can take one more order now (SRS §2.4, §3.3, §3.4).
 * Used when an order is created with a captain, assigned or reassigned.
 *
 * The captain row is locked first, so two devices giving orders to the same
 * captain at the same moment are checked one after the other: the first is
 * accepted, the second sees the new count and gets CAPTAIN_LIMIT_REACHED
 * (deactivation and "absent" take the same lock).
 */
class CaptainAssignment
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly WorkDay $workDay,
    ) {}

    /**
     * Lock the captain and check them. Returns the locked captain and how many
     * orders they had before this one.
     *
     * @param  bool  $confirmBusy  The employee confirmed giving a second order to a busy captain.
     * @return array{captain: Captain, open_orders: int}
     */
    public function lockForNewOrder(int $captainId, bool $confirmBusy): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Check the captain inside the transaction that assigns the order.');
        }

        $captain = Captain::query()->lockForUpdate()->find($captainId)
            ?? throw new ApiException(ErrorCode::NotFound, context: ['captain_id' => $captainId]);

        if (! $captain->is_active) {
            throw new ApiException(ErrorCode::CaptainInactive, context: ['captain_id' => $captain->id]);
        }

        $absent = CaptainAbsence::query()
            ->where('captain_id', $captain->id)
            ->where('work_day', $this->workDay->current()->toDateString())
            ->whereNull('returned_at')
            ->exists();

        if ($absent) {
            throw new ApiException(ErrorCode::CaptainAbsent, context: ['captain_id' => $captain->id]);
        }

        $openOrders = Order::query()
            ->where('captain_id', $captain->id)
            ->where('status', OrderStatus::CaptainWith)
            ->oldest('assigned_at')
            ->get(['id', 'number', 'address_text']);

        $max = $this->settings->maxOpenOrdersPerCaptain();

        if ($openOrders->count() >= $max) {
            throw new ApiException(ErrorCode::CaptainLimitReached, context: [
                'captain_id' => $captain->id,
                'open_orders' => $openOrders->count(),
                'max_open_orders' => $max,
            ]);
        }

        if ($openOrders->isNotEmpty() && ! $confirmBusy) {
            throw new ApiException(
                ErrorCode::CaptainBusyConfirmRequired,
                context: [
                    'captain_id' => $captain->id,
                    'open_orders' => $openOrders->count(),
                    'current_orders' => $openOrders->map(fn (Order $order) => [
                        'number' => $order->number,
                        'address_text' => $order->address_text,
                    ])->values()->all(),
                ],
                replace: ['address' => $openOrders->first()->address_text],
            );
        }

        return ['captain' => $captain, 'open_orders' => $openOrders->count()];
    }
}
