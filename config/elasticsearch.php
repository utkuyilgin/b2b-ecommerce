<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Elasticsearch Bağlantı Ayarları
    |--------------------------------------------------------------------------
    |
    | Host: docker network içinde obs_elasticsearch:9200
    |       local geliştirme: http://localhost:9200
    |
    */

    'host' => env('ELASTICSEARCH_HOST', 'http://localhost:9200'),

    /*
    |--------------------------------------------------------------------------
    | İndeks Prefix
    |--------------------------------------------------------------------------
    | Tüm uygulama indeksleri bu prefix ile başlar.
    | Örn: b2b-audit-2026.03.03
    */

    'index_prefix' => env('ELASTICSEARCH_INDEX_PREFIX', 'b2b'),

    /*
    |--------------------------------------------------------------------------
    | İndeks Mapping'leri
    |--------------------------------------------------------------------------
    */

    'indices' => [

        // Sipariş durum değişikliği, kullanıcı aksiyon logları
        'audit' => [
            'pattern'  => 'b2b-audit-*',
            'alias'    => 'b2b-audit',
            'mappings' => [
                'properties' => [
                    '@timestamp'     => ['type' => 'date'],
                    'event_type'     => ['type' => 'keyword'],
                    'entity_type'    => ['type' => 'keyword'],
                    'entity_id'      => ['type' => 'integer'],
                    'actor_id'       => ['type' => 'integer'],
                    'actor_role'     => ['type' => 'keyword'],
                    'occurred_at'    => ['type' => 'date'],
                    'correlation_id' => ['type' => 'keyword'],
                    'payload'        => ['type' => 'object', 'dynamic' => true],
                ],
            ],
        ],

        // Filebeat tarafından yazılan Laravel uygulama logları (sadece okuma)
        'logs' => [
            'pattern' => 'laravel-logs-*',
            'alias'   => 'laravel-logs',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit Breaker Ayarları
    |--------------------------------------------------------------------------
    | ES erişilemez olduğunda uygulamanın çökmesini önler.
    */

    'circuit_breaker' => [
        'enabled'          => true,
        'failure_threshold' => 3,      // Kaç başarısız denemeden sonra açılır
        'timeout'          => 300,     // Saniye — circuit breaker açık kalma süresi
    ],

    /*
    |--------------------------------------------------------------------------
    | Bağlantı Zaman Aşımı
    |--------------------------------------------------------------------------
    */

    'connect_timeout' => (int) env('ELASTICSEARCH_CONNECT_TIMEOUT', 2),
    'timeout'         => (int) env('ELASTICSEARCH_TIMEOUT', 5),

];
