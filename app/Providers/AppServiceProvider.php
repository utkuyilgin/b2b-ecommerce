<?php

namespace App\Providers;

use App\Application\Commands\Order\CreateOrderHandler;
use App\Application\Commands\Payment\ProcessPaymentHandler;
use App\Events\Order\OrderCreated;
use App\Events\Order\OrderStatusChanged;
use App\Events\Order\OrderCancelled;
use App\Events\Order\OrderPaid;
use App\Events\Payment\PaymentProcessed;
use App\Infrastructure\Repositories\Contracts\DealerRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\ProductRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use App\Infrastructure\Repositories\Eloquent\EloquentDealerRepository;
use App\Infrastructure\Repositories\Eloquent\EloquentOrderRepository;
use App\Infrastructure\Repositories\Eloquent\EloquentProductRepository;
use App\Infrastructure\Repositories\Eloquent\EloquentStockRepository;
use App\Infrastructure\Services\Payment\MockPaymentGateway;
use App\Infrastructure\Services\Payment\PaymentGatewayInterface;
use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\SendOrderConfirmationJob;
use App\Jobs\Order\ProcessFulfillmentJob;
use App\Jobs\Order\ProcessRefundJob;
use App\Jobs\Order\WriteAuditLogJob;
use App\Listeners\Order\NotifyDealerOnStatusChange;
use App\Listeners\Payment\UpdateOrderOnPaymentProcessed;
use App\Metrics\MetricsCollector;
use App\Tracing\TraceManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ── TraceManager singleton ────────────────────────────────────────────
        $this->app->singleton(TraceManager::class);

        // ── Repositories ─────────────────────────────────────────────────────
        $this->app->bind(OrderRepositoryInterface::class,   EloquentOrderRepository::class);
        $this->app->bind(ProductRepositoryInterface::class, EloquentProductRepository::class);
        $this->app->bind(DealerRepositoryInterface::class,  EloquentDealerRepository::class);
        $this->app->bind(StockRepositoryInterface::class,   EloquentStockRepository::class);

        // ── Payment Gateway (Strategy) ────────────────────────────────────────
        $this->app->bind(PaymentGatewayInterface::class, MockPaymentGateway::class);

        // ── Application Handlers ──────────────────────────────────────────────
        $this->app->bind(CreateOrderHandler::class, fn($app) => new CreateOrderHandler(
            $app->make(OrderRepositoryInterface::class),
            $app->make(DealerRepositoryInterface::class),
            $app->make(StockRepositoryInterface::class),
        ));

        $this->app->bind(ProcessPaymentHandler::class, fn($app) => new ProcessPaymentHandler(
            $app->make(PaymentGatewayInterface::class),
            $app->make(OrderRepositoryInterface::class),
        ));
    }

    public function boot(): void
    {
        // ── Event → Listener Mapping ──────────────────────────────────────────
        //
        // OrderCreated        → [GenerateInvoiceJob, SendOrderConfirmationJob, WriteAuditLogJob]
        // OrderPaid           → [ProcessFulfillmentJob, WriteAuditLogJob]
        // OrderCancelled      → [ProcessRefundJob, NotifyDealerOnStatusChange, WriteAuditLogJob]
        // OrderStatusChanged  → [NotifyDealerOnStatusChange, WriteAuditLogJob]
        // PaymentProcessed    → UpdateOrderOnPaymentProcessed
        //
        Event::listen(OrderCreated::class, function (OrderCreated $event) {
            GenerateInvoiceJob::dispatch($event->order->id)
                ->onQueue('invoice.queue');

            SendOrderConfirmationJob::dispatch($event->order->id)
                ->onQueue('notification.queue');

            WriteAuditLogJob::dispatch(
                eventType:  'order.created',
                entityType: 'order',
                entityId:   $event->order->id,
                actorId:    $event->order->dealer_id,
                payload:    ['order_number' => $event->order->order_number],
            )->onQueue('audit.queue');
        });

        Event::listen(OrderPaid::class, function (OrderPaid $event) {
            ProcessFulfillmentJob::dispatch($event->order->id, $event->transactionId)
                ->onQueue('fulfillment.queue');

            WriteAuditLogJob::dispatch(
                eventType:  'order.paid',
                entityType: 'order',
                entityId:   $event->order->id,
                actorId:    $event->order->dealer_id,
                payload:    ['transaction_id' => $event->transactionId],
            )->onQueue('audit.queue');
        });

        Event::listen(OrderCancelled::class, function (OrderCancelled $event) {
            ProcessRefundJob::dispatch($event->order->id, $event->reason)
                ->onQueue('refund.queue');

            WriteAuditLogJob::dispatch(
                eventType:  'order.cancelled',
                entityType: 'order',
                entityId:   $event->order->id,
                actorId:    $event->order->dealer_id,
                payload:    ['reason' => $event->reason],
            )->onQueue('audit.queue');
        });

        Event::listen(OrderStatusChanged::class, function (OrderStatusChanged $event) {
            WriteAuditLogJob::dispatch(
                eventType:  'order.status_changed',
                entityType: 'order',
                entityId:   $event->order->id,
                actorId:    $event->order->dealer_id,
                payload:    [
                    'from_status' => $event->fromStatus,
                    'to_status'   => $event->toStatus,
                ],
            )->onQueue('audit.queue');
        });

        Event::listen(OrderStatusChanged::class, NotifyDealerOnStatusChange::class);

        Event::listen(OrderCancelled::class, NotifyDealerOnStatusChange::class);

        Event::listen(PaymentProcessed::class, UpdateOrderOnPaymentProcessed::class);

        // ── DB Sorgu İzleme ───────────────────────────────────────────────────
        DB::listen(function ($query) {
            $durationMs = $query->time;

            MetricsCollector::dbQuery($query->sql, $query->bindings, $durationMs);

            if ($durationMs > 100) {
                Log::warning('db.slow_query', [
                    'duration_ms'  => $durationMs,
                    'query_preview'=> substr($query->sql, 0, 200),
                    'bindings'     => array_slice($query->bindings, 0, 5),
                ]);
            }
        });

        // ── Queue Event'leri ──────────────────────────────────────────────────
        Queue::before(function (JobProcessing $event) {
            MetricsCollector::queueJob(
                $event->job->resolveName(),
                $event->job->getQueue() ?? 'default',
                'processing',
                0
            );
        });

        Queue::after(function (JobProcessed $event) {
            MetricsCollector::queueJob(
                $event->job->resolveName(),
                $event->job->getQueue() ?? 'default',
                'processed',
                0
            );
        });

        Queue::failing(function (JobFailed $event) {
            Log::error('queue.job_failed', [
                'job'       => $event->job->resolveName(),
                'queue'     => $event->job->getQueue(),
                'exception' => $event->exception->getMessage(),
            ]);

            MetricsCollector::queueJob(
                $event->job->resolveName(),
                $event->job->getQueue() ?? 'default',
                'failed',
                0
            );
        });
    }
}
