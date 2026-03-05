#!/usr/bin/env python3
"""
slo_check.py — Sprint 3 SLO Ölçüm Raporu
==========================================
Prometheus'tan anlık metrikler çeker ve SLO kriterlerini raporlar.

Kullanım:
    python3 scripts/slo_check.py
    python3 scripts/slo_check.py --json          # JSON çıktı
    python3 scripts/slo_check.py --watch 10      # Her 10 saniyede tekrar et

Sprint 3 SLO Kriterleri:
    HTTP P95 yanıt süresi   < 200ms (hedef) / < 500ms (kritik)
    HTTP P99 yanıt süresi   < 500ms (hedef) / < 1000ms (kritik)
    Hata oranı              < 0.1%  (hedef) / < 1%    (kritik)
    Queue throughput        > 1000 msg/s (hedef) / > 500 msg/s (kritik) [idle=0 beklenir]
    ES indexing hızı        > 5000 doc/s (hedef) / > 2000 doc/s (kritik) [N/A: exporter yok]
    ES search P95           < 50ms (hedef) / < 200ms (kritik)            [N/A: exporter yok]
    PHP bellek              < 256MB (hedef) / < 512MB (kritik)           [N/A: FPM exporter yok]
    CPU kullanımı           < 70% (hedef) / < 90% (kritik)
    RAM kullanımı           < 80% (hedef) / < 95% (kritik)

Prometheus Metrik Durumu (2026-03-03 doğrulandı):
    laravel_app   -> http://host.docker.internal:8888/api/metrics  OK
    rabbitmq      -> http://rabbitmq_exporter:9419/metrics         OK (63 metrik)
    node_exporter -> http://node_exporter:9100/metrics             OK
    elasticsearch -> Prometheus exporter yok                       N/A

Gerçek metrik isimleri:
    laravel_http_request_duration_ms_bucket   (ms — *1000 YAPMA)
    laravel_http_requests_total               (label: status_code, status_group)
    laravel_db_query_duration_ms_bucket       (ms, query_type label)
    rabbitmq_queue_messages_ready             (queue+vhost+cluster label)
    rabbitmq_queue_messages_delivered_total   (queue-level throughput)
    rabbitmq_messages_publish_rate            (cluster-level)
    rabbitmq_consumers                        (cluster-level)
    elasticsearch_*                           (YOK — exporter yok)
"""
from __future__ import annotations

import json
import sys
import time
import urllib.request
import urllib.parse
from datetime import datetime
from typing import Optional

PROMETHEUS_URL = "http://localhost:9090"

# ANSI renkler
GREEN  = "\033[92m"
YELLOW = "\033[93m"
RED    = "\033[91m"
CYAN   = "\033[96m"
BOLD   = "\033[1m"
RESET  = "\033[0m"

