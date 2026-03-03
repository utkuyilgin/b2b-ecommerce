<?php

namespace Tests\Feature\Product;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductApiTest extends TestCase
{
    use RefreshDatabase;

    // ── Listeleme ────────────────────────────────────────────────────────────

    #[Test]
    public function anyone_authenticated_can_list_products(): void
    {
        Product::factory()->count(3)->create();
        $user = User::factory()->create(['role' => 'dealer']);

        $response = $this->apiAs($user, 'GET', '/products');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data',
                     'meta' => ['pagination' => ['total'], 'correlation_id'],
                 ]);
    }

    #[Test]
    public function product_list_is_paginated(): void
    {
        Product::factory()->count(20)->create();
        $user = User::factory()->create(['role' => 'dealer']);

        $response = $this->apiAs($user, 'GET', '/products?per_page=5');

        $response->assertStatus(200);
        $this->assertCount(5, $response->json('data'));
    }

    #[Test]
    public function product_list_filters_by_category(): void
    {
        $cat1 = Category::factory()->create();
        $cat2 = Category::factory()->create();

        Product::factory()->count(3)->create(['category_id' => $cat1->id]);
        Product::factory()->count(2)->create(['category_id' => $cat2->id]);

        $user = User::factory()->create(['role' => 'dealer']);

        $response = $this->apiAs($user, 'GET', "/products?category_id={$cat1->id}&per_page=50");

        $response->assertStatus(200);
        $this->assertCount(3, $response->json('data'));
    }

    #[Test]
    public function unauthenticated_cannot_list_products(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401);
    }

    // ── Detay ────────────────────────────────────────────────────────────────

    #[Test]
    public function can_get_product_detail(): void
    {
        $product = Product::factory()->create(['name' => 'Test Ürün', 'status' => 'active']);
        $user    = User::factory()->create(['role' => 'dealer']);

        $response = $this->apiAs($user, 'GET', "/products/{$product->id}");

        $response->assertStatus(200)
                 ->assertJsonPath('data.id', $product->id)
                 ->assertJsonPath('data.name', 'Test Ürün');
    }

    #[Test]
    public function returns_404_for_nonexistent_product(): void
    {
        $user = User::factory()->create(['role' => 'dealer']);

        $this->apiAs($user, 'GET', '/products/99999')
             ->assertStatus(404)
             ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    // ── Oluşturma ────────────────────────────────────────────────────────────

    #[Test]
    public function admin_can_create_product(): void
    {
        $admin    = $this->adminUser();
        $category = Category::factory()->create();

        $response = $this->apiAs($admin, 'POST', '/products', [
            'category_id' => $category->id,
            'sku'         => 'TEST-SKU-001',
            'name'        => 'Yeni Ürün',
            'base_price'  => 299.99,
        ]);

        $response->assertStatus(201)
                 ->assertJsonPath('data.sku', 'TEST-SKU-001')
                 ->assertJsonPath('data.name', 'Yeni Ürün');

        $this->assertDatabaseHas('products', ['sku' => 'TEST-SKU-001']);
    }

    #[Test]
    public function dealer_cannot_create_product(): void
    {
        $user     = User::factory()->create(['role' => 'dealer']);
        $category = Category::factory()->create();

        $this->apiAs($user, 'POST', '/products', [
            'category_id' => $category->id,
            'sku'         => 'DEALER-SKU',
            'name'        => 'Haksız Ürün',
            'base_price'  => 100,
        ])->assertStatus(403);
    }

    #[Test]
    public function create_product_validates_required_fields(): void
    {
        $admin = $this->adminUser();

        $response = $this->apiAs($admin, 'POST', '/products', []);

        $response->assertStatus(422)
                 ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $details = $response->json('error.details');
        $this->assertArrayHasKey('category_id', $details);
        $this->assertArrayHasKey('sku', $details);
        $this->assertArrayHasKey('name', $details);
        $this->assertArrayHasKey('base_price', $details);
    }

    #[Test]
    public function create_product_rejects_duplicate_sku(): void
    {
        $admin    = $this->adminUser();
        $category = Category::factory()->create();
        Product::factory()->create(['sku' => 'DUPE-SKU']);

        $response = $this->apiAs($admin, 'POST', '/products', [
            'category_id' => $category->id,
            'sku'         => 'DUPE-SKU',
            'name'        => 'Kopya Ürün',
            'base_price'  => 50,
        ]);

        $response->assertStatus(422);
        $this->assertArrayHasKey('sku', $response->json('error.details'));
    }

    // ── Güncelleme ───────────────────────────────────────────────────────────

    #[Test]
    public function admin_can_update_product(): void
    {
        $admin   = $this->adminUser();
        $product = Product::factory()->create(['name' => 'Eski Ad', 'base_price' => 100]);

        $response = $this->apiAs($admin, 'PUT', "/products/{$product->id}", [
            'name'       => 'Yeni Ad',
            'base_price' => 150,
        ]);

        $response->assertStatus(200)
                 ->assertJsonPath('data.name', 'Yeni Ad');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Yeni Ad']);
    }

    #[Test]
    public function dealer_cannot_update_product(): void
    {
        $user    = User::factory()->create(['role' => 'dealer']);
        $product = Product::factory()->create();

        $this->apiAs($user, 'PUT', "/products/{$product->id}", ['name' => 'Hack'])
             ->assertStatus(403);
    }

    // ── Silme ────────────────────────────────────────────────────────────────

    #[Test]
    public function admin_can_soft_delete_product(): void
    {
        $admin   = $this->adminUser();
        $product = Product::factory()->create();

        $this->apiAs($admin, 'DELETE', "/products/{$product->id}")
             ->assertStatus(204);

        $this->assertSoftDeleted('products', ['id' => $product->id]);
    }

    #[Test]
    public function dealer_cannot_delete_product(): void
    {
        $user    = User::factory()->create(['role' => 'dealer']);
        $product = Product::factory()->create();

        $this->apiAs($user, 'DELETE', "/products/{$product->id}")
             ->assertStatus(403);
    }
}
