<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeDeparture;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeDeparture>
 */
class EmployeeDepartureFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'employee_name' => fake()->name(),
            'business_unit' => 'bali',
            'employee_type' => 'Harian',
            'reason' => 'resigned',
            'left_at' => today()->toDateString(),
            'created_by_id' => null,
        ];
    }
}
