BASE_URL   = http://localhost:8888
SERVE_URL  = http://localhost:8000
API        = $(BASE_URL)/api/v1
TOKEN_FILE = /tmp/b2b_token

# Aktif URL otomatik tespit: 8888 (Docker) > 8000 (artisan serve)
ACTIVE_URL = $(shell curl -sf --max-time 2 http://localhost:8888/api/metrics -o /dev/null 2>/dev/null && echo "http://localhost:8888" || (lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php && echo "http://localhost:8000" || echo "$(BASE_URL)"))
ACTIVE_API = $(ACTIVE_URL)/api/v1

.PHONY: help serve serve-stop serve-bg serve-status app-build app-up app-down app-restart app-logs app-shell app-migrate app-worker login me logout products order order-fail trace kibana kibana-provision kibana-dashboards grafana prometheus es-status logs-count logs-sample up down restart-filebeat stack-status filebeat-logs test test-unit test-feature test-load test-coverage rabbitmq queue-status queue-watch queue-purge worker load-test load-test-smoke load-test-stress load-report k6-run k6-smoke k6-stress queue-flood es-bulk-test seed-large slo-check slo-watch slo-json

help:
	@echo ""
	@echo "B2B E-Commerce Komutlari"
	@echo ""
	@echo "API Test:"
	@echo "  make login            -- Admin giris + token kaydet"
	@echo "  make me               -- Giris yapan kullanici"
	@echo "  make products         -- Urun listesi"
	@echo "  make order            -- Test siparisi olustur + Kibana linki"
	@echo "  make order-fail       -- Basarisiz siparis (stok yok) + Kibana linki"
	@echo "  make trace CID=<id>   -- Correlation ID ile tum loglari goster"
	@echo "  make logout           -- Cikis yap"
	@echo ""
	@echo "Docker (Laravel Container):"
	@echo "  make app-build        -- Laravel Docker image'ını build et"
	@echo "  make app-up           -- Laravel FPM + Nginx container'ı başlat"
	@echo "  make app-down         -- Laravel container'ları durdur"
	@echo "  make app-restart      -- Laravel container'ları yeniden başlat"
	@echo "  make app-logs         -- Laravel FPM loglarını izle"
	@echo "  make app-shell        -- Laravel FPM container'ına gir (bash)"
	@echo "  make app-migrate      -- Container içinde migrate:fresh --seed"
	@echo "  make app-worker       -- Container içinde queue worker başlat"
	@echo ""
	@echo "Laravel Server:"
	@echo "  make serve            -- Dev server (localhost:8000) — on planda"
	@echo "  make serve-bg         -- Dev server arka planda baslar"
	@echo "  make serve-stop       -- Arka plan server'i durdur"
	@echo "  make serve-status     -- Server calisiyor mu kontrol et"
	@echo ""
	@echo "Test:"
	@echo "  make test             -- Tum testleri calistir"
	@echo "  make test-unit        -- Sadece Unit testler"
	@echo "  make test-feature     -- Sadece Feature testler"
	@echo "  make test-coverage    -- HTML coverage raporu (storage/coverage/)"
	@echo ""
	@echo "Monitoring:"
	@echo "  make kibana               -- Kibana Discover'i ac"
	@echo "  make kibana-provision     -- Sprint 2 dashboard'larini yukle (idempotent)"
	@echo "  make kibana-dashboards    -- Mevcut dashboard URL'lerini listele"
	@echo "  make grafana          -- Grafana dashboard'u ac"
	@echo "  make prometheus       -- Prometheus target durumu"
	@echo "  make es-status        -- Elasticsearch indeks durumu"
	@echo "  make logs-count       -- Log seviye dagilimi"
	@echo "  make logs-sample      -- Son 5 log satiri"
	@echo ""
	@echo "Docker:"
	@echo "  make stack-status     -- Container durumlari + URL'ler"
	@echo "  make up               -- Stack'i baslat"
	@echo "  make down             -- Stack'i durdur"
	@echo "  make restart-filebeat -- Filebeat'i yeniden baslat"
	@echo "  make filebeat-logs    -- Filebeat son loglari"
	@echo ""
	@echo "RabbitMQ:"
	@echo "  make rabbitmq         -- Management UI'yi tara (localhost:15672)"
	@echo "  make queue-status     -- Queue derinlikleri + kumulatif sayaclar"
	@echo "  make queue-watch      -- Queue'yu canli izle (her 3s, Ctrl+C ile dur)"
	@echo "  make queue-purge      -- Tum queue'lari temizle (test sonrasi)"
	@echo "  make worker           -- Queue worker baslat (tum queue'lar)"
	@echo ""
	@echo "Sprint 3 — Big Data:"
	@echo "  make load-test        -- Artillery tam yuk testi (6 dakika)"
	@echo "  make load-test-smoke  -- Artillery smoke testi (30s, 5 RPS)"
	@echo "  make load-test-stress -- Artillery stres testi (10 dakika, 100 RPS)"
	@echo "  make load-report      -- Son Artillery raporunu HTML olarak ac"
	@echo "  make k6-run           -- k6 tam yuk testi (5 dakika)"
	@echo "  make k6-smoke         -- k6 smoke testi (30s, 1 VU)"
	@echo "  make k6-stress        -- k6 stres testi (100 VU, 5 dakika)"
	@echo "  make queue-flood      -- 1000 mesaj gonder (N=50000 ile artir)"
	@echo "  make es-bulk-test     -- ES 10k dokumanı yaz (N=100000 ile artir)"
	@echo "  make seed-large       -- 100k siparis seed'i (ORDERS=10000 ile test)"
	@echo "  make test-load        -- PHPUnit Load testleri (28 test)"
	@echo "  make load-dashboard   -- Grafana Load Test Dashboard'unu ac"
	@echo "  make slo-check        -- Prometheus'tan anlık SLO raporu"
	@echo "  make slo-watch        -- SLO'yu her 15s izle (Ctrl+C ile dur)"
	@echo "  make slo-json         -- SLO raporu JSON formatinda"
	@echo ""

login:
	@ACTIVE=$$(lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php && echo "http://localhost:8000" || echo "$(BASE_URL)"); \
	echo "API: $$ACTIVE/api/v1"; \
	curl -s -X POST "$$ACTIVE/api/v1/auth/login" \
		-H "Content-Type: application/json" \
		-H "Accept: application/json" \
		-d '{"email":"admin@b2b.test","password":"password"}' \
		| python3 -c "import json,sys; d=json.load(sys.stdin); t=d['data']['token']; open('$(TOKEN_FILE)','w').write(t); print('Token kaydedildi:', t[:30]+'...')"

me:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	ACTIVE=$$(lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php && echo "http://localhost:8000" || echo "$(BASE_URL)"); \
	curl -s "$$ACTIVE/api/v1/auth/me" -H "Authorization: Bearer $$TOKEN" -H "Accept: application/json" | python3 -m json.tool

logout:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	ACTIVE=$$(lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php && echo "http://localhost:8000" || echo "$(BASE_URL)"); \
	curl -s -X POST "$$ACTIVE/api/v1/auth/logout" -H "Authorization: Bearer $$TOKEN" -H "Accept: application/json" | python3 -m json.tool
	@rm -f $(TOKEN_FILE)

products:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	if [ -z "$$TOKEN" ]; then echo "Token yok! Once: make login"; exit 1; fi; \
	ACTIVE=$$(lsof -nP -iTCP:8000 -sTCP:LISTEN 2>/dev/null | grep -q php && echo "http://localhost:8000" || echo "$(BASE_URL)"); \
	curl -s "$$ACTIVE/api/v1/products?per_page=5" \
		-H "Authorization: Bearer $$TOKEN" \
		-H "Accept: application/json" \
		| python3 -c "import json,sys; d=json.load(sys.stdin); [print(f'  [{p[\"sku\"]}] {p[\"name\"]} -- {p[\"base_price\"]} TRY') for p in d.get('data',[])] or print('Yanit:', json.dumps(d)[:200])"

order:
	@bash scripts/do_order.sh

order-fail:
	@bash scripts/do_order.sh fail

test:
	@php artisan test --colors=always

test-unit:
	@php artisan test --testsuite=Unit --colors=always

test-feature:
	@php artisan test --testsuite=Feature --colors=always

test-coverage:
	@php artisan test --coverage-html storage/coverage --colors=always
	@echo "Rapor: storage/coverage/index.html"

trace:
	@python3 scripts/trace.py "$(CID)"

kibana:
	@echo "Kibana Discover: http://localhost:5601/app/discover#/?_a=(index:'b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed')"
	@echo "Kullanim: Sol panel > field sec > Zaman: Last 1 hour"
	@echo "Ornek filtreler: level:ERROR  |  context.status_code:500  |  correlation_id:\"<id>\""
	@open "http://localhost:5601/app/discover#/?_a=(index:'b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed')" 2>/dev/null || true

kibana-provision:
	@echo "=== Kibana Sprint 2 Dashboard Provisioning ==="
	@python3 scripts/kibana_provision.py

kibana-dashboards:
	@echo ""
	@echo "=== Sprint 2 Kibana Dashboard'lari ==="
	@echo ""
	@echo "  📊 Audit Trail:"
	@echo "     http://localhost:5601/app/dashboards#/view/b2b-dashboard-audit-trail-001"
	@echo ""
	@echo "  📊 Order Analytics:"
	@echo "     http://localhost:5601/app/dashboards#/view/b2b-dashboard-order-analytics-001"
	@echo ""
	@echo "  📊 Error Analysis:"
	@echo "     http://localhost:5601/app/dashboards#/view/b2b-dashboard-error-analysis-001"
	@echo ""
	@echo "  🔍 Discover (laravel-logs):"
	@echo "     http://localhost:5601/app/discover#/?_a=(index:'b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed')"
	@echo ""
	@echo "  🔍 Discover (b2b-audit):"
	@echo "     http://localhost:5601/app/discover#/?_a=(index:'b2b-audit-index-pattern-001')"
	@echo ""

grafana:
	@echo "Grafana Dashboard: http://localhost:3000/d/laravel-observability-v2"
	@echo "Login: admin / admin"
	@open "http://localhost:3000/d/laravel-observability-v2" 2>/dev/null || true

prometheus:
	@curl -s "http://localhost:9090/api/v1/targets" | python3 scripts/prometheus_targets.py

es-status:
	@curl -s "http://localhost:9200/_cat/indices/laravel-logs-*?v&h=index,docs.count,store.size,health"

logs-count:
	@curl -s -X POST "http://localhost:9200/laravel-logs-*/_search" \
		-H "Content-Type: application/json" \
		-d '{"size":0,"aggs":{"by_level":{"terms":{"field":"level","size":10}},"by_path":{"terms":{"field":"context.path","size":8}}}}' \
		| python3 scripts/logs_count.py

logs-sample:
	@curl -s -X POST "http://localhost:9200/laravel-logs-*/_search" \
		-H "Content-Type: application/json" \
		-d '{"size":5,"sort":[{"@timestamp":{"order":"desc"}}]}' \
		| python3 scripts/logs_sample.py

stack-status:
	@docker ps --format "table {{.Names}}\t{{.Status}}" | grep -E "NAME|obs_|b2b_|laravel_"
	@echo ""
	@echo "Laravel API:   http://localhost:8888/api/v1  (Docker Nginx)"
	@echo "Laravel API:   http://localhost:8000/api/v1  (artisan serve)"
	@echo "Kibana:        http://localhost:5601/app/discover#/?_a=(index:'b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed')"
	@echo "Grafana:       http://localhost:3000/d/laravel-observability-v2  (admin/admin)"
	@echo "Prometheus:    http://localhost:9090/targets"
	@echo "Elasticsearch: http://localhost:9200"
	@echo "ES Exporter:   http://localhost:9114/metrics"
	@echo "RabbitMQ UI:   http://localhost:15672  (b2b/secret)"
	@echo ""
	@echo "=== Prometheus Hedef Durumu ==="
	@curl -s "http://localhost:9090/api/v1/targets" | python3 -c "\
import json,sys; d=json.load(sys.stdin); \
[print(f'  {t[\"labels\"].get(\"job\",\"?\"):25} {t[\"health\"]:5}  {t[\"lastError\"][:60] if t[\"lastError\"] else \"\"}') for t in d['data']['activeTargets']]"

serve:
	@echo "Laravel dev server baslatiliyor: http://localhost:8000"
	@echo "Durdurmak icin: make serve-stop  veya Ctrl+C"
	@php artisan serve --host=0.0.0.0 --port=8000

serve-bg:
	@echo "Laravel dev server arka planda: http://localhost:8000"
	@nohup php artisan serve --host=0.0.0.0 --port=8000 > /tmp/laravel-serve.log 2>&1 &
	@sleep 2
	@lsof -nP -iTCP:8000 -sTCP:LISTEN | grep php | awk '{print "  PID: "$$2"  Durum: calisiyor"}' || echo "  HATA: Server baslamadir"
	@echo "Loglar: tail -f /tmp/laravel-serve.log"

serve-stop:
	@PID=$$(lsof -nP -iTCP:8000 -sTCP:LISTEN | grep php | awk '{print $$2}'); \
	if [ -n "$$PID" ]; then \
		kill $$PID && echo "Laravel server durduruldu (PID: $$PID)"; \
	else \
		echo "Calisir durumda server bulunamadi"; \
	fi

serve-status:
	@lsof -nP -iTCP:8000 -sTCP:LISTEN | grep php | awk '{print "Laravel serve calisiyor — PID: "$$2}' || echo "Laravel serve KAPALI"
	@lsof -nP -iTCP:8888 -sTCP:LISTEN 2>/dev/null | head -2 | awk '{print "Port 8888 (MAMP?): "$$1" PID "$$2}' || echo "Port 8888: kapali"

up:
	docker compose -f docker/docker-compose.yml up -d

# ── Laravel Docker Container Yönetimi ────────────────────────────────────────

app-build:
	@echo "=== Laravel Docker image build ediliyor... ==="
	docker compose -f docker/docker-compose.yml build laravel_fpm

app-up:
	@echo "=== Laravel FPM + Nginx başlatılıyor... ==="
	docker compose -f docker/docker-compose.yml up -d laravel_fpm laravel_nginx
	@echo "Bekleniyor..."
	@sleep 5
	@docker ps --format "table {{.Names}}\t{{.Status}}" | grep -E "laravel_"
	@echo ""
	@echo "Laravel API: http://localhost:8888/api/v1"
	@echo "Metrics:     http://localhost:8888/api/metrics"

app-down:
	docker compose -f docker/docker-compose.yml stop laravel_fpm laravel_nginx
	docker compose -f docker/docker-compose.yml rm -f laravel_fpm laravel_nginx

app-restart:
	@echo "=== Laravel container'ları yeniden başlatılıyor... ==="
	docker compose -f docker/docker-compose.yml restart laravel_fpm laravel_nginx
	@sleep 3
	@docker ps --format "table {{.Names}}\t{{.Status}}" | grep -E "laravel_"

app-logs:
	docker logs -f laravel_fpm

app-shell:
	docker exec -it laravel_fpm sh

app-migrate:
	@echo "=== Container içinde migrate:fresh --seed ==="
	docker exec laravel_fpm php artisan migrate:fresh --seed --force

app-worker:
	@echo "=== Container içinde queue worker başlatılıyor ==="
	docker exec -it laravel_fpm php artisan queue:work rabbitmq \
		--queue=invoice.queue,notification.queue,fulfillment.queue,refund.queue,audit.queue \
		--tries=3 --backoff=30 --timeout=120 --memory=256


down:
	docker compose -f docker/docker-compose.yml down

restart-filebeat:
	docker compose -f docker/docker-compose.yml up -d --force-recreate filebeat
	@sleep 5
	@docker logs obs_filebeat 2>&1 | tail -5

filebeat-logs:
	@docker logs obs_filebeat 2>&1 | tail -20

# ── RabbitMQ ─────────────────────────────────────────────────────────────────

rabbitmq:
	@echo "RabbitMQ Management UI: http://localhost:15672"
	@echo "Kullanici: b2b / Sifre: secret"
	@open "http://localhost:15672" 2>/dev/null || true

queue-status:
	@echo "=== Queue Durumu ==="
	@curl -s -u b2b:secret "http://localhost:15672/api/queues/%2F" \
		| python3 scripts/queue_status.py

queue-watch:
	@echo "=== Queue Canli Izleme (her 3s) — Durdurmak: Ctrl+C ==="
	@echo "  EverPub/EverAck artiyorsa mesajlar isleniyor demektir."
	@echo ""
	@while true; do \
		clear; \
		echo "=== Queue Durumu — $$(date '+%H:%M:%S') ==="; \
		curl -s -u b2b:secret "http://localhost:15672/api/queues/%2F" \
			| python3 scripts/queue_status.py; \
		sleep 3; \
	done

queue-purge:
	@echo "=== Queue Temizleme ==="
	@for q in invoice.queue notification.queue fulfillment.queue refund.queue audit.queue failed.queue; do \
		STATUS=$$(curl -s -o /dev/null -w "%{http_code}" -u b2b:secret \
			-X DELETE "http://localhost:15672/api/queues/%2F/$$q/contents"); \
		echo "  $$q → HTTP $$STATUS"; \
	done

worker:
	@echo "Queue worker baslatiliyor..."
	@echo "Queues: invoice.queue, notification.queue, fulfillment.queue, refund.queue, audit.queue"
	@php artisan queue:work rabbitmq \
		--queue=invoice.queue,notification.queue,fulfillment.queue,refund.queue,audit.queue \
		--tries=3 \
		--backoff=30 \
		--timeout=120 \
		--memory=256 \
		--sleep=3

# ── Sprint 3 — Big Data Testleri ─────────────────────────────────────────────

load-test:
	@echo "=== Artillery Yuk Testi (6 dakika) ==="
	@echo "--- Dealer kredisi + stok sıfırlanıyor..."
	@docker compose -f docker/docker-compose.yml exec -T laravel_fpm php artisan tinker --no-interaction <<< \
		"\App\Domain\Dealer\Models\Dealer::find(1)->update(['used_credit'=>0]); \App\Domain\Inventory\Models\Stock::query()->update(['reserved'=>0]); echo 'reset ok';" 2>/dev/null | tail -1 || true
	@mkdir -p artillery/reports
	@cd artillery && npx artillery run load-test.yml \
		--output reports/last.json \
		2>&1 | tee /tmp/artillery-last.log

load-test-smoke:
	@echo "=== Artillery Smoke Testi (30s) ==="
	@echo "--- Dealer kredisi + stok sıfırlanıyor..."
	@docker compose -f docker/docker-compose.yml exec -T laravel_fpm php artisan tinker --no-interaction <<< \
		"\App\Domain\Dealer\Models\Dealer::find(1)->update(['used_credit'=>0]); \App\Domain\Inventory\Models\Stock::query()->update(['reserved'=>0]); echo 'reset ok';" 2>/dev/null | tail -1 || true
	@mkdir -p artillery/reports
	@cd artillery && npx artillery run smoke-test.yml \
		--output reports/smoke.json

load-test-stress:
	@echo "=== Artillery Stres Testi (10 dakika) ==="
	@echo "--- Dealer kredisi + stok sıfırlanıyor..."
	@docker compose -f docker/docker-compose.yml exec -T laravel_fpm php artisan tinker --no-interaction <<< \
		"\App\Domain\Dealer\Models\Dealer::find(1)->update(['used_credit'=>0]); \App\Domain\Inventory\Models\Stock::query()->update(['reserved'=>0]); echo 'reset ok';" 2>/dev/null | tail -1 || true
	@mkdir -p artillery/reports
	@cd artillery && npx artillery run stress-test.yml \
		--output reports/stress.json \
		2>&1 | tee /tmp/artillery-stress.log

load-report:
	@if [ -f artillery/reports/last.json ]; then \
		artillery report artillery/reports/last.json \
			--output artillery/reports/last.html && \
		open artillery/reports/last.html 2>/dev/null || \
		echo "Rapor: artillery/reports/last.html"; \
	else \
		echo "Rapor bulunamadi. Once: make load-test"; \
	fi

k6-run:
	@echo "=== k6 Yuk Testi ==="
	@mkdir -p k6/reports
	@k6 run \
		--out json=k6/reports/result.json \
		k6/load-test.js

k6-smoke:
	@echo "=== k6 Smoke Testi (30s, 1 VU) ==="
	@mkdir -p k6/reports
	@k6 run \
		--vus 1 \
		--duration 30s \
		--out json=k6/reports/smoke.json \
		k6/load-test.js

k6-stress:
	@echo "=== k6 Stres Testi (100 VU, 5 dakika) ==="
	@mkdir -p k6/reports
	@k6 run \
		--vus 100 \
		--duration 5m \
		--out json=k6/reports/stress.json \
		k6/load-test.js

N ?= 1000
queue-flood:
	@echo "=== Queue Flood: $(N) mesaj ==="
	@php artisan queue:flood --count=$(N) --type=mixed

queue-flood-dry:
	@echo "=== Queue Flood DRY-RUN: $(N) mesaj ==="
	@php artisan queue:flood --count=$(N) --type=mixed --dry

N ?= 10000
es-bulk-test:
	@echo "=== ES Bulk Index Testi: $(N) dokuman ==="
	@php artisan elasticsearch:bulk-index --count=$(N)

es-bulk-dry:
	@echo "=== ES Bulk Index DRY-RUN: $(N) dokuman ==="
	@php artisan elasticsearch:bulk-index --count=$(N) --dry

ORDERS ?= 100000
seed-large:
	@echo "=== LargeScaleSeeder: $(ORDERS) siparis ==="
	@echo "Tahmini sure: $$(( $(ORDERS) / 700 )) saniye"
	@SEED_ORDERS=$(ORDERS) php artisan db:seed --class=LargeScaleSeeder

test-load:
	@php artisan test --testsuite=Load --colors=always

load-dashboard:
	@echo "Grafana Load Test Dashboard:"
	@echo "  http://localhost:3000/d/b2b-load-test-sprint3"
	@open "http://localhost:3000/d/b2b-load-test-sprint3" 2>/dev/null || true

## SLO Kontrol ──────────────────────────────────────────────────────────────
slo-check:
	@echo "Sprint 3 SLO Raporu (Prometheus anlık)..."
	@python3 scripts/slo_check.py

slo-watch:
	@echo "SLO izleme başladı (her 15s). Durdurmak: Ctrl+C"
	@python3 scripts/slo_check.py --watch 15

slo-json:
	@python3 scripts/slo_check.py --json
