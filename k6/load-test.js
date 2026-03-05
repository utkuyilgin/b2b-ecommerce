/**
 * k6 Yük Testi — B2B E-Commerce
 * Sprint 3 / S3.3
 *
 * Senaryo: Login → Ürün Listeleme → Sipariş Oluşturma → Sipariş Sorgulama
 *
 * Kullanım:
 *   make k6-run            → varsayılan yük testi
 *   make k6-smoke          → smoke testi (1 VU, 30s)
 *   make k6-stress         → stres testi (100 VU, 5 dakika)
 *
 * Çıktı formatı:
 *   k6 run --out json=k6/reports/result.json k6/load-test.js
 */

import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { Counter, Rate, Trend } from 'k6/metrics';
import { SharedArray } from 'k6/data';

// ── Özel metrikler ────────────────────────────────────────────────────────────
const orderCreated      = new Counter('orders_created_total');
const orderFailed       = new Counter('orders_failed_total');
const errorRate         = new Rate('error_rate');
const orderCreateTime   = new Trend('order_create_duration', true);
const productListTime   = new Trend('product_list_duration', true);
const orderDetailTime   = new Trend('order_detail_duration', true);

// ── Test konfigürasyonu ───────────────────────────────────────────────────────
export const options = {
  scenarios: {
    // Senaryo 1: Kademeli yük artışı
    ramp_up: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: [
        { duration: '60s',  target: 10 },  // ramp-up
        { duration: '120s', target: 20 },  // sustained
        { duration: '60s',  target: 50 },  // peak
        { duration: '60s',  target: 0  },  // cool-down
      ],
      gracefulRampDown: '10s',
    },
  },

  // ── SLO Eşikleri ───────────────────────────────────────────────────────────
  thresholds: {
    // HTTP yanıt süreleri
    http_req_duration:       ['p(95)<500', 'p(99)<1000'],
    // Özel metrikler
    order_create_duration:   ['p(95)<800'],
    product_list_duration:   ['p(95)<300'],
    order_detail_duration:   ['p(95)<400'],
    // Hata oranı
    http_req_failed:         ['rate<0.01'],
    error_rate:              ['rate<0.01'],
  },
};

// ── Sabitler ──────────────────────────────────────────────────────────────────
const BASE_URL     = __ENV.BASE_URL     || 'http://localhost:8888';
const DEALER_EMAIL = __ENV.DEALER_EMAIL || 'dealer@b2b.test';
const DEALER_PASS  = __ENV.DEALER_PASS  || 'password';
const ADMIN_EMAIL  = __ENV.ADMIN_EMAIL  || 'admin@b2b.test';
const ADMIN_PASS   = __ENV.ADMIN_PASS   || 'password';

// ── Ortak başlıklar ───────────────────────────────────────────────────────────
const headers = {
  'Content-Type': 'application/json',
  'Accept':       'application/json',
};

// ── Login yardımcı ────────────────────────────────────────────────────────────
function login(email, password) {
  const res = http.post(
    `${BASE_URL}/api/v1/auth/login`,
    JSON.stringify({ email, password }),
    { headers }
  );

  const ok = check(res, {
    'login: status 200': (r) => r.status === 200,
    'login: token var':  (r) => {
      try {
        return !!JSON.parse(r.body)?.data?.token;
      } catch {
        return false;
      }
    },
  });

  errorRate.add(!ok);

  if (!ok) return null;

  try {
    return JSON.parse(res.body)?.data?.token;
  } catch {
    return null;
  }
}

