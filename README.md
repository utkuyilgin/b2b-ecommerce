# B2B E-Commerce Platform

> Laravel 11 tabanlı, tam gözlemlenebilirlik stack'i olan B2B sipariş yönetim sistemi.

---

## İçindekiler

1. [Proje Özeti](#1-proje-özeti)
2. [Mimari](#2-mimari)
3. [Teknoloji Stack'i](#3-teknoloji-stacki)
4. [Kurulum](#4-kurulum)
5. [API Katmanı](#5-api-katmanı)
6. [Domain Katmanı](#6-domain-katmanı)
7. [Gözlemlenebilirlik Stack'i](#7-gözlemlenebilirlik-stacki)
8. [Test Katmanı](#8-test-katmanı)
9. [Makefile Komutları](#9-makefile-komutları)

---

## 1. Proje Özeti

B2B E-Commerce, bayilerin (dealer) ürün sipariş ettiği, admin kullanıcıların siparişleri yönettiği ve depo personelinin stok işlemlerini takip ettiği bir platformdur.

### Temel Özellikler

| Özellik | Açıklama |
|---------|----------|
| **Rol tabanlı erişim** | `admin`, `dealer`, `warehouse` rolleri — her endpoint role göre kısıtlı |
| **Kredi limiti sistemi** | Her bayinin kredi limiti var; sipariş bu limiti aşamaz |
| **Sipariş state machine** | `pending → confirmed → processing → shipped → delivered / cancelled` |
| **Stok yönetimi** | Her sipariş stok düşer; stok hareketi (`stock_movements`) loglanır |
| **Ödeme pipeline** | `PaymentProcessed` event → listener → sipariş durumu güncellenir |
| **Queue sistemi** | `GenerateInvoiceJob` + `SendOrderConfirmationJob` asenkron çalışır |
| **Structured logging** | Her istek JSON formatında loglanır; `correlation_id` ile uçtan uca takip |
| **OpenTelemetry tracing** | `trace_id` + `span_id` her log satırında mevcut |

---

## 2. Mimari

```
┌─────────────────────────────────────────────────────────┐
│                    Laravel 11 API                        │
│                                                         │
│  ┌──────────┐  ┌──────────┐  ┌──────────┐             │
│  │  Auth    │  │  Order   │  │ Product  │  ...         │
│  │Controller│  │Controller│  │Controller│             │
│  └────┬─────┘  └────┬─────┘  └────┬─────┘             │
│       │             │              │                    │
│  ┌────▼─────────────▼──────────────▼─────┐             │
│  │           Domain Katmanı               │             │
│  │  ┌─────────────┐  ┌─────────────────┐ │             │
│  │  │   Pipeline  │  │  State Machine  │ │             │
│  │  │ (Kredi/Stok)│  │ (Sipariş Durumu)│ │             │
│  │  └─────────────┘  └─────────────────┘ │             │
│  │  ┌─────────────┐  ┌─────────────────┐ │             │
│  │  │   Events    │  │    Jobs/Queue   │ │             │
│  │  │  Listeners  │  │  (Invoice/Mail) │ │             │
│  │  └─────────────┘  └─────────────────┘ │             │
│  └───────────────────────────────────────┘             │
│                                                         │
│  ┌──────────────────────────────────────────┐          │
│  │         Gözlemlenebilirlik Katmanı        │          │
│  │  Middleware → JsonFormatter → Log Kanalı  │          │
│  │  Prometheus Metrics → /api/metrics        │          │
│  └──────────────────────────────────────────┘          │
└─────────────────────────────────────────────────────────┘
         │                    │
         ▼                    ▼
┌─────────────────┐  ┌─────────────────────────────────┐
│   Prometheus    │  │         Elasticsearch           │
│   (Metrikler)   │  │   (laravel-logs-YYYY-MM-DD)     │
└────────┬────────┘  └───────────────┬─────────────────┘
         │                           │
         ▼                           ▼
┌─────────────────┐  ┌─────────────────────────────────┐
│    Grafana      │  │            Kibana               │
│  (Dashboard)   │  │         (Log Arama)             │
└─────────────────┘  └─────────────────────────────────┘
```

---

## 3. Teknoloji Stack'i

### Backend
| Teknoloji | Versiyon | Kullanım |
|-----------|----------|----------|
| **Laravel** | 11.x | Ana framework |
| **PHP** | 8.3 | Runtime (MAMP) |
| **MySQL** | 8.0 | Production veritabanı |
| **SQLite** | :memory: | Test veritabanı |
| **Laravel Sanctum** | 4.x | API token authentication |
| **laravel-queue** | built-in | Job/Queue sistemi (sync/database driver) |

### Gözlemlenebilirlik
| Teknoloji | Port | Kullanım |
|-----------|------|----------|
| **Prometheus** | 9090 | Metrik toplama (`laravel_http_requests_total`, `duration_ms`, `db_query_duration_ms`) |
| **Grafana** | 3000 | Metrik görselleştirme, dashboard |
| **Elasticsearch** | 9200 | Log depolama (`laravel-logs-*` indeksi) |
| **Kibana** | 5601 | Log arama, filtreleme, Discover |
| **Filebeat** | — | Log dosyası → Elasticsearch pipeline |
| **Node Exporter** | 9100 | Sistem metrikleri (CPU, RAM, disk) |

### Test
| Teknoloji | Kullanım |
|-----------|----------|
| **PHPUnit 11** | Test runner |
| **Laravel TestCase** | HTTP test yardımcıları (`actingAs`, `assertJson`) |
| **RefreshDatabase** | Her testte temiz DB |
| **SQLite in-memory** | Hızlı, izole test ortamı |

---

## 4. Kurulum

### Gereksinimler
- PHP 8.3+ (MAMP)
- MySQL 8.0
- Docker Desktop
- Composer

### Adımlar

```bash
# 1. Bağımlılıkları kur
composer install

# 2. Ortam dosyasını hazırla
cp .env.example .env
php artisan key:generate

# 3. Veritabanını kur
php artisan migrate --seed

# 4. Gözlemlenebilirlik stack'ini başlat
docker compose -f docker/docker-compose.yml up -d

# 5. Queue worker'ı başlat
php artisan queue:work --daemon

# 6. Sağlık kontrolü
make stack-status
```

### Ortam Değişkenleri

```env
APP_ENV=local
DB_CONNECTION=mysql
DB_DATABASE=b2b_ecommerce
LOG_CHANNEL=json_daily       # JSON structured logging
QUEUE_CONNECTION=database    # Job queue
```

---

## 5. API Katmanı

### Base URL
```
http://localhost:8888/api/v1
```

### Authentication
Tüm endpoint'ler `Authorization: Bearer {token}` gerektirir.

```bash
# Token al
make login

# Ya da direkt curl
curl -X POST http://localhost:8888/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@b2b.test","password":"password"}'
```

### Endpoint Listesi

#### Auth
| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| POST | `/auth/login` | Herkese açık | Token al |
| POST | `/auth/logout` | Authenticated | Token iptal et |
| GET | `/auth/me` | Authenticated | Kullanıcı bilgisi |

#### Ürünler
| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| GET | `/products` | Tümü | Ürün listesi (paginated, filtrelenebilir) |
| GET | `/products/{id}` | Tümü | Ürün detayı |
| POST | `/products` | admin | Ürün oluştur |
| PUT | `/products/{id}` | admin | Ürün güncelle |
| DELETE | `/products/{id}` | admin | Ürün sil |

#### Siparişler
| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| GET | `/orders` | admin/dealer | Sipariş listesi |
| POST | `/orders` | dealer | Sipariş oluştur |
| GET | `/orders/{id}` | admin/dealer | Sipariş detayı |
| PATCH | `/orders/{id}/status` | admin | Durum güncelle |
| POST | `/orders/{id}/cancel` | dealer | İptal et |
| POST | `/orders/{id}/pay` | dealer | Ödeme yap |

#### Stok
| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| GET | `/inventory` | admin/warehouse | Stok listesi |
| GET | `/inventory/{id}` | admin/warehouse | Stok detayı |
| POST | `/inventory/{id}/add` | warehouse | Stok ekle |
| POST | `/inventory/{id}/remove` | warehouse | Stok çıkar |
| POST | `/inventory/{id}/set` | admin | Stok ayarla |

#### Dealer
| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| GET | `/dealer/dashboard` | dealer | Kredi limiti, sipariş özeti |

#### Metrikler
| Method | Path | Açıklama |
|--------|------|----------|
| GET | `/metrics` | Prometheus scrape endpoint'i |

---

## 6. Domain Katmanı

### Sipariş Pipeline

Sipariş oluşturulurken 3 pipe sırayla çalışır:

```
CreateOrderRequest
      │
      ▼
ValidateCreditLimit  →  CREDIT_LIMIT_EXCEEDED (422)
      │
      ▼
CheckStockAvailability → INSUFFICIENT_STOCK (422)
      │
      ▼
ApplyDealerDiscount   →  İndirim hesaplanır
      │
      ▼
Order::create() + OrderItem::createMany()
      │
      ▼
Events: OrderCreated → [GenerateInvoiceJob, SendOrderConfirmationJob]
```

### Sipariş State Machine

```
pending ──────────────────────────────► cancelled
   │                                        ▲
   ▼                                        │
confirmed ──────────────────────────────────┤
   │                                        │
   ▼                                        │
processing ─────────────────────────────────┤
   │                                        │
   ▼                                        │
shipped ────────────────────────────────────┘
   │
   ▼
delivered (terminal — geri dönüş yok)
```

Geçersiz geçiş denendiğinde: `INVALID_TRANSITION (422)`

### Kredi Limiti Sistemi

```php
// Dealer modeli
$dealer->availableCredit()  // credit_limit - used_credit
$dealer->useCredit(amount)  // used_credit += amount
$dealer->releaseCredit(amount) // used_credit -= amount (iptal/iade)
```

### Log Yapısı

Her HTTP isteği ve job işlemi JSON formatında loglanır:

```json
{
  "timestamp": "2026-03-02T14:33:05+00:00",
  "app": "B2B E-Commerce",
  "level": "INFO",
  "message": "http.request",
  "correlation_id": "2ffef49c-5022-4229-acd5-b3a55a603f4f",
  "trace_id": "7ae0a0f2aa4037b336ee3601ff3bf412",
  "span_id": "8393e9b8904a8a05",
  "context": {
    "type": "metric",
    "metric_name": "http.request",
    "method": "POST",
    "path": "api/v1/orders",
    "status_code": 201,
    "duration_ms": 45.3
  }
}
```

---

## 7. Gözlemlenebilirlik Stack'i

### Prometheus — Metrik Toplama

**URL:** http://localhost:9090

Prometheus her 15 saniyede bir `http://host.docker.internal:8888/api/metrics` endpoint'ini scrape eder.

Toplanan metrikler:

| Metrik | Açıklama |
|--------|----------|
| `laravel_http_requests_total` | Toplam HTTP istek sayısı (method, path, status_code label'ları ile) |
| `laravel_http_request_duration_ms` | İstek süre dağılımı (histogram) |
| `laravel_db_query_duration_ms` | Veritabanı sorgu süreleri |

### Grafana — Dashboard

**URL:** http://localhost:3000 (admin / admin)

**B2B Observability Dashboard** (`make grafana` ile açılır):
- HTTP istek sayısı (zaman serisi)
- Ortalama yanıt süresi
- HTTP durum kodu dağılımı (4xx/5xx oranı)
- Yavaş istek sayısı (>1s)
- DB sorgu süreleri
- Node Exporter: CPU, RAM, Disk kullanımı

### Elasticsearch + Kibana — Log Analizi

**Kibana URL:** http://localhost:5601 (`make kibana` ile açılır)

**Data View:** `laravel-logs-*` (timestamp: `@timestamp`)

#### Kibana'da Kullanışlı Sorgular

```
# Tüm hatalar
level: ERROR

# Belirli bir isteği takip et (correlation_id ile)
correlation_id: "2ffef49c-5022-4229-acd5-b3a55a603f4f"

# Sipariş oluşturma logları
message: "order.create*"

# Yavaş istekler (1 saniyeden uzun)
context.is_slow: true

# 500 hataları
context.status_code: 500

# Belirli bir dealer'ın logları
context.dealer_id: 1

# Job hataları
message: "job.failed"
```

### Filebeat — Log Shipper

Filebeat, `storage/logs/laravel-*.log` dosyalarını okur ve Elasticsearch'e gönderir.

```
storage/logs/laravel-2026-03-02.log
         │
         ▼ (Filebeat, 5sn aralıklarla okur)
         │
         ▼
Elasticsearch: laravel-logs-2026.03.02
         │
         ▼
Kibana Discover
```

---

## 8. Test Katmanı

### Hızlı Çalıştırma

```bash
make test          # Tüm testler
make test-unit     # Sadece unit testler
make test-feature  # Sadece feature testler
make test-coverage # HTML coverage raporu
```

### Test Yapısı

```
tests/
├── TestCase.php                    # Base: apiAs(), adminUser(), dealerUser()
├── Unit/
│   ├── Domain/
│   │   ├── DealerCreditTest.php        # Kredi limiti hesaplamaları
│   │   ├── StockTest.php               # Stok yeterlilik kontrolü
│   │   ├── OrderStateMachineTest.php   # Geçerli/geçersiz durum geçişleri
│   │   └── OrderItemDTOTest.php        # DTO doğrulama
│   ├── Logging/
│   │   └── JsonFormatterTest.php       # JSON log formatı, maskeleme
│   └── Pipeline/
│       ├── ValidateCreditLimitTest.php # Pipeline pipe testleri
│       ├── CheckStockAvailabilityTest.php
│       └── ApplyDealerDiscountTest.php
└── Feature/
    ├── Auth/
    │   └── AuthTest.php               # Login, logout, me, token doğrulama
    ├── Order/
    │   ├── CreateOrderTest.php        # Sipariş oluşturma, hata senaryoları
    │   ├── OrderStatusTest.php        # Durum geçişleri, yetki kontrolleri
    │   └── OrderCancelTest.php        # İptal, kredi iadesi
    ├── Product/
    │   └── ProductApiTest.php         # CRUD, filtreleme, yetki
    ├── Inventory/
    │   └── InventoryTest.php          # Stok işlemleri, movement kaydı
    └── Observability/
        └── CorrelationIdTest.php      # Her yanıtta X-Correlation-ID header'ı
```

### Unit Test Kapsamı

| Test Sınıfı | Test Sayısı | Ne Test Eder |
|-------------|-------------|--------------|
| `DealerCreditTest` | 6 | `availableCredit()`, `useCredit()`, `releaseCredit()`, limit aşımı |
| `StockTest` | 5 | `hasSufficientStock()`, `decrementStock()`, negatif stok koruması |
| `OrderStateMachineTest` | 8 | Her geçerli geçiş, her geçersiz geçiş, event fırlatma |
| `OrderItemDTOTest` | 4 | Zorunlu alan validasyonu, negatif miktar koruması |
| `JsonFormatterTest` | 7 | JSON format, hassas alan maskeleme (`password`, `token` vb.) |
| `ValidateCreditLimitTest` | 4 | Kredi yeterli → geçer, yetersiz → exception |
| `CheckStockAvailabilityTest` | 4 | Stok yeterli → geçer, yetersiz → exception |
| `ApplyDealerDiscountTest` | 4 | İndirim hesaplama, sıfır indirim, yüzde doğruluğu |

### Feature Test Kapsamı

| Test Sınıfı | Test Sayısı | Ne Test Eder |
|-------------|-------------|--------------|
| `AuthTest` | 8 | Login başarı/hata, logout, token geçersizliği |
| `CreateOrderTest` | 7 | Başarılı sipariş, kredi aşımı, stok yetersizliği, validasyon |
| `OrderStatusTest` | 8 | Her durum geçişi, dealer yetkisizliği, geçersiz geçiş |
| `OrderCancelTest` | 5 | İptal, kredi iadesi, zaten iptal edilmiş sipariş |
| `ProductApiTest` | 14 | Listeleme, filtreleme, CRUD, dealer yazma yetkisizliği |
| `InventoryTest` | 12 | Stok görüntüleme, ekleme/çıkarma/ayarlama, yetki |
| `CorrelationIdTest` | 4 | Her yanıtta `X-Correlation-ID` header'ı varlığı |

### Test Ortamı

```xml
<!-- phpunit.xml -->
<env name="DB_CONNECTION" value="sqlite"/>
<env name="DB_DATABASE" value=":memory:"/>
<env name="QUEUE_CONNECTION" value="sync"/>
<env name="LOG_CHANNEL" value="stderr"/>
```

- **SQLite in-memory** — her test çalıştırmasında temiz DB
- **QUEUE_CONNECTION=sync** — job'lar anında çalışır, bekleme yok
- **LOG_CHANNEL=stderr** — test logları `laravel.log`'a yazılmaz, Kibana kirlenmez

---

## 9. Makefile Komutları

```bash
# ── Authentication ────────────────────────────────
make login          # Token al, /tmp/b2b_token'a kaydet
make me             # Giriş yapmış kullanıcı bilgisi
make logout         # Token iptal et

# ── API Test ──────────────────────────────────────
make products       # Ürün listesi (ilk 5)
make order          # Gerçek sipariş oluştur (dealer olarak)
make order-fail     # Kasıtlı hatalı sipariş (kredi limiti aşımı)
make trace CID=...  # correlation_id ile Kibana log takibi

# ── PHP Testler ───────────────────────────────────
make test           # Tüm testler (134 test)
make test-unit      # Sadece unit testler (68 test)
make test-feature   # Sadece feature testler (66 test)
make test-coverage  # HTML coverage raporu → /coverage

# ── Gözlemlenebilirlik ────────────────────────────
make kibana         # Kibana Discover'ı tarayıcıda aç
make grafana        # Grafana dashboard'u tarayıcıda aç
make prometheus     # Prometheus target durumları
make logs-count     # ES'teki log seviye dağılımı
make logs-sample    # Son 5 log satırı
make es-status      # Elasticsearch indeks durumu

# ── Docker Stack ──────────────────────────────────
make stack-status   # 8 container durumu + URL'ler
make stack-up       # Stack'i başlat
make stack-down     # Stack'i durdur
```

---

## Geliştirici Notları

### Yeni Endpoint Eklerken
1. Route'u `routes/api.php`'e ekle (uygun middleware ile)
2. Controller + FormRequest oluştur
3. `TestCase::apiAs()` kullanarak Feature testi yaz
4. `make test` ile doğrula

### Yeni Log Eklerken
```php
// Her log'a context ekle — Kibana'da aranabilir olur
Log::info('order.status.changed', [
    'order_id'   => $order->id,
    'from_status' => $fromStatus,
    'to_status'   => $toStatus,
]);
// correlation_id otomatik eklenir (RequestLoggingMiddleware)
```

### correlation_id ile Uçtan Uca Takip
```bash
# 1. Sipariş oluştur
make order
# → ORD-2026-000015 | correlation_id: abc-123...

# 2. Tüm logları gör
make trace CID=abc-123...
# → http.request (POST /orders 201)
# → order.create.started
# → order.create.completed
# → job.started (GenerateInvoiceJob)
# → job.completed
# → job.started (SendOrderConfirmationJob)
# → job.completed

# 3. Kibana'da filtrele
# correlation_id: "abc-123..."
```