# SLO tanımları (Prometheus'ta doğrulanmis query'ler)
SLOS: list[dict] = [

    # HTTP Performans
    {
        "name":      "HTTP P95 Yalit Suresi",
        "unit":      "ms",
        "query":     'histogram_quantile(0.95, sum(rate(laravel_http_request_duration_ms_bucket[5m])) by (le))',
        "target":    200,
        "critical":  500,
        "direction": "lower",
    },
    {
        "name":      "HTTP P99 Yalit Suresi",
        "unit":      "ms",
        "query":     'histogram_quantile(0.99, sum(rate(laravel_http_request_duration_ms_bucket[5m])) by (le))',
        "target":    500,
        "critical":  1000,
        "direction": "lower",
    },
    {
        "name":      "HTTP Hata Orani",
        "unit":      "%",
        "query":          'sum(rate(laravel_http_requests_total{status_group="5xx"}[5m])) / sum(rate(laravel_http_requests_total[5m])) * 100',
        "query_fallback": 'sum(rate(laravel_http_requests_total{status_code=~"5.."}[5m])) / sum(rate(laravel_http_requests_total[5m])) * 100',
        "zero_if_empty":  True,
        "target":    0.1,
        "critical":  1.0,
        "direction": "lower",
    },

    {
        "name":      "Anlik RPS",
        "unit":      "req/s",
        "query":     'sum(rate(laravel_http_requests_total[1m]))',
        "target":    None,
        "critical":  None,
        "direction": "info",
    },
    {
        "name":      "DB Query P95",
        "unit":      "ms",
        "query":     'histogram_quantile(0.95, sum(rate(laravel_db_query_duration_ms_bucket[5m])) by (le))',
        "target":    100,
        "critical":  500,
        "direction": "lower",
    },

    # RabbitMQ Kuyruk
    {
        "name":      "RabbitMQ Publish Rate",
        "unit":      "msg/s",
        "query":     'rabbitmq_messages_publish_rate',
        "target":    None,
        "critical":  None,
        "direction": "info",
    },
    {
        "name":      "Queue Throughput (deliver)",
        "unit":      "msg/s",
        "query":     'sum(rate(rabbitmq_queue_messages_delivered_total{queue!="failed.queue"}[1m]))',
        "target":    1000,
        "critical":  500,
        "direction": "higher",
        "idle_zero_ok": True,
    },
    {
        "name":      "Queue Derinligi (Toplam)",
        "unit":      "mesaj",
        "query":     'sum(rabbitmq_queue_messages_ready{queue!="failed.queue"})',
        "target":    10000,
        "critical":  50000,
        "direction": "lower",
    },
    {
        "name":      "DLQ Derinligi",
        "unit":      "mesaj",
        "query":     'rabbitmq_queue_messages_ready{queue="failed.queue"}',
        "target":    0,
        "critical":  10,
        "direction": "lower",
    },
    {
        "name":      "RabbitMQ Consumer Sayisi",
        "unit":      "adet",
        "query":     'rabbitmq_consumers',
        "target":    None,
        "critical":  None,
        "direction": "info",
    },

    # Elasticsearch (N/A exporter yok)
    {
        "name":      "ES Indeksleme Hizi",
        "unit":      "doc/s",
        "query":     'sum(rate(elasticsearch_indices_indexing_index_total[1m]))',
        "target":    5000,
        "critical":  2000,
        "direction": "higher",
    },
    {
        "name":      "ES Search P95",
        "unit":      "ms",
        "query":     'histogram_quantile(0.95, sum(rate(elasticsearch_index_search_fetch_time_seconds_bucket[5m])) by (le)) * 1000',
        "target":    50,
        "critical":  200,
        "direction": "lower",
    },

    # Sistem Kaynaklari
    {
        "name":      "PHP Bellek Kullanimi",
        "unit":      "MB",
        "query":     'laravel_app_placeholder / 1',
        "target":    256,
        "critical":  512,
        "direction": "lower",
    },
    {
        "name":      "CPU Kullanimi (Host)",
        "unit":      "%",
        "query":     '(1 - avg(rate(node_cpu_seconds_total{mode="idle"}[5m]))) * 100',
        "target":    70,
        "critical":  90,
        "direction": "lower",
    },
    {
        "name":      "RAM Kullanimi (Host)",
        "unit":      "%",
        "query":     '(1 - (node_memory_MemAvailable_bytes / node_memory_MemTotal_bytes)) * 100',
        "target":    80,
        "critical":  95,
        "direction": "lower",
    },
]


def query_prometheus(query: str, fallback_query: Optional[str] = None) -> Optional[float]:
    """Prometheus instant query, float doner. Bos/NaN ise None."""
    candidates = [q for q in [query, fallback_query] if q]
    for q in candidates:
        url = f"{PROMETHEUS_URL}/api/v1/query?query={urllib.parse.quote(q)}"
        try:
            req = urllib.request.Request(url, headers={"Accept": "application/json"})
            with urllib.request.urlopen(req, timeout=5) as resp:
                data = json.loads(resp.read())
            results = data.get("data", {}).get("result", [])
            if results:
                val = float(results[0]["value"][1])
                if val == val:   # NaN check
                    return val
        except Exception:
            pass
    return None


def status_color(value: Optional[float], slo: dict) -> tuple[str, str]:
    """(ANSI renk, durum etiketi) doner."""
    if value is None:
        return YELLOW, "N/A"
    if slo["direction"] == "info":
        return CYAN, "INFO"
    if slo.get("idle_zero_ok") and value == 0.0:
        return CYAN, "IDLE"
    if slo["direction"] == "lower":
        if value <= slo["target"]:
            return GREEN, "OK"
        elif value <= slo["critical"]:
            return YELLOW, "WARN"
        else:
            return RED, "FAIL"
    else:  # higher
        if value >= slo["target"]:
            return GREEN, "OK"
        elif value >= slo["critical"]:
            return YELLOW, "WARN"
        else:
            return RED, "FAIL"


def format_value(value: Optional[float], unit: str) -> str:
    if value is None:
        return "—"
    if unit == "ms":
        return f"{value:.1f} ms"
    elif unit == "%":
        return f"{value:.3f} %"
    elif unit == "MB":
        return f"{value:.1f} MB"
    elif unit in ("req/s", "msg/s", "doc/s"):
        return f"{value:.1f} {unit}"
    elif unit == "mesaj":
        return f"{int(value):,}"
    elif unit == "adet":
        return f"{value:.0f} adet"
    return f"{value:.2f} {unit}"


