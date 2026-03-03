<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\Stock;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'supplier_id' => User::factory()->create(['role' => 'supplier'])->id,
            'sku'         => strtoupper(fake()->unique()->bothify('SKU-####-??')),
            'name'        => fake()->words(3, true),
            'description' => fake()->sentence(),
            'base_price'  => 1000.00,
            'currency'    => 'TRY',
            'unit'        => 'piece',
            'min_quantity'=> 1,
            'status'      => 'active',
        ];
    }

    /** Stock kaydıyla birlikte oluştur */
    public function withStock(int $quantity = 100, int $reserved = 0): static
    {
        return $this->afterCreating(function (Product $product) use ($quantity, $reserved) {
            Stock::create([
                'product_id' => $product->id,
                'quantity'   => $quantity,
                'reserved'   => $reserved,
            ]);
        });
    }

    /** Stok yok */
    public function outOfStock(): static
    {
        return $this->afterCreating(function (Product $product) {
            Stock::create([
                'product_id' => $product->id,
                'quantity'   => 0,
                'reserved'   => 0,
            ]);
        });
    }

    public function inactive(): static
    {
        return $this->state(['status' => 'inactive']);
    }

    /** Fiyat grubu kaydı ekle */
    public function withPriceGroup(string $group, float $price): static
    {
        return $this->afterCreating(function (Product $product) use ($group, $price) {
            $product->priceGroups()->create([
                'price_group' => $group,
                'price'       => $price,
            ]);
        });
    }
}
