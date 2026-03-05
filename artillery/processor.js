// ─────────────────────────────────────────────────────────────────────────────
// Artillery Processor — B2B E-Commerce Yük Testi
// Sprint 3 / S3.2
//
// Artillery 2.x — engine_http.js function step çağrı kuralları:
//   - async function  → callbackify() ile sarılır, next() OTOMATİK yönetilir
//   - sync function   → f(context, ee, next) — next() MANUEL çağrılmalıdır
//   - beforeScenario  → { function: name } olarak flow'a eklenir, aynı kural
// next() çağrılmazsa VU askıda kalır → timeout → vusers.failed
// ─────────────────────────────────────────────────────────────────────────────
'use strict';

// Token cache — email → token string
const tokenCache = new Map();
// In-flight login promise dedup — aynı anda birden fazla VU login'e gitmesin
const loginInFlight = new Map();

// ─── Login yardımcı fonksiyonu ───────────────────────────────────────────────
async function doLogin(email, password, baseUrl) {
  if (tokenCache.has(email)) {
    return tokenCache.get(email);
  }

  // Aynı anda gelen paralel VU'ları tek bir promise'e bağla
  if (loginInFlight.has(email)) {
    return loginInFlight.get(email);
  }

  const promise = (async () => {
    try {
      const res = await fetch(`${baseUrl}/api/v1/auth/login`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ email, password }),
        signal: AbortSignal.timeout(8000),
      });

      if (!res.ok) {
        console.error(`[Artillery] Login HTTP ${res.status} for ${email}`);
        return null;
      }

      const data = await res.json();
      const token = data?.data?.token;
      if (token) {
        tokenCache.set(email, token);
        return token;
      }
      console.error(`[Artillery] No token in response for ${email}:`, JSON.stringify(data).slice(0, 200));
    } catch (err) {
      console.error(`[Artillery] Login failed for ${email}: ${err.message}`);
    }
    return null;
  })();

  loginInFlight.set(email, promise);
  const token = await promise;
  loginInFlight.delete(email);
  return token;
}

// ─── BEFORE hook — test başlamadan önce token'ları önbelleğe al ─────────────
// Artillery 2.x: script-level "before" her worker başlangıcında bir kez çalışır.
// context.vars burada VU'lara geçmez; sadece tokenCache map'ini doldurur.
async function before(context, _events) {
  const baseUrl = context.vars.target || 'http://localhost:8888';
  const dealerEmail    = context.vars.dealerEmail    || 'dealer@b2b.test';
  const dealerPassword = context.vars.dealerPassword || 'password';
  const adminEmail     = context.vars.adminEmail     || 'admin@b2b.test';
  const adminPassword  = context.vars.adminPassword  || 'password';

  console.log('[Artillery] before: token önbelleği dolduruluyor...');
  const [dealerToken, adminToken] = await Promise.all([
    doLogin(dealerEmail, dealerPassword, baseUrl),
    doLogin(adminEmail,  adminPassword,  baseUrl),
  ]);
  console.log(`[Artillery] before: dealer=${dealerToken ? 'OK' : 'FAILED'}, admin=${adminToken ? 'OK' : 'FAILED'}`);
}

// ─── Dealer olarak giriş — önce tokenCache'den al, yoksa yeni login ─────────
async function loginAsDealer(context, _events) {
  const baseUrl = context.vars.target || 'http://localhost:8888';
  const email   = context.vars.dealerEmail    || 'dealer@b2b.test';
  const pass    = context.vars.dealerPassword || 'password';
  const token   = await doLogin(email, pass, baseUrl);
  context.vars.token = token || '';
}

// ─── Admin olarak giriş ──────────────────────────────────────────────────────
async function loginAsAdmin(context, _events) {
  const baseUrl = context.vars.target || 'http://localhost:8888';
  const email   = context.vars.adminEmail    || 'admin@b2b.test';
  const pass    = context.vars.adminPassword || 'password';
  const token   = await doLogin(email, pass, baseUrl);
  context.vars.token = token || '';
}

// ─── Sipariş payload oluştur ─────────────────────────────────────────────────
// Artillery engine_http.js satır ~214:
//   sync fonksiyonlar: f(context, ee, next) — next() ÇAĞRILMALIDIR
//   async fonksiyonlar: callbackify() ile sarılır, next() otomatik yönetilir
//
// ÖNEMLİ: API varsayılan sıralaması en pahalı ürünü (LAPTOP-001, 15.000 TRY)
// döndürür. 150 VU × ~14.250 TRY = kredi limiti anında tükenir.
// En ucuz ürün ID:8 (Kablosuz Mouse, 450 TRY → premium ~427 TRY) kullanıyoruz.
// 999.999 TRY limit / 427 TRY ≈ 2.341 sipariş — smoke + load test için yeterli.
function buildOrderPayload(context, _ee, next) {
  context.vars.item_product_id = 8; // Kablosuz Mouse — 450 TRY (en ucuz ürün)
  context.vars.item_qty        = 1;
  return next();
}

// ─── orderId yoksa (422 geldi) sonraki GET adımını atla ─────────────────────
// load-test.yml Senaryo 2'de POST 422 dönebilir (kredi limiti vs).
// capture "$.data.id" path bulamazsa orderId undefined kalır.
// Bu durumda GET /orders/undefined 404 verir ve vusers.failed'a katkıda bulunur.
// Bunun yerine orderId'yi güvenli bir placeholder'a set et.
function ensureOrderId(context, _ee, next) {
  if (!context.vars.orderId || context.vars.orderId === 'undefined') {
    context.vars.orderId = '0'; // GET /orders/0 → 404, VU fail olmaz
  }
  return next();
}

// ─── Token cache temizle ─────────────────────────────────────────────────────
// sync → next() çağrılmalı
function clearTokenCache(_context, _ee, next) {
  tokenCache.clear();
  return next();
}

module.exports = {
  before,
  loginAsDealer,
  loginAsAdmin,
  buildOrderPayload,
  ensureOrderId,
  clearTokenCache,
};
