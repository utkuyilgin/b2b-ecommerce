<?php

namespace App\Infrastructure\Services\Elasticsearch;

/**
 * ElasticsearchClientInterface
 *
 * Elastic\Elasticsearch\Client'ı soyutlar.
 * final sınıfın mock edilebilmesi için DI boundary görevi görür.
 *
 * Üretim: ElasticsearchClientAdapter (gerçek Client'ı sarar)
 * Test:   Mockery::mock(ElasticsearchClientInterface::class)
 */
interface ElasticsearchClientInterface
{
    /**
     * Tek döküman yaz / güncelle.
     *
     * @param  array{index: string, body: array, id?: string} $params
     * @return array  Raw ES yanıtı (asArray)
     */
    public function index(array $params): array;

    /**
     * Toplu yazma.
     *
     * @param  array{body: array} $params
     * @return array
     */
    public function bulk(array $params): array;

    /**
     * DSL ile arama yap.
     *
     * @param  array{index: string, body: array} $params
     * @return array  ['hits' => [...], 'aggregations' => [...]]
     */
    public function search(array $params): array;

    /**
     * İndeks var mı?
     *
     * @param  array{index: string} $params
     * @return bool
     */
    public function indexExists(array $params): bool;

    /**
     * İndeks oluştur.
     *
     * @param  array{index: string, body?: array} $params
     * @return array
     */
    public function createIndex(array $params): array;

    /**
     * Cluster health / reachability check.
     *
     * @return bool  true → ES erişilebilir
     */
    public function ping(): bool;
}
