#!/usr/bin/env python3
"""
kibana_provision.py — Sprint 2 Kibana Dashboard Provisioner
==============================================================

Kibana'ya programatik olarak şunları yükler:
  1. b2b-audit-* index pattern
  2. Audit Trail Dashboard  (sipariş event geçmişi)
  3. Order Analytics Dashboard (event dağılımı + zaman serisi)
  4. Error Analysis Dashboard  (laravel-logs-* hata analizi)

Kullanım:
  python3 scripts/kibana_provision.py
  python3 scripts/kibana_provision.py --kibana http://localhost:5601
  python3 scripts/kibana_provision.py --reset   # mevcut objeleri sil + yeniden yükle

Bağımlılık: sadece stdlib (requests yok — urllib kullanılır)
"""

from __future__ import annotations

import json
import sys
import time
import argparse
import urllib.request
import urllib.error
from typing import Optional

# ── Sabitler ─────────────────────────────────────────────────────────────────

KIBANA_URL      = "http://localhost:5601"
KBN_XSRF        = "kibana_provision_script"

# Sabit UUID'ler — idempotent provisioning için
UUID_AUDIT_PATTERN     = "b2b-audit-index-pattern-001"
UUID_LARAVEL_PATTERN   = "b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed"   # mevcut
UUID_VIZ_AUDIT_EVENTS  = "b2b-viz-audit-events-timeline-001"
UUID_VIZ_AUDIT_TYPES   = "b2b-viz-audit-event-types-001"
UUID_VIZ_AUDIT_ACTORS  = "b2b-viz-audit-top-actors-001"
UUID_VIZ_ORDERS_HIST   = "b2b-viz-orders-histogram-001"
UUID_VIZ_ORDERS_PIE    = "b2b-viz-orders-event-pie-001"
UUID_VIZ_ORDERS_METRIC = "b2b-viz-orders-total-metric-001"
UUID_VIZ_ERR_TIMELINE  = "b2b-viz-error-timeline-001"
UUID_VIZ_ERR_LEVELS    = "b2b-viz-error-levels-001"
UUID_VIZ_ERR_CORR      = "b2b-viz-error-correlation-001"
UUID_DASH_AUDIT        = "b2b-dashboard-audit-trail-001"
UUID_DASH_ANALYTICS    = "b2b-dashboard-order-analytics-001"
UUID_DASH_ERRORS       = "b2b-dashboard-error-analysis-001"


# ── HTTP yardımcıları ─────────────────────────────────────────────────────────

def kbn_request(method: str, path: str, body: Optional[dict] = None, overwrite: bool = False) -> dict:
    """Kibana Saved Objects API'ye istek gönder."""
    qs  = "?overwrite=true" if overwrite else ""
    url = f"{KIBANA_URL}{path}{qs}"
    # overwrite body key'ini kaldır (Kibana 8 bunu query param olarak bekler)
    if body and "overwrite" in body:
        body = {k: v for k, v in body.items() if k != "overwrite"}
    data = json.dumps(body).encode() if body else None
    req  = urllib.request.Request(
        url, data=data, method=method,
        headers={
            "Content-Type": "application/json",
            "kbn-xsrf": KBN_XSRF,
        }
    )
    try:
        with urllib.request.urlopen(req, timeout=15) as resp:
            return json.loads(resp.read())
    except urllib.error.HTTPError as e:
        body_text = e.read().decode()
        # 409 Conflict = zaten var → sorun değil
        if e.code == 409:
            return {"status": "already_exists"}
        raise RuntimeError(f"HTTP {e.code} {path}: {body_text[:200]}")


