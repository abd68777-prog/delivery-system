<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Exceptions\ApiException;
use App\Models\Captain;
use App\Models\CaptainPayment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Captain payments (SRS §4.5).
 *
 * Lock rule: a payment locks every order the captain delivered before it
 * (locked_by_payment_id). A locked order's fee and share cannot change and it
 * cannot be reopened, so the money already counted never moves.
 *
 * Locks: the captain row first (two payments of the same captain wait for
 * each other and cannot both spend the same balance), then their orders.
 */
class PaymentService
{
    /** MySQL may pick a deadlock victim (e.g. a reopen at the same moment): retry. */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private readonly Idempotency $idempotency,
        private readonly ActivityLogger $logger,
    ) {}

    /**
     * Record a payment of 1 up to the whole balance, at most once per
     * client_uuid. Refused (nothing saved, the uuid stays free) when the
     * amount is more than the balance: no negative balance, no advance.
     *
     * @return array{0: CaptainPayment, 1: bool} The payment, and whether this call created it.
     */
    public function record(Captain $captain, int $amount, ?string $note, string $clientUuid, User $by): array
    {
        return $this->idempotency->once(CaptainPayment::class, $clientUuid, fn () => DB::transaction(function () use ($captain, $amount, $note, $clientUuid, $by) {
            $locked = Captain::query()->lockForUpdate()->findOrFail($captain->id);

            // A current (locking) read: waits for a share edit in progress on
            // any of these orders instead of counting its old share.
            $toLock = Order::query()
                ->where('captain_id', $locked->id)
                ->where('status', OrderStatus::Delivered)
                ->whereNull('locked_by_payment_id')
                ->lockForUpdate()
                ->get(['id', 'office_share']);

            $balance = $this->balanceUnderLock($locked, (int) $toLock->sum('office_share'));

            if ($amount > $balance) {
                throw new ApiException(ErrorCode::PaymentExceedsBalance, context: ['balance' => $balance], replace: ['balance' => $balance]);
            }

            $payment = CaptainPayment::query()->create([
                'client_uuid' => $clientUuid,
                'captain_id' => $locked->id,
                'amount' => $amount,
                'received_by' => $by->id,
                'note' => $note,
            ]);

            // One statement for all of them. updated_at is left alone: the
            // lock is not a user's edit of the order.
            if ($toLock->isNotEmpty()) {
                Order::query()->whereKey($toLock->modelKeys())->toBase()->update(['locked_by_payment_id' => $payment->id]);
            }

            $this->logger->log($payment, ActivityEvent::PaymentCreated, after: [
                'captain_id' => $locked->id,
                'amount' => $amount,
                'note' => $note,
                'balance_before' => $balance,
                'locked_orders_count' => $toLock->count(),
            ]);

            return $payment;
        }, self::DEADLOCK_ATTEMPTS));
    }

    /**
     * Cancel the captain's last payment that is not cancelled (a mistake):
     * the orders it locked are open again, and it stays in the history,
     * struck through, with the reason, who cancelled it and when. Only the
     * payment the client shows as the last one: any other (an older one, or
     * one already cancelled by a double click or another device) is refused
     * with PAYMENT_NOT_LAST, so nothing else is cancelled by mistake.
     */
    public function cancelLast(Captain $captain, int $paymentId, string $reason, User $by): CaptainPayment
    {
        return DB::transaction(function () use ($captain, $paymentId, $reason, $by) {
            // The same lock as record(): a payment and a cancel never interleave.
            $locked = Captain::query()->lockForUpdate()->findOrFail($captain->id);

            $last = CaptainPayment::query()
                ->where('captain_id', $locked->id)
                ->where('is_cancelled', false)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($last === null) {
                throw new ApiException(ErrorCode::NoPaymentToCancel, context: ['payment_id' => $paymentId]);
            }

            if ($last->id !== $paymentId) {
                throw new ApiException(ErrorCode::PaymentNotLast, context: ['payment_id' => $paymentId, 'last_payment_id' => $last->id]);
            }

            $last->forceFill([
                'is_cancelled' => true,
                'cancel_reason' => $reason,
                'cancelled_by' => $by->id,
                'cancelled_at' => now(),
            ])->save();

            // One statement; updated_at is left alone, as when they were locked.
            $unlocked = Order::query()->where('locked_by_payment_id', $last->id)->toBase()->update(['locked_by_payment_id' => null]);

            $this->logger->log($last, ActivityEvent::PaymentCancelled,
                before: ['is_cancelled' => false],
                after: [
                    'is_cancelled' => true,
                    'cancel_reason' => $reason,
                    'amount' => $last->amount,
                    'unlocked_orders_count' => $unlocked,
                ],
            );

            return $last;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The balance read under the captain lock: shares of orders already
     * locked (frozen) + shares being locked now - payments not cancelled
     * (written only under the same lock).
     */
    private function balanceUnderLock(Captain $captain, int $unlockedShares): int
    {
        $lockedShares = (int) Order::query()
            ->where('captain_id', $captain->id)
            ->where('status', OrderStatus::Delivered)
            ->whereNotNull('locked_by_payment_id')
            ->sum('office_share');

        $paid = (int) CaptainPayment::query()
            ->where('captain_id', $captain->id)
            ->where('is_cancelled', false)
            ->sum('amount');

        return $lockedShares + $unlockedShares - $paid;
    }
}
