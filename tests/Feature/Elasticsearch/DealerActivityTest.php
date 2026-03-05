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
 * DealerActivityTest — S2.6
 *
 * GET /api/v1/dealer/activity endpoint'ini test eder.
 */
class DealerActivityTest extends TestCase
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
    public function unauthenticated_cannot_access_dealer_activity(): void
    {
        $this->getJson('/api/v1/dealer/activity')->assertStatus(401);
    }

    #[Test]
    public function admin_cannot_access_dealer_activity_route(): void
    {
        $admin = $this->adminUser();

        $this->apiAs($admin, 'GET', '/dealer/activity')->assertStatus(403);
    }

    #[Test]
    public function dealer_can_see_their_own_activity(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => [
                    'total' => ['value' => 3, 'relation' => 'eq'],
                    'hits'  => [
                        ['_id' => 'a1', '_source' => ['event_type' => 'order.created', 'actor_id' => $dealer->id]],
                        ['_id' => 'a2', '_source' => ['event_type' => 'order.paid',    'actor_id' => $dealer->id]],
                        ['_id' => 'a3', '_source' => ['event_type' => 'order.created', 'actor_id' => $dealer->id]],
                    ],
                ],
            ]);

        $response = $this->apiAs($dealer, 'GET', '/dealer/activity');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 3)
                 ->assertJsonCount(3, 'data.activities')
                 ->assertJsonPath('data.page', 1)
                 ->assertJsonPath('data.per_page', 20);
    }

    #[Test]
    public function dealer_activity_is_empty_when_no_events(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ]);

        $response = $this->apiAs($dealer, 'GET', '/dealer/activity');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0)
                 ->assertJsonCount(0, 'data.activities');
    }

    #[Test]
    public function dealer_activity_supports_pagination(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(fn($p) =>
                ($p['body']['size'] ?? null) === 5 &&
                ($p['body']['from'] ?? null) === 5
            ))
            ->andReturn([
                'hits' => ['total' => ['value' => 10], 'hits' => []],
            ]);

        $response = $this->apiAs($dealer, 'GET', '/dealer/activity?page=2&per_page=5');

        $response->assertStatus(200)
                 ->assertJsonPath('data.page', 2)
                 ->assertJsonPath('data.per_page', 5);
    }

    #[Test]
    public function dealer_activity_response_has_correct_structure(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $response = $this->apiAs($dealer, 'GET', '/dealer/activity');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data' => ['total', 'page', 'per_page', 'activities'],
                     'meta' => ['correlation_id'],
                 ]);
    }

    #[Test]
    public function dealer_activity_es_query_filters_by_actor_id(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) use ($dealer) {
                $must = $params['body']['query']['bool']['must'] ?? [];
                foreach ($must as $clause) {
                    if (($clause['term']['actor_id'] ?? null) === $dealer->id) {
                        return true;
                    }
                }
                return false;
            }))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->apiAs($dealer, 'GET', '/dealer/activity')->assertStatus(200);
    }

    #[Test]
    public function dealer_activity_returns_empty_when_es_is_down(): void
    {
        $dealer = $this->dealerUser();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('Connection refused'));

        $response = $this->apiAs($dealer, 'GET', '/dealer/activity');

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0)
                 ->assertJsonCount(0, 'data.activities');
    }
}
