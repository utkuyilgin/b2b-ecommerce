<?php

namespace App\Tracing;

/**
 * TraceManager
 *
 * Distributed trace yaşam döngüsünü yöneten servis sınıfı.
 * AppServiceProvider üzerinden Service Container'a singleton
 * olarak bağlanır: app(TraceManager::class)
 *
 * Sorumlulukları:
 * - Aktif TraceContext'i saklamak
 * - Yeni span başlatmak
 * - Downstream servislere propagation için header üretmek
 * - APM entegrasyonu için hook noktaları sağlamak
 */
class TraceManager
{
    /**
     * Aktif trace context.
     * Null: henüz bir trace başlatılmamış (middleware henüz çalışmadı).
     */
    private ?TraceContext $context = null;

    // ── Context Yönetimi ──────────────────────────────────────────────────────

    /**
     * Aktif trace context'i set eder.
     * Middleware tarafından request başında çağrılır.
     */
    public function setContext(TraceContext $context): void
    {
        $this->context = $context;
    }

    /**
     * Aktif trace context'i döner.
     * Null ise henüz trace başlatılmamış demektir.
     */
    public function getContext(): ?TraceContext
    {
        return $this->context;
    }

    /**
     * Aktif trace var mı?
     */
    public function hasContext(): bool
    {
        return $this->context !== null;
    }

    // ── Span Yönetimi ─────────────────────────────────────────────────────────

    /**
     * Mevcut trace içinde yeni bir child span başlatır.
     *
     * KULLANIM SENARYOSU:
     * Bir HTTP request içinde birden fazla "adım" izlemek istiyorsunuz:
     *   - Database sorgusu span'ı
     *   - External API çağrısı span'ı
     *   - Cache işlemi span'ı
     *
     * Her span yeni bir span_id alır, ama trace_id aynı kalır.
     * Bu sayede Jaeger/Zipkin'de "waterfall" görünümü oluşur:
     *   Trace T-001
     *     ├── Span S-001 (ana request)     0ms → 150ms
     *     ├── Span S-002 (DB query)        10ms → 45ms
     *     └── Span S-003 (Stripe API)      50ms → 140ms
     *
     * @return TraceContext  Yeni span_id ile oluşturulmuş child context
     */
    public function startSpan(): TraceContext
    {
        if (!$this->hasContext()) {
            // Trace henüz başlatılmamışsa yeni bir tane oluştur
            return TraceContext::createNew();
        }

        // Yeni span: aynı trace_id, yeni span_id, mevcut span parent olur
        return new TraceContext(
            traceId:      $this->context->traceId,
            spanId:       bin2hex(random_bytes(8)),   // Yeni span kimliği
            parentSpanId: $this->context->spanId,     // Mevcut span parent oldu
            sampled:      $this->context->sampled,
            isRemote:     false,
        );
    }

    // ── Propagation ───────────────────────────────────────────────────────────

    /**
     * Downstream HTTP çağrıları için propagation header'larını üretir.
     *
     * Kullanım — Guzzle/Http ile başka bir servise çağrı yaparken:
     *
     *   $headers = app(TraceManager::class)->getPropagationHeaders();
     *   $response = Http::withHeaders($headers)->post('https://payment-service/pay', $data);
     *
     * Bu sayede payment-service'in middleware'i traceparent header'ını okur
     * ve aynı trace_id'yi kullanarak trace'i devam ettirir.
     *
     * @return array  HTTP header key-value çiftleri
     */
    public function getPropagationHeaders(): array
    {
        if (!$this->hasContext()) {
            return [];
        }

        return [
            // W3C TraceContext standardı — birincil
            'traceparent' => $this->context->toTraceparent(),

            // B3 formatı — Zipkin/Jaeger geriye dönük uyumluluk
            'X-B3-TraceId'      => $this->context->traceId,
            'X-B3-SpanId'       => $this->context->spanId,
            'X-B3-ParentSpanId' => $this->context->parentSpanId ?: null,
            'X-B3-Sampled'      => $this->context->sampled ? '1' : '0',
        ];
    }

    /**
     * Mevcut trace'in trace_id'sini döner.
     * Kısa erişim helper'ı.
     */
    public function traceId(): ?string
    {
        return $this->context?->traceId;
    }

    /**
     * Mevcut trace'in span_id'sini döner.
     */
    public function spanId(): ?string
    {
        return $this->context?->spanId;
    }
}
