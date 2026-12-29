<?php

namespace App\Http\Middleware;

use App\Models\PlatformViewLog;
use App\Support\ShopContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session hygiene for view-as-seller (ধাপ ৩). Sits in the web group
 * AFTER PermissionGate and BEFORE TokenGate.
 *
 * OWNER RULE (2026-12-10): the platform admin inside a shop has FULL
 * power - he tests as a seller himself, so a view session may write
 * exactly like the shop owner (save settings, configure couriers,
 * change PBX/call settings, place calls). The old read-only guard
 * that 403'd every non-GET request in view mode is retired; do not
 * re-add a write block here.
 *
 * What this middleware still does:
 *  - No view session: pass untouched.
 *  - A view started by a DIFFERENT admin (or a non-admin carrying the
 *    keys): clear the keys and carry on as himself.
 *  - Expired view (12 hours without activity): clear the keys,
 *    write the "expired" audit row, and end the request - GETs
 *    redirect to the sellers list with a flash, writes are refused
 *    403. An expired view resolves no shop scope (ShopContext stops
 *    resolving it), so a stale write could only land on business 0 -
 *    never let one through under a dead view.
 *  - Active view: the start time is refreshed on every request
 *    (sliding), so an admin working inside a shop is never cut off
 *    mid-task; the view ends when he exits or stops for 12 hours.
 *
 * The gate interplay is inherited: TokenGate, SellerApprovalGate and
 * CheckInGate all skip platform admins, so a zero-balance or pending
 * shop stays fully workable, exactly as the owner's testing needs.
 */
class ViewAsReadOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $request->hasSession()) {
            return $next($request);
        }

        $raw = ShopContext::rawSessionView($request);
        if ($raw === null) {
            return $next($request);
        }

        if (! $user->isPlatformAdmin()
            || (int) $request->session()->get(ShopContext::SESSION_ADMIN, 0) !== (int) $user->id) {
            // Not this user's view to carry (or not a platform admin
            // at all): drop the keys and carry on as himself.
            ShopContext::clear($request);

            return $next($request);
        }

        $expired = $raw['started_at'] <= 0
            || (now()->timestamp - $raw['started_at']) >= ShopContext::TTL;
        if ($expired) {
            PlatformViewLog::record((int) $user->id, $raw['business_id'], 'expired', $request, [
                'shop_name' => \App\Models\Business::whereKey($raw['business_id'])->value('name'),
            ]);
            ShopContext::clear($request);
            if (in_array($request->method(), ['GET', 'HEAD'], true)) {
                return redirect('/admin/sellers')
                    ->with('error', 'The shop view ended after 12 hours away.');
            }
            abort(403, 'The shop view ended after 12 hours away. Nothing was changed.');
        }

        // Never mutate session on background polling routes or during explicit exit:
        // with SESSION_DRIVER=database, writing SESSION_STARTED on a concurrent
        // /sidebar-counts poll can overwrite ViewAsController::exit()'s clear().
        $routeName = (string) ($request->route()?->getName() ?? '');
        if (! in_array($routeName, ['sidebar.counts', 'messages.inbox.poll', 'platform.viewAs.exit'], true)) {
            $nowTs = now()->timestamp;
            $request->session()->put(ShopContext::SESSION_STARTED, $nowTs);
            if (\Illuminate\Support\Facades\Cache::has(ShopContext::activeMirrorKey((int) $user->id))) {
                ShopContext::rememberActiveMirror(
                    $request,
                    (int) $user->id,
                    (int) $raw['business_id'],
                    $nowTs,
                    (float) $request->session()->get(ShopContext::SESSION_STARTED_PRECISE, (float) $nowTs)
                );
            }
        }

        return $next($request);
    }
}
