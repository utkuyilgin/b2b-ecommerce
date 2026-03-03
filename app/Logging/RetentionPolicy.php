<?php

namespace App\Logging;

/**
 * RetentionPolicy — Log Saklama Politikası Karar Merkezi
 *
 * Bu sınıf iki amaca hizmet eder:
 *
 * 1. YAŞAYAN DOKÜMANTASYON:
 *    "Bu logu ne kadar saklarız?" sorusunun cevabı wiki'de değil,
 *    çalışan kod içinde yaşar. Geliştiriciler, DevOps, güvenlik ve
 *    hukuk ekibi tek yerden okur.
 *
 * 2. ÇALIŞAN POLICY ENGINE:
 *    LogArchiveCommand ve LogPruneCommand bu sınıfı kullanır.
 *    Tier değiştirmek istersen sadece bu dosyayı düzenlersin,
 *    komutlar otomatik olarak yeni kurallara uyar.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * LOG SAKLAMA STRATEJİSİ — 3 TIER
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * TIER 1 — HOT (Sıcak): Local Disk, Anlık Erişim
 * ┌─────────────────────────────────────────────────────────┐
 * │  Süre    : 7 gün                                        │
 * │  Yer     : storage/logs/  (local disk)                  │
 * │  Format  : .log (ham JSON, sıkıştırılmamış)             │
 * │  Erişim  : Anlık — `tail -f`, `grep`, `php artisan log` │
 * │  Maliyet : Yüksek (disk I/O, depolama maliyeti)         │
 * │  Neden 7 gün: Aktif incident araştırması bu pencerede   │
 * │               yapılır. 7 günden eski hot log nadiren    │
 * │               okunur, cold storage'a geçmeye hazır.     │
 * └─────────────────────────────────────────────────────────┘
 *
 * TIER 2 — COLD (Soğuk): S3 / Object Storage, Arşiv
 * ┌─────────────────────────────────────────────────────────┐
 * │  Süre    : 30 gün (genel) / 90 gün (security/audit)    │
 * │  Yer     : S3 bucket (logs/{app}/{env}/{date}/)         │
 * │  Format  : .log.gz (gzip ile %70-90 küçülme)           │
 * │  Erişim  : Dakikalar — S3 GET + gunzip                  │
 * │  Maliyet : Düşük ($0.023/GB/ay S3 Standard)            │
 * │  Neden 30 gün: KVKK/GDPR audit penceresi, SLA raporları │
 * │  Neden 90 gün: Güvenlik olayı soruşturması, PCI-DSS     │
 * └─────────────────────────────────────────────────────────┘
 *
 * TIER 3 — FROZEN (Dondurulmuş): S3 Glacier, Yasal Zorunluluk
 * ┌─────────────────────────────────────────────────────────┐
 * │  Süre    : 1 yıl (genel) / 5 yıl (yasal/finansal)      │
 * │  Yer     : S3 Glacier Instant Retrieval                 │
 * │  Format  : .log.gz (arşivden taşınan)                   │
 * │  Erişim  : Saatler — Glacier restore işlemi gerekir     │
 * │  Maliyet : Çok düşük ($0.004/GB/ay Glacier)            │
 * │  Neden 1 yıl: TTK 10. madde, genel ticari kayıt süresi │
 * │  Neden 5 yıl: Finansal log (ödeme, fatura) yasal yüküm  │
 * └─────────────────────────────────────────────────────────┘
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * LOG KATEGORİLERİ VE SAKLAMA SÜRELERİ
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * | Kategori        | Hot  | Cold    | Frozen  | Yasal Dayanak            |
 * |-----------------|------|---------|---------|--------------------------|
 * | application     |  7g  | 30 gün  | 1 yıl   | Genel iş sürekliliği     |
 * | security        |  7g  | 90 gün  | 2 yıl   | 5651 sayılı Kanun        |
 * | audit           |  7g  | 90 gün  | 5 yıl   | TTK, SPK mevzuatı        |
 * | payment         |  7g  | 90 gün  | 5 yıl   | PCI-DSS requirement 10.7 |
 * | access          |  7g  | 30 gün  | 1 yıl   | KVKK Madde 12            |
 * | debug           |  3g  | silme   | silme   | Hassas veri riski        |
 * | scheduler       |  7g  | 30 gün  | silme   | Operasyonel ihtiyaç      |
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * GDPR / KVKK UYUM NOTLARI
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * ⚠️  Log dosyaları kişisel veri içerebilir (IP adresi, user_id, email).
 *     Bu nedenle:
 *
 *   1. AMAÇ SINIRLAMASI: Logları sadece teknik/güvenlik amaçla sakla.
 *      Pazarlama veya profil oluşturma için KULLANMA.
 *
 *   2. VERİ MİNİMİZASYONU: Loglara şifre, TC kimlik, kart numarası,
 *      tam banka hesabı YAZMA. JsonFormatter'da maskeleme yapılmalı.
 *      Örnek: "card": "4111...1111" ✅  "card": "4111111111111111" ❌
 *
 *   3. SÜRELI SAKLAMA: Yukarıdaki tablodaki süreler aşıldığında
 *      loglar fiziksel olarak SİLİNMELİ. "Arşivde duruyor" geçerli
 *      bir mazeret değil.
 *
 *   4. ERİŞİM KONTROLÜ: S3 bucket private olmalı. IAM policy ile
 *      sadece log servisi ve audit ekibi erişebilmeli.
 *
 *   5. ŞİFRELEME: S3'te SSE-KMS ile şifrele. Local diskte hassas
 *      kategoriler için dm-crypt / FileVault.
 *
 *   6. SİLME TALEBİ: KVKK/GDPR "unutulma hakkı" talebi geldiğinde
 *      o kullanıcıya ait log satırları anonymize edilmeli.
 *      user_id yerine hash(user_id + secret_salt) kullanmayı değerlendir.
 */
