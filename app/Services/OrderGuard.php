<?php

namespace App\Services;

use App\Enums\EntityType;
use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Optimistic concurrency for order edits (SRS §6, alert 05): the client sends
 * the updated_at it last received; if the order changed since (an edit, an
 * assignment, a delivery from another device), the edit is refused with
 * STALE_ORDER instead of silently overwriting the other change.
 *
 * Call it on the order row locked with lockForUpdate(), in the same
 * transaction as the edit. Compared to the second, the precision the API
 * sends: two edits within the same second are not told apart (the row lock
 * still applies them one after the other).
 */
class OrderGuard
{
    public function ensureFresh(Order $locked, string $clientUpdatedAt): void
    {
        $client = null;

        if (trim($clientUpdatedAt) !== '') {
            try {
                $client = Carbon::parse($clientUpdatedAt)->getTimestamp();
            } catch (Throwable) {
                // Not a date: treated as stale.
            }
        }

        $current = $locked->updated_at;

        if ($client !== null && $current !== null && $current->getTimestamp() === $client) {
            return;
        }

        $last = ActivityLog::query()
            ->with('user')
            ->where('entity_type', EntityType::Order)
            ->where('entity_id', $locked->id)
            ->latest('id')
            ->first();

        throw new ApiException(ErrorCode::StaleOrder, context: [
            'current_updated_at' => $current?->toIso8601String(),
            'updated_by' => $last?->user === null ? null : ['id' => $last->user->id, 'name' => $last->user->name],
        ]);
    }
}
