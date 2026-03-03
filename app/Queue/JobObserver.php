<?php

namespace App\Queue;

use App\Logging\AlertManager;
use App\Metrics\MetricsCollector;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopped;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Log;

/**
 * JobObserver — Queue Olay Gözlemcisi
 *
 * Laravel Queue sistemi lifecycle boyunca event'ler fırlatır.
 * Bu sınıf tüm önemli event'leri dinleyerek structured log yazar
 * ve MetricsCollector'a bildirim gönderir.
 *
 * Queue Job Lifecycle:
 * ──────────────────────────────────────────────────────────────────────
 *
 *   dispatch()         → [JobQueued]         → Kuyruğa eklendi
 *        │
 *   Worker::pop()      → [JobPopping]        → Worker almaya çalışıyor
 *        │              → [JobPopped]         → Worker aldı
 *        │
 *   Worker::process()  → [JobProcessing]     → İşlem başladı
 *        │
 *        ├── Başarılı  → [JobProcessed]      → Tamamlandı
 *        │
 *        ├── Exception → [JobExceptionOccurred] → Hata oluştu
 *        │     │
 *        │     ├── Retry var  → [JobReleasedAfterException] → Tekrar kuyruğa
 *        │     │
 *        │     └── Retry yok → [JobFailed]   → Kalıcı başarısızlık
 *        │
 *        └── Manually fail() → [JobFailed]   → Manuel başarısız
 *
 * ObservableJob trait'i ile fark:
 * ──────────────────────────────────────────────────────────────────────
 * ObservableJob:  Job'un kendi içinden çağrılır, iş mantığına özgü loglar
 * JobObserver:    Queue framework seviyesinde, job'un bilgisinden bağımsız
 *
 * İkisi birlikte kullanılınca:
 *   - JobProcessing → "Framework: job alındı"
 *   - job.started   → "Job: iş mantığı başladı"
 *   - job.completed → "Job: iş tamamlandı"
 *   - JobProcessed  → "Framework: job queue'dan silindi"
 *
 * Bu gözlemci job'larda ObservableJob kullanılmasa bile çalışır.
 * Fallback observability sağlar.
 *
 * AppServiceProvider::boot()'ta kayıt edilir:
 *   Queue::listen(fn($e) => app(JobObserver::class)->onQueued($e));
 *   // vb.
 */
class JobObserver
{
    /**
     * Job kuyruğa eklendiğinde.
     * Dispatch noktasını kayıt altına alır.
     */
    public function onQueued(JobQueued $event): void
    {
        Log::debug('queue.job_queued', [
            'type'       => 'event',
            'event_name' => 'queue.job_queued',
            'job_class'  => $this->resolveJobClass($event->job),
            'queue'      => $event->queue ?? 'default',
            'connection' => $event->connectionName,
        ]);
    }

    /**
     * Worker job'u almak üzereyken.
     * Queue polling döngüsünde her denemede tetiklenir.
     * Log yazmıyoruz — çok gürültülü olur.
     */
    public function onPopping(JobPopping $event): void
    {
        // Intentionally silent — polling loop gürültüsünü önler
        // Sadece metrics sayacı için kullanılabilir
    }

    /**
     * Worker job'u aldığında.
     */
    public function onPopped(JobPopped $event): void
    {
        if ($event->job === null) {
            return; // Boş queue — loglama
        }

        Log::debug('queue.job_popped', [
            'type'       => 'event',
            'event_name' => 'queue.job_popped',
            'job_id'     => $event->job->getJobId(),
            'job_class'  => $event->job->resolveName(),
            'queue'      => $event->job->getQueue(),
            'connection' => $event->connectionName,
        ]);
    }

    /**
     * Job işlenmeye başladığında.
     *
     * Job'da ObservableJob trait'i YOKSA bu event tüm context'i sağlar.
     * ObservableJob varsa bu event + job.started logları birbirini tamamlar.
     */
    public function onProcessing(JobProcessing $event): void
    {
        Log::info('queue.job_processing', [
            'type'        => 'event',
            'event_name'  => 'queue.job_processing',
            'job_id'      => $event->job->getJobId(),
            'job_class'   => $event->job->resolveName(),
            'queue'       => $event->job->getQueue(),
            'connection'  => $event->connectionName,
            'attempt'     => $event->job->attempts(),
            // Payload içinden correlation_id'yi çıkarmaya çalış
            // ObservableJob serialize ettiyse burada görünür
            'correlation_id' => $this->extractCorrelationId($event->job),
            'trace_id'       => $this->extractTraceId($event->job),
        ]);
    }

    /**
     * Job başarıyla tamamlandığında.
     *
     * NOT: ObservableJob::recordJobSuccess() handle() içinden çağrılırsa
     * o log daha önce yazılmış olur. Bu event Framework seviyesinde teyittir.
     */
    public function onProcessed(JobProcessed $event): void
    {
        Log::info('queue.job_processed', [
            'type'        => 'event',
            'event_name'  => 'queue.job_processed',
            'job_id'      => $event->job->getJobId(),
            'job_class'   => $event->job->resolveName(),
            'queue'       => $event->job->getQueue(),
            'connection'  => $event->connectionName,
        ]);
    }

