<?php

namespace Database\Factories;

use App\Models\Captain;
use App\Models\CaptainPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CaptainPayment>
 */
class CaptainPaymentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'captain_id' => Captain::factory(),
            'amount' => 100,
            'received_by' => User::factory(),
        ];
    }

    public function cancelled(?User $by = null): static
    {
        return $this->state(fn () => [
            'is_cancelled' => true,
            'cancel_reason' => 'wrong amount',
            'cancelled_by' => $by->id ?? User::factory(),
            'cancelled_at' => now(),
        ]);
    }
}
