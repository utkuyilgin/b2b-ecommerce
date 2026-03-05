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
 * ErrorLogApiTest — S2.8
 *
 * GET /api/v1/admin/logs/errors endpoint'ini test eder.
 */
class ErrorLogApiTest extends TestCase
{
    use RefreshDatabase;

    /** @var ElasticsearchClientInterface&MockInterface */
    private ElasticsearchClientInterface $mockEsClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockEsClient = Mockery::mock(ElasticsearchClientInterface::class);

        $this->app->instance(
            ElasticsearchService::class,
            new ElasticsearchService($this->mockEsClient)
        );
    }

    #[Test]
    public function unauthenticated_cannot_access_error_logs(): void
    {
        $this->getJson('/api/v1/admin/logs/errors')->assertStatus(401);
    }

    #[Test]
    public function dealer_cannot_access_error_logs(): void
    {
        $this->apiAs($this->dealerUser(), 'GET', '/admin/logs/errors')->assertStatus(403);
    }

    #[Test]
    public function warehouse_cannot_access_error_logs(): void
    {
        $this->apiAs($this->warehouseUser(), 'GET', '/admin/logs/errors')->assertStatus(403);
    }

    #[Test]
    public function admin_can_get_error_logs(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => [
                    'total' => ['value' => 2, 'relation' => 'eq'],
                    'hits'  => [
                        [
                            '_id'     => 'log-1',
                            '_source' => ['level' => 'error',    'message' => 'Order payment failed',  '@timestamp' => '2026-03-03T09:00:00Z'],
                        ],
                        [
                            '_id'     => 'log-2',
                            '_source' => ['level' => 'critical', 'message' => 'Database connection lost', '@timestamp' => '2026-03-03T08:55:00Z'],
                        ],
                    ],
                ],
            ]);

        $response = $this->apiAs($admin, 'GET', '/admin/logs/errors');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 2)
                 ->assertJsonCount(2, 'data.errors')
                 ->assertJsonPath('data.errors.0.level', 'error')
                 ->assertJsonPath('data.errors.1.level', 'critical');
    }

    #[Test]
    public function error_logs_are_empty_when_no_errors(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $response = $this->apiAs($admin, 'GET', '/admin/logs/errors');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0)
                 ->assertJsonCount(0, 'data.errors');
    }

    #[Test]
    public function error_logs_support_pagination(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(fn($p) =>
                ($p['body']['size'] ?? null) === 10 &&
                ($p['body']['from'] ?? null) === 10
            ))
            ->andReturn(['hits' => ['total' => ['value' => 50], 'hits' => []]]);

        $response = $this->apiAs($admin, 'GET', '/admin/logs/errors?page=2&per_page=10');

        $response->assertStatus(200)
                 ->assertJsonPath('data.page', 2);
    }

    #[Test]
    public function error_logs_response_has_correct_structure(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $response = $this->apiAs($admin, 'GET', '/admin/logs/errors');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data' => ['total', 'page', 'errors'],
                     'meta' => ['correlation_id'],
                 ]);
    }

    #[Test]
    public function error_logs_query_filters_by_error_levels(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) {
                $must = $params['body']['query']['bool']['must'] ?? [];
                foreach ($must as $clause) {
                    $levels = $clause['terms']['level'] ?? null;
                    if ($levels !== null) {
                        return in_array('error', $levels) && in_array('critical', $levels);
                    }
                }
                return false;
            }))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->apiAs($admin, 'GET', '/admin/logs/errors')->assertStatus(200);
    }

    #[Test]
    public function error_logs_can_filter_by_correlation_id(): void
    {
        $admin  = $this->adminUser();
        $corrId = 'test-correlation-123';

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) use ($corrId) {
                $must = $params['body']['query']['bool']['must'] ?? [];
                foreach ($must as $clause) {
                    if (($clause['term']['correlation_id'] ?? null) === $corrId) {
                        return true;
                    }
                }
                return false;
            }))
            ->andReturn(['hits' => ['total' => ['value' => 1], 'hits' => [
                ['_id' => 'log-x', '_source' => ['level' => 'error', 'correlation_id' => $corrId]],
            ]]]);

        $response = $this->apiAs($admin, 'GET', "/admin/logs/errors?correlation_id={$corrId}");

        $response->assertStatus(200)->assertJsonPath('data.total', 1);
    }

    #[Test]
    public function error_logs_query_targets_laravel_logs_index(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(fn($p) => str_starts_with($p['index'], 'laravel-logs')))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->apiAs($admin, 'GET', '/admin/logs/errors')->assertStatus(200);
    }

    #[Test]
    public function error_logs_returns_empty_gracefully_when_es_is_down(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('ES timeout'));

        $response = $this->apiAs($admin, 'GET', '/admin/logs/errors');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0)
                 ->assertJsonCount(0, 'data.errors');
    }
}
