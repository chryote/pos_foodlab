<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'pos.auth' => \App\Http\Middleware\EnsurePosAuthenticated::class,
            'spv.active' => \App\Http\Middleware\EnsureSpvSessionActive::class,
            'device.provisioned' => \App\Http\Middleware\EnsureDeviceProvisioned::class,
            'company.auth' => \App\Http\Middleware\EnsureCompanyAuthenticated::class,
            'company.device.provisioned' => \App\Http\Middleware\EnsureCompanyDeviceProvisioned::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
