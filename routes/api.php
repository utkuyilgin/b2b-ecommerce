<?php

use App\Http\Controllers\Api\V1\AuditController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\DealerController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\Simulation\SimulationController;
use App\Metrics\MetricsCollector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ── Metrics endpoint (Prometheus scrape) ────────────────────────────────────
Route::get('/metrics', function (Request $request) {
    $token = config('app.metrics_token');
    if ($token && $request->bearerToken() !== $token) {
        abort(401);
    }
    return response(MetricsCollector::render(), 200)
        ->header('Content-Type', 'text/plain; version=0.0.4');
});

// ── API v1 ────────────────────────────────────────────────────────────────────
Route::prefix('v1')->name('v1.')->group(function () {

    // Public
    Route::post('auth/login',  [AuthController::class, 'login']);
    Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    // Authenticated
    Route::middleware('auth:sanctum')->group(function () {

        Route::get('auth/me', [AuthController::class, 'me']);

        // Catalog — read: all authenticated, write: admin only
        Route::get('products',          [ProductController::class, 'index']);
        Route::get('products/{product}', [ProductController::class, 'show']);
        Route::post('products',             [ProductController::class, 'store'])->middleware('role:admin,super_admin');
        Route::put('products/{product}',    [ProductController::class, 'update'])->middleware('role:admin,super_admin');
        Route::patch('products/{product}',  [ProductController::class, 'update'])->middleware('role:admin,super_admin');
        Route::delete('products/{product}', [ProductController::class, 'destroy'])->middleware('role:admin,super_admin');
        Route::apiResource('categories', CategoryController::class);

        // Orders
        Route::get('orders',               [OrderController::class, 'index']);
        Route::get('orders/{id}',          [OrderController::class, 'show']);
        Route::post('orders',              [OrderController::class, 'store'])->middleware('role:dealer');
        Route::patch('orders/{id}/status', [OrderController::class, 'updateStatus'])->middleware('role:admin,super_admin');
        Route::post('orders/{id}/cancel',  [OrderController::class, 'cancel']);
        // S2.5 — Audit trail
        Route::get('orders/{id}/audit-trail', [AuditController::class, 'orderAuditTrail'])->middleware('role:admin,super_admin');

        // Payments
        Route::post('orders/{id}/pay', [PaymentController::class, 'process']);

        // Dealer
        Route::middleware('role:dealer')->group(function () {
            Route::get('dealer/dashboard', [DealerController::class, 'dashboard']);
            Route::get('dealer/credit',    [DealerController::class, 'credit']);
            // S2.6 — Dealer activity
            Route::get('dealer/activity',  [AuditController::class, 'dealerActivity']);
        });

        // Inventory
        Route::middleware('role:warehouse,admin,super_admin')->group(function () {
            Route::get('inventory',              [InventoryController::class, 'index']);
            Route::patch('inventory/{id}/stock', [InventoryController::class, 'updateStock']);
        });

        // Reports + Admin analytics
        Route::middleware('role:admin,super_admin')->group(function () {
            Route::get('reports/sales',           [ReportController::class, 'sales']);
            Route::get('reports/dealers',         [ReportController::class, 'dealers']);
            // S2.7 — Order analytics (ES aggregation)
            Route::get('admin/analytics/orders',  [AuditController::class, 'orderAnalytics']);
            // S2.8 — Error logs (ES)
            Route::get('admin/logs/errors',       [AuditController::class, 'errorLogs']);
        });

        // Simülasyon Paneli — sadece local/staging
        Route::middleware('simulation.only')->prefix('simulation')->name('simulation.')->group(function () {
            Route::get('/',                          [SimulationController::class, 'index']);
            Route::post('trigger/{scenario}',        [SimulationController::class, 'trigger']);
            Route::post('inject-error/{type}',       [SimulationController::class, 'injectError']);
            Route::get('correlation/{id}/trace',     [SimulationController::class, 'traceCorrelation']);
            Route::post('circuit-breaker/{action}',  [SimulationController::class, 'circuitBreaker']);
            Route::get('metrics/snapshot',           [SimulationController::class, 'metricsSnapshot']);
        });
    });
});
