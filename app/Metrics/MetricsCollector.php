<?php

namespace App\Metrics;

use App\Logging\LogPolicy;
use Illuminate\Support\Facades\Log;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\APC;
use Prometheus\Storage\InMemory;

/**
 * MetricsCollector — Dual-mode Prometheus + Log-based Metrics
 *
 * Architecture:
 * ┌──────────────────────────────────────────────────────────┐
 * │  Laravel App  →  MetricsCollector                        │
 * │                    ├── Prometheus counters/histograms     │
 * │                    │     └── stored in APCu (shared mem)  │
 * │                    └── structured JSON logs               │
 * │                          └── shipped to ELK via Filebeat  │
 * │                                                           │
 * │  Prometheus  →  scrapes GET /metrics  (every 15s)        │
 * │  Grafana     →  reads from Prometheus + Elasticsearch     │
 * └──────────────────────────────────────────────────────────┘
 *
 * RED Method (per service):
 *   Rate     → laravel_http_requests_total (counter)
 *   Errors   → label: status_group="5xx"
 *   Duration → laravel_http_request_duration_ms (histogram → p50/p95/p99)
 *
 * USE Method (infrastructure):
 *   Queue depth    → laravel_queue_depth (gauge)
 *   Circuit state  → laravel_circuit_breaker_state (gauge)
 */
class MetricsCollector
{
    private static ?CollectorRegistry $registry = null;

    // ──────────────────────────────────────────────────────────────────────────
    // Registry Bootstrap
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Get (or lazily create) the shared CollectorRegistry.
     * Uses APCu when available (shared between FPM workers, survives between
     * requests), falls back to InMemory for CLI / test environments.
     */
    public static function registry(): CollectorRegistry
    {
        if (self::$registry === null) {
            $useApcu = \function_exists('apcu_enabled')
                && \apcu_enabled()
                && (PHP_SAPI !== 'cli' || (bool) ini_get('apc.enable_cli'));

            self::$registry = $useApcu
                ? new CollectorRegistry(new APC())
                : new CollectorRegistry(new InMemory());
        }

        return self::$registry;
    }

    /**
     * Render all collected metrics in Prometheus exposition format.
     * Called by MetricsController for the /metrics endpoint.
     */
    public static function render(): string
    {
        $renderer = new RenderTextFormat();

        return $renderer->render(self::registry()->getMetricFamilySamples());
    }

