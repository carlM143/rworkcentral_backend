<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'privilege' => \App\Http\Middleware\EnsurePrivilege::class,
        ]);

        // Settings › System Settings: maintenance mode and password expiry
        $middleware->api(append: [
            // Response time and query count on every API call (finds slow pages)
            \App\Http\Middleware\LogSlowRequests::class,
            \App\Http\Middleware\EnsureNotInMaintenance::class,
            \App\Http\Middleware\EnsurePasswordNotExpired::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
