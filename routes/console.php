<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── Scheduler Tanımları ───────────────────────────────────────────────────────

// Log dosyası temizleme — 30 günden eski logları sil (her gün gece 02:00)
Schedule::command('log:retention-apply')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground()
    ->onSuccess(function () {
        Log::info('scheduler.log_retention', ['status' => 'completed']);
    })
    ->onFailure(function () {
        Log::error('scheduler.log_retention', ['status' => 'failed']);
    });

// Queue depth izleme — her 5 dakikada bir Prometheus'a yaz
Schedule::call(function () {
    try {
        $queues = ['high', 'default', 'low'];
        foreach ($queues as $queue) {
            $size = \Illuminate\Support\Facades\DB::table('jobs')
                ->where('queue', $queue)
                ->count();
            \App\Metrics\MetricsCollector::queueDepth($queue, $size);
        }
    } catch (\Throwable $e) {
        Log::warning('scheduler.queue_depth_error', ['error' => $e->getMessage()]);
    }
})->everyFiveMinutes()->name('queue:depth-metrics')->withoutOverlapping();

// Circuit breaker durumlarını periyodik log'a yaz — her saat başı
Schedule::call(function () {
    $services = ['payment-gateway', 'notification', 'shipping-api'];
    foreach ($services as $service) {
        $status = \App\Exceptions\CircuitBreaker::status($service);
        if ($status['state'] !== 'closed') {
            Log::warning('scheduler.circuit_breaker_check', $status);
        }
    }
})->hourly()->name('circuit-breaker:health-check');

