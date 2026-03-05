<?php

namespace Tests\Unit\Elasticsearch;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientInterface;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Support\Facades\Log;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ElasticsearchServiceTest
 *
 * ElasticsearchService'i mock ElasticsearchClientInterface ile test eder.
 * Gerçek ES bağlantısı açılmaz — pure unit test.
 *
 * NOT: Elastic\Elasticsearch\Client final olduğu için interface mock'lanır.
 * NOT: Laravel TestCase kullanılır — config() ve Log facades için app context gerekli.
 */
class ElasticsearchServiceTest extends TestCase
{
    private ElasticsearchService $service;

    /** @var ElasticsearchClientInterface&MockInterface */
    private ElasticsearchClientInterface $mockClient;

    protected function setUp(): void
    {
        parent::setUp();

        // Log facade'ini spy — gerçek log yazılmaz, test çıktısı temiz kalır
        Log::spy();

        // Interface mock'lanır — final Client sorununu tamamen bypass eder
        $this->mockClient = Mockery::mock(ElasticsearchClientInterface::class);
        $this->service    = new ElasticsearchService($this->mockClient);
    }

    // ── index() ───────────────────────────────────────────────────────────────

    #[Test]
    public function index_returns_true_on_success(): void
    {
        $this->mockClient
            ->shouldReceive('index')
            ->once()
            ->with(Mockery::on(fn($p) =>
                $p['index'] === 'b2b-audit' &&
                $p['body']['event_type'] === 'order.created'
            ))
            ->andReturn(['result' => 'created', '_id' => 'abc123']);

        $result = $this->service->index('b2b-audit', ['event_type' => 'order.created']);

        $this->assertTrue($result);
    }

    #[Test]
    public function index_returns_false_on_exception(): void
    {
        $this->mockClient
            ->shouldReceive('index')
            ->once()
            ->andThrow(new \RuntimeException('Connection refused'));

        $result = $this->service->index('b2b-audit', ['event_type' => 'test']);

        $this->assertFalse($result);
    }

    #[Test]
    public function index_with_explicit_id_passes_id_param(): void
    {
        $this->mockClient
            ->shouldReceive('index')
            ->once()
            ->with(Mockery::on(fn($p) => ($p['id'] ?? null) === 'doc-123'))
            ->andReturn(['result' => 'created', '_id' => 'doc-123']);

        $result = $this->service->index('b2b-audit', ['foo' => 'bar'], 'doc-123');

        $this->assertTrue($result);
    }

    // ── search() ─────────────────────────────────────────────────────────────

