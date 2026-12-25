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
        // Session password-hash validation: a password change (which
        // calls Auth::logoutOtherDevices) ends every other session on
        // its next request, while the session that changed it stays in.
        $middleware->authenticateSessions();
        $middleware->validateCsrfTokens(except: ['api/external/*', 'api/webhooks/*', 'api/pbx/*', 'api/meta/*']);
        // sf_err carries a plain-language shop error message that the
        // storefront layout reads from document.cookie — it must not
        // be encrypted (it holds no sensitive data).
        $middleware->encryptCookies(except: ['sf_err']);
        $middleware->web(append: [
            \App\Http\Middleware\ForceHttps::class,
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\ResolveStorefrontHost::class,
            \App\Http\Middleware\SetLocale::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            // Platform maintenance / registration switch: before the
            // permission gate so a seller in maintenance sees the
            // maintenance message, not a permission refusal. Admins,
            // the sign-in road, /up and /api/* always pass (see class).
            \App\Http\Middleware\PlatformDynamicGate::class,
            \App\Http\Middleware\PermissionGate::class,
            \App\Http\Middleware\ViewAsReadOnly::class,
            \App\Http\Middleware\CheckInGate::class,
            \App\Http\Middleware\TokenGate::class,
            \App\Http\Middleware\SellerApprovalGate::class,
            \App\Http\Middleware\StoreSetupGate::class,
            // Note: AddLinkHeadersForPreloadedAssets is intentionally omitted.
            // Pages with many Vite/Lucide ES chunks emit an 8KB+ single Link
            // response header that exceeds LiteSpeed/cPanel's 8KB header limit
            // and triggers a raw web-server HTTP 500. @vite() already renders
            // preload/stylesheet tags directly in HTML <head>.
        ]);

        $middleware->alias([
            'totp' => \App\Http\Middleware\EnsureTotpVerified::class,
            'api.key' => \App\Http\Middleware\AuthenticateApiKey::class,
            'pbx.secret' => \App\Http\Middleware\VerifyPbxSecret::class,
            'callcenter.gate' => \App\Http\Middleware\CallCenterSetupGate::class,
        ]);

        // M18: tenant host resolution must run after the session starts
        // but before Authenticate can bounce shop visitors to the login
        // page — pin it into the priority list ahead of Authenticate.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\ResolveStorefrontHost::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
