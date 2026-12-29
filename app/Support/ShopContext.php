<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Http\Request;

/**
 * The one shop-scope resolver (ধাপ ৩, prep-map Option A).
 *
 * Tenant code never asks "whose business is this page about" from the
 * signed-in user directly any more: it asks here. Normally the answer
 * is the user's own business. When a platform admin is inside a shop
 * through view-as-seller, the answer is the VIEWED shop - while the
 * admin's identity (auth.user) never changes. Since the owner rule of
 * 2026-12-10 the admin works in that scope with FULL power (writes
 * included, exactly like the shop owner); this class only resolves
 * scope, the ViewAsReadOnly middleware only guards session hygiene
 * and expiry.
 *
 * View state lives in the session (never in URLs): the business id,
 * the admin who entered, and the last-activity time. The view lasts
 * 12 hours from the admin's LAST activity in the shop (sliding - the
 * ViewAsReadOnly middleware refreshes the start time on every
 * request while he works, and enforces expiry after 12 idle hours:
 * clears the keys, writes the audit row). The old 30-minute absolute
 * limit slammed the settings door mid-work ("These settings belong
 * to a shop") while the owner was testing a seller's shop - removed
 * on his order of 2026-12-10: an admin inside a shop stays inside
 * until he exits or stops working for 12 hours.
 *
 * Billing and Staff & Roles DO use this resolver since 2026-12-19
 * (they 403'd / blanked for the platform admin in view-as); identity
 * still comes from the signed-in user, so audit rows name the real
 * actor. Pure identity surfaces (profile, password, TOTP) do not.
 */
class ShopContext
{
    public const SESSION_BUSINESS = 'view_as.business_id';

    public const SESSION_STARTED = 'view_as.started_at';

    public const SESSION_STARTED_PRECISE = 'view_as.started_at_precise';

    public const SESSION_ADMIN = 'view_as.admin_id';

    public static function exitTombstoneKey(int $adminId): string
    {
        return "view_as:exited:{$adminId}";
    }

    public static function activeMirrorKey(int $adminId): string
    {
        return "view_as:active:{$adminId}";
    }

    public static function rememberActiveMirror(Request $request, int $adminId, int $businessId, int $startedAt, float $startedPrecise): void
    {
        try {
            \Illuminate\Support\Facades\Cache::put(
                self::activeMirrorKey($adminId),
                [
                    'business_id' => $businessId,
                    'admin_id' => $adminId,
                    'started_at' => $startedAt,
                    'started_at_precise' => $startedPrecise,
                ],
                self::TTL
            );
        } catch (\Throwable) {
        }
    }

    public static function forgetActiveMirror(Request $request, int $adminId): void
    {
        try {
            \Illuminate\Support\Facades\Cache::forget(self::activeMirrorKey($adminId));
        } catch (\Throwable) {
        }
    }

    public static function markExited(int $adminId): void
    {
        try {
            \Illuminate\Support\Facades\Cache::put(self::exitTombstoneKey($adminId), microtime(true), 120);
        } catch (\Throwable) {
        }
    }

    public static function clearExitTombstone(int $adminId): void
    {
        try {
            \Illuminate\Support\Facades\Cache::forget(self::exitTombstoneKey($adminId));
        } catch (\Throwable) {
        }
    }

    /** The platform admin's OWN shop (owner rule 2026-12-20). */
    public const ADMIN_SHOP = 'scalenow-admin';

    /** Idle view lifetime in seconds (12 hours, sliding, owner rule 2026-12-10). */
    public const TTL = 43200;

    /**
     * Zero-code production lockdown switch tied directly to the purple
     * Simulation Toolbar (`SIMULATION_MODE` in `.env`).
     *
     * - When `SIMULATION_MODE=true` (local / simulation / testing): dev
     *   cross-panel access (purple toolbar account switcher + View-as-Seller)
     *   is available for development & QA. Sellers can STILL never access
     *   admin URLs.
     * - The instant `SIMULATION_MODE=false` (or `APP_ENV=production`):
     *   strict 403 isolation activates automatically with zero code edits —
     *   Admin and Seller cannot enter each other's accounts or routes.
     */
    public static function crossPanelAllowed(): bool
    {
        return (bool) config('simulation.enabled')
            && app()->environment(['local', 'simulation', 'testing']);
    }

