<?php

namespace Database\Factories;

use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\User;
use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CaptainAbsence>
 */
class CaptainAbsenceFactory extends Factory
{
    /**
     * Absent in the current work day by default.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'captain_id' => Captain::factory(),
            'work_day' => app(WorkDay::class)->current()->toDateString(),
            'note' => null,
            'recorded_by' => User::factory(),
            'returned_at' => null,
        ];
    }

    public function returned(): static
    {
        return $this->state(['returned_at' => now()]);
    }

    public function on(string $workDay): static
    {
        return $this->state(['work_day' => $workDay]);
    }
}
