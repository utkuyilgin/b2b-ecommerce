<?php

namespace App\Infrastructure\Services\Elasticsearch;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use Elastic\Elasticsearch\Exception\ClientResponseException;

/**
 * ElasticsearchClientAdapter
 *
 * ElasticsearchClientInterface implementasyonu.
 * Gerçek Elastic\Elasticsearch\Client (final sınıf) üzerindeki çağrıları sarar.
 * ServiceProvider üretim ortamında bu sınıfı bağlar.
 */
class ElasticsearchClientAdapter implements ElasticsearchClientInterface
{
    private readonly Client $client;

    public function __construct()
    {
        $this->client = ClientBuilder::create()
            ->setHosts([config('elasticsearch.host', 'http://localhost:9200')])
            ->setHttpClientOptions([
                'timeout'         => config('elasticsearch.timeout', 5),
                'connect_timeout' => config('elasticsearch.connect_timeout', 2),
            ])
            ->build();
    }

    public function index(array $params): array
    {
        return $this->client->index($params)->asArray();
    }

    public function bulk(array $params): array
    {
        return $this->client->bulk($params)->asArray();
    }

    public function search(array $params): array
    {
        return $this->client->search($params)->asArray();
    }

    public function indexExists(array $params): bool
    {
        try {
            $response = $this->client->indices()->exists($params);
            return $response->getStatusCode() === 200;
        } catch (ClientResponseException $e) {
            if ($e->getCode() === 404) {
                return false;
            }
            throw $e;
        }
    }

    public function createIndex(array $params): array
    {
        return $this->client->indices()->create($params)->asArray();
    }

    public function ping(): bool
    {
        try {
            return $this->client->ping()->getStatusCode() === 200;
        } catch (\Throwable) {
            return false;
        }
    }
}
