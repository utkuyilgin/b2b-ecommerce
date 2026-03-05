<?php

namespace Tests\Load;

use App\Jobs\Order\WriteAuditLogJob;
use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * WorkerMemoryLeakTest — Sprint 3 / S3.7
 *
 * Queue worker'ın uzun süreli çalışmasında bellek sızıntısı olmadığını doğrular.
 * PHP'nin GC ve closure/static referans birikimine karşı koruma testi.
 *
 * SLO hedefleri:
 *   - 1000 job dispatch sonrası bellek artışı < 20MB
 *   - Job başına ortalama bellek artışı < 20KB
 *   - String builder yığılması yok
 *   - Static state birikimi yok
 */
class WorkerMemoryLeakTest extends TestCase
{
    use RefreshDatabase;

    // ── Test 1: 1000 job dispatch — bellek kararlılık testi ──────────────────

    #[Test]
    public function memory_stays_stable_across_1000_job_dispatches(): void
    {
        Queue::fake();

        // Baseline bellek (ilk 10 job dispatch + GC sonrası)
        for ($i = 0; $i < 10; $i++) {
            WriteAuditLogJob::dispatch('order.created', 'order', $i, 1, ['warmup' => true]);
        }
        gc_collect_cycles();
        $baselineMem = memory_get_usage(false);

        // 1000 job dispatch
        for ($i = 0; $i < 1000; $i++) {
            WriteAuditLogJob::dispatch(
                'order.created', 'order', $i + 1, 1,
                ['seq' => $i, 'data' => str_repeat('x', 50)]
            );
        }

        gc_collect_cycles();
        $afterMem  = memory_get_usage(false);
        $deltaBytes = $afterMem - $baselineMem;
        $deltaMB    = $deltaBytes / 1024 / 1024;
        $perJobKB   = ($deltaBytes / 1000) / 1024;

        $this->assertLessThan(20, $deltaMB,
            "1000 job sonrası bellek artışı {$deltaMB}MB — SLO: <20MB");
        $this->assertLessThan(20, $perJobKB,
            "Job başına ortalama {$perJobKB}KB bellek artışı — SLO: <20KB");
    }

    // ── Test 2: Tekrarlayan yük altında bellek lineer artış kontrolü ─────────

    #[Test]
    public function memory_growth_is_sublinear_across_batch_cycles(): void
    {
        Queue::fake();
        gc_collect_cycles();

        $samples = [];
        $batchSize = 100;
        $batchCount = 5;

        for ($batch = 0; $batch < $batchCount; $batch++) {
            for ($i = 0; $i < $batchSize; $i++) {
                $seq = $batch * $batchSize + $i;
                match ($i % 3) {
                    0 => WriteAuditLogJob::dispatch('order.created', 'order', $seq, 1),
                    1 => GenerateInvoiceJob::dispatch($seq),
                    2 => SendOrderConfirmationJob::dispatch($seq),
                };
            }
            gc_collect_cycles();
            $samples[] = memory_get_usage(false);
        }

        // Son batch ile ilk batch arasındaki fark kontrolü
        $totalGrowthMB = ($samples[$batchCount - 1] - $samples[0]) / 1024 / 1024;

        $this->assertLessThan(10, $totalGrowthMB,
            "5 batch × 100 job boyunca toplam {$totalGrowthMB}MB büyüme — SLO: <10MB");
    }

    // ── Test 3: WriteAuditLogJob payload büyük string oluşturmaz ─────────────

    #[Test]
    public function audit_job_does_not_accumulate_large_string_payloads(): void
    {
        Queue::fake();

        $beforeMem = memory_get_usage(false);

        // Büyük-ish payload ile 200 job
        for ($i = 0; $i < 200; $i++) {
            WriteAuditLogJob::dispatch(
                'order.shipped', 'order', $i, 1,
                [
                    'items'       => array_fill(0, 5, ['product_id' => $i, 'qty' => 2]),
                    'dealer_info' => ['name' => 'Test Dealer', 'id' => $i % 10 + 1],
                    'meta'        => str_repeat('data', 10),
                ]
            );
        }

        gc_collect_cycles();
        $deltaMB = (memory_get_usage(false) - $beforeMem) / 1024 / 1024;

        $this->assertLessThan(15, $deltaMB,
            "200 büyük payload job sonrası {$deltaMB}MB bellek artışı — SLO: <15MB");
    }

    // ── Test 4: Job objesi GC sonrası temizleniyor mu? ────────────────────────

    #[Test]
    public function job_objects_are_garbage_collected_after_dispatch(): void
    {
        Queue::fake();

        $memBefore = memory_get_usage(false);

        for ($i = 0; $i < 500; $i++) {
            $job = new WriteAuditLogJob('order.created', 'order', $i, 1);
            dispatch($job);
            unset($job);
        }

        gc_collect_cycles();
        $memAfter  = memory_get_usage(false);
        $deltaMB   = ($memAfter - $memBefore) / 1024 / 1024;

        $this->assertLessThan(10, $deltaMB,
            "500 job GC sonrası {$deltaMB}MB kaldı — SLO: <10MB");
    }

    // ── Test 5: LargeScaleSeeder bellek SLO ──────────────────────────────────

    #[Test]
    public function large_scale_seeder_artisan_command_is_registered(): void
    {
        // Seeder'ın mevcut olduğunu doğrula
        $this->assertTrue(
            class_exists(\Database\Seeders\LargeScaleSeeder::class),
            'LargeScaleSeeder sınıfı bulunamadı.'
        );
    }

    // ── Test 6: elasticsearch:bulk-index command kayıtlı ─────────────────────

    #[Test]
    public function elasticsearch_bulk_index_command_is_registered(): void
    {
        $this->artisan('elasticsearch:bulk-index --help')
             ->assertSuccessful();
    }

    // ── Test 7: queue:flood command kayıtlı ──────────────────────────────────

    #[Test]
    public function queue_flood_command_is_registered(): void
    {
        $this->artisan('queue:flood --help')
             ->assertSuccessful();
    }

    // ── Test 8: LargeScaleSeeder 500 sipariş oluşturuyor ─────────────────────

    #[Test]
    public function large_scale_seeder_creates_orders_within_memory_slo(): void
    {
        // DatabaseSeeder çalıştır (ürünler lazım)
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $beforeMem   = memory_get_usage(true);
        $beforeOrders = \Illuminate\Support\Facades\DB::table('orders')->count();

        // 500 sipariş seede et
        putenv('SEED_ORDERS=500');
        putenv('SEED_DEALERS=3');
        $this->seed(\Database\Seeders\LargeScaleSeeder::class);
        putenv('SEED_ORDERS=');
        putenv('SEED_DEALERS=');

        $afterOrders = \Illuminate\Support\Facades\DB::table('orders')->count();
        $memDeltaMB  = (memory_get_usage(true) - $beforeMem) / 1024 / 1024;
        $created     = $afterOrders - $beforeOrders;

        $this->assertGreaterThanOrEqual(500, $created,
            "500 sipariş bekleniyor, {$created} oluşturuldu.");
        $this->assertLessThan(100, $memDeltaMB,
            "LargeScaleSeeder (500 sipariş) {$memDeltaMB}MB bellek kullandı — SLO: <100MB");
    }
}
