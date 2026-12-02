<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerAddress>
 */
class CustomerAddressFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'label' => null,
            'text' => fake()->streetAddress(),
            'is_hidden' => false,
            'last_used_at' => null,
        ];
    }

    public function hidden(): static
    {
        return $this->state(['is_hidden' => true]);
    }

    public function usedAt(string $time): static
    {
        return $this->state(['last_used_at' => $time]);
    }
}