    /**
     * The active view-as state for this request, or null: the signed-in
     * user is a platform admin, cross-panel mode is allowed, the session
     * carries a view he started, it has not expired, and the shop still exists.
     *
     * @return array{business_id: int, started_at: int, expires_at: int, seconds_left: int}|null
     */
    public static function viewState(Request $request): ?array
    {
        if ($request->attributes->has('shop_context.view')) {
            return $request->attributes->get('shop_context.view');
        }

        $state = null;
        $user = $request->user();
        if ($user && $user->isPlatformAdmin() && $request->hasSession()) {
            $session = $request->session();
            $businessId = (int) $session->get(self::SESSION_BUSINESS, 0);
            $adminId = (int) $session->get(self::SESSION_ADMIN, 0);
            $startedAt = (int) $session->get(self::SESSION_STARTED, 0);
            $startedPrecise = (float) $session->get(self::SESSION_STARTED_PRECISE, (float) $startedAt);
            $now = now()->timestamp;

            // Recover from DB-session race where a concurrent background poll
            // (/sidebar-counts) overwrote the session row right after View-as enter
            // (e.g. navigating from Dashboard to /orders/pos): restore from the
            // admin's active view mirror unless an explicit exit happened.
            if ($businessId <= 0) {
                try {
                    $mirror = \Illuminate\Support\Facades\Cache::get(self::activeMirrorKey((int) $user->id));
                    if (is_array($mirror)
                        && (int) ($mirror['business_id'] ?? 0) > 0
                        && (int) ($mirror['admin_id'] ?? 0) === (int) $user->id) {
                        $mStarted = (int) ($mirror['started_at'] ?? 0);
                        $mPrecise = (float) ($mirror['started_at_precise'] ?? (float) $mStarted);
                        $exitedAtCheck = (float) \Illuminate\Support\Facades\Cache::get(self::exitTombstoneKey((int) $user->id), 0.0);
                        if ($mStarted > 0 && ($now - $mStarted) < self::TTL && ! ($exitedAtCheck > 0 && $exitedAtCheck >= $mPrecise)) {
                            $businessId = (int) $mirror['business_id'];
                            $adminId = (int) $user->id;
                            $startedAt = $mStarted;
                            $startedPrecise = $mPrecise;
                            $session->put([
                                self::SESSION_BUSINESS => $businessId,
                                self::SESSION_ADMIN => $adminId,
                                self::SESSION_STARTED => $startedAt,
                                self::SESSION_STARTED_PRECISE => $startedPrecise,
                            ]);
                        }
                    }
                } catch (\Throwable) {
                }
            }

            // Guard against DB session race conditions (concurrent /sidebar-counts poll
            // writing stale view_as.* back into the sessions table right after Exit view):
            // if this admin clicked Exit at or after this view started, kill it permanently!
            $exitedAt = 0.0;
            if ($businessId > 0 && $adminId === (int) $user->id) {
                try {
                    $exitedAt = (float) \Illuminate\Support\Facades\Cache::get(self::exitTombstoneKey((int) $user->id), 0.0);
                } catch (\Throwable) {
                    $exitedAt = 0.0;
                }
            }

            if ($exitedAt > 0 && $exitedAt >= $startedPrecise) {
                self::clear($request);
            } elseif ($businessId > 0 && $adminId === (int) $user->id && $startedAt > 0
                && ($now - $startedAt) < self::TTL
                && Business::whereKey($businessId)->exists()) {
                $state = [
                    'business_id' => $businessId,
                    'started_at' => $startedAt,
                    'expires_at' => $startedAt + self::TTL,
                    'seconds_left' => max(0, $startedAt + self::TTL - $now),
                ];
            }
        }

        $request->attributes->set('shop_context.view', $state);

        return $state;
    }

