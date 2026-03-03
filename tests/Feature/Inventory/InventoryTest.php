<?php

namespace Tests\Feature\Inventory;

use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    // ── Listeleme ────────────────────────────────────────────────────────────

    #[Test]
    public function warehouse_user_can_list_inventory(): void
    {
        $product = Product::factory()->withStock(10)->create();
        $user    = $this->warehouseUser();

        $response = $this->apiAs($user, 'GET', '/inventory');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data',
                     'meta' => ['total', 'correlation_id'],
                 ]);
    }

    #[Test]
    public function admin_can_list_inventory(): void
    {
        Product::factory()->withStock(5)->count(3)->create();

        $response = $this->apiAs($this->adminUser(), 'GET', '/inventory');

        $response->assertStatus(200);
        $this->assertGreaterThanOrEqual(3, count($response->json('data')));
    }

    #[Test]
    public function dealer_cannot_list_inventory(): void
    {
        $dealer = $this->dealerUser();

        $this->apiAs($dealer, 'GET', '/inventory')->assertStatus(403);
    }

    #[Test]
    public function unauthenticated_cannot_list_inventory(): void
    {
        $this->getJson('/api/v1/inventory')->assertStatus(401);
    }

    // ── Stok Güncelleme ──────────────────────────────────────────────────────

    #[Test]
    public function warehouse_user_can_add_stock(): void
    {
        $product = Product::factory()->create();
        Stock::create(['product_id' => $product->id, 'quantity' => 10, 'reserved' => 0]);
        $user = $this->warehouseUser();

        $response = $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 20,
            'type'     => 'in',
            'note'     => 'Yeni sevkiyat',
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('stocks', [
            'product_id' => $product->id,
            'quantity'   => 30, // 10 + 20
        ]);
    }

    #[Test]
    public function warehouse_user_can_remove_stock(): void
    {
        $product = Product::factory()->create();
        Stock::create(['product_id' => $product->id, 'quantity' => 50, 'reserved' => 0]);
        $user = $this->warehouseUser();

        $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 10,
            'type'     => 'out',
        ])->assertStatus(200);

        $this->assertDatabaseHas('stocks', [
            'product_id' => $product->id,
            'quantity'   => 40, // 50 - 10
        ]);
    }

    #[Test]
    public function warehouse_user_can_adjust_stock(): void
    {
        $product = Product::factory()->create();
        Stock::create(['product_id' => $product->id, 'quantity' => 100, 'reserved' => 0]);
        $user = $this->warehouseUser();

        $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 75,
            'type'     => 'adjustment',
            'note'     => 'Sayım sonrası düzeltme',
        ])->assertStatus(200);

        $this->assertDatabaseHas('stocks', [
            'product_id' => $product->id,
            'quantity'   => 75,
        ]);
    }

    #[Test]
    public function stock_movement_is_recorded(): void
    {
        $product = Product::factory()->create();
        Stock::create(['product_id' => $product->id, 'quantity' => 0, 'reserved' => 0]);
        $user = $this->warehouseUser();

        $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 50,
            'type'     => 'in',
            'note'     => 'İlk stok girişi',
        ])->assertStatus(200);

        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type'       => 'in',
            'quantity'   => 50,
            'note'       => 'İlk stok girişi',
        ]);
    }

    #[Test]
    public function update_stock_validates_required_fields(): void
    {
        $product = Product::factory()->create();
        $user    = $this->warehouseUser();

        $response = $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", []);

        $response->assertStatus(422)
                 ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $details = $response->json('error.details');
        $this->assertArrayHasKey('quantity', $details);
        $this->assertArrayHasKey('type', $details);
    }

    #[Test]
    public function update_stock_rejects_invalid_type(): void
    {
        $product = Product::factory()->create();
        $user    = $this->warehouseUser();

        $response = $this->apiAs($user, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 10,
            'type'     => 'invalid_type',
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('type', $response->json('error.details'));
    }

    #[Test]
    public function update_stock_returns_404_for_nonexistent_product(): void
    {
        $user = $this->warehouseUser();

        $this->apiAs($user, 'PATCH', '/inventory/99999/stock', [
            'quantity' => 10,
            'type'     => 'in',
        ])->assertStatus(404);
    }

    #[Test]
    public function dealer_cannot_update_stock(): void
    {
        $product = Product::factory()->create();
        $dealer  = $this->dealerUser();

        $this->apiAs($dealer, 'PATCH', "/inventory/{$product->id}/stock", [
            'quantity' => 10,
            'type'     => 'in',
        ])->assertStatus(403);
    }
}
