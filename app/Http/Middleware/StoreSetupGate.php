<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Services\StorefrontService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Store setup gate (owner order 2026-12-07): a newly approved seller
 * sees an empty dashboard — every menu is locked — until they finish
 * the store setup wizard (build a hosted store, connect WordPress, or
 * make a connection key for their own website). Until setup is done,
 * only the setup/storefront/integration routes, billing (paying must
 * never deadlock), the account status page and the usual session
 * routes are reachable; everything else redirects to the setup page.
 *
 * Runs after SellerApprovalGate: unapproved sellers never reach this
 * check. Platform admins, users without a business, view-as sessions
 * and tenant (storefront) hosts always pass.
 */
class StoreSetupGate
{
    private const EXEMPT = [
        'account.status',
        'billing',
        'billing.claims.store',
        'billing.claims.submit',
        'billing.pay', // the Pay Now page of that same claim - paying must never deadlock
        'billing.pay.complete',
        'logout',
        'locale.switch',
        'verification.send',
        'registration.verify',
        'registration.verify.store',
        'registration.verify.resend',
        'sidebar.counts',
        'sidebar.counts.seen',
        'notifications.read',
        'notifications.readAll',
        'storefront.setup',
        // One-click Call Center connect from the setup page itself
        // (owner order 2026-12-08): a new seller whose pack includes
        // it can connect before the store exists.
        'callcenter.connect',
    ];

    /** Route-name prefixes that stay open while setup is unfinished. */
    private const EXEMPT_PREFIXES = ['storefront.', 'integrations.', 'totp.', 'push.'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $user->is_platform_admin || ! $user->business_id) {
            return $next($request);
        }
        // View-as-seller is the platform admin's own session.
        if ($request->session()->has(\App\Support\ShopContext::SESSION_BUSINESS)) {
            return $next($request);
        }
        $svc = app(StorefrontService::class);
        if (! $svc->isMainHost($request->getHost())) {
            return $next($request);
        }
        $name = (string) ($request->route()?->getName() ?? '');
        if (in_array($name, self::EXEMPT, true)) {
            return $next($request);
        }
        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return $next($request);
            }
        }
        // Only approved sellers are gated here; anyone else is the
        // approval gate's business (it runs before this one).
        $status = Business::where('id', $user->business_id)->value('status');
        if ($status !== null && $status !== '' && $status !== 'approved') {
            return $next($request);
        }
        if ($svc->storeSetupComplete((int) $user->business_id)) {
            return $next($request);
        }
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Please finish setting up your store first.'], 403);
        }

        return redirect()->route('storefront.setup');
    }
}
