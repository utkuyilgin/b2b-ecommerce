<?php

namespace App\Logging;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AlertManager — Production Alert Sistemi
 *
 * CRITICAL ve üzeri log seviyelerini tespit edip
 * Slack ve/veya webhook hedeflerine bildirim gönderir.
 *
 * Neden ayrı bir sınıf?
 * Log::critical() çağrısı sadece dosyaya yazar.
 * AlertManager ise bu olayı "yaşayan" bir ekibe iletir.
 * İkisini ayrı tutmak Single Responsibility sağlar:
 * log sistemi bozulsa bile alert çalışabilir, tersi de geçerli.
 *
 * Entegrasyon noktaları:
 *   1. bootstrap/app.php → withExceptions() içinde
 *   2. Doğrudan servis katmanında: AlertManager::critical(...)
 *   3. Monolog Slack handler (config/logging.php 'slack' kanalı)
 *
 * ─────────────────────────────────────────────────────────────
 * ALERT FATIGUE (Uyarı Yorgunluğu) — En Önemli Kural
 * ─────────────────────────────────────────────────────────────
 *
 * Her ERROR'ı Slack'e gönderme. Ekip bildirimleri kapatmaya başlar.
 * Gerçek kritik olaylar gürültüde kaybolur.
 *
 * Kurallar:
 *   ERROR    → Sadece log dosyasına (izle, alarm kurma)
 *   CRITICAL → Slack'e gönder (ekip görür, mesai saatinde inceler)
 *   ALERT    → Slack + PagerDuty (biri hemen bakmalı)
 *   EMERGENCY → Tüm kanallar + SMS (sistem tamamen çöktü)
 *
 * Rate limiting (flood prevention):
 *   Aynı hata 1 dakika içinde 3 kez gelirse → tek alert gönder.
 *   Sonrakini "X kez tekrar etti" notu ile gönder.
 */
class AlertManager
{
    /**
     * Alert göndermek için minimum log seviyesi.
     * Bu seviyenin altındakileri sessizce geç.
     */
    public const MIN_ALERT_LEVEL_CODE = 500; // CRITICAL = 500

    /**
     * Aynı alert'ın tekrar gönderilmeden önce beklemesi gereken saniye.
     * Flood prevention için cache key TTL'i.
     */
    public const THROTTLE_SECONDS = 60;

    /**
     * Throttle'dan önce kaç kez aynı alert geçsin?
     */
    public const THROTTLE_LIMIT = 3;

    /**
     * CRITICAL seviyesi için Slack bildirimi gönderir.
     *
     * Kullanım:
     *   AlertManager::notify('critical', 'DB bağlantısı kesildi', $context);
     *
     * @param  string $level    PSR-3 log seviyesi
     * @param  string $message  Log mesajı
     * @param  array  $context  Log context
     * @return bool             true = gönderildi, false = atlandı (eşik/throttle)
     */
    public static function notify(string $level, string $message, array $context = []): bool
    {
        $levelCode = match (strtolower($level)) {
            'emergency' => 600,
            'alert'     => 550,
            'critical'  => 500,
            'error'     => 400,
            default     => 0,
        };

        // Eşiğin altında → bildirim gönderme
        if ($levelCode < self::MIN_ALERT_LEVEL_CODE) {
            return false;
        }

        // ── Throttle kontrolü ─────────────────────────────────────────────────
        // Aynı mesaj kısa sürede tekrar geliyorsa flood etme.
        if (self::isThrottled($message)) {
            return false;
        }

        // ── Slack'e gönder ────────────────────────────────────────────────────
        $webhookUrl = config('logging.channels.slack.url');
        if ($webhookUrl) {
            self::sendSlack($webhookUrl, $level, $message, $context);
        }

        return true;
    }

    /**
     * Slack Incoming Webhook'a mesaj gönderir.
     *
     * Slack mesaj formatı:
     *   🚨 *CRITICAL* — Primary database connection lost
     *   App: `myapp` | Env: `production` | 2026-03-02 08:00:00
     *   Correlation: `a1b2-c3d4` | Trace: `abc123...`
     *   Context: ```{"host": "db-01", "port": 3306}```
     */
    private static function sendSlack(
        string $webhookUrl,
        string $level,
        string $message,
        array $context,
    ): void {
        $emoji = match (strtolower($level)) {
            'emergency' => '💀',
            'alert'     => '🔴',
            'critical'  => '🚨',
            default     => '⚠️',
        };

        $correlationId = app()->bound('correlation_id') ? app('correlation_id') : 'N/A';
        $traceId       = $context['trace_id'] ?? 'N/A';

        // Hassas verileri context'ten temizle (maskeleme zaten JsonFormatter'da var
        // ama Slack mesajı formatter'dan geçmiyor, manuel temizleyelim)
        $safeContext = array_filter($context, fn($k) => ! in_array(
            strtolower($k),
            ['password', 'token', 'secret', 'card_number', 'cvv'],
            strict: true,
        ), ARRAY_FILTER_USE_KEY);

        $payload = [
            'text'        => "{$emoji} *" . strtoupper($level) . "* — {$message}",
            'attachments' => [[
                'color'  => match (strtolower($level)) {
                    'emergency', 'alert' => 'danger',
                    'critical'           => 'warning',
                    default              => '#cccccc',
                },
                'fields' => [
                    ['title' => 'App',         'value' => config('app.name'),  'short' => true],
                    ['title' => 'Env',         'value' => config('app.env'),   'short' => true],
                    ['title' => 'Time',        'value' => now()->toDateTimeString(), 'short' => true],
                    ['title' => 'Host',        'value' => gethostname(),       'short' => true],
                    ['title' => 'Correlation', 'value' => $correlationId,      'short' => true],
                    ['title' => 'Trace',       'value' => substr($traceId, 0, 16) . '...', 'short' => true],
                ],
                'text'   => empty($safeContext) ? '' : '```' . json_encode(
                    $safeContext,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
                ) . '```',
                'footer' => 'Laravel AlertManager',
                'ts'     => time(),
            ]],
        ];

        try {
            // Timeout kısa tut — alert gönderimi ana akışı bloke etmemeli
            Http::timeout(3)->post($webhookUrl, $payload);
        } catch (\Throwable $e) {
            // Alert gönderilemedi — ama bu ana akışı durdurmamalı.
            // Sadece log dosyasına yaz (sonsuz döngü olmaz çünkü seviye düşük).
            Log::warning('AlertManager: Slack bildirimi gönderilemedi', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Aynı mesajın kısa sürede tekrar gelmesini önler (flood protection).
     *
     * Cache'de bu mesaj için bir sayaç tutar.
     * Sayaç THROTTLE_LIMIT'e ulaşana kadar true (throttle değil) döner.
     * Sonrasında THROTTLE_SECONDS boyunca false (throttle et) döner.
     *
     * @param  string $message
     * @return bool  true = throttle uygulandı (gönderme), false = gönder
     */
    private static function isThrottled(string $message): bool
    {
        if (! app()->bound('cache')) {
            return false; // Cache yoksa throttle atlama
        }

        $key   = 'alert_throttle:' . md5($message);
        $count = cache()->get($key, 0);

        if ($count >= self::THROTTLE_LIMIT) {
            return true; // Throttle uygula
        }

        cache()->put($key, $count + 1, self::THROTTLE_SECONDS);
        return false;
    }
}
