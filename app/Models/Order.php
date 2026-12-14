<?php

namespace App\Models;

use App\Enums\DeliveryMethod;
use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An order (SRS §2). It keeps its own copy of the customer's name, mobile and
 * address, so later edits never change it or its invoice. Never deleted.
 *
 * The status only changes through App\Services\OrderStateMachine.
 *
 * @property int $id
 * @property int $number
 * @property int $customer_id
 * @property int $address_id
 * @property string $customer_name
 * @property string $customer_mobile
 * @property string $address_text
 * @property int|null $area_id
 * @property string $body
 * @property string|null $notes
 * @property int $fee
 * @property int $office_share
 * @property int|null $share_percent
 * @property bool $fee_modified
 * @property bool $share_modified
 * @property int|null $captain_id
 * @property OrderStatus $status
 * @property DeliveryMethod $delivery_method
 * @property Carbon|null $assigned_at
 * @property Carbon|null $queued_at
 * @property int|null $cancel_reason_id
 * @property string|null $cancel_note
 * @property int|null $locked_by_payment_id
 * @property int $created_by
 * @property Carbon|null $closed_at
 * @property string|null $client_uuid
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Captain, $this>
     */
    public function captain(): BelongsTo
    {
        return $this->belongsTo(Captain::class);
    }

    /**
     * The address's area when the order was saved (a copy, like address_text).
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * @return BelongsTo<CancelReason, $this>
     */
    public function cancelReason(): BelongsTo
    {
        return $this->belongsTo(CancelReason::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Counted in a received captain payment: fee and share are frozen and it
     * cannot be reopened (SRS §4.5).
     */
    public function isLocked(): bool
    {
        return $this->locked_by_payment_id !== null;
    }

    /**
     * A percentage of a fee in whole pounds, rounded to the nearest pound
     * (half up): 10% of 2345 is 235. Integers only, no floats.
     */
    public static function percentShare(int $fee, int $percent): int
    {
        return intdiv($fee * $percent + 50, 100);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Invoice prints and PDF downloads, oldest first.
     *
     * @return HasMany<InvoicePrint, $this>
     */
    public function prints(): HasMany
    {
        return $this->hasMany(InvoicePrint::class)->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'delivery_method' => DeliveryMethod::class,
            'fee' => 'integer',
            'office_share' => 'integer',
            'share_percent' => 'integer',
            'fee_modified' => 'boolean',
            'share_modified' => 'boolean',
            'assigned_at' => 'datetime',
            'queued_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
