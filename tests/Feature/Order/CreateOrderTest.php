<?php

namespace Tests\Feature\Order;

use App\Domain\Catalog\Models\Product;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Inventory\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CreateOrderTest extends TestCase
{
    use RefreshDatabase;

    private function setupDealerWithProduct(
        float $creditLimit = 50_000,
        int   $stock       = 100,
        float $basePrice   = 1_000,
        string $priceGroup = 'standard'
    ): array {
        $dealer  = Dealer::factory()->withCredit($creditLimit)->create(['price_group' => $priceGroup]);
        $user    = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $product = Product::factory()->withStock($stock)->create(['base_price' => $basePrice]);

        return compact('dealer', 'user', 'product');
    }

    // ── Başarılı sipariş ─────────────────────────────────────────────────────

    #[Test]
    public function dealer_can_create_order_successfully(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct();

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $response->assertStatus(201)
                 ->assertJsonPath('data.status', 'pending')
                 ->assertJsonStructure([
                     'data' => ['order_number', 'status', 'total_amount', 'items'],
                     'meta' => ['correlation_id'],
                 ]);
    }

    #[Test]
    public function order_is_saved_to_database(): void
    {
        Queue::fake();
        ['user' => $user, 'dealer' => $dealer, 'product' => $product] = $this->setupDealerWithProduct();

        $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201);

        $this->assertDatabaseHas('orders', [
            'dealer_id' => $dealer->id,
            'status'    => 'pending',
        ]);
    }

    #[Test]
    public function order_items_are_saved(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct();
        $product2 = Product::factory()->withStock(50)->create();

        $this->apiAs($user, 'POST', '/orders', [
            'items' => [
                ['product_id' => $product->id,  'quantity' => 1],
                ['product_id' => $product2->id, 'quantity' => 2],
            ],
        ])->assertStatus(201);

        $this->assertDatabaseCount('order_items', 2);
    }

    #[Test]
    public function stock_is_reserved_after_order(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct(stock: 50);

        $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
        ])->assertStatus(201);

        $this->assertDatabaseHas('stocks', [
            'product_id' => $product->id,
            'reserved'   => 5,
        ]);
    }

    #[Test]
    public function order_response_contains_correlation_id_in_meta(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct();

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $cid = $response->json('meta.correlation_id');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $cid
        );
    }

    // ── İndirim / Vergi ──────────────────────────────────────────────────────

    #[Test]
    public function premium_dealer_gets_discount(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct(
            basePrice: 1000, priceGroup: 'premium'
        );

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $response->assertStatus(201);
        $this->assertGreaterThan(0, $response->json('data.discount_amount'));
    }

    #[Test]
    public function vip_dealer_gets_higher_discount_than_premium(): void
    {
        Queue::fake();

        ['user' => $userPremium, 'product' => $productPremium] = $this->setupDealerWithProduct(
            basePrice: 1000, priceGroup: 'premium'
        );
        ['user' => $userVip, 'product' => $productVip] = $this->setupDealerWithProduct(
            basePrice: 1000, priceGroup: 'vip'
        );

        $premiumDiscount = $this->apiAs($userPremium, 'POST', '/orders', [
            'items' => [['product_id' => $productPremium->id, 'quantity' => 1]],
        ])->json('data.discount_amount');

        $vipDiscount = $this->apiAs($userVip, 'POST', '/orders', [
            'items' => [['product_id' => $productVip->id, 'quantity' => 1]],
        ])->json('data.discount_amount');

        $this->assertGreaterThan((float) $premiumDiscount, (float) $vipDiscount);
    }

    #[Test]
    public function tax_amount_is_18_percent_of_discounted_subtotal(): void
    {
        Queue::fake();
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct(
            basePrice: 1000, priceGroup: 'standard'
        );

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $data     = $response->json('data');
        $subtotal = (float) $data['subtotal'];
        $discount = (float) $data['discount_amount'];
        $expected = round(($subtotal - $discount) * 0.18, 4);

        $this->assertEqualsWithDelta($expected, (float) $data['tax_amount'], 0.01);
    }

    // ── Hata senaryoları ─────────────────────────────────────────────────────

    #[Test]
    public function fails_with_credit_limit_exceeded(): void
    {
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct(
            creditLimit: 100, basePrice: 10_000
        );

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ]);

        $response->assertStatus(422)
                 ->assertJsonPath('error.code', 'CREDIT_LIMIT_EXCEEDED');
    }

    #[Test]
    public function fails_with_insufficient_stock(): void
    {
        // stock:2, creditLimit large enough so credit check passes first
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct(
            creditLimit: 999_999_999,
            stock: 2,
            basePrice: 1,
        );

        $response = $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 999]],
        ]);

        $response->assertStatus(422)
                 ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
    }

    #[Test]
    public function fails_without_items(): void
    {
        ['user' => $user] = $this->setupDealerWithProduct();

        $response = $this->apiAs($user, 'POST', '/orders', ['items' => []]);
        $response->assertStatus(422);

        // API uses custom error format: error.details.<field>
        $details = $response->json('error.details');
        $this->assertArrayHasKey('items', $details);
    }

    #[Test]
    public function fails_with_nonexistent_product(): void
    {
        ['user' => $user] = $this->setupDealerWithProduct();

        $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => 99999, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    #[Test]
    public function fails_with_quantity_zero(): void
    {
        ['user' => $user, 'product' => $product] = $this->setupDealerWithProduct();

        $this->apiAs($user, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 0]],
        ])->assertStatus(422);
    }

    #[Test]
    public function admin_cannot_create_order(): void
    {
        $admin   = User::factory()->create(['role' => 'admin']);
        $product = Product::factory()->withStock(10)->create();

        $this->apiAs($admin, 'POST', '/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(403);
    }

    #[Test]
    public function unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/v1/orders', ['items' => []])->assertStatus(401);
    }
}
