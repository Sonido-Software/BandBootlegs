<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Cloudflare;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Real visitor IPs (and https) from behind Cloudflare; see App\Support\Cloudflare.
        $middleware->trustProxies(
            at: Cloudflare::PROXY_RANGES,
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Local track uploads PUT raw file bodies and are protected by a
        // signed URL instead of a CSRF token.
        $middleware->validateCsrfTokens(except: [
            'tracks/upload',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The API never redirects, whatever Accept header it's sent.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
