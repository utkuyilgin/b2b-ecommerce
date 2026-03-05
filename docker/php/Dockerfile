# ══════════════════════════════════════════════════════════════════════════════
# Laravel PHP-FPM — B2B E-Commerce
# ══════════════════════════════════════════════════════════════════════════════
#
# PHP 8.4 FPM üzerine Laravel için gerekli tüm extension'lar kurulu.
# Prometheus metriklerini /api/metrics endpoint'inden sunar.
# ══════════════════════════════════════════════════════════════════════════════

FROM php:8.4-fpm-alpine

LABEL maintainer="B2B E-Commerce Team"

# ── Sistem bağımlılıkları ────────────────────────────────────────────────────
RUN apk add --no-cache \
    git \
    curl \
    unzip \
    zip \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    libwebp-dev \
    freetype-dev \
    oniguruma-dev \
    libxml2-dev \
    libsodium-dev \
    icu-dev \
    linux-headers \
    $PHPIZE_DEPS

# ── PHP Extension'ları ───────────────────────────────────────────────────────
RUN docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
        --with-webp && \
    docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip \
        intl \
        xml \
        soap \
        opcache \
        sockets \
        sodium

# ── Redis + APCu (PECL) ──────────────────────────────────────────────────────
# APCu: Prometheus metriklerini FPM worker'ları arasında paylaşmak için zorunlu.
# InMemory storage kullanılırsa her request sonunda metric verisi kaybolur.
# redis ve apcu ayrı ayrı kurulur — birlikte kurulduğunda apcu sessizce atlanıyor.
RUN pecl install redis-6.3.0 && docker-php-ext-enable redis
RUN pecl install apcu && docker-php-ext-enable apcu

# ── OPcache konfigürasyonu (production-ready) ────────────────────────────────
RUN echo "opcache.enable=1" >> /usr/local/etc/php/conf.d/opcache.ini && \
    echo "opcache.enable_cli=0" >> /usr/local/etc/php/conf.d/opcache.ini && \
    echo "opcache.memory_consumption=256" >> /usr/local/etc/php/conf.d/opcache.ini && \
    echo "opcache.max_accelerated_files=20000" >> /usr/local/etc/php/conf.d/opcache.ini && \
    echo "opcache.revalidate_freq=0" >> /usr/local/etc/php/conf.d/opcache.ini && \
    echo "opcache.validate_timestamps=1" >> /usr/local/etc/php/conf.d/opcache.ini

# ── APCu konfigürasyonu (Prometheus shared memory storage) ───────────────────
# shm_size: tüm Prometheus counter/histogram verilerini tutmak için 64M yeterli.
# enable_cli=0: sadece FPM worker'larında aktif (CLI/artisan'da InMemory kullanılır).
RUN echo "apc.enabled=1" >> /usr/local/etc/php/conf.d/apcu.ini && \
    echo "apc.enable_cli=0" >> /usr/local/etc/php/conf.d/apcu.ini && \
    echo "apc.shm_size=64M" >> /usr/local/etc/php/conf.d/apcu.ini && \
    echo "apc.ttl=0" >> /usr/local/etc/php/conf.d/apcu.ini

# ── PHP-FPM ayarları ─────────────────────────────────────────────────────────
RUN echo "upload_max_filesize=64M" >> /usr/local/etc/php/conf.d/custom.ini && \
    echo "post_max_size=64M" >> /usr/local/etc/php/conf.d/custom.ini && \
    echo "memory_limit=512M" >> /usr/local/etc/php/conf.d/custom.ini && \
    echo "max_execution_time=300" >> /usr/local/etc/php/conf.d/custom.ini

# ── Composer ─────────────────────────────────────────────────────────────────
COPY --from=composer:2.7 /usr/bin/composer /usr/bin/composer

# ── Çalışma dizini ───────────────────────────────────────────────────────────
WORKDIR /var/www/html

# ── Uygulama dosyaları ───────────────────────────────────────────────────────
COPY . .

# ── Composer bağımlılıkları (vendor klasörü varsa skip) ─────────────────────
RUN composer install \
        --optimize-autoloader \
        --no-interaction \
        --no-scripts \
        --prefer-dist

# ── Dosya izinleri ───────────────────────────────────────────────────────────
RUN chown -R www-data:www-data /var/www/html/storage \
                                /var/www/html/bootstrap/cache && \
    chmod -R 775 /var/www/html/storage \
                 /var/www/html/bootstrap/cache

# ── Startup script — env vars hazır olduktan sonra cache alır ────────────────
RUN printf '#!/bin/sh\nset -e\ncd /var/www/html\necho "[entrypoint] Clearing stale bootstrap cache..."\nphp artisan config:clear 2>/dev/null || true\nphp artisan route:clear  2>/dev/null || true\necho "[entrypoint] Building config & route cache with live env vars..."\nphp artisan config:cache\nphp artisan route:cache\necho "[entrypoint] Starting php-fpm..."\nexec "$@"\n' > /usr/local/bin/entrypoint.sh && \
    chmod +x /usr/local/bin/entrypoint.sh

# ── www-data kullanıcısına geç ───────────────────────────────────────────────
USER www-data

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
