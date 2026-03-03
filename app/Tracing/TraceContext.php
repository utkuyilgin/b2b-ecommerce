<?php

namespace App\Tracing;

/**
 * TraceContext — W3C TraceContext Value Object
 *
 * Bir distributed trace'in kimlik bilgilerini taşıyan immutable değer nesnesi.
 * Immutable olması kritik: bir kez oluşturuldu mu değişmez,
 * thread-safety sorunları yaratmaz, test edilmesi kolaydır.
 *
 * W3C TraceContext Standardı: https://www.w3.org/TR/trace-context/
 *
 * traceparent header formatı:
 *   {version}-{trace-id}-{parent-id}-{trace-flags}
 *   00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01
 *
 * version    : 2 hex karakter, şu an her zaman "00"
 * trace-id   : 32 hex karakter (128-bit) — tüm servisler aynı değeri taşır
 * parent-id  : 16 hex karakter (64-bit) — bu servisin span'ı (her serviste farklı)
 * trace-flags: 2 hex karakter — "01" sampled (kaydediliyor), "00" not-sampled
 */
readonly class TraceContext
{
    /**
     * @param string $traceId    128-bit, 32 hex karakter — tüm zincirde aynı
     * @param string $spanId     64-bit,  16 hex karakter — bu servise özgü
     * @param string $parentSpanId Upstream servisin span_id'si (root ise boş)
     * @param bool   $sampled    Bu trace kaydedilsin mi? (Rate limiting için)
     * @param bool   $isRemote   Bu context upstream'den mi geldi?
     */
    public function __construct(
        public readonly string $traceId,
        public readonly string $spanId,
        public readonly string $parentSpanId = '',
        public readonly bool   $sampled      = true,
        public readonly bool   $isRemote     = false,
    ) {}

    // ── Factory Methods ───────────────────────────────────────────────────────

    /**
     * Sıfırdan yeni bir trace başlatır.
     * Uygulama bu isteği ilk alan servis olduğunda kullanılır.
     *
     * cryptographic random bytes kullanıyoruz:
     * - random_bytes(16) → 128-bit = trace_id için
     * - random_bytes(8)  → 64-bit  = span_id için
     * bin2hex() → binary veriyi hex string'e çevirir
     */
    public static function createNew(): self
    {
        return new self(
            traceId:  bin2hex(random_bytes(16)),  // 32 hex karakter
            spanId:   bin2hex(random_bytes(8)),   // 16 hex karakter
            sampled:  true,
            isRemote: false,
        );
    }

    /**
     * W3C `traceparent` header'ından TraceContext oluşturur.
     *
     * Upstream bir servis (API Gateway, başka bir microservice)
     * bu header'ı gönderdiğinde mevcut trace'i devam ettiririz.
     *
     * Önemli: upstream'in span_id'si bizim parentSpanId'miz olur.
     * Biz yeni bir span_id üretiriz — bu bizim "adımımız".
     * trace_id ise değişmez — tüm zincirde aynı kalır.
     *
     * @param  string $traceparent  "00-{trace_id}-{parent_span_id}-{flags}"
     * @return self|null            Parse başarısızsa null (invalid header)
     */
    public static function fromTraceparent(string $traceparent): ?self
    {
        // Format validasyonu: 4 bölüm, tire ile ayrılmış
        $parts = explode('-', $traceparent);

        if (count($parts) !== 4) {
            return null;
        }

        [$version, $traceId, $parentSpanId, $flags] = $parts;

        // Version kontrolü: şu an sadece "00" destekleniyor
        // Gelecekte yeni version gelirse burada handle edilir
        if ($version !== '00') {
            return null;
        }

        // trace_id: tam 32 hex karakter olmalı
        if (strlen($traceId) !== 32 || !ctype_xdigit($traceId)) {
            return null;
        }

        // parent_span_id: tam 16 hex karakter olmalı
        if (strlen($parentSpanId) !== 16 || !ctype_xdigit($parentSpanId)) {
            return null;
        }

        // flags: "01" = sampled (izleniyor), "00" = not sampled
        $sampled = $flags === '01';

        return new self(
            traceId:      $traceId,
            spanId:       bin2hex(random_bytes(8)),  // Bu servis için YENİ span
            parentSpanId: $parentSpanId,              // Upstream'in span'ı bizim parent'ımız
            sampled:      $sampled,
            isRemote:     true,                       // Dışarıdan geldi işareti
        );
    }

    // ── Serialization Methods ─────────────────────────────────────────────────

    /**
     * W3C traceparent header değerini üretir.
     * Bu değeri downstream servislere HTTP header olarak göndereceğiz.
     * Böylece trace zinciri kırılmadan devam eder.
     *
     * Örnek: "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"
     */
    public function toTraceparent(): string
    {
        $flags = $this->sampled ? '01' : '00';
        return sprintf('00-%s-%s-%s', $this->traceId, $this->spanId, $flags);
    }

    /**
     * Log context'e eklenecek array formatına dönüştürür.
     * Log::withContext($trace->toLogContext()) şeklinde kullanılır.
     */
    public function toLogContext(): array
    {
        $context = [
            'trace_id' => $this->traceId,
            'span_id'  => $this->spanId,
        ];

        // parentSpanId sadece remote (upstream'den gelen) trace'lerde anlamlıdır
        if ($this->parentSpanId !== '') {
            $context['parent_span_id'] = $this->parentSpanId;
        }

        return $context;
    }

    /**
     * Debug ve test amaçlı string temsili.
     */
    public function __toString(): string
    {
        return $this->toTraceparent();
    }
}
