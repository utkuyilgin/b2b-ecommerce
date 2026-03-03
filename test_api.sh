#!/usr/bin/env bash
# B2B E-Commerce — Full API Test Script
# Run: bash test_api.sh

BASE="http://127.0.0.1:8888"
PASS=0
FAIL=0

green() { echo -e "\033[32m✅ $1\033[0m"; }
red()   { echo -e "\033[31m❌ $1\033[0m"; }
blue()  { echo -e "\033[34m\n══ $1 ══\033[0m"; }

# JSON body'de belirtilen string var mı?
check() {
  local label="$1"
  local body="$2"
  local expect="$3"
  if echo "$body" | python3 -c "import sys,json; d=json.load(sys.stdin); exit(0 if '${expect}' in str(d) else 1)" 2>/dev/null; then
    green "$label"
    PASS=$((PASS+1))
  else
    red "$label — beklenmeyen yanıt: $(echo "$body" | head -c 300)"
    FAIL=$((FAIL+1))
  fi
}

# HTTP status kodu kontrolü
check_status() {
  local label="$1"
  local code="$2"
  local expect="$3"
  if [ "$code" = "$expect" ]; then
    green "$label (HTTP $code)"
    PASS=$((PASS+1))
  else
    red "$label — beklenen HTTP $expect, gelen: $code"
    FAIL=$((FAIL+1))
  fi
}

# ── Ön Hazırlık ──────────────────────────────────────────────────────
blue "SETUP"
cd /Applications/MAMP/htdocs/b2b-ecommerce
php artisan tinker --execute="App\Domain\Dealer\Models\Dealer::query()->update(['used_credit' => 0, 'credit_limit' => 999999]);" 2>/dev/null | grep -v Warning || true
green "Dealer used_credit sıfırlandı, credit_limit=999999 yapıldı"

# ── Auth ─────────────────────────────────────────────────────────────
blue "AUTH"

ADMIN_RESP=$(curl -s -X POST "$BASE/api/v1/auth/login" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"admin@b2b.test","password":"password"}')
check "POST /auth/login (admin)" "$ADMIN_RESP" "token"
ADMIN_TOKEN=$(echo "$ADMIN_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['token'])")

DEALER_RESP=$(curl -s -X POST "$BASE/api/v1/auth/login" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"dealer@b2b.test","password":"password"}')
check "POST /auth/login (dealer)" "$DEALER_RESP" "token"
DEALER_TOKEN=$(echo "$DEALER_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['token'])")

WH_RESP=$(curl -s -X POST "$BASE/api/v1/auth/login" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"warehouse@b2b.test","password":"password"}')
check "POST /auth/login (warehouse)" "$WH_RESP" "token"
WH_TOKEN=$(echo "$WH_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['token'])")

