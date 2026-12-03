<?php

namespace App\Models;

use Database\Factories\CaptainPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Money a captain handed to the office (SRS §4.5). Never deleted: a mistaken
 * payment is cancelled and stays in the history, struck through. Amounts are
 * whole new Syrian pounds. created_at = when it was received.
 *
 * @property int $id
 * @property int $captain_id
 * @property int $amount
 * @property int $received_by
 * @property string|null $note
 * @property bool $is_cancelled
 * @property string|null $cancel_reason
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $client_uuid
 * @property int|null $locked_orders_count Only with withCount('lockedOrders').
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['client_uuid', 'captain_id', 'amount', 'received_by', 'note', 'is_cancelled', 'cancel_reason', 'cancelled_by', 'cancelled_at'])]
class CaptainPayment extends Model
{
    /** @use HasFactory<CaptainPaymentFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Captain, $this>
     */
    public function captain(): BelongsTo
    {
        return $this->belongsTo(Captain::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Delivered orders this payment locked (SRS §4.5 lock rule).
     *
     * @return HasMany<Order, $this>
     */
    public function lockedOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'locked_by_payment_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'is_cancelled' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }
}
