<?php

namespace App\Http\Controllers;

use App\Support\DhakaTime;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Storefront;
use App\Models\StorefrontReport;
use App\Services\StorefrontService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M18 — the seller's Storefront section: Overview, Subdomain, Branding,
 * Page Builder, Domains. Everything is scoped to the user's business.
 */
class StorefrontController extends Controller
{
    public function __construct(private readonly StorefrontService $svc) {}

    /** The label connectKey() stamps on the website connection key. */
    private const CONNECTION_KEY_LABEL = 'Storefront Connect Website';

    /**
     * The business's website connection key - the one connectKey()
     * makes - never a scoped key from the API keys table, however
     * new that scoped key happens to be.
     */
    private function connectionKey(int $biz): ?\App\Models\ApiKey
    {
        return \App\Models\ApiKey::where('business_id', $biz)
            ->where('label', self::CONNECTION_KEY_LABEL)
            ->active()
            ->latest('id')->first();
    }

    private function sf(Request $request): Storefront
    {
        $biz = \App\Support\ShopContext::id($request);
        abort_unless($biz, 403);

        // Owner rule 2026-12-10: a platform admin inside view-as has
        // full power, so his visit resolves (and if needed creates)
        // the shop's real storefront row exactly like the owner's
        // own visit - the old read-only findOrDraft twin is retired.
        return $this->svc->ensureFor($biz);
    }

    private function view(Request $request, Storefront $sf): array
    {
        return [
            'id' => $sf->id,
            'status' => $sf->status,
            'subdomain' => $sf->subdomain,
            'subdomainUrl' => $sf->subdomainUrl(),
            'customDomain' => $sf->custom_domain,
            'domainStatus' => $sf->domain_status,
            'domainTxtToken' => $sf->domain_txt_token,
            'customDomainUrl' => $sf->customDomainUrl(),
            'publishedAt' => DhakaTime::fmt($sf->published_at, 'd M Y, h:i A'),
            'unpublishedReason' => $sf->unpublished_reason,
            'platformDomain' => $this->svc->platformDomain(),
            'serverIp' => (string) config('storefront.server_ip'),
            'cnameTarget' => (string) config('storefront.cname_target'),
            'domainLocked' => $this->svc->addressLocked($sf),
            'hasPaid' => $this->svc->hasPaid((int) $sf->business_id),
        ];
    }

    /** Real live inventory for the builder / customer preview.
     *  Empty stays empty - the builder must never show samples. */
    private function builderProducts(Storefront $sf): array
    {
        $pub = app(StorefrontPublicController::class);
        $cats = ProductCategory::where('business_id', $sf->business_id)->pluck('name', 'id');

        return Product::where('business_id', $sf->business_id)->where('is_active', true)
            ->orderBy('name')->get()->map(function ($pr) use ($pub, $cats) {
                $vm = $pub->productVm($pr);

                return ['id' => $pr->id, 'name' => $pr->name, 'sku' => $pr->sku,
                    'category' => (string) ($cats[$pr->category_id] ?? ''),
                    'price' => $vm['effective'], 'retail' => $vm['price'],
                    'discount' => $vm['has_offer'] ? $vm['effective'] : '',
                    'stock' => $vm['available_qty'] ?? (int) $pr->stock_qty,
                    'available' => (bool) $vm['available'],
                    'featured' => (bool) ($pr->featured ?? $pr->storefront_featured ?? false),
                    'variants' => $vm['variants'],
                    'images' => $vm['gallery'],
                    'descriptionHtml' => (string) ($vm['long'] ?: $vm['short'])];
            })->all();
    }

    private function shopName(Storefront $sf): string
    {
        return trim((string) ($sf->branding['display_name'] ?? ''))
            ?: (string) (\App\Models\Business::where('id', $sf->business_id)->value('name') ?? '');
    }

    private function builderSetup(Storefront $sf): array
    {
        $b = (array) $sf->branding;

        return ['deliveryInside' => (string) $sf->deliveryInside(), 'deliveryOutside' => (string) $sf->deliveryOutside(),
            'phone' => (string) ($b['contact_phone'] ?? ''), 'whatsapp' => (string) ($b['whatsapp'] ?? ''),
            'bkash' => '', 'nagad' => ''];
    }

    private function rootEditUrl(Storefront $sf): ?string
    {
        $root = $sf->rootPage();

        return $root ? '/storefront/pages/'.$root->id.'/edit' : null;
    }

    private const LOCK_MESSAGE = 'Your shop address unlocks after your first pack payment is confirmed. Buy a points pack to unlock it.';

    private const TAKEN_DOWN_MESSAGE = 'Your storefront has been taken down by platform review. Please contact support to restore access.';

    /** The platform's OWN shop (view-as into a seller shop never counts). */
    private function ownAdminShop(Storefront $sf): bool
    {
        return \App\Models\Business::where('id', $sf->business_id)->value('public_id') === \App\Support\ShopContext::ADMIN_SHOP;
    }

    /** A stored file path this shop itself uploaded - never another shop's. */
    private function ownStoredPath(Storefront $sf, ?string $path): bool
    {
        return $path !== null && str_starts_with($path, 'storefront/'.$sf->business_id.'/')
            && ! str_contains($path, '..');
    }

    // ------------------------------------------------------------- overview

    public function overview(Request $request)
    {
        $sf = $this->sf($request);
        $state = $this->svc->menuState($sf->business_id);
        // No store yet and not a Door 2 seller: the wizard is the entry.
        if (! $state['hasStore'] && $state['mode'] !== 'connect') {
            return redirect('/storefront/wizard');
        }
        $root = $sf->rootPage();
        $viewsTotal = $root ? (int) \App\Models\StorefrontDailyStat::whereIn('page_id', $sf->pages()->pluck('id'))->sum('views') : 0;

        $wooConn = \App\Models\IntegrationConnection::forBusiness($sf->business_id)->where('platform', 'woo')->first();
        $apiKey = $this->connectionKey($sf->business_id);
        $orderCount = Order::where('storefront_id', $sf->id)->count();
        if ($orderCount === 0 && ($state['mode'] === 'connect' || $wooConn !== null || $apiKey !== null)) {
            $orderCount = Order::where('business_id', $sf->business_id)
                ->where(fn ($q) => $q->where('source', 'WEB')->orWhereNotNull('external_ref'))
                ->count();
        }

        return Inertia::render('Storefront/Overview', [
            'sf' => $this->view($request, $sf),
            'orderCount' => $orderCount,
            'openReports' => StorefrontReport::where('storefront_id', $sf->id)->where('status', 'open')->count(),
            'hasAddress' => ! empty($sf->subdomain) || $sf->domain_status === 'active',
            'state' => $state,
            'pageCount' => $sf->pages()->count(),
            'livePageCount' => $sf->pages()->where('status', 'live')->count(),
            'viewsTotal' => $viewsTotal,
            'shopUrl' => $root?->publicUrl($sf) ?? $sf->subdomainUrl(),
            'rootEditUrl' => $this->rootEditUrl($sf),
            'previewUrl' => $root ? '/storefront/pages/'.$root->id.'/preview' : null,
            'shopName' => $this->shopName($sf),
            'themeColor' => (string) ($sf->branding['theme_color'] ?? '#411550'),
            'products' => $this->builderProducts($sf),
            'design' => $root?->draft_blocks['design'] ?? null,
            'setup' => $this->builderSetup($sf),
            'wooSummary' => $wooConn ? [
                'status' => app(\App\Services\Integrations\IntegrationHost::class)->effectiveStatus($wooConn->status, $sf->business_id),
                'site_url' => $wooConn->site_url,
                'last_event_at' => $wooConn->last_event_at ? DhakaTime::fmt($wooConn->last_event_at, 'd M Y, h:i A') : null,
            ] : null,
            'apiSummary' => $apiKey ? [
                'last4' => (string) $apiKey->last4,
                'label' => (string) $apiKey->label,
                'last_used_at' => DhakaTime::fmt($apiKey->last_used_at, 'd M Y, h:i A'),
            ] : null,
        ]);
    }

