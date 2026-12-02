<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Orders for tests, in any state (real orders only change through
 * OrderStateMachine).
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    private static int $number = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => ++self::$number,
            'customer_id' => Customer::factory(),
            'address_id' => fn (array $attributes) => CustomerAddress::factory()->create(['customer_id' => $attributes['customer_id']])->id,
            'customer_name' => fn (array $attributes) => Customer::query()->find($attributes['customer_id'])->name ?? 'زبون',
            'customer_mobile' => fn (array $attributes) => Customer::query()->find($attributes['customer_id'])->mobile ?? '0944000000',
            'address_text' => fn (array $attributes) => CustomerAddress::query()->find($attributes['address_id'])->text ?? 'عنوان',
            'body' => 'طلب',
            'fee' => 150,
            'office_share' => 0,
            'status' => OrderStatus::New,
            'captain_id' => null,
            'created_by' => User::factory(),
        ];
    }

    public function withCaptain(?Captain $captain = null): static
    {
        return $this->state(fn () => [
            'status' => OrderStatus::CaptainWith,
            'captain_id' => $captain->id ?? Captain::factory(),
            'assigned_at' => now(),
        ]);
    }

    public function delivered(?Captain $captain = null): static
    {
        return $this->withCaptain($captain)->state(['status' => OrderStatus::Delivered, 'closed_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => OrderStatus::Cancelled, 'closed_at' => now()]);
    }
}
