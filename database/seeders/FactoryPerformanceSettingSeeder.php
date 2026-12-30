<?php

namespace Database\Seeders;

use App\Models\FactoryPerformanceSetting;
use Illuminate\Database\Seeder;

class FactoryPerformanceSettingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        FactoryPerformanceSetting::query()->updateOrCreate(
            ['id' => 1],
            [
                'monthly_capacity_per_employee' => FactoryPerformanceSetting::DEFAULT_MONTHLY_CAPACITY_PER_EMPLOYEE,
            ],
        );
    }
}
