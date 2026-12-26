<?php

namespace App\Http\Middleware;

use App\Models\AppNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * The HTML shell names the hashed JS/CSS chunks of the current
     * build. If a browser (or LiteSpeed) caches the shell across a
     * deploy, it keeps loading the previous build: hard refresh
     * still showed the old dashboard and the simulation toolbar
     * chunk 404ed on its stale hash. Hashed assets themselves stay
     * cacheable; only the shell/Inertia response is no-store.
     */
    public function handle(Request $request, \Closure $next)
    {
        $response = parent::handle($request, $next);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');

        return $response;
    }

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default. Translations are
     * decoded server-side from lang/{locale}.json and shared with the
     * md5 of the file, so the client caches them by version (TPDA pattern).
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $locale = app()->getLocale();
        $langPath = lang_path($locale.'.json');
        $translations = file_exists($langPath)
            ? (json_decode(file_get_contents($langPath), true) ?: [])
            : [];
        if (! ($request->user()?->isPlatformAdmin())) {
            $translations = array_filter(
                $translations,
                fn ($v, $k) => stripos((string) $k, 'zernio') === false && stripos((string) $v, 'zernio') === false,
                ARRAY_FILTER_USE_BOTH
            );
        }

        $viewState = $request->user() ? \App\Support\ShopContext::viewState($request) : null;
        $contextBiz = $request->user() ? \App\Support\ShopContext::id($request) : 0;
        $viewAsBizId = $viewState['business_id'] ?? null;

        $notifications = ['items' => [], 'unread' => 0];
        if ($request->user() && Schema::hasTable('app_notifications') && Schema::hasColumn('app_notifications', 'business_id')) {
            // Tenant-scoped (G3): a user only ever receives their own
            // shop's notifications (viewed shop in view-as, platform rows for platform admins).
            $items = AppNotification::visibleTo($request->user(), $viewAsBizId)->latest()->limit(8)->get();
            $notifications = [
                'items' => $items->map(fn ($n) => [
                    'id' => $n->id,
                    'kind' => $n->kind,
                    'title' => $n->title,
                    'body' => $n->body,
                    'link' => $n->link,
                    'read' => $n->read_at !== null,
                    'time' => $n->created_at?->diffForHumans(),
                ])->all(),
                'unread' => AppNotification::visibleTo($request->user(), $viewAsBizId)->whereNull('read_at')->count(),
            ];
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
                'context' => ($request->user()?->is_platform_admin && ! $viewState) ? 'platform' : 'shop',
                'business' => ($request->user() && $contextBiz && Schema::hasTable('businesses'))
                    ? \App\Models\Business::whereKey($contextBiz)
                        ->first(['id', 'name', 'public_id'])?->only(['id', 'name', 'public_id'])
                    : null,
                'permissions' => ($request->user() && Schema::hasColumn('users', 'role'))
                    ? $request->user()->effectivePermissions()
                    : \App\Support\Permissions::ALL,
                // Four-tick map (view/edit/delete/export per module,
                // ধাপ ৪) for shells that want action-level checks.
                'permission_ticks' => ($request->user() && Schema::hasColumn('users', 'role_id'))
                    ? $request->user()->permissionTicks()
                    : [],
                // The shop in CONTEXT (viewed shop / admin's own shop),
                // not the signed-in user's column - in view-as this
                // used to report the admin's (empty) switch.
                'payroll_enabled' => ($request->user() && $contextBiz && Schema::hasTable('settings'))
                    ? (bool) app(\App\Services\SettingsService::class)->get('hr.'.$contextBiz.'.payroll_enabled', false)
                    : false,
            ],
            // ধাপ ২: the sidebar menu, Quick Search source and topbar
            // actions are built server-side from the RouteRegistry,
            // already filtered by the user's contexts and ticks — the
            // shell renders exactly this and never offers a page the
            // PermissionGate would deny.
            'nav' => ($request->user() && Schema::hasColumn('users', 'role_id'))
                ? (function () use ($request, $viewState, $contextBiz) {
                    $nav = \App\Support\RouteRegistry::menuFor($request->user(), $viewState['business_id'] ?? null);
                    // Store setup gate (2026-12-07, owner spec): until a
                    // new seller finishes setup, the sidebar still SHOWS
                    // every menu — but each one is DISABLED (locked);
                    // only the Store Setup entry on top is usable. The
                    // StoreSetupGate middleware enforces the same lock
                    // server-side (every other route redirects to setup).
                    $u = $request->user();
                    if ($u && ! $u->is_platform_admin && $u->business_id && ! $viewState
                        && Schema::hasTable('storefronts')
                        && ! app(\App\Services\StorefrontService::class)->storeSetupComplete((int) $u->business_id)) {
                        $locked = collect($nav['sections'] ?? [])->map(function ($sec) {
                            $sec['items'] = collect($sec['items'] ?? [])->map(function ($item) {
                                $item['locked'] = true;
                                $item['children'] = [];

                                return $item;
                            })->all();

                            return $sec;
                        })->all();
                        array_unshift($locked, ['sec' => null, 'items' => [
                            ['label' => 'Store Setup', 'icon' => 'store', 'href' => '/storefront/setup'],
                        ]]);

                        return [
                            'sections' => $locked,
                            'topbar' => ['new_order' => false, 'order_list' => false, 'send_message' => false],
                        ];
                    }

                    $bizId = $contextBiz ?: ($viewState['business_id'] ?? $u?->business_id);
                    if ($bizId && ! $u?->is_platform_admin && Schema::hasTable('settings')) {
                        $hidden = array_values(array_diff(
                            (array) app(\App\Services\SettingsService::class)->get('business.'.$bizId.'.hidden_menus', []),
                            ['Dashboard', 'Settings']
                        ));
                        if ($hidden) {
                            $nav['sections'] = collect($nav['sections'] ?? [])->map(function ($sec) use ($hidden) {
                                $sec['items'] = collect($sec['items'] ?? [])->reject(fn ($i) => in_array($i['label'] ?? '', $hidden, true))->values()->all();
                                return $sec;
                            })->all();
                        }
                    }
                    return $nav;
                })()
                : null,
            'storeSetup' => ($request->user() && $request->user()->business_id && ! $request->user()->is_platform_admin && Schema::hasTable('storefronts'))
                ? ['complete' => app(\App\Services\StorefrontService::class)->storeSetupComplete((int) $request->user()->business_id)]
                : null,
            // Topbar points chip: the shop's live wallet balance — the
            // same figure the Billing page shows — so a seller sees a
            // low balance before it blocks an order, without opening
            // Billing. Sellers only: platform admins hold no wallet
            // (in view-as the admin is acting for the platform side of
            // the glass, so the chip stays hidden there too).
            'pointsBalance' => ($request->user() && ! $request->user()->is_platform_admin && $contextBiz && Schema::hasTable('business_wallets'))
                ? app(\App\Services\TokenService::class)->balance((int) $contextBiz)
                : null,
            // M18 merge: the Storefront sub-menu is computed server-side
            // from store state; the shell renders exactly this. In view
            // mode it is the VIEWED shop's store state (ধাপ ৩).
            'sfMenu' => ($request->user() && $contextBiz && Schema::hasTable('storefronts'))
                ? app(\App\Services\StorefrontService::class)->menuState($contextBiz)
                : null,
            // View-as-seller (ধাপ ৩): present on EVERY response while a
            // view is open, so the shell's read-only banner can never be
            // forgotten by a page. Null outside view mode.
            'viewAs' => $viewState ? (function () use ($viewState) {
                $shop = \App\Models\Business::whereKey($viewState['business_id'])
                    ->first(['id', 'name', 'owner_name']);

                return $shop ? [
                    'business_id' => (int) $shop->id,
                    'shop_name' => $shop->name,
                    'owner_name' => $shop->owner_name,
                    'started_at' => $viewState['started_at'],
                    'expires_at' => $viewState['expires_at'],
                    'seconds_left' => $viewState['seconds_left'],
                ] : null;
            })() : null,
            // Simulation toolbar (simulation.scalenowbd.com only):
            // null unless SIMULATION_MODE=true and signed in, so the
            // production browser never loads the toolbar.
            'simulation' => \App\Support\Simulation::prop($request),
            'crossPanelAllowed' => \App\Support\ShopContext::crossPanelAllowed(),
            'locale' => $locale,
            'platformBranding' => (function () {
                $b = app(\App\Services\PlatformDynamicSettings::class)->section('branding');

                return [
                    'site_name' => (string) ($b['site_name'] ?? 'Scalenow Bd'),
                    'tagline' => (string) ($b['tagline'] ?? ''),
                    'logo_url' => (string) ($b['logo_url'] ?? '') ?: '/images/scalenow-logo.png',
                    'favicon_url' => (string) ($b['favicon_url'] ?? ''),
                    'announcement_enabled' => (bool) ($b['announcement_enabled'] ?? false),
                    'announcement_text' => (string) ($b['announcement_text'] ?? ''),
                    'announcement_link' => (string) ($b['announcement_link'] ?? ''),
                ];
            })(),
            'translations' => $translations,
            'translations_version' => file_exists($langPath) ? md5_file($langPath) : null,
            'notifications' => $notifications,
            // Sidebar badge counts (same SidebarCountsService the shell
            // polls) so the first paint already shows watermarked values.
            // The shop in CONTEXT, like every other prop here: this used
            // to pass only the viewed shop, and the service fell back to
            // the user's business_id - both empty for the platform
            // admin, so his OWN shop (owner rule 2026-12-20, all seller
            // menus directly) badged 0 however much work it held.
            'sidebarCounts' => $request->user()
                ? app(\App\Services\SidebarCountsService::class)->countsFor($request->user(), $contextBiz ?: null)
                : null,
            'tokenGate' => ($request->user() && $request->user()->business_id && Schema::hasTable('business_wallets'))
                ? (function () use ($request) {
                    $tokens = app(\App\Services\TokenService::class);
                    $biz = (int) $request->user()->business_id;

                    return [
                        'balance' => $tokens->balance($biz),
                        'blocked' => $tokens->blocked($biz),
                        'low' => $tokens->isLow($biz),
                        // A shop still waiting for platform approval is
                        // explained by its status page, not by the points
                        // banner — suppress the banner for it entirely.
                        'pending' => in_array(
                            \App\Models\Business::whereKey($biz)->value('status') ?: 'approved',
                            ['pending', 'rejected'],
                            true
                        ),
                    ];
                })()
                : null,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // A courier booking just succeeded: the layout shows a
                // confirmation that stays until closed, with the
                // tracking number and print buttons (owner order
                // 2026-12-10 - the order vanishing from Ready to Ship
                // with only a 4-second toast read as "where did it go?").
                'booking_done' => $request->session()->get('booking_done'),
            ],
        ];
    }
}
