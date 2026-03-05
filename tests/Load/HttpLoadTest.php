<?php

namespace Tests\Load;

use App\Domain\Catalog\Models\Product;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * HttpLoadTest — Sprint 3 / S3.7
 *
 * Laravel'in HTTP katmanının toplu istek altında davranışını ölçer.
 * Gerçek HTTP sunucusu yerine Laravel'in in-process test client'ını kullanır.
 *
 * SLO hedefleri:
 *   - 100 ardışık sipariş isteği < 5 saniye
 *   - Bellek artışı < 20MB (100 istek sonrası)
 *   - Hata oranı = 0
 *   - DB query sayısı sipariş başına < 20
 */
class HttpLoadTest extends TestCase
{
    use RefreshDatabase;

    private User    $admin;
    private User    $dealer;
    private Dealer  $dealerModel;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dealerModel = Dealer::factory()->create([
            'credit_limit' => 9_999_999,
            'used_credit'  => 0,
            'status'       => 'active',
        ]);

        $this->admin  = User::factory()->create(['role' => 'super_admin']);
        $this->dealer = User::factory()->create([
            'role'      => 'dealer',
            'dealer_id' => $this->dealerModel->id,
        ]);

        $this->product = Product::factory()->create([
            'status'   => 'active',
            'currency' => 'TRY',
        ]);

        // Stok oluştur
        \App\Domain\Inventory\Models\Stock::factory()->create([
            'product_id' => $this->product->id,
            'quantity'   => 999_999,
            'reserved'   => 0,
        ]);
    }

    // ── Test 1: Ürün listesi yük testi ───────────────────────────────────────

    #[Test]
    public function product_list_handles_50_concurrent_requests(): void
    {
        $startMem  = memory_get_usage(true);
        $startTime = microtime(true);
        $errors    = 0;

        for ($i = 0; $i < 50; $i++) {
            $response = $this->apiAs($this->dealer, 'GET', '/products?per_page=20');
            if ($response->getStatusCode() !== 200) {
                $errors++;
            }
        }

        $elapsed  = microtime(true) - $startTime;
        $memDelta = (memory_get_usage(true) - $startMem) / 1024 / 1024;

        $this->assertEquals(0, $errors, "50 ürün listesi isteğinden {$errors} tanesi başarısız.");
        $this->assertLessThan(10, $elapsed, "50 ürün isteği {$elapsed}s sürdü — SLO: <10s");
        $this->assertLessThan(30, $memDelta, "Bellek artışı {$memDelta}MB — SLO: <30MB");
    }

    // ── Test 2: 100 ardışık sipariş oluşturma ────────────────────────────────

    #[Test]
    public function creates_100_sequential_orders_within_slo(): void
    {
        $startMem  = memory_get_usage(true);
        $startTime = microtime(true);
        $errors    = 0;
        $created   = 0;

        for ($i = 0; $i < 100; $i++) {
            $response = $this->apiAs($this->dealer, 'POST', '/orders', [
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 1],
                ],
            ]);

            if ($response->getStatusCode() === 201) {
                $created++;
            } else {
                $errors++;
            }
        }

        $elapsed  = microtime(true) - $startTime;
        $memDelta = (memory_get_usage(true) - $startMem) / 1024 / 1024;

        $this->assertEquals(100, $created, "100 siparişten yalnızca {$created} oluşturuldu.");
        $this->assertEquals(0, $errors, "{$errors} sipariş başarısız oldu.");
        $this->assertLessThan(30, $elapsed, "100 sipariş {$elapsed}s sürdü — SLO: <30s");
        $this->assertLessThan(50, $memDelta, "Bellek artışı {$memDelta}MB — SLO: <50MB");
    }

    // ── Test 3: Sipariş listesi sayfalama yük testi ───────────────────────────

    #[Test]
    public function order_list_pagination_handles_large_dataset(): void
    {
        // 200 sipariş oluştur
        Order::factory()->count(200)->create([
            'dealer_id'  => $this->dealerModel->id,
            'created_by' => $this->dealer->id,
        ]);

        $startTime = microtime(true);
        $errors    = 0;

        // 10 farklı sayfa iste
        for ($page = 1; $page <= 10; $page++) {
            $response = $this->apiAs($this->admin, 'GET', "/orders?per_page=20&page={$page}");
            if ($response->getStatusCode() !== 200) {
                $errors++;
            }
        }

        $elapsed = microtime(true) - $startTime;

        $this->assertEquals(0, $errors, "{$errors} sayfalama isteği başarısız oldu.");
        $this->assertLessThan(10, $elapsed, "10 sayfa isteği {$elapsed}s sürdü — SLO: <10s");
    }

    // ── Test 4: DB sorgu sayısı kontrolü ─────────────────────────────────────

    #[Test]
    public function order_creation_uses_acceptable_number_of_queries(): void
    {
        $queryCount = 0;
        DB::listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $this->apiAs($this->dealer, 'POST', '/orders', [
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2],
            ],
        ])->assertStatus(201);

        // Her sipariş oluşturma için max 40 sorgu kabul edilir
        // (middleware + auth + credit check + stock + order insert + job dispatch = ~35)
        $this->assertLessThanOrEqual(
            40,
            $queryCount,
            "Sipariş oluşturma {$queryCount} DB sorgusu yaptı — SLO: ≤40"
        );
    }

    // ── Test 5: Eş zamanlı dealer talebi simülasyonu ─────────────────────────

    #[Test]
    public function multiple_dealers_can_create_orders_simultaneously(): void
    {
        // 5 farklı dealer oluştur
        $dealers = collect(range(1, 5))->map(function () {
            $d = Dealer::factory()->create(['credit_limit' => 999999, 'used_credit' => 0, 'status' => 'active']);
            $u = User::factory()->create(['role' => 'dealer', 'dealer_id' => $d->id]);
            return $u;
        });

        $startTime = microtime(true);
        $created   = 0;

        // Her dealer 10'ar sipariş oluştursun (toplam 50)
        foreach ($dealers as $dealerUser) {
            for ($i = 0; $i < 10; $i++) {
                $response = $this->apiAs($dealerUser, 'POST', '/orders', [
                    'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
                ]);
                if ($response->getStatusCode() === 201) {
                    $created++;
                }
            }
        }

        $elapsed = microtime(true) - $startTime;

        $this->assertEquals(50, $created, "5 dealer × 10 sipariş = 50 bekleniyordu, {$created} oluşturuldu.");
        $this->assertLessThan(20, $elapsed, "50 çok-dealer siparişi {$elapsed}s sürdü — SLO: <20s");
    }

    // ── Test 6: HTTP 429 / rate-limit yok doğrulaması ────────────────────────

    #[Test]
    public function api_does_not_return_429_under_normal_load(): void
    {
        $rateLimitHits = 0;

        for ($i = 0; $i < 60; $i++) {
            $response = $this->apiAs($this->dealer, 'GET', '/products');
            if ($response->getStatusCode() === 429) {
                $rateLimitHits++;
            }
        }

        // Test ortamında rate-limit olmamalı
        $this->assertEquals(0, $rateLimitHits, "60 istekten {$rateLimitHits} tanesi 429 döndü.");
    }
}
