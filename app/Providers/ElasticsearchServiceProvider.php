<?php

namespace App\Providers;

use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientAdapter;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchClientInterface;
use App\Infrastructure\Services\Elasticsearch\ElasticsearchService;
use Illuminate\Support\ServiceProvider;

class ElasticsearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Üretimde: ElasticsearchClientInterface → ElasticsearchClientAdapter
        $this->app->singleton(
            ElasticsearchClientInterface::class,
            fn() => new ElasticsearchClientAdapter()
        );

        // ElasticsearchService interface ile resolve edilir
        $this->app->singleton(
            ElasticsearchService::class,
            fn($app) => new ElasticsearchService($app->make(ElasticsearchClientInterface::class))
        );
    }
}
