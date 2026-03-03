<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Her HTTP request'e bir Correlation ID atar.
 * Upstream'den geliyorsa korur, yoksa yeni UUID üretir.
 * Tüm log satırlarına ve response header'a eklenir.
 */
class CorrelationId
{
    public const HEADER = 'X-Correlation-ID';

    public function handle(Request $request, Closure $next): Response
    {
        // Upstream'den gelen ID'yi al veya yeni üret
        $correlationId = $request->header(self::HEADER)
            ?? (string) Str::uuid();

        // Service container'a bağla → app('correlation_id') ile erişilir
        app()->instance('correlation_id', $correlationId);

        // Tüm sonraki log satırlarına otomatik ekle
        \Illuminate\Support\Facades\Log::withContext([
            'correlation_id' => $correlationId,
        ]);

        // İşlemi gerçekleştir
        $response = $next($request);

        // Response header'a ekle
        $response->headers->set(self::HEADER, $correlationId);

        return $response;
    }
}
