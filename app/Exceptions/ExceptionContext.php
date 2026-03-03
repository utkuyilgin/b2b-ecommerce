<?php

namespace App\Exceptions;

use Illuminate\Http\Request;

/**
 * ExceptionContext — Exception'lardan Zengin Context Çıkarma
 *
 * bootstrap/app.php'deki report() callback tek bir yerde olur
 * ama çok farklı exception tiplerinden farklı bilgiler çıkarmak
 * gerekir. Bu sınıf o ayrımı temiz bir şekilde yapar.
 *
 * Neden önemli?
 * ─────────────────────────────────────────────────────────────
 * Varsayılan exception log:
 *   {"message": "No query results for model [User].", "file": "...", "line": 42}
 *
 * ExceptionContext ile:
 *   {
 *     "message": "No query results for model [User].",
 *     "exception_id": "exc_a1b2c3",       ← Benzersiz ID (her exception için)
 *     "model": "App\\Models\\User",        ← Hangi model?
 *     "http_status": 404,                  ← HTTP karşılığı
 *     "user_id": 42,                       ← Kim yaşadı?
 *     "url": "/users/99",                  ← Hangi URL'de?
 *     "fingerprint": "a1b2c3d4",           ← Aynı hata mı? (gruplama için)
 *     "breadcrumbs": [...]                 ← Bu exception'a giden yol
 *   }
 *
 * Fingerprint nedir?
 * Aynı hatanın farklı zamanlarda tekrar ettiğini anlamak için
 * exception sınıfı + mesaj + dosya + satırdan üretilen hash.
 * "Bu hata dün 3 kez, bugün 47 kez geldi" analizini mümkün kılar.
 *
 * Exception ID nedir?
 * Her exception instance'ına benzersiz ID verir.
 * Sentry gibi araçlarda "issue tracking" için.
 * User'a gösterilebilir: "Hata kodunuz: exc_a1b2c3 — destek ekibine bildirin"
 */
class ExceptionContext
{
    /**
     * Exception + Request'ten tam context array'i üretir.
     *
     * @param  \Throwable    $e
     * @param  Request|null  $request  null ise (console, queue) request alanları atlanır
     * @param  string        $level    PSR-3 log level
     * @return array
     */
    public static function build(\Throwable $e, ?Request $request = null, string $level = 'error'): array
    {
        $context = [
            // ── Temel Exception Bilgisi ──────────────────────────────────────
            'exception_id'    => self::generateId(),
            'exception_class' => get_class($e),
            'file'            => self::shortenPath($e->getFile()),
            'line'            => $e->getLine(),

            // ── Parmak İzi (Gruplama) ────────────────────────────────────────
            // Aynı hata mı? Farklı user'larda aynı fingerprint → tek issue
            'fingerprint'     => self::fingerprint($e),

            // ── HTTP Bağlamı ─────────────────────────────────────────────────
            'http_status'     => self::httpStatus($e),
        ];

        // Stack trace sadece ERROR ve üzeri — INFO/WARNING'de gürültü olur
        if (in_array($level, ['error', 'critical', 'alert', 'emergency'])) {
            $context['stack_trace'] = self::formatTrace($e);
        }

        // Exception'a özgü ek alanlar (model adı, validation errors vb.)
        $context = array_merge($context, self::typeSpecificContext($e));

        // Request bağlamı — HTTP istek sırasında oluşan exception için
        if ($request !== null) {
            $context = array_merge($context, self::requestContext($request));
        }

        // İç içe exception (previous) — zincir baştan takip edilebilir
        if ($e->getPrevious() !== null) {
            $context['caused_by'] = [
                'class'   => get_class($e->getPrevious()),
                'message' => $e->getPrevious()->getMessage(),
                'file'    => self::shortenPath($e->getPrevious()->getFile()),
                'line'    => $e->getPrevious()->getLine(),
            ];
        }

        return array_filter($context, fn($v) => $v !== null && $v !== []);
    }