// ── Ana test akışı ────────────────────────────────────────────────────────────
export default function () {
  // VU'nun 1'de 5'i admin, geri kalanı dealer
  const isAdmin = __VU % 5 === 0;
  const email   = isAdmin ? ADMIN_EMAIL  : DEALER_EMAIL;
  const pass    = isAdmin ? ADMIN_PASS   : DEALER_PASS;

  // ── 1. Login ────────────────────────────────────────────────────────────────
  let token;
  group('1_login', () => {
    token = login(email, pass);
  });

  if (!token) {
    errorRate.add(1);
    sleep(1);
    return;
  }

  const authHeaders = { ...headers, Authorization: `Bearer ${token}` };

  // ── 2. Ürün Listesi ─────────────────────────────────────────────────────────
  let productId = null;
  group('2_product_list', () => {
    const start = Date.now();
    const res = http.get(
      `${BASE_URL}/api/v1/products?per_page=20&page=1`,
      { headers: authHeaders }
    );
    productListTime.add(Date.now() - start);

    const ok = check(res, {
      'products: status 200':  (r) => r.status === 200,
      'products: data array':  (r) => {
        try {
          return Array.isArray(JSON.parse(r.body)?.data);
        } catch {
          return false;
        }
      },
    });

    errorRate.add(!ok);

    if (ok) {
      try {
        const data = JSON.parse(res.body)?.data;
        if (data?.length > 0) {
          productId = data[0].id;
        }
      } catch { /* ignore */ }
    }
  });

  sleep(1);

  // ── 3. Sipariş Oluştur (sadece dealer) ─────────────────────────────────────
  let orderId = null;
  if (!isAdmin && productId) {
    group('3_create_order', () => {
      const qty     = Math.floor(Math.random() * 3) + 1;
      const payload = JSON.stringify({
        items: [{ product_id: productId, quantity: qty }],
      });

      const start = Date.now();
      const res = http.post(
        `${BASE_URL}/api/v1/orders`,
        payload,
        { headers: authHeaders }
      );
      orderCreateTime.add(Date.now() - start);

      const ok = check(res, {
        'order: status 201':       (r) => r.status === 201,
        'order: id var':           (r) => {
          try {
            return !!JSON.parse(r.body)?.data?.id;
          } catch {
            return false;
          }
        },
        'order: order_number var': (r) => {
          try {
            return !!JSON.parse(r.body)?.data?.order_number;
          } catch {
            return false;
          }
        },
      });

      errorRate.add(!ok);

      if (ok) {
        orderCreated.add(1);
        try {
          orderId = JSON.parse(res.body)?.data?.id;
        } catch { /* ignore */ }
      } else {
        // 422 stok yetersiz — normal sayılabilir
        if (res.status !== 422) {
          orderFailed.add(1);
        }
      }
    });

    sleep(1);
  }

  // ── 4. Sipariş Detayı ───────────────────────────────────────────────────────
  if (orderId) {
    group('4_order_detail', () => {
      const start = Date.now();
      const res = http.get(
        `${BASE_URL}/api/v1/orders/${orderId}`,
        { headers: authHeaders }
      );
      orderDetailTime.add(Date.now() - start);

      check(res, {
        'order_detail: status 200': (r) => r.status === 200,
        'order_detail: status var': (r) => {
          try {
            return !!JSON.parse(r.body)?.data?.status;
          } catch {
            return false;
          }
        },
      });
    });

    sleep(0.5);
  }

  // ── 5. Admin: Sipariş Listesi ───────────────────────────────────────────────
  if (isAdmin) {
    group('5_admin_orders', () => {
      const res = http.get(
        `${BASE_URL}/api/v1/orders?per_page=50`,
        { headers: authHeaders }
      );
      check(res, {
        'admin_orders: status 200': (r) => r.status === 200,
      });
    });

    sleep(0.5);
  }

  sleep(1);
}

// ── Özet rapor ────────────────────────────────────────────────────────────────
export function handleSummary(data) {
  const summary = {
    timestamp:  new Date().toISOString(),
    sprint:     'Sprint 3 — Big Data Tests',
    slo: {
      p95_http_ms:     data.metrics?.http_req_duration?.values?.['p(95)']?.toFixed(2),
      p99_http_ms:     data.metrics?.http_req_duration?.values?.['p(99)']?.toFixed(2),
      p95_order_ms:    data.metrics?.order_create_duration?.values?.['p(95)']?.toFixed(2),
      error_rate_pct:  ((data.metrics?.http_req_failed?.values?.rate || 0) * 100).toFixed(3),
      orders_created:  data.metrics?.orders_created_total?.values?.count,
      orders_failed:   data.metrics?.orders_failed_total?.values?.count,
      total_requests:  data.metrics?.http_reqs?.values?.count,
      rps_avg:         data.metrics?.http_reqs?.values?.rate?.toFixed(2),
    },
    thresholds_passed: Object.entries(data.thresholds || {}).reduce(
      (acc, [key, val]) => { acc[key] = !val.ok ? '❌ FAILED' : '✅ PASSED'; return acc; },
      {}
    ),
  };

  // Konsol özeti
  console.log('\n══════════════════════════════════════════════════');
  console.log('  k6 Yük Testi Özeti — B2B E-Commerce Sprint 3');
  console.log('══════════════════════════════════════════════════');
  console.log(`  Toplam İstek   : ${summary.slo.total_requests}`);
  console.log(`  Ort. RPS       : ${summary.slo.rps_avg}`);
  console.log(`  P95 Yanıt      : ${summary.slo.p95_http_ms} ms`);
  console.log(`  P99 Yanıt      : ${summary.slo.p99_http_ms} ms`);
  console.log(`  Hata Oranı     : ${summary.slo.error_rate_pct} %`);
  console.log(`  Oluşan Sipariş : ${summary.slo.orders_created}`);
  console.log(`  Başarısız Sip. : ${summary.slo.orders_failed}`);
  console.log('══════════════════════════════════════════════════\n');

  return {
    'k6/reports/summary.json': JSON.stringify(summary, null, 2),
    stdout: '\n',
  };
}
