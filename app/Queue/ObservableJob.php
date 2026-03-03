<?php

namespace App\Queue;

use App\Metrics\MetricsCollector;
use App\Tracing\TraceManager;
use Illuminate\Support\Facades\Log;

/**
 * ObservableJob — Gözlemlenebilir Queue Job Trait
 *
 * Her queue job'unun correlation_id ve trace_id taşıması için
 * bu trait extend edilir. Job serialize → queue → deserialize döngüsü
 * boyunca observability bağlamı kaybolmaz.
 *
 * PROBLEM: Queue Job'ları HTTP request context'ini kaybeder
 * ──────────────────────────────────────────────────────────────────────
 * HTTP request: CorrelationId middleware → Log::withContext() → tüm loglar
 * Queue job:    Worker process → yeni PHP process → context YOK
 *
 * Örnek senaryo:
 *   1. User sipariş verir   → correlation_id: "abc-123"
 *   2. ProcessOrderJob dispatch edilir → ama correlation_id serialize edilmezse
 *   3. Worker job'u çalıştırır → context yok → log'da correlation_id yok
 *   4. "Sipariş işlemi nerede bozuldu?" sorusuna cevap veremezsin
 *
 * ObservableJob ile:
 *   1. Dispatch anında correlation_id + trace_id job'a serialize edilir
 *   2. Worker job'u deserialize eder → handle() çalışmadan önce
 *      Log::withContext() ile context restore edilir
 *   3. Tüm log satırları aynı correlation_id'yi taşır
 *   4. HTTP → Queue → DB → HTTP log zinciri tam izlenebilir
 *
 * Kullanım:
 * ──────────────────────────────────────────────────────────────────────
 *   class ProcessOrderJob implements ShouldQueue
 *   {
 *       use ObservableJob;
 *
 *       public function handle(): void
 *       {
 *           $this->initObservability();   // handle() başında mutlaka çağır
 *           // ...iş mantığı...
 *           $this->recordJobSuccess();    // başarıda
 *           // ya da:
 *           $this->recordJobFailure($e);  // hata durumunda
 *       }
 *
 *       public function failed(\Throwable $e): void
 *       {
 *           $this->recordJobFailure($e);
 *       }
 *   }
 *
 * Propagation Zinciri:
 * ──────────────────────────────────────────────────────────────────────
 *   HTTP Request (correlation_id: abc-123, trace_id: xyz-789)
 *     └── ProcessOrderJob::dispatch()
 *           └── serialize: {correlation_id: abc-123, trace_id: xyz-789}
 *                 └── Worker::handle()
 *                       └── initObservability() → Log::withContext(...)
 *                             └── SendConfirmationEmailJob::dispatch()
 *                                   └── (yeni job da aynı correlation_id'yi taşır)
 */
trait ObservableJob
{
    /**
     * HTTP request'ten veya mevcut context'ten devralınan correlation ID.
     * Job serialize edilirken doldurulur.
     */
    public string $correlationId = '';

    /**
     * W3C traceparent formatında trace ID.
     * Dağıtık izleme için HTTP → Queue zincirini birleştirir.
     */
    public string $traceParent = '';

    /**
     * Job dispatch anındaki zaman damgası (ISO 8601).
     * "Job ne zaman kuyruğa girdi?" sorusunu cevaplar.
     */
    public string $dispatchedAt = '';

    /**
     * Job işleme başlangıç zamanı (Unix float).
     * handle() → recordJobSuccess/Failure() arası süre hesaplamak için.
     * Serialize edilmez (transient).
     */
    protected ?float $jobStartedAt = null;

    /**
     * Job dispatch edilmeden önce context'i yakalar.
     *
     * Bu metod, Job constructor'ından veya dispatch() öncesinde çağrılır.
     * Laravel'in job serializasyonu bu property'leri otomatik taşır.
     *
     * BootsTraps context:
     *   - correlation_id: CorrelationId middleware'den (veya job zincirinden)
     *   - trace_id: TraceManager'dan (W3C traceparent)
     *   - dispatched_at: şu an
     */
    public function captureContext(): void
    {
        // correlation_id: container'dan al (CorrelationId middleware'i set etmiş)
        $this->correlationId = app()->bound('correlation_id')
            ? app('correlation_id')
            : '';

        // trace_id: TraceManager'dan al
        $traceManager = app(TraceManager::class);
        $ctx          = $traceManager->getContext();
        $this->traceParent = $ctx ? $ctx->toTraceParent() : '';

        $this->dispatchedAt = now()->toIso8601String();
    }

