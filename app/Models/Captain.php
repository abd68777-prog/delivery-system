<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Support\WorkDay;
use Database\Factories\CaptainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A captain (SRS §3.1). Never deleted: deactivation replaces it, because
 * captains are linked to orders and payments. The status is computed
 * (App\Services\CaptainStatusService), never stored.
 *
 * @property int $id
 * @property string $name
 * @property string $mobile
 * @property string|null $notes
 * @property bool $is_active
 * @property Carbon|null $last_freed_at
 * @property int|null $open_orders_count Only with withOpenOrdersCount().
 * @property int|null $queue_position Not stored: set by CaptainStatusService::inQueueOrder().
 * @property int|string|null $total_due Only with BalanceService::withAccount() / load().
 * @property int|string|null $total_paid Only with BalanceService::withAccount() / load().
 * @property int|null $delivered_orders_count Only with BalanceService::withAccount() / load().
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['name', 'mobile', 'notes', 'is_active'])]
class Captain extends Model
{
    /** @use HasFactory<CaptainFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Orders with the captain now (CAPTAIN_WITH), the oldest assignment first.
     *
     * @return HasMany<Order, $this>
     */
    public function openOrders(): HasMany
    {
        return $this->orders()->where('status', OrderStatus::CaptainWith)->oldest('assigned_at')->oldest('id');
    }

    /**
     * Payments handed to the office, cancelled ones included.
     *
     * @return HasMany<CaptainPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CaptainPayment::class);
    }

    /**
     * @return HasMany<CaptainAbsence, $this>
     */
    public function absences(): HasMany
    {
        return $this->hasMany(CaptainAbsence::class);
    }

    /**
     * The absence of the current work day (06:00 to 06:00), present or not.
     *
     * @return HasOne<CaptainAbsence, $this>
     */
    public function currentAbsence(): HasOne
    {
        return $this->hasOne(CaptainAbsence::class)
            ->where('work_day', app(WorkDay::class)->current()->toDateString());
    }

    /**
     * @param  Builder<Captain>  $query
     */
    public function scopeWithOpenOrdersCount(Builder $query): void
    {
        $query->withCount(['orders as open_orders_count' => fn ($q) => $q->where('status', OrderStatus::CaptainWith)]);
    }

    /**
     * @param  Builder<Captain>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_freed_at' => 'datetime',
            'open_orders_count' => 'integer',
        ];
    }
}
