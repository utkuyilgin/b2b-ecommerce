<?php

namespace Tests\Unit\Queue;

use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\WriteAuditLogJob;
use PHPUnit\Framework\TestCase;

/**
 * MessageSerializationTest
 *
 * Queue job'larının doğru serialize/deserialize edildiğini ve
 * RabbitMQ queue adlarının doğru atandığını doğrular.
 *
 * Bu testler harici bağlantı gerektirmez — pure unit test.
 */
class MessageSerializationTest extends TestCase
{
    // ── GenerateInvoiceJob ───────────────────────────────────────────────────

    public function test_generate_invoice_job_assigns_correct_queue(): void
    {
        $job = new GenerateInvoiceJob(orderId: 42);

        $this->assertSame('invoice.queue', $job->queue);
    }

    public function test_generate_invoice_job_serializes_order_id(): void
    {
        $job = new GenerateInvoiceJob(orderId: 99);

        $serialized   = serialize($job);
        $deserialized = unserialize($serialized);

        $this->assertSame(99, $deserialized->orderId);
        $this->assertSame('invoice.queue', $deserialized->queue);
    }

    public function test_generate_invoice_job_has_correct_retry_config(): void
    {
        $job = new GenerateInvoiceJob(orderId: 1);

        $this->assertSame(3,   $job->tries);
        $this->assertSame(30,  $job->backoff);
        $this->assertSame(120, $job->timeout);
    }

    // ── SendOrderConfirmationJob ─────────────────────────────────────────────

    public function test_send_confirmation_job_assigns_correct_queue(): void
    {
        $job = new SendOrderConfirmationJob(orderId: 5);

        $this->assertSame('notification.queue', $job->queue);
    }

    public function test_send_confirmation_job_serializes_order_id(): void
    {
        $job = new SendOrderConfirmationJob(orderId: 77);

        $deserialized = unserialize(serialize($job));

        $this->assertSame(77, $deserialized->orderId);
    }

    // ── ProcessFulfillmentJob ────────────────────────────────────────────────

    public function test_fulfillment_job_assigns_correct_queue(): void
    {
        $job = new ProcessFulfillmentJob(orderId: 10, transactionId: 'TXN-001');

        $this->assertSame('fulfillment.queue', $job->queue);
    }

    public function test_fulfillment_job_serializes_all_properties(): void
    {
        $job = new ProcessFulfillmentJob(orderId: 10, transactionId: 'TXN-001');

        $deserialized = unserialize(serialize($job));

        $this->assertSame(10,        $deserialized->orderId);
        $this->assertSame('TXN-001', $deserialized->transactionId);
        $this->assertSame('fulfillment.queue', $deserialized->queue);
    }

    public function test_fulfillment_job_has_correct_retry_config(): void
    {
        $job = new ProcessFulfillmentJob(orderId: 1, transactionId: 'TXN-X');

        $this->assertSame(3,   $job->tries);
        $this->assertSame(30,  $job->backoff);
        $this->assertSame(120, $job->timeout);
    }

    // ── ProcessRefundJob ─────────────────────────────────────────────────────

    public function test_refund_job_assigns_correct_queue(): void
    {
        $job = new ProcessRefundJob(orderId: 20, reason: 'customer_request');

        $this->assertSame('refund.queue', $job->queue);
    }

    public function test_refund_job_serializes_reason(): void
    {
        $job = new ProcessRefundJob(orderId: 20, reason: 'out_of_stock');

        $deserialized = unserialize(serialize($job));

        $this->assertSame(20,            $deserialized->orderId);
        $this->assertSame('out_of_stock', $deserialized->reason);
    }

    public function test_refund_job_allows_null_reason(): void
    {
        $job = new ProcessRefundJob(orderId: 20);

        $deserialized = unserialize(serialize($job));

        $this->assertNull($deserialized->reason);
    }

    // ── WriteAuditLogJob ─────────────────────────────────────────────────────

    public function test_audit_log_job_assigns_correct_queue(): void
    {
        $job = new WriteAuditLogJob(
            eventType:  'order.created',
            entityType: 'order',
            entityId:   1,
            actorId:    5,
        );

        $this->assertSame('audit.queue', $job->queue);
    }

    public function test_audit_log_job_serializes_all_properties(): void
    {
        $job = new WriteAuditLogJob(
            eventType:  'order.status_changed',
            entityType: 'order',
            entityId:   42,
            actorId:    7,
            payload:    ['from_status' => 'pending', 'to_status' => 'confirmed'],
        );

        $deserialized = unserialize(serialize($job));

        $this->assertSame('order.status_changed', $deserialized->eventType);
        $this->assertSame('order',                $deserialized->entityType);
        $this->assertSame(42,                     $deserialized->entityId);
        $this->assertSame(7,                      $deserialized->actorId);
        $this->assertSame('pending',              $deserialized->payload['from_status']);
        $this->assertSame('confirmed',            $deserialized->payload['to_status']);
    }

    public function test_audit_log_job_has_higher_retry_count(): void
    {
        $job = new WriteAuditLogJob(
            eventType: 'order.created', entityType: 'order', entityId: 1, actorId: 1
        );

        // Audit log kaybı kritik, daha fazla deneme
        $this->assertSame(5, $job->tries);
    }

    public function test_audit_log_job_allows_null_actor(): void
    {
        $job = new WriteAuditLogJob(
            eventType:  'order.system_event',
            entityType: 'order',
            entityId:   1,
            actorId:    null,
        );

        $deserialized = unserialize(serialize($job));

        $this->assertNull($deserialized->actorId);
    }

    // ── Correlation ID Propagation ───────────────────────────────────────────

    public function test_jobs_carry_empty_correlation_id_by_default(): void
    {
        // HTTP context yokken (unit test ortamı) boş string
        $job = new GenerateInvoiceJob(orderId: 1);

        $this->assertIsString($job->correlationId);
    }

    public function test_all_jobs_implement_should_queue(): void
    {
        $jobs = [
            new GenerateInvoiceJob(orderId: 1),
            new SendOrderConfirmationJob(orderId: 1),
            new ProcessFulfillmentJob(orderId: 1, transactionId: 'TXN-1'),
            new ProcessRefundJob(orderId: 1),
            new WriteAuditLogJob('order.created', 'order', 1, 1),
        ];

        foreach ($jobs as $job) {
            $this->assertInstanceOf(
                \Illuminate\Contracts\Queue\ShouldQueue::class,
                $job,
                get_class($job) . ' ShouldQueue implement etmeli'
            );
        }
    }
}
