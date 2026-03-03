#!/usr/bin/env python3
"""
make trace CID=<correlation_id>

Verilen correlation_id'ye ait tüm log kayıtlarını ES'ten çeker
ve kronolojik sırada gösterir. Request'in tam ömrünü görmen sağlar.
"""
import json, sys, urllib.request

ES      = "http://localhost:9200"
KIBANA  = "http://localhost:5601"
DV_ID   = "b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed"

# ── Argüman ───────────────────────────────────────────────────────────────────
if len(sys.argv) < 2 or not sys.argv[1].strip():
    print("Kullanim: make trace CID=<correlation_id>")
    print("Ornek  : make trace CID=bf7669b2-f242-43e8-8463-13c3cb1a82d4")
    sys.exit(1)

cid = sys.argv[1].strip()

# ── ES sorgusu ────────────────────────────────────────────────────────────────
query = json.dumps({
    "size": 50,
    "query": {"term": {"correlation_id": cid}},
    "sort": [{"@timestamp": {"order": "asc"}}]
}).encode()

try:
    req = urllib.request.Request(
        f"{ES}/laravel-logs-*/_search",
        data=query,
        headers={"Content-Type": "application/json"},
        method="POST"
    )
    with urllib.request.urlopen(req, timeout=10) as resp:
        result = json.loads(resp.read())
except Exception as e:
    print(f"ES baglanti hatasi: {e}")
    sys.exit(1)

hits  = result["hits"]["hits"]
total = result["hits"]["total"]["value"]

# ── Başlık ────────────────────────────────────────────────────────────────────
print()
print("=" * 70)
print(f"  🔍 TRACE — correlation_id: {cid}")
print(f"  Toplam {total} log satiri bulundu")
print("=" * 70)

if total == 0:
    print()
    print("  Henuz log yazilmamis olabilir. Birkaç saniye bekleyip tekrar dene:")
    print(f"  make trace CID={cid}")
    print()
    sys.exit(0)

# ── Log satırları ─────────────────────────────────────────────────────────────
LEVEL_ICON = {
    "DEBUG":     "🔵",
    "INFO":      "🟢",
    "WARNING":   "🟡",
    "ERROR":     "🔴",
    "CRITICAL":  "💥",
    "ALERT":     "🚨",
    "EMERGENCY": "🚨",
}

for h in hits:
    s       = h["_source"]
    ts      = s.get("@timestamp", "")[:23].replace("T", " ")
    level   = s.get("level", "?")
    icon    = LEVEL_ICON.get(level, "⚪")
    msg     = s.get("message", "")
    ctx     = s.get("context", {})
    channel = s.get("channel", "")

    print(f"\n  {icon} [{level:<8}] {ts}  channel={channel}")
    print(f"     message : {msg}")

    # HTTP request metriği
    if isinstance(ctx, dict) and ctx.get("type") == "metric":
        method   = ctx.get("method", "")
        path     = ctx.get("path", "")
        status   = ctx.get("status_code", "")
        duration = ctx.get("duration_ms", "")
        grp      = ctx.get("status_group", "")
        slow     = "  ⚠️  SLOW!" if ctx.get("is_slow") else ""
        vslow    = "  🚨 VERY SLOW!" if ctx.get("is_very_slow") else ""
        print(f"     {method} /{path}  →  HTTP {status} ({grp})  {duration}ms{slow}{vslow}")

    # Business logic / diğer loglar
    elif isinstance(ctx, dict) and ctx:
        # Önemli alanları önce göster
        priority = ["type", "order_id", "order_number", "dealer_id", "item_count",
                    "total_amount", "error", "exception", "job", "queue"]
        shown = set()
        for k in priority:
            if k in ctx:
                print(f"     {k}: {ctx[k]}")
                shown.add(k)
        # Geri kalan alanlar (max 5)
        extras = [(k, v) for k, v in ctx.items() if k not in shown][:5]
        for k, v in extras:
            print(f"     {k}: {v}")

    # Exception varsa göster
    extra = s.get("extra", {})
    if isinstance(extra, dict):
        exc = extra.get("exception") or extra.get("error")
        if exc:
            print(f"     ⚠️  Exception: {exc}")

# ── Özet ─────────────────────────────────────────────────────────────────────
print()
print("-" * 70)

# İlk ve son timestamp farkı = toplam süre
if len(hits) >= 2:
    try:
        from datetime import datetime
        t0 = datetime.fromisoformat(hits[0]["_source"]["@timestamp"].replace("Z", "+00:00"))
        t1 = datetime.fromisoformat(hits[-1]["_source"]["@timestamp"].replace("Z", "+00:00"))
        ms = (t1 - t0).total_seconds() * 1000
        print(f"  ⏱  Toplam sure: {ms:.1f}ms  ({len(hits)} log satiri)")
    except Exception:
        pass

# Hata var mı özeti
error_hits = [h for h in hits if h["_source"].get("level") in ("ERROR", "CRITICAL", "ALERT", "EMERGENCY")]
if error_hits:
    print(f"  ❌ {len(error_hits)} HATA satiri tespit edildi!")
else:
    print(f"  ✅ Hata satiri yok.")

# ── Kibana linki ──────────────────────────────────────────────────────────────
import urllib.parse
kql    = f'correlation_id : "{cid}"'
params = urllib.parse.urlencode({
    "_a": json.dumps({
        "index": DV_ID,
        "query": {"language": "kuery", "query": kql},
        "sort": [["@timestamp", "asc"]]
    })
})
print()
print(f"  🌐 Kibana'da goruntule:")
print(f"     {KIBANA}/app/discover#{params}")
print("=" * 70)
print()
