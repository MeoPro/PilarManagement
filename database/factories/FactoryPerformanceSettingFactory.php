<?php

namespace Database\Factories;

use App\Models\FactoryPerformanceSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FactoryPerformanceSetting>
 */
class FactoryPerformanceSettingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'monthly_capacity_per_employee' => FactoryPerformanceSetting::DEFAULT_MONTHLY_CAPACITY_PER_EMPLOYEE,
        ];
    }
}
