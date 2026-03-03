<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Simülasyon panelini sadece local/staging ortamda açar.
 * Production'da 403 döner.
 */
class SimulationOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('app.simulation_enabled', false)) {
            abort(403, 'Simulation panel is disabled in this environment.');
        }

        return $next($request);
    }
}
