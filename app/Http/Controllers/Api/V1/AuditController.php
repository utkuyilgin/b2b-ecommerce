<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Order\Models\Order;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AuditController
 *
 * Sprint 2 — Elasticsearch okuma endpoint'leri.
 *
 * GET /orders/{id}/audit-trail  → sipariş geçmişi (admin)
 * GET /dealer/activity          → kendi aktivitesi (dealer)
 * GET /admin/analytics/orders   → sipariş istatistikleri (admin)
 * GET /admin/logs/errors        → son hata logları (admin)
 */
class AuditController extends BaseApiController
{
    public function __construct(
        private readonly ElasticsearchService $es,
    ) {}

    // ── S2.5: GET /orders/{id}/audit-trail ───────────────────────────────────

    /**
     * Sipariş audit trail — ES'ten chronological sıralı event listesi.
     * Rol: admin / super_admin
     */
    public function orderAuditTrail(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);

        $result = $this->es->search(
            index: 'b2b-audit-*',
            query: [
                'query' => [
                    'bool' => [
                        'must' => [
                            ['term'  => ['entity_type' => 'order']],
                            ['term'  => ['entity_id'   => $order->id]],
                        ],
                    ],
                ],
                'sort' => [['occurred_at' => ['order' => 'asc']]],
            ],
            size: 100,
        );

        return $this->success([
            'order_id'    => $order->id,
            'order_number'=> $order->order_number,
            'total'       => $result['total'],
            'events'      => $result['hits'],
        ]);
    }

    // ── S2.6: GET /dealer/activity ───────────────────────────────────────────

    /**
     * Dealer kendi aktivite geçmişi — son 30 günün event'leri.
     * Rol: dealer
     */
    public function dealerActivity(Request $request): JsonResponse
    {
        $actorId = $request->user()->id;
        $from    = $request->integer('page', 1);
        $size    = $request->integer('per_page', 20);

        $result = $this->es->search(
            index: 'b2b-audit-*',
            query: [
                'query' => [
                    'bool' => [
                        'must'   => [
                            ['term'  => ['actor_id' => $actorId]],
                        ],
                        'filter' => [
                            ['range' => ['occurred_at' => ['gte' => 'now-30d/d']]],
                        ],
                    ],
                ],
                'sort' => [['occurred_at' => ['order' => 'desc']]],
            ],
            size: $size,
            from: ($from - 1) * $size,
        );

        return $this->success([
            'total'      => $result['total'],
            'page'       => $from,
            'per_page'   => $size,
            'activities' => $result['hits'],
        ]);
    }

    // ── S2.7: GET /admin/analytics/orders ────────────────────────────────────

    /**
     * Sipariş analitikleri — event_type bazında aggregation.
     * Rol: admin / super_admin
     */
    public function orderAnalytics(Request $request): JsonResponse
    {
        $days = $request->integer('days', 7);

        // Event type dağılımı
        $eventAggs = $this->es->aggregate(
            index: 'b2b-audit-*',
            aggs: [
                'by_event_type' => [
                    'terms' => ['field' => 'event_type', 'size' => 20],
                ],
                'events_over_time' => [
                    'date_histogram' => [
                        'field'             => 'occurred_at',
                        'calendar_interval' => 'day',
                        'format'            => 'yyyy-MM-dd',
                    ],
                ],
            ],
            query: [
                'range' => ['occurred_at' => ['gte' => "now-{$days}d/d"]],
            ],
        );

        return $this->success([
            'period_days'       => $days,
            'by_event_type'     => $eventAggs['by_event_type']['buckets']     ?? [],
            'events_over_time'  => $eventAggs['events_over_time']['buckets']  ?? [],
        ]);
    }

    // ── S2.8: GET /admin/logs/errors ─────────────────────────────────────────

    /**
     * Son hata logları — Filebeat tarafından yazılan laravel-logs-* indeksinden.
     * Rol: admin / super_admin
     */
    public function errorLogs(Request $request): JsonResponse
    {
        $size           = $request->integer('per_page', 20);
        $from           = ($request->integer('page', 1) - 1) * $size;
        $correlationId  = $request->string('correlation_id')->toString();

        $must = [
            ['terms' => ['level' => ['error', 'critical', 'alert', 'emergency']]],
        ];

        if ($correlationId !== '') {
            $must[] = ['term' => ['correlation_id' => $correlationId]];
        }

        $result = $this->es->search(
            index: 'laravel-logs-*',
            query: [
                'query' => ['bool' => ['must' => $must]],
                'sort'  => [['@timestamp' => ['order' => 'desc']]],
            ],
            size: $size,
            from: $from,
        );

        return $this->success([
            'total'  => $result['total'],
            'page'   => $request->integer('page', 1),
            'errors' => $result['hits'],
        ]);
    }
}
