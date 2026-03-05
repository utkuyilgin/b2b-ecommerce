<?php

namespace Database\Seeders;

use App\Domain\Catalog\Models\Product;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LargeScaleSeeder — Sprint 3 / S3.5
 *
 * 100.000 sipariş + 300.000–500.000 sipariş kalemi üretir.
 * Bulk INSERT kullanarak performansı optimize eder.
 *
 * Kullanım:
 *   php artisan db:seed --class=LargeScaleSeeder
 *   php artisan db:seed --class=LargeScaleSeeder --env=local
 *
 * Seçenekler (env değişkenleriyle):
 *   SEED_ORDERS=100000   php artisan db:seed --class=LargeScaleSeeder
 *   SEED_ORDERS=10000    (hızlı test)
 *
 * Süreler (tahmini, SQLite):
 *   10k   →  ~5s
 *   100k  → ~45s
 *   500k  →  ~4 dakika
 *
 * Üretilen veri:
 *   - 50 dealer  (her biri 2000 sipariş / 100k toplam)
 *   - 100k order (farklı durum dağılımı, tarih spread'i)
 *   - ~350k order_item (sipariş başına 2-5 ürün)
 */
class LargeScaleSeeder extends Seeder
{
    // Chunk boyutu — bellek / SQLite optimum dengesi
    private const ORDER_CHUNK       = 500;
    private const ITEM_CHUNK        = 2000;

    // Sipariş durum dağılımı (%'lik)
    private const STATUS_WEIGHTS = [
        'pending'    => 5,
        'confirmed'  => 10,
        'processing' => 15,
        'shipped'    => 20,
        'delivered'  => 45,
        'cancelled'  => 5,
    ];

    public function run(): void
    {
        $targetOrders = (int) env('SEED_ORDERS', 100_000);
        $dealerCount  = (int) env('SEED_DEALERS', 50);

        $this->command->info('');
        $this->command->info('  ╔══════════════════════════════════════════╗');
        $this->command->info('  ║  LargeScaleSeeder — Sprint 3 Big Data   ║');
        $this->command->info('  ╚══════════════════════════════════════════╝');
        $this->command->info('');
        $this->command->info("  Hedef : {$targetOrders} sipariş | {$dealerCount} dealer");
        $this->command->info('');

        $startedAt = microtime(true);

        // ── 1. Dealer + User oluştur ────────────────────────────────────────
        $dealerIds = $this->seedDealers($dealerCount);

        // ── 2. Ürünleri yükle ──────────────────────────────────────────────
        $productIds = Product::pluck('id')->toArray();
        if (empty($productIds)) {
            $this->command->error('Ürün bulunamadı! Önce DatabaseSeeder çalıştırın.');
            return;
        }
        $this->command->info("  Ürün : " . count($productIds) . " adet mevcut");

        // ── 3. Order + OrderItem bulk insert ──────────────────────────────
        $this->seedOrders($targetOrders, $dealerIds, $productIds);

        // ── 4. Özet ──────────────────────────────────────────────────────
        $elapsed    = round(microtime(true) - $startedAt, 1);
        $totalOrders = DB::table('orders')->count();
        $totalItems  = DB::table('order_items')->count();

        $this->command->info('');
        $this->command->info("  ✅ Tamamlandı: {$elapsed}s");
        $this->command->info("  📦 Toplam Sipariş  : {$totalOrders}");
        $this->command->info("  📋 Toplam Kalem    : {$totalItems}");
        $this->command->info("  🏢 Toplam Dealer   : " . count($dealerIds));
        $this->command->info('');
    }

    // ── Dealer oluştur ────────────────────────────────────────────────────────

    private function seedDealers(int $count): array
    {
        $this->command->info("  [1/3] Dealer oluşturuluyor ({$count} adet)...");

        // Mevcut dealer'ları al
        $existing = Dealer::pluck('id')->toArray();

        $needed = $count - count($existing);
        if ($needed <= 0) {
            $this->command->info("        → Zaten {$count} dealer mevcut, atlanıyor.");
            return Dealer::pluck('id')->toArray();
        }

        $this->command->info("        → {$needed} yeni dealer eklenecek...");

        $bar = $this->command->getOutput()->createProgressBar($needed);
        $bar->start();

        $priceGroups = ['standard', 'premium', 'vip'];

        for ($i = 0; $i < $needed; $i++) {
            $dealer = Dealer::create([
                'name'         => 'Load Test Bayi #' . ($i + count($existing) + 1),
                'tax_number'   => str_pad((string)(2000000000 + $i + count($existing)), 10, '0', STR_PAD_LEFT),
                'credit_limit' => random_int(20000, 200000),
                'used_credit'  => 0,
                'price_group'  => $priceGroups[array_rand($priceGroups)],
                'status'       => 'active',
            ]);

            // Her dealer için bir kullanıcı
            User::create([
                'name'      => "LT Dealer User #{$dealer->id}",
                'email'     => "lt_dealer_{$dealer->id}@b2b.test",
                'password'  => bcrypt('password'),
                'role'      => 'dealer',
                'dealer_id' => $dealer->id,
            ]);

            $bar->advance();
        }

        $bar->finish();
        $this->command->newLine();

        return Dealer::pluck('id')->toArray();
    }

    // ── Order + OrderItem bulk insert ─────────────────────────────────────────

    private function seedOrders(int $total, array $dealerIds, array $productIds): void
    {
        $this->command->info("  [2/3] Sipariş oluşturuluyor ({$total} adet, chunk=" . self::ORDER_CHUNK . ")...");

        $bar = $this->command->getOutput()->createProgressBar($total);
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% | %elapsed:6s% | ~%estimated:-6s% | %memory:6s%');
        $bar->start();

        // Dealer → user mapping (önbellekle)
        $dealerUserMap = User::whereIn('dealer_id', $dealerIds)
            ->pluck('id', 'dealer_id')
            ->toArray();

        // Fallback user (admin)
        $fallbackUserId = User::where('role', 'super_admin')->value('id') ?? 1;

        $statusPool     = $this->buildStatusPool();
        $now            = now();
        $seeded         = 0;

        while ($seeded < $total) {
            $chunkSize  = min(self::ORDER_CHUNK, $total - $seeded);
            $orderRows  = [];
            $orderNums  = [];

            // Batch timestamp (DB'ye gitmeden önce üretilmiş sıralı tarihler)
            $daysAgo = random_int(0, 365);

            for ($i = 0; $i < $chunkSize; $i++) {
                $dealerId = $dealerIds[array_rand($dealerIds)];
                $userId   = $dealerUserMap[$dealerId] ?? $fallbackUserId;
                $status   = $statusPool[array_rand($statusPool)];
                $subtotal = round(random_int(500, 50000) + random_int(0, 99) / 100, 2);
                $tax      = round($subtotal * 0.18, 2);
                $total    = $subtotal + $tax;
                $num      = 'ORD-LS-' . strtoupper(Str::random(10));
                $orderNums[] = $num;

                // Geçmişe yayılmış tarih (365 gün)
                $createdAt = $now->copy()->subDays($daysAgo)->subHours(random_int(0, 23))->subMinutes(random_int(0, 59));

                $orderRows[] = [
                    'order_number'    => $num,
                    'dealer_id'       => $dealerId,
                    'created_by'      => $userId,
                    'status'          => $status,
                    'subtotal'        => $subtotal,
                    'discount_amount' => 0,
                    'tax_amount'      => $tax,
                    'total_amount'    => $total,
                    'currency'        => 'TRY',
                    'correlation_id'  => Str::uuid()->toString(),
                    'created_at'      => $createdAt,
                    'updated_at'      => $createdAt,
                ];
            }

            // Bulk order insert
            DB::table('orders')->insert($orderRows);

            // Eklenen order id'lerini al (order_number üzerinden)
            $insertedOrders = DB::table('orders')
                ->whereIn('order_number', $orderNums)
                ->pluck('id', 'order_number')
                ->toArray();

            // Order items hazırla
            $itemRows = [];
            foreach ($insertedOrders as $ordNum => $ordId) {
                $itemCount = random_int(2, 5);
                // Tekrar eden ürün olmasın (shuffle + slice)
                $shuffled = $productIds;
                shuffle($shuffled);
                $selected = array_slice($shuffled, 0, min($itemCount, count($shuffled)));

                foreach ($selected as $productId) {
                    $qty       = random_int(1, 10);
                    $unitPrice = round(random_int(100, 20000) + random_int(0, 99) / 100, 2);
                    $itemRows[] = [
                        'order_id'    => $ordId,
                        'product_id'  => $productId,
                        'quantity'    => $qty,
                        'unit_price'  => $unitPrice,
                        'total_price' => round($qty * $unitPrice, 2),
                    ];
                }
            }

            // Bulk item insert (kendi chunk'ı)
            foreach (array_chunk($itemRows, self::ITEM_CHUNK) as $itemChunk) {
                DB::table('order_items')->insert($itemChunk);
            }

            $seeded += $chunkSize;
            $bar->advance($chunkSize);
        }

        $bar->finish();
        $this->command->newLine();
        $this->command->info('  [3/3] Tamamlandı.');
    }

    // ── Ağırlıklı durum havuzu ────────────────────────────────────────────────

    private function buildStatusPool(): array
    {
        $pool = [];
        foreach (self::STATUS_WEIGHTS as $status => $weight) {
            for ($i = 0; $i < $weight; $i++) {
                $pool[] = $status;
            }
        }
        return $pool;
    }
}
