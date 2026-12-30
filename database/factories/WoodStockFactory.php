<?php

namespace Database\Factories;

use App\Models\WoodStock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WoodStock>
 */
class WoodStockFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wood_type' => fake()->randomElement(['Jati', 'Mahoni', 'Pinus']),
            'diameter' => fake()->randomFloat(2, 5, 50),
            'quantity' => fake()->numberBetween(1, 100),
            'unit_price' => null,
            'location' => WoodStock::LOCATION_FACTORY,
        ];
    }
}