    /**
     * Exception tipine özel ek alanlar.
     *
     * Her exception sınıfından farklı bilgiler çıkarılır.
     * Yeni exception tipleri eklendikçe buraya case eklenir.
     */
    private static function typeSpecificContext(\Throwable $e): array
    {
        return match (true) {

            // ValidationException — hangi alanlar hatalı?
            $e instanceof \Illuminate\Validation\ValidationException => [
                'validation_errors' => $e->errors(),
                'failed_fields'     => array_keys($e->errors()),
            ],

            // ModelNotFoundException — hangi model, hangi ID?
            $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException => [
                'model' => $e->getModel(),
                'ids'   => $e->getIds(),
            ],

            // QueryException — bozuk SQL sorgusu
            $e instanceof \Illuminate\Database\QueryException => [
                'sql_error_code' => $e->getCode(),
                // Tam SQL'i loglamak güvenli değil (parametre sızıntısı)
                // Sadece başını al
                'query_preview'  => substr($e->getSql(), 0, 150),
            ],

            // HTTP exception — 403, 404, 429 vb.
            $e instanceof \Symfony\Component\HttpKernel\Exception\HttpException => [
                'http_status_code'    => $e->getStatusCode(),
                'http_status_headers' => $e->getHeaders(),
            ],

            // AuthorizationException — kim, neye erişmeye çalıştı?
            $e instanceof \Illuminate\Auth\Access\AuthorizationException => [
                'ability' => method_exists($e, 'response') ? $e->response()?->message() : null,
            ],

            // Guzzle bağlantı hatası — hangi host, hangi port?
            $e instanceof \GuzzleHttp\Exception\ConnectException => [
                'request_url' => (string) $e->getRequest()->getUri(),
            ],

            default => [],
        };
    }

    /**
     * Request'ten güvenli context çıkarır.
     * Şifre ve token içeren alanları dahil etmez.
     */
    private static function requestContext(Request $request): array
    {
        return [
            'url'        => $request->fullUrl(),
            'method'     => $request->method(),
            'user_id'    => $request->user()?->id,
            'user_agent' => $request->userAgent(),
            'ip'         => $request->ip(),
            // Input: hassas alanları filtrele
            'input'      => $request->except([
                'password', 'password_confirmation',
                'token', 'api_key', 'secret',
                'card_number', 'cvv',
            ]),
        ];
    }

    /**
     * Exception için HTTP status kodu tahmin eder.
     * Kibana'da http_status bazlı filtreleme için.
     */
    private static function httpStatus(\Throwable $e): ?int
    {
        if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return $e->getStatusCode();
        }

        return match (true) {
            $e instanceof \Illuminate\Validation\ValidationException        => 422,
            $e instanceof \Illuminate\Auth\AuthenticationException          => 401,
            $e instanceof \Illuminate\Auth\Access\AuthorizationException    => 403,
            $e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException,
            $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException => 404,
            $e instanceof \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException => 429,
            $e instanceof \Illuminate\Database\QueryException              => 500,
            default                                                         => null,
        };
    }

    /**
     * Benzersiz exception ID üretir.
     * Kullanıcıya gösterilebilecek kısa format: "exc_a1b2c3d4"
     */
    private static function generateId(): string
    {
        return 'exc_' . substr(bin2hex(random_bytes(6)), 0, 10);
    }

    /**
     * Exception'ın parmak izini üretir.
     * Aynı kod satırındaki aynı tip exception → aynı fingerprint.
     * Farklı kullanıcılarda aynı bug'ı gruplamak için kullanılır.
     */
    private static function fingerprint(\Throwable $e): string
    {
        return substr(md5(
            get_class($e) . $e->getFile() . $e->getLine()
        ), 0, 8);
    }

    /**
     * Stack trace'i compact formata dönüştürür.
     * İlk 8 frame yeterli — sonrası genellikle framework gürültüsü.
     * Sadece app/ dizinindeki dosyaları öne alır.
     */
    private static function formatTrace(\Throwable $e): array
    {
        return collect($e->getTrace())
            ->take(10)
            ->map(fn($frame) => array_filter([
                'file'     => isset($frame['file']) ? self::shortenPath($frame['file']) : null,
                'line'     => $frame['line'] ?? null,
                'function' => ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? ''),
            ]))
            ->toArray();
    }

    /**
     * Mutlak dosya yolundan uygulama kök dizinini kaldırır.
     * /Applications/MAMP/htdocs/seniorlevel/app/Models/User.php
     *   → app/Models/User.php
     * Log dosyaları daha okunabilir olur.
     */
    private static function shortenPath(string $path): string
    {
        $base = base_path() . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $base)
            ? substr($path, strlen($base))
            : $path;
    }
}
