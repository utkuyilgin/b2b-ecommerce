#!/bin/sh
# ══════════════════════════════════════════════════════════════════════════════
# Laravel startup entrypoint
# Runs AFTER Docker injects env vars (env_file / -e flags), so APP_KEY
# and other secrets are available when we build the config cache.
# ══════════════════════════════════════════════════════════════════════════════
set -e

cd /var/www/html

echo "[entrypoint] Clearing stale bootstrap cache..."
php artisan config:clear  2>/dev/null || true
php artisan route:clear   2>/dev/null || true

echo "[entrypoint] Building config & route cache with live env vars..."
php artisan config:cache
php artisan route:cache

echo "[entrypoint] Starting php-fpm..."
exec "$@"
