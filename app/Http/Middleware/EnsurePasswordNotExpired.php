<?php

namespace App\Http\Middleware;

use App\Support\LoginGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Require a new password every N days" (Settings › System Settings).
 *
 * When a signed-in user's password is older than that, every API request
 * answers 403 { password_expired: true } except what is needed to change it:
 * sign-in, sign-out, /me, the public system status, the admin account page
 * and the employee profile page.
 */
class EnsurePasswordNotExpired
{
    private const ALLOWED = [
        'api/login',
        'api/logout',
        'api/me',
        'api/system-status',
        'api/admin/account',
        'api/admin/account/*',
        'api/employee/profile',
        'api/employee/profile/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is(...self::ALLOWED)) {
            return $next($request);
        }

        $user = $request->user('sanctum');

        if ($user && LoginGuard::passwordExpired($user)) {
            return response()->json([
                'success' => false,
                'password_expired' => true,
                'message' => 'Your password has expired. Change it to continue.',
            ], 403);
        }

        return $next($request);
    }
}