    /**
     * Job exception'a neden olduğunda (retry öncesi).
     *
     * Bu event her exception'da tetiklenir.
     * Retry sayısı dolmadıysa job tekrar kuyruğa girer
     * (ardından onReleasedAfterException tetiklenir).
     * Retry sayısı dolduysa onFailed tetiklenir.
     */
    public function onExceptionOccurred(JobExceptionOccurred $event): void
    {
        $e = $event->exception;

        Log::warning('queue.job_exception', [
            'type'            => 'event',
            'event_name'      => 'queue.job_exception',
            'job_id'          => $event->job->getJobId(),
            'job_class'       => $event->job->resolveName(),
            'queue'           => $event->job->getQueue(),
            'connection'      => $event->connectionName,
            'attempt'         => $event->job->attempts(),
            'exception_class' => get_class($e),
            'exception_msg'   => $e->getMessage(),
            'file'            => $this->shortenPath($e->getFile()),
            'line'            => $e->getLine(),
            'correlation_id'  => $this->extractCorrelationId($event->job),
        ]);
    }

    /**
     * Exception sonrası job tekrar kuyruğa alındığında.
     * Kaç retry kaldığını takip eder.
     *
     * Not: JobReleasedAfterException event'i exception bilgisi taşımaz,
     * sadece job + backoff içerir. Önceki onExceptionOccurred() logu
     * hangi exception'ın release'e neden olduğunu gösterir.
     */
    public function onReleasedAfterException(JobReleasedAfterException $event): void
    {
        Log::warning('queue.job_released', [
            'type'           => 'event',
            'event_name'     => 'queue.job_released_after_exception',
            'job_id'         => $event->job->getJobId(),
            'job_class'      => $event->job->resolveName(),
            'queue'          => $event->job->getQueue(),
            'connection'     => $event->connectionName,
            'attempt'        => $event->job->attempts(),
            'backoff_seconds'=> $event->backoff,
            'correlation_id' => $this->extractCorrelationId($event->job),
        ]);
    }

    /**
     * Job kalıcı olarak başarısız olduğunda.
     *
     * CRITICAL seviyesi: failed job = kayıp iş = kullanıcı etkisi.
     * AlertManager ile Slack bildirimi gönderilir.
     *
     * failed_jobs tablosuna da yazılır (Laravel default davranışı).
     * Bu log o kaydın yapılandırılmış versiyonudur.
     */
    public function onFailed(JobFailed $event): void
    {
        $e = $event->exception;

        $context = array_filter([
            'type'            => 'event',
            'event_name'      => 'queue.job_failed',
            'job_id'          => $event->job->getJobId(),
            'job_class'       => $event->job->resolveName(),
            'queue'           => $event->job->getQueue(),
            'connection'      => $event->connectionName,
            'exception_class' => get_class($e),
            'exception_msg'   => $e->getMessage(),
            'file'            => $this->shortenPath($e->getFile()),
            'line'            => $e->getLine(),
            'stack_trace'     => collect($e->getTrace())->take(5)->toArray(),
            'correlation_id'  => $this->extractCorrelationId($event->job),
            'trace_id'        => $this->extractTraceId($event->job),
        ]);

        Log::critical('queue.job_failed', $context);

        // MetricsCollector: failed job metric
        MetricsCollector::queueJob(
            jobClass:   $event->job->resolveName(),
            queue:      $event->job->getQueue(),
            status:     'failed',
            durationMs: 0.0,
        );

        // AlertManager: CRITICAL failed job → Slack bildirimi
        AlertManager::notify(
            'critical',
            'Queue job permanently failed: ' . $event->job->resolveName(),
            $context,
        );
    }

    /**
     * Job payload'ından correlation_id çıkarmaya çalışır.
     * ObservableJob trait'i serialize ettiyse payload'da olur.
     */
    private function extractCorrelationId(\Illuminate\Contracts\Queue\Job $job): ?string
    {
        try {
            $payload = json_decode($job->getRawBody(), true);
            return $payload['data']['command'] ?? null
                ? (unserialize($payload['data']['command'])->correlationId ?? null)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Job payload'ından trace_id çıkarmaya çalışır.
     */
    private function extractTraceId(\Illuminate\Contracts\Queue\Job $job): ?string
    {
        try {
            $payload = json_decode($job->getRawBody(), true);
            return $payload['data']['command'] ?? null
                ? (unserialize($payload['data']['command'])->traceParent ?? null)
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Dosya yolundan base path'i kaldırır.
     */
    private function shortenPath(string $path): string
    {
        $base = base_path() . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    /**
     * Job nesnesinden sınıf adını çıkarır.
     * Farklı job türleri için normalize eder.
     */
    private function resolveJobClass(mixed $job): string
    {
        if (is_object($job)) {
            return get_class($job);
        }
        if (is_string($job)) {
            return $job;
        }
        return 'unknown';
    }
}
