<?php

namespace Tests\Feature\Queue;

use App\Events\Order\OrderCancelled;
use App\Events\Order\OrderCreated;
use App\Events\Order\OrderPaid;
use App\Events\Order\OrderStatusChanged;
use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\WriteAuditLogJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * OrderEventPublishTest
 *
 * Sipariş event'leri tetiklendiğinde doğru job'ların
 * doğru queue'lara dispatch edildiğini doğrular.
 *
 * Queue::fake() kullanır — gerçek RabbitMQ bağlantısı gerekmez.
 */
class OrderEventPublishTest extends TestCase
{
    use RefreshDatabase;

    // ── OrderCreated ─────────────────────────────────────────────────────────

    public function test_order_created_dispatches_generate_invoice_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertPushedOn('invoice.queue', GenerateInvoiceJob::class);
    }

    public function test_order_created_dispatches_send_confirmation_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertPushedOn('notification.queue', SendOrderConfirmationJob::class);
    }

    public function test_order_created_dispatches_audit_log_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class);
    }

    public function test_order_created_dispatches_exactly_three_jobs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertCount(3);
    }

    public function test_order_created_invoice_job_carries_correct_order_id(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertPushedOn('invoice.queue', GenerateInvoiceJob::class,
            fn(GenerateInvoiceJob $job) => $job->orderId === $order->id
        );
    }

    // ── OrderPaid ────────────────────────────────────────────────────────────

    public function test_order_paid_dispatches_fulfillment_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderPaid($order, 'TXN-TEST-001'));

        Queue::assertPushedOn('fulfillment.queue', ProcessFulfillmentJob::class);
    }

    public function test_order_paid_dispatches_audit_log_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderPaid($order, 'TXN-TEST-001'));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class);
    }

    public function test_order_paid_fulfillment_job_carries_transaction_id(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderPaid($order, 'TXN-SPECIFIC-XYZ'));

        Queue::assertPushedOn('fulfillment.queue', ProcessFulfillmentJob::class,
            fn(ProcessFulfillmentJob $job) => $job->transactionId === 'TXN-SPECIFIC-XYZ'
        );
    }

    public function test_order_paid_dispatches_exactly_two_jobs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderPaid($order, 'TXN-001'));

        Queue::assertCount(2);
    }

    // ── OrderCancelled ───────────────────────────────────────────────────────

    public function test_order_cancelled_dispatches_refund_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCancelled($order, 'customer_request'));

        Queue::assertPushedOn('refund.queue', ProcessRefundJob::class);
    }

    public function test_order_cancelled_dispatches_audit_log_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCancelled($order, 'customer_request'));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class);
    }

    public function test_order_cancelled_refund_job_carries_reason(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCancelled($order, 'out_of_stock'));

        Queue::assertPushedOn('refund.queue', ProcessRefundJob::class,
            fn(ProcessRefundJob $job) => $job->reason === 'out_of_stock'
        );
    }

    public function test_order_cancelled_with_null_reason(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCancelled($order));

        Queue::assertPushedOn('refund.queue', ProcessRefundJob::class,
            fn(ProcessRefundJob $job) => $job->reason === null
        );
    }

    // ── OrderStatusChanged ───────────────────────────────────────────────────

    public function test_order_status_changed_dispatches_audit_log_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderStatusChanged($order, 'pending', 'confirmed'));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class);
    }

    public function test_order_status_changed_audit_job_carries_status_transition(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderStatusChanged($order, 'pending', 'confirmed'));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class,
            fn(WriteAuditLogJob $job) =>
                $job->payload['from_status'] === 'pending' &&
                $job->payload['to_status']   === 'confirmed'
        );
    }

    // ── No Leakage Between Events ────────────────────────────────────────────

    public function test_order_created_does_not_dispatch_fulfillment_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertNotPushed(ProcessFulfillmentJob::class);
    }

    public function test_order_created_does_not_dispatch_refund_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        Queue::assertNotPushed(ProcessRefundJob::class);
    }

    public function test_order_paid_does_not_dispatch_invoice_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderPaid($order, 'TXN-001'));

        Queue::assertNotPushed(GenerateInvoiceJob::class);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function createTestOrder(): \App\Domain\Order\Models\Order
    {
        $dealer = \App\Domain\Dealer\Models\Dealer::factory()->create();
        return \App\Domain\Order\Models\Order::factory()->create([
            'dealer_id'    => $dealer->id,
            'order_number' => 'TEST-ORD-001',
            'status'       => 'pending',
        ]);
    }
}
