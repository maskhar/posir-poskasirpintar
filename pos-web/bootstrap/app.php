<?php

use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureOnboardingComplete;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetCurrentStore;
use App\Http\Middleware\EnsurePublicRegistration;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // PHP-FPM is reachable only through nginx on the private Docker bridge.
        // Trust that direct peer and only its forwarded scheme so URL
        // generation (including Ziggy) stays HTTPS behind Cloudflare Tunnel.
        $middleware->trustProxies(
            at: ['REMOTE_ADDR'],
            headers: Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->alias([
            'store' => SetCurrentStore::class,
            'public_registration' => EnsurePublicRegistration::class,
            // Sengaja BUKAN alias 'role:superadmin' milik spatie: relasi roles()
            // paket itu selalu difilter team aktif, jadi superadmin (team null)
            // menghilang begitu SetCurrentStore menyetel team id.
            'superadmin' => EnsureSuperadmin::class,
            'active_user' => EnsureActiveUser::class,
            'onboarding_complete' => EnsureOnboardingComplete::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        $middleware->web(append: [
            EnsureActiveUser::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        $middleware->api(append: [EnsureActiveUser::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
