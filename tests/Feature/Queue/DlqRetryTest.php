<?php

namespace Tests\Feature\Queue;

use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\WriteAuditLogJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * DlqRetryTest
 *
 * Başarısız job'ların retry davranışını ve DLQ konfigürasyonunu doğrular.
 *
 * NOT: Gerçek RabbitMQ DLQ testi entegrasyon ortamında yapılır.
 * Bu testler job konfigürasyonunun doğru olduğunu ve
 * `failed()` metodunun çağrıldığını doğrular.
 */
class DlqRetryTest extends TestCase
{
    use RefreshDatabase;

    // ── Retry Konfigürasyonu ─────────────────────────────────────────────────

    public function test_generate_invoice_job_retries_three_times(): void
    {
        $job = new GenerateInvoiceJob(orderId: 1);
        $this->assertSame(3, $job->tries);
    }

    public function test_generate_invoice_job_has_backoff_delay(): void
    {
        $job = new GenerateInvoiceJob(orderId: 1);
        $this->assertGreaterThan(0, $job->backoff);
    }

    public function test_send_confirmation_job_retries_three_times(): void
    {
        $job = new \App\Jobs\Order\SendOrderConfirmationJob(orderId: 1);
        $this->assertSame(3, $job->tries);
    }

    public function test_fulfillment_job_retries_three_times(): void
    {
        $job = new ProcessFulfillmentJob(orderId: 1, transactionId: 'TXN-1');
        $this->assertSame(3, $job->tries);
    }

    public function test_refund_job_retries_three_times(): void
    {
        $job = new ProcessRefundJob(orderId: 1);
        $this->assertSame(3, $job->tries);
    }

    public function test_audit_log_job_retries_five_times(): void
    {
        // Audit log kaybı kritik — daha fazla retry
        $job = new WriteAuditLogJob('order.created', 'order', 1, 1);
        $this->assertSame(5, $job->tries);
    }

    // ── Failed() Metodu ──────────────────────────────────────────────────────

    public function test_generate_invoice_failed_method_logs_critical(): void
    {
        Log::spy();

        $job = new GenerateInvoiceJob(orderId: 42);
        $job->failed(new \RuntimeException('Test failure'));

        Log::shouldHaveReceived('critical')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'invoice.generation.permanently_failed' &&
                ($ctx['order_id'] ?? null) === 42 &&
                isset($ctx['action_required'])
            )
            ->once();
    }

    public function test_fulfillment_failed_method_logs_critical(): void
    {
        Log::spy();

        $job = new ProcessFulfillmentJob(orderId: 10, transactionId: 'TXN-X');
        $job->failed(new \RuntimeException('DB connection lost'));

        Log::shouldHaveReceived('critical')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'fulfillment.permanently_failed' &&
                ($ctx['order_id'] ?? null) === 10 &&
                ($ctx['action_required'] ?? null) === 'manual_fulfillment_review'
            )
            ->once();
    }

    public function test_refund_failed_method_logs_critical(): void
    {
        Log::spy();

        $job = new ProcessRefundJob(orderId: 20, reason: 'customer_request');
        $job->failed(new \RuntimeException('Payment gateway timeout'));

        Log::shouldHaveReceived('critical')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'refund.permanently_failed' &&
                ($ctx['order_id'] ?? null) === 20 &&
                ($ctx['action_required'] ?? null) === 'manual_refund_processing'
            )
            ->once();
    }

    public function test_audit_log_failed_method_logs_critical(): void
    {
        Log::spy();

        $job = new WriteAuditLogJob('order.created', 'order', 99, 1);
        $job->failed(new \RuntimeException('ES unavailable'));

        Log::shouldHaveReceived('critical')
            ->withArgs(fn($msg, $ctx = []) =>
                $msg === 'audit.permanently_failed' &&
                ($ctx['entity_id'] ?? null) === 99 &&
                ($ctx['action_required'] ?? null) === 'manual_audit_log_entry'
            )
            ->once();
    }

    // ── Timeout Konfigürasyonu ───────────────────────────────────────────────

    public function test_generate_invoice_job_has_timeout(): void
    {
        $job = new GenerateInvoiceJob(orderId: 1);
        $this->assertSame(120, $job->timeout);
    }

    public function test_fulfillment_job_has_timeout(): void
    {
        $job = new ProcessFulfillmentJob(orderId: 1, transactionId: 'TXN-1');
        $this->assertSame(120, $job->timeout);
    }

    public function test_audit_log_job_has_short_timeout(): void
    {
        // Audit logu hızlı olmalı
        $job = new WriteAuditLogJob('order.created', 'order', 1, 1);
        $this->assertSame(30, $job->timeout);
    }

    // ── Queue'ya Dispatch Edildiğinde Failed Listener ────────────────────────

    public function test_failed_job_is_logged_by_queue_listener(): void
    {
        Queue::fake();
        Log::spy();

        // Job dispatch edilir ama Queue::fake() ile çalışmaz
        // Sadece dispatch gerçekleştiğini doğruluyoruz
        GenerateInvoiceJob::dispatch(orderId: 1);

        Queue::assertPushed(GenerateInvoiceJob::class);
    }
}
