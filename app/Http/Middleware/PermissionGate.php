<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Support\RouteRegistry;
use App\Support\ShopContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Permission gate (ধাপ ২): enforces the RouteRegistry from the slot
 * ModuleAccess used to occupy — after HandleInertiaRequests, before
 * CheckInGate / TokenGate / SellerApprovalGate. Those three keep
 * their own behaviours (check-in, zero-balance, approval) untouched;
 * this gate decides permissions only, by route name, with the tick
 * the registry declares (view / edit / delete / export).
 *
 * Default-deny: a named route with no registry declaration is denied
 * (the completeness gate in the check chain makes that state
 * impossible to ship). Denial is a real 403 with the existing Bengali
 * message (gap G-H), not the old bounce to the dashboard; JSON
 * callers get the same 403 as JSON via the exception renderer.
 *
 * Pending sellers: a shop whose status is not approved belongs to
 * SellerApprovalGate. The registry therefore steps aside for that
 * shop's owner — in practice the only user a pending shop has, since
 * staff creation is itself behind the approval gate — so their
 * landing stays the status page exactly as before. Staff of any
 * shop, approved or not, are always enforced here.
 */
class PermissionGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if ($user->business_id && ! $user->isPlatformAdmin()
            && RouteRegistry::isOwnerLevel($user)
            && ! self::businessApproved((int) $user->business_id)) {
            return $next($request);
        }

        $name = $request->route()?->getName();
        if ($name === null || $name === '') {
            // Unnamed routes are framework surface (health check,
            // storage, sanctum). The registry governs named routes,
            // and the completeness gate keeps the two sets in step.
            return $next($request);
        }

        $declaration = RouteRegistry::for($name);
        if ($declaration !== null
            && ($declaration['context'] ?? null) === 'shop'
            && $user->business_id
            && ! $user->isPlatformAdmin()
            && ! RouteRegistry::isOwnerLevel($user)
            && $user->staff_active === false) {
            // A deactivated staff member can still sign in (their
            // credentials are unchanged), but every shop page is shut.
            // Say why, in their language, instead of the bare denial:
            // their access was switched off by their shop.
            abort(403, __('Your access has been switched off by your shop. Please ask the shop owner to turn it back on.'));
        }
        if ($declaration === null || ! RouteRegistry::allows($user, $declaration)) {
            abort(403, __('You do not have permission to see this page.'));
        }

        // Owner rule 2026-12-20: the platform admin can do everything
        // and must NEVER meet a 403. He belongs to no shop, so outside
        // view-as a shop surface has no shop to act on and its
        // controller used to abort 403 (Storefront overview/pages/
        // settings/connect, shop settings writes, courier/channel
        // settings, billing claims, integrations, call actions,
        // cross-shop record guards, expired view-as writes...).
        // Surfaces that already work shop-less for the admin (admin
        // dashboard, platform Settings, Call Center all-shops views,
        // empty shop lists) pass through untouched; only a 403 is
        // converted - pages go to the admin list where he picks a
        // shop and enters it with full power, JSON callers get an
        // honest 409 (nothing was changed), never fake success.
        // Sellers and staff are completely unchanged.
        if (! $user->isPlatformAdmin()
            || ($declaration['context'] ?? null) !== 'shop'
            || ShopContext::id($request) > 0) {
            return $next($request);
        }

        try {
            $response = $next($request);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 403) {
                throw $e;
            }

            return self::chooseShop($request, $name, $declaration);
        }

        return $response->getStatusCode() === 403
            ? self::chooseShop($request, $name, $declaration)
            : $response;
    }

    /** Admin, no shop chosen: send him where he can pick one. */
    private static function chooseShop(Request $request, string $name, array $declaration): Response
    {
        $key = (string) ($declaration['key'] ?? '');
        $to = match (true) {
            str_starts_with($name, 'storefront.'), str_starts_with($name, 'integrations.') => '/admin/storefronts',
            $key === 'callcenter', str_starts_with($name, 'callcenter.') => '/admin/call-center',
            $key === 'billing', str_starts_with($name, 'billing.') => '/admin/claims',
            default => '/admin/sellers',
        };
        $message = __('Choose a shop first, then open it - inside a shop you can do everything. Nothing was changed.');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => false, 'message' => $message, 'redirect' => $to], 409);
        }

        return redirect($to)->with('error', $message);
    }

    /** Mirrors SellerApprovalGate: no status value counts as approved. */
    private static function businessApproved(int $businessId): bool
    {
        $status = Business::where('id', $businessId)->value('status');

        return $status === null || $status === '' || $status === 'approved';
    }
}