def wait_for_kibana(max_wait: int = 60) -> None:
    """Kibana ayağa kalkana kadar bekle."""
    print("⏳ Kibana bekleniyor...", end="", flush=True)
    for _ in range(max_wait // 3):
        try:
            urllib.request.urlopen(f"{KIBANA_URL}/api/status", timeout=5)
            print(" ✅")
            return
        except Exception:
            print(".", end="", flush=True)
            time.sleep(3)
    print(" ❌")
    sys.exit("Kibana'ya bağlanılamadı.")


def delete_if_exists(obj_type: str, obj_id: str) -> None:
    try:
        kbn_request("DELETE", f"/api/saved_objects/{obj_type}/{obj_id}")
        print(f"  🗑  Silindi: {obj_type}/{obj_id}")
    except Exception:
        pass


# ── Index Pattern ─────────────────────────────────────────────────────────────

def create_audit_index_pattern() -> None:
    print("\n📌 Index Pattern: b2b-audit-*")
    resp = kbn_request("POST", f"/api/saved_objects/index-pattern/{UUID_AUDIT_PATTERN}", {
        "attributes": {
            "title":         "b2b-audit-*",
            "timeFieldName": "@timestamp",
            "fields":        "[]",
        },
    }, overwrite=True)
    if resp.get("status") == "already_exists":
        print("   ↳ Zaten mevcut, atlandı.")
    else:
        print(f"   ↳ Oluşturuldu: {resp.get('id', '?')}")


# ── Visualization builders ────────────────────────────────────────────────────

def vega_lite_spec(spec: dict) -> str:
    return json.dumps({"$schema": "https://vega.github.io/schema/vega-lite/v5.json", **spec})


def make_xy_vis_layer(layer_id: str, x_accessor: str, y_accessor: str,
                      series_type: str = "bar_stacked") -> dict:
    """lnsXY visualization.layers objesi."""
    return {
        "layerId":    layer_id,
        "layerType":  "data",
        "seriesType": series_type,
        "xAccessor":  x_accessor,
        "accessors":  [y_accessor],
        "yScaleType": "linear",
        "xScaleType": "time",
        "isHistogram": True,
        "palette":    {"type": "palette", "name": "default"},
    }


def make_xy_vis_layer_terms(layer_id: str, x_accessor: str, y_accessor: str,
                             series_type: str = "bar_stacked") -> dict:
    """lnsXY visualization.layers — terms (non-time) bucket."""
    return {
        "layerId":    layer_id,
        "layerType":  "data",
        "seriesType": series_type,
        "xAccessor":  x_accessor,
        "accessors":  [y_accessor],
        "yScaleType": "linear",
        "xScaleType": "ordinal",
        "isHistogram": False,
        "palette":    {"type": "palette", "name": "default"},
    }


def make_pie_vis_layer(layer_id: str, metric_accessor: str, group_accessor: str) -> dict:
    """lnsPie visualization.layers objesi — Kibana 8.17 formatı."""
    return {
        "layerId":         layer_id,
        "layerType":       "data",
        "primaryGroups":   [group_accessor],   # Kibana 8.9+ zorunlu alan
        "metrics":         [metric_accessor],  # Kibana 8.9+ zorunlu alan
        "numberDisplay":   "percent",
        "categoryDisplay": "default",
        "legendDisplay":   "default",
        "nestedLegend":    False,
    }


def make_metric_vis_layer(layer_id: str, metric_accessor: str) -> dict:
    """lnsLegacyMetric visualization.layers objesi."""
    return {
        "layerId":    layer_id,
        "layerType":  "data",
        "accessor":   metric_accessor,
    }


def make_datasource_layer(columns: dict, index_id: str) -> dict:
    """formBased datasource layer.
    count operasyonu için Kibana 8'de sourceField='___records___' zorunlu —
    eksikse aggValueCount hatası alınır; burada otomatik eklenir.
    """
    fixed: dict = {}
    for col_id, col in columns.items():
        if col.get("operationType") == "count" and "sourceField" not in col:
            col = {**col, "sourceField": "___records___"}
        fixed[col_id] = col
    return {
        "columnOrder":    list(fixed.keys()),
        "columns":        fixed,
        "indexPatternId": index_id,
    }


def create_visualization(uuid: str, title: str, vis_type: str, vis_state: dict, index_id: str) -> None:
    """Kibana Lens visualization oluştur."""
    resp = kbn_request("POST", f"/api/saved_objects/lens/{uuid}", {
        "attributes": {
            "title":             title,
            "description":       "",
            "state":             vis_state,
            "visualizationType": vis_type,
        },
        "references": [{"id": index_id, "name": "indexpattern-datasource-layer-layer1", "type": "index-pattern"}],
    }, overwrite=True)
    status = "↳ Mevcut" if resp.get("status") == "already_exists" else f"↳ ID: {resp.get('id','?')}"
    print(f"   {status}: {title}")


# ── Dashboard builder ─────────────────────────────────────────────────────────

def make_panel(panel_id: str, vis_id: str, title: str,
               x: int, y: int, w: int, h: int) -> dict:
    return {
        "version":          "8.17.0",
        "type":             "lens",
        "gridData":         {"x": x, "y": y, "w": w, "h": h, "i": panel_id},
        "panelIndex":       panel_id,
        "embeddableConfig": {
            "attributes": {
                "title": title,
                "references": [{"id": vis_id, "name": "indexpattern-datasource-layer-layer1", "type": "lens"}]
            },
            "enhancements": {}
        },
        "title": title,
    }


def create_dashboard(uuid: str, title: str, description: str,
                     panels: list, references: list) -> None:
    resp = kbn_request("POST", f"/api/saved_objects/dashboard/{uuid}", {
        "attributes": {
            "title":           title,
            "description":     description,
            "panelsJSON":      json.dumps(panels),
            "optionsJSON":     json.dumps({"useMargins": True, "syncColors": False, "hidePanelTitles": False}),
            "timeRestore":     False,
            "kibanaSavedObjectMeta": {
                "searchSourceJSON": json.dumps({"query": {"query": "", "language": "kuery"}, "filter": []})
            },
        },
        "references": references,
    }, overwrite=True)
    status = "↳ Mevcut" if resp.get("status") == "already_exists" else f"↳ ID: {resp.get('id','?')}"
    print(f"   {status}: {title}")


# ── DASHBOARD 1: Audit Trail ──────────────────────────────────────────────────

def provision_audit_trail_dashboard() -> None:
    print("\n📊 Dashboard 1: B2B Audit Trail")

    # Viz 1 — Event Timeline (date histogram bar)
    print("  🔷 Viz: Event Timeline")
    timeline_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": True, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [make_xy_vis_layer("layer1", "col-date", "col-count")],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-date": {
                            "label": "@timestamp", "dataType": "date",
                            "operationType": "date_histogram", "sourceField": "@timestamp",
                            "isBucketed": True, "scale": "interval",
                            "params": {"interval": "auto"},
                        },
                        "col-count": {
                            "label": "Event Sayısı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_AUDIT_EVENTS, "Audit Events — Zaman Serisi", "lnsXY",
                         timeline_state, UUID_AUDIT_PATTERN)

    # Viz 2 — Event Type Dağılımı (horizontal bar)
    print("  🔷 Viz: Event Type Dağılımı")
    types_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": True, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [make_xy_vis_layer_terms("layer1", "col-event-type", "col-count", "bar_horizontal")],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-event-type": {
                            "label": "Event Tipi", "dataType": "string",
                            "operationType": "terms", "sourceField": "event_type.keyword",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 10, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Sayı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_AUDIT_TYPES, "Audit — Event Tipi Dağılımı", "lnsXY",
                         types_state, UUID_AUDIT_PATTERN)

    # Viz 3 — Top Aktörler (horizontal bar)
    print("  🔷 Viz: Top Aktörler")
    actors_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": True, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [make_xy_vis_layer_terms("layer1", "col-actor", "col-count", "bar_horizontal")],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-actor": {
                            "label": "Aktör ID", "dataType": "string",
                            "operationType": "terms", "sourceField": "actor_id",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 10, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Aksiyon Sayısı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_AUDIT_ACTORS, "Audit — En Aktif Kullanıcılar", "lnsXY",
                         actors_state, UUID_AUDIT_PATTERN)

    # Dashboard oluştur
    print("  📋 Dashboard oluşturuluyor...")
    panels = [
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 0,  "w": 48, "h": 12, "i": "p1"},
            "panelIndex": "p1",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_AUDIT_EVENTS, "enhancements": {}},
            "title": "Audit Events — Zaman Serisi",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 12, "w": 24, "h": 12, "i": "p2"},
            "panelIndex": "p2",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_AUDIT_TYPES, "enhancements": {}},
            "title": "Event Tipi Dağılımı",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 24, "y": 12, "w": 24, "h": 12, "i": "p3"},
            "panelIndex": "p3",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_AUDIT_ACTORS, "enhancements": {}},
            "title": "En Aktif Kullanıcılar",
        },
    ]
    references = [
        {"id": UUID_VIZ_AUDIT_EVENTS, "name": "p1:panel_p1",  "type": "lens"},
        {"id": UUID_VIZ_AUDIT_TYPES,  "name": "p2:panel_p2",  "type": "lens"},
        {"id": UUID_VIZ_AUDIT_ACTORS, "name": "p3:panel_p3",  "type": "lens"},
    ]
    create_dashboard(
        UUID_DASH_AUDIT,
        "B2B — Audit Trail",
        "Sipariş ve kullanıcı event geçmişi (b2b-audit-* indeksinden)",
        panels, references
    )


