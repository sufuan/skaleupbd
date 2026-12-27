<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        $branding = app(\App\Services\PlatformDynamicSettings::class)->section('branding');

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'maintenance' => (bool) ($branding['maintenance_mode'] ?? false),
            'registrationOpen' => (bool) ($branding['registration_open'] ?? true),
            'branding' => [
                'site_name' => (string) ($branding['site_name'] ?? 'Scalenow Bd'),
                'tagline' => (string) ($branding['tagline'] ?? ''),
                'logo_url' => (string) ($branding['logo_url'] ?? '') ?: '/images/scalenow-logo.png',
                'favicon_url' => (string) ($branding['favicon_url'] ?? ''),
            ],
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $remember = $request->boolean('remember');
        if ($remember) {
            // Keep remembered logins valid for 30 days across browser restarts (Note 10).
            Auth::guard('web')->setRememberDuration(60 * 24 * 30);
        }

        $request->authenticate();

        // Device Approvals: record the device this login came from.
        // While the shop requires approval, a pending or rejected
        // device is signed straight back out with the reason on the
        // login form (platform admins and the owner's first device
        // are auto-approved inside the service). A freshly issued
        // device cookie rides on either response, or the retry
        // would look like yet another new device.
        $device = app(\App\Services\DeviceApprovalService::class)
            ->recordLogin($request, $request->user());

        if ($device['blocked']) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $response = redirect()->back()
                ->withErrors(['email' => $device['message']])
                ->onlyInput('email');
        } else {
            $request->session()->regenerate();
            if ($remember && $request->user()) {
                // Re-authenticate into the regenerated session with remember=true so the
                // persistent remember_web_* recaller cookie is guaranteed on the response.
                Auth::guard('web')->setRememberDuration(60 * 24 * 30);
                Auth::guard('web')->login($request->user(), true);
            }
            $response = redirect()->intended(route('dashboard', absolute: false));
        }

        if ($device['cookie']) {
            $response->withCookie($device['cookie']);
        }

        return $response;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
