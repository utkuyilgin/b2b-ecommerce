# B2B E-Commerce — Geliştirme Yol Haritası

> Mevcut durum: Laravel 11 API ✅ | Observability Stack ✅ | Sprint 1 (RabbitMQ) ✅ | Sprint 2 (Elasticsearch R/W) ✅ | Sprint 3 (Big Data Testleri) ✅ | 304 Test ✅
> **Düzeltmeler (3 Mart 2026):** ES Exporter eklendi (`obs_es_exporter:9114`) | Grafana "No Data" paneller düzeltildi | Artillery 2.x processor.js düzeltildi | `make serve-bg` ile Laravel dev server yönetimi eklendi
> Bu belge, projeye eklenecek 5 büyük bileşenin **neden bu sırayla** eklenmesi
> gerektiğini ve her birinin teknik detaylarını açıklar.

---

## İçindekiler

1. [Genel Strateji](#1-genel-strateji)
2. [Sprint 1 — RabbitMQ](#2-sprint-1--rabbitmq)
3. [Sprint 2 — Elasticsearch Okuma/Yazma](#3-sprint-2--elasticsearch-okumayazma)
4. [Sprint 3 — Big Data Testleri](#4-sprint-3--big-data-testleri)
5. [Sprint 4 — Frontend](#5-sprint-4--frontend)
6. [Sprint 5 — Kaos Testleri](#6-sprint-5--kaos-testleri)
7. [Bağımlılık Grafiği](#7-bağımlılık-grafiği)

---

## 1. Genel Strateji

### Neden Bu Sıra?

```
RabbitMQ → ES Okuma/Yazma → Big Data → Frontend → Kaos
```

Her adım bir öncekinin üzerine inşa edilir:

| Adım | Neden Bu Sırada? |
|------|-----------------|
| **RabbitMQ** | Job'lar hâlâ `sync` driver — gerçek asenkron yok. Frontend ve kaos testleri ikisi de event-driven davranışa bağlı. Önce altyapıyı kur. |
| **ES Okuma/Yazma** | Şu an ES tek yönlü (Filebeat yazar, kimse okumaz). Audit trail, sipariş analizi, dealer log sorgusu için ES'i iki yönlü kullanmalıyız. RabbitMQ consumer'ları ES'e yazacak. |
| **Big Data** | 50k-100k mesaj atmak için gerçek queue lazım. `database` driver ile big data testi anlamsız. ES'in de yük altında nasıl davrandığını ölçmek için ES okuma/yazma hazır olmalı. |
| **Frontend** | RabbitMQ real-time event'leri + ES'ten sipariş/log verisi olmadan frontend yarım kalır. Big data testleri hangi verilerin frontend'de gösterileceğini netleştirir. |
| **Kaos** | "Sistem bozulunca ne olur?" sorusu ancak her bileşen ayaktayken sorulabilir. RabbitMQ consumer düşünce ne olur? ES yazma kesilince ne olur? Frontend kullanıcısı ne görür? |

---

## 2. Sprint 1 — RabbitMQ

### Mevcut Durum
```
OrderCreated event
      │
      ▼ (sync driver)
GenerateInvoiceJob     → anında çalışır, HTTP isteğini bloke eder
SendOrderConfirmationJob → anında çalışır
```

### Hedef Durum
```
OrderCreated event
      │
      ▼ (RabbitMQ exchange: b2b.events)
┌─────────────────────────────────────────┐
│  Exchange: b2b.events (topic)           │
│                                         │
│  order.created  ──► invoice.queue       │
│  order.created  ──► notification.queue  │
│  order.paid     ──► fulfillment.queue   │
│  order.cancelled ──► refund.queue       │
└─────────────────────────────────────────┘
      │                    │
      ▼                    ▼
GenerateInvoiceJob   SendOrderConfirmationJob
(ayrı process)       (ayrı process)
```

### Yapılacaklar

#### 2.1 Docker — RabbitMQ Container
```yaml
# docker/docker-compose.yml'e eklenecek
rabbitmq:
  image: rabbitmq:3.13-management
  ports:
    - "5672:5672"    # AMQP
    - "15672:15672"  # Management UI
  environment:
    RABBITMQ_DEFAULT_USER: b2b
    RABBITMQ_DEFAULT_PASS: secret
  volumes:
    - rabbitmq_data:/var/lib/rabbitmq
```

**Management UI:** `http://localhost:15672` (b2b / secret)

#### 2.2 Laravel — Queue Driver Değişikliği
```env
QUEUE_CONNECTION=rabbitmq
RABBITMQ_HOST=localhost
RABBITMQ_PORT=5672
RABBITMQ_USER=b2b
RABBITMQ_PASSWORD=secret
RABBITMQ_VHOST=/
```

**Paket:** `vladimir-yuldashev/laravel-queue-rabbitmq`

#### 2.3 Exchange & Queue Tasarımı

| Exchange | Tip | Routing Key | Queue | Consumer Job |
|----------|-----|-------------|-------|-------------|
| `b2b.events` | topic | `order.created` | `invoice.queue` | `GenerateInvoiceJob` |
| `b2b.events` | topic | `order.created` | `notification.queue` | `SendOrderConfirmationJob` |
| `b2b.events` | topic | `order.paid` | `fulfillment.queue` | `ProcessFulfillmentJob` |
| `b2b.events` | topic | `order.cancelled` | `refund.queue` | `ProcessRefundJob` |
| `b2b.events` | topic | `order.status_changed` | `audit.queue` | `WriteAuditLogJob` |

#### 2.4 Dead Letter Queue (DLQ)
```
invoice.queue ──► (3 retry, backoff: 5s/30s/120s)
      │
      ▼ (hâlâ başarısız)
invoice.dlq ──► Kibana'da görünür, alert tetikler
```

#### 2.5 Yeni Test Dosyaları

```
tests/
├── Unit/
│   └── Queue/
│       ├── RabbitMQConnectionTest.php     # Bağlantı testi
│       └── MessageSerializationTest.php   # Mesaj serileştirme
└── Feature/
    └── Queue/
        ├── OrderEventPublishTest.php      # Event publish edildi mi?
        ├── InvoiceJobConsumerTest.php     # Consumer doğru çalışıyor mu?
        ├── DlqRetryTest.php               # Başarısız job DLQ'ya düşüyor mu?
        └── RabbitMQIntegrationTest.php    # Uçtan uca: sipariş → queue → job
```

#### 2.6 Observability Entegrasyonu
- Her mesaj publish/consume'da `correlation_id` taşınır
- RabbitMQ metrikleri Prometheus'a aktarılır (`rabbitmq_exporter`)
- Grafana'ya RabbitMQ dashboard eklenir (queue derinliği, consumer sayısı)
- Kibana'da `message: "queue.job"` logları zaten mevcut — consumer logları da aynı formatta

#### 2.7 Makefile Eklemeleri
```bash
make rabbitmq        # Management UI'ı tarayıcıda aç
make queue-status    # Queue derinlikleri + consumer sayıları
make queue-purge     # Test sonrası queue temizle
make worker          # php artisan queue:work --queue=invoice,notification,fulfillment
```

---

## 3. Sprint 2 — Elasticsearch Okuma/Yazma

### Mevcut Durum
```
Laravel Log → Filebeat → ES (tek yönlü yazma)
```

### Hedef Durum
```
Laravel Log   → Filebeat → ES ◄─── Laravel (okuma: audit, analiz)
RabbitMQ Jobs → WriteAuditLogJob → ES (doğrudan yazma)
               ES ────────────────────► API endpoint'leri
```

### Yapılacaklar

#### 3.1 ES İki Yönlü Kullanım Senaryoları

| Senaryo | İndeks | Açıklama |
|---------|--------|----------|
| **Audit Trail** | `b2b-audit-*` | Sipariş durum değişikliği, kullanıcı aksiyonu logları |
| **Dealer Aktivite** | `b2b-dealer-activity-*` | Dealer bazında sipariş, ödeme, login geçmişi |
| **Sipariş Analizi** | `b2b-order-analytics-*` | Günlük/haftalık sipariş istatistikleri |
| **Hata Takibi** | `laravel-logs-*` | Mevcut — sadece okuma eklenecek |

#### 3.2 Laravel → ES Doğrudan Yazma

```php
// App\Services\ElasticsearchService

// Yazma
$es->index('b2b-audit-' . date('Y.m.d'), [
    'order_id'      => $order->id,
    'action'        => 'status_changed',
    'from_status'   => $from,
    'to_status'     => $to,
    'actor_id'      => auth()->id(),
    'correlation_id' => request()->header('X-Correlation-ID'),
    '@timestamp'    => now()->toISOString(),
]);

// Okuma
$es->search('b2b-audit-*', [
    'query' => ['term' => ['order_id' => $orderId]]
]);
```

**Paket:** `elastic/elasticsearch-php` (8.x)

#### 3.3 Yeni API Endpoint'leri

| Method | Path | Rol | Açıklama |
|--------|------|-----|----------|
| GET | `/orders/{id}/audit-trail` | admin | Sipariş tüm geçmişi (ES'ten) |
| GET | `/dealer/activity` | dealer | Kendi aktivite geçmişi (ES'ten) |
| GET | `/admin/analytics/orders` | admin | Sipariş analitik özeti (ES aggregation) |
| GET | `/admin/logs/errors` | admin | Son hata logları (ES'ten, MySQL'den değil) |

#### 3.4 ES Indeks Tasarımı

```json
// b2b-audit indeks mapping
{
  "mappings": {
    "properties": {
      "@timestamp":     { "type": "date" },
      "order_id":       { "type": "integer" },
      "action":         { "type": "keyword" },
      "from_status":    { "type": "keyword" },
      "to_status":      { "type": "keyword" },
      "actor_id":       { "type": "integer" },
      "actor_role":     { "type": "keyword" },
      "correlation_id": { "type": "keyword" },
      "ip_address":     { "type": "ip" },
      "metadata":       { "type": "object" }
    }
  }
}
```

#### 3.5 Yeni Test Dosyaları — ✅ TAMAMLANDI

```
tests/
├── Unit/
│   └── Elasticsearch/
│       ├── ElasticsearchServiceTest.php   ✅ 21 test — mock interface, circuit breaker, tüm metodlar
│       └── AuditTrailFormatterTest.php    ⏭ (SKIP — formatter yok, doğrudan servis kullanılıyor)
└── Feature/
    └── Elasticsearch/
        ├── AuditTrailTest.php             ✅ 8 test  — yetki, happy path, 404, ES down
        ├── DealerActivityTest.php         ✅ 7 test  — yetki, pagination, actor_id filtresi
        ├── OrderAnalyticsTest.php         ✅ 7 test  — yetki, aggregation, custom days
        └── ErrorLogApiTest.php            ✅ 9 test  — yetki, level filtresi, correlation_id, index adı
```

**DI Mimarisi (final Client sorunu çözümü):**
```
ElasticsearchClientInterface  ←── Mockery::mock() (testlerde)
         ↑
ElasticsearchClientAdapter    ←── gerçek Elastic\Client (üretimde, final sınıf)
         ↑
ElasticsearchService (constructor injection)
```

#### 3.6 Kibana — Yeni Dashboard'lar ✅ (S2.9 — Tamamlandı)
- **Audit Trail Dashboard**: `b2b-audit-*` — event timeline, event type dağılımı, top aktörler
- **Order Analytics Dashboard**: `b2b-audit-*` — günlük histogram, pie chart, toplam metric
- **Error Analysis Dashboard**: `laravel-logs-*` — hata zaman serisi, seviye dağılımı, correlation_id top 10
- **Provisioning**: `scripts/kibana_provision.py` — idempotent, `make kibana-provision` ile yeniden çalıştırılabilir
- Dashboard URL'leri: `make kibana-dashboards`

### Sprint 2 Özeti ✅
| Adım | Durum | Açıklama |
|------|-------|----------|
| S2.1 | ✅ | `elasticsearch/elasticsearch:^8.0` kuruldu |
| S2.2 | ✅ | `ElasticsearchService` + circuit breaker |
| S2.3 | ✅ | `b2b-audit` indeks mapping uygulandı |
| S2.4 | ✅ | `WriteAuditLogJob` → ES doğrudan yazma |
| S2.5 | ✅ | `GET /orders/{id}/audit-trail` |
| S2.6 | ✅ | `GET /dealer/activity` |
| S2.7 | ✅ | `GET /admin/analytics/orders` |
| S2.8 | ✅ | `GET /admin/logs/errors` |
| S2.9 | ✅ | Kibana: 3 dashboard, 1 index pattern, 9 visualization |
| S2.10 | ✅ | Unit testler: 21 test |
| S2.11 | ✅ | Feature testler: 37 test (4 dosya) |
| S2.12 | ✅ | `php artisan test` → **276/276 geçiyor** |

---

## 4. Sprint 3 — Big Data Testleri

### Amaç
Sistemin **yük altında** nasıl davrandığını ölçmek:
- RabbitMQ 50k mesaj altında queue derinliği, consumer gecikmesi
- ES 100k döküman yazma hızı, query performansı
- MySQL bağlantı havuzu tükenmesi
- Laravel'in bellek sızıntısı (uzun süreli queue worker)

### Yapılacaklar

#### 4.1 Test Araçları

| Araç | Kullanım |
|------|----------|
| **Artillery.io** | HTTP yük testi (sipariş oluşturma, ürün listeleme) |
| **k6** | Karmaşık senaryo testi (login → sipariş → ödeme döngüsü) |
| **RabbitMQ Bulk Publisher** | Artisan command ile toplu mesaj yayınlama |
| **PHP Seeder** | 100k order, 500k order_item seed'i |

#### 4.2 Test Senaryoları

**Senaryo 1: HTTP Yük Testi (Artillery)**
```yaml
# artillery/load-test.yml
config:
  target: "http://localhost:8888"
  phases:
    - duration: 60    # 1 dakika ramp-up
      arrivalRate: 10  # saniyede 10 istek
    - duration: 300   # 5 dakika yük
      arrivalRate: 50  # saniyede 50 istek
    - duration: 60    # 1 dakika cool-down
      arrivalRate: 5
scenarios:
  - name: "Sipariş Oluşturma Döngüsü"
    flow:
      - post: /api/v1/auth/login
      - get:  /api/v1/products
      - post: /api/v1/orders
      - get:  /api/v1/orders/{{ orderId }}
```

**Senaryo 2: Queue Yük Testi**
```bash
# Artisan command: php artisan queue:flood
# 50.000 mesaj 10 concurrent worker ile işlenir
# Metrikler: mesaj/saniye, DLQ oranı, bellek kullanımı
```

**Senaryo 3: ES Yazma Hızı**
```bash
# 100k audit log kaydı
# Bulk indexing: 1000'lik batch'ler
# Ölçülen: index latency, query latency, shard durumu
```

**Senaryo 4: Uzun Süreli Worker Testi**
```bash
# 24 saatlik worker çalışması simülasyonu
# Ölçülen: bellek artışı, GC frekansı, bağlantı sızıntısı
```

#### 4.3 Başarı Kriterleri (SLO)

| Metrik | Hedef | Kritik Eşik |
|--------|-------|-------------|
| HTTP P95 yanıt süresi | < 200ms | < 500ms |
| HTTP P99 yanıt süresi | < 500ms | < 1000ms |
| Hata oranı | < %0.1 | < %1 |
| Queue throughput | > 1000 msg/s | > 500 msg/s |
| ES indexing hızı | > 5000 doc/s | > 2000 doc/s |
| ES query P95 | < 50ms | < 200ms |
| Worker bellek artışı | < 10MB/saat | < 50MB/saat |

#### 4.4 Grafana — Yük Testi Dashboard'u
- Real-time RPS (request per second)
- Latency percentile grafiği (P50/P95/P99)
- Error rate
- Queue derinliği (big data sırasında)
- ES indexing rate
- MySQL connection pool doluluk oranı

#### 4.5 Yeni Test Dosyaları

```
tests/
└── Load/
    ├── HttpLoadTest.php           # Artillery config doğrulama
    ├── QueueFloodTest.php         # 50k mesaj gönder, hepsini işle
    ├── ElasticsearchBulkTest.php  # 100k döküman yaz, sorgula
    └── WorkerMemoryLeakTest.php   # 10k job işle, bellek ölç
```

#### 4.6 Makefile Eklemeleri
```bash
make load-test           # Artillery HTTP yük testi
make queue-flood N=50000 # N adet mesaj yayınla
make es-bulk-test        # ES 100k yazma testi
make load-report         # Artillery HTML raporu aç
```

---

## 5. Sprint 4 — Frontend (Next.js 15)

### Mimari

```
┌──────────────────────────────────────────────┐
│           Next.js 15 (Port: 3001)            │
│                                              │
│  ┌─────────────┐  ┌─────────────────────┐   │
│  │  App Router │  │   Server Components  │   │
│  │  /login     │  │   (SSR - SEO)       │   │
│  │  /dashboard │  └─────────────────────┘   │
│  │  /orders    │  ┌─────────────────────┐   │
│  │  /products  │  │  Client Components  │   │
│  │  /inventory │  │  (Real-time/WebSocket│  │
│  └─────────────┘  └─────────────────────┘   │
└──────────────┬───────────────────────────────┘
               │
               ▼
┌──────────────────────────────────────────────┐
│         Laravel API (Port: 8888)             │
│         + SSE endpoint (real-time)           │
└──────────────────────────────────────────────┘
```

### Teknoloji Seçimi

| Teknoloji | Neden? |
|-----------|--------|
| **Next.js 15** | App Router, Server Components, TypeScript |
| **TanStack Query** | API state yönetimi, cache, optimistic updates |
| **Zustand** | Client-side global state (auth, notifications) |
| **Tailwind CSS** | Hızlı UI geliştirme |
| **shadcn/ui** | Accessible component library |
| **Recharts** | Grafik bileşenleri (sipariş analitik) |
| **Server-Sent Events (SSE)** | Real-time sipariş durum güncellemeleri |

### Sayfa Yapısı

#### Dealer Paneli
| Sayfa | Açıklama | Real-time? |
|-------|----------|-----------|
| `/login` | Email + şifre, token localStorage | — |
| `/dashboard` | Kredi limiti gauge, aktif sipariş sayısı, son aktivite | ✅ SSE |
| `/orders` | Sipariş listesi, durum filtresi, sayfalama | — |
| `/orders/new` | Ürün arama, sepet, sipariş özeti, ödeme | — |
| `/orders/[id]` | Sipariş detayı, durum timeline, audit trail | ✅ SSE |
| `/products` | Ürün katalogu, stok durumu, fiyat | — |

#### Admin Paneli
| Sayfa | Açıklama | Real-time? |
|-------|----------|-----------|
| `/admin/dashboard` | Toplam gelir, sipariş sayısı, aktif dealer | ✅ SSE |
| `/admin/orders` | Tüm siparişler, durum güncelleme | — |
| `/admin/analytics` | Grafana embed veya Recharts (ES'ten) | — |
| `/admin/inventory` | Stok yönetimi, hareket geçmişi | — |
| `/admin/dealers` | Dealer listesi, kredi limiti yönetimi | — |
| `/admin/logs` | ES'ten hata logları, correlation_id arama | ✅ SSE |

#### Warehouse Paneli
| Sayfa | Açıklama |
|-------|----------|
| `/warehouse/inventory` | Stok ekle/çıkar/ayarla |
| `/warehouse/movements` | Stok hareket geçmişi |

### Real-time Sipariş Takibi (SSE)

```
Dealer: /orders/[id] sayfası
      │
      ▼ (SSE bağlantısı)
Laravel: GET /api/v1/orders/{id}/stream
      │
      ▼ (RabbitMQ consumer dinliyor)
RabbitMQ: order.status_changed event
      │
      ▼
Browser: sipariş durumu otomatik güncellenir (sayfa yenilemeden)
```

### correlation_id — Frontend Entegrasyonu

```typescript
// Her API isteğinde correlation_id gönderilir
// Kullanıcının aksiyonu → Kibana'da uçtan uca takip edilebilir

const correlationId = crypto.randomUUID();

fetch('/api/v1/orders', {
  headers: {
    'X-Correlation-ID': correlationId,  // Frontend'den gelen ID
    'Authorization': `Bearer ${token}`,
  }
});

// Hata olunca kullanıcıya gösterilir:
// "Hata kodu: abc-123... — Destek ekibine bildirin"
// Destek ekibi Kibana'da correlation_id ile arar
```

### Yeni Test Dosyaları

```
frontend/
└── __tests__/
    ├── unit/
    │   ├── components/
    │   │   ├── OrderCard.test.tsx      # Sipariş kartı render
    │   │   ├── CreditGauge.test.tsx    # Kredi limiti göstergesi
    │   │   └── StatusBadge.test.tsx    # Durum badge renkleri
    │   └── hooks/
    │       ├── useOrders.test.ts       # TanStack Query hook
    │       └── useSSE.test.ts          # SSE bağlantı hook
    └── integration/
        ├── OrderFlow.test.tsx          # Login → Sipariş → Ödeme
        ├── AdminOrderStatus.test.tsx   # Admin durum güncelleme
        └── RealTimeUpdate.test.tsx     # SSE ile durum güncellemesi
```

### Makefile Eklemeleri
```bash
make frontend-dev    # next dev (port 3001)
make frontend-build  # next build
make frontend-test   # jest --watchAll
make frontend-lint   # eslint + typescript check
```

---

## 6. Sprint 5 — Kaos Testleri

### Felsefe

> "Sisteminizin ne zaman bozulacağını bilmiyorsanız, bozulduğunda hazır değilsinizdir."
> — Netflix Chaos Engineering ekibi

Kaos testi şu soruları yanıtlar:
- RabbitMQ düşünce siparişler kaybolur mu?
- ES yazma kesilince uygulama çöker mi?
- MySQL bağlantısı kesilince queue worker ne yapar?
- Yüksek latency altında timeout yönetimi çalışıyor mu?
- Frontend, backend çöktüğünde kullanıcıya ne gösterir?

### Kaos Senaryoları

#### Senaryo 1: RabbitMQ Bağlantı Kesilmesi
```bash
# Saldırı: RabbitMQ container'ı ani durdur
docker stop obs_rabbitmq

# Beklenen davranış:
# - Yeni siparişler kabul edilmeli (circuit breaker açık)
# - Job'lar fallback queue'ya (database driver) düşmeli
# - Kibana'da "rabbitmq.connection_lost" logu görünmeli
# - RabbitMQ geri gelince backlog işlenmeli

# Kurtarma testi:
docker start obs_rabbitmq
# → DLQ'daki mesajlar otomatik retry başlamalı
```

#### Senaryo 2: Elasticsearch Yazma Kesilmesi
```bash
# Saldırı: ES container'ı durdur
docker stop obs_elasticsearch

# Beklenen davranış:
# - HTTP API çalışmaya devam etmeli
# - Audit log yazma başarısız olmalı ama sipariş oluşturulabilmeli
# - Kibana'da log görünmez ama uygulama çökmemeli
# - Circuit breaker: ES'e yazma denenmiyor (5dk timeout)

# Metrik: ES down iken HTTP error rate artmamalı
```

#### Senaryo 3: MySQL Yavaşlatma (Latency Injection)
```bash
# Araç: tc (traffic control) ile MySQL bağlantısına 500ms gecikme
# Beklenen: P95 < 1000ms, timeout hataları değil graceful degradation
# Circuit breaker açılınca cache'den servis edilmeli
```

#### Senaryo 4: Memory Pressure
```bash
# Araç: stress-ng ile bellek baskısı
# Beklenen: Laravel PHP-FPM OOM yerine 503 dönmeli
# Queue worker graceful shutdown yapmalı
```

#### Senaryo 5: Network Partition (Split Brain)
```bash
# Senaryo: Frontend → API bağlantısı kesilir
# Beklenen:
# - Frontend retry logic çalışmalı (exponential backoff)
# - Kullanıcıya anlamlı hata mesajı gösterilmeli
# - correlation_id ile hata Kibana'da izlenebilmeli
```

#### Senaryo 6: Cascading Failure
```bash
# Senaryo: Önce ES yavaşlar → queue birikir → MySQL bağlantı havuzu dolar
# Beklenen:
# - Circuit breaker'lar domino etkisini engellemeli
# - Her servis bağımsız olarak degrade olabilmeli
# - Grafana'da cascade grafik görünmeli
```

### Kaos Test Altyapısı

| Araç | Kullanım |
|------|----------|
| **Chaos Monkey for Docker** | Container random kill |
| **Pumba** | Network latency/loss injection |
| **Toxiproxy** | TCP proxy ile gecikme/hata enjeksiyonu |
| **stress-ng** | CPU/bellek baskısı |

### Steady-State Hipotezi

Her kaos testinden önce "normal durum" tanımlanır:

```yaml
# Her senaryo için steady-state
steady_state:
  http_error_rate: < 0.1%
  http_p95_latency: < 200ms
  queue_depth: < 100
  es_index_lag: < 5s
  active_consumers: >= 2
```

Kaos saldırısı sonrası sistem bu değerlere dönebiliyorsa test **geçer**.

### Yeni Test Dosyaları

```
tests/
└── Chaos/
    ├── RabbitMQFailoverTest.php       # RabbitMQ düşünce fallback çalışıyor mu?
    ├── ElasticsearchCircuitTest.php   # ES circuit breaker devreye giriyor mu?
    ├── DatabaseLatencyTest.php        # Yüksek DB latency'de graceful degradation
    ├── MemoryPressureTest.php         # OOM durumunda graceful shutdown
    └── CascadeFailureTest.php         # Domino etkisi engelleniyor mu?
```

### Makefile Eklemeleri
```bash
make chaos-rabbitmq    # RabbitMQ failover testi
make chaos-es          # ES circuit breaker testi
make chaos-db          # DB latency injection
make chaos-report      # Kaos test sonuç raporu (Grafana snapshot)
```

---

## 7. Bağımlılık Grafiği

```
Mevcut Durum (✅)
├── Laravel 11 API
├── MySQL
├── Sanctum Auth
├── Domain (Pipeline, State Machine)
├── Structured Logging (JSON + correlation_id)
├── Observability Stack (Prometheus + Grafana + ES + Kibana + Filebeat)
└── Test Suite (134 test — Unit + Feature)

Sprint 1: RabbitMQ (bloke eden: hiçbir şey)
├── docker-compose + rabbitmq container
├── vladimir-yuldashev/laravel-queue-rabbitmq
├── Exchange/Queue tasarımı
├── Dead Letter Queue
├── Grafana: RabbitMQ dashboard
└── Testler: Queue/

Sprint 2: ES Okuma/Yazma (bloke eden: Sprint 1 — consumer'lar ES'e yazacak)
├── elastic/elasticsearch-php paketi
├── Audit trail indeksi (b2b-audit-*)
├── Dealer activity indeksi
├── Yeni API endpoint'leri (/audit-trail, /analytics)
├── Kibana: Audit + Analytics dashboard
└── Testler: Elasticsearch/

Sprint 3: Big Data (bloke eden: Sprint 1 + 2 — gerçek queue + ES lazım)
├── Artillery.io kurulumu
├── k6 kurulumu
├── Artisan queue:flood command
├── 100k seeder
├── Grafana: Load test dashboard
└── Testler: Load/

Sprint 4: Frontend (bloke eden: Sprint 2 — ES'ten veri okunacak)
├── Next.js 15 projesi (frontend/ klasörü)
├── Dealer + Admin + Warehouse panelleri
├── SSE real-time entegrasyonu (RabbitMQ → SSE)
├── correlation_id frontend'den gönderilir
└── Testler: frontend/__tests__/

Sprint 5: Kaos (bloke eden: Sprint 1+2+3+4 — hepsi ayakta olmalı)
├── Toxiproxy kurulumu
├── Pumba kurulumu
├── Chaos senaryoları
├── Steady-state hipotezi tanımları
└── Testler: Chaos/
```

---

## Özet Tablo

| Sprint | Süre | Yeni Bileşen | Yeni Test | Yeni Grafana/Kibana |
|--------|------|--------------|-----------|---------------------|
| **1 — RabbitMQ** | 1 hafta | RabbitMQ + 4 queue | Queue/ (6 test) | RabbitMQ dashboard |
| **2 — ES R/W** | 1 hafta | elasticsearch-php + 4 endpoint | Elasticsearch/ (8 test) | Audit + Analytics dashboard |
| **3 — Big Data** | 1 hafta | Artillery + k6 + seeder | Load/ (4 test) | Load test dashboard |
| **4 — Frontend** | 2 hafta | Next.js 15 | frontend/__tests__ (12 test) | — (Grafana embed) |
| **5 — Kaos** | 1 hafta | Toxiproxy + Pumba | Chaos/ (5 test) | Chaos dashboard |

**Toplam:** ~6 hafta, **~35 yeni test**, **4 yeni Grafana dashboard**, **2 yeni Kibana dashboard**
---

## 📋 İlerleme Takibi

> Her adım tamamlandığında bu bölüm güncellenir.
> Format: `[ ]` bekliyor · `[~]` devam ediyor · `[x]` tamamlandı

### Sprint 1 — RabbitMQ

- [x] **S1.1** — docker-compose.yml'e RabbitMQ + rabbitmq_exporter container eklendi
- [x] **S1.2** — `vladimir-yuldashev/laravel-queue-rabbitmq` paketi kuruldu (v14.4)
- [x] **S1.3** — `.env` + `config/queue.php` RabbitMQ bağlantısı eklendi
- [x] **S1.4** — Exchange & Queue yapısı tanımlandı (`RabbitMQServiceProvider`) + `bootstrap/providers.php`'e kayıt
- [x] **S1.5** — Dead Letter Queue (DLQ) konfigüre edildi (`b2b.failed` exchange, `x-dead-letter-exchange` arguments)
- [x] **S1.6** — `ProcessFulfillmentJob` oluşturuldu (`fulfillment.queue`, order.paid routing key)
- [x] **S1.7** — `ProcessRefundJob` oluşturuldu (`refund.queue`, order.cancelled routing key)
- [x] **S1.8** — `WriteAuditLogJob` oluşturuldu (`audit.queue`, order.* routing key)
- [x] **S1.9** — `rabbitmq_exporter` Prometheus scrape target eklendi (`prometheus.yml`)
- [x] **S1.10** — Makefile komutları eklendi (`rabbitmq`, `queue-status`, `queue-purge`, `worker`)
- [x] **S1.11** — Unit testler yazıldı: `MessageSerializationTest` (18 test), `RabbitMQConnectionTest` (12 test, `ROUTING_KEYS` sabiti eklendi)
- [x] **S1.12** — Feature testler yazıldı: `OrderEventPublishTest` (18 test), `InvoiceJobConsumerTest` (13 test), `DlqRetryTest` (12 test), `RabbitMQIntegrationTest` (10 test)
- [x] **S1.13** — `php artisan test` → **218/218 test geçiyor** ✅ (134 → 218, +84 yeni test)
- [x] **S1.14** — `exchange_routing_key='%s'` düzeltmesi: queue adı = routing key, end-to-end mesaj akışı doğrulandı
- [x] **S1.15** — RabbitMQ container `healthy` ✅, `rabbitmq_exporter` ayakta ✅, 5 queue + binding aktif ✅

### Sprint 2 — Elasticsearch Okuma/Yazma

- [x] **S2.1** — `elastic/elasticsearch-php` paketi kuruldu (`elasticsearch/elasticsearch:^8.0`)
- [x] **S2.2** — `ElasticsearchService` oluşturuldu (`ElasticsearchClientInterface` + `ElasticsearchClientAdapter` + circuit breaker)
- [x] **S2.3** — `b2b-audit-*` indeks mapping tanımlandı ve ES'e uygulandı
- [x] **S2.4** — `WriteAuditLogJob` ES'e yazıyor (`handle(ElasticsearchService $es)` DI)
- [x] **S2.5** — `/orders/{id}/audit-trail` endpoint'i eklendi (`AuditController@auditTrail`)
- [x] **S2.6** — `/dealer/activity` endpoint'i eklendi (`AuditController@dealerActivity`)
- [x] **S2.7** — `/admin/analytics/orders` endpoint'i eklendi (`AuditController@orderAnalytics`)
- [x] **S2.8** — `/admin/logs/errors` endpoint'i eklendi (`AuditController@errorLogs`)
- [x] **S2.9** — Kibana: 3 dashboard + 1 index pattern + 9 visualization oluşturuldu (`scripts/kibana_provision.py`, `make kibana-provision`)
- [x] **S2.10** — Unit testler: `ElasticsearchServiceTest` (21 test)
- [x] **S2.11** — Feature testler: `AuditTrailTest` (8) + `DealerActivityTest` (7) + `OrderAnalyticsTest` (7) + `ErrorLogApiTest` (9) = 31 test
- [x] **S2.12** — `php artisan test` → **276/276 test geçiyor** ✅ (218 → 276, +58 yeni test)

### Sprint 3 — Big Data Testleri

- [x] **S3.1** — Artillery.io kuruldu (`artillery@2.0.30` global npm)
- [x] **S3.2** — Artillery senaryoları yazıldı: `artillery/load-test.yml` (4 faz, 4 senaryo, SLO ensure), `artillery/smoke-test.yml`, `artillery/stress-test.yml`, `artillery/processor.js`
- [x] **S3.3** — k6 kuruldu (`k6@v1.6.1` Homebrew), `k6/load-test.js` (ramping-vus, 5 group, özel metrikler, handleSummary)
- [x] **S3.4** — `php artisan queue:flood` Artisan command'ı oluşturuldu (5 job tipi, ağırlıklı dağılım, progress bar, dry-run)
- [x] **S3.5** — `LargeScaleSeeder` (50 dealer, 100k sipariş, bulk INSERT, 365 gün spread) + `elasticsearch:bulk-index` command (SLO >5000 doc/s, dry-run)
- [x] **S3.6** — Grafana: Load test dashboard eklendi (`docker/grafana/provisioning/dashboards/load-test-dashboard.json`, 41 panel, 4 row)
- [x] **S3.7** — PHPUnit Load testleri yazıldı: `tests/Load/` (28 test) → **304/304 test ✅**
- [x] **S3.8** — Makefile komutları eklendi (`load-test`, `k6-run`, `queue-flood`, `es-bulk-test`, `seed-large`, `test-load`, `load-dashboard` vb.)
- [x] **S3.9** — `scripts/slo_check.py` yazıldı ve Prometheus query'leri doğrulandı:
  - `laravel_http_request_duration_ms_bucket` (ms, _seconds değil) ✅
  - `laravel_http_requests_total{status_group="5xx"}` ✅
  - `rabbitmq_queue_messages_ready{queue!="failed.queue"}` ✅ (63 RabbitMQ metriği scrape ediliyor)
  - `rabbitmq_queue_messages_delivered_total` ✅
  - `rabbitmq_consumers`, `rabbitmq_messages_publish_rate` ✅
  - `elasticsearch_*` → Prometheus exporter yok (N/A gösterilir — Sprint 4'e ertelendi)
  - `node_cpu_seconds_total`, `node_memory_MemAvailable_bytes` ✅

### Sprint 4 — Frontend (Next.js 15)

- [ ] **S4.1** — `frontend/` klasörü oluşturuldu, Next.js 15 init
- [ ] **S4.2** — Tailwind CSS + shadcn/ui kuruldu
- [ ] **S4.3** — TanStack Query + Zustand kuruldu
- [ ] **S4.4** — API client (`lib/api.ts`) — `correlation_id` header otomatik
- [ ] **S4.5** — Auth: login sayfası + token yönetimi
- [ ] **S4.6** — Dealer: dashboard, sipariş listesi, sipariş oluşturma
- [ ] **S4.7** — Admin: dashboard, sipariş yönetimi, analytics
- [ ] **S4.8** — Warehouse: stok yönetimi
- [ ] **S4.9** — SSE: real-time sipariş durum güncellemesi
- [ ] **S4.10** — Laravel: SSE endpoint (`/orders/{id}/stream`)
- [ ] **S4.11** — Frontend unit testleri (Jest + Testing Library)
- [ ] **S4.12** — Frontend integration testleri
- [ ] **S4.13** — Makefile komutları eklendi (`frontend-dev`, `frontend-build`)

### Sprint 5 — Kaos Testleri

- [ ] **S5.1** — Toxiproxy kuruldu + docker-compose'a eklendi
- [ ] **S5.2** — Pumba kuruldu
- [ ] **S5.3** — Steady-state baseline ölçüldü (Grafana snapshot)
- [ ] **S5.4** — Senaryo 1: RabbitMQ failover testi
- [ ] **S5.5** — Senaryo 2: ES circuit breaker testi
- [ ] **S5.6** — Senaryo 3: MySQL latency injection testi
- [ ] **S5.7** — Senaryo 4: Memory pressure testi
- [ ] **S5.8** — Senaryo 5: Network partition testi
- [ ] **S5.9** — Senaryo 6: Cascading failure testi
- [ ] **S5.10** — PHPUnit Chaos testleri: `tests/Chaos/`
- [ ] **S5.11** — Grafana: Chaos dashboard eklendi
- [ ] **S5.12** — Makefile komutları eklendi (`chaos-*`)

---

### 🏁 Genel Durum

| Sprint | Durum | Tamamlanan | Toplam |
|--------|-------|-----------|--------|
| S1 — RabbitMQ | ✅ Tamamlandı | 15 | 15 |
| S2 — ES R/W | ✅ Tamamlandı | 12 | 12 |
| S3 — Big Data | ✅ Tamamlandı | 9 | 9 |
| S4 — Frontend | ⏳ Bekliyor | 0 | 13 |
| S5 — Kaos | ⏳ Bekliyor | 0 | 12 |

**Toplam:** 36 / 61 tamamlandı · **Testler: 304/304 ✅**