# ── DASHBOARD 2: Order Analytics ─────────────────────────────────────────────

def provision_order_analytics_dashboard() -> None:
    print("\n📊 Dashboard 2: Order Analytics")

    # Viz 1 — Günlük Event Histogram (stacked bar by event type)
    print("  🔷 Viz: Günlük Event Histogram")
    hist_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": True, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [{
                "layerId":    "layer1",
                "layerType":  "data",
                "seriesType": "bar_stacked",
                "xAccessor":  "col-date",
                "accessors":  ["col-count"],
                "splitAccessor": "col-event",
                "yScaleType": "linear",
                "xScaleType": "time",
                "isHistogram": True,
                "palette":    {"type": "palette", "name": "default"},
            }],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-date": {
                            "label": "@timestamp", "dataType": "date",
                            "operationType": "date_histogram", "sourceField": "@timestamp",
                            "isBucketed": True, "scale": "interval",
                            "params": {"interval": "1d"},
                        },
                        "col-event": {
                            "label": "Event Tipi", "dataType": "string",
                            "operationType": "terms", "sourceField": "event_type.keyword",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 5, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Sayı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ORDERS_HIST, "Siparişler — Günlük Event Histogram", "lnsXY",
                         hist_state, UUID_AUDIT_PATTERN)

    # Viz 2 — Event Type Pie
    print("  🔷 Viz: Event Type Dağılımı (Pie)")
    pie_state = {
        "visualization": {
            "type":   "lnsPie",
            "shape":  "pie",
            "layers": [make_pie_vis_layer("layer1", "col-count", "col-event")],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-event": {
                            "label": "Event Tipi", "dataType": "string",
                            "operationType": "terms", "sourceField": "event_type.keyword",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 10, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Sayı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ORDERS_PIE, "Sipariş Event Dağılımı (Pie)", "lnsPie",
                         pie_state, UUID_AUDIT_PATTERN)

    # Viz 3 — Toplam Sipariş Event Sayısı (Metric)
    print("  🔷 Viz: Toplam Event Metric")
    metric_state = {
        "visualization": {
            "type":   "lnsLegacyMetric",
            "layers": [make_metric_vis_layer("layer1", "col-count")],
        },
        "query":   {"query": "", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-count": {
                            "label": "Toplam Event", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_AUDIT_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ORDERS_METRIC, "Toplam Sipariş Event Sayısı", "lnsLegacyMetric",
                         metric_state, UUID_AUDIT_PATTERN)

    # Dashboard oluştur
    print("  📋 Dashboard oluşturuluyor...")
    panels = [
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 0,  "w": 12, "h": 8,  "i": "p1"},
            "panelIndex": "p1",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ORDERS_METRIC, "enhancements": {}},
            "title": "Toplam Sipariş Event",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 12, "y": 0,  "w": 36, "h": 8,  "i": "p2"},
            "panelIndex": "p2",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ORDERS_PIE, "enhancements": {}},
            "title": "Event Tipi Dağılımı",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 8,  "w": 48, "h": 14, "i": "p3"},
            "panelIndex": "p3",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ORDERS_HIST, "enhancements": {}},
            "title": "Günlük Event Trendi",
        },
    ]
    references = [
        {"id": UUID_VIZ_ORDERS_METRIC, "name": "p1:panel_p1", "type": "lens"},
        {"id": UUID_VIZ_ORDERS_PIE,    "name": "p2:panel_p2", "type": "lens"},
        {"id": UUID_VIZ_ORDERS_HIST,   "name": "p3:panel_p3", "type": "lens"},
    ]
    create_dashboard(
        UUID_DASH_ANALYTICS,
        "B2B — Order Analytics",
        "Sipariş event analitikleri — event tipi dağılımı, günlük trend",
        panels, references
    )


