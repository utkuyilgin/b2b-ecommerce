<?php

namespace App\Http\Controllers\Api\V1\Simulation;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Application\Commands\Order\CreateOrderHandler;
use App\Application\Commands\Payment\ProcessPaymentCommand;
use App\Application\Commands\Payment\ProcessPaymentHandler;
use App\Domain\Order\Models\Order;
use App\DTOs\Order\CreateOrderDTO;
use App\DTOs\Order\OrderItemDTO;
use App\Exceptions\CircuitBreaker;
use App\Http\Controllers\Api\V1\BaseApiController;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use App\Metrics\MetricsCollector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class SimulationController extends BaseApiController
{
    private const SCENARIOS = [
        'happy_path'      => 'Başarılı sipariş → ödeme → fatura akışı',
        'payment_failure' => 'Ödeme başarısız → circuit breaker tetikleme',
        'credit_exceeded' => 'Kredi limiti aşımı senaryosu',
        'stock_shortage'  => 'Stok yetersizliği senaryosu',
        'slow_db_query'   => 'Kasıtlı yavaş sorgu simülasyonu',
        'cascade_failure' => 'Çoklu servis hata senaryosu',
    ];

    public function __construct(
        private readonly OrderRepositoryInterface $orders,
    ) {}

    // GET /api/v1/simulation
    public function index(): JsonResponse
    {
        return $this->success([
            'circuit_breakers' => [
                'payment-gateway' => CircuitBreaker::status('payment-gateway'),
                'notification'    => CircuitBreaker::status('notification'),
                'shipping-api'    => CircuitBreaker::status('shipping-api'),
            ],
            'metrics_snapshot' => MetricsCollector::snapshot(),
            'queue_depths'     => [
                'high'    => Queue::size('high'),
                'default' => Queue::size('default'),
                'low'     => Queue::size('low'),
            ],
            'available_scenarios' => self::SCENARIOS,
            'environment'         => app()->environment(),
        ]);
    }

    // POST /api/v1/simulation/trigger/{scenario}
    public function trigger(string $scenario, Request $request): JsonResponse
    {
        return match ($scenario) {
            'happy_path'      => $this->triggerHappyPath($request),
            'payment_failure' => $this->triggerPaymentFailure($request),
            'credit_exceeded' => $this->triggerCreditExceeded(),
            'stock_shortage'  => $this->triggerStockShortage(),
            'slow_db_query'   => $this->triggerSlowDbQuery(),
            'cascade_failure' => $this->triggerCascadeFailure($request),
            default           => $this->error("Bilinmeyen senaryo: {$scenario}", 404),
        };
    }

    // POST /api/v1/simulation/inject-error/{type}
    public function injectError(string $type): JsonResponse
    {
        return match ($type) {
            'validation_exception' => throw \Illuminate\Validation\ValidationException::withMessages([
                'field' => ['Simüle edilmiş validation hatası.'],
            ]),
            'runtime_exception' => throw new \RuntimeException('Simüle edilmiş runtime exception.'),
            'authorization_failed' => abort(403, 'Simüle edilmiş yetki hatası.'),
            'payment_timeout'      => (function () {
                $cb = new CircuitBreaker('payment-gateway');
                for ($i = 0; $i < 5; $i++) {
                    try {
                        $cb->recordFailure(new \RuntimeException("Simüle timeout #{$i}"));
                    } catch (\Throwable) {}
                }
                return $this->success(['message' => 'Payment circuit breaker tetiklendi.', 'status' => CircuitBreaker::status('payment-gateway')]);
            })(),
            default => $this->error("Bilinmeyen hata tipi: {$type}", 404),
        };
    }

    // GET /api/v1/simulation/correlation/{id}/trace
    public function traceCorrelation(string $correlationId): JsonResponse
    {
        $orders = Order::byCorrelation($correlationId)->get();

        return $this->success([
            'correlation_id' => $correlationId,
            'orders_found'   => $orders->count(),
            'orders'         => $orders->map(fn($o) => [
                'id'           => $o->id,
                'order_number' => $o->order_number,
                'status'       => $o->status,
                'total_amount' => $o->total_amount,
                'created_at'   => $o->created_at?->toIso8601String(),
            ]),
            'kibana_url' => config('app.kibana_url', 'http://localhost:5601') .
                "/app/discover#?_q=(query:(match_phrase:(correlation_id:'{$correlationId}')))",
        ]);
    }

    // POST /api/v1/simulation/circuit-breaker/{action}
    public function circuitBreaker(string $action, Request $request): JsonResponse
    {
        $service = $request->input('service', 'payment-gateway');
        $cb      = new CircuitBreaker($service);

        match ($action) {
            'open'  => $cb->forceOpen(),
            'close' => $cb->forceClose(),
            'reset' => $cb->reset(),
            default => abort(422, "Geçersiz action: {$action}"),
        };

        return $this->success([
            'service' => $service,
            'action'  => $action,
            'status'  => CircuitBreaker::status($service),
        ]);
    }

    // GET /api/v1/simulation/metrics/snapshot
    public function metricsSnapshot(): JsonResponse
    {
        return $this->success(MetricsCollector::snapshot());
    }

    // ── Özel Senaryo Metodları ────────────────────────────────────────────────

    private function triggerHappyPath(Request $request): JsonResponse
    {
        $user   = $request->user();
        $dealer = \App\Domain\Dealer\Models\Dealer::where('status', 'active')->first();
        $product = \App\Domain\Catalog\Models\Product::active()->whereHas('stock', fn($q) => $q->where('quantity', '>', 5))->first();

        if (! $dealer || ! $product) {
            return $this->error('Demo verisi bulunamadı. Önce php artisan db:seed çalıştırın.', 422);
        }

        $dto = new CreateOrderDTO(
            dealerId:  $dealer->id,
            createdBy: $user->id,
            items:     [new OrderItemDTO($product->id, 1, 0)],
            currency:  'TRY',
            notes:     'Simülasyon: happy_path',
        );

        $handler = app(CreateOrderHandler::class);
        $order   = $handler->handle(new CreateOrderCommand($dto));

        return $this->success([
            'scenario'     => 'happy_path',
            'order_number' => $order->order_number,
            'order_id'     => $order->id,
            'status'       => $order->status,
            'total_amount' => $order->total_amount,
            'correlation_id' => app('correlation_id'),
        ]);
    }

    private function triggerPaymentFailure(Request $request): JsonResponse
    {
        config(['app.mock_payment_fail' => true]);

        $results = [];
        $order   = Order::where('status', 'pending')->latest()->first();

        if (! $order) {
            return $this->error('Önce happy_path senaryosunu çalıştırın.', 422);
        }

        $handler = app(ProcessPaymentHandler::class);

        for ($i = 1; $i <= 6; $i++) {
            try {
                $result = $handler->handle(new ProcessPaymentCommand($order->id));
                $results[] = ['attempt' => $i, 'success' => $result->success, 'reason' => $result->failureReason];
            } catch (\RuntimeException $e) {
                $results[] = ['attempt' => $i, 'blocked_by' => 'circuit_breaker', 'message' => $e->getMessage()];
            }
        }

        config(['app.mock_payment_fail' => false]);

        return $this->success([
            'scenario'        => 'payment_failure',
            'attempts'        => $results,
            'circuit_breaker' => CircuitBreaker::status('payment-gateway'),
        ]);
    }

    private function triggerCreditExceeded(): JsonResponse
    {
        $dealer = \App\Domain\Dealer\Models\Dealer::first();
        if (! $dealer) {
            return $this->error('Demo verisi bulunamadı.', 422);
        }

        $available = $dealer->availableCredit();

        return $this->success([
            'scenario'        => 'credit_exceeded',
            'dealer_id'       => $dealer->id,
            'credit_limit'    => $dealer->credit_limit,
            'used_credit'     => $dealer->used_credit,
            'available'       => $available,
            'message'         => "Mevcut kredi: {$available} TRY — Bu tutarın üzerinde sipariş CreditLimitExceededException fırlatır.",
        ]);
    }

    private function triggerStockShortage(): JsonResponse
    {
        $stock = \App\Domain\Inventory\Models\Stock::where('quantity', '<', 5)->first();
        if (! $stock) {
            return $this->success(['scenario' => 'stock_shortage', 'message' => 'Tüm ürünlerde yeterli stok var.']);
        }

        return $this->success([
            'scenario'   => 'stock_shortage',
            'product_id' => $stock->product_id,
            'available'  => $stock->available(),
            'message'    => "Ürün #{$stock->product_id} için {$stock->available()} adet stok var — fazla sipariş InsufficientStockException fırlatır.",
        ]);
    }

    private function triggerSlowDbQuery(): JsonResponse
    {
        $start = microtime(true);

        // Kasıtlı N+1 sorgusu
        $orders = Order::all();
        foreach ($orders as $order) {
            $_ = $order->items()->count(); // Her order için ayrı sorgu
        }

        $duration = round((microtime(true) - $start) * 1000, 2);

        return $this->success([
            'scenario'    => 'slow_db_query',
            'orders'      => $orders->count(),
            'duration_ms' => $duration,
            'message'     => "N+1 sorgu: {$orders->count()} order için " . ($orders->count() + 1) . ' sorgu çalıştı.',
        ]);
    }

    private function triggerCascadeFailure(Request $request): JsonResponse
    {
        // Circuit breaker'ları zorla aç
        (new CircuitBreaker('payment-gateway'))->forceOpen();
        (new CircuitBreaker('notification'))->forceOpen();
        (new CircuitBreaker('shipping-api'))->forceOpen();

        return $this->success([
            'scenario' => 'cascade_failure',
            'circuit_breakers' => [
                'payment-gateway' => CircuitBreaker::status('payment-gateway'),
                'notification'    => CircuitBreaker::status('notification'),
                'shipping-api'    => CircuitBreaker::status('shipping-api'),
            ],
            'message' => '3 servis circuit breaker\'ı açıldı. /api/v1/simulation/circuit-breaker/close ile kapatın.',
        ]);
    }
}
