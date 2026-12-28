<?php

use App\Http\Middleware\EnsureCompanyAuthenticated;
use App\Http\Middleware\EnsureCompanyDeviceProvisioned;
use App\Http\Middleware\EnsureDeviceProvisioned;
use App\Http\Middleware\EnsurePosAuthenticated;
use App\Http\Middleware\EnsureSpvSessionActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UploadedFileRealPathFallback;
use App\Services\DiscordErrorReporter;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = env('TRUSTED_PROXIES');

        $middleware->trustProxies(at: match (true) {
            $trustedProxies === null => ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            trim((string) $trustedProxies) === '' => [],
            trim((string) $trustedProxies) === '*' => '*',
            default => array_values(array_filter(array_map('trim', explode(',', (string) $trustedProxies)))),
        });

        $middleware->web(
            append: [HandleInertiaRequests::class],
            prepend: [UploadedFileRealPathFallback::class],
        );

        $middleware->alias([
            'pos.auth' => EnsurePosAuthenticated::class,
            'spv.active' => EnsureSpvSessionActive::class,
            'device.provisioned' => EnsureDeviceProvisioned::class,
            'company.auth' => EnsureCompanyAuthenticated::class,
            'company.device.provisioned' => EnsureCompanyDeviceProvisioned::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->report(function (Throwable $e): void {
            app(DiscordErrorReporter::class)->report($e);
        });
    })->create();
