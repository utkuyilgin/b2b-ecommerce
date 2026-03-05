<?php

namespace Tests\Unit\Queue;

use App\Providers\RabbitMQServiceProvider;
use PHPUnit\Framework\TestCase;

/**
 * RabbitMQConnectionTest
 *
 * RabbitMQServiceProvider konfigürasyon mantığını doğrular.
 * Gerçek AMQP bağlantısı açılmaz — pure unit test.
 *
 * Routing Stratejisi:
 *   QUEUES sabiti: queue_adı → queue_adı (routing key = queue adının kendisi)
 *   exchange_routing_key='%s' config ile paket queue adını routing key yapar.
 *   ROUTING_KEYS sabiti: queue_adı → semantik routing key (dokümantasyon + Sprint 2 için)
 */
class RabbitMQConnectionTest extends TestCase
{
    public function test_provider_defines_correct_main_exchange(): void
    {
        $this->assertSame('b2b.events', RabbitMQServiceProvider::EXCHANGE);
    }

    public function test_provider_defines_correct_dlq_exchange(): void
    {
        $this->assertSame('b2b.failed', RabbitMQServiceProvider::EXCHANGE_FAILED);
    }

    public function test_provider_defines_all_five_queues(): void
    {
        $queues = array_keys(RabbitMQServiceProvider::QUEUES);

        $this->assertCount(5, $queues);
        $this->assertContains('invoice.queue',      $queues);
        $this->assertContains('notification.queue', $queues);
        $this->assertContains('fulfillment.queue',  $queues);
        $this->assertContains('refund.queue',       $queues);
        $this->assertContains('audit.queue',        $queues);
    }

    /**
     * QUEUES sabitinde her queue kendi adıyla eşlenir (routing key = queue adı).
     * Paket exchange_routing_key='%s' ile queue adını routing key olarak kullanır.
     */
    public function test_queues_constant_maps_queue_name_to_itself(): void
    {
        foreach (RabbitMQServiceProvider::QUEUES as $queueName => $routingKey) {
            $this->assertSame(
                $queueName,
                $routingKey,
                "QUEUES sabiti self-referential olmalı: '{$queueName}' → '{$queueName}'"
            );
        }
    }

    /**
     * ROUTING_KEYS sabiti semantik event routing'i tanımlar.
     */
    public function test_routing_keys_constant_is_defined(): void
    {
        $this->assertTrue(
            defined(RabbitMQServiceProvider::class . '::ROUTING_KEYS'),
            'ROUTING_KEYS sabiti tanımlı olmalı'
        );
        $this->assertCount(5, RabbitMQServiceProvider::ROUTING_KEYS);
    }

    public function test_invoice_queue_semantic_key_is_order_created(): void
    {
        $this->assertSame('order.created', RabbitMQServiceProvider::ROUTING_KEYS['invoice.queue']);
    }

    public function test_notification_queue_semantic_key_is_order_created(): void
    {
        $this->assertSame('order.created', RabbitMQServiceProvider::ROUTING_KEYS['notification.queue']);
    }

    public function test_fulfillment_queue_semantic_key_is_order_paid(): void
    {
        $this->assertSame('order.paid', RabbitMQServiceProvider::ROUTING_KEYS['fulfillment.queue']);
    }

    public function test_refund_queue_semantic_key_is_order_cancelled(): void
    {
        $this->assertSame('order.cancelled', RabbitMQServiceProvider::ROUTING_KEYS['refund.queue']);
    }

    public function test_audit_queue_semantic_key_is_wildcard(): void
    {
        // audit.queue tüm order.* event'lerini yakalar
        $this->assertSame('order.*', RabbitMQServiceProvider::ROUTING_KEYS['audit.queue']);
    }

    public function test_order_created_semantic_key_maps_to_two_queues(): void
    {
        $orderCreatedQueues = array_keys(array_filter(
            RabbitMQServiceProvider::ROUTING_KEYS,
            fn($rk) => $rk === 'order.created'
        ));

        $this->assertCount(2, $orderCreatedQueues,
            'order.created hem invoice.queue hem notification.queue ile ilişkili olmalı'
        );
    }

    public function test_all_semantic_routing_keys_use_order_prefix(): void
    {
        foreach (RabbitMQServiceProvider::ROUTING_KEYS as $queue => $routingKey) {
            $this->assertStringStartsWith(
                'order.',
                $routingKey,
                "'{$queue}' semantik routing key 'order.' prefix'i ile başlamalı"
            );
        }
    }
}
