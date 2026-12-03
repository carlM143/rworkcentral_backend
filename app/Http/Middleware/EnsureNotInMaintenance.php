<?php

namespace App\Http\Middleware;

use App\Support\LoginGuard;
use App\Support\SystemSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureNotInMaintenance
{
    public function handle(Request $request, Closure $next): Response
    {
        $maintenance = SystemSettings::maintenance();

        if (! $maintenance['enabled']) {
            return $next($request);
        }

        $path = $request->path();

        if (str_contains($path, 'system-status') || str_contains($path, 'login') || str_contains($path, 'logout')) {
            return $next($request);
        }

        if (LoginGuard::isAdministrator($request->user('sanctum'))) {
            return $next($request);
        }

        return response()->json([
            'success' => false,
            'maintenance' => true,
            'message' => $maintenance['message'],
        ], 503);
    }
}
