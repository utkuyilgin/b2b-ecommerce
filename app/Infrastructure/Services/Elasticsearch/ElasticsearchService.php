<?php

namespace App\Infrastructure\Services\Elasticsearch;

use Elastic\Elasticsearch\Exception\ClientResponseException;
use Illuminate\Support\Facades\Log;

/**
 * ElasticsearchService
 *
 * ES'e yazma ve okuma işlemlerini soyutlar.
 * Circuit breaker ile ES down olduğunda uygulamayı korur.
 *
 * DI notu: ElasticsearchClientInterface inject edilir.
 *   Üretim → ElasticsearchClientAdapter (gerçek ES Client)
 *   Test    → Mockery mock (interface mock — final sınıf sorunu yok)
 */
class ElasticsearchService
{
    private bool $available    = true;
    private int  $failureCount = 0;
    private ?int $openedAt     = null;

    public function __construct(
        private readonly ElasticsearchClientInterface $client,
    ) {}

    // ── Yazma ─────────────────────────────────────────────────────────────────

    /**
     * Tek döküman index'le.
     *
     * @param  string      $index  Hedef indeks adı (tam ad)
     * @param  array       $body   İndekslenecek veri
     * @param  string|null $id     Belge ID (null → ES otomatik üretir)
     */
    public function index(string $index, array $body, ?string $id = null): bool
    {
        if (! $this->isAvailable()) {
            Log::warning('elasticsearch.circuit_open', ['index' => $index]);
            return false;
        }

        try {
            $params = ['index' => $index, 'body' => $body];
            if ($id !== null) {
                $params['id'] = $id;
            }

            $this->client->index($params);
            $this->recordSuccess();
            return true;

        } catch (\Throwable $e) {
            $this->recordFailure($e, ['index' => $index]);
            return false;
        }
    }

    /**
     * Toplu döküman yaz (bulk indexing).
     *
     * @param  string  $index  Hedef indeks
     * @param  array[] $docs   Döküman listesi
     */
    public function bulkIndex(string $index, array $docs): bool
    {
        if (! $this->isAvailable() || empty($docs)) {
            return false;
        }

        try {
            $body = [];
            foreach ($docs as $doc) {
                $body[] = ['index' => ['_index' => $index]];
                $body[] = $doc;
            }

            $result = $this->client->bulk(['body' => $body]);
            $this->recordSuccess();

            if ($result['errors'] ?? false) {
                Log::warning('elasticsearch.bulk_partial_error', [
                    'index' => $index,
                    'count' => count($docs),
                ]);
            }

            return true;

        } catch (\Throwable $e) {
            $this->recordFailure($e, ['index' => $index, 'count' => count($docs)]);
            return false;
        }
    }

    // ── Okuma ─────────────────────────────────────────────────────────────────

    /**
     * ES'te arama yap.
     *
     * @param  string $index  İndeks adı veya pattern (örn: b2b-audit-*)
     * @param  array  $query  ES query DSL
     * @param  int    $size   Maksimum sonuç sayısı
     * @param  int    $from   Sayfalama offset
     * @return array{hits: array, total: int}
     */
    public function search(
        string $index,
        array  $query,
        int    $size = 20,
        int    $from = 0,
    ): array {
        if (! $this->isAvailable()) {
            Log::warning('elasticsearch.circuit_open', ['index' => $index]);
            return ['hits' => [], 'total' => 0];
        }

        try {
            $raw = $this->client->search([
                'index' => $index,
                'body'  => array_merge($query, ['size' => $size, 'from' => $from]),
            ]);

            $this->recordSuccess();

            return [
                'hits'  => array_map(
                    fn($hit) => array_merge(['_id' => $hit['_id']], $hit['_source']),
                    $raw['hits']['hits'] ?? []
                ),
                'total' => $raw['hits']['total']['value'] ?? 0,
            ];

        } catch (ClientResponseException $e) {
            if ($e->getCode() === 404) {
                return ['hits' => [], 'total' => 0];
            }
            $this->recordFailure($e, ['index' => $index]);
            return ['hits' => [], 'total' => 0];

        } catch (\Throwable $e) {
            $this->recordFailure($e, ['index' => $index]);
            return ['hits' => [], 'total' => 0];
        }
    }

    /**
     * ES aggregation çalıştır.
     *
     * @param  string $index  İndeks pattern
     * @param  array  $aggs   Aggregation DSL
     * @param  array  $query  Opsiyonel filtre query
     * @return array  Aggregation sonuçları
     */
    public function aggregate(string $index, array $aggs, array $query = []): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        try {
            $body = ['size' => 0, 'aggs' => $aggs];
            if (! empty($query)) {
                $body['query'] = $query;
            }

            $raw = $this->client->search(['index' => $index, 'body' => $body]);
            $this->recordSuccess();

            return $raw['aggregations'] ?? [];

        } catch (\Throwable $e) {
            $this->recordFailure($e, ['index' => $index]);
            return [];
        }
    }

    // ── İndeks Yönetimi ───────────────────────────────────────────────────────

    /**
     * İndeksi oluştur (yoksa). Varsa dokunma.
     */
    public function ensureIndex(string $index, array $mappings = []): bool
    {
        try {
            if ($this->client->indexExists(['index' => $index])) {
                return true;
            }
        } catch (\Throwable) {
            // 404 → yok, oluştur
        }

        try {
            $params = ['index' => $index];
            if (! empty($mappings)) {
                $params['body'] = $mappings;
            }
            $this->client->createIndex($params);
            return true;
        } catch (\Throwable $e) {
            Log::error('elasticsearch.index_create_failed', [
                'index' => $index,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    // ── Sağlık Kontrolü ───────────────────────────────────────────────────────

    public function isAvailable(): bool
    {
        if (! config('elasticsearch.circuit_breaker.enabled', true)) {
            return true;
        }

        if (! $this->available && $this->openedAt !== null) {
            $timeout = config('elasticsearch.circuit_breaker.timeout', 300);
            if (time() - $this->openedAt >= $timeout) {
                $this->available    = true;
                $this->failureCount = 0;
                $this->openedAt     = null;
            }
        }

        return $this->available;
    }

    public function ping(): bool
    {
        return $this->client->ping();
    }

    // ── Circuit Breaker ───────────────────────────────────────────────────────

    private function recordSuccess(): void
    {
        $this->failureCount = 0;
        $this->available    = true;
        $this->openedAt     = null;
    }

    private function recordFailure(\Throwable $e, array $context = []): void
    {
        $this->failureCount++;
        $threshold = config('elasticsearch.circuit_breaker.failure_threshold', 3);

        Log::warning('elasticsearch.request_failed', array_merge($context, [
            'error'         => $e->getMessage(),
            'failure_count' => $this->failureCount,
            'circuit'       => $this->failureCount >= $threshold ? 'opening' : 'closed',
        ]));

        if ($this->failureCount >= $threshold) {
            $this->available = false;
            $this->openedAt  = time();

            Log::error('elasticsearch.circuit_opened', [
                'failure_count' => $this->failureCount,
                'retry_after'   => config('elasticsearch.circuit_breaker.timeout', 300) . 's',
            ]);
        }
    }
}
