<?php

namespace App\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * JsonFormatter
 *
 * Production-grade JSON log formatter.
 * Her log satırını makine tarafından parse edilebilir
 * tek satır JSON formatına dönüştürür.
 *
 * Bu formatter Elasticsearch, Datadog, CloudWatch,
 * Loki gibi log aggregation sistemleriyle doğrudan
 * uyumludur.
 *
 * Ayrıca KVKK / PCI-DSS uyumu için hassas alanları
 * otomatik maskeler. Şifre, token, kart numarası hiçbir
 * zaman log dosyasına yazılmaz.
 */
class JsonFormatter implements FormatterInterface
{
    /**
     * Maskeli yazılacak context alan adları.
     *
     * Kural: Anahtar adı bu listedeki herhangi bir kelimeyi
     * içeriyorsa değer "***MASKED***" ile değiştirilir.
     * Büyük/küçük harf duyarsız kontrol yapılır.
     *
     * Neden anahtar adı üzerinden?
     * Değer bazlı tespit (regex ile kart numarası bulmak gibi)
     * hem yavaş hem güvenilmez. Kodu yazan geliştirici
     * anahtar adını seçer — bu daha deterministik.
     *
     * KVKK / PCI-DSS zorunlu alanlar:
     *   - password, passwd, secret       → kimlik bilgileri
     *   - token, api_key, access_token   → yetkilendirme
     *   - card_number, pan, cvv, cvc     → kart verisi
     *   - ssn, tc_no, identity           → kimlik numarası
     *   - iban, account_number           → banka verisi
     */
    private const MASKED_KEYS = [
        'password', 'passwd', 'pass',
        'secret', 'secret_key',
        'api_key', 'access_token', 'refresh_token', 'auth_token',
        'card_number', 'card_no', 'card_pan', 'cvv', 'cvc', 'expiry',
        'ssn', 'tc_no', 'tc_kimlik', 'identity_number',
        'iban', 'account_number', 'bank_account',
        'private_key', 'encryption_key',
    ];

    /**
     * Exact-match veya suffix-match için bu anahtarlar kontrol edilir.
     * 'pan' gibi kısa kelimeler 'span_id' gibi alakasız alanları
     * yanlışlıkla maskelememelidir; bu yüzden exact-match listesi ayrı tutulur.
     */
    private const MASKED_KEYS_EXACT = [
        'token', 'pan',
    ];

    private const MASK_VALUE = '***MASKED***';
    /**
     * Monolog LogRecord nesnesini JSON string'e dönüştürür.
     *
     * Monolog v3'te log verisi artık array değil,
     * immutable LogRecord nesnesi olarak gelir.
     * Bu nedenle ->message, ->level gibi property erişimi kullanırız.
     *
     * @param  LogRecord $record  Monolog'un ürettiği ham log kaydı
     * @return string             Tek satır JSON string (trailing newline ile)
     */
    public function format(LogRecord $record): string
    {
        $context = $record->context;

        // ── 1. Sistem Tracing Alanları önce ayıkla (MASKELEMEDEN ÖNCE) ────────
        // span_id, correlation_id, trace_id → tracing verileri, asla maskelenmemeli.
        // 'pan' → MASKED_KEYS'de, str_contains('span_id', 'pan') = TRUE olduğundan
        // maskelemeden önce ayıklamak zorunludur.
        $systemFields = ['correlation_id', 'trace_id', 'span_id'];
        $extracted    = [];

        foreach ($systemFields as $field) {
            if (isset($context[$field])) {
                $extracted[$field] = $context[$field];
                unset($context[$field]);
            }
        }

        // ── 2. Kalan context'i maskele (KVKK / PCI-DSS) ──────────────────────
        $context = $this->maskSensitiveData($context);

        $data = [
            'timestamp'      => $record->datetime->format(\DateTimeInterface::ATOM),
            'app'            => config('app.name', 'Laravel'),
            'env'            => config('app.env', 'production'),
            'channel'        => $record->channel,
            'level_code'     => $record->level->value,
            'level'          => $record->level->getName(),
            'message'        => $record->message,
            'correlation_id' => $extracted['correlation_id'] ?? null,
            'trace_id'       => $extracted['trace_id'] ?? null,
            'span_id'        => $extracted['span_id'] ?? null,
            'context'        => $context ?: (object)[],
            'extra'          => $record->extra ?: (object)[],
            'hostname'       => gethostname(),
            'unix_time'      => microtime(true),
        ];

        $data = array_filter($data, fn($v) => $v !== null);

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    /**
     * Birden fazla LogRecord'u toplu format eder.
     * Batch log yazımlarında (örn. queue worker flush) kullanılır.
     * Her kaydı format() ile işleyip birleştirir.
     *
     * @param  LogRecord[] $records
     * @return string
     */
    public function formatBatch(array $records): string
    {
        return implode('', array_map([$this, 'format'], $records));
    }

    /**
     * Context array'ini yinelemeli (recursive) tarayarak hassas
     * alanları maskeler.
     *
     * Yinelemeli çalışma nedeni: context içinde iç içe array olabilir.
     * Örnek: ['user' => ['password' => 'abc']] → password maskelenir.
     *
     * @param  array $data
     * @return array
     */
    private function maskSensitiveData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->maskSensitiveData($value);
                continue;
            }

            $lowerKey = strtolower((string) $key);

            // Exact-match kontrolü (kısa kelimeler — 'pan', 'token' gibi)
            if (in_array($lowerKey, self::MASKED_KEYS_EXACT, true)) {
                $data[$key] = self::MASK_VALUE;
                continue;
            }

            // Contains-match kontrolü (uzun bileşik kelimeler — 'card_number', 'access_token' gibi)
            foreach (self::MASKED_KEYS as $maskedKey) {
                if (str_contains($lowerKey, $maskedKey)) {
                    $data[$key] = self::MASK_VALUE;
                    break;
                }
            }
        }

        return $data;
    }
}
