<?php

namespace Database\Factories;

use App\Models\Captain;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Captain>
 */
class CaptainFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->firstName(),
            'mobile' => '09'.fake()->unique()->numerify('########'),
            'notes' => null,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