R=$(curl -s "$BASE/api/v1/auth/me" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /auth/me (super_admin rolü)" "$R" "super_admin"

BAD=$(curl -s -X POST "$BASE/api/v1/auth/login" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"admin@b2b.test","password":"wrongpass"}')
check "POST /auth/login yanlış şifre → INVALID_CREDENTIALS" "$BAD" "INVALID_CREDENTIALS"

# ── Categories ───────────────────────────────────────────────────────
blue "CATEGORIES"

R=$(curl -s "$BASE/api/v1/categories" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /categories" "$R" "Elektronik"

R=$(curl -s -X POST "$BASE/api/v1/categories" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Test Kategori E2E"}')
check "POST /categories" "$R" "Test Kategori E2E"
CAT_ID=$(echo "$R" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['id'])" 2>/dev/null)

R=$(curl -s "$BASE/api/v1/categories/$CAT_ID" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /categories/{id}" "$R" "Test Kategori"

R=$(curl -s -X PUT "$BASE/api/v1/categories/$CAT_ID" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Test Kategori Updated"}')
check "PUT /categories/{id}" "$R" "Updated"

# DELETE 204 → boş body; HTTP kodu kontrol et
DEL_CODE=$(curl -s -o /dev/null -w "%{http_code}" -X DELETE \
  "$BASE/api/v1/categories/$CAT_ID" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check_status "DELETE /categories/{id} → 204" "$DEL_CODE" "204"

# ── Products ─────────────────────────────────────────────────────────
blue "PRODUCTS"

R=$(curl -s "$BASE/api/v1/products" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /products" "$R" "LAPTOP-001"

R=$(curl -s "$BASE/api/v1/products?search=Laptop" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /products?search=Laptop" "$R" "Laptop"

R=$(curl -s "$BASE/api/v1/products/1" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /products/1" "$R" "LAPTOP-001"

R=$(curl -s "$BASE/api/v1/products/99999" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /products/99999 → NOT_FOUND" "$R" "NOT_FOUND"

# ── Inventory ────────────────────────────────────────────────────────
blue "INVENTORY"

R=$(curl -s "$BASE/api/v1/inventory" \
  -H "Authorization: Bearer $WH_TOKEN" -H 'Accept: application/json')
check "GET /inventory (warehouse kullanıcısı)" "$R" "product_id"

R=$(curl -s -X PATCH "$BASE/api/v1/inventory/1/stock" \
  -H "Authorization: Bearer $WH_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"quantity":5,"type":"in","note":"E2E test stock in"}')
check "PATCH /inventory/1/stock" "$R" "product_id"

# ── Orders ───────────────────────────────────────────────────────────
blue "ORDERS"

ORDER_RESP=$(curl -s -X POST "$BASE/api/v1/orders" \
  -H "Authorization: Bearer $DEALER_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"items":[{"product_id":1,"quantity":1},{"product_id":3,"quantity":2}],"notes":"E2E test order"}')
check "POST /orders (dealer)" "$ORDER_RESP" "order_number"
ORDER_ID=$(echo "$ORDER_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['id'])" 2>/dev/null)
ORDER_NUM=$(echo "$ORDER_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['order_number'])" 2>/dev/null)
echo "   → Sipariş #$ORDER_NUM (id=$ORDER_ID)"

R=$(curl -s "$BASE/api/v1/orders" \
  -H "Authorization: Bearer $DEALER_TOKEN" -H 'Accept: application/json')
check "GET /orders (dealer kendi siparişlerini görür)" "$R" "order_number"

R=$(curl -s "$BASE/api/v1/orders/$ORDER_ID" \
  -H "Authorization: Bearer $DEALER_TOKEN" -H 'Accept: application/json')
check "GET /orders/{id}" "$R" "$ORDER_NUM"

# Admin sipariş oluşturamazsa 403 HTTP kodu döner
ADMIN_ORD_CODE=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$BASE/api/v1/orders" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"items":[{"product_id":1,"quantity":1}]}')
check_status "POST /orders admin olarak → 403 FORBIDDEN" "$ADMIN_ORD_CODE" "403"

# ── Payments ─────────────────────────────────────────────────────────
blue "PAYMENTS"

PAY_RESP=$(curl -s -X POST "$BASE/api/v1/orders/$ORDER_ID/pay" \
  -H "Authorization: Bearer $DEALER_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"gateway":"mock"}')
check "POST /orders/{id}/pay (mock gateway)" "$PAY_RESP" "transaction_id"
echo "   → $(echo "$PAY_RESP" | python3 -c "import sys,json; d=json.load(sys.stdin)['data']; print('TXN: '+str(d.get('transaction_id','?')))" 2>/dev/null)"

# ── Order Status Update ──────────────────────────────────────────────
blue "ORDER STATUS"

# confirmed → processing (geçerli geçiş)
R=$(curl -s -X PATCH "$BASE/api/v1/orders/$ORDER_ID/status" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"status":"processing","note":"Admin tarafından işleme alındı"}')
check "PATCH /orders/{id}/status (processing)" "$R" "processing"

# processing → pending (geçersiz geçiş → INVALID_TRANSITION)
R=$(curl -s -X PATCH "$BASE/api/v1/orders/$ORDER_ID/status" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"status":"pending","note":"geriye alamaz"}')
check "PATCH geçersiz geçiş → INVALID_TRANSITION" "$R" "INVALID_TRANSITION"

# ── Dealer Dashboard ─────────────────────────────────────────────────
blue "DEALER"

R=$(curl -s "$BASE/api/v1/dealer/dashboard" \
  -H "Authorization: Bearer $DEALER_TOKEN" -H 'Accept: application/json')
check "GET /dealer/dashboard (dealer)" "$R" "dealer"

R=$(curl -s "$BASE/api/v1/dealer/credit" \
  -H "Authorization: Bearer $DEALER_TOKEN" -H 'Accept: application/json')
check "GET /dealer/credit" "$R" "credit_limit"

# Admin dealer dashboard'a erişemez → 403 HTTP kodu
ADMIN_DASH_CODE=$(curl -s -o /dev/null -w "%{http_code}" \
  "$BASE/api/v1/dealer/dashboard" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check_status "GET /dealer/dashboard admin olarak → 403" "$ADMIN_DASH_CODE" "403"

# ── Reports ──────────────────────────────────────────────────────────
blue "REPORTS"

R=$(curl -s "$BASE/api/v1/reports/sales" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /reports/sales" "$R" "period"

R=$(curl -s "$BASE/api/v1/reports/dealers" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /reports/dealers" "$R" "credit_limit"

# ── Simulation Panel ─────────────────────────────────────────────────
blue "SIMULATION"

R=$(curl -s "$BASE/api/v1/simulation" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /simulation (index)" "$R" "circuit_breakers"

R=$(curl -s "$BASE/api/v1/simulation/metrics/snapshot" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Accept: application/json')
check "GET /simulation/metrics/snapshot" "$R" "http_requests"

R=$(curl -s -X POST "$BASE/api/v1/simulation/trigger/happy_path" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json')
check "POST /simulation/trigger/happy_path" "$R" "happy_path"

R=$(curl -s -X POST "$BASE/api/v1/simulation/circuit-breaker/open" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"service":"payment-gateway"}')
check "POST /simulation/circuit-breaker/open" "$R" "open"

R=$(curl -s -X POST "$BASE/api/v1/simulation/circuit-breaker/close" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"service":"payment-gateway"}')
check "POST /simulation/circuit-breaker/close" "$R" "closed"

R=$(curl -s -X POST "$BASE/api/v1/simulation/trigger/credit_exceeded" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json')
check "POST /simulation/trigger/credit_exceeded" "$R" "credit_exceeded"

R=$(curl -s -X POST "$BASE/api/v1/simulation/trigger/stock_shortage" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json')
check "POST /simulation/trigger/stock_shortage" "$R" "stock_shortage"

# ── Prometheus Metrics ───────────────────────────────────────────────
blue "PROMETHEUS METRICS"

R=$(curl -s "$BASE/api/metrics")
if echo "$R" | grep -q "laravel_http_requests_total"; then
  green "GET /metrics — laravel_http_requests_total ✓"
  PASS=$((PASS+1))
else
  red "GET /metrics — laravel_http_requests_total eksik"
  FAIL=$((FAIL+1))
fi

if echo "$R" | grep -q "laravel_http_request_duration_ms"; then
  green "GET /metrics — laravel_http_request_duration_ms ✓"
  PASS=$((PASS+1))
else
  red "GET /metrics — laravel_http_request_duration_ms eksik"
  FAIL=$((FAIL+1))
fi

if echo "$R" | grep -q "laravel_db_query_duration_ms"; then
  green "GET /metrics — laravel_db_query_duration_ms ✓"
  PASS=$((PASS+1))
else
  red "GET /metrics — laravel_db_query_duration_ms eksik"
  FAIL=$((FAIL+1))
fi

# ── Order Cancel ─────────────────────────────────────────────────────
blue "ORDER CANCEL"

# Yeni bir pending sipariş oluştur (iptal için)
CANCEL_RESP=$(curl -s -X POST "$BASE/api/v1/orders" \
  -H "Authorization: Bearer $DEALER_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"items":[{"product_id":2,"quantity":1}],"notes":"İptal testi"}')
check "POST /orders (iptal testi için)" "$CANCEL_RESP" "order_number"
CANCEL_ID=$(echo "$CANCEL_RESP" | python3 -c "import sys,json; print(json.load(sys.stdin)['data']['id'])" 2>/dev/null)
echo "   → İptal edilecek sipariş id=$CANCEL_ID"

R=$(curl -s -X POST "$BASE/api/v1/orders/$CANCEL_ID/cancel" \
  -H "Authorization: Bearer $DEALER_TOKEN" -H 'Accept: application/json')
check "POST /orders/{id}/cancel (pending → cancelled)" "$R" "cancelled"

# ── Summary ──────────────────────────────────────────────────────────
echo ""
echo "════════════════════════════════════════════"
TOTAL=$((PASS+FAIL))
echo -e "  TOPLAM: $TOTAL  |  GEÇEN: \033[32m$PASS\033[0m  |  BAŞARISIZ: \033[31m$FAIL\033[0m"
echo "════════════════════════════════════════════"

if [ "$FAIL" -eq 0 ]; then
  echo -e "\033[32m🎉 TÜM TESTLER GEÇTİ!\033[0m"
  exit 0
else
  echo -e "\033[31m⚠️  $FAIL test başarısız.\033[0m"
  exit 1
fi
