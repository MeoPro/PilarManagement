<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockEntry>
 */
class StockEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference_number' => 'SPK-STK-'.fake()->unique()->numerify('########'),
            'product_id' => Product::factory(),
            'source_type' => StockEntry::SOURCE_FACTORY,
            'subcontractor_id' => null,
            'source_name' => 'PF',
            'business_unit' => User::UNIT_FACTORY,
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'quantity' => 1,
            'hpp_unit_cost' => 10000,
            'sale_price_to_bali' => 20000,
            'occurred_at' => today(),
            'note' => null,
            'created_by_id' => null,
        ];
    }
}
