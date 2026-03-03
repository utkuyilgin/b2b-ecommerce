<?php

namespace App\Logging;

/**
 * LogPolicy — Log Severity Karar Merkezi
 *
 * Bu sınıf iki amaca hizmet eder:
 *
 * 1. YAŞAYAN DOKÜMANTASYON:
 *    Takımdaki her geliştirici "hangi durumda hangi level?" sorusunu
 *    buraya bakarak cevaplar. Wiki'ye yazılmış kurallar zamanla eskir,
 *    kod içindeki kurallar her zaman günceldir.
 *
 * 2. ÇALIŞAN HELPER:
 *    Exception nesnesi verir, doğru log level'ını alırsın.
 *    Seviye kararını tek noktada merkezileştirir.
 *
 * ──────────────────────────────────────────────────────────────────────────────
 * PSR-3 SEVİYE KILAVUZU
 * ──────────────────────────────────────────────────────────────────────────────
 *
 * DEBUG (100)
 *   Ne zaman: Geliştirme sırasında akışı takip etmek için
 *   Production'da: LOG_LEVEL=warning ile tamamen susturulmalı
 *   Örnekler:
 *     - "Cache hit for key: user.42"
 *     - "SQL query: SELECT * FROM users WHERE id = ?"
 *     - "Entering PaymentService::charge() method"
 *   ❌ YANLIŞ: Log::debug('User password is: '.$password)
 *              → Debug log'a asla hassas veri yazılmaz
 *
 * INFO (200)
 *   Ne zaman: Normal, beklenen iş akışı olayları
 *   Production'da: Aktif olmalı, izlenebilir hacimde
 *   Örnekler:
 *     - "User #42 logged in"
 *     - "Order #ORD-9981 created successfully"
 *     - "Payment of 299.90 TRY processed"
 *     - "Email sent to user@example.com"
 *   ❌ YANLIŞ: Her DB sorgusunu INFO ile loglamak
 *              → Hacim patlar, anlamlı olaylar kaybolur
 *
 * NOTICE (250)
 *   Ne zaman: Olağandışı ama hata olmayan durumlar, dikkat çekici bilgi
 *   Production'da: Aktif, düşük hacimli olmalı
 *   Örnekler:
 *     - "User attempted login with deprecated API key"
 *     - "Fallback payment gateway used (primary unavailable)"
 *     - "Config value missing, using default: 30"
 *     - "Deprecated method called: OldPaymentService::charge()"
 *
 * WARNING (300)
 *   Ne zaman: Hata değil ama yakında sorun çıkabilir, dikkat gerektirir
 *   Production'da: Aktif, trend takibi yapılmalı (artıyor mu?)
 *   Örnekler:
 *     - "Payment retry attempt 2/3"
 *     - "Response time 2800ms (threshold: 2000ms)"
 *     - "Disk usage at 75%"
 *     - "Rate limit approaching: 850/1000 requests"
 *     - "JWT token expires in 5 minutes"
 *   ❌ YANLIŞ: Log::warning('User not found')
 *              → Bu WARNING değil, normal bir uygulama durumu (404)
 *
 * ERROR (400)
 *   Ne zaman: Bir işlem başarısız oldu, sistem çalışmaya devam ediyor
 *   Production'da: Her satırı incelenmeli, sayısı artıyorsa aksiyon
 *   Örnekler:
 *     - "Payment failed: card_declined (user_id: 42)"
 *     - "External API returned 500: Stripe"
 *     - "File upload failed: permission denied"
 *     - "Email delivery failed after 3 retries"
 *   ❌ YANLIŞ: Log::error('Validation failed')
 *              → Kullanıcı hatası ERROR değil, beklenen durum
 *   ❌ YANLIŞ: Log::error('User not found')
 *              → 404 response döndür, log yazma ya da INFO yaz
 *
 * CRITICAL (500)
 *   Ne zaman: Önemli bir bileşen çöktü, acil müdahale gerekebilir
 *   Production'da: Anında Slack/PagerDuty bildirimi gitmeli
 *   Örnekler:
 *     - "Primary database connection lost"
 *     - "Payment processor completely unavailable (all gateways failed)"
 *     - "Redis connection refused, cache disabled"
 *     - "Queue worker crashed"
 *   ❌ YANLIŞ: Her exception'ı CRITICAL yazmak
 *              → Gerçek kritik olaylar gürültüde kaybolur
 *
 * ALERT (550)
 *   Ne zaman: Biri hemen uyandırılmalı, otomatik recovery mümkün değil
 *   Production'da: Nöbetçi mühendise SMS/çağrı gitmeli
 *   Örnekler:
 *     - "Fraud detected: unusual transaction pattern"
 *     - "Data breach attempt detected"
 *     - "All payment gateways failed, revenue stopped"
 *     - "Database replication lag > 30 seconds"
 *
 * EMERGENCY (600)
 *   Ne zaman: Sistem tamamen kullanılamaz durumda
 *   Production'da: Tüm ekip uyandırılmalı, incident açılmalı
 *   Örnekler:
 *     - "Application cannot boot: config missing"
 *     - "Database corrupted"
 *     - "All servers down"
 */
