<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\Stock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Stock>
 */
class StockFactory extends Factory
{
    protected $model = Stock::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'quantity'   => fake()->numberBetween(10, 500),
            'reserved'   => 0,
        ];
    }

    /**
     * Stok yok durumu
     */
    public function empty(): static
    {
        return $this->state(['quantity' => 0, 'reserved' => 0]);
    }

    /**
     * Belirli miktarda stok
     */
    public function withQuantity(int $quantity): static
    {
        return $this->state(['quantity' => $quantity, 'reserved' => 0]);
    }
}