    #[Test]
    public function search_returns_hits_and_total(): void
    {
        $fakeHits = [
            ['_id' => '1', '_source' => ['event_type' => 'order.created', 'entity_id' => 42]],
            ['_id' => '2', '_source' => ['event_type' => 'order.paid',    'entity_id' => 42]],
        ];

        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => [
                    'total' => ['value' => 2, 'relation' => 'eq'],
                    'hits'  => $fakeHits,
                ],
            ]);

        $result = $this->service->search('b2b-audit-*', ['query' => ['match_all' => (object)[]]]);

        $this->assertSame(2, $result['total']);
        $this->assertCount(2, $result['hits']);
        $this->assertSame('order.created', $result['hits'][0]['event_type']);
        $this->assertSame('1', $result['hits'][0]['_id']);
    }

    #[Test]
    public function search_returns_empty_on_exception(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('ES down'));

        $result = $this->service->search('b2b-audit-*', []);

        $this->assertSame(0, $result['total']);
        $this->assertEmpty($result['hits']);
    }

    #[Test]
    public function search_returns_empty_on_no_results(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ]);

        $result = $this->service->search('b2b-audit-*', []);

        $this->assertSame(0, $result['total']);
        $this->assertEmpty($result['hits']);
    }

    #[Test]
    public function search_passes_size_and_from_to_client(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(fn($p) =>
                ($p['body']['size'] ?? null) === 5 &&
                ($p['body']['from'] ?? null) === 10
            ))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->service->search('b2b-audit-*', [], size: 5, from: 10);
    }

    // ── aggregate() ──────────────────────────────────────────────────────────

    #[Test]
    public function aggregate_returns_aggregations(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'aggregations' => [
                    'by_event_type' => [
                        'buckets' => [
                            ['key' => 'order.created', 'doc_count' => 10],
                            ['key' => 'order.paid',    'doc_count' => 7],
                        ],
                    ],
                ],
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ]);

        $result = $this->service->aggregate(
            'b2b-audit-*',
            ['by_event_type' => ['terms' => ['field' => 'event_type']]]
        );

        $this->assertArrayHasKey('by_event_type', $result);
        $this->assertCount(2, $result['by_event_type']['buckets']);
        $this->assertSame('order.created', $result['by_event_type']['buckets'][0]['key']);
    }

    #[Test]
    public function aggregate_returns_empty_on_exception(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('timeout'));

        $result = $this->service->aggregate('b2b-audit-*', []);

        $this->assertEmpty($result);
    }

    #[Test]
    public function aggregate_sends_query_filter_when_provided(): void
    {
        $this->mockClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(fn($p) =>
                isset($p['body']['query']['range'])
            ))
            ->andReturn(['aggregations' => [], 'hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->service->aggregate(
            'b2b-audit-*',
            [],
            query: ['range' => ['occurred_at' => ['gte' => 'now-7d/d']]]
        );
    }

    // ── bulkIndex() ───────────────────────────────────────────────────────────

    #[Test]
    public function bulk_index_returns_true_on_success(): void
    {
        $this->mockClient
            ->shouldReceive('bulk')
            ->once()
            ->andReturn(['errors' => false, 'items' => []]);

        $result = $this->service->bulkIndex('b2b-audit', [
            ['event_type' => 'order.created', 'entity_id' => 1],
            ['event_type' => 'order.paid',    'entity_id' => 1],
        ]);

        $this->assertTrue($result);
    }

    #[Test]
    public function bulk_index_returns_false_on_empty_docs(): void
    {
        $this->mockClient->shouldNotReceive('bulk');

        $result = $this->service->bulkIndex('b2b-audit', []);

        $this->assertFalse($result);
    }

    #[Test]
    public function bulk_index_builds_correct_body_format(): void
    {
        $this->mockClient
            ->shouldReceive('bulk')
            ->once()
            ->with(Mockery::on(function ($params) {
                // body: [meta, doc, meta, doc, ...]
                $body = $params['body'];
                return count($body) === 4 &&
                       isset($body[0]['index']['_index']) &&
                       isset($body[2]['index']['_index']);
            }))
            ->andReturn(['errors' => false, 'items' => []]);

        $this->service->bulkIndex('b2b-audit', [
            ['event_type' => 'a'],
            ['event_type' => 'b'],
        ]);
    }

    // ── Circuit Breaker ───────────────────────────────────────────────────────

    #[Test]
    public function circuit_is_closed_initially(): void
    {
        $this->assertTrue($this->service->isAvailable());
    }

    #[Test]
    public function circuit_opens_after_threshold_failures(): void
    {
        // Config olmadan default: 3
        $threshold = 3;

        $this->mockClient
            ->shouldReceive('index')
            ->times($threshold)
            ->andThrow(new \RuntimeException('ES down'));

        for ($i = 0; $i < $threshold; $i++) {
            $this->service->index('b2b-audit', ['test' => $i]);
        }

        // Circuit açık — bir sonraki çağrı client'a gitmez
        $this->mockClient->shouldNotReceive('index');
        $result = $this->service->index('b2b-audit', ['test' => 'after_open']);

        $this->assertFalse($result);
        $this->assertFalse($this->service->isAvailable());
    }

    #[Test]
    public function circuit_resets_after_success(): void
    {
        // Önce başarısız yap (threshold - 1, circuit açılmaz)
        $this->mockClient
            ->shouldReceive('index')
            ->once()
            ->andThrow(new \RuntimeException('transient'));

        $this->service->index('b2b-audit', ['step' => 1]);

        // Sonra başarılı
        $this->mockClient
            ->shouldReceive('index')
            ->once()
            ->andReturn(['result' => 'created', '_id' => 'x']);

        $this->service->index('b2b-audit', ['step' => 2]);

        // Circuit hâlâ kapalı
        $this->assertTrue($this->service->isAvailable());
    }

    // ── ping() ───────────────────────────────────────────────────────────────

    #[Test]
    public function ping_returns_true_when_es_responds(): void
    {
        $this->mockClient
            ->shouldReceive('ping')
            ->once()
            ->andReturn(true);

        $this->assertTrue($this->service->ping());
    }

    #[Test]
    public function ping_returns_false_when_es_unreachable(): void
    {
        $this->mockClient
            ->shouldReceive('ping')
            ->once()
            ->andReturn(false);

        $this->assertFalse($this->service->ping());
    }

    // ── ensureIndex() ────────────────────────────────────────────────────────

    #[Test]
    public function ensure_index_returns_true_when_index_exists(): void
    {
        $this->mockClient
            ->shouldReceive('indexExists')
            ->once()
            ->with(['index' => 'b2b-audit'])
            ->andReturn(true);

        $this->mockClient->shouldNotReceive('createIndex');

        $result = $this->service->ensureIndex('b2b-audit');

        $this->assertTrue($result);
    }

    #[Test]
    public function ensure_index_creates_index_when_not_exists(): void
    {
        $this->mockClient
            ->shouldReceive('indexExists')
            ->once()
            ->andReturn(false);

        $this->mockClient
            ->shouldReceive('createIndex')
            ->once()
            ->with(Mockery::on(fn($p) => $p['index'] === 'b2b-audit'))
            ->andReturn(['acknowledged' => true]);

        $result = $this->service->ensureIndex('b2b-audit');

        $this->assertTrue($result);
    }

    #[Test]
    public function ensure_index_passes_mappings_on_create(): void
    {
        $mappings = ['mappings' => ['properties' => ['event_type' => ['type' => 'keyword']]]];

        $this->mockClient->shouldReceive('indexExists')->andReturn(false);
        $this->mockClient
            ->shouldReceive('createIndex')
            ->once()
            ->with(Mockery::on(fn($p) => isset($p['body']['mappings'])))
            ->andReturn(['acknowledged' => true]);

        $this->service->ensureIndex('b2b-audit', $mappings);
    }
}
