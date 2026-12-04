<?php

namespace App\Models;

use Database\Factories\CustomerAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer's address (SRS §2.1). Never deleted: hiding removes it from the
 * pickers and keeps it on old orders.
 *
 * @property int $id
 * @property int $customer_id
 * @property string|null $label
 * @property string $text
 * @property int|null $area_id
 * @property bool $is_hidden
 * @property Carbon|null $last_used_at
 */
#[Fillable(['customer_id', 'label', 'text', 'area_id', 'is_hidden', 'last_used_at'])]
class CustomerAddress extends Model
{
    /** @use HasFactory<CustomerAddressFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_hidden' => false,
    ];

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The last used first; never used ones after, newest first.
     *
     * @param  Builder<CustomerAddress>  $query
     */
    public function scopeByLastUse(Builder $query): void
    {
        $query->orderByRaw('last_used_at IS NULL')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_hidden' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }
}
