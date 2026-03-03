# B2B E-Commerce — Test Planı

> **Laravel 11 · PHPUnit · SQLite In-Memory · RefreshDatabase**
> Tüm testler `php artisan test` veya `./vendor/bin/phpunit` ile çalıştırılır.
> Production veritabanına dokunulmaz; `phpunit.xml` zaten `DB_DATABASE=:memory:` olarak ayarlı.

---

## İçindekiler

1. [Genel Strateji](#1-genel-strateji)
2. [Dizin Yapısı](#2-dizin-yapısı)
3. [Shared Altyapı](#3-shared-altyapı)
4. [Unit Testler](#4-unit-testler)
5. [Integration (Feature) Testler](#5-integration-feature-testler)
6. [Test Fabrikaları](#6-test-fabrikaları)
7. [Makefile Komutları](#7-makefile-komutları)
8. [Kapsam Hedefleri](#8-kapsam-hedefleri)

---

## 1. Genel Strateji

```
┌─────────────────────────────────────────────────────┐
│                   TEST PİRAMİDİ                     │
│                                                     │
│              ▲  Feature / Integration               │
│             ▲▲▲  (HTTP + DB + Pipeline)             │
│            ▲▲▲▲▲                                   │
│           ▲▲▲▲▲▲▲  Unit (saf iş mantığı)           │
│          ▲▲▲▲▲▲▲▲▲                                 │
└─────────────────────────────────────────────────────┘
```

| Katman | Kapsam | Kullanılan Araçlar |
|--------|--------|--------------------|
| **Unit** | Domain modelleri, DTO'lar, Pipeline adımları, Formatter, State Machine | PHPUnit, Mockery |
| **Feature/Integration** | HTTP endpoint'leri, Auth akışları, tam sipariş döngüsü | Laravel `TestCase`, `RefreshDatabase`, `actingAs` |

### Temel Kurallar

- Her test sınıfı **tek bir sorumluluğu** test eder.
- Test isimleri `test_` prefix'i değil, PHPUnit attribute `#[Test]` kullanır.
- `RefreshDatabase` trait'i her Feature testinde kullanılır — testler birbirini kirletmez.
- Harici servisler (ödeme gateway, e-posta) **Mock/Fake** ile izole edilir.
- `Queue::fake()` ile job'lar gerçekten çalıştırılmaz, dispatch edildiği doğrulanır.

---

## 2. Dizin Yapısı

```
tests/
├── TestCase.php                        ← Base test sınıfı (genişletilecek)
│
├── Unit/
│   ├── Domain/
│   │   ├── Dealer/
│   │   │   └── DealerCreditTest.php           ← hasEnoughCredit, availableCredit
│   │   ├── Inventory/
│   │   │   └── StockTest.php                  ← available(), hasStock()
│   │   ├── Order/
│   │   │   ├── OrderStateMachineTest.php       ← geçerli/geçersiz geçişler
│   │   │   └── OrderItemDTOTest.php            ← totalPrice hesabı
│   │   └── Catalog/
│   │       └── ProductPriceGroupTest.php       ← getPriceForGroup()
│   │
│   ├── Pipelines/
│   │   ├── ValidateCreditLimitTest.php         ← kredi limiti kontrolü
│   │   ├── CheckStockAvailabilityTest.php      ← stok kontrol
│   │   └── ApplyDealerDiscountTest.php         ← fiyat grubu indirimi hesabı
│   │
│   └── Logging/
│       └── JsonFormatterTest.php              ← maskeleme, format, KVKK
│
└── Feature/
    ├── Auth/
    │   └── AuthTest.php                       ← login, logout, me, yetkisiz erişim
    │
    ├── Product/
    │   └── ProductApiTest.php                 ← CRUD, filtreleme, yetki kontrolü
    │
    ├── Order/
    │   ├── CreateOrderTest.php                ← başarılı sipariş, kredi hatası, stok hatası
    │   ├── OrderStatusTest.php                ← durum geçişleri, geçersiz geçiş
    │   └── OrderCancelTest.php                ← iptal, yetki kontrolü
    │
    ├── Payment/
    │   └── PaymentTest.php                    ← başarılı ödeme, gateway hatası
    │
    ├── Inventory/
    │   └── InventoryTest.php                  ← stok güncelleme, yetki kontrolü
    │
    └── Middleware/
        └── CorrelationIdTest.php              ← header yayılımı, her response'da var mı
```

---

## 3. Shared Altyapı

### 3.1 `tests/TestCase.php` — Genişletilecek Base Sınıf

```php
// tests/TestCase.php
abstract class TestCase extends BaseTestCase
{
    // Dealer kullanıcısı döndürür (dealer@b2b.test)
    protected function dealerUser(): User { ... }

    // Admin kullanıcısı döndürür
    protected function adminUser(): User { ... }

    // Warehouse kullanıcısı döndürür
    protected function warehouseUser(): User { ... }

    // Bearer token ile JSON isteği atar
    protected function apiAs(User $user, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($user)
                    ->json($method, '/api/v1' . $url, $data);
    }
}
```

### 3.2 Fabrikalar (Factories)

`phpunit.xml` zaten `DB_DATABASE=:memory:` kullanıyor. Her factory `HasFactory` trait'i ile çalışır.

```
database/factories/
├── UserFactory.php           ← mevcut, genişletilecek
├── DealerFactory.php         ← YENİ
├── ProductFactory.php        ← YENİ
├── OrderFactory.php          ← YENİ
└── StockFactory.php          ← YENİ
```

---

## 4. Unit Testler

### 4.1 `DealerCreditTest` — `app/Domain/Dealer/Models/Dealer.php`

Test edilen metodlar: `availableCredit()`, `hasEnoughCredit()`, `useCredit()`, `releaseCredit()`

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `available_credit_is_limit_minus_used` | `credit_limit=1000, used_credit=300` | `availableCredit() === 700.0` |
| `has_enough_credit_returns_true_when_sufficient` | `availableCredit=500, amount=300` | `true` |
| `has_enough_credit_returns_false_when_insufficient` | `availableCredit=200, amount=300` | `false` |
| `has_enough_credit_returns_true_for_exact_amount` | `availableCredit=500, amount=500` | `true` |
| `use_credit_increments_used_credit` | `useCredit(100)` çağrılır | `used_credit += 100` |
| `release_credit_decrements_used_credit` | `releaseCredit(50)` çağrılır | `used_credit -= 50` |

```php
// Örnek test gövdesi
#[Test]
public function available_credit_is_limit_minus_used(): void
{
    $dealer = new Dealer(['credit_limit' => 1000, 'used_credit' => 300]);

    $this->assertEquals(700.0, $dealer->availableCredit());
}
```

---

### 4.2 `StockTest` — `app/Domain/Inventory/Models/Stock.php`

Test edilen metodlar: `available()`, `hasStock()`

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `available_returns_quantity_minus_reserved` | `quantity=50, reserved=10` | `available() === 40` |
| `has_stock_returns_true_when_enough` | `available=40, needed=30` | `true` |
| `has_stock_returns_false_when_not_enough` | `available=10, needed=30` | `false` |
| `has_stock_returns_true_for_exact_quantity` | `available=30, needed=30` | `true` |
| `has_stock_returns_false_when_fully_reserved` | `quantity=10, reserved=10` | `false` |

---

### 4.3 `OrderStateMachineTest` — `app/Domain/Order/States/OrderStateMachine.php`

Test edilen metodlar: `canTransitionTo()`, `transitionTo()`

#### Geçerli Geçiş Tablosu

| Mevcut Durum | Hedef Durum | Geçerli mi? |
|---|---|---|
| `pending` | `confirmed` | ✅ |
| `pending` | `cancelled` | ✅ |
| `confirmed` | `processing` | ✅ |
| `confirmed` | `cancelled` | ✅ |
| `processing` | `shipped` | ✅ |
| `processing` | `cancelled` | ✅ |
| `shipped` | `delivered` | ✅ |
| `delivered` | `cancelled` | ❌ |
| `cancelled` | `confirmed` | ❌ |
| `shipped` | `pending` | ❌ |

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `can_transition_to_confirmed_from_pending` | `pending → confirmed` | `canTransitionTo() === true` |
| `cannot_transition_to_invalid_state` | `delivered → cancelled` | `canTransitionTo() === false` |
| `transition_to_saves_status_history` | `transitionTo('confirmed')` | `OrderStatusHistory` kaydı oluşur |
| `transition_to_fires_order_status_changed_event` | geçiş yapılır | `OrderStatusChanged` event'i tetiklenir |
| `transition_to_throws_on_invalid` | `delivered → cancelled` | `InvalidOrderTransitionException` fırlatır |

```php
#[Test]
public function transition_to_throws_on_invalid(): void
{
    $order = Order::factory()->create(['status' => 'delivered']);

    $this->expectException(InvalidOrderTransitionException::class);

    $order->stateMachine()->transitionTo('cancelled');
}
```

---

### 4.4 `OrderItemDTOTest` — `app/DTOs/Order/OrderItemDTO.php`

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `total_price_returns_unit_times_quantity` | `unitPrice=100, quantity=3` | `totalPrice() === 300.0` |
| `total_price_with_decimal_unit_price` | `unitPrice=99.99, quantity=2` | `totalPrice() === 199.98` |
| `total_price_with_quantity_one` | `unitPrice=500, quantity=1` | `totalPrice() === 500.0` |

---

### 4.5 `ProductPriceGroupTest` — `app/Domain/Catalog/Models/Product.php`

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `get_price_for_group_returns_group_price_when_exists` | `premium` grubunda fiyat tanımlı | grup fiyatı döner |
| `get_price_for_group_falls_back_to_base_price` | `vip` grubu tanımlı değil | `base_price` döner |
| `get_price_for_group_returns_base_price_for_unknown_group` | `wholesale` grubu yok | `base_price` döner |

---

### 4.6 `ValidateCreditLimitTest` — `app/Pipelines/Order/ValidateCreditLimit.php`

Pipeline adımı izole test edilir. `$next` closure mock'lanır.

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `passes_when_credit_sufficient` | `availableCredit=5000, total=3000` | `$next` çağrılır |
| `throws_when_credit_insufficient` | `availableCredit=1000, total=5000` | `CreditLimitExceededException` fırlatır |
| `exception_carries_correct_available_and_required` | kredi yetersiz | `$e->available` ve `$e->required` doğru değerleri taşır |
| `logs_warning_on_credit_exceeded` | kredi yetersiz | `Log::warning('order.credit_limit_exceeded')` çağrılır |

---

### 4.7 `CheckStockAvailabilityTest` — `app/Pipelines/Order/CheckStockAvailability.php`

`StockRepositoryInterface` mock'lanır.

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `passes_when_stock_sufficient` | `available=50, required=10` | `$next` çağrılır |
| `throws_when_stock_insufficient` | `available=5, required=10` | `InsufficientStockException` fırlatır |
| `exception_carries_product_id_available_required` | stok yetersiz | exception property'leri doğru |
| `checks_all_items_in_order` | 3 ürün, hepsinde yeterli stok | `$next` çağrılır |
| `throws_on_first_insufficient_product` | 2. ürün yetersiz | exception `productId === 2` ile fırlatılır |

---

### 4.8 `ApplyDealerDiscountTest` — `app/Pipelines/Order/ApplyDealerDiscount.php`

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `standard_group_has_no_discount` | `price_group=standard, subtotal=1000` | `discountAmount === 0` |
| `premium_group_gets_5_percent_discount` | `price_group=premium, subtotal=1000` | `discountAmount === 50.0` |
| `vip_group_gets_10_percent_discount` | `price_group=vip, subtotal=1000` | `discountAmount === 100.0` |
| `tax_is_18_percent_of_discounted_price` | `premium, subtotal=1000` | `taxAmount === (950 * 0.18) = 171.0` |
| `calculated_total_is_subtotal_minus_discount_plus_tax` | tüm alanlar hesaplanır | `calculatedTotal === subtotal - discount + tax` |
| `uses_price_group_price_over_base_price` | ürünün premium fiyatı tanımlı | `resolvedItems` içinde `unitPrice` grup fiyatını kullanır |

---

### 4.9 `JsonFormatterTest` — `app/Logging/JsonFormatter.php`

> Bu testler KVKK uyumu açısından kritiktir. CI/CD'de her commit'te çalışmalıdır.

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `output_is_valid_json` | herhangi bir log kaydı | `json_decode` hata vermez |
| `output_contains_required_fields` | format çağrılır | `timestamp, level, message, channel` alanları mevcut |
| `password_field_is_masked` | `context['password'] = 'secret123'` | çıktıda `***MASKED***` |
| `token_field_is_masked` | `context['token'] = 'abc-xyz'` | çıktıda `***MASKED***` |
| `api_key_field_is_masked` | `context['api_key'] = 'key'` | çıktıda `***MASKED***` |
| `card_number_field_is_masked` | `context['card_number'] = '4111...'` | çıktıda `***MASKED***` |
| `correlation_id_is_never_masked` | `context['correlation_id'] = 'uuid'` | çıktıda gerçek UUID |
| `span_id_is_never_masked` | `context['span_id'] = 'abc'` | çıktıda gerçek `span_id` |
| `nested_password_is_masked` | `context['user']['password'] = 'x'` | iç içe maskeleme çalışır |
| `non_sensitive_fields_are_not_masked` | `context['order_id'] = 42` | `order_id` olduğu gibi kalır |
| `each_record_ends_with_newline` | format çağrılır | son karakter `\n` |
| `format_batch_returns_concatenated_records` | 3 kayıt batch | 3 ayrı JSON satırı |

---

## 5. Integration (Feature) Testler

> Tüm Feature testleri `RefreshDatabase` + `WithFaker` kullanır.
> Testler gerçek HTTP isteği atar, middleware zincirini de kapsar (CorrelationId, RequestMetrics, Auth).

---

### 5.1 `AuthTest` — `/api/v1/auth/*`

| Test Adı | Method/URL | Payload | HTTP | Doğrulama |
|----------|------------|---------|------|-----------|
| `login_returns_token_with_valid_credentials` | `POST /auth/login` | `{email, password}` | 200 | `data.token` mevcut |
| `login_fails_with_wrong_password` | `POST /auth/login` | yanlış şifre | 401 | `error.code === INVALID_CREDENTIALS` |
| `login_fails_with_unknown_email` | `POST /auth/login` | olmayan email | 401 | 401 |
| `login_validates_required_fields` | `POST /auth/login` | boş body | 422 | validation hatası |
| `me_returns_authenticated_user` | `GET /auth/me` | — | 200 | `data.email` doğru |
| `me_fails_without_token` | `GET /auth/me` | token yok | 401 | — |
| `logout_invalidates_token` | `POST /auth/logout` | — | 204 | token sonraki istekte geçersiz |
| `response_always_contains_correlation_id_in_meta` | herhangi istek | — | 200 | `meta.correlation_id` UUID |

---

### 5.2 `ProductApiTest` — `/api/v1/products`

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `dealer_can_list_products` | dealer | `GET /products` | 200 | `data` dizisi, pagination meta |
| `dealer_can_get_single_product` | dealer | `GET /products/{id}` | 200 | `data.sku` doğru |
| `dealer_cannot_create_product` | dealer | `POST /products` | 403 | — |
| `admin_can_create_product` | admin | `POST /products` geçerli data | 201 | `data.sku` döner |
| `create_product_fails_with_duplicate_sku` | admin | mevcut SKU | 422 | validation hatası |
| `create_product_requires_category` | admin | `category_id` yok | 422 | — |
| `admin_can_update_product` | admin | `PUT /products/{id}` | 200 | güncel `data.name` |
| `admin_can_delete_product` | admin | `DELETE /products/{id}` | 204 | — |
| `product_list_filters_by_category` | dealer | `?category_id=X` | 200 | sadece ilgili kategori |
| `product_list_filters_by_status` | dealer | `?status=inactive` | 200 | sadece inactive |
| `product_list_paginates_correctly` | dealer | `?per_page=2` | 200 | `meta.pagination.per_page === 2` |
| `unauthenticated_request_is_rejected` | — | token yok | 401 | — |

---

### 5.3 `CreateOrderTest` — `POST /api/v1/orders`

> En kritik integration testi. Tüm pipeline zincirini uçtan uca test eder.

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `dealer_can_create_order_successfully` | dealer | yeterli stok + kredi | 201 | `data.order_number` mevcut, `data.status === pending` |
| `order_response_contains_correlation_id_in_meta` | dealer | başarılı sipariş | 201 | `meta.correlation_id` UUID |
| `order_is_saved_to_database` | dealer | başarılı sipariş | 201 | `orders` tablosunda kayıt var |
| `stock_is_reserved_after_order` | dealer | başarılı sipariş | 201 | `stocks.reserved` artar |
| `order_items_are_saved` | dealer | 2 ürünlü sipariş | 201 | `order_items` tablosunda 2 kayıt |
| `confirmation_job_is_dispatched` | dealer | başarılı sipariş | 201 | `Queue::assertPushed(SendOrderConfirmationJob::class)` |
| `fails_with_credit_limit_exceeded` | dealer | yetersiz kredi | 422 | `error.code === CREDIT_LIMIT_EXCEEDED` |
| `fails_with_insufficient_stock` | dealer | yetersiz stok | 422 | `error.code === INSUFFICIENT_STOCK` |
| `fails_without_items` | dealer | `items: []` | 422 | validation hatası |
| `fails_with_nonexistent_product` | dealer | geçersiz `product_id` | 422 | validation hatası |
| `fails_with_quantity_zero` | dealer | `quantity: 0` | 422 | validation hatası |
| `admin_cannot_create_order` | admin | sipariş dener | 403 | `role:dealer` middleware |
| `dealer_discount_is_applied_correctly` | premium dealer | sipariş | 201 | `data.discount_amount > 0` |
| `vip_dealer_gets_higher_discount` | vip dealer | sipariş | 201 | `data.discount_amount` premium'dan büyük |
| `tax_is_calculated_correctly` | dealer | sipariş | 201 | `data.tax_amount === (subtotal - discount) * 0.18` |

```php
// Örnek: başarılı sipariş uçtan uca
#[Test]
public function dealer_can_create_order_successfully(): void
{
    Queue::fake();

    $dealer  = Dealer::factory()->withCredit(50000)->create();
    $user    = User::factory()->dealer($dealer)->create();
    $product = Product::factory()->withStock(100)->create(['base_price' => 1000]);

    $response = $this->apiAs($user, 'POST', '/orders', [
        'items' => [['product_id' => $product->id, 'quantity' => 2]],
    ]);

    $response->assertStatus(201)
             ->assertJsonPath('data.status', 'pending')
             ->assertJsonStructure(['data' => ['order_number', 'total_amount'], 'meta' => ['correlation_id']]);

    $this->assertDatabaseHas('orders', ['dealer_id' => $dealer->id]);
    Queue::assertPushed(SendOrderConfirmationJob::class);
}
```

---

### 5.4 `OrderStatusTest` — `PATCH /api/v1/orders/{id}/status`

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `admin_can_transition_pending_to_confirmed` | admin | `status: confirmed` | 200 | `data.status === confirmed` |
| `admin_can_transition_confirmed_to_processing` | admin | `status: processing` | 200 | `data.status === processing` |
| `status_history_is_recorded` | admin | geçiş yapılır | 200 | `order_status_histories` tablosunda kayıt |
| `fails_on_invalid_transition` | admin | `delivered → cancelled` | 422 | `error.code === INVALID_TRANSITION` |
| `dealer_cannot_update_status` | dealer | `PATCH .../status` | 403 | — |
| `status_changed_event_is_fired` | admin | geçiş yapılır | 200 | `Event::assertDispatched(OrderStatusChanged::class)` |

---

### 5.5 `OrderCancelTest` — `POST /api/v1/orders/{id}/cancel`

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `dealer_can_cancel_own_order` | dealer | kendi `pending` siparişi | 200 | `data.status === cancelled` |
| `dealer_cannot_cancel_others_order` | dealer | başka bayinin siparişi | 403 | — |
| `cannot_cancel_delivered_order` | dealer | `delivered` sipariş | 422 | `error.code === INVALID_TRANSITION` |
| `cannot_cancel_already_cancelled_order` | admin | zaten `cancelled` | 422 | — |
| `admin_can_cancel_any_order` | admin | herhangi `pending` sipariş | 200 | — |

---

### 5.6 `PaymentTest` — `POST /api/v1/orders/{id}/pay`

`PaymentGatewayInterface` mock'lanır — gerçek ödeme sistemi çağrılmaz.

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `dealer_can_pay_own_order` | dealer | gateway başarılı döner | 200 | `data.success === true`, `data.transaction_id` mevcut |
| `dealer_cannot_pay_others_order` | dealer | başka bayinin siparişi | 403 | — |
| `payment_record_is_saved_to_db` | dealer | başarılı ödeme | 200 | `payments` tablosunda kayıt |
| `order_status_changes_to_confirmed_after_payment` | dealer | başarılı ödeme | 200 | sipariş `confirmed` olur |
| `fails_gracefully_when_gateway_throws` | dealer | gateway exception fırlatır | 422 | `error.code === PAYMENT_FAILED` |
| `circuit_breaker_is_triggered_on_repeated_failures` | dealer | gateway arka arkaya 3x hata | 422/503 | circuit breaker devreye girer |

---

### 5.7 `InventoryTest` — `/api/v1/inventory`

| Test Adı | Rol | Senaryo | HTTP | Doğrulama |
|----------|-----|---------|------|-----------|
| `warehouse_can_list_inventory` | warehouse | `GET /inventory` | 200 | `data` dizisi, `available` alanı mevcut |
| `warehouse_can_add_stock` | warehouse | `PATCH /inventory/{id}/stock` `type:in, quantity:50` | 200 | DB'de stok artar |
| `warehouse_can_remove_stock` | warehouse | `type:out, quantity:10` | 200 | DB'de stok azalır |
| `warehouse_can_adjust_stock` | warehouse | `type:adjustment` | 200 | — |
| `dealer_cannot_access_inventory` | dealer | `GET /inventory` | 403 | — |
| `stock_movement_is_recorded` | warehouse | stok güncellenir | 200 | `stock_movements` tablosunda kayıt |

---

### 5.8 `CorrelationIdTest` — Middleware

| Test Adı | Senaryo | Beklenen Sonuç |
|----------|---------|----------------|
| `response_contains_x_correlation_id_header` | herhangi istek | `X-Correlation-ID` response header'ı mevcut |
| `upstream_correlation_id_is_preserved` | istek `X-Correlation-ID: my-id` header'ı ile gelir | response'da aynı `my-id` döner |
| `new_uuid_is_generated_when_header_missing` | header yok | UUID formatında yeni ID üretilir |
| `correlation_id_appears_in_meta_of_all_responses` | `GET /products` | `meta.correlation_id` alanı mevcut |

---

## 6. Test Fabrikaları

Mevcut `UserFactory`'ye ek olarak oluşturulacak fabrikalar:

### `DealerFactory`
```php
// Kullanım örnekleri (factory state'leri):
Dealer::factory()->create();                    // standart bayi
Dealer::factory()->premium()->create();         // premium fiyat grubu
Dealer::factory()->vip()->create();             // VIP fiyat grubu
Dealer::factory()->withCredit(50000)->create(); // belirli kredi limiti
Dealer::factory()->noCredit()->create();        // kullanılmış kredi = limit
```

### `ProductFactory`
```php
Product::factory()->create();                    // base_price=1000, status=active
Product::factory()->withStock(100)->create();    // Stock kaydı da oluşturur
Product::factory()->outOfStock()->create();      // quantity=0
Product::factory()->inactive()->create();        // status=inactive
Product::factory()->withPriceGroup('premium', 900)->create();
```

### `OrderFactory`
```php
Order::factory()->pending()->create();
Order::factory()->confirmed()->create();
Order::factory()->withItems(3)->create();        // 3 kalem
Order::factory()->forDealer($dealer)->create();
```

---

## 7. Makefile Komutları

Aşağıdaki komutlar mevcut `Makefile`'a eklenecek:

```makefile
# Test komutları
test:              ## Tüm testleri çalıştır
test-unit:         ## Sadece Unit testleri
test-feature:      ## Sadece Feature testleri
test-coverage:     ## HTML coverage raporu üret (storage/coverage/)
test-watch:        ## Değişiklik izleyerek otomatik test
```

Örnek çıktı hedefi:

```
php artisan test --testsuite=Unit    → 35+ test, ~0.5s
php artisan test --testsuite=Feature → 55+ test, ~3s
php artisan test                     → 90+ test, ~4s
```

---

## 8. Kapsam Hedefleri

| Modül | Hedef Kapsam | Öncelik |
|-------|-------------|---------|
| `Domain/Dealer` | %100 | 🔴 Kritik |
| `Domain/Inventory/Stock` | %100 | 🔴 Kritik |
| `Domain/Order/States` | %100 | 🔴 Kritik |
| `Pipelines/Order/*` | %95+ | 🔴 Kritik |
| `Logging/JsonFormatter` | %100 | 🔴 KVKK |
| `Http/Controllers/Api/V1` | %90+ | 🟠 Yüksek |
| `Application/Commands` | %85+ | 🟠 Yüksek |
| `DTOs` | %100 | 🟡 Orta |
| `Metrics/MetricsCollector` | %70+ | 🟡 Orta |
| `Jobs/*` | %80+ | 🟡 Orta |

---

## Uygulama Sırası

```
Sprint 1 — Temel altyapı
  ✅ TestCase base sınıfını genişlet
  ✅ 4 factory'yi yaz (Dealer, Product, Order, Stock)
  ✅ Unit: DealerCreditTest, StockTest, OrderItemDTOTest

Sprint 2 — Domain core
  ✅ Unit: OrderStateMachineTest (en kritik)
  ✅ Unit: JsonFormatterTest (KVKK)
  ✅ Unit: ValidateCreditLimitTest, CheckStockAvailabilityTest, ApplyDealerDiscountTest

Sprint 3 — Feature testler
  ✅ Feature: AuthTest
  ✅ Feature: CreateOrderTest (uçtan uca, en kapsamlı)
  ✅ Feature: OrderStatusTest, OrderCancelTest

Sprint 4 — Tamamlama
  ✅ Feature: ProductApiTest, InventoryTest, PaymentTest
  ✅ Feature: CorrelationIdTest
  ✅ Makefile test komutları + CI entegrasyonu
```

---

> **Not:** Test dosyaları `TESTING_PLAN.md` ile aynı commit'te değil, yukarıdaki sprint sırasına göre ayrı commit'lerde yazılacak.
> Her sprint sonunda `php artisan test` sıfır hata vermelidir.
