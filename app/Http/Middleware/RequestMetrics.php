<?php

namespace App\Http\Middleware;

use App\Metrics\MetricsCollector;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Her HTTP isteğini ölçer ve Prometheus metriği üretir.
 * Süre, status kodu, method ve route bilgisi loglanır.
 */
class RequestMetrics
{
    public function handle(Request $request, Closure $next): Response
    {
        $startTime = microtime(true);

        $response = $next($request);

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);
        $status     = $response->getStatusCode();
        $method     = $request->method();
        $path       = $request->route()?->uri() ?? $request->path();

        // Prometheus metriği
        MetricsCollector::httpRequest(
            method:     $method,
            path:       $path,
            statusCode: $status,
            durationMs: $durationMs,
        );

        // Yavaş istek uyarısı (500ms+)
        if ($durationMs > 500) {
            Log::warning('http.slow_request', [
                'method'      => $method,
                'path'        => $path,
                'status'      => $status,
                'duration_ms' => $durationMs,
            ]);
        }

        return $response;
    }
}