    // ──────────────────────────────────────────────────────────────────────────
    // HTTP Metrics (RED Method)
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a completed HTTP request.
     * Dual writes: Prometheus counter+histogram AND structured JSON log.
     *
     * @param string $method      HTTP verb: GET, POST...
     * @param string $path        Normalised route path (no dynamic IDs)
     * @param int    $statusCode  HTTP status: 200, 422, 500...
     * @param float  $durationMs  Total request time in milliseconds
     * @param array  $extra       Additional log context (user_id, order_id...)
     */
    public static function httpRequest(
        string $method,
        string $path,
        int $statusCode,
        float $durationMs,
        array $extra = [],
    ): void {
        $statusGroup = match (true) {
            $statusCode >= 500 => '5xx',
            $statusCode >= 400 => '4xx',
            $statusCode >= 300 => '3xx',
            default            => '2xx',
        };

        $labelNames = ['method', 'route', 'status_code', 'status_group'];
        $labels     = [$method, $path, (string) $statusCode, $statusGroup];

        // ── Counter: total requests ────────────────────────────────────────
        try {
            self::registry()
                ->getOrRegisterCounter(
                    'laravel',
                    'http_requests_total',
                    'Total HTTP requests',
                    $labelNames,
                )
                ->inc($labels);
        } catch (\Throwable) {
        }

        // ── Histogram: request duration (ms buckets optimised for web) ─────
        try {
            self::registry()
                ->getOrRegisterHistogram(
                    'laravel',
                    'http_request_duration_ms',
                    'HTTP request duration in milliseconds',
                    $labelNames,
                    [10, 50, 100, 250, 500, 1000, 2500, 5000, 10000],
                )
                ->observe($durationMs, $labels);
        } catch (\Throwable) {
        }

        // ── Structured JSON log (→ ELK) ────────────────────────────────────
        $level         = LogPolicy::levelForHttpStatus($statusCode) ?? 'info';
        $durationLevel = LogPolicy::levelForQueryDuration($durationMs);
        if ($durationLevel !== null) {
            $level = self::maxLevel($level, $durationLevel);
        }

        Log::log($level, 'http.request', array_merge([
            'type'         => 'metric',
            'metric_name'  => 'http.request',
            'method'       => $method,
            'path'         => $path,
            'status_code'  => $statusCode,
            'status_group' => $statusGroup,
            'duration_ms'  => round($durationMs, 2),
            'is_slow'      => $durationMs >= 1000,
            'is_very_slow' => $durationMs >= 3000,
        ], $extra));
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Database Metrics
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a completed database query.
     * Always writes to Prometheus histogram; only writes log if slow.
     */
    public static function dbQuery(
        string $query,
        array $bindings,
        float $durationMs,
        string $connection = 'default',
    ): void {
        $queryType = strtoupper(
            substr(ltrim($query), 0, strpos(ltrim($query) . ' ', ' ')),
        );

        // ── Histogram: all queries ─────────────────────────────────────────
        try {
            self::registry()
                ->getOrRegisterHistogram(
                    'laravel',
                    'db_query_duration_ms',
                    'Database query duration in milliseconds',
                    ['connection', 'query_type'],
                    [1, 5, 10, 25, 50, 100, 250, 500, 1000, 5000],
                )
                ->observe($durationMs, [$connection, $queryType]);
        } catch (\Throwable) {
        }

        // ── Counter: slow queries > 100ms ──────────────────────────────────
        if ($durationMs >= 100) {
            try {
                self::registry()
                    ->getOrRegisterCounter(
                        'laravel',
                        'db_slow_queries_total',
                        'Slow database queries (>100ms)',
                        ['connection', 'query_type'],
                    )
                    ->inc([$connection, $queryType]);
            } catch (\Throwable) {
            }
        }

        // ── Log: only for queries that exceed slow threshold ───────────────
        $level = LogPolicy::levelForQueryDuration($durationMs);
        if ($level === null) {
            return;
        }

        Log::log($level, 'db.query', [
            'type'          => 'metric',
            'metric_name'   => 'db.query',
            'query_type'    => $queryType,
            'duration_ms'   => round($durationMs, 2),
            'connection'    => $connection,
            'query_preview' => substr($query, 0, 200),
            'binding_count' => count($bindings),
            'is_slow'       => $durationMs >= 500,
            'is_very_slow'  => $durationMs >= 2000,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Cache Metrics
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a cache hit or miss.
     */
    public static function cacheAccess(string $key, bool $hit, string $store = 'default'): void
    {
        $metricName = $hit ? 'cache_hits_total' : 'cache_misses_total';
        $help       = $hit ? 'Total cache hits' : 'Total cache misses';

        try {
            self::registry()
                ->getOrRegisterCounter('laravel', $metricName, $help, ['store'])
                ->inc([$store]);
        } catch (\Throwable) {
        }

        Log::debug('cache.access', [
            'type'        => 'metric',
            'metric_name' => 'cache.access',
            'cache_key'   => $key,
            'cache_hit'   => $hit,
            'cache_store' => $store,
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Queue Metrics
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a queue job lifecycle event.
     *
     * @param string $status  'processed' | 'failed' | 'retrying'
     */
    public static function queueJob(
        string $jobClass,
        string $queue,
        string $status,
        float $durationMs,
    ): void {
        $shortName = class_basename($jobClass);

        try {
            self::registry()
                ->getOrRegisterCounter(
                    'laravel',
                    'queue_jobs_total',
                    'Total queue jobs by status',
                    ['job', 'queue', 'status'],
                )
                ->inc([$shortName, $queue, $status]);
        } catch (\Throwable) {
        }

        try {
            self::registry()
                ->getOrRegisterHistogram(
                    'laravel',
                    'queue_job_duration_ms',
                    'Queue job processing duration in milliseconds',
                    ['job', 'queue'],
                    [100, 500, 1000, 2500, 5000, 10000, 30000, 60000],
                )
                ->observe($durationMs, [$shortName, $queue]);
        } catch (\Throwable) {
        }

        $level = match ($status) {
            'failed'   => 'error',
            'retrying' => 'warning',
            default    => $durationMs > 5000 ? 'warning' : 'info',
        };

        Log::log($level, 'queue.job', [
            'type'        => 'metric',
            'metric_name' => 'queue.job',
            'job_class'   => $shortName,
            'queue'       => $queue,
            'status'      => $status,
            'duration_ms' => round($durationMs, 2),
        ]);
    }

    /**
     * Set the current queue depth gauge.
     * Call from a scheduled Artisan command (every minute).
     */
    public static function queueDepth(string $queue, int $size): void
    {
        try {
            self::registry()
                ->getOrRegisterGauge(
                    'laravel',
                    'queue_depth',
                    'Jobs currently waiting in queue',
                    ['queue'],
                )
                ->set($size, [$queue]);
        } catch (\Throwable) {
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Circuit Breaker Metrics
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a circuit breaker state transition.
     *
     * @param string $state 'closed' | 'open' | 'half_open'
     */
    public static function circuitBreakerState(string $service, string $state): void
    {
        // Encode state as integer for Grafana thresholds
        // 0=closed (healthy), 1=open (failing), 2=half_open (probing)
        $stateValue = match ($state) {
            'closed'    => 0,
            'open'      => 1,
            'half_open' => 2,
            default     => -1,
        };

        try {
            self::registry()
                ->getOrRegisterGauge(
                    'laravel',
                    'circuit_breaker_state',
                    'Circuit breaker state: 0=closed, 1=open, 2=half_open',
                    ['service'],
                )
                ->set($stateValue, [$service]);
        } catch (\Throwable) {
        }

        $level = match ($state) {
            'open'      => 'error',
            'half_open' => 'warning',
            default     => 'info',
        };

        Log::log($level, 'circuit_breaker.state_change', [
            'type'    => 'metric',
            'service' => $service,
            'state'   => $state,
        ]);
    }

    /**
     * Record the outcome of a call guarded by a circuit breaker.
     *
     * @param string $outcome 'success' | 'failure' | 'rejected'
     */
    public static function circuitBreakerCall(string $service, string $outcome): void
    {
        try {
            self::registry()
                ->getOrRegisterCounter(
                    'laravel',
                    'circuit_breaker_calls_total',
                    'Circuit breaker calls by outcome',
                    ['service', 'outcome'],
                )
                ->inc([$service, $outcome]);
        } catch (\Throwable) {
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Exception Metrics
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Record a reported exception.
     */
    public static function exception(string $exceptionClass, string $context = 'unknown'): void
    {
        try {
            self::registry()
                ->getOrRegisterCounter(
                    'laravel',
                    'exceptions_total',
                    'Total exceptions by class and context',
                    ['class', 'context'],
                )
                ->inc([class_basename($exceptionClass), $context]);
        } catch (\Throwable) {
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Anlık metrik özeti döner — SimulationController ve /status endpoint için.
     * APCu aktifse gerçek sayaçları okur, değilse Redis-tabanlı basit istatistik.
     */
    public static function snapshot(): array
    {
        try {
            $samples = self::registry()->getMetricFamilySamples();

            $snap = [
                'http_requests_total'   => 0,
                'http_errors_total'     => 0,
                'db_slow_queries_total' => 0,
                'queue_jobs_total'      => 0,
                'exceptions_total'      => 0,
                'circuit_breakers'      => [],
                'generated_at'          => now()->toIso8601String(),
            ];

            foreach ($samples as $family) {
                $name = $family->getName();

                foreach ($family->getSamples() as $sample) {
                    $labels = array_combine($family->getLabelNames(), $sample->getLabelValues());

                    match ($name) {
                        'laravel_http_requests_total' => $snap['http_requests_total'] += $sample->getValue(),
                        'laravel_http_requests_total' => null, // duplicate guard
                        default => null,
                    };

                    if ($name === 'laravel_http_requests_total') {
                        if (($labels['status_group'] ?? '') === '5xx' || ($labels['status_group'] ?? '') === '4xx') {
                            $snap['http_errors_total'] += $sample->getValue();
                        }
                    }

                    if ($name === 'laravel_db_slow_queries_total') {
                        $snap['db_slow_queries_total'] += $sample->getValue();
                    }

                    if ($name === 'laravel_queue_jobs_total') {
                        $snap['queue_jobs_total'] += $sample->getValue();
                    }

                    if ($name === 'laravel_exceptions_total') {
                        $snap['exceptions_total'] += $sample->getValue();
                    }

                    if ($name === 'laravel_circuit_breaker_state') {
                        $service = $labels['service'] ?? 'unknown';
                        $snap['circuit_breakers'][$service] = $labels['state'] ?? 'unknown';
                    }
                }
            }

            return $snap;
        } catch (\Throwable) {
            return [
                'http_requests_total'   => 0,
                'http_errors_total'     => 0,
                'db_slow_queries_total' => 0,
                'queue_jobs_total'      => 0,
                'exceptions_total'      => 0,
                'circuit_breakers'      => [],
                'generated_at'          => now()->toIso8601String(),
                'note'                  => 'APCu unavailable — in-memory only',
            ];
        }
    }

    private static function maxLevel(string $a, string $b): string
    {
        $codes = [
            'debug'     => 100,
            'info'      => 200,
            'notice'    => 250,
            'warning'   => 300,
            'error'     => 400,
            'critical'  => 500,
            'alert'     => 550,
            'emergency' => 600,
        ];

        return ($codes[$a] ?? 0) >= ($codes[$b] ?? 0) ? $a : $b;
    }
}
