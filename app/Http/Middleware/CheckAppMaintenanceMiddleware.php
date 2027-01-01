<?php

namespace App\Http\Middleware;

use App\Models\AppMaintenanceSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckAppMaintenanceMiddleware
{
    /**
     * Block mobile /api/* endpoints with HTTP 503 when App Maintenance Mode is ON,
     * while keeping GET /api/app-maintenance and /api/admin/* accessible.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return $next($request);
        }

        // Exceptions: always allow GET /api/app-maintenance and /api/admin/* routes
        if (
            ($request->isMethod('GET') && $request->is('api/app-maintenance')) ||
            $request->is('api/admin/*') ||
            $request->is('api/admin')
        ) {
            return $next($request);
        }

        // Allow Web Admin Panel client requests so Admin login/panel remains usable during mobile maintenance
        if ($request->header('X-Admin-Panel') === '1') {
            return $next($request);
        }

        if (AppMaintenanceSetting::currentStatus()) {
            return response()->json([
                'status' => false,
                'maintenance' => true,
                'message' => 'App is currently under maintenance.',
            ], 503);
        }

        return $next($request);
    }
}