    /** The viewed shop's id while view-as is active, else null. */
    public static function viewingAs(Request $request): ?int
    {
        return self::viewState($request)['business_id'] ?? null;
    }

    public static function isViewMode(Request $request): bool
    {
        return self::viewingAs($request) !== null;
    }

    /**
     * Raw session view (present but possibly expired or orphaned) -
     * the ViewAsReadOnly middleware uses this to detect expiry it
     * must clean up and audit.
     *
     * @return array{business_id: int, started_at: int}|null
     */
    public static function rawSessionView(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }
        $businessId = (int) $request->session()->get(self::SESSION_BUSINESS, 0);
        if ($businessId <= 0) {
            return null;
        }

        return [
            'business_id' => $businessId,
            'started_at' => (int) $request->session()->get(self::SESSION_STARTED, 0),
        ];
    }

    /** Drop the view keys (exit, expiry, admin mismatch). */
    public static function clear(Request $request): void
    {
        $user = $request->user();
        if ($user) {
            self::forgetActiveMirror($request, (int) $user->id);
        }
        if ($request->hasSession()) {
            $request->session()->forget([
                self::SESSION_BUSINESS,
                self::SESSION_STARTED,
                self::SESSION_STARTED_PRECISE,
                self::SESSION_ADMIN,
            ]);
        }
        $request->attributes->set('shop_context.view', null);
        $request->attributes->remove('shop_context.id');
    }

    /** True when the request runs in platform context: a platform admin NOT viewing a shop. */
    public static function isPlatformContext(Request $request): bool
    {
        $user = $request->user();

        return $user && $user->isPlatformAdmin() && ! self::isViewMode($request);
    }

    /**
     * The shop this request is about: the viewed shop in view mode,
     * otherwise the signed-in user's own business (0 when neither).
     */
    public static function id(Request $request): int
    {
        if ($request->attributes->has('shop_context.id')) {
            return (int) $request->attributes->get('shop_context.id');
        }

        $user = $request->user();
        $id = self::viewingAs($request) ?? (int) ($user?->business_id ?? 0);
        // Owner rule (2026-12-20 & 2026-12-26): Platform Admin is also a seller
        // and has ALL seller menus working DIRECTLY in production too (his own
        // isolated ADMIN_SHOP, never mixed with real sellers), plus Platform
        // menus and View-as-Seller for any seller shop.
        if ($id <= 0 && $user?->isPlatformAdmin()) {
            $id = self::adminShopId();
        }
        $request->attributes->set('shop_context.id', $id);

        return $id;
    }

    /**
     * True only for the platform admin's OWN shop (the ADMIN_SHOP
     * public id) - never a seller's shop, not even one the admin is
     * working in through view-as. The one identity every admin
     * exemption (points, storefront locks) is spelled from.
     */
    public static function isAdminShop(int $businessId): bool
    {
        return $businessId > 0
            && Business::whereKey($businessId)->value('public_id') === self::ADMIN_SHOP;
    }

    /** Admin's own shop id, creating + provisioning it once. */
    public static function adminShopId(): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('businesses')) {
            return 0;
        }
        $biz = Business::where('public_id', self::ADMIN_SHOP)->first();
        if (! $biz) {
            $biz = Business::create(['public_id' => self::ADMIN_SHOP, 'name' => 'Scalenow Bd', 'status' => 'approved']);
            try {
                app(\App\Services\BusinessProvisioner::class)->ensureSeeds($biz);
            } catch (\Throwable) {
                // Defaults can be seeded later; pages must still open.
            }
        }

        // A draft address from day one, so Storefront Overview /
        // My Pages / Settings open directly (no wizard bounce).
        if (\Illuminate\Support\Facades\Schema::hasTable('storefronts')) {
            $sf = \App\Models\Storefront::firstOrCreate(['business_id' => $biz->id], ['status' => 'draft']);
            if (! $sf->subdomain && ! \App\Models\Storefront::where('subdomain', self::ADMIN_SHOP)->exists()) {
                $sf->update(['subdomain' => self::ADMIN_SHOP]);
            }
        }

        return (int) $biz->id;
    }
}
