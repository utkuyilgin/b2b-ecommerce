<?php

namespace App\Logging;

use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;

/**
 * TelescopeTagging — Telescope Entry'lerine Otomatik Tag Ekler
 *
 * Telescope her entry'yi saklamadan önce tag() callback'ini çağırır.
 * Bu sınıf correlation_id ve user_id'yi her entry'ye tag olarak ekler.
 *
 * Neden önemli?
 * ─────────────────────────────────────────────────────────────────────
 * Telescope UI'da "tag" ile arama yapılabilir:
 *   /telescope/requests?tag=corr:abc-123-def
 *
 * Bu sayede:
 *   1. Bir user'ın aldığı hataya git → correlation_id bul
 *   2. Telescope'da o correlation_id'yi ara
 *   3. O request'in tetiklediği TÜM olayları gör:
 *      - HTTP request detayı
 *      - Tetiklenen DB sorguları
 *      - Queue job'lar
 *      - Log satırları
 *      - Exception detayı
 *
 * Kullanım (TelescopeServiceProvider::register() içinde):
 *   TelescopeTagging::register();
 *
 * Tag formatı:
 *   corr:{correlation_id}   → Correlation ID ile arama
 *   user:{user_id}          → User bazlı filtreleme
 */
class TelescopeTagging
{
    public static function register(): void
    {
        Telescope::tag(function (IncomingEntry $entry): array {
            $tags = [];

            // ── Correlation ID Tag ────────────────────────────────────────────
            // HTTP request'ten veya container'dan al
            if (app()->bound('correlation.id')) {
                $correlationId = app('correlation.id');
                if ($correlationId) {
                    $tags[] = 'corr:' . $correlationId;
                }
            }

            // ── User Tag ──────────────────────────────────────────────────────
            // Authenticated user varsa tag ekle
            // "user:42 olan tüm request'leri göster" için
            if ($userId = auth()->id()) {
                $tags[] = 'user:' . $userId;
            }

            // ── Log Level Tag (Log entry'leri için) ───────────────────────────
            // Telescope'da "tag:level:critical" ile kritik logları filtrele
            if ($entry->type === 'log' && isset($entry->content['level'])) {
                $tags[] = 'level:' . strtolower($entry->content['level']);
            }

            // ── Slow Query Tag (Query entry'leri için) ────────────────────────
            if ($entry->type === 'query' && ($entry->content['time'] ?? 0) >= 500) {
                $tags[] = 'slow-query';
            }

            return $tags;
        });
    }
}
