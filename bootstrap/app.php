<?php

use App\Http\Middleware\AddChatSecurityHeaders;
use App\Http\Middleware\AdminAuthenticate;
use App\Http\Middleware\AuthenticateTenantApiKey;
use App\Http\Middleware\MergeChatCorsOrigins;
use App\Http\Middleware\PortalAuthenticate;
use App\Http\Middleware\RedirectIfAdminAuthenticated;
use App\Http\Middleware\RedirectIfPortalAuthenticated;
use App\Http\Middleware\RestrictDevelopmentRoutes;
use App\Http\Middleware\ValidateTenantOrigin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            require __DIR__.'/../routes/admin.php';
            require __DIR__.'/../routes/portal.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->prepend(MergeChatCorsOrigins::class);

        $middleware->alias([
            'tenant.origin' => ValidateTenantOrigin::class,
            'tenant.api-key' => AuthenticateTenantApiKey::class,
            'chat.security' => AddChatSecurityHeaders::class,
            'dev.only' => RestrictDevelopmentRoutes::class,
            'admin' => AdminAuthenticate::class,
            'admin.guest' => RedirectIfAdminAuthenticated::class,
            'portal' => PortalAuthenticate::class,
            'portal.guest' => RedirectIfPortalAuthenticated::class,
        ]);

        $middleware->appendToGroup('api', [
            'tenant.origin',
            'chat.security',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
