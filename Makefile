BASE_URL = http://localhost:8888
API      = $(BASE_URL)/api/v1
TOKEN_FILE = /tmp/b2b_token

.PHONY: help login me logout products order order-fail trace kibana grafana prometheus es-status logs-count logs-sample up down restart-filebeat stack-status filebeat-logs test test-unit test-feature test-coverage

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
	@echo "Test:"
	@echo "  make test             -- Tum testleri calistir"
	@echo "  make test-unit        -- Sadece Unit testler"
	@echo "  make test-feature     -- Sadece Feature testler"
	@echo "  make test-coverage    -- HTML coverage raporu (storage/coverage/)"
	@echo ""
	@echo "Monitoring:"
	@echo "  make kibana           -- Kibana Discover'i ac"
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

login:
	@curl -s -X POST "$(API)/auth/login" \
		-H "Content-Type: application/json" \
		-d '{"email":"admin@b2b.test","password":"password"}' \
		| python3 -c "import json,sys; d=json.load(sys.stdin); t=d['data']['token']; open('$(TOKEN_FILE)','w').write(t); print('Token kaydedildi:', t[:30]+'...')"

me:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	curl -s "$(API)/auth/me" -H "Authorization: Bearer $$TOKEN" | python3 -m json.tool

logout:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	curl -s -X POST "$(API)/auth/logout" -H "Authorization: Bearer $$TOKEN" | python3 -m json.tool
	@rm -f $(TOKEN_FILE)

products:
	@TOKEN=$$(cat $(TOKEN_FILE) 2>/dev/null) && \
	curl -s "$(API)/products?per_page=5" -H "Authorization: Bearer $$TOKEN" \
		| python3 -c "import json,sys; d=json.load(sys.stdin); [print(f'  [{p[\"sku\"]}] {p[\"name\"]} -- {p[\"base_price\"]} TRY') for p in d.get('data',[])]"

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
	@docker ps --format "table {{.Names}}\t{{.Status}}" | grep -E "NAME|obs_|b2b_"
	@echo ""
	@echo "Kibana:        http://localhost:5601/app/discover#/?_a=(index:'b16cd3b6-f577-4fcf-9c22-8ea3d0b918ed')"
	@echo "Grafana:       http://localhost:3000/d/laravel-observability-v2  (admin/admin)"
	@echo "Prometheus:    http://localhost:9090/targets"
	@echo "Elasticsearch: http://localhost:9200"
	@echo "Laravel API:   http://localhost:8888/api/v1"

up:
	docker compose -f docker/docker-compose.yml up -d

down:
	docker compose -f docker/docker-compose.yml down

restart-filebeat:
	docker compose -f docker/docker-compose.yml up -d --force-recreate filebeat
	@sleep 5
	@docker logs obs_filebeat 2>&1 | tail -5

filebeat-logs:
	@docker logs obs_filebeat 2>&1 | tail -20
