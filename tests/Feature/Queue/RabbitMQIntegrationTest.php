<?php

namespace Tests\Feature\Queue;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\Invoice;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * RabbitMQIntegrationTest
 *
 * Uçtan uca entegrasyon testleri:
 * HTTP isteği → Event → Job dispatch → Job işleme
 *
 * QUEUE_CONNECTION=sync (phpunit.xml) ile job'lar anında çalışır.
 * RabbitMQ bağlantısı gerekmez.
 */
class RabbitMQIntegrationTest extends TestCase
{
    use RefreshDatabase;

    // ── Tam Sipariş Akışı: HTTP → Event → Job ────────────────────────────────

    public function test_create_order_endpoint_dispatches_invoice_and_confirmation_jobs(): void
    {
        Queue::fake();

        $dealer  = Dealer::factory()->create();
        $user    = $this->dealerUser($dealer);
        $category = \App\Domain\Catalog\Models\Category::factory()->create();
        $product = \App\Domain\Catalog\Models\Product::factory()->create([
            'category_id' => $category->id,
            'base_price'  => 150.00,
        ]);
        \App\Domain\Inventory\Models\Stock::factory()->create([
            'product_id' => $product->id,
            'quantity'   => 100,
        ]);

        $this->apiAs($user, 'POST', '/orders', [
            'dealer_id' => $dealer->id,
            'items'     => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ])->assertStatus(201);

        Queue::assertPushedOn('invoice.queue',      GenerateInvoiceJob::class);
        Queue::assertPushedOn('notification.queue', SendOrderConfirmationJob::class);
        Queue::assertPushedOn('audit.queue',        WriteAuditLogJob::class);
    }

    public function test_create_order_then_invoice_job_creates_db_record(): void
    {
        // Queue::fake() yok → QUEUE_CONNECTION=sync → job anında çalışır
        $dealer   = Dealer::factory()->create();
        $user     = $this->dealerUser($dealer);
        $category = \App\Domain\Catalog\Models\Category::factory()->create();
        $product  = \App\Domain\Catalog\Models\Product::factory()->create([
            'category_id' => $category->id,
            'base_price'  => 200.00,
        ]);
        \App\Domain\Inventory\Models\Stock::factory()->create([
            'product_id' => $product->id,
            'quantity'   => 50,
        ]);

        $response = $this->apiAs($user, 'POST', '/orders', [
            'dealer_id' => $dealer->id,
            'items'     => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(201);
        $orderId = $response->json('data.id');

        $this->assertDatabaseHas('invoices', ['order_id' => $orderId]);
    }

    // ── Event Chain Doğrulama ────────────────────────────────────────────────

    public function test_full_order_lifecycle_dispatches_correct_jobs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();

        // 1. Sipariş oluşturuldu
        event(new OrderCreated($order));
        Queue::assertPushedOn('invoice.queue',      GenerateInvoiceJob::class);
        Queue::assertPushedOn('notification.queue', SendOrderConfirmationJob::class);

        // 2. Sipariş ödendi
        event(new OrderPaid($order, 'TXN-LIFECYCLE-001'));
        Queue::assertPushedOn('fulfillment.queue', ProcessFulfillmentJob::class);

        // 3. Durum değişti
        event(new OrderStatusChanged($order, 'pending', 'processing'));
        // audit.queue'ya en az 3 WriteAuditLogJob gitmeli (created + paid + status_changed)
        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class);
    }

    public function test_order_cancellation_flow_dispatches_refund_job(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();

        event(new OrderCreated($order));
        event(new OrderCancelled($order, 'customer_changed_mind'));

        Queue::assertPushedOn('refund.queue', ProcessRefundJob::class,
            fn($job) => $job->reason === 'customer_changed_mind'
        );
    }

    // ── Audit Trail Bütünlüğü ────────────────────────────────────────────────

    public function test_all_order_events_produce_audit_logs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();

        event(new OrderCreated($order));
        event(new OrderPaid($order, 'TXN-AUDIT-001'));
        event(new OrderStatusChanged($order, 'processing', 'shipped'));
        event(new OrderCancelled($order));

        // Her event bir audit job dispatch etmeli
        Queue::assertPushed(WriteAuditLogJob::class, 4);
    }

    public function test_audit_jobs_carry_correct_event_types(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();

        event(new OrderCreated($order));
        event(new OrderPaid($order, 'TXN-001'));

        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class,
            fn($job) => $job->eventType === 'order.created'
        );
        Queue::assertPushedOn('audit.queue', WriteAuditLogJob::class,
            fn($job) => $job->eventType === 'order.paid'
        );
    }

    // ── Queue İzolasyonu ─────────────────────────────────────────────────────

    public function test_invoice_queue_only_receives_invoice_jobs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCreated($order));

        // invoice.queue sadece GenerateInvoiceJob almalı
        Queue::assertPushedOn('invoice.queue', GenerateInvoiceJob::class);

        // SendConfirmation ve WriteAuditLog invoice.queue'ya gitmemeli
        Queue::assertNotPushed(SendOrderConfirmationJob::class,
            fn($job) => $job->queue === 'invoice.queue'
        );
        Queue::assertNotPushed(WriteAuditLogJob::class,
            fn($job) => $job->queue === 'invoice.queue'
        );
    }

    public function test_refund_queue_only_receives_refund_jobs(): void
    {
        Queue::fake();

        $order = $this->createTestOrder();
        event(new OrderCancelled($order, 'test'));

        Queue::assertPushedOn('refund.queue', ProcessRefundJob::class);

        // Diğer job'lar refund.queue'ya gitmemeli
        Queue::assertNotPushed(GenerateInvoiceJob::class,
            fn($job) => $job->queue === 'refund.queue'
        );
        Queue::assertNotPushed(WriteAuditLogJob::class,
            fn($job) => $job->queue === 'refund.queue'
        );
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function createTestOrder(): Order
    {
        $dealer = Dealer::factory()->create();
        return Order::factory()->create([
            'dealer_id'    => $dealer->id,
            'order_number' => 'INT-TEST-' . uniqid(),
            'status'       => 'pending',
        ]);
    }
}
