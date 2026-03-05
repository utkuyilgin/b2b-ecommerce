<?php

namespace Tests\Feature\Queue;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\Invoice;
use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\WriteAuditLogJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * InvoiceJobConsumerTest
 *
 * Job'ların handle() metodunun doğru davrandığını doğrular.
 * QUEUE_CONNECTION=sync (phpunit.xml) ile job'lar anında çalışır.
 */
class InvoiceJobConsumerTest extends TestCase
{
    use RefreshDatabase;

    // ── GenerateInvoiceJob ───────────────────────────────────────────────────

    public function test_generate_invoice_job_creates_invoice_record(): void
    {
        $order = $this->createOrderWithItems();

        GenerateInvoiceJob::dispatchSync($order->id);

        $this->assertDatabaseHas('invoices', [
            'order_id' => $order->id,
        ]);
    }

    public function test_generate_invoice_job_sets_invoice_number_format(): void
    {
        $order = $this->createOrderWithItems();

        GenerateInvoiceJob::dispatchSync($order->id);

        $invoice = Invoice::where('order_id', $order->id)->first();

        $this->assertNotNull($invoice);
        $this->assertMatchesRegularExpression(
            '/^INV-\d{4}-\d{6}-\d+$/',
            $invoice->invoice_number,
            "Fatura numarası INV-YYYY-NNNNNN-XXXX formatında olmalı"
        );
    }

    public function test_generate_invoice_job_sets_correct_amount(): void
    {
        $order = $this->createOrderWithItems();

        GenerateInvoiceJob::dispatchSync($order->id);

        $invoice = Invoice::where('order_id', $order->id)->first();
        $this->assertEquals($order->total_amount, $invoice->amount);
    }

    public function test_generate_invoice_job_sets_due_date_30_days(): void
    {
        $order = $this->createOrderWithItems();

        GenerateInvoiceJob::dispatchSync($order->id);

        $invoice = Invoice::where('order_id', $order->id)->first();
        $this->assertEquals(
            now()->addDays(30)->toDateString(),
            $invoice->due_date->toDateString()
        );
    }

    public function test_generate_invoice_job_fails_gracefully_for_unknown_order(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        GenerateInvoiceJob::dispatchSync(999999);
    }

    // ── SendOrderConfirmationJob ─────────────────────────────────────────────

    public function test_send_confirmation_job_runs_without_errors(): void
    {
        $order = $this->createOrderWithItems();

        // Job çalışırken exception fırlatmamalı
        $this->expectNotToPerformAssertions();
        SendOrderConfirmationJob::dispatchSync($order->id);
    }

    public function test_send_confirmation_job_logs_order_details(): void
    {
        Log::spy();

        $order = $this->createOrderWithItems();
        SendOrderConfirmationJob::dispatchSync($order->id);

        Log::shouldHaveReceived('info')
            ->withArgs(fn($msg) => $msg === 'order.confirmation_email.sent')
            ->once();
    }

    // ── ProcessFulfillmentJob ────────────────────────────────────────────────

    public function test_fulfillment_job_runs_without_errors(): void
    {
        $order = $this->createOrderWithItems();

        $this->expectNotToPerformAssertions();
        ProcessFulfillmentJob::dispatchSync($order->id, 'TXN-TEST-001');
    }

    public function test_fulfillment_job_logs_processing_started(): void
    {
        Log::spy();

        $order = $this->createOrderWithItems();
        ProcessFulfillmentJob::dispatchSync($order->id, 'TXN-001');

        Log::shouldHaveReceived('info')
            ->withArgs(fn($msg) => $msg === 'fulfillment.started')
            ->once();
    }

    public function test_fulfillment_job_fails_gracefully_for_unknown_order(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        ProcessFulfillmentJob::dispatchSync(999999, 'TXN-UNKNOWN');
    }

    // ── ProcessRefundJob ─────────────────────────────────────────────────────

    public function test_refund_job_runs_without_errors(): void
    {
        $order = $this->createOrderWithItems();

        $this->expectNotToPerformAssertions();
        ProcessRefundJob::dispatchSync($order->id, 'customer_request');
    }

    public function test_refund_job_logs_stock_release_for_each_item(): void
    {
        Log::spy();

        $order = $this->createOrderWithItems();
        ProcessRefundJob::dispatchSync($order->id, 'cancelled');

        Log::shouldHaveReceived('info')
            ->withArgs(fn($msg) => $msg === 'refund.stock_released')
            ->once();
    }

    public function test_refund_job_with_null_reason_runs_without_errors(): void
    {
        $order = $this->createOrderWithItems();

        $this->expectNotToPerformAssertions();
        ProcessRefundJob::dispatchSync($order->id);
    }

    // ── WriteAuditLogJob ─────────────────────────────────────────────────────

    public function test_audit_log_job_writes_structured_log(): void
    {
        Log::spy();

        WriteAuditLogJob::dispatchSync(
            eventType:  'order.created',
            entityType: 'order',
            entityId:   42,
            actorId:    5,
            payload:    ['order_number' => 'ORD-001'],
        );

        Log::shouldHaveReceived('info')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'audit.event' &&
                ($ctx['event_type'] ?? null) === 'order.created' &&
                ($ctx['entity_id']  ?? null) === 42
            )
            ->once();
    }

    public function test_audit_log_job_includes_occurred_at(): void
    {
        Log::spy();

        WriteAuditLogJob::dispatchSync(
            eventType: 'order.paid', entityType: 'order', entityId: 1, actorId: 1
        );

        Log::shouldHaveReceived('info')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'audit.event' && isset($ctx['occurred_at'])
            )
            ->once();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function createOrderWithItems(): Order
    {
        $dealer   = Dealer::factory()->create();
        $category = \App\Domain\Catalog\Models\Category::factory()->create();
        $product  = \App\Domain\Catalog\Models\Product::factory()->create([
            'category_id' => $category->id,
            'base_price'  => 100.00,
        ]);

        $order = Order::factory()->create([
            'dealer_id'    => $dealer->id,
            'order_number' => 'INV-TEST-' . uniqid(),
            'status'       => 'pending',
            'total_amount' => 200.00,
        ]);

        \App\Domain\Order\Models\OrderItem::create([
            'order_id'   => $order->id,
            'product_id' => $product->id,
            'quantity'   => 2,
            'unit_price' => 100.00,
            'total_price'=> 200.00,
        ]);

        return $order->load(['items.product', 'dealer', 'payment']);
    }
}