# ── DASHBOARD 3: Error Analysis ───────────────────────────────────────────────

def provision_error_analysis_dashboard() -> None:
    print("\n📊 Dashboard 3: Error Analysis")

    ERR_QUERY = "level: error OR level: critical OR level: alert OR level: emergency"

    # Viz 1 — Hata Zaman Serisi (stacked by level)
    print("  🔷 Viz: Hata Zaman Serisi")
    err_timeline_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": True, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [{
                "layerId":    "layer1",
                "layerType":  "data",
                "seriesType": "bar_stacked",
                "xAccessor":  "col-date",
                "accessors":  ["col-count"],
                "splitAccessor": "col-level",
                "yScaleType": "linear",
                "xScaleType": "time",
                "isHistogram": True,
                "palette":    {"type": "palette", "name": "status"},
            }],
        },
        "query":   {"query": ERR_QUERY, "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-date": {
                            "label": "@timestamp", "dataType": "date",
                            "operationType": "date_histogram", "sourceField": "@timestamp",
                            "isBucketed": True, "scale": "interval",
                            "params": {"interval": "1h"},
                        },
                        "col-level": {
                            "label": "Seviye", "dataType": "string",
                            "operationType": "terms", "sourceField": "level",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 5, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Hata Sayısı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_LARAVEL_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ERR_TIMELINE, "Hata Zaman Serisi (Saatlik)", "lnsXY",
                         err_timeline_state, UUID_LARAVEL_PATTERN)

    # Viz 2 — Seviye Dağılımı (Pie)
    print("  🔷 Viz: Hata Seviyesi Dağılımı")
    err_levels_state = {
        "visualization": {
            "type":   "lnsPie",
            "shape":  "pie",
            "layers": [make_pie_vis_layer("layer1", "col-count", "col-level")],
        },
        "query":   {"query": ERR_QUERY, "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-level": {
                            "label": "Log Seviyesi", "dataType": "string",
                            "operationType": "terms", "sourceField": "level",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 6, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Sayı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_LARAVEL_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ERR_LEVELS, "Hata Seviyesi Dağılımı", "lnsPie",
                         err_levels_state, UUID_LARAVEL_PATTERN)

    # Viz 3 — Top 10 Hatalı Correlation ID (horizontal bar)
    print("  🔷 Viz: En Hatalı Correlation ID'ler")
    err_corr_state = {
        "visualization": {
            "type":   "lnsXY",
            "legend": {"isVisible": False, "position": "right"},
            "valueLabels": "hide",
            "fittingFunction": "None",
            "layers": [make_xy_vis_layer_terms("layer1", "col-corr", "col-count", "bar_horizontal")],
        },
        "query":   {"query": "level: error OR level: critical", "language": "kuery"},
        "filters": [],
        "datasourceStates": {
            "formBased": {
                "layers": {
                    "layer1": make_datasource_layer({
                        "col-corr": {
                            "label": "Correlation ID", "dataType": "string",
                            "operationType": "terms", "sourceField": "correlation_id",
                            "isBucketed": True, "scale": "ordinal",
                            "params": {"size": 10, "orderBy": {"type": "column", "columnId": "col-count"}, "orderDirection": "desc"},
                        },
                        "col-count": {
                            "label": "Hata Sayısı", "dataType": "number",
                            "operationType": "count", "isBucketed": False, "scale": "ratio",
                        },
                    }, UUID_LARAVEL_PATTERN),
                }
            }
        },
    }
    create_visualization(UUID_VIZ_ERR_CORR, "En Hatalı Correlation ID'ler (Top 10)", "lnsXY",
                         err_corr_state, UUID_LARAVEL_PATTERN)

    # Dashboard oluştur
    print("  📋 Dashboard oluşturuluyor...")
    panels = [
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 0,  "w": 48, "h": 12, "i": "p1"},
            "panelIndex": "p1",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ERR_TIMELINE, "enhancements": {}},
            "title": "Hata Trendi (Saatlik)",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 0,  "y": 12, "w": 16, "h": 12, "i": "p2"},
            "panelIndex": "p2",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ERR_LEVELS, "enhancements": {}},
            "title": "Seviye Dağılımı",
        },
        {
            "version":    "8.17.0",
            "type":       "lens",
            "gridData":   {"x": 16, "y": 12, "w": 32, "h": 12, "i": "p3"},
            "panelIndex": "p3",
            "embeddableConfig": {"savedObjectId": UUID_VIZ_ERR_CORR, "enhancements": {}},
            "title": "En Hatalı Request'ler (Correlation ID)",
        },
    ]
    references = [
        {"id": UUID_VIZ_ERR_TIMELINE, "name": "p1:panel_p1", "type": "lens"},
        {"id": UUID_VIZ_ERR_LEVELS,   "name": "p2:panel_p2", "type": "lens"},
        {"id": UUID_VIZ_ERR_CORR,     "name": "p3:panel_p3", "type": "lens"},
    ]
    create_dashboard(
        UUID_DASH_ERRORS,
        "B2B — Error Analysis",
        "Laravel hata logları analizi — seviye dağılımı, zaman serisi, correlation_id takibi",
        panels, references
    )


