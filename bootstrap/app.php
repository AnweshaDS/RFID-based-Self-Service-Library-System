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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'kiosk.timeout' => \App\Http\Middleware\KioskSessionTimeout::class,
            'kiosk.device' => \App\Http\Middleware\RestrictToKioskDevice::class,
            'kiosk.token' => \App\Http\Middleware\VerifyKioskToken::class,
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            'permission' => \App\Http\Middleware\EnsureUserHasPermission::class,
        ]);

        // Koha calls these OAuth routes directly, so they cannot carry a CSRF token.
        // Do not remove them: the SSO login with Koha depends on them.
        $middleware->validateCsrfTokens(except: [
            'oauth/token',
            'oauth/introspect',
            'oauth/revoke',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();