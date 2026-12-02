<?php

namespace App\Models;

use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A customer (SRS §2.1): one normalized mobile ("09…") per customer.
 * Never deleted, because orders point at them. Orders keep their own copy of
 * the name, mobile and address, so editing a customer never changes them.
 *
 * @property int $id
 * @property string $name
 * @property string $mobile
 * @property int|null $orders_count Only with withOrdersCount().
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['name', 'mobile'])]
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use HasFactory;

    /**
     * @return HasMany<CustomerAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /**
     * Addresses for the pickers: visible only, the last used first.
     *
     * @return HasMany<CustomerAddress, $this>
     */
    public function visibleAddresses(): HasMany
    {
        return $this->addresses()->where('is_hidden', false)->byLastUse();
    }

    /**
     * Adds orders_count (orders of this customer, any status).
     *
     * @param  Builder<Customer>  $query
     */
    public function scopeWithOrdersCount(Builder $query): void
    {
        $query->addSelect([
            'orders_count' => DB::table('orders')
                ->selectRaw('count(*)')
                ->whereColumn('orders.customer_id', 'customers.id'),
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'orders_count' => 'integer',
        ];
    }
}
