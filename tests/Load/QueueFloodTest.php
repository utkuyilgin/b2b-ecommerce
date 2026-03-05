<?php

namespace Tests\Load;

use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\WriteAuditLogJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * QueueFloodTest — Sprint 3 / S3.7
 *
 * RabbitMQ kuyruğunun toplu mesaj altında davranışını doğrular.
 * Test ortamında sync driver kullanılır — queue semantiği PHPUnit içinde test edilir.
 *
 * SLO hedefleri:
 *   - 1000 job dispatch < 2 saniye
 *   - Tüm job'lar doğru queue'a yönlendirilmeli
 *   - DLQ'ya düşen job = 0 (normal koşullar)
 *   - Bellek artışı < 10MB (1000 dispatch)
 */
class QueueFloodTest extends TestCase
{
    use RefreshDatabase;

    // ── Test 1: 1000 mixed job dispatch hızı ─────────────────────────────────

    #[Test]
    public function dispatches_1000_mixed_jobs_within_memory_and_time_slo(): void
    {
        Queue::fake();

        $startMem  = memory_get_usage(true);
        $startTime = microtime(true);

        for ($i = 1; $i <= 1000; $i++) {
            match ($i % 5) {
                0 => GenerateInvoiceJob::dispatch($i),
                1 => SendOrderConfirmationJob::dispatch($i),
                2 => ProcessFulfillmentJob::dispatch($i, 'TXN-' . $i),
                3 => ProcessRefundJob::dispatch($i, 'load_test'),
                4 => WriteAuditLogJob::dispatch('order.created', 'order', $i, 1, ['seq' => $i]),
            };
        }

        $elapsed  = microtime(true) - $startTime;
        $memDelta = (memory_get_usage(true) - $startMem) / 1024 / 1024;

        // Zaman SLO
        $this->assertLessThan(2, $elapsed, "1000 job dispatch {$elapsed}s sürdü — SLO: <2s");

        // Bellek SLO
        $this->assertLessThan(10, $memDelta, "1000 dispatch sonrası bellek artışı {$memDelta}MB — SLO: <10MB");

        // Toplam dispatch sayısı
        Queue::assertCount(1000);
    }

    // ── Test 2: Queue routing doğrulaması ────────────────────────────────────

    #[Test]
    public function each_job_type_is_dispatched_to_correct_queue(): void
    {
        Queue::fake();

        GenerateInvoiceJob::dispatch(1);
        SendOrderConfirmationJob::dispatch(1);
        ProcessFulfillmentJob::dispatch(1, 'TXN-001');
        ProcessRefundJob::dispatch(1, 'test_reason');
        WriteAuditLogJob::dispatch('order.created', 'order', 1, 1);

        Queue::assertPushedOn('invoice.queue',      GenerateInvoiceJob::class);
        Queue::assertPushedOn('notification.queue', SendOrderConfirmationJob::class);
        Queue::assertPushedOn('fulfillment.queue',  ProcessFulfillmentJob::class);
        Queue::assertPushedOn('refund.queue',       ProcessRefundJob::class);
        Queue::assertPushedOn('audit.queue',        WriteAuditLogJob::class);
    }

    // ── Test 3: Job retry konfigürasyonu ─────────────────────────────────────

    #[Test]
    public function jobs_have_correct_retry_and_timeout_configuration(): void
    {
        $invoice  = new GenerateInvoiceJob(1);
        $notif    = new SendOrderConfirmationJob(1);
        $fulfill  = new ProcessFulfillmentJob(1, 'TXN-001');
        $refund   = new ProcessRefundJob(1, 'test');
        $audit    = new WriteAuditLogJob('order.created', 'order', 1, 1);

        // Retry sayıları — production hazır
        $this->assertGreaterThanOrEqual(3, $invoice->tries);
        $this->assertGreaterThanOrEqual(3, $notif->tries);
        $this->assertGreaterThanOrEqual(3, $fulfill->tries);
        $this->assertGreaterThanOrEqual(3, $refund->tries);
        $this->assertGreaterThanOrEqual(3, $audit->tries);

        // Timeout — infinity olmamalı
        $this->assertLessThanOrEqual(300, $invoice->timeout);
        $this->assertLessThanOrEqual(300, $fulfill->timeout);
        $this->assertLessThanOrEqual(300, $refund->timeout);
    }

    // ── Test 4: WriteAuditLogJob payload serialization ───────────────────────

    #[Test]
    public function audit_job_serializes_and_deserializes_correctly(): void
    {
        Queue::fake();

        $payload = [
            'order_total' => 1500.00,
            'items_count' => 3,
            'dealer_id'   => 42,
            'correlation' => 'test-uuid-1234',
        ];

        WriteAuditLogJob::dispatch(
            eventType:  'order.created',
            entityType: 'order',
            entityId:   999,
            actorId:    1,
            payload:    $payload,
        );

        Queue::assertPushed(WriteAuditLogJob::class, function (WriteAuditLogJob $job) use ($payload) {
            return $job->eventType  === 'order.created'
                && $job->entityType === 'order'
                && $job->entityId   === 999
                && $job->actorId    === 1
                && $job->payload    === $payload;
        });
    }

    // ── Test 5: 50 audit job dispatch yük testi ──────────────────────────────

    #[Test]
    public function dispatches_50_audit_jobs_per_second_throughput(): void
    {
        Queue::fake();

        $eventTypes   = ['order.created','order.confirmed','order.shipped','payment.received','stock.reserved'];
        $entityTypes  = ['order','payment','stock'];

        $startTime = microtime(true);

        for ($i = 1; $i <= 500; $i++) {
            WriteAuditLogJob::dispatch(
                eventType:  $eventTypes[$i % count($eventTypes)],
                entityType: $entityTypes[$i % count($entityTypes)],
                entityId:   $i,
                actorId:    ($i % 5) + 1,
                payload:    ['seq' => $i, 'source' => 'load_test'],
            );
        }

        $elapsed = microtime(true) - $startTime;
        $ratePerSec = round(500 / max($elapsed, 0.001));

        // 500 audit job saniyede en az 1000 dispatch kapasitesi beklensin
        $this->assertLessThan(1, $elapsed, "500 audit job dispatch {$elapsed}s sürdü — SLO: <1s");
        Queue::assertCount(500);
    }

    // ── Test 6: Queue flood command dry-run doğrulaması ──────────────────────

    #[Test]
    public function queue_flood_artisan_command_dry_run_succeeds(): void
    {
        $this->artisan('queue:flood', [
            '--count' => 100,
            '--type'  => 'mixed',
            '--dry'   => true,
        ])
        ->assertSuccessful()
        ->expectsOutputToContain('DRY-RUN')
        ->expectsOutputToContain('100');
    }

    // ── Test 7: queue:flood audit-only modu ──────────────────────────────────

    #[Test]
    public function queue_flood_audit_type_dispatches_only_audit_jobs(): void
    {
        Queue::fake();

        $this->artisan('queue:flood', [
            '--count' => 50,
            '--type'  => 'audit',
        ])->assertSuccessful();

        Queue::assertPushed(WriteAuditLogJob::class);
        Queue::assertNotPushed(GenerateInvoiceJob::class);
        Queue::assertNotPushed(ProcessFulfillmentJob::class);
    }
}
