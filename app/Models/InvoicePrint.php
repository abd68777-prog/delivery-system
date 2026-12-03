<?php

namespace App\Models;

use App\Enums\PrintType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One invoice print or PDF download (SRS §2.6, §2.9). Append only: written
 * by App\Services\InvoiceService, never changed or deleted.
 *
 * @property int $id
 * @property int $order_id
 * @property PrintType $type
 * @property bool $is_duplicate
 * @property int $user_id
 * @property Carbon $created_at
 */
class InvoicePrint extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'type', 'is_duplicate', 'user_id'];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => PrintType::class,
            'is_duplicate' => 'boolean',
        ];
    }
}
