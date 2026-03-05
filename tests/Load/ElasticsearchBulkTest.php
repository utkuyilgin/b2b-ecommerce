<?php

namespace Tests\Load;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientInterface;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ElasticsearchBulkTest — Sprint 3 / S3.7
 *
 * ElasticsearchService'in toplu yazma ve sorgulama kapasitesini ölçer.
 * Mock client kullanılır — gerçek ES bağlantısı gerekmez.
 *
 * SLO hedefleri:
 *   - 10k belge hazırlama (bellek/CPU) < 1 saniye
 *   - bulkIndex() batching doğru çalışmalı
 *   - Circuit breaker hata sonrası açılmalı
 *   - ES:bulk-index Artisan command doğru çalışmalı
 */
class ElasticsearchBulkTest extends TestCase
{
    use RefreshDatabase;

    private ElasticsearchService $es;
    private $mockClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockClient = Mockery::mock(ElasticsearchClientInterface::class);
        $this->es = new ElasticsearchService($this->mockClient);
    }

    // ── Test 1: 1000 döküman hazırlama hızı ──────────────────────────────────

    #[Test]
    public function prepares_1000_audit_documents_within_memory_slo(): void
    {
        $startMem  = memory_get_usage(true);
        $startTime = microtime(true);

        $docs = [];
        for ($i = 0; $i < 1000; $i++) {
            $docs[] = [
                '@timestamp'     => now()->toIso8601String(),
                'event_type'     => 'order.created',
                'entity_type'    => 'order',
                'entity_id'      => $i + 1,
                'actor_id'       => 1,
                'correlation_id' => Str::uuid()->toString(),
                'payload'        => ['seq' => $i, 'source' => 'test'],
            ];
        }

        $elapsed  = microtime(true) - $startTime;
        $memDelta = (memory_get_usage(true) - $startMem) / 1024 / 1024;

        $this->assertCount(1000, $docs);
        $this->assertLessThan(1, $elapsed, "1000 döküman hazırlama {$elapsed}s sürdü — SLO: <1s");
        $this->assertLessThan(10, $memDelta, "1000 döküman bellek artışı {$memDelta}MB — SLO: <10MB");
    }

    // ── Test 2: bulkIndex() batch boyutu doğrulaması ─────────────────────────

    #[Test]
    public function bulk_index_sends_correct_number_of_bulk_requests(): void
    {
        $totalDocs  = 100;
        $callCount  = 0;

        // bulkIndex() her çağrıda 1 bulk request gönderir
        $this->mockClient
            ->shouldReceive('bulk')
            ->andReturnUsing(function (array $params) use (&$callCount) {
                $callCount++;
                // body: [meta, doc, meta, doc, ...] → doc sayısı = body/2
                $docCount = count($params['body']) / 2;
                $this->assertLessThanOrEqual(100, $docCount, "Tek bulk request'te fazla döküman.");
                return ['errors' => false, 'items' => []];
            });

        // 100 dökümanı tek seferde gönder
        $docs = array_fill(0, $totalDocs, [
            '@timestamp' => now()->toIso8601String(),
            'event_type' => 'test.event',
            'entity_id'  => 1,
        ]);

        $result = $this->es->bulkIndex('b2b-audit-test', $docs);

        $this->assertTrue($result);
        $this->assertEquals(1, $callCount, "100 döküman için 1 bulk request bekleniyor.");
    }

    // ── Test 3: Circuit breaker — 3 hata sonrası açılmalı ───────────────────

    #[Test]
    public function circuit_breaker_opens_after_threshold_failures(): void
    {
        $this->mockClient
            ->shouldReceive('index')
            ->andThrow(new \RuntimeException('ES connection refused'));

        // İlk birkaç istek başarısız olmalı (circuit kapalı, deneniyor)
        $consecutiveFails = 0;
        for ($i = 0; $i < 5; $i++) {
            $result = $this->es->index('b2b-audit-test', ['event' => 'test']);
            if (! $result) {
                $consecutiveFails++;
            }
        }

        // En az 3 başarısız olmalı (circuit breaker eşiği)
        $this->assertGreaterThanOrEqual(3, $consecutiveFails,
            "Circuit breaker en az 3 hata sonrası açılmalı.");

        // Circuit açık — yeni istek ES'e gitmemeli (mock çağrılmaz)
        $this->mockClient->shouldNotReceive('bulk');
        $this->es->bulkIndex('b2b-audit-test', [['event' => 'test']]);
    }

    // ── Test 4: elasticsearch:bulk-index dry-run command testi ───────────────

    #[Test]
    public function es_bulk_index_artisan_command_dry_run_succeeds(): void
    {
        $this->artisan('elasticsearch:bulk-index', [
            '--count' => 500,
            '--batch' => 100,
            '--dry'   => true,
        ])
        ->assertSuccessful()
        ->expectsOutputToContain('DRY-RUN')
        ->expectsOutputToContain('500');
    }

    // ── Test 5: elasticsearch:bulk-index hız ölçümü (dry) ────────────────────

    #[Test]
    public function es_bulk_index_generates_documents_at_high_speed(): void
    {
        $startTime = microtime(true);

        $this->artisan('elasticsearch:bulk-index', [
            '--count' => 10000,
            '--batch' => 1000,
            '--dry'   => true,
        ])->assertSuccessful();

        $elapsed = microtime(true) - $startTime;

        // 10k döküman üretimi (disk I/O olmadan) < 5 saniye
        $this->assertLessThan(5, $elapsed,
            "10k döküman dry-run {$elapsed}s sürdü — SLO: <5s");
    }

    // ── Test 6: Büyük döküman seti bellek sınırı ─────────────────────────────

    #[Test]
    public function bulk_document_generation_respects_memory_limits(): void
    {
        $beforeMem = memory_get_usage(true);

        $docs = [];
        for ($i = 0; $i < 5000; $i++) {
            $docs[] = [
                '@timestamp'     => now()->toIso8601String(),
                'event_type'     => 'order.created',
                'entity_type'    => 'order',
                'entity_id'      => $i,
                'actor_id'       => 1,
                'correlation_id' => Str::uuid()->toString(),
                'payload'        => [
                    'seq'        => $i,
                    'extra_data' => str_repeat('x', 100),
                ],
            ];
        }

        $memUsed = (memory_get_usage(true) - $beforeMem) / 1024 / 1024;

        $this->assertCount(5000, $docs);
        // 5000 döküman için < 30MB bellek
        $this->assertLessThan(30, $memUsed,
            "5000 döküman {$memUsed}MB bellek kullandı — SLO: <30MB");
    }

    // ── Test 7: bulkIndex() errors flag işleme ────────────────────────────────

    #[Test]
    public function bulk_index_handles_partial_errors_gracefully(): void
    {
        $this->mockClient
            ->shouldReceive('bulk')
            ->once()
            ->andReturn([
                'errors' => true,  // Kısmı başarısız
                'items'  => [
                    ['index' => ['_id' => '1', 'result' => 'created']],
                    ['index' => ['_id' => '2', 'error'  => ['type' => 'mapper_exception']]],
                ],
            ]);

        $docs = [
            ['event_type' => 'ok'],
            ['event_type' => 'fail'],
        ];

        // errors=true olsa bile true dönmeli (graceful degradation)
        $result = $this->es->bulkIndex('b2b-audit-test', $docs);
        $this->assertTrue($result, "bulkIndex() partial error'da bile true dönmeli.");
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