    public function publish(Request $request)
    {
        $sf = $this->sf($request);
        // A platform takedown is not the seller's to undo. The Overview
        // hides the button; a direct POST must meet the same line. The
        // platform admin himself may restore it (owner rule 2026-12-20:
        // admin can do anything, view-as included).
        if ($sf->status === 'taken_down' && ! $request->user()?->isPlatformAdmin()) {
            return back()->with('error', __(self::TAKEN_DOWN_MESSAGE));
        }
        if ($this->svc->addressLocked($sf)) {
            return back()->with('error', self::LOCK_MESSAGE);
        }
        if (! $sf->subdomain && $sf->domain_status !== 'active') {
            return back()->with('error', __('Choose your free subdomain first (Storefront → Subdomain).'));
        }
        // No page ever published means the public shop renders
        // "unavailable", so "now live" would be a lie. The legacy
        // blocks column cannot save it: ensureFor() seeds defaults
        // into it for every shop, which defeated this gate entirely.
        if (! $sf->pages()->whereNotNull('published_blocks')->exists()) {
            return back()->with('error', __('Publish your home page first (Storefront → My Pages), then publish the storefront.'));
        }
        $sf->status = 'published';
        $sf->published_at = now();
        $sf->unpublished_reason = null;
        $sf->save();

        // Ensure the store's root page is also live when the seller publishes their storefront.
        $root = $sf->rootPage();
        if ($root && $root->status !== 'live') {
            if (empty($root->published_blocks) && ! empty($root->draft_blocks)) {
                $root->published_blocks = $root->draft_blocks;
            }
            $root->status = 'live';
            $root->published_at = $root->published_at ?: now();
            $root->save();
        }

        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Your storefront is now live.'));
    }

    public function unpublish(Request $request)
    {
        $sf = $this->sf($request);
        // Nor may a takedown be unpublished back to draft and then
        // published around the review - the platform admin excepted.
        if ($sf->status === 'taken_down' && ! $request->user()?->isPlatformAdmin()) {
            return back()->with('error', __(self::TAKEN_DOWN_MESSAGE));
        }
        $sf->status = 'draft';
        $sf->unpublished_reason = 'seller';
        $sf->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Your storefront is unpublished. Visitors now see a "coming soon" page.'));
    }

    /**
     * Reset hosted storefront cleanly when a seller explicitly confirms switching
     * to a different mode (e.g. Connect WooCommerce / external site) or starting fresh,
     * freeing the old subdomain so no orphan subdomain is left behind.
     */
    public function resetHosted(Request $request)
    {
        $sf = $this->sf($request);
        if ($sf->status === 'taken_down' && ! $request->user()?->isPlatformAdmin()) {
            return back()->with('error', __(self::TAKEN_DOWN_MESSAGE));
        }
        $target = (string) $request->input('redirect_to', '/storefront/connect');
        if (! in_array($target, ['/storefront/connect', '/storefront/wizard', '/storefront/setup'], true)) {
            $target = '/storefront/connect';
        }
        $oldSub = $sf->subdomain;
        \Illuminate\Support\Facades\DB::transaction(function () use ($sf, $target) {
            $sf->pages()->delete();
            $settings = (array) $sf->settings;
            $settings['mode'] = $target === '/storefront/connect' ? 'connect' : 'hosted';
            $sf->settings = $settings;
            $sf->subdomain = null;
            $sf->status = 'draft';
            $sf->published_at = null;
            $sf->unpublished_reason = 'reset';
            $sf->save();
            \App\Models\StorefrontOnboarding::where('business_id', $sf->business_id)->delete();
        });
        if ($oldSub) {
            \Illuminate\Support\Facades\Cache::forget('sfhost:'.$oldSub.'.'.$this->svc->platformDomain());
        }
        $this->svc->forgetHostCache($sf);

        return redirect($target)->with('success', __('Previous hosted storefront and subdomain have been reset.'));
    }

    // ------------------------------------------------------------- subdomain

    public function availability(Request $request)
    {
        $slug = strtolower(trim((string) $request->query('slug', '')));
        $res = $this->svc->availability($slug, \App\Support\ShopContext::id($request));

        return response()->json($res + ['slug' => $slug]);
    }

    public function saveSubdomain(Request $request)
    {
        $sf = $this->sf($request);
        if (! empty($sf->subdomain)) {
            // One subdomain per seller, chosen once — never changeable.
            return back()->with('error', __('Your shop link is already set and cannot be changed. Only one subdomain will be applied.'));
        }
        if ($this->svc->addressLocked($sf)) {
            return back()->with('error', self::LOCK_MESSAGE);
        }
        $data = $request->validate(['subdomain' => ['required', 'string', 'max:30']]);
        $slug = strtolower(trim($data['subdomain']));
        $res = $this->svc->availability($slug, $sf->business_id);
        if ($res['state'] !== 'available') {
            return back()->with('error', $res['message']);
        }
        $old = $sf->subdomain;
        $sf->subdomain = $slug;
        $sf->save();
        if ($old && $old !== $slug) {
            \Illuminate\Support\Facades\Cache::forget('sfhost:'.$old.'.'.$this->svc->platformDomain());
        }
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Your shop address is now :url', ['url' => $sf->subdomainUrl()]));
    }

    // ------------------------------------------------------------- branding

    public function saveBranding(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:80'],
            'theme_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'pixel_id' => ['nullable', 'string', 'max:40'],
            'ga4_id' => ['nullable', 'string', 'max:40'],
            'footer_text' => ['nullable', 'string', 'max:300'],
            'capi_token' => ['nullable', 'string', 'max:500'],
            'delivery_inside' => ['required', 'numeric', 'min:0', 'max:10000'],
            'delivery_outside' => ['required', 'numeric', 'min:0', 'max:10000'],
            'logo' => ['nullable', 'file', 'image', 'max:5120'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);
        // Same store-name guard as the wizard and the settings identity
        // section: this legacy POST is not a side door around it.
        if (! $this->ownAdminShop($sf) && $err = $this->svc->storeNameError(trim($data['display_name']))) {
            return back()->with('error', $err);
        }
        $b = (array) $sf->branding;
        $b['display_name'] = trim($data['display_name']);
        $b['theme_color'] = $data['theme_color'];
        $b['pixel_id'] = trim((string) ($data['pixel_id'] ?? ''));
        $b['ga4_id'] = trim((string) ($data['ga4_id'] ?? ''));
        $b['footer_text'] = trim((string) ($data['footer_text'] ?? ''));
        if (! empty($data['capi_token'])) {
            $b['capi_token_enc'] = Crypt::encryptString(trim($data['capi_token']));
        }
        $oldLogo = $b['logo'] ?? null;
        if ($request->hasFile('logo')) {
            $b['logo'] = $this->svc->storeImage($sf->business_id, $request->file('logo'));
        } elseif (! empty($data['remove_logo'])) {
            $b['logo'] = null;
        }
        if (($b['logo'] ?? null) !== $oldLogo) {
            $this->deleteStoredLogo($oldLogo, $b['logo'] ?? null, (int) $sf->business_id);
        }
        $sf->branding = $b;
        $settings = (array) $sf->settings;
        $settings['delivery_inside'] = (float) $data['delivery_inside'];
        $settings['delivery_outside'] = (float) $data['delivery_outside'];
        $sf->settings = $settings;
        $sf->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Branding saved.'));
    }