# ── Reset ─────────────────────────────────────────────────────────────────────

def reset_all() -> None:
    print("🗑  Mevcut objeler siliniyor...")
    for obj_type, obj_id in [
        ("index-pattern", UUID_AUDIT_PATTERN),
        ("lens",  UUID_VIZ_AUDIT_EVENTS),
        ("lens",  UUID_VIZ_AUDIT_TYPES),
        ("lens",  UUID_VIZ_AUDIT_ACTORS),
        ("lens",  UUID_VIZ_ORDERS_HIST),
        ("lens",  UUID_VIZ_ORDERS_PIE),
        ("lens",  UUID_VIZ_ORDERS_METRIC),
        ("lens",  UUID_VIZ_ERR_TIMELINE),
        ("lens",  UUID_VIZ_ERR_LEVELS),
        ("lens",  UUID_VIZ_ERR_CORR),
        ("dashboard", UUID_DASH_AUDIT),
        ("dashboard", UUID_DASH_ANALYTICS),
        ("dashboard", UUID_DASH_ERRORS),
    ]:
        delete_if_exists(obj_type, obj_id)


# ── Ana akış ──────────────────────────────────────────────────────────────────

def main() -> None:
    global KIBANA_URL

    parser = argparse.ArgumentParser(description="Kibana Sprint 2 Dashboard Provisioner")
    parser.add_argument("--kibana", default=KIBANA_URL, help="Kibana URL (varsayılan: http://localhost:5601)")
    parser.add_argument("--reset",  action="store_true",  help="Mevcut objeleri sil ve yeniden oluştur")
    args = parser.parse_args()

    KIBANA_URL = args.kibana.rstrip("/")

    print("=" * 60)
    print("  B2B Kibana Provisioner — Sprint 2")
    print(f"  Hedef: {KIBANA_URL}")
    print("=" * 60)

    wait_for_kibana()

    if args.reset:
        reset_all()

    create_audit_index_pattern()
    provision_audit_trail_dashboard()
    provision_order_analytics_dashboard()
    provision_error_analysis_dashboard()

    print("\n" + "=" * 60)
    print("  ✅ Tamamlandı! Dashboard'lar:")
    print(f"  • Audit Trail   → {KIBANA_URL}/app/dashboards#/view/{UUID_DASH_AUDIT}")
    print(f"  • Order Analytics → {KIBANA_URL}/app/dashboards#/view/{UUID_DASH_ANALYTICS}")
    print(f"  • Error Analysis  → {KIBANA_URL}/app/dashboards#/view/{UUID_DASH_ERRORS}")
    print("=" * 60)


if __name__ == "__main__":
    main()
