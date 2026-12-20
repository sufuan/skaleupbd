<?php

namespace App\Http\Controllers;

use App\Models\Storefront;
use Illuminate\Http\Request;

/**
 * Simulation only: shop subdomains (sim-builder.*) do not resolve
 * there, so /shop/<slug>[/...] runs the SAME public shop controller
 * on the simulation domain. Route exists only when SIMULATION_MODE
 * is on; production shops keep their real subdomains.
 */
class SimulationShopController extends Controller
{
    public function show(Request $request, string $slug, ?string $path = null)
    {
        $sf = Storefront::where('subdomain', $slug)->first();
        abort_unless($sf, 404);
        $request->attributes->set('storefront', $sf);
        $request->attributes->set('storefront_kind', 'subdomain');
        $c = app(StorefrontPublicController::class);
        $path = trim((string) $path, '/');

        $response = match (true) {
            $path === '' => $c->home($request),
            $request->isMethod('POST') && $path === 'order' => $c->order($request),
            $request->isMethod('POST') && $path === 'report' => $c->reportStore($request),
            $path === 'report' => $c->reportForm($request),
            (bool) preg_match('#^p/(\d+)$#', $path, $m) => $c->product($request, (int) $m[1]),
            (bool) preg_match('#^order-success/([^/]+)$#', $path, $m) => $c->success($request, $m[1]),
            (bool) preg_match('#^[a-z0-9][a-z0-9-]*$#', $path) => $c->page($request, $path),
            default => abort(404),
        };

        // Keep the shop's own links/forms/redirects inside /shop/<slug>.
        $prefix = '/shop/'.$slug;
        if ($response instanceof \Illuminate\Http\RedirectResponse) {
            $to = parse_url($response->getTargetUrl());
            $p = $to['path'] ?? '/';
            if (! str_starts_with($p, $prefix)) {
                $response->setTargetUrl($prefix.($p === '/' ? '' : $p)
                    .(isset($to['query']) ? '?'.$to['query'] : '')
                    .(isset($to['fragment']) ? '#'.$to['fragment'] : ''));
            }

            return $response;
        }
        // response($response) would stringify a real Response (raw
        // headers in the body) and reset its status to 200.
        if (! $response instanceof \Symfony\Component\HttpFoundation\Response) {
            $response = response($response);
        }
        $html = (string) $response->getContent();
        $html = preg_replace('#(href|action)="/(?!css/|js/|storage/|build/|shop/)#', '$1="'.$prefix.'/', $html);
        $html = str_replace(['href="'.$prefix.'/"', 'action="'.$prefix.'/"'], ['href="'.$prefix.'"', 'action="'.$prefix.'"'], $html);

        return $response->setContent($html);
    }
}
