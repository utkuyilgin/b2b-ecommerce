<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exchange\AMQPExchangeType;
use Illuminate\Support\Facades\Log;

/**
 * RabbitMQServiceProvider
 *
 * Exchange ve Queue topologisini tanımlar.
 * Uygulama ilk ayağa kalktığında (artisan queue:work dahil)
 * bu provider exchange + queue'ları idempotent olarak oluşturur.
 *
 * Topology:
 * ─────────────────────────────────────────────────────────
 *  Exchange: b2b.events (topic)
 *    invoice.queue      → invoice.queue     (order.created job'ları)
 *    notification.queue → notification.queue (order.created job'ları)
 *    fulfillment.queue  → fulfillment.queue  (order.paid job'ları)
 *    refund.queue       → refund.queue       (order.cancelled job'ları)
 *    audit.queue        → audit.queue        (tüm order.* job'ları)
 *
 *  Routing key = queue adının kendisi ('%s' format).
 *  Paket dispatch()->onQueue('X') ile X'i hem queue adı hem routing key kullanır.
 *
 *  Exchange: b2b.failed (direct) — Dead Letter Exchange
 *    failed             → failed.queue
 */
class RabbitMQServiceProvider extends ServiceProvider
{
    /**
     * Ana exchange adı
     */
    const EXCHANGE = 'b2b.events';

    /**
     * DLQ exchange adı
     */
    const EXCHANGE_FAILED = 'b2b.failed';

    /**
     * Queue → routing key haritası
     *
     * Paket exchange_routing_key='%s' ile queue adını routing key olarak kullanır.
     * Binding'ler de aynı queue adı üzerinden kurulur.
     * Böylece dispatch()->onQueue('invoice.queue') → routing key='invoice.queue' → binding eşleşir.
     *
     * Semantic routing key'ler (order.created vb.) ayrıca ROUTING_KEYS sabitinde tutulur;
     * Sprint 2'de doğrudan AMQP publish senaryolarında kullanılacak.
     */
    const QUEUES = [
        'invoice.queue'      => 'invoice.queue',
        'notification.queue' => 'notification.queue',
        'fulfillment.queue'  => 'fulfillment.queue',
        'refund.queue'       => 'refund.queue',
        'audit.queue'        => 'audit.queue',
    ];

    /**
     * Semantik routing key'ler (dokümantasyon + Sprint 2 AMQP publish için)
     *
     * Hangi event hangi queue'ya → hangi routing key ile ilişkili:
     *   order.created  → invoice.queue, notification.queue
     *   order.paid     → fulfillment.queue
     *   order.cancelled→ refund.queue
     *   order.*        → audit.queue  (tüm order event'leri)
     */
    const ROUTING_KEYS = [
        'invoice.queue'      => 'order.created',
        'notification.queue' => 'order.created',
        'fulfillment.queue'  => 'order.paid',
        'refund.queue'       => 'order.cancelled',
        'audit.queue'        => 'order.*',
    ];

    public function boot(): void
    {
        // Sadece queue worker veya özel artisan komutlarında topology kur
        // HTTP request'lerde bağlantı açmıyoruz (performans)
        if ($this->app->runningInConsole() && $this->shouldSetupTopology()) {
            $this->setupTopology();
        }
    }

    /**
     * Topology kurulumu gerekli mi?
     * rabbitmq bağlantısı konfigüre edilmişse evet.
     */
    private function shouldSetupTopology(): bool
    {
        return config('queue.default') === 'rabbitmq'
            || config('queue.connections.rabbitmq.driver') === 'rabbitmq';
    }

    /**
     * Exchange ve Queue'ları idempotent olarak oluştur.
     * "declare" metotları zaten varsa dokunmaz, yoksa oluşturur.
     */
    private function setupTopology(): void
    {
        try {
            $config = config('queue.connections.rabbitmq.hosts.0');

            $connection = new AMQPStreamConnection(
                host:     $config['host'],
                port:     $config['port'],
                user:     $config['user'],
                password: $config['password'],
                vhost:    $config['vhost'],
            );

            $channel = $connection->channel();

            // ── Ana Exchange ───────────────────────────────────────────────
            // topic: routing key pattern eşleşmesi (order.* wildcard destekli)
            $channel->exchange_declare(
                exchange:    self::EXCHANGE,
                type:        AMQPExchangeType::TOPIC,
                passive:     false,
                durable:     true,   // broker restart'ta kaybolmaz
                auto_delete: false,
            );

            // ── DLQ Exchange ───────────────────────────────────────────────
            $channel->exchange_declare(
                exchange:    self::EXCHANGE_FAILED,
                type:        AMQPExchangeType::DIRECT,
                passive:     false,
                durable:     true,
                auto_delete: false,
            );

            // ── Failed Queue ───────────────────────────────────────────────
            $channel->queue_declare(
                queue:       'failed.queue',
                passive:     false,
                durable:     true,
                exclusive:   false,
                auto_delete: false,
            );
            $channel->queue_bind('failed.queue', self::EXCHANGE_FAILED, 'failed');

            // ── İş Queue'ları ──────────────────────────────────────────────
            foreach (self::QUEUES as $queueName => $routingKey) {
                $channel->queue_declare(
                    queue:       $queueName,
                    passive:     false,
                    durable:     true,
                    exclusive:   false,
                    auto_delete: false,
                    arguments: [
                        // Başarısız mesajlar DLQ'ya gönderilir
                        'x-dead-letter-exchange'    => ['S', self::EXCHANGE_FAILED],
                        'x-dead-letter-routing-key' => ['S', 'failed'],
                        // Mesaj TTL: 24 saat (86400000 ms)
                        'x-message-ttl'             => ['I', 86400000],
                    ],
                );

                $channel->queue_bind($queueName, self::EXCHANGE, $routingKey);

                Log::debug('rabbitmq.topology.queue_bound', [
                    'queue'       => $queueName,
                    'exchange'    => self::EXCHANGE,
                    'routing_key' => $routingKey,
                ]);
            }

            $channel->close();
            $connection->close();

            Log::info('rabbitmq.topology.setup_complete', [
                'exchange' => self::EXCHANGE,
                'queues'   => array_keys(self::QUEUES),
            ]);

        } catch (\Throwable $e) {
            // RabbitMQ bağlantı hatası uygulama başlamasını engellememeli
            // Fallback: database driver devreye girecek
            Log::warning('rabbitmq.topology.setup_failed', [
                'error'   => $e->getMessage(),
                'fallback' => 'database queue driver',
            ]);
        }
    }
}
