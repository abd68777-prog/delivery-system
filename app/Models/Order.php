<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property string $body
 * @property string|null $notes
 * @property int $fee
 * @property int $office_share
 * @property bool $fee_modified
 * @property bool $share_modified
 * @property int|null $captain_id
 * @property OrderStatus $status
 * @property string $delivery_method
 * @property Carbon|null $assigned_at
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
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'fee' => 'integer',
            'office_share' => 'integer',
            'fee_modified' => 'boolean',
            'share_modified' => 'boolean',
            'assigned_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }
}
