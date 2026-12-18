<?php

use App\Http\Middleware\EnforceSessionTimeout;
use App\Http\Middleware\EnsureActiveStaff;
use App\Http\Middleware\LogAccess;
use App\Http\Middleware\PortalSession;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SecurityHeaders;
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
        // Every web request, including Livewire updates.
        $middleware->web(append: [
            SecurityHeaders::class,
            EnsureActiveStaff::class,
            EnforceSessionTimeout::class,
        ]);

        $middleware->alias([
            'access' => LogAccess::class,
            'admin.2fa' => RequireAdminTwoFactor::class,
            'password.change' => RequirePasswordChange::class,
            'portal' => PortalSession::class,
        ]);

        // Signed-in staff pages: sign-in, verified email, admin 2FA, own password set.
        $middleware->group('staff', [
            'auth',
            'verified',
            RequireAdminTwoFactor::class,
            RequirePasswordChange::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
