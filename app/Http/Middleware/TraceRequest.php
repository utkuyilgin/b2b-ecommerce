<?php

namespace App\Http\Middleware;

use App\Tracing\TraceContext;
use App\Tracing\TraceManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * W3C Trace Context standardına göre distributed tracing başlatır.
 * traceparent header'ı parse eder veya yeni trace oluşturur.
 */
class TraceRequest
{
    public function __construct(
        private readonly TraceManager $traceManager,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $traceparent = $request->header('traceparent');

        if ($traceparent) {
            $context = TraceContext::fromTraceparent($traceparent);
        } else {
            $context = TraceContext::createNew();
        }

        $this->traceManager->setContext($context);

        Log::withContext([
            'trace_id' => $context->traceId,
            'span_id'  => $context->spanId,
        ]);

        $response = $next($request);

        // Downstream için traceparent header ekle
        $response->headers->set('traceparent', $context->toTraceparent());

        return $response;
    }
}
