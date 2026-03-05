<?php

namespace Tests\Feature\Elasticsearch;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientInterface;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * OrderAnalyticsTest — S2.7
 *
 * GET /api/v1/admin/analytics/orders endpoint'ini test eder.
 */
class OrderAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    /** @var ElasticsearchClientInterface&MockInterface */
    private ElasticsearchClientInterface $mockEsClient;

    private array $fakeAggResponse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockEsClient = Mockery::mock(ElasticsearchClientInterface::class);

        $this->app->instance(
            ElasticsearchService::class,
            new ElasticsearchService($this->mockEsClient)
        );

        $this->fakeAggResponse = [
            'aggregations' => [
                'by_event_type' => [
                    'buckets' => [
                        ['key' => 'order.created', 'doc_count' => 42],
                        ['key' => 'order.paid',    'doc_count' => 35],
                        ['key' => 'order.shipped', 'doc_count' => 28],
                    ],
                ],
                'events_over_time' => [
                    'buckets' => [
                        ['key_as_string' => '2026-02-24', 'doc_count' => 12],
                        ['key_as_string' => '2026-02-25', 'doc_count' => 18],
                    ],
                ],
            ],
            'hits' => ['total' => ['value' => 0], 'hits' => []],
        ];
    }

    #[Test]
    public function unauthenticated_cannot_access_order_analytics(): void
    {
        $this->getJson('/api/v1/admin/analytics/orders')->assertStatus(401);
    }

    #[Test]
    public function dealer_cannot_access_order_analytics(): void
    {
        $this->apiAs($this->dealerUser(), 'GET', '/admin/analytics/orders')->assertStatus(403);
    }

    #[Test]
    public function warehouse_cannot_access_order_analytics(): void
    {
        $this->apiAs($this->warehouseUser(), 'GET', '/admin/analytics/orders')->assertStatus(403);
    }

    #[Test]
    public function admin_can_get_order_analytics(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn($this->fakeAggResponse);

        $response = $this->apiAs($admin, 'GET', '/admin/analytics/orders');

        $response->assertStatus(200)
                 ->assertJsonPath('data.period_days', 7)
                 ->assertJsonCount(3, 'data.by_event_type')
                 ->assertJsonCount(2, 'data.events_over_time')
                 ->assertJsonPath('data.by_event_type.0.key', 'order.created')
                 ->assertJsonPath('data.by_event_type.0.doc_count', 42);
    }

    #[Test]
    public function analytics_accepts_custom_days_parameter(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) {
                $gte = $params['body']['query']['range']['occurred_at']['gte'] ?? '';
                return str_contains((string)$gte, 'now-30d');
            }))
            ->andReturn($this->fakeAggResponse);

        $response = $this->apiAs($admin, 'GET', '/admin/analytics/orders?days=30');

        $response->assertStatus(200)
                 ->assertJsonPath('data.period_days', 30);
    }

    #[Test]
    public function analytics_response_has_correct_structure(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient->shouldReceive('search')->once()->andReturn($this->fakeAggResponse);

        $response = $this->apiAs($admin, 'GET', '/admin/analytics/orders');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data' => ['period_days', 'by_event_type', 'events_over_time'],
                     'meta' => ['correlation_id'],
                 ]);
    }

    #[Test]
    public function analytics_returns_empty_buckets_when_no_data(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn(['aggregations' => [], 'hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $response = $this->apiAs($admin, 'GET', '/admin/analytics/orders');

        $response->assertStatus(200)
                 ->assertJsonPath('data.by_event_type', [])
                 ->assertJsonPath('data.events_over_time', []);
    }

    #[Test]
    public function analytics_es_query_includes_aggregations(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) {
                $aggs = $params['body']['aggs'] ?? [];
                return isset($aggs['by_event_type']) && isset($aggs['events_over_time']);
            }))
            ->andReturn($this->fakeAggResponse);

        $this->apiAs($admin, 'GET', '/admin/analytics/orders')->assertStatus(200);
    }

    #[Test]
    public function analytics_returns_empty_gracefully_when_es_is_down(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('ES down'));

        $response = $this->apiAs($admin, 'GET', '/admin/analytics/orders');

        $response->assertStatus(200)
                 ->assertJsonPath('data.by_event_type', [])
                 ->assertJsonPath('data.events_over_time', []);
    }
}
