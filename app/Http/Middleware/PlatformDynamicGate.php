<?php

namespace App\Http\Middleware;

use App\Services\PlatformDynamicSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The two ENFORCED platform-dynamic settings (2026-12-19):
 *
 *  - branding.maintenance_mode: guests and sellers get a plain 503
 *    with the admin's maintenance message (the public landing, the
 *    dashboards and tenant storefronts alike). What always passes:
 *    a platform admin (so he can turn it off), the sign-in road itself
 *    (login, logout, password reset, TOTP, email verification - an
 *    admin who is signed out must still be able to get in), /up, and
 *    every machine endpoint under /api/* (WooCommerce / courier /
 *    Meta / SMS webhooks, the external order API and the PBX bridge),
 *    so maintenance never loses an order, a courier update or a call.
 *  - branding.registration_open = false: GET and POST /register are
 *    refused with 403 for everyone but a platform admin. Sellers who
 *    already registered keep finishing /register/verify - closing the
 *    door must not strand them.
 *
 * Reads go through PlatformDynamicSettings, which falls back to the
 * defaults (maintenance off, registration open) when the table is not
 * migrated yet or the database/cache errors - and this gate wraps that
 * in its own try/catch too, so a settings problem can never take the
 * site down.
 */
class PlatformDynamicGate
{
    /** Paths maintenance never blocks (besides /api/* and admins). */
    private const MAINTENANCE_BYPASS = [
        'up',
        'login',
        'admin/login',
        'logout',
        'forgot-password',
        'reset-password',
        'reset-password/*',
        'totp/*',
        'verify-email',
        'verify-email/*',
        'email/verification-notification',
        'confirm-password',
        'locale/*',
    ];

    public function __construct(private readonly PlatformDynamicSettings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $branding = $this->settings->section('branding');
        } catch (Throwable) {
            return $next($request);
        }

        if ((bool) $request->user()?->is_platform_admin) {
            return $next($request);
        }

        if (! empty($branding['maintenance_mode'])
            && ! $request->is('api/*')
            && ! $request->is(self::MAINTENANCE_BYPASS)) {
            return $this->refuse($request, 503, (string) ($branding['site_name'] ?? 'Scalenow Bd'),
                trim((string) ($branding['maintenance_message'] ?? ''))
                    ?: 'আমরা কিছুক্ষণের জন্য রক্ষণাবেক্ষণের কাজ করছি। অনুগ্রহ করে একটু পরে আবার চেষ্টা করুন।');
        }

        if (array_key_exists('registration_open', $branding)
            && ! $branding['registration_open']
            && $request->is('register')
            && in_array($request->method(), ['GET', 'HEAD', 'POST'], true)) {
            return $this->refuse($request, 403, (string) ($branding['site_name'] ?? 'Scalenow Bd'),
                'নতুন দোকান খোলা আপাতত বন্ধ আছে। অনুগ্রহ করে পরে আবার চেষ্টা করুন।');
        }

        return $next($request);
    }

    private function refuse(Request $request, int $status, string $siteName, string $message): Response
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], $status);
        }

        $name = e($siteName !== '' ? $siteName : 'Scalenow Bd');
        $text = e($message);
        $html = '<!DOCTYPE html><html lang="bn"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            ."<title>{$name}</title></head>"
            .'<body style="font-family:system-ui,sans-serif;margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#FCFBFD;color:#1C0823">'
            .'<main style="max-width:480px;padding:32px 24px;text-align:center">'
            ."<h1 style=\"font-size:22px;margin:0 0 12px\">{$name}</h1>"
            ."<p style=\"font-size:16px;line-height:1.7;margin:0\">{$text}</p>"
            .'</main></body></html>';

        return response($html, $status)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