class RetentionPolicy
{
    // ── Log Tier Sabitleri ────────────────────────────────────────────────────

    /** Local disk üzerindeki sıcak log süresi (gün) */
    public const HOT_DAYS = 7;

    /** S3'teki genel cold storage süresi (gün) */
    public const COLD_DAYS_GENERAL = 30;

    /** S3'teki güvenlik/audit cold storage süresi (gün) */
    public const COLD_DAYS_SECURITY = 90;

    /** S3 Glacier'deki genel dondurulmuş saklama süresi (gün) */
    public const FROZEN_DAYS_GENERAL = 365;

    /** S3 Glacier'deki finansal/yasal saklama süresi (gün) — PCI-DSS, TTK */
    public const FROZEN_DAYS_FINANCIAL = 1825; // 5 yıl

    // ── Log Kategorisi → Politika Haritası ───────────────────────────────────

    /**
     * Her log kanalı için tam saklama politikasını döner.
     *
     * Dönen dizi anahtarları:
     *  - hot_days:    Local diskte kalma süresi
     *  - cold_days:   S3 Standard'da kalma süresi (0 = arşivleme)
     *  - frozen_days: S3 Glacier'da kalma süresi (0 = silme)
     *  - compress:    Arşivlerken gzip uygula?
     *  - s3_prefix:   S3 bucket içindeki klasör öneki
     *  - gdpr_note:   Bu kanal için özel KVKK/GDPR notu
     *
     * @param  string $channel  Log kanal adı (logging.php'deki key)
     * @return array{hot_days: int, cold_days: int, frozen_days: int, compress: bool, s3_prefix: string, gdpr_note: string}
     */
    public static function forChannel(string $channel): array
    {
        return match (true) {
            // ── Güvenlik Logları — En Uzun Saklama ───────────────────────────
            // Giriş, çıkış, yetkilendirme olayları.
            // 5651 sayılı Kanun: internet ortamında suç oluşturan içeriklere
            // yönelik erişim kayıtları 2 yıl saklanmalıdır.
            str_starts_with($channel, 'security')
                => [
                    'hot_days'    => self::HOT_DAYS,
                    'cold_days'   => self::COLD_DAYS_SECURITY,    // 90 gün S3
                    'frozen_days' => 730,                          // 2 yıl Glacier
                    'compress'    => true,
                    's3_prefix'   => 'security',
                    'gdpr_note'   => 'IP ve user_id içerir. 5651 gereği 2 yıl.',
                ],

            // ── Audit Logları — Yasal Zorunluluk ─────────────────────────────
            // Kim, ne zaman, ne değiştirdi. Finansal işlemler dahil.
            // TTK Madde 82: Ticari defterler 10 yıl saklanır.
            // Pratikte log için 5 yıl makul kabul görür.
            str_starts_with($channel, 'audit')
                => [
                    'hot_days'    => self::HOT_DAYS,
                    'cold_days'   => self::COLD_DAYS_SECURITY,    // 90 gün S3
                    'frozen_days' => self::FROZEN_DAYS_FINANCIAL, // 5 yıl Glacier
                    'compress'    => true,
                    's3_prefix'   => 'audit',
                    'gdpr_note'   => 'İşlem kaydı. TTK gereği 5 yıl zorunlu.',
                ],

            // ── Ödeme Logları — PCI-DSS Zorunluluğu ──────────────────────────
            // Kart işlemleri, para transferleri.
            // PCI-DSS Requirement 10.7: 12 ay online, 12 ay daha offline.
            // Biz 5 yıl ile güvende kalıyoruz.
            // ⚠️  Kart numarasının ilk 6 - son 4 dışındaki rakamları
            //     ASLA loglama. PCI-DSS ihlali olur.
            str_starts_with($channel, 'payment')
                => [
                    'hot_days'    => self::HOT_DAYS,
                    'cold_days'   => self::COLD_DAYS_SECURITY,    // 90 gün S3
                    'frozen_days' => self::FROZEN_DAYS_FINANCIAL, // 5 yıl Glacier
                    'compress'    => true,
                    's3_prefix'   => 'payment',
                    'gdpr_note'   => 'PCI-DSS: Kart verisi maskeli olmalı. 5 yıl.',
                ],

            // ── Debug Logları — Kısa Ömürlü, Hassas ─────────────────────────
            // Geliştirme ortamı çıktıları. Production'da LOG_LEVEL=warning
            // ile zaten yazılmaz ama yine de politika tanımlanmalı.
            // Debug logları SQL query params, user input gibi hassas
            // veriler içerebilir — arşivleme.
            str_starts_with($channel, 'debug')
                => [
                    'hot_days'    => 3,    // 3 günde sil
                    'cold_days'   => 0,    // S3'e taşıma, sil
                    'frozen_days' => 0,    // Glacier'a taşıma, sil
                    'compress'    => false,
                    's3_prefix'   => 'debug',
                    'gdpr_note'   => 'Hassas veri riski. Arşivleme, 3 günde sil.',
                ],

            // ── Erişim Logları (access) ───────────────────────────────────────
            // HTTP request/response logları. IP adresi içerir.
            // KVKK: IP adresi kişisel veri sayılır.
            str_starts_with($channel, 'access')
                => [
                    'hot_days'    => self::HOT_DAYS,
                    'cold_days'   => self::COLD_DAYS_GENERAL,  // 30 gün S3
                    'frozen_days' => self::FROZEN_DAYS_GENERAL, // 1 yıl Glacier
                    'compress'    => true,
                    's3_prefix'   => 'access',
                    'gdpr_note'   => 'IP adresi = kişisel veri (KVKK). 1 yıl.',
                ],

            // ── Genel Uygulama Logları (json_daily, application, vb.) ─────────
            default
                => [
                    'hot_days'    => self::HOT_DAYS,
                    'cold_days'   => self::COLD_DAYS_GENERAL,  // 30 gün S3
                    'frozen_days' => self::FROZEN_DAYS_GENERAL, // 1 yıl Glacier
                    'compress'    => true,
                    's3_prefix'   => 'application',
                    'gdpr_note'   => 'Genel log. user_id içerebilir. 1 yıl.',
                ],
        };
    }

