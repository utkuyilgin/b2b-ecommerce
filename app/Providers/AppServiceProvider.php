<?php

namespace App\Providers;

use App\Application\Commands\Order\CreateOrderHandler;
use App\Application\Commands\Payment\ProcessPaymentHandler;
use App\Events\Order\OrderCreated;
use App\Events\Order\OrderStatusChanged;
use App\Events\Order\OrderCancelled;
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
        // OrderCreated  → [GenerateInvoiceJob, SendOrderConfirmationJob]
        // OrderStatusChanged → NotifyDealerOnStatusChange
        // OrderCancelled     → NotifyDealerOnStatusChange (iptal bildirimi)
        // PaymentProcessed   → UpdateOrderOnPaymentProcessed
        //
        Event::listen(OrderCreated::class, function (OrderCreated $event) {
            GenerateInvoiceJob::dispatch($event->order->id)
                ->onQueue('high');

            SendOrderConfirmationJob::dispatch($event->order->id)
                ->onQueue('default');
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
