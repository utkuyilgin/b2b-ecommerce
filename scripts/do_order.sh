#!/usr/bin/env bash
# Sipariş oluştur → order_result.py ile Kibana linki göster
# Kullanım: bash scripts/do_order.sh [fail]

# Port önceliği: 8888 (Docker Nginx) > 8000 (artisan serve) > MAMP
if curl -sf --max-time 2 "http://localhost:8888/api/metrics" -o /dev/null 2>/dev/null; then
    BASE="http://localhost:8888"
elif lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php; then
    BASE="http://localhost:8000"
else
    BASE="http://localhost:8888"
fi
API="${BASE}/api/v1"
echo "(API: $API)"

FAIL=${1:-""}

echo ""
if [ "$FAIL" = "fail" ]; then
    echo ">>> Basarisiz siparis deneniyor (stok asimi)..."
else
    echo ">>> Siparis olusturuluyor (dealer@b2b.test)..."
fi

# 1. Dealer token al
DTOKEN=$(curl -s -X POST "$API/auth/login" \
    -H "Content-Type: application/json" \
    -d '{"email":"dealer@b2b.test","password":"password"}' \
    | python3 -c "import json,sys; print(json.load(sys.stdin)['data']['token'])")

if [ -z "$DTOKEN" ]; then
    echo "HATA: Login basarisiz!"
    exit 1
fi

# 2. İlk ürünün ID'sini al
PID=$(curl -s "$API/products?per_page=1" \
    -H "Authorization: Bearer $DTOKEN" \
    | python3 -c "import json,sys; print(json.load(sys.stdin)['data'][0]['id'])")

# 3. Sipariş gönder
if [ "$FAIL" = "fail" ]; then
    QTY=99999
else
    QTY=1
fi

RESP=$(curl -s -X POST "$API/orders" \
    -H "Content-Type: application/json" \
    -H "Authorization: Bearer $DTOKEN" \
    -d "{\"items\":[{\"product_id\":$PID,\"quantity\":$QTY}]}")

# 4. Sonucu parse et + Kibana linki göster
echo "$RESP" | python3 "$(dirname "$0")/order_result.py"
