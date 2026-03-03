<?php

namespace App\Traits;

use App\Exceptions\ExceptionContext;
use App\Logging\AlertManager;
use App\Logging\LogPolicy;
use App\Metrics\MetricsCollector;
use Illuminate\Support\Facades\Log;

/**
 * Servis sınıfları için observability standardını sağlar.
 * Log + Metric yazımını tek yerden yönetir.
 */
trait HasObservability
{
    protected function logOperationStart(string $operation, array $context = []): void
    {
        Log::info("{$operation}.started", array_merge($context, [
            'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
        ]));
    }

    protected function logOperationSuccess(string $operation, array $context = []): void
    {
        Log::info("{$operation}.completed", $context);
    }

    protected function logOperationFailure(string $operation, \Throwable $e, array $context = []): void
    {
        $level = LogPolicy::levelForException($e);
        $ctx   = ExceptionContext::build($e, request(), $level);

        Log::log($level, "{$operation}.failed", array_merge($ctx, $context));
        AlertManager::notify($level, "{$operation} failed: {$e->getMessage()}", $ctx);
        MetricsCollector::exception(get_class($e), $operation);
    }

    protected function measureOperation(string $name, callable $fn): mixed
    {
        $start = microtime(true);
        try {
            $result = $fn();
            $this->logOperationSuccess($name, [
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
            ]);
            return $result;
        } catch (\Throwable $e) {
            $this->logOperationFailure($name, $e, [
                'duration_ms' => round((microtime(true) - $start) * 1000, 2),
            ]);
            throw $e;
        }
    }
}