    /**
     * Log dosyası adından tarih ayrıştırır.
     *
     * Desteklenen formatlar:
     *   laravel-2026-03-02.log       → Carbon\Carbon
     *   laravel-2026-03-02.log.gz    → Carbon\Carbon
     *   laravel.log                  → null (tarihsiz dosya)
     *
     * @param  string $filename
     * @return \Carbon\Carbon|null
     */
    public static function parseDateFromFilename(string $filename): ?\Carbon\Carbon
    {
        // laravel-YYYY-MM-DD.log veya laravel-YYYY-MM-DD.log.gz
        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $filename, $matches)) {
            try {
                return \Carbon\Carbon::createFromFormat('Y-m-d', $matches[1])
                    ->startOfDay();
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }

    /**
     * Bir log dosyasının hangi tier'de olması gerektiğini döner.
     *
     * @param  string         $filename  Dosya adı (path değil)
     * @param  string         $channel   Log kanal adı
     * @param  \Carbon\Carbon $now       Şimdiki zaman (test için inject edilebilir)
     * @return 'hot'|'cold'|'frozen'|'delete'
     */
    public static function tierForFile(
        string $filename,
        string $channel = 'json_daily',
        ?\Carbon\Carbon $now = null,
    ): string {
        $now    ??= \Carbon\Carbon::now();
        $policy   = self::forChannel($channel);
        $fileDate = self::parseDateFromFilename($filename);

        // Tarih parse edilemiyorsa (örn: laravel.log) → hot olarak kal
        if ($fileDate === null) {
            return 'hot';
        }

        $ageInDays = $fileDate->diffInDays($now);

        return match (true) {
            // Frozen süresi 0 ise ve hot_days geçtiyse direkt sil
            $policy['frozen_days'] === 0
                && $ageInDays >= $policy['hot_days']
                    => 'delete',

            // Cold süresi 0 ise ve hot_days geçtiyse direkt sil
            $policy['cold_days'] === 0
                && $ageInDays >= $policy['hot_days']
                    => 'delete',

            // Hot → Cold geçiş eşiği
            $ageInDays < $policy['hot_days']
                => 'hot',

            // Cold → Frozen geçiş eşiği
            // cold_days = 30 ise; 7-37 gün arası cold
            $ageInDays < ($policy['hot_days'] + $policy['cold_days'])
                => 'cold',

            // Frozen → Delete eşiği
            // frozen_days = 365 ise; 37-402 gün arası frozen
            $ageInDays < ($policy['hot_days'] + $policy['cold_days'] + $policy['frozen_days'])
                => 'frozen',

            // Tüm süreleri aştı → sil
            default => 'delete',
        };
    }

    /**
     * Saklama politikasının özetini insan-okunabilir formatta döner.
     * LogRetentionReport komutu bunu kullanır.
     *
     * @param  string $channel
     * @return string
     */
    public static function describe(string $channel): string
    {
        $p = self::forChannel($channel);

        $cold   = $p['cold_days']   > 0 ? "{$p['cold_days']}g S3" : 'arşivleme';
        $frozen = $p['frozen_days'] > 0
            ? ($p['frozen_days'] >= 365
                ? round($p['frozen_days'] / 365, 1) . 'y Glacier'
                : "{$p['frozen_days']}g Glacier")
            : 'silme';

        return sprintf(
            'Hot: %dg local → Cold: %s → Frozen: %s',
            $p['hot_days'],
            $cold,
            $frozen,
        );
    }
}