def run_check() -> dict:
    results = []
    pass_count = warn_count = fail_count = na_count = idle_count = 0

    for slo in SLOS:
        value = query_prometheus(slo["query"], fallback_query=slo.get("query_fallback"))

        if value is None and slo.get("zero_if_empty"):
            value = 0.0

        color, status = status_color(value, slo)

        if status == "OK":
            pass_count += 1
        elif status == "WARN":
            warn_count += 1
        elif status == "FAIL":
            fail_count += 1
        elif status == "IDLE":
            idle_count += 1
        else:
            na_count += 1

        results.append({
            "name":     slo["name"],
            "value":    value,
            "unit":     slo["unit"],
            "target":   slo.get("target"),
            "critical": slo.get("critical"),
            "status":   status,
            "color":    color,
        })

    return {
        "timestamp": datetime.now().isoformat(),
        "pass":  pass_count,
        "warn":  warn_count,
        "fail":  fail_count,
        "idle":  idle_count,
        "na":    na_count,
        "results": results,
    }


def print_report(summary: dict) -> None:
    ts = summary["timestamp"]
    w = 84
    print(f"\n{BOLD}{CYAN}{'═' * w}{RESET}")
    print(f"{BOLD}{CYAN}  Sprint 3 — SLO Kontrol Raporu   {ts}{RESET}")
    print(f"{BOLD}{CYAN}{'═' * w}{RESET}\n")

    name_w = 32
    val_w  = 16
    tgt_w  = 30

    header = f"  {'Metrik':<{name_w}}{'Deger':>{val_w}}  {'Hedef / Kritik':<{tgt_w}}Durum"
    print(header)
    print("  " + "─" * (w - 2))

    status_fmt = {
        "OK":   f"{GREEN}✅ OK{RESET}",
        "WARN": f"{YELLOW}⚠️  WARN{RESET}",
        "FAIL": f"{RED}❌ FAIL{RESET}",
        "IDLE": f"{CYAN}⏸  IDLE{RESET}",
        "N/A":  f"{YELLOW}—  N/A{RESET}",
        "INFO": f"{CYAN}ℹ️  INFO{RESET}",
    }

    for r in summary["results"]:
        val_str = format_value(r["value"], r["unit"])
        tgt_str = ""
        if r["target"] is not None:
            tgt_str = (
                f"{format_value(r['target'], r['unit'])} / "
                f"{format_value(r['critical'], r['unit'])}"
            )
        sfmt = status_fmt.get(r["status"], r["status"])
        print(
            f"  {r['name']:<{name_w}}"
            f"{val_str:>{val_w}}"
            f"  {tgt_str:<{tgt_w}}"
            f"{sfmt}"
        )

    print("  " + "─" * (w - 2))

    p = summary["pass"]
    w2 = summary["warn"]
    f2 = summary["fail"]
    i  = summary.get("idle", 0)
    n  = summary["na"]
    total = p + w2 + f2

    print(
        f"\n  Ozet: "
        f"{GREEN}✅ {p} PASS{RESET}  "
        f"{YELLOW}⚠️  {w2} WARN{RESET}  "
        f"{RED}❌ {f2} FAIL{RESET}  "
        f"{CYAN}⏸ {i} IDLE{RESET}  "
        f"{YELLOW}— {n} N/A{RESET}\n"
    )

    if f2 > 0:
        print(f"  {RED}{BOLD}SLO IHLALI! {f2} kritik metrik esik disinda.{RESET}\n")
    elif w2 > 0:
        print(f"  {YELLOW}Dikkat: {w2} metrik hedef disinda ama kritik esik icinde.{RESET}\n")
    elif total > 0:
        print(f"  {GREEN}{BOLD}Tum degerlendirilen SLO'lar karsilandi ✅{RESET}\n")
    else:
        print(f"  {YELLOW}Henuz degerlendirilebilir metrik yok (servisler idle).{RESET}\n")


def main() -> None:
    as_json        = "--json" in sys.argv
    watch_interval = None

    for i, arg in enumerate(sys.argv):
        if arg == "--watch" and i + 1 < len(sys.argv):
            try:
                watch_interval = int(sys.argv[i + 1])
            except ValueError:
                pass

    if watch_interval:
        print(f"SLO izleme basladi (her {watch_interval}s). Durdurmak: Ctrl+C")
        try:
            while True:
                summary = run_check()
                if as_json:
                    print(json.dumps(summary, indent=2, ensure_ascii=False))
                else:
                    print_report(summary)
                time.sleep(watch_interval)
        except KeyboardInterrupt:
            print("\nIzleme durduruldu.")
    else:
        summary = run_check()
        if as_json:
            print(json.dumps(summary, indent=2, ensure_ascii=False))
        else:
            print_report(summary)
        sys.exit(1 if summary["fail"] > 0 else 0)


if __name__ == "__main__":
    main()