class LogPolicy
{
    /**
     * Exception sınıfına göre doğru log level'ını döner.
     *
     * Laravel'in exception handler'ı her exception'ı varsayılan olarak
     * ERROR ile loglar. Oysa bazı exception'lar tamamen beklenen durumlardır
     * (ValidationException, AuthenticationException, ModelNotFoundException).
     *
     * Bu method exception tipine göre akıllıca karar verir.
     *
     * @param  \Throwable $e
     * @return string  PSR-3 log level string
     */
    public static function levelForException(\Throwable $e): string
    {
        return match (true) {

            // ── Beklenen / Kullanıcı Kaynaklı Hatalar → INFO veya WARNING ────
            //
            // Bu exception'lar uygulamanın hata vermediğini,
            // kullanıcının yanlış bir şey yaptığını gösterir.
            // ERROR yazmak istatistikleri kirletir.

            $e instanceof \Illuminate\Validation\ValidationException
                => 'info',     // Form validation — tamamen normal, beklenen
            $e instanceof \Illuminate\Auth\AuthenticationException
                => 'warning',  // Giriş yapmamış kullanıcı — suspicious olabilir
            $e instanceof \Illuminate\Auth\Access\AuthorizationException
                => 'warning',  // Yetkisiz erişim — güvenlik logu olarak izle
            $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException
                => 'info',     // 404 — kullanıcı olmayan kaynağa baktı
            $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
                => 'info',     // 404 route
            $e instanceof \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException
                => 'warning',  // Rate limit aşımı — trend takibi için warning

            // ── Sistem / Altyapı Hataları → ERROR veya CRITICAL ──────────────
            //
            // Bu exception'lar gerçekten bir şeylerin yanlış gittiğini gösterir.

            $e instanceof \Illuminate\Database\QueryException
                => 'error',    // DB sorgu hatası — bozuk query veya schema
            $e instanceof \GuzzleHttp\Exception\ConnectException
                => 'error',    // Dış servise bağlanamadı
            $e instanceof \GuzzleHttp\Exception\ServerException
                => 'error',    // Dış servis 5xx döndü

            // ── Bilinmeyen / Beklenmeyen Hatalar → ERROR ─────────────────────
            default => 'error',
        };
    }

    /**
     * HTTP status code'a göre log level döner.
     * Controller'larda response döndürürken loglama kararı için.
     *
     * @param  int    $statusCode  HTTP durum kodu
     * @return string|null         Null = log yazma
     */
    public static function levelForHttpStatus(int $statusCode): ?string
    {
        return match (true) {
            $statusCode >= 500 => 'error',    // Sunucu hatası — logla
            $statusCode >= 400 => 'warning',  // İstemci hatası — izle
            $statusCode >= 300 => null,        // Redirect — loglama
            $statusCode >= 200 => null,        // Başarı — loglama (INFO channel ayrıca halleder)
            default            => 'warning',
        };
    }

    /**
     * Yavaş sorgu eşiklerine göre log level döner.
     * DB query observer veya middleware'lerde kullanım için.
     *
     * @param  float $durationMs  Sorgu süresi milisaniye
     * @return string|null        Null = log yazma
     */
    public static function levelForQueryDuration(float $durationMs): ?string
    {
        return match (true) {
            $durationMs >= 5000 => 'critical', // 5sn+ → kritik, index yok mu?
            $durationMs >= 2000 => 'error',    // 2sn+ → hata seviyesi yavaşlık
            $durationMs >= 500  => 'warning',  // 500ms+ → uyarı
            $durationMs >= 100  => 'info',     // 100ms+ → bilgi olarak kaydet
            default             => null,        // Hızlı → loglama
        };
    }
}
