<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use App\Enums\PrintType;
use App\Exceptions\ApiException;
use App\Models\InvoicePrint;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The invoice (SRS §2.6, §2.7, §2.9). The PDF is made in the browser from the
 * same design and nothing is stored here: the server only keeps who printed
 * or downloaded it, and when. The first print or PDF of an order is the
 * original; anything after it, of either type, is a duplicate.
 */
class InvoiceService
{
    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * The same rule as the print button (actions.print): the order is with
     * its captain.
     */
    public function ensurePrintable(Order $order): void
    {
        if ($order->captain_id === null) {
            throw new ApiException(ErrorCode::OrderHasNoCaptain, context: ['status' => $order->status->value]);
        }

        if ($order->status !== OrderStatus::CaptainWith) {
            throw new ApiException(ErrorCode::OrderFinal, context: ['status' => $order->status->value]);
        }
    }

    /**
     * Was the invoice printed or downloaded before? (one indexed lookup)
     */
    public function wasPrinted(Order $order): bool
    {
        return InvoicePrint::query()->where('order_id', $order->id)->exists();
    }

    /**
     * Record one print or PDF download. The order row is locked so two prints
     * at the same moment cannot both be the original. The order itself is not
     * changed (no new updated_at), so printing never makes another device's
     * copy stale.
     */
    public function recordPrint(Order $order, PrintType $type, User $by): InvoicePrint
    {
        return DB::transaction(function () use ($order, $type, $by) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $this->ensurePrintable($locked);

            $print = InvoicePrint::query()->create([
                'order_id' => $locked->id,
                'type' => $type,
                'is_duplicate' => $this->wasPrinted($locked),
                'user_id' => $by->id,
            ]);

            $this->logger->log($locked, ActivityEvent::Printed, after: [
                'print_id' => $print->id,
                'type' => $type->value,
                'is_duplicate' => $print->is_duplicate,
            ]);

            return $print->setRelation('user', $by);
        });
    }
}
