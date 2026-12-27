<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Builds the shared Inertia `simulation` prop. Called only when
 * SIMULATION_MODE=true; in production the prop is null and nothing
 * here runs.
 *
 * The page picker lists REAL parameter-less GET routes of this app
 * (admin = /admin*, seller = the rest of the signed-in surface), so
 * every entry is a page that actually exists with real auth, gates
 * and database data. Pages that need an id (order details, edit
 * screens) are reached from their list pages, exactly as a seller
 * reaches them. Webhooks, APIs, auth plumbing and file/download
 * endpoints are excluded.
 */
class Simulation
{
    public static function prop(Request $request): ?array
    {
        // Signed-in only: the toolbar never appears on the login
        // page, and switching always starts from a real login.
        if (! config('simulation.enabled') || ! $request->user()) {
            return null;
        }

        $pages = ['admin' => [], 'seller' => []];
        $skip = ['api/', 'login', 'logout', 'register', 'forgot-password', 'reset-password',
            'verify-email', 'confirm-password', 'two-factor', 'sanctum', 'storage',
            'simulation/', 'webhooks', 'download', 'export', 'print', 'poll', 'zernio'];
        // Exact non-page endpoints (JSON, files, actions, health).
        $skipExact = ['up', 'report', 'sidebar-counts', 'call-center/incoming/pending',
            'call-center/phone-config', 'call-center/recent', 'marketing/growth/summary',
            'storefront/state', 'storefront/availability', 'storefront/integrations/woo/events',
            'storefront/integrations/products/local', 'storefront/integrations/products/summary',
            'push/public-key', 'pos/lookup', 'pos/customer', 'customers/sample-csv',
            'inventory/products/template', 'orders/next'];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $uri = $route->uri();
            if ($uri === '/' || str_contains($uri, '{') || in_array($uri, $skipExact, true)) {
                continue;
            }
            foreach ($skip as $needle) {
                if (str_contains($uri, $needle)) {
                    continue 2;
                }
            }
            $panel = ($uri === 'admin' || str_starts_with($uri, 'admin/')) ? 'admin' : 'seller';
            $pages[$panel][] = '/'.$uri;
        }
        foreach ($pages as $panel => $list) {
            $list = array_values(array_unique($list));
            sort($list);
            $pages[$panel] = $list;
        }

        $email = $request->user()?->email;
        $current = null;
        foreach (config('simulation.accounts') as $key => $account) {
            if ($account['email'] === $email) {
                $current = $key;
            }
        }

        return [
            'enabled' => true,
            'current' => $current,
            'accounts' => collect(config('simulation.accounts'))
                ->map(fn ($a, $key) => ['key' => $key, 'label' => $a['label'], 'home' => $a['home']])
                ->values()->all(),
            'pages' => $pages,
            // For the real View-as button (admin only): the full demo shop.
            'demo_business_id' => \App\Models\Business::where('public_id', 'demo-shop')->value('id'),
        ];
    }
}
