<?php

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\CorrelationId;
use App\Http\Middleware\RequestMetrics;
use App\Http\Middleware\SimulationOnly;
use App\Http\Middleware\TraceRequest;
use App\Exceptions\ExceptionContext;
use App\Logging\LogPolicy;
use App\Logging\AlertManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web:      __DIR__.'/../routes/web.php',
        api:      __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health:   '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // ── Global middleware (her request'te çalışır) ─────────────────────
        $middleware->append(CorrelationId::class);
        $middleware->append(TraceRequest::class);
        $middleware->append(RequestMetrics::class);

        // ── Route alias'ları ───────────────────────────────────────────────
        $middleware->alias([
            'role'            => CheckRole::class,
            'simulation.only' => SimulationOnly::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (\Throwable $e) {
            $request = request();
            $level   = LogPolicy::levelForException($e);
            $ctx     = ExceptionContext::build($e, $request, $level);

            Log::log($level, 'exception.unhandled', $ctx);
            AlertManager::notify($level, $e->getMessage(), $ctx);
        });

        // Validation hataları 422 döner, alert üretmez
        $exceptions->renderable(function (
            \Illuminate\Validation\ValidationException $e,
            Request $request
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code'    => 'VALIDATION_ERROR',
                        'message' => 'Doğrulama hatası.',
                        'details' => $e->errors(),
                    ],
                    'meta' => [
                        'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                        'timestamp'      => now()->toIso8601String(),
                    ],
                ], 422);
            }
        });

        // Model not found → 404
        $exceptions->renderable(function (
            \Illuminate\Database\Eloquent\ModelNotFoundException $e,
            Request $request
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'code'    => 'NOT_FOUND',
                        'message' => 'Kayıt bulunamadı.',
                    ],
                    'meta' => ['correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a'],
                ], 404);
            }
        });

        // Auth hatası → 401
        $exceptions->renderable(function (
            \Illuminate\Auth\AuthenticationException $e,
            Request $request
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Kimlik doğrulaması gerekli.'],
                    'meta'  => ['correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a'],
                ], 401);
            }
        });

        // Route/resource not found → 404
        $exceptions->renderable(function (
            \Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e,
            Request $request
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => ['code' => 'NOT_FOUND', 'message' => 'Kayıt veya rota bulunamadı.'],
                    'meta'  => ['correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a'],
                ], 404);
            }
        });

        // Yetki hatası (abort 403) → proper JSON
        $exceptions->renderable(function (
            \Symfony\Component\HttpKernel\Exception\HttpException $e,
            Request $request
        ) {
            if ($request->expectsJson()) {
                $code = match ($e->getStatusCode()) {
                    403 => 'FORBIDDEN',
                    401 => 'UNAUTHENTICATED',
                    405 => 'METHOD_NOT_ALLOWED',
                    429 => 'TOO_MANY_REQUESTS',
                    default => 'HTTP_ERROR',
                };
                return response()->json([
                    'error' => ['code' => $code, 'message' => $e->getMessage() ?: 'HTTP hatası.'],
                    'meta'  => ['correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a'],
                ], $e->getStatusCode());
            }
        });
    })->create();
