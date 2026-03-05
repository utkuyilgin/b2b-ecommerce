<?php

namespace Tests\Feature\Elasticsearch;

use App\Domain\Order\Models\Order;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientInterface;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AuditTrailTest — S2.5
 *
 * GET /api/v1/orders/{id}/audit-trail endpoint'ini test eder.
 * ES çağrıları mock'lanır — gerçek ES bağlantısı gerekmez.
 */
class AuditTrailTest extends TestCase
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

    // ── Yetkilendirme ─────────────────────────────────────────────────────────

    #[Test]
    public function unauthenticated_cannot_access_audit_trail(): void
    {
        $this->getJson('/api/v1/orders/1/audit-trail')->assertStatus(401);
    }

    #[Test]
    public function dealer_cannot_access_audit_trail(): void
    {
        $dealer = $this->dealerUser();
        $order  = Order::factory()->create();

        $this->apiAs($dealer, 'GET', "/orders/{$order->id}/audit-trail")->assertStatus(403);
    }

    #[Test]
    public function warehouse_user_cannot_access_audit_trail(): void
    {
        $user  = $this->warehouseUser();
        $order = Order::factory()->create();

        $this->apiAs($user, 'GET', "/orders/{$order->id}/audit-trail")->assertStatus(403);
    }

    // ── Başarılı senaryolar ───────────────────────────────────────────────────

    #[Test]
    public function admin_can_get_audit_trail_for_existing_order(): void
    {
        $admin = $this->adminUser();
        $order = Order::factory()->create();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => [
                    'total' => ['value' => 2, 'relation' => 'eq'],
                    'hits'  => [
                        [
                            '_id'     => 'evt-1',
                            '_source' => [
                                'event_type'  => 'order.created',
                                'entity_id'   => $order->id,
                                'entity_type' => 'order',
                                'occurred_at' => '2026-03-01T10:00:00+00:00',
                            ],
                        ],
                        [
                            '_id'     => 'evt-2',
                            '_source' => [
                                'event_type'  => 'order.paid',
                                'entity_id'   => $order->id,
                                'entity_type' => 'order',
                                'occurred_at' => '2026-03-01T10:05:00+00:00',
                            ],
                        ],
                    ],
                ],
            ]);

        $response = $this->apiAs($admin, 'GET', "/orders/{$order->id}/audit-trail");

        $response->assertStatus(200)
                 ->assertJsonPath('data.order_id', $order->id)
                 ->assertJsonPath('data.total', 2)
                 ->assertJsonCount(2, 'data.events')
                 ->assertJsonPath('data.events.0.event_type', 'order.created')
                 ->assertJsonPath('data.events.1.event_type', 'order.paid');
    }

    #[Test]
    public function audit_trail_returns_empty_events_when_no_history(): void
    {
        $admin = $this->adminUser();
        $order = Order::factory()->create();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ]);

        $response = $this->apiAs($admin, 'GET', "/orders/{$order->id}/audit-trail");

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0)
                 ->assertJsonCount(0, 'data.events');
    }

    #[Test]
    public function audit_trail_returns_404_for_nonexistent_order(): void
    {
        $admin = $this->adminUser();

        $this->mockEsClient->shouldNotReceive('search');

        $this->apiAs($admin, 'GET', '/orders/99999/audit-trail')->assertStatus(404);
    }

    #[Test]
    public function audit_trail_response_has_correct_structure(): void
    {
        $admin = $this->adminUser();
        $order = Order::factory()->create();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andReturn([
                'hits' => ['total' => ['value' => 0], 'hits' => []],
            ]);

        $response = $this->apiAs($admin, 'GET', "/orders/{$order->id}/audit-trail");

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data' => ['order_id', 'order_number', 'total', 'events'],
                     'meta' => ['correlation_id'],
                 ]);
    }

    #[Test]
    public function audit_trail_es_query_filters_by_order_id(): void
    {
        $admin = $this->adminUser();
        $order = Order::factory()->create();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->with(Mockery::on(function ($params) use ($order) {
                $must = $params['body']['query']['bool']['must'] ?? [];
                foreach ($must as $clause) {
                    if (($clause['term']['entity_id'] ?? null) === $order->id) {
                        return true;
                    }
                }
                return false;
            }))
            ->andReturn(['hits' => ['total' => ['value' => 0], 'hits' => []]]);

        $this->apiAs($admin, 'GET', "/orders/{$order->id}/audit-trail")->assertStatus(200);
    }

    // ── Graceful degradation ──────────────────────────────────────────────────

    #[Test]
    public function audit_trail_returns_empty_gracefully_when_es_is_down(): void
    {
        $admin = $this->adminUser();
        $order = Order::factory()->create();

        $this->mockEsClient
            ->shouldReceive('search')
            ->once()
            ->andThrow(new \RuntimeException('ES unreachable'));

        $response = $this->apiAs($admin, 'GET', "/orders/{$order->id}/audit-trail");

        $response->assertStatus(200)
                 ->assertJsonPath('data.total', 0);
    }
}