    /**
     * Worker tarafında job işlenmeden önce çağrılır.
     *
     * Serialized context'i Log::withContext() ile restore eder.
     * handle() metodunun EN BAŞINDA çağrılmalı.
     *
     * Restore edilen context:
     *   - correlation_id → HTTP'den gelen ya da job zincirinden
     *   - trace_id → W3C traceparent
     *   - job_id → Laravel job UUID
     *   - job_class → tam sınıf adı
     *   - job_queue → hangi queue
     *   - job_attempt → kaçıncı deneme
     *   - job_dispatched_at → ne zaman kuyruğa girdi
     */
    public function initObservability(): void
    {
        $this->jobStartedAt = microtime(true);

        $context = array_filter([
            'correlation_id'   => $this->correlationId ?: null,
            'trace_id'         => $this->traceParent ?: null,
            'job_id'           => $this->job?->getJobId() ?? null,
            'job_class'        => static::class,
            'job_queue'        => $this->job?->getQueue() ?? $this->queue ?? 'default',
            'job_attempt'      => $this->job?->attempts() ?? null,
            'job_dispatched_at'=> $this->dispatchedAt ?: null,
        ]);

        // Log::withContext → bu process'teki tüm sonraki Log::* çağrıları
        // bu context'i taşır
        Log::withContext($context);

        Log::info('job.started', array_merge($context, [
            'type'       => 'event',
            'event_name' => 'job.started',
        ]));
    }

    /**
     * Job başarıyla tamamlandığında çağrılır.
     * MetricsCollector'a bildirir + başarı logu yazar.
     *
     * @param  array $extra Ek context (order_id, user_id gibi iş verisi)
     */
    public function recordJobSuccess(array $extra = []): void
    {
        $durationMs = $this->elapsedMs();
        $queue      = $this->job?->getQueue() ?? $this->queue ?? 'default';

        MetricsCollector::queueJob(
            jobClass:   static::class,
            queue:      $queue,
            status:     'processed',
            durationMs: $durationMs,
        );

        Log::info('job.completed', array_merge([
            'type'        => 'event',
            'event_name'  => 'job.completed',
            'job_class'   => class_basename(static::class),
            'queue'       => $queue,
            'duration_ms' => round($durationMs, 2),
            'status'      => 'success',
        ], $extra));
    }

    /**
     * Job başarısız olduğunda çağrılır.
     * Genellikle failed() metodundan tetiklenir.
     *
     * @param  \Throwable $e    Hatanın nedeni
     * @param  array      $extra Ek context
     */
    public function recordJobFailure(\Throwable $e, array $extra = []): void
    {
        $durationMs = $this->elapsedMs();
        $queue      = $this->job?->getQueue() ?? $this->queue ?? 'default';

        MetricsCollector::queueJob(
            jobClass:   static::class,
            queue:      $queue,
            status:     'failed',
            durationMs: $durationMs,
        );

        Log::error('job.failed', array_merge([
            'type'            => 'event',
            'event_name'      => 'job.failed',
            'job_class'       => class_basename(static::class),
            'queue'           => $queue,
            'duration_ms'     => round($durationMs, 2),
            'status'          => 'failed',
            'exception_class' => get_class($e),
            'exception_msg'   => $e->getMessage(),
            'file'            => self::shortenExceptionPath($e->getFile()),
            'line'            => $e->getLine(),
            'attempt'         => $this->job?->attempts() ?? null,
            'max_tries'       => $this->tries ?? null,
        ], $extra));
    }

    /**
     * Job retry durumunda çağrılır.
     * İlk başarısızlık sonrası retry bekleniyorsa loglama için.
     */
    public function recordJobRetry(\Throwable $e, array $extra = []): void
    {
        $queue   = $this->job?->getQueue() ?? $this->queue ?? 'default';
        $attempt = $this->job?->attempts() ?? 1;
        $maxTries = $this->tries ?? 3;

        MetricsCollector::queueJob(
            jobClass:   static::class,
            queue:      $queue,
            status:     'retrying',
            durationMs: $this->elapsedMs(),
        );

        Log::warning('job.retrying', array_merge([
            'type'            => 'event',
            'event_name'      => 'job.retrying',
            'job_class'       => class_basename(static::class),
            'queue'           => $queue,
            'attempt'         => $attempt,
            'max_tries'       => $maxTries,
            'remaining_tries' => $maxTries - $attempt,
            'exception_class' => get_class($e),
            'exception_msg'   => $e->getMessage(),
        ], $extra));
    }

    /**
     * Job başlangıcından bu yana geçen süreyi döner (ms).
     */
    private function elapsedMs(): float
    {
        if ($this->jobStartedAt === null) {
            return 0.0;
        }
        return (microtime(true) - $this->jobStartedAt) * 1000;
    }

    /**
     * Exception dosya yolundan base path'i kaldırır.
     */
    private static function shortenExceptionPath(string $path): string
    {
        $base = base_path() . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
