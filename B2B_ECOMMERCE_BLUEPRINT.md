# B2B E-Ticaret Platformu — Senior-Level Blueprint

> **Hedef:** Bu dokümanı bir AI'a vererek, `seniorlevel` projesindeki **tüm observability altyapısını** kullanan,  
> production-ready, B2B e-ticaret platformunu sıfırdan inşa ettir.  
>
> **Stack:** Laravel 11 · PHP 8.4 · MySQL 8 · Redis · Prometheus · Grafana · Elasticsearch · Kibana · Filebeat  
> **Mimari:** Domain-Driven Design · CQRS · Repository Pattern · Service Layer · Observer Pattern  
> **Observability:** Correlation ID · Distributed Tracing · Prometheus Metrics · Structured JSON Logging · Circuit Breaker

---

## İçindekiler

1. [Proje Genel Bakış](#1-proje-genel-bakış)
2. [Mimari Kararlar ve Design Patterns](#2-mimari-kararlar-ve-design-patterns)
3. [Dizin Yapısı](#3-dizin-yapısı)
4. [Domain Modelleri ve Veritabanı](#4-domain-modelleri-ve-veritabanı)
5. [Servis Katmanı Tasarımı](#5-servis-katmanı-tasarımı)
6. [API Tasarımı (RESTful + Versioning)](#6-api-tasarımı-restful--versioning)
7. [Queue & Job Sistemi](#7-queue--job-sistemi)
8. [Observability Entegrasyonu — Her Katmanda](#8-observability-entegrasyonu--her-katmanda)
9. [Simülasyon Paneli](#9-simülasyon-paneli)
10. [Docker Altyapısı — MySQL + Redis Eklentisi](#10-docker-altyapısı--mysql--redis-eklentisi)
11. [Test Stratejisi](#11-test-stratejisi)
12. [Ortam Değişkenleri (.env)](#12-ortam-değişkenleri-env)
13. [Kurulum Adımları](#13-kurulum-adımları)
14. [Hata Senaryoları ve Debugging Rehberi](#14-hata-senaryoları-ve-debugging-rehberi)
15. [Production Checklist](#15-production-checklist)

---

## 1. Proje Genel Bakış

### 1.1 Sistem Amacı

Bu platform, **B2B (Business-to-Business)** e-ticaret altyapısıdır:

- **Tedarikçiler** ürün ve fiyat listesi yönetir
- **Bayiler** sipariş oluşturur, kredi limiti üzerinden alışveriş yapar
- **Admin** sipariş onayı, ödeme takibi, raporlama yapar
- **Simülasyon Paneli** tüm observability bileşenlerini test eder

### 1.2 Bounded Context'ler

```
┌─────────────────────────────────────────────────────────┐
│                    B2B E-Ticaret                         │
│                                                          │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐  ┌────────┐  │
│  │  Catalog  │  │  Order   │  │ Payment  │  │  Auth  │  │
│  │ Context  │  │ Context  │  │ Context  │  │Context │  │
│  └──────────┘  └──────────┘  └──────────┘  └────────┘  │
│                                                          │
│  ┌──────────┐  ┌──────────┐  ┌─────────────────────┐   │
│  │Inventory │  │  Dealer  │  │  Simulation Panel   │   │
│  │ Context  │  │ Context  │  │  (Observability Lab) │   │
│  └──────────┘  └──────────┘  └─────────────────────┘   │
└─────────────────────────────────────────────────────────┘
```

### 1.3 Kullanıcı Rolleri

| Rol | İzinler |
|-----|---------|
| `super_admin` | Her şey |
| `admin` | Sipariş onay, raporlar, kullanıcı yönetimi |
| `dealer` | Sipariş oluşturma, ürün listeleme, fatura görüntüleme |
| `supplier` | Ürün ve stok yönetimi |
| `warehouse` | Stok güncelleme, kargo yönetimi |

---

## 2. Mimari Kararlar ve Design Patterns

### 2.1 Kullanılacak Pattern'lar

**Repository Pattern**
```
Her domain entity için interface + Eloquent implementasyonu.
Test'te mock edilebilir. DB değişiminde sadece implementasyon değişir.

Örnek:
  Contracts/Repositories/OrderRepositoryInterface.php
  Repositories/Eloquent/EloquentOrderRepository.php
```

**Service Layer (Domain Service)**
```
İş mantığı controller'da değil, service sınıflarında.
Controller: HTTP → Service → Repository → DB
Servisler birbirini inject eder, domain event fırlatır.

Örnek:
  Services/Order/OrderCreationService.php
  Services/Payment/PaymentProcessingService.php
  Services/Inventory/StockReservationService.php
```

**CQRS (Command/Query Separation)**
```
Yazma işlemleri → Command → CommandHandler
Okuma işlemleri → Query → QueryHandler

Örnek:
  Commands/Order/CreateOrderCommand.php
  Commands/Order/CreateOrderHandler.php
  Queries/Order/GetOrderListQuery.php
  Queries/Order/GetOrderListHandler.php
```

**Domain Events + Observer**
```
İş olayları event ile yayınlanır. Bağımlılık tersine çevrilir.
OrderCreated → StockReserved, InvoiceQueued, NotificationQueued

Örnek:
  Events/Order/OrderCreated.php
  Events/Order/OrderStatusChanged.php
  Listeners/Order/ReserveStockOnOrderCreated.php
  Listeners/Order/QueueInvoiceOnOrderCreated.php
```

**DTO (Data Transfer Object)**
```
Layer'lar arası veri taşıma. array yerine typed object.
Validation output'u DTO olarak geçer.

Örnek:
  DTOs/Order/CreateOrderDTO.php
  DTOs/Product/ProductFilterDTO.php
```

**Pipeline Pattern (Laravel Pipeline)**
```
Sipariş oluşturma gibi karmaşık akışlar için.
Her pipe bir sorumluluk üstlenir.

Örnek:
  Pipelines/Order/
    ValidateCreditLimit.php
    CheckStockAvailability.php
    ApplyDealerDiscount.php
    CreateOrderRecord.php
    ReserveStock.php
    DispatchOrderJobs.php
```

**Strategy Pattern**
```
Ödeme yöntemleri, kargo hesaplama, indirim kuralları.

Örnek:
  Contracts/Payment/PaymentGatewayInterface.php
  Services/Payment/Gateways/IyzicoGateway.php
  Services/Payment/Gateways/StripeGateway.php
  Services/Payment/Gateways/WireTransferGateway.php
```

**Decorator Pattern**
```
Servis metodlarını sarmak için: caching, logging, circuit breaker.

Örnek:
  Services/Catalog/CachedProductService.php  → ProductService'i sarar
  (Redis cache + fallback + MetricsCollector::cacheAccess() çağrısı)
```

### 2.2 Kod Tekrarını Önleyen Yapılar

```php
// app/Http/Controllers/Api/V1/BaseApiController.php
// Tüm API controller'larının extend ettiği base.
// Standart response format, pagination, error handling burada.

abstract class BaseApiController
{
    protected function success(mixed $data, int $status = 200): JsonResponse
    protected function paginated(LengthAwarePaginator $paginator, string $resource): JsonResponse
    protected function created(mixed $data): JsonResponse
    protected function noContent(): JsonResponse
    protected function error(string $message, int $status, array $errors = []): JsonResponse
}
```

```php
// app/Http/Resources/BaseResource.php
// Tüm API Resource'ların base'i.
// correlation_id ve trace_id'yi her response'a ekler.

abstract class BaseResource extends JsonResource
{
    public function with(Request $request): array
    {
        return [
            'meta' => [
                'correlation_id' => app('correlation_id'),
                'timestamp'      => now()->toIso8601String(),
            ],
        ];
    }
}
```

```php
// app/Traits/HasObservability.php
// Servis sınıfları için. Log + Metric yazımını standartlaştırır.

trait HasObservability
{
    protected function logOperationStart(string $operation, array $context = []): void
    protected function logOperationSuccess(string $operation, array $context = []): void
    protected function logOperationFailure(string $operation, \Throwable $e, array $context = []): void
    protected function measureOperation(string $name, callable $operation): mixed
    // → CircuitBreaker + MetricsCollector::httpRequest benzeri ölçüm
}
```

---

## 3. Dizin Yapısı

```
app/
├── Console/
│   └── Commands/
│       ├── LoadSimulator.php              # Mevcut — kullan
│       ├── LogArchiveCommand.php          # Mevcut — kullan
│       ├── LogPruneCommand.php            # Mevcut — kullan
│       ├── LogRetentionReport.php         # Mevcut — kullan
│       └── SeedDemoData.php              # YENİ — demo veri
│
├── Domain/                               # YENİ — Domain katmanı
│   ├── Catalog/
│   │   ├── Models/
│   │   │   ├── Product.php
│   │   │   ├── Category.php
│   │   │   └── ProductVariant.php
│   │   ├── Events/
│   │   │   ├── ProductCreated.php
│   │   │   └── ProductStockChanged.php
│   │   └── ValueObjects/
│   │       ├── Price.php                 # Money value object (amount + currency)
│   │       └── SKU.php
│   │
│   ├── Order/
│   │   ├── Models/
│   │   │   ├── Order.php
│   │   │   ├── OrderItem.php
│   │   │   └── OrderStatusHistory.php
│   │   ├── Events/
│   │   │   ├── OrderCreated.php
│   │   │   ├── OrderStatusChanged.php
│   │   │   ├── OrderCancelled.php
│   │   │   └── OrderShipped.php
│   │   ├── States/                       # State Machine
│   │   │   ├── OrderStateMachine.php
│   │   │   ├── PendingState.php
│   │   │   ├── ConfirmedState.php
│   │   │   ├── ProcessingState.php
│   │   │   ├── ShippedState.php
│   │   │   └── CancelledState.php
│   │   └── Enums/
│   │       └── OrderStatus.php
│   │
│   ├── Payment/
│   │   ├── Models/
│   │   │   ├── Payment.php
│   │   │   └── Invoice.php
│   │   ├── Events/
│   │   │   ├── PaymentProcessed.php
│   │   │   └── PaymentFailed.php
│   │   └── Enums/
│   │       └── PaymentStatus.php
│   │
│   ├── Inventory/
│   │   ├── Models/
│   │   │   ├── Stock.php
│   │   │   └── StockMovement.php
│   │   └── Events/
│   │       ├── StockReserved.php
│   │       └── StockReleased.php
│   │
│   └── Dealer/
│       ├── Models/
│       │   ├── Dealer.php
│       │   ├── DealerCreditAccount.php
│       │   └── DealerPriceGroup.php
│       └── Events/
│           └── CreditLimitExceeded.php
│
├── Application/                          # YENİ — Use Case katmanı (CQRS)
│   ├── Commands/
│   │   ├── Order/
│   │   │   ├── CreateOrderCommand.php
│   │   │   ├── CreateOrderHandler.php
│   │   │   ├── CancelOrderCommand.php
│   │   │   └── CancelOrderHandler.php
│   │   ├── Payment/
│   │   │   ├── ProcessPaymentCommand.php
│   │   │   └── ProcessPaymentHandler.php
│   │   └── Inventory/
│   │       ├── ReserveStockCommand.php
│   │       └── ReserveStockHandler.php
│   │
│   └── Queries/
│       ├── Order/
│       │   ├── GetOrderListQuery.php
│       │   └── GetOrderListHandler.php
│       ├── Catalog/
│       │   ├── GetProductListQuery.php
│       │   └── GetProductListHandler.php
│       └── Dashboard/
│           ├── GetDealerDashboardQuery.php
│           └── GetDealerDashboardHandler.php
│
├── Infrastructure/                       # YENİ — Dış dünya bağlantıları
│   ├── Repositories/
│   │   ├── Contracts/
│   │   │   ├── OrderRepositoryInterface.php
│   │   │   ├── ProductRepositoryInterface.php
│   │   │   ├── DealerRepositoryInterface.php
│   │   │   └── StockRepositoryInterface.php
│   │   └── Eloquent/
│   │       ├── EloquentOrderRepository.php
│   │       ├── EloquentProductRepository.php
│   │       ├── EloquentDealerRepository.php
│   │       └── EloquentStockRepository.php
│   │
│   └── Services/                         # External service adaptörler
│       ├── Payment/
│       │   ├── PaymentGatewayInterface.php
│       │   ├── IyzicoGateway.php
│       │   └── MockPaymentGateway.php    # Test + simülasyon
│       ├── Notification/
│       │   ├── NotificationServiceInterface.php
│       │   └── SlackNotificationService.php
│       └── Shipping/
│           ├── ShippingCalculatorInterface.php
│           └── FlatRateShippingCalculator.php
│
├── Http/
│   ├── Controllers/
│   │   └── Api/
│   │       └── V1/
│   │           ├── BaseApiController.php
│   │           ├── AuthController.php
│   │           ├── ProductController.php
│   │           ├── CategoryController.php
│   │           ├── OrderController.php
│   │           ├── PaymentController.php
│   │           ├── DealerController.php
│   │           ├── InventoryController.php
│   │           ├── ReportController.php
│   │           └── Simulation/
│   │               └── SimulationController.php   # YENİ — Simülasyon paneli
│   │
│   ├── Requests/
│   │   ├── Order/
│   │   │   ├── CreateOrderRequest.php
│   │   │   └── UpdateOrderStatusRequest.php
│   │   ├── Product/
│   │   │   ├── CreateProductRequest.php
│   │   │   └── ProductFilterRequest.php
│   │   └── Simulation/
│   │       └── TriggerSimulationRequest.php
│   │
│   └── Resources/
│       ├── BaseResource.php
│       ├── Order/
│       │   ├── OrderResource.php
│       │   └── OrderCollection.php
│       ├── Product/
│       │   ├── ProductResource.php
│       │   └── ProductCollection.php
│       └── Dealer/
│           └── DealerResource.php
│
├── Jobs/
│   ├── Order/
│   │   ├── ProcessOrderJob.php           # Mevcut seniorlevel job'u → ADAPT ET
│   │   ├── GenerateInvoiceJob.php
│   │   └── SendOrderConfirmationJob.php
│   ├── Payment/
│   │   └── ProcessPaymentJob.php
│   └── Inventory/
│       └── UpdateStockJob.php
│
├── Listeners/
│   ├── Order/
│   │   ├── ReserveStockOnOrderCreated.php
│   │   ├── QueueInvoiceOnOrderCreated.php
│   │   └── NotifyDealerOnStatusChange.php
│   └── Payment/
│       └── UpdateOrderOnPaymentProcessed.php
│
├── Pipelines/
│   └── Order/
│       ├── ValidateCreditLimit.php
│       ├── CheckStockAvailability.php
│       ├── ApplyDealerDiscount.php
│       ├── CreateOrderRecord.php
│       ├── ReserveStock.php
│       └── DispatchOrderJobs.php
│
├── DTOs/
│   ├── Order/
│   │   ├── CreateOrderDTO.php
│   │   └── OrderItemDTO.php
│   ├── Product/
│   │   └── ProductFilterDTO.php
│   └── Payment/
│       └── PaymentResultDTO.php
│
├── Traits/
│   └── HasObservability.php              # Service sınıfları için
│
│   # Aşağıdakiler seniorlevel'den AYNEN taşınır:
├── Exceptions/
│   ├── CircuitBreaker.php                # TAŞI
│   └── ExceptionContext.php             # TAŞI
├── Logging/
│   ├── JsonFormatter.php                 # TAŞI
│   ├── CustomizeLogger.php               # TAŞI
│   ├── LogPolicy.php                     # TAŞI
│   ├── AlertManager.php                  # TAŞI
│   ├── RetentionPolicy.php               # TAŞI
│   └── TelescopeTagging.php              # TAŞI
├── Metrics/
│   └── MetricsCollector.php             # TAŞI
├── Queue/
│   ├── ObservableJob.php                 # TAŞI
│   └── JobObserver.php                   # TAŞI
└── Tracing/
    ├── TraceContext.php                   # TAŞI
    └── TraceManager.php                   # TAŞI
```

---

## 4. Domain Modelleri ve Veritabanı

### 4.1 Migration Sırası ve Tablolar

```sql
-- 1. users (Laravel default + roller)
ALTER TABLE users ADD COLUMN role ENUM('super_admin','admin','dealer','supplier','warehouse');
ALTER TABLE users ADD COLUMN dealer_id BIGINT UNSIGNED NULL;

-- 2. dealers (Bayi profili)
CREATE TABLE dealers (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(255) NOT NULL,
    tax_number    VARCHAR(20)  NOT NULL UNIQUE,
    credit_limit  DECIMAL(15,2) NOT NULL DEFAULT 0,
    used_credit   DECIMAL(15,2) NOT NULL DEFAULT 0,
    price_group   ENUM('standard','premium','vip') DEFAULT 'standard',
    status        ENUM('active','suspended','pending') DEFAULT 'pending',
    created_at    TIMESTAMP,
    updated_at    TIMESTAMP,
    -- INDEX: status, price_group
);

-- 3. categories
CREATE TABLE categories (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parent_id  BIGINT UNSIGNED NULL REFERENCES categories(id),
    name       VARCHAR(255) NOT NULL,
    slug       VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP,
    updated_at TIMESTAMP
);

-- 4. products
CREATE TABLE products (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id  BIGINT UNSIGNED NOT NULL REFERENCES categories(id),
    supplier_id  BIGINT UNSIGNED NOT NULL REFERENCES users(id),
    sku          VARCHAR(100) NOT NULL UNIQUE,
    name         VARCHAR(255) NOT NULL,
    description  TEXT,
    base_price   DECIMAL(15,4) NOT NULL,
    currency     CHAR(3) DEFAULT 'TRY',
    unit         VARCHAR(20) DEFAULT 'piece',
    min_quantity INT UNSIGNED DEFAULT 1,
    status       ENUM('active','inactive','discontinued') DEFAULT 'active',
    created_at   TIMESTAMP,
    updated_at   TIMESTAMP,
    deleted_at   TIMESTAMP NULL,  -- SoftDeletes
    -- INDEX: category_id, supplier_id, sku, status
);

-- 5. product_price_groups (Bayi grubuna göre fiyat)
CREATE TABLE product_price_groups (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id  BIGINT UNSIGNED NOT NULL REFERENCES products(id),
    price_group ENUM('standard','premium','vip') NOT NULL,
    price       DECIMAL(15,4) NOT NULL,
    -- UNIQUE: product_id + price_group
);

-- 6. stocks
CREATE TABLE stocks (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id   BIGINT UNSIGNED NOT NULL REFERENCES products(id) UNIQUE,
    quantity     INT NOT NULL DEFAULT 0,
    reserved     INT NOT NULL DEFAULT 0,   -- Siparişteki miktar
    updated_at   TIMESTAMP
    -- available = quantity - reserved (computed, index yok, uygulama hesaplar)
);

-- 7. stock_movements (Stok hareket logu)
CREATE TABLE stock_movements (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id  BIGINT UNSIGNED NOT NULL REFERENCES products(id),
    order_id    BIGINT UNSIGNED NULL,
    type        ENUM('in','out','reserve','release','adjustment') NOT NULL,
    quantity    INT NOT NULL,
    note        VARCHAR(500),
    created_at  TIMESTAMP
    -- INDEX: product_id, order_id, type, created_at
);

-- 8. orders
CREATE TABLE orders (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_number    VARCHAR(50) NOT NULL UNIQUE,  -- ORD-2026-000001
    dealer_id       BIGINT UNSIGNED NOT NULL REFERENCES dealers(id),
    created_by      BIGINT UNSIGNED NOT NULL REFERENCES users(id),
    status          ENUM('pending','confirmed','processing','shipped','delivered','cancelled') DEFAULT 'pending',
    subtotal        DECIMAL(15,4) NOT NULL,
    discount_amount DECIMAL(15,4) NOT NULL DEFAULT 0,
    tax_amount      DECIMAL(15,4) NOT NULL DEFAULT 0,
    total_amount    DECIMAL(15,4) NOT NULL,
    currency        CHAR(3) DEFAULT 'TRY',
    notes           TEXT NULL,
    correlation_id  VARCHAR(36) NULL,  -- ← HTTP correlation_id — hangi request'ten geldi
    trace_id        VARCHAR(32) NULL,  -- ← Distributed trace
    created_at      TIMESTAMP,
    updated_at      TIMESTAMP,
    -- INDEX: dealer_id, status, order_number, correlation_id, created_at
);

-- 9. order_items
CREATE TABLE order_items (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    BIGINT UNSIGNED NOT NULL REFERENCES orders(id),
    product_id  BIGINT UNSIGNED NOT NULL REFERENCES products(id),
    quantity    INT UNSIGNED NOT NULL,
    unit_price  DECIMAL(15,4) NOT NULL,
    total_price DECIMAL(15,4) NOT NULL,
    -- INDEX: order_id, product_id
);

-- 10. order_status_histories (Durum geçiş logu)
CREATE TABLE order_status_histories (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    BIGINT UNSIGNED NOT NULL REFERENCES orders(id),
    from_status VARCHAR(30) NULL,
    to_status   VARCHAR(30) NOT NULL,
    changed_by  BIGINT UNSIGNED NULL REFERENCES users(id),
    note        TEXT NULL,
    created_at  TIMESTAMP
);

-- 11. payments
CREATE TABLE payments (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id         BIGINT UNSIGNED NOT NULL REFERENCES orders(id),
    gateway          ENUM('iyzico','stripe','wire_transfer','mock') NOT NULL,
    amount           DECIMAL(15,4) NOT NULL,
    currency         CHAR(3) DEFAULT 'TRY',
    status           ENUM('pending','processing','succeeded','failed','refunded') DEFAULT 'pending',
    gateway_ref      VARCHAR(255) NULL,    -- Dış servisin transaction ID'si
    failure_reason   TEXT NULL,
    correlation_id   VARCHAR(36) NULL,     -- ← Hangi request'ten ödendi
    processed_at     TIMESTAMP NULL,
    created_at       TIMESTAMP,
    updated_at       TIMESTAMP
);

-- 12. invoices
CREATE TABLE invoices (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id       BIGINT UNSIGNED NOT NULL REFERENCES orders(id),
    invoice_number VARCHAR(50) NOT NULL UNIQUE,  -- INV-2026-000001
    amount         DECIMAL(15,4) NOT NULL,
    issued_at      TIMESTAMP NOT NULL,
    due_date       DATE NOT NULL,
    pdf_path       VARCHAR(500) NULL,
    created_at     TIMESTAMP
);
```

### 4.2 Model İlişkileri

```php
// app/Domain/Order/Models/Order.php

class Order extends Model
{
    use SoftDeletes, HasFactory;

    protected $fillable = [
        'order_number', 'dealer_id', 'created_by',
        'status', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
        'currency', 'notes', 'correlation_id', 'trace_id',
    ];

    // İlişkiler
    public function dealer(): BelongsTo   { return $this->belongsTo(Dealer::class); }
    public function items(): HasMany      { return $this->hasMany(OrderItem::class); }
    public function payment(): HasOne     { return $this->hasOne(Payment::class); }
    public function invoice(): HasOne     { return $this->hasOne(Invoice::class); }
    public function statusHistory(): HasMany { return $this->hasMany(OrderStatusHistory::class); }

    // State machine
    public function stateMachine(): OrderStateMachine { return new OrderStateMachine($this); }

    // Scope'lar
    public function scopeForDealer(Builder $q, int $dealerId): Builder
    {
        return $q->where('dealer_id', $dealerId);
    }

    public function scopeByCorrelation(Builder $q, string $correlationId): Builder
    {
        return $q->where('correlation_id', $correlationId);
    }
}
```

### 4.3 Order State Machine

```php
// app/Domain/Order/States/OrderStateMachine.php

class OrderStateMachine
{
    private const TRANSITIONS = [
        'pending'    => ['confirmed', 'cancelled'],
        'confirmed'  => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped'    => ['delivered'],
        'delivered'  => [],
        'cancelled'  => [],
    ];

    public function __construct(private Order $order) {}

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::TRANSITIONS[$this->order->status] ?? []);
    }

    public function transitionTo(string $newStatus, ?int $changedBy = null, ?string $note = null): void
    {
        if (! $this->canTransitionTo($newStatus)) {
            throw new InvalidOrderTransitionException(
                from: $this->order->status,
                to: $newStatus,
            );
        }

        $oldStatus = $this->order->status;

        DB::transaction(function () use ($newStatus, $oldStatus, $changedBy, $note) {
            $this->order->update(['status' => $newStatus]);

            $this->order->statusHistory()->create([
                'from_status' => $oldStatus,
                'to_status'   => $newStatus,
                'changed_by'  => $changedBy,
                'note'        => $note,
            ]);
        });

        // Domain event fırlat
        event(new OrderStatusChanged($this->order, $oldStatus, $newStatus));

        Log::info('order.status_changed', [
            'order_id'   => $this->order->id,
            'from'       => $oldStatus,
            'to'         => $newStatus,
            'changed_by' => $changedBy,
        ]);
    }
}
```

---

## 5. Servis Katmanı Tasarımı

### 5.1 Sipariş Oluşturma — Pipeline

```php
// app/Application/Commands/Order/CreateOrderHandler.php

class CreateOrderHandler
{
    use HasObservability;

    public function __construct(
        private readonly OrderRepositoryInterface   $orders,
        private readonly DealerRepositoryInterface  $dealers,
        private readonly StockRepositoryInterface   $stocks,
    ) {}

    public function handle(CreateOrderCommand $command): Order
    {
        $this->logOperationStart('order.create', [
            'dealer_id'  => $command->dealerId,
            'item_count' => count($command->items),
        ]);

        return $this->measureOperation('order.create', function () use ($command) {
            return app(Pipeline::class)
                ->send($command)
                ->through([
                    ValidateCreditLimit::class,
                    CheckStockAvailability::class,
                    ApplyDealerDiscount::class,
                    CreateOrderRecord::class,
                    ReserveStock::class,
                    DispatchOrderJobs::class,
                ])
                ->thenReturn();
        });
    }
}
```

### 5.2 Ödeme Servisi — Circuit Breaker + Strategy

```php
// app/Application/Commands/Payment/ProcessPaymentHandler.php

class ProcessPaymentHandler
{
    use HasObservability;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly OrderRepositoryInterface $orders,
    ) {}

    public function handle(ProcessPaymentCommand $command): PaymentResultDTO
    {
        $order = $this->orders->findOrFail($command->orderId);

        // Circuit Breaker ödeme gateway'ini korur
        $result = CircuitBreaker::call(
            service: 'payment-gateway',
            operation: fn() => $this->gateway->charge(
                amount:      $order->total_amount,
                currency:    $order->currency,
                reference:   $order->order_number,
                metadata: [
                    'order_id'       => $order->id,
                    'dealer_id'      => $order->dealer_id,
                    'correlation_id' => app('correlation_id'),
                ],
            ),
        );

        // Ödeme kaydı
        $payment = Payment::create([
            'order_id'       => $order->id,
            'gateway'        => $command->gateway,
            'amount'         => $order->total_amount,
            'currency'       => $order->currency,
            'status'         => $result->success ? 'succeeded' : 'failed',
            'gateway_ref'    => $result->transactionId,
            'failure_reason' => $result->failureReason,
            'correlation_id' => app('correlation_id'),
            'processed_at'   => now(),
        ]);

        MetricsCollector::queueJob(
            jobClass:   'PaymentProcessing',
            queue:      'payments',
            status:     $result->success ? 'processed' : 'failed',
            durationMs: $result->durationMs,
        );

        event(new PaymentProcessed($order, $payment, $result));

        return $result;
    }
}
```

### 5.3 HasObservability Trait

```php
// app/Traits/HasObservability.php

trait HasObservability
{
    protected function logOperationStart(string $operation, array $context = []): void
    {
        Log::info("{$operation}.started", array_merge($context, [
            'correlation_id' => app('correlation_id'),
        ]));
    }

    protected function logOperationSuccess(string $operation, array $context = []): void
    {
        Log::info("{$operation}.completed", $context);
    }

    protected function logOperationFailure(string $operation, \Throwable $e, array $context = []): void
    {
        $level   = LogPolicy::levelForException($e);
        $ctx     = ExceptionContext::build($e, request(), $level);

        Log::log($level, "{$operation}.failed", array_merge($ctx, $context));
        AlertManager::notify($level, "{$operation} failed: {$e->getMessage()}", $ctx);
        MetricsCollector::exception(get_class($e), $operation);
    }

    protected function measureOperation(string $name, callable $fn): mixed
    {
        $start = microtime(true);
        try {
            $result = $fn();
            $this->logOperationSuccess($name, [
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
            ]);
            return $result;
        } catch (\Throwable $e) {
            $this->logOperationFailure($name, $e, [
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
            ]);
            throw $e;
        }
    }
}
```

---

## 6. API Tasarımı (RESTful + Versioning)

### 6.1 Route Yapısı

```php
// routes/api.php

Route::prefix('v1')->name('v1.')->group(function () {

    // ── Public ──────────────────────────────────────────────────────────────
    Route::post('auth/login',  [AuthController::class, 'login']);
    Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    // ── Authenticated ────────────────────────────────────────────────────────
    Route::middleware('auth:sanctum')->group(function () {

        // Catalog
        Route::apiResource('products',   ProductController::class);
        Route::apiResource('categories', CategoryController::class);

        // Orders
        Route::apiResource('orders', OrderController::class)->only(['index','show','store']);
        Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus'])
             ->middleware('role:admin,super_admin');
        Route::post('orders/{order}/cancel',  [OrderController::class, 'cancel']);

        // Payments
        Route::post('orders/{order}/pay', [PaymentController::class, 'process']);

        // Dealer
        Route::get('dealer/dashboard', [DealerController::class, 'dashboard']);
        Route::get('dealer/credit',    [DealerController::class, 'credit']);

        // Inventory (warehouse + admin)
        Route::middleware('role:warehouse,admin,super_admin')->group(function () {
            Route::get ('inventory',                     [InventoryController::class, 'index']);
            Route::patch('inventory/{product}/stock',   [InventoryController::class, 'updateStock']);
        });

        // Reports (admin)
        Route::middleware('role:admin,super_admin')->group(function () {
            Route::get('reports/sales',   [ReportController::class, 'sales']);
            Route::get('reports/dealers', [ReportController::class, 'dealers']);
        });

        // ── Simülasyon Paneli ────────────────────────────────────────────────
        // SADECE local/staging ortamda aktif
        Route::middleware('simulation.only')->prefix('simulation')->group(function () {
            Route::get ('/',                        [SimulationController::class, 'index']);
            Route::post('trigger/{scenario}',       [SimulationController::class, 'trigger']);
            Route::post('inject-error/{type}',      [SimulationController::class, 'injectError']);
            Route::get ('correlation/{id}/trace',   [SimulationController::class, 'traceCorrelation']);
            Route::post('circuit-breaker/{action}', [SimulationController::class, 'circuitBreaker']);
            Route::get ('metrics/snapshot',         [SimulationController::class, 'metricsSnapshot']);
        });
    });
});
```

### 6.2 Standart Response Formatı

```json
// Başarılı tekil kayıt
{
  "data": {
    "id": 42,
    "order_number": "ORD-2026-000042",
    "status": "confirmed",
    "total_amount": "1250.00",
    "currency": "TRY"
  },
  "meta": {
    "correlation_id": "a1b2-c3d4-e5f6",
    "timestamp": "2026-03-02T10:00:00+03:00"
  }
}

// Hata response
{
  "error": {
    "code": "CREDIT_LIMIT_EXCEEDED",
    "message": "Kredi limitiniz yetersiz.",
    "details": {
      "available_credit": "500.00",
      "required_credit": "1250.00"
    }
  },
  "meta": {
    "correlation_id": "a1b2-c3d4-e5f6",
    "timestamp": "2026-03-02T10:00:00+03:00"
  }
}
```

---

## 7. Queue & Job Sistemi

### 7.1 Queue Konfigürasyonu

```php
// config/queue.php — bağlantı: Redis (production) / database (local)

// Kuyruklar ve öncelikleri:
// high     → Ödeme işlemleri
// default  → Sipariş işlemleri
// low      → Bildirimler, raporlar, fatura üretimi
// emails   → E-posta

// Worker başlatma (farklı öncelikler için ayrı worker'lar):
// php artisan queue:work redis --queue=high,default --tries=3
// php artisan queue:work redis --queue=low,emails --tries=5
```

### 7.2 Observable Job Şablonu

```php
// app/Jobs/Order/GenerateInvoiceJob.php

class GenerateInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use ObservableJob; // ← Correlation ID + Trace propagasyonu

    public int $tries   = 3;
    public int $backoff = 30;
    public int $timeout = 120;

    public function __construct(
        public readonly int $orderId,
    ) {
        $this->captureContext(); // ← HTTP context'ini serialize et
    }

    public function handle(): void
    {
        $this->initObservability(); // ← Log::withContext() restore et

        // Bundan sonraki TÜM loglar correlation_id ve trace_id taşır
        Log::info('invoice.generation.started', ['order_id' => $this->orderId]);

        try {
            $order = Order::with(['items', 'dealer', 'payment'])->findOrFail($this->orderId);

            $invoice = app(InvoiceGeneratorService::class)->generate($order);

            $this->recordJobSuccess([
                'order_id'       => $this->orderId,
                'invoice_number' => $invoice->invoice_number,
            ]);

        } catch (\Throwable $e) {
            $isRetryable = ! $e instanceof \InvalidArgumentException;

            if ($isRetryable && $this->job?->attempts() < $this->tries) {
                $this->recordJobRetry($e, ['order_id' => $this->orderId]);
            } else {
                $this->recordJobFailure($e, ['order_id' => $this->orderId]);
            }

            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('invoice.generation.permanently_failed', [
            'order_id'        => $this->orderId,
            'exception_class' => get_class($e),
            'action_required' => 'manual_invoice_generation',
        ]);
    }
}
```

---

## 8. Observability Entegrasyonu — Her Katmanda

### 8.1 Correlation ID — Siparişe Yazılır

Her sipariş oluşturulduğunda mevcut HTTP request'in `correlation_id`'si ve `trace_id`'si  
`orders` tablosuna yazılır. Bu sayede:

- **Kibana'da** `correlation_id:"abc-123"` ile o sipariş ile ilgili TÜM logları tek sorguyla bulabilirsiniz
- Sipariş ID'si olmadan bile hata oluştuğunda sorunun kaynağını takip edebilirsiniz

```php
// app/Pipelines/Order/CreateOrderRecord.php

class CreateOrderRecord
{
    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        $command->order = Order::create([
            // ... diğer alanlar
            'correlation_id' => app('correlation_id'),         // ← HTTP request'ten
            'trace_id'       => app(TraceManager::class)
                                    ->getContext()
                                    ?->traceId,                // ← W3C trace
        ]);

        return $next($command);
    }
}
```

### 8.2 Her HTTP Request'te Otomatik Çalışan Şeyler

`bootstrap/app.php`'de tanımlı middleware zinciri sayesinde ek kod yazmadan:

```
Her request'te otomatik:
├── CorrelationId MW   → UUID üret / X-Correlation-ID header'dan al
├── TraceRequest MW    → W3C traceparent parse / yeni trace başlat
├── RequestMetrics MW  → süre ölç → MetricsCollector::httpRequest()
│                         → laravel_http_requests_total++
│                         → laravel_http_request_duration_ms.observe()
└── DB::listen()       → Her sorgu → MetricsCollector::dbQuery()
                          → laravel_db_query_duration_ms.observe()
                          → Yavaş sorgu (>100ms) → Log::warning()
```

### 8.3 Kibana'da Hata Debugging Akışı

```
1. Kullanıcı "siparişim oluşmadı" der
2. Response header'dan X-Correlation-ID değerini al: "a1b2-c3d4"
3. Kibana → Discover → Filtre: correlation_id:"a1b2-c3d4"
4. Tüm log zinciri görünür:
   - http.request (hangi endpoint)
   - order.create.started
   - HATA: credit_limit_exceeded (bu satırda tüm context var)
   - http.request (500, ne kadar sürdü)
5. Log satırındaki exception_id ve fingerprint ile benzer hataları say
6. order_id varsa: orders tablosunda correlation_id ile kaydı bul
```

### 8.4 Grafana Dashboard Panelleri

```
Panel 1: HTTP İstekler (RED Method)
  PromQL: rate(laravel_http_requests_total[5m])
  
Panel 2: Hata Oranı
  PromQL: rate(laravel_http_requests_total{status_group="5xx"}[5m])
            / rate(laravel_http_requests_total[5m]) * 100

Panel 3: Yanıt Süresi p95
  PromQL: histogram_quantile(0.95, rate(laravel_http_request_duration_ms_bucket[5m]))

Panel 4: Sipariş İşleme Throughput
  PromQL: rate(laravel_queue_jobs_total{job=~".*Order.*"}[5m])

Panel 5: Ödeme Başarı/Başarısızlık Oranı
  PromQL: rate(laravel_queue_jobs_total{job=~".*Payment.*", status="failed"}[5m])

Panel 6: Circuit Breaker Durumları
  PromQL: laravel_circuit_breaker_state
  (0=yeşil/closed, 1=kırmızı/open, 2=sarı/half_open)

Panel 7: Queue Derinliği
  PromQL: laravel_queue_depth

Panel 8: DB Yavaş Sorgu Sayısı
  PromQL: rate(laravel_db_slow_queries_total[5m])
```

---

## 9. Simülasyon Paneli

### 9.1 SimulationController

```php
// app/Http/Controllers/Api/V1/Simulation/SimulationController.php

class SimulationController extends BaseApiController
{
    // GET /api/v1/simulation
    // Mevcut sistemin durumunu göster
    public function index(): JsonResponse
    {
        return $this->success([
            'circuit_breakers' => [
                'payment-gateway' => CircuitBreaker::status('payment-gateway'),
                'notification'    => CircuitBreaker::status('notification'),
                'shipping-api'    => CircuitBreaker::status('shipping-api'),
            ],
            'metrics_snapshot' => [
                'total_requests'   => ..., // APCu'dan
                'error_rate'       => ...,
                'avg_response_ms'  => ...,
            ],
            'queue_depths' => [
                'high'    => Queue::size('high'),
                'default' => Queue::size('default'),
                'low'     => Queue::size('low'),
            ],
            'available_scenarios' => self::SCENARIOS,
        ]);
    }

    // POST /api/v1/simulation/trigger/{scenario}
    // Senaryo çalıştır
    public function trigger(string $scenario, TriggerSimulationRequest $request): JsonResponse
    {
        // Senaryolar:
        // happy_path           → Başarılı sipariş akışı
        // payment_failure      → Ödeme gateway hatası (circuit breaker tetikle)
        // stock_shortage       → Stok yetersizliği
        // credit_exceeded      → Kredi limiti aşımı
        // slow_db_query        → Yavaş sorgu simülasyonu
        // high_load            → 50 eşzamanlı sipariş
        // cascade_failure      → Birden fazla servis hatası
    }

    // POST /api/v1/simulation/inject-error/{type}
    // Bilerek hata fırlat
    public function injectError(string $type): JsonResponse
    {
        // Tipler:
        // validation_exception    → 422, LogPolicy → info seviyesi
        // runtime_exception       → 500, LogPolicy → error seviyesi
        // db_connection_lost      → PDOException → critical → Slack alert
        // payment_timeout         → ConnectionException → circuit breaker tetikler
        // authorization_failed    → 403, LogPolicy → warning
    }

    // GET /api/v1/simulation/correlation/{id}/trace
    // Bir correlation_id için tüm log zincirini göster
    public function traceCorrelation(string $correlationId): JsonResponse
    {
        // orders tablosunda bu correlation_id ile kayıtları bul
        $orders = Order::byCorrelation($correlationId)->get();

        // Elasticsearch'te bu correlation_id'ye ait log sayısını getir
        $logCount = $this->elasticsearchService->countByCorrelation($correlationId);

        return $this->success([
            'correlation_id' => $correlationId,
            'orders_found'   => $orders->count(),
            'orders'         => OrderResource::collection($orders),
            'log_count'      => $logCount,
            'kibana_url'     => "http://localhost:5601/app/discover#?_q=(query:(match_phrase:(correlation_id:'{$correlationId}')))",
        ]);
    }

    // POST /api/v1/simulation/circuit-breaker/{action}
    // circuit breaker'ı manuel kontrol et
    public function circuitBreaker(string $action, Request $request): JsonResponse
    {
        $service = $request->input('service', 'payment-gateway');
        $cb      = new CircuitBreaker($service);

        match ($action) {
            'open'  => $cb->forceOpen(),   // Tüm çağrıları engelle
            'close' => $cb->forceClose(),  // Sıfırla
            'reset' => $cb->reset(),
        };

        return $this->success([
            'service' => $service,
            'action'  => $action,
            'status'  => CircuitBreaker::status($service),
        ]);
    }
}
```

### 9.2 Senaryolar

```
Senaryo: happy_path
─────────────────
1. Demo bayi ile login
2. Ürün listesini çek (cache hit/miss loglanır)
3. Sipariş oluştur (tüm pipeline adımları loglanır)
4. Ödeme işle (mock gateway başarılı döner)
5. Fatura oluşturma job'u kuyruğa girer
6. Kibana'da correlation_id ile tüm zinciri gör

Senaryo: payment_failure
────────────────────────
1. MockPaymentGateway'i "fail" moduna al
2. 5 sipariş dene → 5 ödeme hatası
3. CircuitBreaker açılır (threshold=5)
4. 6. deneyde: "Circuit breaker is OPEN" hatası (çağrı bile yapılmaz)
5. Grafana'da: circuit_breaker_state gauge = 1 (open/kırmızı)
6. AlertManager CRITICAL alert fırlatır (Slack/log)
7. 60sn bekle → HALF-OPEN → 1 başarılı çağrı → CLOSED

Senaryo: cascade_failure
────────────────────────
1. DB bağlantısını kes (env ile simulate)
2. PDOException → LogPolicy → 'critical' → AlertManager → Slack
3. Aynı anda ödeme gateway'i de hata ver
4. Circuit breaker açılır
5. Queue'daki job'lar retry'a başlar
6. Grafana'da: error_rate spike, queue_depth artış, circuit_breaker=open
7. Kibana'da: tüm hataları fingerprint ile grupla

Senaryo: slow_db_query
───────────────────────
1. Kasıtlı N+1 sorgusu çalıştır
2. DB::listen() → 100ms+ → MetricsCollector::dbQuery() → slow_queries_total++
3. Log::warning('db.slow_query', ['query' => ..., 'duration_ms' => 850])
4. Grafana'da: slow_query_rate panel spike
```

---

## 10. Docker Altyapısı — MySQL + Redis Eklentisi

### 10.1 Mevcut `docker/docker-compose.yml`'a Eklenecek Servisler

```yaml
# Mevcut docker-compose.yml'ın sonuna ekle (services bloğu içine):

  # ──────────────────────────────────────────────────────────────────
  # MySQL 8 — Ana Veritabanı
  # ──────────────────────────────────────────────────────────────────
  mysql:
    image: mysql:8.0
    container_name: b2b_mysql
    environment:
      MYSQL_ROOT_PASSWORD: secret
      MYSQL_DATABASE: b2b_ecommerce
      MYSQL_USER: laravel
      MYSQL_PASSWORD: secret
    volumes:
      - mysql_data:/var/lib/mysql
      - ./mysql/init.sql:/docker-entrypoint-initdb.d/init.sql:ro
    ports:
      - "3306:3306"
    networks:
      - observability
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "localhost", "-u", "laravel", "-psecret"]
      interval: 10s
      timeout: 5s
      retries: 10
      start_period: 30s
    command:
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
      - --slow-query-log=1
      - --slow-query-log-file=/var/log/mysql/slow.log
      - --long-query-time=1   # 1sn üzeri sorgular slow log'a düşer

  # ──────────────────────────────────────────────────────────────────
  # Redis — Queue + Cache + Session
  # ──────────────────────────────────────────────────────────────────
  redis:
    image: redis:7.2-alpine
    container_name: b2b_redis
    command: redis-server --appendonly yes --requirepass secret
    volumes:
      - redis_data:/data
    ports:
      - "6379:6379"
    networks:
      - observability
    healthcheck:
      test: ["CMD", "redis-cli", "-a", "secret", "ping"]
      interval: 10s
      timeout: 5s
      retries: 5

# Volumes bloğuna ekle:
# mysql_data:
# redis_data:
```

### 10.2 Tüm Erişim Noktaları

| Servis | URL / Bağlantı | Giriş |
|--------|----------------|-------|
| **Grafana** | http://localhost:3000 | admin / admin |
| **Prometheus** | http://localhost:9090 | — |
| **Kibana** | http://localhost:5601 | — |
| **Elasticsearch** | http://localhost:9200 | — |
| **MySQL** | localhost:3306 | laravel / secret |
| **Redis** | localhost:6379 | secret |
| **Laravel API** | http://localhost:8888/api/v1 | JWT token |
| **Laravel `/metrics`** | http://localhost:8888/metrics | METRICS_TOKEN |
| **Telescope** | http://localhost:8888/telescope | — (local only) |

### 10.3 Servislerin Ayağa Kalkma Sırası

```
MySQL (healthy) ──┐
                   ├──► Laravel migrate + serve
Redis  (healthy) ──┘

Elasticsearch (healthy) ──► Kibana
                         └──► Filebeat

Prometheus ──► Grafana
```

---

## 11. Test Stratejisi

### 11.1 Test Piramidi

```
         ┌─────────────────┐
         │  E2E / Feature   │  az sayıda, kritik akışlar
         │      Tests       │  (sipariş oluşturma, ödeme)
         ├─────────────────┤
         │  Integration     │  orta sayıda, servis + repo
         │     Tests        │  (DB'ye gerçekten yazar)
         ├─────────────────┤
         │   Unit Tests     │  çok sayıda, hızlı
         │                  │  (domain logic, state machine, DTO)
         └─────────────────┘
```

### 11.2 Unit Test Örnekleri

```php
// tests/Unit/Domain/Order/OrderStateMachineTest.php

class OrderStateMachineTest extends TestCase
{
    /** @test */
    public function it_allows_valid_transitions(): void
    {
        $order = Order::factory()->make(['status' => 'pending']);
        $sm    = new OrderStateMachine($order);

        $this->assertTrue($sm->canTransitionTo('confirmed'));
        $this->assertTrue($sm->canTransitionTo('cancelled'));
        $this->assertFalse($sm->canTransitionTo('shipped')); // pending → shipped OLMAZ
    }

    /** @test */
    public function it_throws_on_invalid_transition(): void
    {
        $order = Order::factory()->make(['status' => 'delivered']);
        $sm    = new OrderStateMachine($order);

        $this->expectException(InvalidOrderTransitionException::class);
        $sm->transitionTo('cancelled'); // delivered → cancelled OLMAZ
    }
}

// tests/Unit/Domain/Dealer/CreditLimitTest.php

class CreditLimitTest extends TestCase
{
    /** @test */
    public function it_detects_insufficient_credit(): void
    {
        $dealer = Dealer::factory()->make([
            'credit_limit' => 1000.00,
            'used_credit'  => 800.00,
        ]);

        $this->assertFalse($dealer->hasEnoughCredit(300.00)); // 200 available, 300 needed
        $this->assertTrue($dealer->hasEnoughCredit(200.00));
        $this->assertTrue($dealer->hasEnoughCredit(199.99));
    }
}

// tests/Unit/Application/Commands/CreateOrderHandlerTest.php

class CreateOrderHandlerTest extends TestCase
{
    use MockeryTrait;

    /** @test */
    public function it_rejects_order_when_credit_exceeded(): void
    {
        $dealerRepo = Mockery::mock(DealerRepositoryInterface::class);
        $dealerRepo->shouldReceive('findOrFail')
                   ->andReturn(Dealer::factory()->make(['credit_limit' => 100, 'used_credit' => 100]));

        $handler = new CreateOrderHandler($this->app->make(OrderRepositoryInterface::class), $dealerRepo, ...);

        $this->expectException(CreditLimitExceededException::class);

        $handler->handle(new CreateOrderCommand(
            dealerId: 1,
            items:    [['product_id' => 1, 'quantity' => 5]],
        ));
    }
}
```

### 11.3 Integration Test Örnekleri

```php
// tests/Integration/Order/OrderCreationTest.php

class OrderCreationTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function complete_order_creation_pipeline_succeeds(): void
    {
        // Arrange
        $dealer  = Dealer::factory()->create(['credit_limit' => 5000, 'used_credit' => 0]);
        $user    = User::factory()->dealer()->create(['dealer_id' => $dealer->id]);
        $product = Product::factory()->create(['base_price' => 100]);
        Stock::factory()->create(['product_id' => $product->id, 'quantity' => 50]);

        // Act
        $this->actingAs($user, 'sanctum')
             ->postJson('/api/v1/orders', [
                 'items' => [
                     ['product_id' => $product->id, 'quantity' => 10],
                 ],
             ])
             ->assertStatus(201)
             ->assertJsonPath('data.status', 'pending')
             ->assertJsonStructure(['data' => ['id', 'order_number', 'status', 'total_amount'], 'meta' => ['correlation_id']]);

        // Assert DB state
        $this->assertDatabaseHas('orders', ['dealer_id' => $dealer->id, 'status' => 'pending']);
        $this->assertDatabaseHas('stocks', ['product_id' => $product->id, 'reserved' => 10]);
        // Job kuyruğa girdi mi?
        Queue::assertPushed(GenerateInvoiceJob::class);
    }

    /** @test */
    public function order_creation_fails_with_insufficient_stock(): void
    {
        $dealer  = Dealer::factory()->create(['credit_limit' => 5000]);
        $user    = User::factory()->dealer()->create(['dealer_id' => $dealer->id]);
        $product = Product::factory()->create();
        Stock::factory()->create(['product_id' => $product->id, 'quantity' => 5]);

        $this->actingAs($user, 'sanctum')
             ->postJson('/api/v1/orders', [
                 'items' => [['product_id' => $product->id, 'quantity' => 100]],
             ])
             ->assertStatus(422)
             ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
    }
}
```

### 11.4 Observability Test Örnekleri

```php
// tests/Feature/Observability/CorrelationIdTest.php

class CorrelationIdTest extends TestCase
{
    /** @test */
    public function every_response_contains_correlation_id_header(): void
    {
        $this->getJson('/api/v1/products')
             ->assertHeader('X-Correlation-ID');
    }

    /** @test */
    public function upstream_correlation_id_is_preserved(): void
    {
        $upstreamId = 'upstream-correlation-abc-123';

        $this->withHeader('X-Correlation-ID', $upstreamId)
             ->getJson('/api/v1/products')
             ->assertHeader('X-Correlation-ID', $upstreamId);
    }

    /** @test */
    public function order_stores_correlation_id_from_request(): void
    {
        $correlationId = 'test-corr-' . uniqid();

        // Setup
        $dealer  = Dealer::factory()->create(['credit_limit' => 5000]);
        $user    = User::factory()->dealer()->create(['dealer_id' => $dealer->id]);
        $product = Product::factory()->withStock(10)->create();

        $this->actingAs($user, 'sanctum')
             ->withHeader('X-Correlation-ID', $correlationId)
             ->postJson('/api/v1/orders', [
                 'items' => [['product_id' => $product->id, 'quantity' => 1]],
             ])
             ->assertStatus(201);

        $this->assertDatabaseHas('orders', ['correlation_id' => $correlationId]);
    }
}

// tests/Feature/Observability/CircuitBreakerSimulationTest.php

class CircuitBreakerSimulationTest extends TestCase
{
    /** @test */
    public function circuit_opens_after_threshold_payment_failures(): void
    {
        // MockPaymentGateway fail moduna al
        config(['services.payment.mock_fail' => true]);

        $order = Order::factory()->create(['status' => 'confirmed', 'total_amount' => 100]);

        // 5 başarısız ödeme denemesi
        for ($i = 0; $i < 5; $i++) {
            try {
                app(ProcessPaymentHandler::class)->handle(
                    new ProcessPaymentCommand($order->id, 'mock')
                );
            } catch (\Exception) {}
        }

        $status = CircuitBreaker::status('payment-gateway');

        $this->assertEquals('open', $status['state']);
    }

    /** @test */
    public function open_circuit_rejects_calls_immediately(): void
    {
        // Circuit'i zorla aç
        (new CircuitBreaker('payment-gateway'))->forceOpen();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Circuit breaker is OPEN/');

        CircuitBreaker::call('payment-gateway', fn() => 'should not run');
    }
}

// tests/Feature/Observability/MetricsTest.php

class MetricsTest extends TestCase
{
    /** @test */
    public function metrics_endpoint_reflects_http_requests(): void
    {
        // İlk metrik baseline al
        $before = $this->getMetricValue('laravel_http_requests_total');

        // Birkaç istek yap
        $this->getJson('/api/v1/products');
        $this->getJson('/api/v1/products');

        // Metric güncellendi mi?
        $after = $this->getMetricValue('laravel_http_requests_total');

        $this->assertGreaterThan($before, $after);
    }

    private function getMetricValue(string $metric): float
    {
        $response = $this->get('/metrics');
        preg_match("/^{$metric}\{.*\} (\d+\.?\d*)/m", $response->content(), $matches);
        return (float) ($matches[1] ?? 0);
    }
}
```

### 11.5 Test Çalıştırma Komutları

```bash
# Tüm testler
php artisan test

# Sadece Unit testler (hızlı, DB yok)
php artisan test --testsuite=Unit

# Sadece Integration testler
php artisan test --testsuite=Integration

# Sadece Observability testleri
php artisan test --filter=Observability

# Belirli senaryo
php artisan test --filter="order_creation_fails_with_insufficient_stock"

# Coverage raporu
php artisan test --coverage --min=80

# Paralel çalıştırma (hızlı CI)
php artisan test --parallel --processes=4

# İlk hata gelince dur
php artisan test --stop-on-failure
```

---

## 12. Ortam Değişkenleri (.env)

```bash
APP_NAME="B2B E-Commerce"
APP_ENV=local
APP_KEY=base64:...
APP_DEBUG=true
APP_URL=http://localhost:8888

# ── Veritabanı ──────────────────────────────────────────────────────
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=b2b_ecommerce
DB_USERNAME=laravel
DB_PASSWORD=secret

# ── Redis ───────────────────────────────────────────────────────────
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=secret
REDIS_PORT=6379

# ── Queue & Cache & Session ─────────────────────────────────────────
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis

# ── Logging ─────────────────────────────────────────────────────────
LOG_CHANNEL=json_stack
LOG_STACK=json_daily,json_stderr
LOG_LEVEL=debug
LOG_DAILY_DAYS=30

# ── Prometheus Metrics Endpoint ─────────────────────────────────────
METRICS_TOKEN=                    # Boş bırakılırsa auth yok (local)

# ── Ödeme Gateway ───────────────────────────────────────────────────
PAYMENT_GATEWAY=mock              # local: mock, production: iyzico
IYZICO_API_KEY=
IYZICO_SECRET_KEY=
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com

# ── Simülasyon Paneli ────────────────────────────────────────────────
SIMULATION_ENABLED=true           # local/staging: true, production: FALSE
MOCK_PAYMENT_FAIL=false           # true: tüm ödemeler başarısız

# ── Slack Alerting ───────────────────────────────────────────────────
SLACK_WEBHOOK_URL=                # Production'da zorunlu

# ── Log Retention ────────────────────────────────────────────────────
LOG_RETENTION_HOT_DAYS=7
LOG_RETENTION_COLD_DAYS=30
LOG_RETENTION_FROZEN_DAYS=365
LOG_ARCHIVE_DISK=local            # Production: s3

# ── Telescope ────────────────────────────────────────────────────────
TELESCOPE_ENABLED=true
TELESCOPE_REQUEST_WATCHER=true
TELESCOPE_QUERY_WATCHER=true
TELESCOPE_JOB_WATCHER=true
TELESCOPE_EXCEPTION_WATCHER=true
```

---

## 13. Kurulum Adımları

```bash
# 1. Docker altyapısını başlat
docker compose -f docker/docker-compose.yml up -d

# MySQL ve Redis'in hazır olmasını bekle
docker compose -f docker/docker-compose.yml ps
# b2b_mysql    → healthy
# b2b_redis    → healthy
# obs_elasticsearch → healthy

# 2. Laravel bağımlılıklarını kur
composer install

# 3. Ortam dosyasını hazırla
cp .env.example .env
php artisan key:generate

# 4. Veritabanını hazırla
php artisan migrate --seed
# Seed: DemoDealer, DemoProducts (50 adet), DemoOrders (20 adet), DemoUsers

# 5. Depolama dizinleri
php artisan storage:link

# 6. Geliştirme sunucusunu başlat (Prometheus bu porta scrape eder)
php artisan serve --host=0.0.0.0 --port=8888

# 7. Queue worker'ı başlat (ayrı terminal)
php artisan queue:work redis --queue=high,default,low --tries=3 --verbose

# 8. Verilerin geldiğini doğrula
curl http://localhost:8888/api/v1/products
# → {"data": [...], "meta": {"correlation_id": "..."}}

# 9. Metriklerin geldiğini doğrula
curl http://localhost:8888/metrics | grep "^laravel"

# 10. Load simülatörü çalıştır (opsiyonel, Grafana'yı doldurur)
php artisan load:simulate --continuous --events=200 --delay=20
```

---

## 14. Hata Senaryoları ve Debugging Rehberi

### 14.1 Bir Siparişin İzini Sürmek

```
Durum: Müşteri "siparişim oluşmadı" diyor.

Adım 1: Response header'dan X-Correlation-ID al
  → Örnek: "a1b2-c3d4-e5f6-7890"

Adım 2: Kibana → Discover
  Filtre: correlation_id:"a1b2-c3d4-e5f6-7890"
  → Tüm log zinciri görünür (istek → pipeline adımları → hata)

Adım 3: Hata log satırını incele
  Alanlar: exception_class, fingerprint, http_status, stack_trace
  → Hangi pipeline adımında durduğunu gör

Adım 4: orders tablosunu kontrol et
  SELECT * FROM orders WHERE correlation_id = 'a1b2-c3d4-e5f6-7890';
  → Sipariş hiç oluşmadıysa pipeline'ın CreateOrderRecord öncesinde durmuş

Adım 5: Simülasyon paneli ile aynı senaryoyu yeniden üret
  POST /api/v1/simulation/trigger/credit_exceeded
  → Aynı hata mı? fingerprint eşleşiyor mu?
```

### 14.2 Circuit Breaker Açıldığında

```
Grafana uyarısı: CircuitBreakerOpen → circuit_breaker_state = 1

Adım 1: Hangi servis açıldı?
  Grafana Panel: laravel_circuit_breaker_state{service="payment-gateway"} == 1

Adım 2: Ne zaman açıldı, kaç hata birikti?
  GET /api/v1/simulation  → circuit_breakers.payment-gateway.opened_at

Adım 3: Kibana → son 5 dakika
  Filtre: message:"circuit_breaker.opened"
  → failure_count, son hata mesajı

Adım 4: Ödeme gateway'i gerçekten çalışıyor mu?
  Dış servis status sayfasını kontrol et

Adım 5: Manuel reset (sorun çözüldüyse)
  POST /api/v1/simulation/circuit-breaker/close
  Body: {"service": "payment-gateway"}
  → Sıradaki istek HALF-OPEN geçer, başarılıysa CLOSED
```

### 14.3 Yavaş Sorgu Tespit

```
Grafana uyarısı: HighSlowQueryRate → slow_queries_total artıyor

Adım 1: Kibana → Discover
  Filtre: message:"db.slow_query" AND level:warning
  Sırala: context.duration_ms DESC
  → Hangi sorgu, ne kadar sürdü, hangi endpoint'ten geldi

Adım 2: Log satırındaki context.query_preview ile sorguyu tanı
  → N+1 mi? Missing index mi?

Adım 3: Telescope → Queries tab
  → Aynı endpoint'in tüm sorgularını gör, tekrar eden var mı?

Adım 4: Simülasyon paneli ile yeniden üret
  POST /api/v1/simulation/trigger/slow_db_query
  → Sorgu loglarını takip et
```

---

## 15. Production Checklist

```
Altyapı:
  [ ] DB_CONNECTION=mysql, güçlü şifre
  [ ] QUEUE_CONNECTION=redis
  [ ] CACHE_STORE=redis
  [ ] SESSION_DRIVER=redis
  [ ] LOG_LEVEL=warning (debug değil!)

Güvenlik:
  [ ] APP_DEBUG=false
  [ ] SIMULATION_ENABLED=false ← KESİNLİKLE KAPALI
  [ ] METRICS_TOKEN set edilmiş (boş değil)
  [ ] TELESCOPE_ENABLED=false (veya erişim kısıtlamalı)
  [ ] SLACK_WEBHOOK_URL set edilmiş
  [ ] /internal/metrics/ingest/* route'ları firewall ile kısıtlı

Circuit Breaker:
  [ ] Her harici servis (payment, notification, shipping) için ayrı CB
  [ ] failureThreshold ve recoveryTimeout production değerleri ayarlı

Log Retention:
  [ ] LOG_ARCHIVE_DISK=s3
  [ ] S3 bucket ve IAM policy hazır
  [ ] s3-lifecycle.json uygulanmış
  [ ] Crontab aktif: * * * * * php artisan schedule:run

Prometheus + Grafana:
  [ ] /metrics Prometheus tarafından scrape ediliyor (targets UP)
  [ ] Alert rule'ları Alertmanager'a bağlı
  [ ] Dashboard'lar export edilmiş (backup)

Elasticsearch:
  [ ] xpack.security.enabled=true
  [ ] Index lifecycle policy uygulanmış
  [ ] Filebeat input path production log diziniyle eşleşiyor

Test:
  [ ] php artisan test --coverage → min %80
  [ ] Integration testler CI/CD'de çalışıyor
  [ ] Observability testleri geçiyor
```

---

> **Not:** Bu dokümanı AI'a "sistem kur" komutu olarak verdiğinde,  
> `seniorlevel` projesindeki şu bileşenleri **olduğu gibi kopyalamasını** söyle:  
> `CircuitBreaker`, `ExceptionContext`, `JsonFormatter`, `CustomizeLogger`,  
> `LogPolicy`, `AlertManager`, `RetentionPolicy`, `MetricsCollector`,  
> `ObservableJob`, `JobObserver`, `TraceContext`, `TraceManager`,  
> `CorrelationId` middleware, `TraceRequest` middleware, `RequestMetrics` middleware,  
> `bootstrap/app.php` exception wiring ve middleware sırası,  
> `AppServiceProvider` boot() bloğu (DB::listen + queue events).  
>
> Bu dosyalar **değiştirilmeden** yeni projeye taşınabilir.  
> Yeni projede sadece domain katmanı (models, services, repositories, jobs) yazılır.