    // ------------------------------------------------------------- builder

    public function saveBlocks(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate(['blocks' => ['required', 'array', 'max:40']]);
        $blocks = $this->svc->sanitizeBlocks($data['blocks']);
        if ($blocks === []) {
            // Never empty a seller's page behind a "Page saved" flash.
            return back()->with('error', __('Nothing was saved: the page had no valid sections.'));
        }
        $sf->blocks = $blocks;
        $sf->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Page saved.'));
    }

    /** Builder/branding image upload — returns the stored WebP path as JSON. */
    public function uploadImage(Request $request)
    {
        $sf = $this->sf($request);
        $request->validate(['image' => ['required', 'file', 'image', 'max:10240']]);
        $path = $this->svc->storeImage($sf->business_id, $request->file('image'));

        return response()->json(['path' => $path, 'url' => '/storage/'.$path]);
    }

    // ------------------------------------------------------------- domains

    public function requestDomain(Request $request)
    {
        $sf = $this->sf($request);
        if ($this->svc->addressLocked($sf)) {
            return back()->with('error', self::LOCK_MESSAGE);
        }
        $raw = (string) ($request->input('domain') ?: $request->input('custom_domain', ''));
        $domain = strtolower(trim($raw));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = preg_replace('#/.*$#', '', $domain) ?? $domain;
        $domain = preg_replace('/^www\./', '', $domain) ?? $domain;
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
            return back()->with('error', __('That does not look like a valid domain name.'));
        }
        if (str_ends_with($domain, '.'.$this->svc->platformDomain()) || $domain === $this->svc->platformDomain()) {
            return back()->with('error', __('That is a platform address. Enter your own domain, e.g. yourshop.com'));
        }
        $taken = \App\Models\StorefrontDomain::where('domain', $domain)->where('business_id', '!=', $sf->business_id)->exists()
            || Storefront::where('custom_domain', $domain)->where('business_id', '!=', $sf->business_id)->exists();
        if ($taken) {
            return back()->with('error', __('This domain is already connected to another shop.'));
        }
        $row = $sf->domains()->firstOrNew(['domain' => $domain]);
        if ($row->exists) {
            // Re-entering a domain this shop already has (the Setup
            // guide does exactly that) must never reset it: a verified
            // or live domain went back to pending_dns with a brand-new
            // TXT token, taking the shop's own address offline.
            return back()->with('success', $row->status === 'active'
                ? __('This domain is already connected and live.')
                : __('Domain saved. Add the TXT record shown below, then press Check now.'));
        }
        $row->business_id = $sf->business_id;
        $row->status = 'pending_dns';
        $row->txt_token = 'skaleup-verify='.Str::random(24);
        $row->is_primary = $row->is_primary || $sf->domains()->count() === 0;
        $row->verified_at = null;
        $row->added_at = null;
        $row->save();
        $this->svc->syncDomainMirror($sf);

