#!/usr/bin/env python3
"""
Sipariş API yanıtını parse eder.
Correlation ID'yi çıkarır ve Kibana trace linkini basar.
stdin'den curl yanıtını alır.
"""
import json, sys, time, urllib.request, urllib.parse

KIBANA = "http://localhost:5601"
ES     = "http://localhost:9200"
DV_ID  = "b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed"   # Laravel Logs data view

raw = sys.stdin.read().strip()
try:
    d = json.loads(raw)
except json.JSONDecodeError:
    print("HATA: API yaniti JSON degil:")
    print(raw[:300])
    sys.exit(1)

# ── Başarılı sipariş ──────────────────────────────────────────────────────────
if "data" in d:
    order = d["data"]
    meta  = d.get("meta", {})
    cid   = meta.get("correlation_id") or order.get("correlation_id", "?")

    print("=" * 60)
    print("  \u2705  Siparis Olusturuldu!")
    print("=" * 60)
    print(f"  Siparis No   : {order.get('order_number')}")
    print(f"  Durum        : {order.get('status')}")
    print(f"  Toplam       : {order.get('total_amount')} {order.get('currency')}")
    items = order.get("items", [])
    if items:
        print(f"  Urun         : {items[0].get('product')} x{items[0].get('quantity')}")
    print(f"  Correlation  : {cid}")
    print()

# ── Hatalı sipariş ────────────────────────────────────────────────────────────
elif "error" in d:
    err  = d["error"]
    meta = d.get("meta", {})
    cid  = meta.get("correlation_id", "?")

    print("=" * 60)
    print("  \u274c  Siparis Basarisiz!")
    print("=" * 60)
    print(f"  Hata Kodu    : {err.get('code')}")
    print(f"  Mesaj        : {err.get('message')}")
    print(f"  Correlation  : {cid}")
    print()

else:
    print("Bilinmeyen yanit:")
    print(json.dumps(d, indent=2, ensure_ascii=False)[:400])
    sys.exit(0)

# ── ES'te log sayısını bekle, Kibana linki üret ───────────────────────────────
if not cid or cid == "?":
    print("  \u26a0\ufe0f  Correlation ID alinamadi, Kibana linki uretilemiyor.")
    sys.exit(0)

es_query = json.dumps({
    "size": 0,
    "query": {"term": {"correlation_id": cid}}
}).encode()

count = 0
for attempt in range(1, 6):
    print(f"  \u23f3 Loglar ES'e yaziliyor... ({attempt * 3}s)", end="\r", flush=True)
    time.sleep(3)
    try:
        req = urllib.request.Request(
            f"{ES}/laravel-logs-*/_search",
            data=es_query,
            headers={"Content-Type": "application/json"},
            method="POST"
        )
        with urllib.request.urlopen(req, timeout=5) as resp:
            es_resp = json.loads(resp.read())
        count = es_resp["hits"]["total"]["value"]
    except Exception:
        count = 0
    if count > 0:
        break

print(f"  \U0001f4cb ES'te {count} log satiri bulundu bu istek icin.  ")
print()

# Kibana Discover deep link — KQL filtreli
kql    = f'correlation_id : "{cid}"'
params = urllib.parse.urlencode({
    "_a": json.dumps({
        "index": DV_ID,
        "query": {"language": "kuery", "query": kql},
        "sort": [["@timestamp", "asc"]]
    })
})
kibana_url = f"{KIBANA}/app/discover#{params}"

print("  \U0001f50d Kibana'da bu istegi takip et:")
print(f"     {kibana_url}")
print()
print("  Terminalde trace icin:")
print(f"     make trace CID={cid}")
print("=" * 60)