        return back()->with('success', __('Domain saved. Add the TXT record shown below, then press Check now.'));
    }

    public function verifyDomain(Request $request, $domain)
    {
        $sf = $this->sf($request);
        $row = $sf->domains()->findOrFail($domain);
        if ($row->status === 'active') {
            // Check now on a live domain: already connected - a fresh
            // TXT match used to downgrade it to 'verified' and the
            // shop's address stopped resolving.
            return back()->with('success', __('This domain is already connected and live.'));
        }
        if ($this->svc->domainTxtFoundFor($row)) {
            $row->status = 'verified';
            $row->verified_at = now();
            $row->save();
            $this->svc->syncDomainMirror($sf);

            return back()->with('success', __('Domain verified. Our team will now connect it - you will see it active here.'));
        }

        return back()->with('error', __('We could not find the verification TXT record yet. DNS changes can take a while - check the record and try again.'));
    }

    public function primaryDomain(Request $request, $domain)
    {
        $sf = $this->sf($request);
        $row = $sf->domains()->findOrFail($domain);
        if ($row->status !== 'active') {
            // The design only offers "Make main" on a live domain:
            // a pending main domain hides the live one from the admin
            // queue and the shop's main address.
            return back()->with('error', __('Only a live domain can be the main domain. Verify it first.'));
        }
        $sf->domains()->update(['is_primary' => false]);
        $row->is_primary = true;
        $row->save();
        $this->svc->syncDomainMirror($sf);

        return back()->with('success', __('Main domain updated.'));
    }

    public function removeDomain(Request $request, $domain)
    {
        $sf = $this->sf($request);
        $row = $sf->domains()->findOrFail($domain);
        $wasPrimary = $row->is_primary;
        $removed = $row->domain;
        $row->delete();
        \Illuminate\Support\Facades\Cache::forget('sfhost:'.$removed);
        \Illuminate\Support\Facades\Cache::forget('sfhost:www.'.$removed);
        if ($wasPrimary && ($next = $sf->domains()->orderBy('id')->first())) {
            $next->is_primary = true;
            $next->save();
        }
        $this->svc->syncDomainMirror($sf);

        return back()->with('success', __('Custom domain removed. Your free subdomain keeps working.'));
    }

    /** Legacy Domains.jsx alias: verify primary/latest domain without explicit id. */
    public function verifyPrimaryDomain(Request $request)
    {
        $sf = $this->sf($request);
        $row = $sf->domains()->orderByDesc('is_primary')->latest('id')->first();
        if (! $row) {
            return back()->with('error', __('No custom domain found to verify.'));
        }

        return $this->verifyDomain($request, $row->id);
    }

    /** Legacy Domains.jsx alias: remove primary/latest domain without explicit id. */
    public function removePrimaryDomain(Request $request)
    {
        $sf = $this->sf($request);
        $row = $sf->domains()->orderByDesc('is_primary')->latest('id')->first();
        if (! $row) {
            return back()->with('error', __('No custom domain found to remove.'));
        }

        return $this->removeDomain($request, $row->id);
    }

    // ------------------------------------------------------------- state

    /** GET /storefront/state — the server-computed menu + store state. */
    public function state(Request $request)
    {
        $biz = \App\Support\ShopContext::id($request);
        abort_unless($biz, 403);

        return response()->json($this->svc->menuState($biz));
    }

    // ------------------------------------------------------------- wizard

    /** Edit Store: the one door a seller with a store edits through. */
    public function editStore(Request $request)
    {
        $sf = $this->sf($request);

        return redirect($this->rootEditUrl($sf) ?? '/storefront/pages');
    }

    /** The storefront-ui builder document (never cached, so a redeploy can
     *  never leave an open dashboard pointing at deleted asset hashes). */
    public function builderFrame(Request $request)
    {
        $file = public_path('storefront-ui/builder.html');
        abort_unless(is_file($file), 404);

        return response(file_get_contents($file), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }

    public function wizard(Request $request)
    {
        $sf = $this->sf($request);
        // Owner rule (2026-12-20): the platform ADMIN's Create Wizard
        // always shows and opens, anytime, and can create a new store.
        // A SELLER whose store is already created never sees the wizard
        // again - he lands on Edit Store and edits everything there.
        if (! empty($sf->subdomain) && ! $request->user()?->isPlatformAdmin()) {
            return redirect('/storefront/edit');
        }
        $ob = \App\Models\StorefrontOnboarding::firstOrCreate(['business_id' => $sf->business_id], ['step' => 0, 'payload' => []]);
        // The name step starts filled with the name the shop already
        // trades under (branding display name, else the business name);
        // the seller can still change it freely before saving.
        $branding = (array) $sf->branding;
        $shopName = trim((string) ($branding['display_name'] ?? ''));
        if ($shopName === '') {
            $shopName = (string) (\App\Models\Business::where('id', $sf->business_id)->value('name') ?? '');
        }

        // Prefill only what a saved draft has not already chosen:
        // a half-finished edit is never overwritten by the live shop.
        $root = $sf->rootPage();
        $payload = (array) $ob->payload;
        foreach (array_filter([
            'name' => $shopName,
            'slug' => $sf->subdomain,
            'color' => $branding['theme_color'] ?? null,
            'template' => $root?->template,
            'design' => $root?->draft_blocks['design'] ?? $root?->published_blocks['design'] ?? null,
            'sfx' => $root?->draft_blocks['sfx'] ?? $root?->published_blocks['sfx'] ?? null,
        ]) as $key => $value) {
            $payload[$key] ??= $value;
        }

        return Inertia::render('Storefront/Wizard', [
            'sf' => $this->view($request, $sf),
            'shopName' => $shopName,
            'onboarding' => ['step' => (int) $ob->step, 'payload' => $payload],
            'presetColors' => StorefrontService::PRESET_COLORS,
            'state' => $this->svc->menuState($sf->business_id),
            'products' => $this->builderProducts($sf),
            'setup' => $this->builderSetup($sf),
            'themeColor' => (string) ($branding['theme_color'] ?? '#411550'),
        ]);
    }

    /** Autosave one wizard step (payload merges; Back never loses data). */
    public function saveOnboarding(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'step' => ['required', 'integer', 'min:0', 'max:7'],
            'payload' => ['nullable', 'array'],
        ]);
        $payload = (array) ($data['payload'] ?? []);
        // Step 0 "I already have a website" flips the store to Door 2.
        if (array_key_exists('has_website', $payload)) {
            $settings = (array) $sf->settings;
            $settings['mode'] = ! empty($payload['has_website']) ? 'connect' : 'hosted';
            $sf->settings = $settings;
            $sf->save();
        }
        $ob = \App\Models\StorefrontOnboarding::firstOrCreate(['business_id' => $sf->business_id], ['step' => 0, 'payload' => []]);
        $ob->step = (int) $data['step'];
        $ob->payload = array_merge((array) $ob->payload, $payload);
        $ob->save();

        return response()->json(['ok' => true, 'step' => $ob->step]);
    }

    public function wizardPublish(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'template' => ['required', 'string', 'in:'.implode(',', StorefrontService::TEMPLATES)],
            'name' => ['required', 'string', 'max:60'],
            'logo' => ['nullable', 'string', 'max:300'],
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'slug' => ['required', 'string', 'max:30'],
            'agree' => ['nullable', 'boolean'],
            'design' => ['nullable', 'array'],
            'sfx' => ['nullable', 'array'],
        ]);
        $res = $this->svc->wizardPublish($sf->business_id, $data);
        if (! $res['ok']) {
            return back()->with('error', $res['error'])->with('slug_suggestions', $res['suggestions'] ?? []);
        }

        return redirect('/storefront/published');
    }

    public function wizardDone(Request $request)
    {
        $sf = $this->sf($request);
        if (! $sf->subdomain && $sf->domain_status !== 'active') {
            return redirect('/storefront/wizard');
        }
        $page = $sf->rootPage();
        if ($sf->status !== 'published' || ! $page || empty($page->published_blocks)) {
            return redirect('/storefront/pages');
        }

        return Inertia::render('Storefront/Published', [
            'sf' => $this->view($request, $sf),
            'url' => $page->publicUrl($sf) ?? $sf->subdomainUrl(),
            'rootEditUrl' => $this->rootEditUrl($sf),
            'previewUrl' => '/storefront/pages/'.$page->id.'/preview',
            'shopName' => $this->shopName($sf),
            'themeColor' => (string) ($sf->branding['theme_color'] ?? '#411550'),
            'products' => $this->builderProducts($sf),
            'design' => $page->published_blocks['design'] ?? null,
            'setup' => $this->builderSetup($sf),
        ]);
    }

    /** Logo upload for the wizard + settings (256px WebP, EXIF stripped). Persists to branding at once — both UIs treat the upload as final. */
    public function uploadLogo(Request $request)
    {
        $sf = $this->sf($request);
        // 5 MB like the branding logo: a phone photo is routinely over
        // 1 MB, and storeImage() re-encodes it to a 256px WebP anyway.
        $request->validate(['logo' => ['required', 'file', 'image', 'max:5120']]);
        $path = $this->svc->storeImage($sf->business_id, $request->file('logo'), 256);
        $b = (array) $sf->branding;
        $oldLogo = $b['logo'] ?? null;
        $b['logo'] = $path;
        $sf->branding = $b;
        $sf->save();
        $this->deleteStoredLogo($oldLogo, $path, (int) $sf->business_id);
        $this->svc->forgetHostCache($sf);

        return response()->json(['path' => $path, 'url' => '/storage/'.$path]);
    }

    /**
     * Remove a replaced or removed logo file from the public disk
     * (Hunt Y4 F5): every logo swap used to orphan the old WebP.
     * Only our own stored paths are touched - storeImage() always
     * mints a fresh path per upload, so a path belongs to one logo.
     */
    private function deleteStoredLogo(?string $path, ?string $keep = null, ?int $businessId = null): void
    {
        // Only ever this shop's own folder: a foreign path that somehow
        // landed in branding must not get another shop's file deleted.
        $prefix = $businessId ? 'storefront/'.$businessId.'/' : 'storefront/';
        if (! $path || $path === $keep || ! str_starts_with($path, $prefix) || str_contains($path, '..')) {
            return;
        }
        \Illuminate\Support\Facades\Storage::disk('public')->delete($path);
    }

    // ------------------------------------------------------------- my pages

    private function pageView(Storefront $sf, \App\Models\StorefrontPage $p): array
    {
        $totals = $this->svc->pageTotals($p);

        return [
            'id' => $p->id,
            'name' => $p->name,
            'slug' => $p->slug,
            'template' => $p->template,
            'status' => $p->status,
            'url' => $p->publicUrl($sf),
            'views' => $totals['views'],
            'orders' => $totals['orders'],
            'isRoot' => $p->isRoot(),
            'hasUnpublishedChanges' => $p->hasUnpublishedChanges(),
            'publishedAt' => DhakaTime::fmt($p->published_at, 'd M Y, h:i A'),
            'updated' => DhakaTime::fmt($p->updated_at, 'd M, h:i A'),
            'design' => $p->draft_blocks['design'] ?? null,
        ];
    }

    public function pages(Request $request): Response
    {
        $sf = $this->sf($request);

        return Inertia::render('Storefront/Pages', [
            'sf' => $this->view($request, $sf),
            'pages' => $sf->pages()->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($p) => $this->pageView($sf, $p))->all(),
            'state' => $this->svc->menuState($sf->business_id),
            'shopName' => $this->shopName($sf),
            'themeColor' => (string) ($sf->branding['theme_color'] ?? '#411550'),
            'products' => $this->builderProducts($sf),
            'setup' => $this->builderSetup($sf),
        ]);
    }

    public function createPage(Request $request)
    {
        $sf = $this->sf($request);
        if (empty($sf->subdomain) && $sf->domain_status !== 'active') {
            return redirect('/storefront/wizard')->with('error', __('Create your store first - the wizard sets your shop link.'));
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'template' => ['required', 'string', 'in:'.implode(',', StorefrontService::TEMPLATES)],
            'slug' => ['nullable', 'string', 'max:60'],
            'page_type' => ['nullable', 'string', 'in:landing,standard,products'],
        ]);
        $page = $this->svc->createPage(
            $sf,
            trim($data['name']),
            $data['template'],
            isset($data['slug']) && trim((string) $data['slug']) !== '' ? trim((string) $data['slug']) : null,
            (string) ($data['page_type'] ?? 'landing'),
        );

        return redirect('/storefront/pages/'.$page->id.'/edit')->with('success', __('Page created as a draft. Edit it, then publish.'));
    }

    /** Rename a page and customize its URL slug (non-root pages). */
    public function updatePageMeta(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'slug' => ['nullable', 'string', 'max:60'],
        ]);
        $result = $this->svc->updatePageMeta(
            $p->storefront,
            $p,
            trim($data['name']),
            array_key_exists('slug', $data) && $data['slug'] !== null ? trim((string) $data['slug']) : null,
        );
        if (! $result['ok']) {
            return back()->with('error', __($result['error']));
        }
        $this->svc->forgetHostCache($p->storefront);

        return back()->with('success', __('Page name and URL updated.'));
    }

    // --------------------------------------------------------- storefront products

    /** Dedicated Storefront Products catalog: auto-synced from Inventory, grouped by category. */
    public function products(Request $request): Response
    {
        $sf = $this->sf($request);
        $hasShowCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'show_on_storefront');
        $hasFeatCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'featured');
        $hasSortCol = \Illuminate\Support\Facades\Schema::hasColumn('products', 'storefront_sort');

        $query = \App\Models\Product::where('business_id', $sf->business_id);
        if ($hasFeatCol) {
            $query->orderByDesc('featured');
        }
        if ($hasSortCol) {
            $query->orderBy('storefront_sort');
        }
        $rows = $query->orderByDesc('id')->get();

        $catMap = \App\Models\ProductCategory::where('business_id', $sf->business_id)
            ->pluck('name', 'id');

        $categories = $catMap->values()
            ->map(fn ($c) => trim((string) $c))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $mode = (string) (($sf->settings ?? [])['product_catalog_mode'] ?? 'all');
        $products = $rows->map(fn (\App\Models\Product $p) => [
            'id' => (int) $p->id,
            'name' => (string) $p->name,
            'sku' => (string) ($p->sku ?? ''),
            'category' => trim((string) ($catMap[$p->category_id] ?? '')) ?: 'Uncategorized',
            'price' => (float) $p->effectivePrice(),
            'regular_price' => (float) $p->price,
            'stock' => max(0, (int) $p->available()),
            'image' => $p->imageUrl(),
            'is_active' => (bool) $p->is_active,
            'show_on_storefront' => $hasShowCol ? (bool) $p->show_on_storefront : true,
            'featured' => $hasFeatCol ? (bool) $p->featured : false,
            'storefront_sort' => $hasSortCol ? (int) $p->storefront_sort : 0,
        ])->values()->all();

        return Inertia::render('Storefront/Products', [
            'sf' => $this->view($request, $sf),
            'catalogMode' => $mode === 'selected' ? 'selected' : 'all',
            'products' => $products,
            'categories' => $categories,
            'stats' => [
                'total' => count($products),
                'active' => collect($products)->where('is_active', true)->count(),
                'visible' => $mode === 'selected'
                    ? collect($products)->where('is_active', true)->where('show_on_storefront', true)->count()
                    : collect($products)->where('is_active', true)->count(),
                'featured' => collect($products)->where('featured', true)->count(),
            ],
        ]);
    }

    public function updateCatalogMode(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate(['mode' => ['required', 'string', 'in:all,selected']]);
        $settings = (array) ($sf->settings ?? []);
        $settings['product_catalog_mode'] = $data['mode'];
        $sf->settings = $settings;
        $sf->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', $data['mode'] === 'selected'
            ? __('Storefront now shows only your selected products.')
            : __('Storefront now auto-syncs all active inventory products.'));
    }

    public function toggleProductVisibility(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'show' => ['required', 'boolean'],
        ]);
        $product = \App\Models\Product::where('business_id', $sf->business_id)->findOrFail((int) $data['product_id']);
        $product->show_on_storefront = (bool) $data['show'];
        $product->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', $product->show_on_storefront
            ? __('Product enabled on Storefront.')
            : __('Product hidden from Storefront.'));
    }

    public function toggleProductFeatured(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'featured' => ['required', 'boolean'],
        ]);
        $product = \App\Models\Product::where('business_id', $sf->business_id)->findOrFail((int) $data['product_id']);
        $product->featured = (bool) $data['featured'];
        $product->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', $product->featured
            ? __('Product marked as Featured on Storefront.')
            : __('Product removed from Featured.'));
    }

    public function bulkProductVisibility(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer'],
            'show' => ['required', 'boolean'],
        ]);
        \App\Models\Product::where('business_id', $sf->business_id)
            ->whereIn('id', $data['product_ids'])
            ->update(['show_on_storefront' => (bool) $data['show']]);
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Storefront product visibility updated.'));
    }

    public function updateProductCategory(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'category' => ['nullable', 'string', 'max:80'],
        ]);
        $product = \App\Models\Product::where('business_id', $sf->business_id)->findOrFail((int) $data['product_id']);
        $catName = trim((string) ($data['category'] ?? ''));
        if ($catName === '' || strtolower($catName) === 'uncategorized') {
            $product->category_id = null;
        } else {
            $cat = \App\Models\ProductCategory::firstOrCreate([
                'business_id' => $sf->business_id,
                'name' => $catName,
            ]);
            $product->category_id = $cat->id;
        }
        $product->save();
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Product category updated.'));
    }

    private function ownPage(Request $request, int $page): \App\Models\StorefrontPage
    {
        $sf = $this->sf($request);
        $p = $sf->pages()->find($page);
        abort_unless($p, 404);

        return $p;
    }

    public function duplicatePage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        $sf = $p->storefront;
        $copy = $this->svc->createPage($sf, $p->name.' (copy)', $p->template, $p->slug ?: \Illuminate\Support\Str::slug($p->name));
        $copy->draft_blocks = $p->draft_blocks;
        $copy->save();

        return back()->with('success', __('Page duplicated as a draft.'));
    }

    public function pausePage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        if ($p->status !== 'live') {
            // The My Pages list shows Pause on draft rows too; say so
            // honestly instead of flashing "paused" over a draft.
            return back()->with('error', __('Only a live page can be paused. Publish it first.'));
        }
        $p->status = 'paused';
        $p->save();
        $this->svc->forgetHostCache($p->storefront);

        return back()->with('success', __('Page paused. Visitors see a paused notice.'));
    }

    public function resumePage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        if ($p->status !== 'paused') {
            return back()->with('error', __('This page is not paused.'));
        }
        $p->status = 'live';
        $p->save();
        $this->svc->forgetHostCache($p->storefront);

        return back()->with('success', __('Page is live again.'));
    }

    public function deletePage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        if ($p->isRoot()) {
            return back()->with('error', __('Your main shop page cannot be deleted. Unpublish the store instead.'));
        }
        $p->delete();
        $this->svc->forgetHostCache($p->storefront);

        return back()->with('success', __('Page deleted. Orders it brought in keep their record.'));
    }

    // ------------------------------------------------------------- editor

    public function editPage(Request $request, int $page): Response
    {
        $p = $this->ownPage($request, $page);
        $sf = $p->storefront;
        $draft = $p->draft_blocks;
        if (! \App\Models\StorefrontPage::isV2($draft)) {
            // A migrated legacy page: convert once into the v2 editor
            // model. The live page keeps rendering the legacy blocks
            // until the seller presses Publish changes.
            $draft = $this->svc->legacyToV2((array) ($p->published_blocks ?? $draft ?? []));
            $p->draft_blocks = $draft;
            $p->save();
        }

        $b = (array) $sf->branding;

        return Inertia::render('Storefront/Editor', [
            'sf' => $this->view($request, $sf),
            'page' => $this->pageView($sf, $p) + [
                'draft' => $draft,
                'published' => $p->published_blocks,
                'versions' => $p->versions()->latest('id')->take(5)->get()
                    ->map(fn ($v) => ['id' => $v->id, 'at' => DhakaTime::fmt($v->created_at, 'd M Y, h:i A')])->all(),
            ],
            // The Design tab edits the store colour in place; it needs
            // the full current branding values to post them back with
            // only the colour changed (POST /storefront/branding).
            'branding' => [
                'display_name' => (string) ($b['display_name'] ?? '') ?: (string) (\App\Models\Business::where('id', $sf->business_id)->value('name') ?? ''),
                'theme_color' => (string) ($b['theme_color'] ?? '#411550'),
                'pixel_id' => (string) ($b['pixel_id'] ?? ''),
                'ga4_id' => (string) ($b['ga4_id'] ?? ''),
                'footer_text' => (string) ($b['footer_text'] ?? ''),
                'delivery_inside' => $sf->deliveryInside(),
                'delivery_outside' => $sf->deliveryOutside(),
            ],
            'presetColors' => StorefrontService::PRESET_COLORS,
            'previewUrl' => '/storefront/pages/'.$p->id.'/preview',
            'allPages' => $sf->pages()->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($item) => $this->pageView($sf, $item))->all(),
            'products' => $this->builderProducts($sf),
            'setup' => $this->builderSetup($sf),
        ]);
    }

    public function saveDraft(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        $data = $request->validate(['blocks' => ['nullable', 'array'], 'design' => ['nullable', 'array'], 'sfx' => ['nullable', 'array']]);
        if (is_array($data['sfx'] ?? null)) {
            $sfx = $this->svc->sanitizeSfx($data['sfx']);
            if ($sfx === null) {
                return response()->json(['ok' => false, 'message' => 'This design could not be saved (invalid or too large).'], 422);
            }
            $p->draft_blocks = $this->svc->sfxBlocks($sfx, $this->shopName($p->storefront), (string) ($p->template ?: 'noksha'));
            $p->save();

            return response()->json(['ok' => true, 'saved_at' => DhakaTime::fmt(now(), 'h:i A')]);
        }
        $blocks = is_array($data['design'] ?? null)
            ? $this->svc->builderDesignToBlocks($data['design'], $this->shopName($p->storefront))
            : $this->svc->sanitizePageBlocks($data['blocks'] ?? []);
        if ($this->svc->isCatastrophicBlocks($blocks)) {
            // Never let a broken payload empty a seller's page.
            return response()->json(['ok' => false, 'message' => 'This design has no visible sections, so nothing was saved.'], 422);
        }
        $p->draft_blocks = $blocks;
        if (in_array($blocks['theme'] ?? '', StorefrontService::TEMPLATES, true)) {
            $p->template = $blocks['theme'];
        }
        $p->save();
        if (! empty($blocks['design'])) {
            $this->svc->applyDesignSetup($p->storefront, $blocks['design']);
        }

        return response()->json(['ok' => true, 'saved_at' => DhakaTime::fmt(now(), 'h:i A')]);
    }

    public function publishPage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        if (is_array($request->input('sfx'))) {
            $sfx = $this->svc->sanitizeSfx($request->input('sfx'));
            if ($sfx === null) {
                return back()->with('error', __('This design could not be published (invalid or too large).'));
            }
            $p->draft_blocks = $this->svc->sfxBlocks($sfx, $this->shopName($p->storefront), (string) ($p->template ?: 'noksha'));
            $p->save();
        } elseif (is_array($request->input('design'))) {
            $blocks = $this->svc->builderDesignToBlocks($request->input('design'), $this->shopName($p->storefront));
            if ($this->svc->isCatastrophicBlocks($blocks)) {
                return back()->with('error', __('This design has no visible sections, so nothing was published.'));
            }
            $p->draft_blocks = $blocks;
            if (in_array($blocks['theme'] ?? '', StorefrontService::TEMPLATES, true)) {
                $p->template = $blocks['theme'];
            }
            $p->save();
            $this->svc->applyDesignSetup($p->storefront, $blocks['design'] ?? []);
        }
        if (preg_match('/^#[0-9a-fA-F]{6}$/', (string) $request->input('color', ''))) {
            $sf = $p->storefront;
            $b = (array) $sf->branding;
            $b['theme_color'] = $this->svc->ensureContrast((string) $request->input('color'));
            $sf->branding = $b;
            $sf->save();
        }
        $this->svc->publishChanges($p);

        return back()->with('success', __('Changes published. Your live page is updated.'));
    }

    public function restorePage(Request $request, int $page, int $version)
    {
        $p = $this->ownPage($request, $page);
        $v = $p->versions()->find($version);
        abort_unless($v, 404);
        $this->svc->restoreVersion($p, $v);

        return back()->with('success', __('That version is in your draft - publish to make it live.'));
    }

    /** Editor preview: the SAME renderer as the public page, on the draft. */
    public function previewPage(Request $request, int $page)
    {
        $p = $this->ownPage($request, $page);
        $sf = $p->storefront;
        $html = app(StorefrontPublicController::class)->renderPageHtml($request, $sf, $p, (array) $p->draft_blocks, true);
        $html = str_replace(['%%SF_CSRF%%', '%%SF_IDEM%%'], [csrf_token(), 'preview'], $html);

        // Editor bridge (preview only, never on the public page):
        // clicking a section tells the editor to select it; the editor
        // answers with a highlight for the current selection.
        $bridge = <<<'HTML'
<script>
document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-bid]');
    if (el && el.getAttribute('data-bid')) parent.postMessage({ sfSelect: el.getAttribute('data-bid') }, '*');
});
window.addEventListener('message', function (e) {
    if (!e.data || !e.data.sfHighlight) return;
    document.querySelectorAll('[data-bid]').forEach(function (el) {
        var on = el.getAttribute('data-bid') === e.data.sfHighlight;
        el.style.outline = on ? '2px solid #411550' : '';
        // Outside the section, not inset: an inset outline touches the
        // hero title, whose text starts flush at the section's left edge.
        // This bridge runs only in the editor preview, so the public
        // page rendering is unaffected.
        el.style.outlineOffset = on ? '3px' : '';
        if (on) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    });
});
</script>
HTML;
        $html = str_contains($html, '</body>') ? str_replace('</body>', $bridge.'</body>', $html) : $html.$bridge;

        return response($html)->header('Content-Type', 'text/html');
    }

    // ------------------------------------------------------------- store settings

    public function settingsPage(Request $request): Response
    {
        $sf = $this->sf($request);
        $b = (array) $sf->branding;

        return Inertia::render('Storefront/Settings', [
            'sf' => $this->view($request, $sf),
            'identity' => [
                'display_name' => (string) ($b['display_name'] ?? ''),
                'logo' => $b['logo'] ?? null,
                'logoUrl' => ! empty($b['logo']) ? '/storage/'.$b['logo'] : null,
                'theme_color' => (string) ($b['theme_color'] ?? '#411550'),
            ],
            'contact' => [
                'phone' => (string) ($b['contact_phone'] ?? ''),
                'whatsapp' => (string) ($b['whatsapp'] ?? ''),
                'facebook' => (string) ($b['facebook'] ?? ''),
                'address' => (string) ($b['address'] ?? ''),
                'return_policy' => (string) ($b['return_policy'] ?? ''),
                'footer_text' => (string) ($b['footer_text'] ?? ''),
            ],
            'tracking' => [
                'pixel_id' => (string) ($b['pixel_id'] ?? ''),
                'ga4_id' => (string) ($b['ga4_id'] ?? ''),
                'capi_token_set' => ! empty($b['capi_token_enc']),
            ],
            'charges' => [
                'delivery_inside' => $sf->deliveryInside(),
                'delivery_outside' => $sf->deliveryOutside(),
            ],
            'presetColors' => StorefrontService::PRESET_COLORS,
            'imageUsageMb' => round($this->svc->imageUsageBytes($sf->business_id) / 1048576, 2),
            'imageQuotaMb' => round($this->svc->imageQuotaBytes() / 1048576, 1),
            'state' => $this->svc->menuState($sf->business_id),
            'domains' => $sf->domains()->orderByDesc('is_primary')->orderBy('id')->get()
                ->map(fn ($d) => ['id' => $d->id, 'domain' => $d->domain, 'status' => $d->status,
                    'isPrimary' => (bool) $d->is_primary, 'txtValue' => $d->txt_token])->all(),
            'reports' => StorefrontReport::where('storefront_id', $sf->id)->latest('id')->take(10)->get()
                ->map(fn ($r) => ['id' => $r->id, 'reason' => $r->reason, 'status' => $r->status,
                    'created' => DhakaTime::fmt($r->created_at, 'd M Y')])->all(),
            'pageConnected' => $this->svc->facebookPageId($sf->business_id) !== null,
        ]);
    }

    public function saveSettings(Request $request)
    {
        $sf = $this->sf($request);
        $section = (string) $request->input('section', '');
        $b = (array) $sf->branding;
        $replacedLogo = null;
        if ($section === 'identity') {
            $data = $request->validate([
                'display_name' => ['required', 'string', 'min:2', 'max:40'],
                'theme_color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
                'logo' => ['nullable', 'string', 'max:300'],
                'remove_logo' => ['nullable', 'boolean'],
            ]);
            // The platform's OWN shop may carry the platform name;
            // view-as into a seller shop gets no exemption.
            if (! $this->ownAdminShop($sf) && $err = $this->svc->storeNameError(trim($data['display_name']))) {
                return back()->with('error', $err);
            }
            if (! empty($data['logo']) && ! $this->ownStoredPath($sf, $data['logo'])) {
                // A logo path is only ever a file this shop uploaded
                // itself; another shop's path would also make a later
                // logo swap delete that shop's file.
                return back()->with('error', __('That logo does not belong to your shop. Upload your logo again.'));
            }
            $b['display_name'] = trim($data['display_name']);
            $b['theme_color'] = $this->svc->ensureContrast($data['theme_color']);
            if (! empty($data['logo'])) {
                $replacedLogo = $b['logo'] ?? null;
                $b['logo'] = $data['logo'];
            } elseif (! empty($data['remove_logo'])) {
                $replacedLogo = $b['logo'] ?? null;
                $b['logo'] = null;
            }
        } elseif ($section === 'contact') {
            $data = $request->validate([
                'phone' => ['nullable', 'string', 'max:20'],
                'whatsapp' => ['nullable', 'string', 'max:20'],
                'facebook' => ['nullable', 'string', 'max:200'],
                'address' => ['nullable', 'string', 'max:300'],
                'return_policy' => ['nullable', 'string', 'max:1000'],
                'footer_text' => ['nullable', 'string', 'max:300'],
            ]);
            $b['contact_phone'] = trim((string) ($data['phone'] ?? ''));
            $b['whatsapp'] = trim((string) ($data['whatsapp'] ?? ''));
            $b['facebook'] = trim((string) ($data['facebook'] ?? ''));
            $b['address'] = trim((string) ($data['address'] ?? ''));
            $b['return_policy'] = trim((string) ($data['return_policy'] ?? ''));
            $b['footer_text'] = trim((string) ($data['footer_text'] ?? ''));
        } elseif ($section === 'tracking') {
            $data = $request->validate([
                'pixel_id' => ['nullable', 'string', 'max:40'],
                'ga4_id' => ['nullable', 'string', 'max:40'],
                'capi_token' => ['nullable', 'string', 'max:500'],
            ]);
            $b['pixel_id'] = trim((string) ($data['pixel_id'] ?? ''));
            $b['ga4_id'] = trim((string) ($data['ga4_id'] ?? ''));
            if (! empty($data['capi_token'])) {
                $b['capi_token_enc'] = Crypt::encryptString(trim($data['capi_token']));
            }
        } elseif ($section === 'ordering' || $section === 'delivery') {
            $data = $request->validate([
                'delivery_inside' => ['required', 'numeric', 'min:0', 'max:10000'],
                'delivery_outside' => ['required', 'numeric', 'min:0', 'max:10000'],
            ]);
            $settings = (array) $sf->settings;
            $settings['delivery_inside'] = (float) $data['delivery_inside'];
            $settings['delivery_outside'] = (float) $data['delivery_outside'];
            $sf->settings = $settings;
        } else {
            return back()->with('error', __('Unknown settings section.'));
        }
        $sf->branding = $b;
        $sf->save();
        // A removed or replaced logo file goes too, not just the row.
        $this->deleteStoredLogo($replacedLogo, $b['logo'] ?? null, (int) $sf->business_id);
        $this->svc->forgetHostCache($sf);

        return back()->with('success', __('Saved.'));
    }

    // ------------------------------------------------------------- door 2: connect website

    /**
     * Store setup wizard entry (owner order 2026-12-07): the only page a
     * new seller can reach until setup is done — build a hosted store,
     * connect WordPress automatically, or connect a Laravel/own website.
     * A seller who already finished setup goes straight to the dashboard.
     */
    public function setup(Request $request)
    {
        $biz = \App\Support\ShopContext::id($request);
        // Always render: a finished seller returns here to add another
        // channel (the Overview buttons link here); bouncing him to
        // the dashboard made those buttons dead.
        $sf = $biz ? $this->svc->ensureFor($biz) : null;
        $key = $biz ? $this->connectionKey($biz) : null;

        return Inertia::render('Storefront/Setup', [
            'shopName' => $sf ? $this->shopName($sf) : (string) (\App\Models\Business::find($biz)?->name ?? ''),
            'sf' => $sf ? $this->view($request, $sf) : [],
            'businessPublicId' => (string) (\App\Models\Business::find($biz)?->public_id ?? ''),
            'apiEndpoint' => url('/api/external/v1/orders'),
            'apiKey' => $key ? ['last4' => (string) $key->last4, 'label' => (string) $key->label,
                'last_used_at' => DhakaTime::fmt($key->last_used_at, 'd M Y, h:i A'), 'webhook_url' => (string) ($key->webhook_url ?? '')] : null,
            'freshKey' => $request->session()->pull('fresh_api_key'),
            'defaultDomainTarget' => (string) config('storefront.cname_target'),
            'domains' => $sf ? $sf->domains()->orderByDesc('is_primary')->orderBy('id')->get()
                ->map(fn ($d) => ['id' => $d->id, 'domain' => $d->domain, 'status' => $d->status,
                    'isPrimary' => (bool) $d->is_primary, 'txtValue' => $d->txt_token])->all() : [],
            // Call Center connect card (owner order 2026-12-08): the
            // option appears right here in setup; whether the seller
            // can use it depends on their pack.
            'callCenter' => [
                'included' => $biz && app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center'),
                'connected' => $biz && \App\Http\Controllers\CallCenterController::pbxConfigured(app(\App\Services\SettingsService::class), $biz),
                'number' => app(\App\Services\Pbx\PbxSettings::class)->trunkNumber(),
            ],
        ]);
    }

    public function connect(Request $request): Response
    {
        $sf = $this->sf($request);
        $biz = $sf->business_id;
        $key = $this->connectionKey($biz);
        $apiOrders = Order::where('business_id', $biz)
            ->where(fn ($q) => $q->where('source', 'WEB')->orWhereNotNull('external_ref'))
            ->latest('id')->take(5)->get()
            ->map(fn ($o) => ['invoice' => $o->invoice_no, 'customer' => $o->customer_name, 'total' => (float) $o->grand_total,
                'status' => $o->status, 'at' => DhakaTime::fmt($o->created_at, 'd M Y, h:i A')])->all();

        return Inertia::render('Storefront/Connect', [
            'sf' => $this->view($request, $sf),
            'endpoint' => url('/api/external/v1/orders'),
            'businessPublicId' => (string) (\App\Models\Business::find($biz)?->public_id ?? ''),
            'apiKey' => $key ? ['last4' => (string) $key->last4, 'label' => (string) $key->label,
                'last_used_at' => DhakaTime::fmt($key->last_used_at, 'd M Y, h:i A'), 'webhook_url' => (string) ($key->webhook_url ?? '')] : null,
            'freshKey' => $request->session()->pull('fresh_api_key'),
            'apiOrders' => $apiOrders,
            'state' => $this->svc->menuState($biz),
            // Website integrations (WooCommerce + custom site kit): the
            // sections fetch their own data from the integrations JSON
            // endpoints; these props only drive the platform chooser's
            // default tab, the per-connection health cards and the
            // WooCommerce status-map visibility.
            'wooState' => \App\Support\ShopContext::id($request) === (int) $biz
                ? app(\App\Http\Controllers\Integrations\WooConnectController::class)->show($request)->getData(true)
                : ['configured' => false],
            'healthConnections' => \App\Models\IntegrationConnection::where('business_id', $biz)
                ->get(['id', 'platform'])
                ->map(fn ($c) => ['id' => (int) $c->id, 'platform' => (string) $c->platform])->all(),
            'topUpUrl' => '/billing',
        ]);
    }

    /** Create or regenerate the connection key. The full key is shown ONCE. */
    public function connectKey(Request $request)
    {
        $sf = $this->sf($request);
        $plain = 'sk_'.Str::random(40);
        // Rotation replaces ONLY the connection key. Scoped keys the
        // seller made in the API keys table belong to other
        // integrations and must survive untouched.
        // The webhook address is not the key: rotation used to drop
        // it off the new key, so the Connect page showed no webhook
        // while updates were still going out.
        $webhookUrl = $this->connectionKey($sf->business_id)?->webhook_url
            ?: \App\Models\IntegrationConnection::where('business_id', $sf->business_id)
                ->where('platform', 'custom')->value('webhook_url');
        \App\Models\ApiKey::where('business_id', $sf->business_id)
            ->where('label', self::CONNECTION_KEY_LABEL)->delete();
        \App\Models\ApiKey::create([
            'business_id' => $sf->business_id,
            'key_hash' => hash('sha256', $plain),
            'last4' => substr($plain, -4),
            'label' => self::CONNECTION_KEY_LABEL,
            // Explicit, not NULL: a NULL scopes column reads as the
            // wildcard, so the website key silently granted anything
            // a future endpoint might check. These five are exactly
            // what a connected website needs (orders in and out,
            // product upsert, stock check).
            'scopes' => ['orders.read', 'orders.write', 'products.read', 'products.write', 'stock.read'],
            'webhook_url' => $webhookUrl,
            'webhook_secret_enc' => Crypt::encryptString(Str::random(32)),
        ]);

        $referer = (string) $request->headers->get('referer', '');
        $target = str_contains($referer, '/storefront/setup') ? '/storefront/setup' : '/storefront/connect';

        return redirect($target)->with('fresh_api_key', $plain)
            ->with('success', __('Your new connection key is ready. Copy it now - it will not be shown in full again.'));
    }

    public function connectWebhook(Request $request)
    {
        $sf = $this->sf($request);
        $data = $request->validate(['webhook_url' => ['nullable', 'string', 'max:500']]);
        $key = $this->connectionKey($sf->business_id);
        if (! $key) {
            return back()->with('error', __('Create your connection key first.'));
        }
        $url = trim((string) ($data['webhook_url'] ?? ''));
        $conn = \App\Models\IntegrationConnection::where('business_id', $sf->business_id)
            ->where('platform', 'custom')->first();
        if ($url === '') {
            // Clearing the address turns updates off everywhere, not
            // just on this key's mirror column.
            if ($conn) {
                $conn->update(['webhook_url' => null, 'status' => 'disabled', 'last_error' => 'You turned updates off.']);
                \App\Models\IntegrationEvent::where('connection_id', $conn->id)->where('direction', 'out')
                    ->whereIn('status', ['received', 'failed'])
                    ->update(['status' => 'skipped', 'error' => 'Updates are turned off for this connection.', 'locked_until' => null]);
            }
            \App\Models\ApiKey::where('business_id', $sf->business_id)->update(['webhook_url' => null]);

            return back()->with('success', __('Webhook address saved.'));
        }
        try {
            $host = \App\Services\Integrations\SafeHttp::validateShape($url);
        } catch (\App\Services\Integrations\UnsafeUrlException $e) {
            return back()->with('error', $e->getMessage());
        }
        // The outbound service sends to the custom CONNECTION, so that
        // row is the one that must be saved (this endpoint used to
        // write only api_keys.webhook_url and no update was ever sent).
        // Same shape WebhookSettingsController::save() writes.
        $conn ??= new \App\Models\IntegrationConnection(
            ['business_id' => $sf->business_id, 'platform' => 'custom', 'status' => 'pending']);
        if (! $conn->webhook_secret_enc) {
            $secret = 'whsec_'.Str::random(40);
            $conn->webhook_secret_enc = $secret;
            $conn->webhook_secret_last4 = substr($secret, -4);
        }
        $changed = $conn->webhook_url !== $url;
        $conn->webhook_url = $url;
        $conn->site_url = $conn->site_url ?: 'https://'.$host;
        if ($changed || $conn->status === 'pending') {
            $conn->status = 'active';
            $conn->failure_count = 0;
            $conn->last_error = null;
        }
        $conn->save();
        \App\Models\ApiKey::where('business_id', $sf->business_id)->update(['webhook_url' => $url]);

        return back()->with('success', __('Webhook address saved.'));
    }

    /** A test order through the same intake the seller's website uses. */
    public function connectTestOrder(Request $request)
    {
        $sf = $this->sf($request);
        if ($request->input('simulate_error')) {
            // The design's "wrong key" preview: a real server error,
            // and NO order is created.
            return back()->with('error', __('The test request was rejected: the connection key did not match. Check your key and try again.'));
        }
        if (! $this->connectionKey($sf->business_id)) {
            return back()->with('error', __('Create your connection key first, then test your website.'));
        }
        $product = Product::where('business_id', $sf->business_id)->where('is_active', true)->first();
        try {
            $order = app(\App\Services\OrderService::class)->create($sf->business_id, [
                'customer_name' => 'Test Customer',
                'customer_phone' => '01700000000',
                'customer_address' => 'Test address, Dhaka',
                'district' => 'Dhaka',
                'source' => 'WEB',
                'site' => 'Connect Website test',
                'status' => 'Pending',
                // Unique per press: a fixed ref died on the unique
                // (business_id, external_ref) index on the second test.
                'external_ref' => 'connect-test-'.Str::random(16),
                'delivery_note' => 'Test order from Storefront → Connect Website. Cancel it any time.',
                'items' => [[
                    'product_id' => $product?->id,
                    'name' => $product?->name ?? 'Test item',
                    'qty' => 1,
                    'price' => $product ? $product->effectivePrice() : 100,
                ]],
            ], $request->user(), 'External API');
        } catch (\App\Exceptions\InsufficientTokensException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Test order created: :invoice. It is in your Orders list like a real website order.', ['invoice' => $order->invoice_no]));
    }
}
