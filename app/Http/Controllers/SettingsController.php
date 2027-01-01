<?php

namespace App\Http\Controllers;

use App\Support\DhakaTime;
use App\Models\DeletionLog;
use App\Models\MessageTemplate;
use App\Models\OrderSource;
use App\Services\SettingsService;
use App\Services\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    /** Source codes the system itself writes; rename/hide only, never delete. */
    public const SYSTEM_SOURCE_CODES = ['FB', 'WEB', 'DIRECT', 'POS', 'UNKNOWN', 'INSTAGRAM', 'TIKTOK', 'WHATSAPP', 'EXCHANGE', 'MESSENGER', 'INCOMPLETE_ORDER', 'UPSALE'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly TotpService $totp,
    ) {}

    public function index(Request $request): Response
    {
        // Shop scope resolves through ShopContext (ধাপ ৩): a seller
        // sees his own shop; a platform admin inside view-as-seller
        // sees the VIEWED shop and works in it with full power (owner
        // rule 2026-12-10). Only the PLATFORM's own surfaces below
        // (Meta connection, provider keys, platform gateway, packs)
        // stay out of a viewed shop - they were never the shop's.
        $biz = \App\Support\ShopContext::id($request);
        $isPlatform = (bool) ($request->user()?->is_platform_admin);
        $viewing = \App\Support\ShopContext::isViewMode($request);

        // Settings Home is computed from the shop's REAL state — the
        // checklist and cards must never show hardcoded prototype copy.
        // Batch/reuse per-shop collections to prevent N+1 queries (Q9-002).
        $shopName = $this->settings->shopName($biz);
        $shopMobile = $this->settings->shopContact($biz, 'mobile');
        $shopAddress = $this->settings->shopContact($biz, 'address');
        $profileFilled = trim($shopName) !== ''
            && trim($shopMobile) !== ''
            && trim($shopAddress) !== '';

        $courierMethods = $biz > 0
            ? \App\Models\CourierMethod::where('business_id', $biz)->with('pickupStores')->orderBy('name')->get()
            : collect();
        $courierOn = $courierMethods->contains(fn ($m) => (bool) $m->is_active);

        $legacyBiz = (int) $this->settings->get('channels.business_id', 0);
        $activeChannelConns = $biz > 0
            ? \App\Models\ChannelConnection::where('business_id', $biz)
                ->where('status', '!=', 'disconnected')
                ->get(['channel', 'status', 'token_enc', 'meta'])
            : collect();
        $ownRow = fn (string $ch) => $activeChannelConns->contains(
            fn ($c) => $c->channel === $ch && $c->token_enc !== null
        );
        $legacyOn = fn (string $ch) => ! empty(((array) $this->settings->get("channels.{$ch}", []))['token_enc'])
            && ($biz <= 0 || $biz === $legacyBiz);
        $waAccLatest = ($biz > 0 && \App\Services\Ai\SchemaGuard::hasTable('whatsapp_accounts'))
            ? \App\Models\WhatsAppAccount::forBusiness($biz)->latest('id')->first()
            : null;
        $waDirectOn = $waAccLatest !== null && $waAccLatest->status === 'connected';
        $fbZernioOn = $activeChannelConns->contains(
            fn ($c) => $c->channel === \App\Services\ZernioService::CHANNEL
                && strtolower((string) (($c->meta ?? [])['platform'] ?? 'facebook')) !== 'tiktok'
                && strtolower((string) (($c->meta ?? [])['platform'] ?? 'facebook')) !== 'instagram'
        );
        $tiktokOn = $activeChannelConns->contains(
            fn ($c) => $c->channel === 'tiktok'
                || ($c->channel === \App\Services\ZernioService::CHANNEL
                    && strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'tiktok')
        );
        $fbOn = $ownRow('facebook') || $legacyOn('facebook') || $fbZernioOn;
        $waOn = $ownRow('whatsapp') || $legacyOn('whatsapp') || $waDirectOn;
        $igOn = $ownRow('instagram') || $legacyOn('instagram');
        $apiKey = $biz > 0 ? \App\Models\ApiKey::where('business_id', $biz)->latest('id')->first() : null;
        $wooConn = $biz > 0 ? \App\Models\IntegrationConnection::forBusiness($biz)->where('platform', 'woo')->first() : null;
        $wooSummary = $wooConn ? [
            'status' => app(\App\Services\Integrations\IntegrationHost::class)->effectiveStatus($wooConn->status, $biz),
            'site_url' => $wooConn->site_url,
            'last_event_at' => $wooConn->last_event_at ? DhakaTime::fmt($wooConn->last_event_at, 'd M Y, h:i A') : null,
        ] : null;
        $gw = $biz > 0 ? app(\App\Services\PaymentGatewayService::class)->view($biz, false) : null;
        $gatewayOn = $gw !== null && (($gw['bkash_enabled'] && $gw['bkash_number'] !== '') || ($gw['nagad_enabled'] && $gw['nagad_number'] !== '')
            || ($gw['rocket_enabled'] && $gw['rocket_number'] !== '') || $gw['ssl_enabled'] || $gw['shurjo_enabled']);
        $connCount = (int) $courierOn + (int) $fbOn + (int) $waOn + (int) $igOn + (int) ($apiKey !== null || $wooConn !== null) + (int) $gatewayOn;

        $orderSources = $biz > 0
            ? OrderSource::where('business_id', $biz)->orderBy('sort')->get(['id', 'code', 'label', 'is_visible'])
            : collect();
        $visibleSources = $orderSources->where('is_visible', true)->count();
        $sourceOrderCounts = $biz > 0 && $orderSources->isNotEmpty()
            ? \App\Models\Order::where('business_id', $biz)
                ->selectRaw('source, COUNT(*) as cnt')
                ->groupBy('source')
                ->pluck('cnt', 'source')
            : collect();

        $shopProducts = $biz > 0
            ? \App\Models\Product::where('business_id', $biz)->orderBy('name')->get(['id', 'name', 'sku', 'price', 'offer_price', 'offer_starts_at', 'offer_ends_at', 'max_discount_pct'])
            : collect();
        $msgTemplates = $biz > 0
            ? MessageTemplate::where('business_id', $biz)->whereIn('key', ['reminder', 'advance', 'pos_due_reminder'])->pluck('body', 'key')
            : collect();
        $pixelView = $biz > 0 ? app(\App\Services\PixelService::class)->view($biz) : null;
        $isPlatformMode = $isPlatform && ! $viewing;
        $adsConnectionsPayload = ($biz > 0 && ! $isPlatformMode) ? (function () use ($biz) {
            $adsSvc = app(\App\Services\MetaAdsService::class);

            return [
                'meta' => $adsSvc->config($biz),
                'tiktok' => $adsSvc->platformConfig($biz, 'tiktok'),
                'google' => $adsSvc->platformConfig($biz, 'google'),
            ];
        })() : null;

        $autonomy = app(\App\Services\RuleBrainService::class)->autonomy($biz > 0 ? $biz : null);
        $anyAuto = collect(['facebook', 'whatsapp', 'instagram', 'tiktok', 'comment'])
            ->contains(fn ($ch) => in_array($autonomy[$ch] ?? 'draft', ['auto', 'full_auto'], true));
        $primaryMode = in_array('full_auto', [$autonomy['facebook'] ?? '', $autonomy['tiktok'] ?? '', $autonomy['whatsapp'] ?? '', $autonomy['instagram'] ?? ''], true)
            ? 'full_auto'
            : ($autonomy['facebook'] ?? 'draft');
        $aiModeLabel = [
            'full_auto' => 'Full auto on',
            'auto' => 'Auto reply on',
            'draft' => 'Draft only',
            'off' => 'Auto reply off',
        ][$primaryMode] ?? 'Draft only';
        $totpOn = $this->totp->enabled();
        $homeStats = [
            'checks' => [
                ['label' => 'Business profile filled', 'done' => $profileFilled],
                ['label' => 'At least one courier connected', 'done' => $courierOn],
                ['label' => 'Facebook Page connected', 'done' => $fbOn],
                ['label' => 'WhatsApp connected', 'done' => $waOn],
                ['label' => 'Order sources set up', 'done' => $visibleSources > 0],
                ['label' => 'AI reply level chosen', 'done' => ! empty((array) $this->settings->bizGet($biz, "ai.{$biz}.autonomy", 'ai.autonomy', []))],
            ],
            'cards' => [
                ['label' => 'Business Settings', 'value' => $profileFilled ? 'Profile complete' : 'Profile incomplete', 'pill' => $profileFilled ? 'green' : 'amber'],
                ['label' => 'API Connection', 'value' => __(':count of 6 connected', ['count' => $connCount]), 'pill' => $connCount >= 6 ? 'green' : 'amber'],
                ['label' => 'Calls & Orders', 'value' => __(':count sources active', ['count' => $visibleSources]), 'pill' => $visibleSources > 0 ? 'green' : 'amber'],
                ['label' => 'AI & Auto Reply', 'value' => $aiModeLabel, 'pill' => $anyAuto ? 'green' : 'amber'],
                ['label' => 'Security & Records', 'value' => $totpOn ? 'Two-factor on' : 'Two-factor off', 'pill' => $totpOn ? 'green' : 'amber'],
            ],
        ];

        $requestedGroup = (string) $request->query('group', 'home');
        if (! $isPlatform && in_array($requestedGroup, ['packages', 'platform_ai', 'platform_branding', 'platform_landing', 'platform_services', 'platform_features'], true)) {
            abort(403);
        }

        return Inertia::render('Settings/Index', [
            'home' => $homeStats,
            // False for a platform admin outside view-as: platform settings
            // must never stack seller shop forms (scalenow-admin) on top of
            // platform forms.
            'hasShop' => ! $isPlatformMode && $biz > 0,
            'callCenterAccess' => [
                'has_pack' => $isPlatform || ($biz > 0 && app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center')),
                'can_manage' => $isPlatform || ($request->user() !== null && \App\Support\RouteRegistry::isOwnerLevel($request->user())),
            ],
            'integration' => [
                'endpoint' => url('/api/external/v1/orders'),
                'api_key' => $apiKey ? ['last4' => (string) $apiKey->last4, 'label' => (string) $apiKey->label, 'last_used_at' => DhakaTime::fmt($apiKey->last_used_at, 'd M Y, h:i A')] : null,
            ],
            // The WooCommerce connection's own truth for the Website
            // Integration tab (23b): null when the shop has no Woo
            // connection row at all.
            'woo' => $wooSummary,
            'pixel' => $pixelView,
            'adsConnections' => $adsConnectionsPayload,
            // An unknown group used to leave the page with the
            // Settings Dashboard heading and a BLANK body (the JSX
            // heading falls back to the first group, no panel
            // matches the bad id). Unknown means home; groups this
            // user may not open (packages/platform/staff) are
            // normalised again in the JSX, which knows its groups.
            'group' => match ($g = $request->query('group', 'home')) {
                'courier' => 'api',
                'templates' => 'calls',
                'home', 'business', 'api', 'gateway', 'pbx', 'calls', 'ai', 'security', 'features', 'staff',
                'packages', 'platform_branding', 'platform_landing', 'platform_services', 'platform_ai', 'platform_features' => $g,
                default => 'home',
            },
            'sharedMetaApp' => ($biz > 0 && ! $isPlatformMode) ? (function () use ($biz, $waAccLatest) {
                $appId = trim((string) $this->settings->get("channels.{$biz}.meta_app_id", ''));
                $secretEnc = (string) $this->settings->get("channels.{$biz}.meta_app_secret_enc", '');
                $secretPlain = $secretEnc !== '' ? (string) (\App\Services\MetaGraphService::decrypt($secretEnc) ?? '') : '';
                if ($appId === '' || $secretPlain === '') {
                    $waAcc = $waAccLatest;
                    if ($appId === '' && $waAcc && ! empty($waAcc->app_id)) {
                        $appId = (string) $waAcc->app_id;
                    }
                    if ($secretPlain === '' && $waAcc) {
                        $secretPlain = (string) rescue(fn () => (string) ($waAcc->app_secret_enc ?? ''), '', false);
                    }
                }

                return [
                    'app_id' => $appId,
                    'app_secret_set' => $secretPlain !== '',
                    'app_secret_last4' => $secretPlain !== '' ? substr($secretPlain, -4) : null,
                ];
            })() : null,
            'adminSellersMenus' => $isPlatformMode
                ? \App\Models\Business::where(function ($q) {
                    $q->whereNull('public_id')->orWhere('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP);
                })->orderBy('name')->get(['id', 'name', 'public_id', 'status'])->map(fn ($b) => [
                    'id' => (int) $b->id,
                    'name' => (string) $b->name,
                    'public_id' => (string) ($b->public_id ?? ''),
                    'status' => (string) ($b->status ?? 'approved'),
                    'hidden' => array_values(array_diff(
                        (array) $this->settings->get("business.{$b->id}.hidden_menus", []),
                        ['Dashboard', 'Settings']
                    )),
                ])->all()
                : null,
            // A deep link may name the tab too (?group=api&tab=website -
            // the Ads pages' Pixel settings button used to land on the
            // Courier tab and leave the seller hunting). The JSX only
            // honours a tab the opened group actually has.
            'initialTab' => is_string($request->query('tab'))
                ? $request->query('tab')
                : ($request->query('group') === 'templates' ? 'templates' : null),
            'couriers' => [
                'methods' => $courierMethods
                    // Owner rule 2026-12-10: no view-as redaction -
                    // the admin inside a shop gets the shop owner's
                    // own view (masked secrets, visible plain values),
                    // so he can configure the shop's couriers for real.
                    ->map(fn ($m) => \App\Http\Controllers\CourierSettingsController::methodView($m, false))->all(),
                'rules' => \App\Models\CourierAssignmentRule::where('business_id', $biz)->with('method')->orderBy('priority')->get()
                    ->map(fn ($r) => ['id' => $r->id, 'scope' => $r->scope, 'product_id' => $r->product_id, 'category' => $r->category, 'district' => $r->district, 'area' => $r->area, 'method_id' => $r->courier_method_id, 'method_label' => $r->method?->label(), 'priority' => $r->priority])->all(),
                'products' => $shopProducts->all(),
            ],
            'autoApprove' => [
                'enabled' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.auto_approve_enabled", 'orders.auto_approve_enabled', true),
                'threshold' => (int) $this->settings->bizGet($biz, "orders.{$biz}.auto_approve_threshold", 'orders.auto_approve_threshold', 60),
            ],
            'orderArchive' => $biz > 0
                ? app(\App\Services\OrderArchiveService::class)->config($biz)
                : ['enabled' => true, 'days' => 30],
            'whatsappDirect' => $biz > 0 ? (function () use ($biz) {
                $enabled = app(\App\Services\Ai\SellerAiSettingsService::class)->whatsappDirectEnabled($biz);
                $connSvc = app(\App\Services\WhatsApp\WhatsAppConnectionService::class);
                $tplSvc = app(\App\Services\WhatsApp\WhatsAppTemplateService::class);
                $acc = $enabled ? $connSvc->forBusiness($biz) : null;

                return [
                    'enabled' => $enabled,
                    'account' => $connSvc->safeSummary($acc),
                    'templates' => $enabled ? $tplSvc->listForBusiness($biz, $acc) : [],
                    'purposes' => \App\Services\WhatsApp\WhatsAppTemplateService::PURPOSES,
                    'param_sources' => \App\Services\WhatsApp\WhatsAppTemplateService::PARAM_SOURCES,
                    'meta_templates_url' => (string) config('whatsapp.meta_urls.whatsapp_manager_templates', ''),
                ];
            })() : ['enabled' => false, 'account' => null, 'templates' => []],
            'ai' => [
                'rules' => \App\Models\AiRule::where('business_id', $biz)->orderBy('id')->get()
                    ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'trigger_type' => $r->trigger_type, 'match_text' => $r->match_text, 'action' => $r->action, 'reply_template' => $r->reply_template, 'channel' => $r->channel, 'active' => (bool) $r->active])->all(),
                'autonomy' => (function () use ($biz, $autonomy) {
                    $base = $autonomy;
                    if ($biz > 0 && \App\Services\Ai\SchemaGuard::hasTable('seller_settings') && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'channel_modes_json')) {
                        $ssRow = \App\Models\SellerSetting::where('business_id', $biz)->first(['ai_mode', 'channel_modes_json']);
                        if ($ssRow) {
                            $cm = is_array($ssRow->channel_modes_json) ? $ssRow->channel_modes_json : [];
                            foreach (['facebook', 'whatsapp', 'instagram', 'tiktok', 'comment'] as $chKey) {
                                if (isset($cm[$chKey]) && in_array($cm[$chKey], ['off', 'draft', 'auto', 'full_auto'], true)) {
                                    $base[$chKey] = $cm[$chKey];
                                }
                            }
                            if (empty($cm['facebook']) && in_array((string) $ssRow->ai_mode, ['off', 'draft', 'auto', 'full_auto'], true)) {
                                $base['facebook'] = (string) $ssRow->ai_mode;
                            }
                        }
                    }

                    return $base;
                })(),
                'talker' => app(\App\Services\AiTalkerService::class)->config(),
                // The provider form (model + API keys) is the platform's:
                // only a platform admin outside view-as may edit it. A
                // seller sees it read-only - their own AI behaviour
                // (levels, negotiation, behaviour) is namespaced to
                // their shop and fully theirs to save.
                'talkerEditable' => $isPlatform && ! $viewing,
                'behavior' => $biz > 0
                    ? (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', [])
                    : (array) $this->settings->get('ai.behavior', []),
                'working_hours' => $biz > 0
                    ? (string) $this->settings->bizGet($biz, "ai.{$biz}.working_hours", 'ai.working_hours', '24/7')
                    : (string) $this->settings->get('ai.working_hours', '24/7'),
                'default_product_mode' => $biz > 0
                    ? (string) $this->settings->get("ai.{$biz}.default_product_mode", 'auto_single')
                    : 'auto_single',
                'default_product_id' => $biz > 0
                    ? ($this->settings->get("ai.{$biz}.default_product_id", null) ? (int) $this->settings->get("ai.{$biz}.default_product_id") : null)
                    : null,
                'negotiation' => app(\App\Services\NegotiationService::class)->config($biz > 0 ? $biz : null),
                'knowledge' => \App\Models\KnowledgeEntry::where('business_id', $biz)->orderBy('id')->get(['id', 'title', 'body'])->all(),
                'training' => $biz > 0 ? $this->trainingData($biz) : null,
                'seller_settings' => $biz > 0 ? $this->sellerAiSettingsPayload($biz) : null,
                'policies' => $biz > 0 ? $this->policiesPayload($biz) : [],
                'post_mappings' => $biz > 0 ? $this->postMappingsPayload($biz) : [],
                'products' => $biz > 0
                    ? $shopProducts->take(200)->map(fn ($p) => [
                        'id' => (int) $p->id,
                        'name' => (string) $p->name,
                        'sku' => (string) ($p->sku ?? ''),
                        'price' => (float) $p->price,
                        'effective_price' => (float) $p->effectivePrice(),
                        'max_discount_pct' => $p->max_discount_pct !== null ? (int) $p->max_discount_pct : null,
                    ])->values()->all()
                    : [],
                'proposals' => \App\Models\AiRuleProposal::where('business_id', $biz)
                    ->when(
                        \App\Services\Ai\SchemaGuard::hasColumn('ai_rule_proposals', 'dismissed_at'),
                        fn ($q) => $q->whereNull('dismissed_at')
                    )
                    ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('id')->get()
                    ->map(fn ($p) => ['id' => $p->id, 'title' => $p->title, 'detail' => $p->detail, 'status' => $p->status,
                        // A proposal is actionable only when approving
                        // it applies a real rule change; staff-edit
                        // records are notes, and the UI labels them so
                        // (Hunt Y2-7).
                        'actionable' => ! empty($p->rule_data['new_rule']) || ! empty($p->rule_data['edit_rule_match'])])->all(),
            ],
            // Staff & Roles group (ধাপ ৪): staff logins and seller-
            // defined roles live here now, not in HRM. Null for
            // platform admins and anyone without a shop.
            'staffRoles' => app(\App\Http\Controllers\StaffRolesController::class)->pageData($request),
            'totpEnabled' => $this->totp->enabled(),
            'totpEnrolled' => (bool) $request->user()?->hasTotpEnabled(),
            // Device Approvals: the shop's switch plus its device
            // lists. Only the owner (or a platform admin inside
            // view-as) manages devices - staff never see the lists,
            // so nobody can approve their own new device.
            'devices' => $this->deviceApprovalsData($request, $biz),
            'isPlatform' => (bool) ($request->user()?->is_platform_admin),
            // Platform-dynamic Settings (2026-12-19): the six admin
            // sections {branding, landing, sms_otp, courier_platform,
            // call_center_pricing, ai_limits}, platform admins ONLY
            // (null for every seller; an admin inside view-as keeps
            // full power, owner rule 2026-12-10). The SMS api key is
            // never in here - api_key '' + api_key_set/last4/masked.
            'platformDynamic' => $isPlatform
                ? app(\App\Services\PlatformDynamicSettings::class)->adminView() : null,
            'aiAnalytics' => $isPlatformMode
                ? app(\App\Services\AiTalkerService::class)->analytics() : null,
            'aiPoolData' => $isPlatformMode
                ? app(\App\Services\Ai\GeminiPoolAnalyticsService::class)->dashboardData() : null,
            // Zernio transport card (API Connection -> Messaging Channels):
            // platform admins only (outside view-as-seller); omitted completely
            // from seller Inertia props so zero "zernio" key ever reaches sellers.
            ...($isPlatformMode
                ? ['zernio' => app(\App\Services\ZernioService::class)->adminView()]
                : []),
            // Payment Gateway: seller scope only for shops (not platform_admin mode).
            'paymentGateway' => $isPlatformMode ? null : $gw,
            // The platform scope is a platform surface: it never
            // renders inside a viewed shop (ধাপ ৩).
            'platformPaymentGateway' => $isPlatformMode
                ? app(\App\Services\PaymentGatewayService::class)->view(null) : null,
            // The Meta connection is the PLATFORM's single connection,
            // not the shop's: its values (the verify token above all)
            // are shared with platform admins only. Sellers receive the
            // same shape, empty, so the tab still renders. The secret
            // VALUE is never shared with anyone — only app_secret_set.
            // In view-as-seller the channels block takes the empty
            // (seller) shape: the Meta connection is the PLATFORM's
            // own surface and must not render inside a viewed shop.
            'channels' => (function () use ($isPlatform, $viewing) {
                $rawMetaSecret = ($isPlatform && ! $viewing)
                    ? (string) (\App\Services\MetaGraphService::decrypt($this->settings->get('meta.app_secret_enc')) ?? '')
                    : '';

                return [
                    'webhook_url' => url('/api/webhooks/meta'),
                    'verify_token' => $isPlatform && ! $viewing ? (string) $this->settings->get('meta.verify_token', '') : '',
                    'app_id' => $isPlatform && ! $viewing ? (string) $this->settings->get('meta.app_id', '') : '',
                    'app_secret_set' => $rawMetaSecret !== '',
                    'app_secret_last4' => $rawMetaSecret !== '' ? substr($rawMetaSecret, -4) : null,
                    'facebook' => $isPlatform && ! $viewing ? $this->channelView('facebook', ['page_name']) : $this->emptyChannelView(['page_name']),
                    'whatsapp' => $isPlatform && ! $viewing ? $this->channelView('whatsapp', ['waba_id', 'phone_number']) : $this->emptyChannelView(['waba_id', 'phone_number']),
                    'instagram' => $isPlatform && ! $viewing ? $this->channelView('instagram', ['username']) : $this->emptyChannelView(['username']),
                ];
            })(),
            // ধাপ ৫: the shop's OWN channel connections (token-free
            // view: set-flag + last4 only; in view-as the last4 is
            // redacted too). Null when there is no shop in scope (a
            // platform admin outside view-as), which is how the page
            // knows to show the platform Meta form instead.
            'myChannels' => $isPlatformMode ? null : app(\App\Services\ChannelConnectionService::class)->viewFor($biz, $viewing),
            'channelsPlatform' => $isPlatformMode,
            'packagesData' => ($request->user()?->is_platform_admin && ! $viewing) ? (function () {
                $sellerIds = \App\Services\PlatformHomeService::sellerIds();
                $packSellerCounts = \App\Models\BusinessWallet::whereIn('business_id', $sellerIds)
                    ->whereNotNull('pack_id')
                    ->selectRaw('pack_id, COUNT(*) as cnt')
                    ->groupBy('pack_id')
                    ->pluck('cnt', 'pack_id');

                return [
                    'packs' => \App\Models\PointPack::orderBy('sort')->orderBy('id')->get()->map(fn ($p) => [
                        'id' => $p->id, 'name' => $p->name, 'price_bdt' => (float) $p->price_bdt, 'credits' => (int) $p->credits,
                        'validity_type' => $p->validity_type, 'validity_days' => $p->effectiveValidityDays(),
                        'rate' => round($p->rate(), 2), 'active' => (bool) $p->is_active,
                        'features' => array_values($p->features ?? []), 'feature_labels' => $p->featureLabels(),
                        'custom_features' => (string) ($p->custom_features ?? ''),
                        'custom_feature_lines' => $p->customFeatureLines(),
                        // Seller wallets only - the admin's own shop is not a seller.
                        'sellers' => (int) ($packSellerCounts[$p->id] ?? 0),
                    ])->all(),
                    'pricing' => [
                        'points_per_order' => app(\App\Services\TokenService::class)->pointsPerOrder(),
                        'onboarding_fee_bdt' => (float) app(\App\Services\SettingsService::class)->get('pricing.onboarding_fee_bdt', 1000),
                        'onboarding_fee_enabled' => (bool) app(\App\Services\SettingsService::class)->get('pricing.onboarding_fee_enabled', true),
                        'low_balance_threshold' => app(\App\Services\TokenService::class)->lowThreshold(),
                        'payment_instructions' => app(\App\Services\TokenService::class)->paymentInstructions(),
                        'enforcement_enabled' => app(\App\Services\TokenService::class)->enforcementOn(),
                    ],
                    'registration' => [
                        'verify_enabled' => app(\App\Services\RegistrationVerificationService::class)->enabled(),
                        'verify_channel' => app(\App\Services\RegistrationVerificationService::class)->channel(),
                    ],
                ];
            })() : null,
            'm2' => [
                'business' => [
                    'name' => $shopName,
                    'mobile' => $shopMobile,
                    'address' => $shopAddress,
                    'invoice_slug' => (string) $this->settings->bizGet($biz, "business.{$biz}.invoice_slug", 'business.invoice_slug', 'OB'),
                    'default_delivery_cost' => (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60),
                    // The chat summary's outside-Dhaka charge (brain
                    // fix batch 13): its own setting since this batch —
                    // before it the figure was hardcoded in the brain.
                    'default_delivery_cost_outside' => (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120),
                    'owner_name' => (string) $this->settings->get("business.{$biz}.owner_name", ''),
                    'email' => (string) $this->settings->get("business.{$biz}.email", ''),
                    'category' => (string) $this->settings->get("business.{$biz}.category", 'Fashion & Lifestyle'),
                    'website' => (string) $this->settings->get("business.{$biz}.website", ''),
                    'currency' => (string) $this->settings->get("business.{$biz}.currency", 'BDT'),
                    'timezone' => (string) $this->settings->get("business.{$biz}.timezone", 'Asia/Dhaka'),
                    'language' => (string) $this->settings->get("business.{$biz}.language", 'English'),
                    'facebook_page' => (string) $this->settings->get("business.{$biz}.facebook_page", ''),
                ],
                'features_menu' => [
                    'hidden' => array_values((array) $this->settings->get("business.{$biz}.hidden_menus", [])),
                ],
                // Merchant Profile: the shop's own verification details,
                // stored per business like the profile above (the tab
                // previously showed hard-coded stub values to every shop).
                'merchant' => [
                    'trade_licence' => (string) $this->settings->get("business.{$biz}.merchant_trade_licence", ''),
                    'tin' => (string) $this->settings->get("business.{$biz}.merchant_tin", ''),
                    'bank_account_name' => (string) $this->settings->get("business.{$biz}.merchant_bank_account_name", ''),
                    'bank_branch' => (string) $this->settings->get("business.{$biz}.merchant_bank_branch", ''),
                    'account_number' => (string) $this->settings->get("business.{$biz}.merchant_account_number", ''),
                ],
                'sources' => $orderSources
                    ->map(fn ($s) => [
                        'id' => $s->id, 'code' => $s->code, 'label' => $s->label,
                        'is_visible' => (bool) $s->is_visible,
                        'is_system' => in_array($s->code, self::SYSTEM_SOURCE_CODES, true),
                        'order_count' => (int) ($sourceOrderCounts[$s->code] ?? 0),
                    ])->all(),
                'templates' => [
                    'reminder' => (string) ($msgTemplates['reminder'] ?? ''),
                    'advance' => (string) ($msgTemplates['advance'] ?? ''),
                    'pos_due_reminder' => (string) ($msgTemplates['pos_due_reminder'] ?? ''),
                    'invoice_template' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.template", 'invoice.template', 'a4'),
                    'slip_template' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.slip_template", 'invoice.slip_template', 'a4'),
                    'shipping_label_template' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.shipping_label_template", 'invoice.shipping_label_template', 'label'),
                    'purchase_voucher_template' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.purchase_voucher_template", 'invoice.purchase_voucher_template', 'a4'),
                    'invoice_show_sku' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.show_sku", 'invoice.show_sku', true),
                    'invoice_show_logo' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.show_logo", 'invoice.show_logo', true),
                    'invoice_show_phone' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.show_phone", 'invoice.show_phone', true),
                    'invoice_show_barcode' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.show_barcode", 'invoice.show_barcode', true),
                    'invoice_header_note' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.header_note", 'invoice.header_note', ''),
                    'invoice_footer_note' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.footer_note", 'invoice.footer_note', ''),
                    'label_show_items' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.label_show_items", 'invoice.label_show_items', true),
                    'label_show_cod' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.label_show_cod", 'invoice.label_show_cod', true),
                    'label_show_phone' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.label_show_phone", 'invoice.label_show_phone', true),
                    'label_footer_note' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.label_footer_note", 'invoice.label_footer_note', ''),
                    'voucher_footer_note' => (string) $this->settings->bizGet($biz, "invoice.{$biz}.voucher_footer_note", 'invoice.voucher_footer_note', ''),
                ],
                'advanced' => [
                    'invoice_show_sku' => (bool) $this->settings->bizGet($biz, "invoice.{$biz}.show_sku", 'invoice.show_sku', true),
                    'default_source' => (string) $this->settings->bizGet($biz, "orders.{$biz}.default_source", 'orders.default_source', ''),
                    'auto_call_enabled' => (bool) $this->settings->bizGet($biz, "autocall.{$biz}.enabled", 'autocall.enabled', false),
                ],
                // App Integration cards: status read from the same real
                // connection the linked settings tab edits.
                'integrations' => [
                    'woo' => $wooSummary,
                    'couriers_active' => $courierMethods->where('is_active', true)->count(),
                    'couriers_total' => $courierMethods->count(),
                    'facebook' => $fbOn, 'whatsapp' => $waOn, 'instagram' => $igOn,
                    'tiktok' => $tiktokOn,
                    'sms_has_key' => (bool) $this->settings->get('marketing.' . $biz . '.sms_api_key_enc'),
                    'sms_channel_mode' => app(\App\Services\SmsService::class)->channelMode($biz),
                    'sms_mode' => (string) $this->settings->get('marketing.' . $biz . '.sms_mode', 'demo'),
                    'sms_balance' => app(\App\Services\SmsService::class)->balance($biz),
                    'gateway' => $gatewayOn,
                    'api_key' => $apiKey !== null,
                    'ads_meta' => (bool) ($adsConnectionsPayload['meta']['connected'] ?? false),
                    'ads_tiktok' => (bool) ($adsConnectionsPayload['tiktok']['connected'] ?? false),
                    'ads_google' => (bool) ($adsConnectionsPayload['google']['connected'] ?? false),
                    'pixel_count' => $pixelView ? collect($pixelView)->filter(fn ($p) => is_array($p) && ! empty($p['id']))->count() : 0,
                ],
                'inventory' => [
                    'branch_stock_enabled' => (bool) $this->settings->bizGet($biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', false),
                    'warehouse_cartons' => (bool) $this->settings->bizGet($biz, "inventory.{$biz}.warehouse_cartons", 'inventory.warehouse_cartons', false),
                    'stock_management_disabled' => (bool) $this->settings->bizGet($biz, "inventory.{$biz}.stock_management_disabled", 'inventory.stock_management_disabled', false),
                    'valuation' => (string) $this->settings->bizGet($biz, "inventory.{$biz}.valuation", 'inventory.valuation', 'average_cost'),
                ],
                'finance' => [
                    'daily_closing' => (bool) $this->settings->get('finance.' . $biz . '.daily_closing', false),
                    'advance_account_id' => (int) ($this->settings->get('finance.' . $biz . '.advance_account_id', 0) ?: 0),
                    'accounts' => \App\Models\FinanceAccount::where('business_id', $biz)->where('active', true)
                        ->orderBy('id')->get(['id', 'name'])->map(fn ($a) => ['id' => $a->id, 'name' => $a->name])->all(),
                ],
                'marketing_sms' => (function () use ($biz) {
                    $smsSvc = app(\App\Services\SmsService::class);
                    $walletSvc = app(\App\Services\Sms\SmsWalletService::class);
                    $channelMode = $smsSvc->channelMode($biz);
                    $isPlatformMode = $channelMode === 'platform';
                    $ratePaisa = $walletSvc->platformRatePaisa();
                    $walletSummary = $walletSvc->summary($biz);
                    $ownEnc = (string) $this->settings->get('marketing.' . $biz . '.sms_api_key_enc', '');
                    $ownLast4 = $ownEnc !== '' ? (string) rescue(fn () => substr(\Illuminate\Support\Facades\Crypt::decryptString($ownEnc), -4), '', false) : '';
                    $whEnc = (string) $this->settings->get('marketing.' . $biz . '.sms_webhook_secret_enc', '');
                    $whLast4 = $whEnc !== '' ? (string) rescue(fn () => substr(\Illuminate\Support\Facades\Crypt::decryptString($whEnc), -4), '', false) : '';

                    return [
                        'channel_mode' => $channelMode,
                        'rate' => $smsSvc->rate($biz),
                        'platform_rate_paisa' => $ratePaisa,
                        'platform_rate_configured' => $ratePaisa > 0,
                        'cap_day' => (int) $this->settings->get('marketing.' . $biz . '.cap_day', 1),
                        'cap_week' => (int) $this->settings->get('marketing.' . $biz . '.cap_week', 3),
                        'balance' => round($walletSummary['available_paisa'] / 100, 2),
                        'wallet_summary' => $walletSummary,
                        // Never expose internal provider name/status/ID when in Scalenow SMS mode.
                        'provider' => $isPlatformMode ? '' : (string) $this->settings->get('marketing.' . $biz . '.sms_provider', 'nishchit'),
                        'mode' => $isPlatformMode ? 'platform' : (string) $this->settings->get('marketing.' . $biz . '.sms_mode', 'demo'),
                        'sender_id' => $isPlatformMode ? '' : (string) $this->settings->get('marketing.' . $biz . '.sms_sender_id', ''),
                        'has_key' => $isPlatformMode ? false : ($ownEnc !== ''),
                        'api_key_last4' => $isPlatformMode ? null : ($ownLast4 !== '' ? $ownLast4 : null),
                        'has_webhook_secret' => $isPlatformMode ? false : ($whEnc !== ''),
                        'webhook_secret_last4' => $isPlatformMode ? null : ($whLast4 !== '' ? $whLast4 : null),
                    ];
                })(),
                'toggles' => [
                    'show_email' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.show_email", 'orders.show_email', true),
                    'show_alt_number' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.show_alt_number", 'orders.show_alt_number', false),
                    'mandatory_source' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_source", 'orders.mandatory_source', true),
                    'mandatory_shipping_note' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_shipping_note", 'orders.mandatory_shipping_note', false),
                    'mandatory_advance_txn' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_advance_txn", 'orders.mandatory_advance_txn', true),
                    'cross_sale' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.cross_sale", 'orders.cross_sale', true),
                ],
                'deletionLogs' => DeletionLog::where('business_id', $biz)->latest('created_at')->limit(200)->get()
                    ->map(fn ($l) => ['id' => $l->id, 'type' => 'Order', 'ref' => $l->order_ref, 'by' => $l->deleted_by, 'reason' => $l->reason,
                        'when' => DhakaTime::fmt($l->created_at, 'd M Y, h:i A'),
                        'date' => $l->created_at ? DhakaTime::fmt($l->created_at, 'Y-m-d') : '',
                        'restorable' => ! empty($l->snapshot) && empty($l->restored_at),
                        'restored' => ! empty($l->restored_at)]),
                // Change History is attributed by the business_id recorded
                // on each row: platform admins see everything, a seller
                // sees only their own shop's changes. Rows written before
                // attribution existed (business_id null) stay admin-only.
                'changeHistory' => DB::table('settings_changes')
                    ->when(! $isPlatform || $viewing, fn ($q) => $q->where('business_id', $biz))
                    ->latest('created_at')->limit(30)->get()
                    ->map(fn ($c) => ['key' => $c->key, 'old' => $this->maskHistoryValue((string) $c->key, $c->old_value), 'new' => $this->maskHistoryValue((string) $c->key, $c->new_value),
                        'by' => $c->changed_by, 'when' => DhakaTime::fmt($c->created_at, 'd M Y, h:i A')]),
            ],
        ]);
    }

    /**
     * Change History must never expose secrets: values stored for keys that
     * hold encrypted material (*_enc), tokens, secrets or passwords are
     * masked, and JSON values are scrubbed key by key (channel configs are
     * arrays that carry token_enc inside).
     */
    private function maskHistoryValue(string $key, mixed $value): string
    {
        $sensitive = (bool) preg_match('/(_enc|secret|token|password|api_key)/i', $key);
        $raw = (string) ($value ?? '');
        // A bare Laravel ciphertext (base64 of {"iv":...}) is masked
        // wherever it appears, even under an innocent-looking key.
        if ($sensitive || preg_match('/^eyJ[A-Za-z0-9+\/=]{12,}$/', $raw)) {
            return $raw === '' ? '' : '•••••• (hidden)';
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $scrub = function ($v) use (&$scrub) {
                if (! is_array($v)) {
                    return $v;
                }
                foreach ($v as $k => $item) {
                    $v[$k] = preg_match('/(_enc|secret|token|password|api_key)/i', (string) $k)
                        ? '•••••• (hidden)'
                        : $scrub($item);
                }

                return $v;
            };

            return (string) json_encode($scrub($decoded));
        }

        return $raw;
    }

    private function logChange(Request $request, string $key, mixed $old, mixed $new): void
    {
        DB::table('settings_changes')->insert([
            'key' => $key,
            // The shop the change belongs to: the scope in force for
            // this request (the viewed shop in view-as-seller), so an
            // admin's edits inside a shop land in THAT shop's Change
            // History, under his own name in changed_by.
            'business_id' => \App\Support\ShopContext::id($request) ?: $request->user()?->business_id,
            'old_value' => is_bool($old) ? ($old ? 'On' : 'Off') : (is_array($old) ? json_encode($old) : (string) ($old ?? '')),
            'new_value' => is_bool($new) ? ($new ? 'On' : 'Off') : (is_array($new) ? json_encode($new) : (string) ($new ?? '')),
            'changed_by' => $request->user()?->name,
            'created_at' => now(),
        ]);
    }

    private function setLogged(Request $request, string $key, mixed $value): void
    {
        $old = $this->settings->get($key);
        $this->settings->set($key, $value, $request->user()?->id);
        if (json_encode($old) !== json_encode($value)) {
            $this->logChange($request, $key, $old, $value);
        }
    }

    /**
     * Save a per-business preference under its namespaced key. The logged
     * "old" value is the EFFECTIVE one (the shop's saved value, or the
     * legacy global it was falling back to), so the history reads true.
     */
    private function setLoggedBiz(Request $request, int $biz, string $scopedKey, string $legacyKey, mixed $value): void
    {
        $old = $this->settings->bizGet($biz, $scopedKey, $legacyKey);
        $this->settings->set($scopedKey, $value, $request->user()?->id);
        if (json_encode($old) !== json_encode($value)) {
            $this->logChange($request, $scopedKey, $old, $value);
        }
    }

    /**
     * The shop a shop-scoped Settings save belongs to. These saves key
     * everything by the shop in scope, resolved through ShopContext:
     * a seller's own shop, or the VIEWED shop when a platform admin is
     * inside it through view-as-seller - since the owner rule of
     * 2026-12-10 the admin works there with full power, so his saves
     * land on the viewed shop, never on business 0 (where the old
     * signed-in-user resolution silently buried them, or refused with
     * the "belongs to a shop" notice). A platform admin with NO shop
     * in scope is still refused: there is no shop to save for.
     * Identity surfaces (Billing, Staff & Roles) do not use this
     * helper.
     */
    private function shopBiz(Request $request): int
    {
        $biz = \App\Support\ShopContext::id($request);
        abort_if($biz <= 0, 403, 'These settings belong to a shop. Sign in as a shop user to change them.');

        return $biz;
    }

    /** Master switch for two-factor authentication (Settings → Security & Records). */
    public function updateTotp(Request $request): RedirectResponse
    {
        // security.totp_enabled is platform-global: one switch for every
        // user on the platform, so only a platform admin may flip it.
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $request->validate(['enabled' => ['required', 'boolean']]);

        $this->setLogged($request, 'security.totp_enabled', $request->boolean('enabled'));

        return back();
    }

    /**
     * Device Approvals management is the shop owner's alone (a
     * platform admin inside view-as works with the owner's power,
     * the standing rule). Staff can never approve a device - least
     * of all their own.
     */
    private function canManageDevices(Request $request, int $biz): bool
    {
        $user = $request->user();
        if (! $user || $biz <= 0) {
            return false;
        }
        if ($user->isPlatformAdmin()) {
            // Own shop directly, or a seller shop in view-as (owner
            // rule 2026-12-20) - the scope is already resolved.
            return true;
        }

        return (int) $user->business_id === $biz
            && ((bool) $user->is_owner || $user->role === 'admin');
    }

    /** Props for the Device Approvals tab + the Advanced switch. */
    private function deviceApprovalsData(Request $request, int $biz): array
    {
        $canManage = $this->canManageDevices($request, $biz);
        $rows = ['pending' => [], 'approved' => [], 'rejected' => []];
        if ($canManage) {
            $devices = \App\Models\UserDevice::where('business_id', $biz)
                ->with(['user:id,name,email', 'approver:id,name'])
                ->orderByDesc('last_seen_at')->orderByDesc('id')->get();
            foreach ($devices as $d) {
                $rows[$d->status][] = [
                    'id' => $d->id,
                    'user_name' => $d->user?->name,
                    'user_email' => $d->user?->email,
                    'user_agent' => $d->user_agent,
                    'ip' => $d->ip,
                    'status' => $d->status,
                    'last_seen_at' => DhakaTime::fmt($d->last_seen_at, 'd M Y, h:i A'),
                    'first_seen_at' => DhakaTime::fmt($d->created_at, 'd M Y, h:i A'),
                    'approved_by' => $d->approver?->name,
                    'approved_at' => DhakaTime::fmt($d->approved_at, 'd M Y, h:i A'),
                ];
            }
        }

        return [
            'require_device_approval' => app(\App\Services\DeviceApprovalService::class)->requiredFor($biz),
            'can_manage' => $canManage,
            ...$rows,
        ];
    }

    /** Advanced Settings switch: require approval for new devices. */
    public function updateDeviceApproval(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless($this->canManageDevices($request, $biz), 403);
        $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = $request->boolean('enabled');

        $old = app(\App\Services\DeviceApprovalService::class)->requiredFor($biz);
        \App\Models\Business::whereKey($biz)->update(['require_device_approval' => $enabled]);
        if ($old !== $enabled) {
            $this->logChange($request, "security.{$biz}.require_device_approval", $old, $enabled);
        }

        return back()->with('success', $enabled
            ? __('Device approval is on - a new device must be approved before it can sign in')
            : __('Device approval is off'));
    }

    public function approveDevice(Request $request, \App\Models\UserDevice $device): RedirectResponse
    {
        return $this->setDeviceStatus($request, $device, \App\Models\UserDevice::STATUS_APPROVED);
    }

    public function rejectDevice(Request $request, \App\Models\UserDevice $device): RedirectResponse
    {
        return $this->setDeviceStatus($request, $device, \App\Models\UserDevice::STATUS_REJECTED);
    }

    /** Revoking an approved device rejects it: blocked at next login. */
    public function revokeDevice(Request $request, \App\Models\UserDevice $device): RedirectResponse
    {
        return $this->setDeviceStatus($request, $device, \App\Models\UserDevice::STATUS_REJECTED);
    }

    private function setDeviceStatus(Request $request, \App\Models\UserDevice $device, string $status): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless($this->canManageDevices($request, $biz), 403);
        // Another shop's device does not exist here.
        abort_unless((int) $device->business_id === $biz, 404);

        $device->update([
            'status' => $status,
            'approved_by' => $status === \App\Models\UserDevice::STATUS_APPROVED ? $request->user()->id : null,
            'approved_at' => $status === \App\Models\UserDevice::STATUS_APPROVED ? now() : null,
        ]);

        return back()->with('success', $status === \App\Models\UserDevice::STATUS_APPROVED
            ? __('Device approved - it can sign in now')
            : __('Device rejected - it cannot sign in while device approval is on'));
    }

    public function updateBusiness(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:300'],
            'invoice_slug' => ['required', 'string', 'max:10'],
            'default_delivery_cost' => ['required', 'numeric', 'min:0'],
            // Optional so a caller that predates the field keeps
            // saving the form untouched; when it IS sent it must be
            // a sane figure.
            'default_delivery_cost_outside' => ['nullable', 'numeric', 'min:0'],
            'owner_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:80'],
            'website' => ['nullable', 'string', 'max:200'],
            'currency' => ['nullable', 'string', 'max:20'],
            'timezone' => ['nullable', 'string', 'max:60'],
            'language' => ['nullable', 'string', 'max:40'],
            'facebook_page' => ['nullable', 'string', 'max:200'],
        ]);
        // One source (Hunt Z4-M3): the businesses row carries the
        // shop's name, phone and address - the seller header, the
        // platform Sellers list and the Y1-F1 phone fallback all read
        // it there. The per-business settings keys are still written
        // with the SAME values (and still change-logged), so every
        // reader of the old keys sees the same truth and the two
        // stores can no longer disagree.
        $biz = $this->shopBiz($request);
        $bizUpdate = [
            'name' => $data['name'],
            'phone' => $data['mobile'] ?? null,
            'address' => $data['address'] ?? null,
        ];
        if (array_key_exists('owner_name', $data)) {
            $bizUpdate['owner_name'] = trim((string) ($data['owner_name'] ?? '')) ?: null;
        }
        if (array_key_exists('email', $data)) {
            $bizUpdate['email'] = trim((string) ($data['email'] ?? '')) ?: null;
        }
        \App\Models\Business::whereKey($biz)->update($bizUpdate);
        $this->setLogged($request, "business.{$biz}.profile_name", $data['name']);
        $this->setLogged($request, "business.{$biz}.mobile", $data['mobile'] ?? '');
        $this->setLogged($request, "business.{$biz}.address", $data['address'] ?? '');
        $this->setLoggedBiz($request, $biz, "business.{$biz}.invoice_slug", 'business.invoice_slug', strtoupper($data['invoice_slug']));
        $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', (float) $data['default_delivery_cost']);
        if (isset($data['default_delivery_cost_outside']) && $data['default_delivery_cost_outside'] !== null && $data['default_delivery_cost_outside'] !== '') {
            $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', (float) $data['default_delivery_cost_outside']);
        }

        foreach (['owner_name', 'email', 'category', 'website', 'currency', 'timezone', 'language', 'facebook_page'] as $k) {
            if (array_key_exists($k, $data)) {
                $this->setLogged($request, "business.{$biz}.{$k}", $data[$k] ?? '');
            }
        }

        return back()->with('success', __('Business settings saved'));
    }

    /** Features & Menu: locked to platform admins so sellers cannot self-override Seller Menu Access. */
    public function updateFeaturesMenu(Request $request): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate(['hidden' => ['array'], 'hidden.*' => ['string', 'max:60']]);
        $biz = $this->shopBiz($request);
        $hidden = array_values(array_diff($data['hidden'] ?? [], ['Dashboard', 'Settings']));
        $this->setLogged($request, "business.{$biz}.hidden_menus", $hidden);

        return back()->with('success', __('Menu settings saved'));
    }

    /** Merchant Profile tab: the shop's own licence / TIN / bank details. */
    public function updateMerchant(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'trade_licence' => ['nullable', 'string', 'max:120'],
            'tin' => ['nullable', 'string', 'max:60'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'bank_branch' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:60'],
        ]);
        // Per business, like the profile: each shop keeps its own
        // verification details (the tab previously showed one hard-coded
        // stub - including another shop's name - to every seller).
        $biz = $this->shopBiz($request);
        $this->setLogged($request, "business.{$biz}.merchant_trade_licence", $data['trade_licence'] ?? '');
        $this->setLogged($request, "business.{$biz}.merchant_tin", $data['tin'] ?? '');
        $this->setLogged($request, "business.{$biz}.merchant_bank_account_name", $data['bank_account_name'] ?? '');
        $this->setLogged($request, "business.{$biz}.merchant_bank_branch", $data['bank_branch'] ?? '');
        $this->setLogged($request, "business.{$biz}.merchant_account_number", $data['account_number'] ?? '');

        return back()->with('success', __('Merchant settings saved'));
    }

    public function updateSources(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sources' => ['required', 'array'],
            'sources.*.id' => ['required', 'integer'],
            'sources.*.label' => ['required', 'string', 'max:60'],
            'sources.*.is_visible' => ['required', 'boolean'],
        ]);
        $biz = $this->shopBiz($request);
        foreach ($data['sources'] as $row) {
            $source = OrderSource::where('business_id', $biz)->find($row['id']);
            if (! $source) {
                continue;
            }
            if ($source->label !== $row['label']) {
                $this->logChange($request, "source.{$source->code}", $source->label, $row['label']);
            }
            $source->update(['label' => $row['label'], 'is_visible' => $row['is_visible']]);
        }

        return back()->with('success', __('Order sources saved'));
    }

    public function resetSources(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $defaults = [
            'FB' => 'Facebook', 'WEB' => 'Website', 'DIRECT' => 'Direct', 'UNKNOWN' => 'Unknown',
            'INSTAGRAM' => 'Instagram', 'TIKTOK' => 'TikTok', 'WHATSAPP' => 'WhatsApp', 'EXCHANGE' => 'Exchange',
            'MESSENGER' => 'Messenger', 'CUSTOM_SOURCE' => 'Custom Source', 'CUSTOM_SOURCE_2' => 'Custom Source 2',
            'INCOMPLETE_ORDER' => 'Incomplete Order', 'UPSALE' => 'Upsale', 'POS' => 'POS',
        ];
        // Create what is missing too: a shop whose rows were never
        // seeded (or a renamed POS) got a success toast and no reset.
        $sort = 0;
        foreach ($defaults as $code => $label) {
            $row = OrderSource::firstOrNew(['business_id' => $biz, 'code' => $code]);
            $row->label = $label;
            $row->is_visible = true;
            if (! $row->exists) {
                $row->sort = ++$sort + (int) OrderSource::where('business_id', $biz)->max('sort');
            }
            $row->save();
        }

        return back()->with('success', __('Order sources reset to default'));
    }

    public function updateTemplates(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // A fresh shop has no reminder/advance text yet and the
            // design sends '' - requiring them made the paper-size
            // save impossible until both SMS texts were written.
            'reminder' => ['nullable', 'string', 'max:1000'],
            'advance' => ['nullable', 'string', 'max:1000'],
            'pos_due_reminder' => ['nullable', 'string', 'max:1000'],
            'invoice_template' => ['required', 'string', 'in:a4,a5,thermal,t80,t58'],
            'slip_template' => ['required', 'string', 'in:a4,a5,label,t80'],
            'shipping_label_template' => ['nullable', 'string', 'in:a4,a5,label,t80'],
            'purchase_voucher_template' => ['nullable', 'string', 'in:a4,a5,t80'],
            'invoice_show_sku' => ['sometimes', 'boolean'],
            'invoice_show_logo' => ['sometimes', 'boolean'],
            'invoice_show_phone' => ['sometimes', 'boolean'],
            'invoice_show_barcode' => ['sometimes', 'boolean'],
            'invoice_header_note' => ['nullable', 'string', 'max:200'],
            'invoice_footer_note' => ['nullable', 'string', 'max:300'],
            'label_show_items' => ['sometimes', 'boolean'],
            'label_show_cod' => ['sometimes', 'boolean'],
            'label_show_phone' => ['sometimes', 'boolean'],
            'label_footer_note' => ['nullable', 'string', 'max:200'],
            'voucher_footer_note' => ['nullable', 'string', 'max:300'],
        ]);
        $biz = $this->shopBiz($request);
        foreach ([
            'reminder' => 'Order Reminder SMS',
            'advance' => 'Advance Payment SMS',
            'pos_due_reminder' => 'POS Due Reminder SMS',
        ] as $key => $name) {
            $body = trim((string) ($data[$key] ?? ''));
            if ($body === '') {
                // Cleared = back to the built-in default body.
                MessageTemplate::where('business_id', $biz)->where('key', $key)->delete();
            } else {
                MessageTemplate::updateOrCreate(['business_id' => $biz, 'key' => $key], ['name' => $name, 'body' => $body]);
            }
        }
        $this->setLoggedBiz($request, $biz, "invoice.{$biz}.template", 'invoice.template', $data['invoice_template']);
        $this->setLoggedBiz($request, $biz, "invoice.{$biz}.slip_template", 'invoice.slip_template', $data['slip_template']);
        if (! empty($data['shipping_label_template'])) {
            $this->setLoggedBiz($request, $biz, "invoice.{$biz}.shipping_label_template", 'invoice.shipping_label_template', $data['shipping_label_template']);
        }
        if (! empty($data['purchase_voucher_template'])) {
            $this->setLoggedBiz($request, $biz, "invoice.{$biz}.purchase_voucher_template", 'invoice.purchase_voucher_template', $data['purchase_voucher_template']);
        }

        foreach ([
            'invoice_show_sku' => 'show_sku',
            'invoice_show_logo' => 'show_logo',
            'invoice_show_phone' => 'show_phone',
            'invoice_show_barcode' => 'show_barcode',
            'label_show_items' => 'label_show_items',
            'label_show_cod' => 'label_show_cod',
            'label_show_phone' => 'label_show_phone',
        ] as $input => $suffix) {
            if (array_key_exists($input, $data)) {
                $this->setLoggedBiz($request, $biz, "invoice.{$biz}.{$suffix}", "invoice.{$suffix}", (bool) $data[$input]);
            }
        }

        foreach ([
            'invoice_header_note' => 'header_note',
            'invoice_footer_note' => 'footer_note',
            'label_footer_note' => 'label_footer_note',
            'voucher_footer_note' => 'voucher_footer_note',
        ] as $input => $suffix) {
            if (array_key_exists($input, $data)) {
                $this->setLoggedBiz($request, $biz, "invoice.{$biz}.{$suffix}", "invoice.{$suffix}", trim((string) ($data[$input] ?? '')));
            }
        }

        return back()->with('success', __('Templates saved'));
    }

    /** Add one custom order source (code derived from the label, unique per shop). */
    public function storeSource(Request $request): RedirectResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:60']]);
        $biz = $this->shopBiz($request);
        $label = trim($data['label']);
        abort_if($label === '', 422, __('Source name is required'));
        $base = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $label), '_')) ?: 'CUSTOM';
        $base = substr($base, 0, 36);
        $code = $base;
        $n = 2;
        while (OrderSource::where('business_id', $biz)->where('code', $code)->exists()) {
            $code = $base . '_' . $n++;
        }
        OrderSource::create([
            'business_id' => $biz, 'code' => $code, 'label' => $label, 'is_visible' => true,
            'sort' => (int) OrderSource::where('business_id', $biz)->max('sort') + 1,
        ]);
        $this->logChange($request, "source.{$code}", '', $label);

        return back()->with('success', __('Order source added'));
    }

    /** Edit one source (rename / show-hide) without touching the rest. */
    public function updateSource(Request $request, OrderSource $source): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless((int) $source->business_id === $biz, 403);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'is_visible' => ['required', 'boolean'],
        ]);
        if ($source->label !== $data['label']) {
            $this->logChange($request, "source.{$source->code}", $source->label, $data['label']);
        }
        $source->update(['label' => $data['label'], 'is_visible' => $data['is_visible']]);

        return back()->with('success', __('Order source saved'));
    }

    /** Delete a custom source; system codes / sources carrying orders are refused. */
    public function destroySource(Request $request, OrderSource $source): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless((int) $source->business_id === $biz, 403);
        if (in_array($source->code, self::SYSTEM_SOURCE_CODES, true)) {
            return back()->with('error', __('This is a system source - hide it instead of deleting it.'));
        }
        if (\App\Models\Order::where('business_id', $biz)->where('source', $source->code)->exists()) {
            return back()->with('error', __('Orders already use this source - hide it instead of deleting it.'));
        }
        $this->logChange($request, "source.{$source->code}", $source->label, '');
        $source->delete();

        return back()->with('success', __('Order source deleted'));
    }

    /** Advanced: invoice SKU visibility + default source for new orders. */
    public function updateAdvanced(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'invoice_show_sku' => ['required', 'boolean'],
            'default_source' => ['nullable', 'string', 'max:40'],
        ]);
        $biz = $this->shopBiz($request);
        $defaultSource = (string) ($data['default_source'] ?? '');
        if ($defaultSource !== '' && ! OrderSource::where('business_id', $biz)->where('code', $defaultSource)->where('is_visible', true)->exists()) {
            return back()->withErrors(['default_source' => __('Choose a visible order source')]);
        }
        $this->setLoggedBiz($request, $biz, "invoice.{$biz}.show_sku", 'invoice.show_sku', (bool) $data['invoice_show_sku']);
        $this->setLoggedBiz($request, $biz, "orders.{$biz}.default_source", 'orders.default_source', $defaultSource);

        return back()->with('success', __('Advanced settings saved'));
    }

    /** Maintenance: drop cached settings + summary figures (platform-wide for platform admin outside view-as). */
    public function clearCache(Request $request): RedirectResponse
    {
        $isPlatformMode = (bool) ($request->user()?->is_platform_admin) && ! \App\Support\ShopContext::isViewMode($request);
        if ($isPlatformMode) {
            \Illuminate\Support\Facades\Cache::forget('platform_dynamic_settings.v1');
            $platformPrefixes = ['pricing.%', 'meta.%', 'zernio.%', 'ai.%', 'registration.%', 'payment.platform.%'];
            $keys = \App\Models\Setting::where(function ($q) use ($platformPrefixes) {
                foreach ($platformPrefixes as $p) {
                    $q->orWhere('key', 'like', $p);
                }
            })->pluck('key');
            foreach ($keys as $key) {
                \Illuminate\Support\Facades\Cache::forget('settings.' . $key);
            }

            return back()->with('success', __('Platform cache cleared'));
        }

        $biz = $this->shopBiz($request);
        foreach (\App\Models\Setting::where('key', 'like', "%.{$biz}.%")->pluck('key') as $key) {
            \Illuminate\Support\Facades\Cache::forget('settings.' . $key);
        }
        foreach (['today', 'yesterday', '7d', '30d', 'month'] as $period) {
            foreach (['a', 'e'] as $suffix) {
                \Illuminate\Support\Facades\Cache::forget("growth.summary.{$biz}.{$period}.{$suffix}");
            }
        }

        return back()->with('success', __('Cache cleared for this shop'));
    }

    /** Maintenance: re-derive branch stock figures from product stock. */
    public function rederiveStock(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        app(\App\Services\StockService::class)->rederiveBranchStock($biz);

        return back()->with('success', __('Branch stock figures rebuilt'));
    }

    /**
     * Restore a deleted order from its deletion-time snapshot. A
     * restored Processing order re-reserves its stock (the delete
     * released it); a restore never deducts a point again.
     */
    public function restoreDeletion(Request $request, DeletionLog $log): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless((int) $log->business_id === $biz, 403);
        if (empty($log->snapshot) || ! empty($log->restored_at)) {
            return back()->with('error', __('This record cannot be restored.'));
        }
        $snapshot = is_array($log->snapshot) ? $log->snapshot : json_decode((string) $log->snapshot, true);
        if (! is_array($snapshot) || empty($snapshot['order'])) {
            return back()->with('error', __('This record cannot be restored.'));
        }
        $orderData = $snapshot['order'];
        unset($orderData['id'], $orderData['submit_token']);
        $orderData['business_id'] = $biz;
        if (! empty($orderData['customer_id']) && ! \App\Models\Customer::whereKey($orderData['customer_id'])->where('business_id', $biz)->exists()) {
            $orderData['customer_id'] = null;
        }
        if (\App\Models\Order::where('business_id', $biz)->where('invoice_no', $orderData['invoice_no'])->exists()) {
            $orderData['invoice_no'] = $orderData['invoice_no'] . '-R' . $log->id;
        }
        try {
            $order = DB::transaction(function () use ($orderData, $snapshot, $log, $biz) {
                $lockedLog = DeletionLog::whereKey($log->id)->lockForUpdate()->first();
                if (! $lockedLog || ! empty($lockedLog->restored_at)) {
                    return null;
                }
                $order = \App\Models\Order::create($orderData);
                foreach ((array) ($snapshot['items'] ?? []) as $item) {
                    unset($item['id']);
                    $item['order_id'] = $order->id;
                    if (! empty($item['product_id']) && ! \App\Models\Product::whereKey($item['product_id'])->where('business_id', $biz)->exists()) {
                        $item['product_id'] = null;
                    }
                    \App\Models\OrderItem::create($item);
                }
                foreach ((array) ($snapshot['external_orders'] ?? []) as $ext) {
                    DB::table('external_orders')
                        ->where('connection_id', $ext['connection_id'] ?? 0)
                        ->where('external_order_id', $ext['external_order_id'] ?? '')
                        ->update(['order_id' => $order->id]);
                }
                if ($order->status === 'Processing') {
                    $order->load('items');
                    $orderSvc = app(\App\Services\OrderService::class);
                    $short = $orderSvc->shortagesForReserveMove($order);
                    if ($short) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'stock' => 'Not enough stock to restore this order - '.implode('; ', $short),
                        ]);
                    }
                    $orderSvc->ensureReserved($order, null, 'Reserved on restore');
                }
                $lockedLog->update(['restored_at' => now()]);

                return $order;
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        if (! $order) {
            return back()->with('error', __('This record cannot be restored.'));
        }
        // Step 2.5 (P0-10): Re-post restored order advance (and hand-COD if Delivered) into Finance.
        $finSvc = app(\App\Services\FinanceService::class);
        $finSvc->syncOrderAdvance($order, $request->user());
        if ($order->status === 'Delivered') {
            $finSvc->syncOrderDeliveryMoney($order, $request->user());
        }

        return back()->with('success', __('Order :invoice restored', ['invoice' => $order->invoice_no]));
    }

    public function updateInventory(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_stock_enabled' => ['required', 'boolean'],
            'warehouse_cartons' => ['required', 'boolean'],
            'stock_management_disabled' => ['required', 'boolean'],
            'valuation' => ['required', 'string', 'in:average_cost'],
        ]);
        $biz = $this->shopBiz($request);
        $wasBranchStock = (bool) $this->settings->bizGet($biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', false);
        $this->setLoggedBiz($request, $biz, "inventory.{$biz}.branch_stock_enabled", 'inventory.branch_stock_enabled', (bool) $data['branch_stock_enabled']);
        if ((bool) $data['branch_stock_enabled'] && ! $wasBranchStock) {
            // Same rule as the Branches-page toggle (Hunt K-H4): switching
            // branch stock ON re-derives branch_stock from products first,
            // so the figures start true whichever screen flipped the switch.
            app(\App\Services\StockService::class)->rederiveBranchStock($biz);
        }
        $this->setLoggedBiz($request, $biz, "inventory.{$biz}.warehouse_cartons", 'inventory.warehouse_cartons', (bool) $data['warehouse_cartons']);
        $this->setLoggedBiz($request, $biz, "inventory.{$biz}.stock_management_disabled", 'inventory.stock_management_disabled', (bool) $data['stock_management_disabled']);
        $this->setLoggedBiz($request, $biz, "inventory.{$biz}.valuation", 'inventory.valuation', $data['valuation']);

        return back()->with('success', __('Inventory settings saved'));
    }

    public function updateFinance(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'daily_closing' => ['required', 'boolean'],
            'advance_account_id' => ['nullable', 'integer'],
        ]);
        $accountId = (int) ($data['advance_account_id'] ?? 0);
        if ($accountId > 0 && ! \App\Models\FinanceAccount::where('business_id', $biz)->whereKey($accountId)->exists()) {
            return back()->withErrors(['advance_account_id' => __('Choose one of this shop accounts')]);
        }
        $this->setLogged($request, 'finance.' . $biz . '.daily_closing', (bool) $data['daily_closing']);
        $this->setLogged($request, 'finance.' . $biz . '.advance_account_id', (int) ($data['advance_account_id'] ?? 0));

        return back()->with('success', __('Finance settings saved'));
    }

    public function updateMarketingSms(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'rate' => ['nullable', 'numeric'],
            'channel_mode' => ['nullable', 'string', 'in:own,platform'],
            'cap_day' => ['required', 'integer', 'min:0', 'max:50'],
            'cap_week' => ['required', 'integer', 'min:0', 'max:200'],
            'add_balance' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'provider' => ['nullable', 'string', 'in:amarsms,nishchit'],
            'mode' => ['nullable', 'string', 'in:demo,live'],
            'sender_id' => ['nullable', 'string', 'max:40'],
            'api_key' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
        ]);
        $sms = app(\App\Services\SmsService::class);
        $actor = $request->user();
        if (! empty($data['add_balance']) && ! $actor?->isPlatformAdmin()) {
            // Owner decision 2026-12-20: a seller can no longer add
            // SMS balance to himself without paying - this field used
            // to credit any amount typed into Settings, free. SMS
            // balance will be bought through the payment gateway
            // later; until then only the platform admin (his own
            // shop, or view-as after the team confirms payment) may
            // credit it. Refused before anything saves, plainly.
            return back()->with('error', __('SMS balance cannot be added from here. Please contact us to recharge your SMS balance - online recharge is coming soon.'));
        }
        $sms->setSettingLogged($biz, 'cap_day', (int) $data['cap_day'], $actor);
        $sms->setSettingLogged($biz, 'cap_week', (int) $data['cap_week'], $actor);
        // The per-part rate is Admin-only (platform setting); the seller's posted 'rate' is ignored.
        $wallet = app(\App\Services\Sms\SmsWalletService::class);
        if (! empty($data['channel_mode'])) {
            if ($data['channel_mode'] === 'platform' && ! $wallet->isPlatformRateConfigured()) {
                return back()->with('error', __('Scalenow SMS is not available yet. Admin has not set the SMS price. Use your own provider for now.'));
            }
            \App\Models\SmsSetting::updateOrCreate(['business_id' => $biz], ['mode' => $data['channel_mode']]);
            $sms->setSettingLogged($biz, 'sms_channel_mode', $data['channel_mode'], $actor);
        }
        if (! empty($data['add_balance'])) {
            // Platform admin only - credited through the immutable integer-paisa ledger.
            $wallet->credit($biz, (int) round((float) $data['add_balance'] * 100), 'Admin credit from Settings', $actor);
        }
        // The provider account is the seller's own: every field is saved
        // per business (marketing.{biz}.sms_*), never platform-global.
        if (! empty($data['provider'])) {
            $sms->setSettingLogged($biz, 'sms_provider', $data['provider'], $actor);
        }
        if (! empty($data['mode'])) {
            $sms->setSettingLogged($biz, 'sms_mode', $data['mode'], $actor);
        }
        if (array_key_exists('sender_id', $data)) {
            $sms->setSettingLogged($biz, 'sms_sender_id', $data['sender_id'] ?? '', $actor);
        }
        if (! empty($data['api_key'])) {
            $sms->setSettingLogged($biz, 'sms_api_key_enc', \Illuminate\Support\Facades\Crypt::encryptString($data['api_key']), $actor);
            // Plain marker so views can tell a key exists without decrypting it.
            $sms->setSettingLogged($biz, 'sms_api_key', 'set', $actor);
        }
        if (! empty($data['webhook_secret'])) {
            $sms->setSettingLogged($biz, 'sms_webhook_secret_enc', \Illuminate\Support\Facades\Crypt::encryptString($data['webhook_secret']), $actor);
            $sms->setSettingLogged($biz, 'sms_webhook_secret', 'set', $actor);
        }

        return back()->with('success', __('SMS settings saved'));
    }

    /** Settings → Marketing SMS "Check connection": provider balance as JSON. */
    public function checkSmsConnection(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = $this->shopBiz($request);
        if (app(\App\Services\SmsService::class)->channelMode($biz) === 'platform') {
            return response()->json([
                'ok' => false,
                'balance' => null,
                'error' => __('Connection check is only used in Own Provider mode.'),
            ]);
        }
        $data = $request->validate(['key' => ['nullable', 'string', 'max:255']]);
        // A key typed into the form is tested as typed; blank tests the saved one.
        $result = app(\App\Services\SmsService::class)->testConnection($biz, $data['key'] ?? null);

        return response()->json($result);
    }

    /** Settings → Marketing SMS "Send test SMS": one send in the current mode. */
    public function sendTestSms(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);
        $body = trim((string) ($data['message'] ?? '')) ?: 'Scalenow Bd test SMS';
        $log = app(\App\Services\SmsService::class)->sendTest($biz, $data['phone'], $body);
        if ($log->status === 'sent') {
            return back()->with('success', __('Test SMS sent'));
        }

        return back()->with('error', __('Test SMS not sent - :error', ['error' => $log->error ?: __('unknown error')]));
    }

    public function updateOrderToggles(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'show_email' => ['required', 'boolean'],
            'show_alt_number' => ['required', 'boolean'],
            'mandatory_source' => ['required', 'boolean'],
            'mandatory_shipping_note' => ['required', 'boolean'],
            'mandatory_advance_txn' => ['required', 'boolean'],
            'cross_sale' => ['required', 'boolean'],
        ]);
        $biz = $this->shopBiz($request);
        foreach ($data as $key => $value) {
            $this->setLoggedBiz($request, $biz, "orders.{$biz}.{$key}", "orders.{$key}", (bool) $value);
        }

        return back()->with('success', __('Order settings saved'));
    }

    public function updateAutoApprove(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'auto_approve_enabled' => ['required', 'boolean'],
            'auto_approve_threshold' => ['required', 'integer', 'min:1', 'max:100'],
        ]);
        $biz = $this->shopBiz($request);
        $this->setLoggedBiz($request, $biz, "orders.{$biz}.auto_approve_enabled", 'orders.auto_approve_enabled', (bool) $data['auto_approve_enabled']);
        $this->setLoggedBiz($request, $biz, "orders.{$biz}.auto_approve_threshold", 'orders.auto_approve_threshold', (int) $data['auto_approve_threshold']);

        return back()->with('success', __('Auto-approve settings saved'));
    }

    public function updateOrderArchive(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'auto_archive_enabled' => ['required', 'boolean'],
            'auto_archive_days' => ['required', 'integer', 'min:1', 'max:3650'],
        ]);
        $biz = $this->shopBiz($request);
        $this->setLoggedBiz($request, $biz, "orders.{$biz}.auto_archive_enabled", 'orders.auto_archive_enabled', (bool) $data['auto_archive_enabled']);
        $this->setLoggedBiz($request, $biz, "orders.{$biz}.auto_archive_days", 'orders.auto_archive_days', (int) $data['auto_archive_days']);

        return back()->with('success', __('Order archive settings saved'));
    }

    public function addCourierMethod(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        // Delivery-method names are per shop — never one global list.
        $biz = $this->shopBiz($request);
        $list = app(\App\Services\DeliveryMethodList::class);
        $methods = $list->forBusiness($biz);
        $exists = collect($methods)->contains(fn ($m) => strtolower((string) $m) === strtolower($data['name']));
        if (! $exists) {
            $methods[] = $data['name'];
            $this->setLogged($request, $list->key($biz), array_values($methods));
        }

        return back()->with('success', __('Delivery method added'));
    }

    // ---------- AI & Auto Reply (M6) ----------

    public function storeAiRule(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'trigger_type' => ['required', 'string', 'in:intent,keyword'],
            'match_text' => ['nullable', 'string', 'max:200'],
            'action' => ['required', 'string', 'in:answer,draft,hide,handover'],
            'reply_template' => ['nullable', 'string', 'max:2000'],
        ]);
        \App\Models\AiRule::create($data + ['business_id' => $biz, 'active' => true]);

        return back()->with('success', __('Rule added'));
    }

    public function updateAiRule(Request $request, \App\Models\AiRule $rule): RedirectResponse
    {
        abort_unless((int) $rule->business_id === \App\Support\ShopContext::id($request), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'trigger_type' => ['required', 'string', 'in:intent,keyword'],
            'match_text' => ['nullable', 'string', 'max:200'],
            'action' => ['required', 'string', 'in:answer,draft,hide,handover'],
            'reply_template' => ['nullable', 'string', 'max:2000'],
            'active' => ['required', 'boolean'],
        ]);
        $rule->update($data);

        return back()->with('success', __('Rule saved'));
    }

    public function deleteAiRule(Request $request, \App\Models\AiRule $rule): RedirectResponse
    {
        abort_unless((int) $rule->business_id === \App\Support\ShopContext::id($request), 403);
        $rule->delete();

        return back()->with('success', __('Rule deleted'));
    }

    public function testAiRule(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);
        $brain = app(\App\Services\RuleBrainService::class);
        $rule = $brain->matchRule($biz, $data['text']);
        if (! $rule) {
            return response()->json(['matched' => false, 'note' => 'কোনো নিয়ম মেলেনি - AI product-এর বিবরণ পড়ে draft বানাবে, মানুষ দেখে পাঠাবে।']);
        }
        $product = $brain->productFor($biz, $data['text']);
        $reply = $rule->action === 'hide' ? '(comment hide হবে)' : ($rule->action === 'handover' ? '(মানুষের হাতে যাবে)' : $brain->buildReply($rule, $product, $biz));

        return response()->json([
            'matched' => true, 'rule' => $rule->name, 'action' => $rule->action, 'reply' => $reply,
            'verified' => $brain->moneyCheck($biz, (string) $reply, $product),
        ]);
    }

    public function updateAiReply(Request $request): RedirectResponse
    {
        // The reply levels and working hours are each shop's own
        // behaviour: a shop user saves them under ai.{biz}.* and the
        // platform defaults stay untouched. A platform admin edits
        // those defaults (the global rows every shop falls back to).
        // The panic flag inside ai.autonomy is NOT part of this form -
        // it stays platform-global (MessagesController::panic).
        $data = $request->validate([
            'facebook' => ['required', 'string', 'in:off,draft,auto,full_auto'],
            'whatsapp' => ['required', 'string', 'in:off,draft,auto,full_auto'],
            'instagram' => ['required', 'string', 'in:off,draft,auto,full_auto'],
            'tiktok' => ['sometimes', 'nullable', 'string', 'in:off,draft,auto,full_auto'],
            'comment' => ['required', 'string', 'in:off,draft,auto,full_auto'],
            'working_hours' => ['nullable', 'string', 'max:200'],
            'business_hours' => ['sometimes', 'nullable', 'array'],
            'tone' => ['sometimes', 'nullable', 'string', 'in:friendly,professional,short'],
            'languages' => ['sometimes', 'nullable', 'array'],
            'languages.*' => ['string', 'in:bn,banglish,en'],
            'outside_hours_action' => ['sometimes', 'nullable', 'string', 'in:draft,holding_reply,auto'],
            'handoff_sla_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'ai_disclosure_enabled' => ['sometimes', 'boolean'],
            'default_product_mode' => ['sometimes', 'nullable', 'string', 'in:auto_single,specific,none'],
            'default_product_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $levels = [
            'facebook' => $data['facebook'],
            'whatsapp' => $data['whatsapp'],
            'instagram' => $data['instagram'],
            'tiktok' => ! empty($data['tiktok']) ? $data['tiktok'] : 'draft',
            'comment' => $data['comment'],
        ];
        $isPlatformGlobal = (bool) ($request->user()?->is_platform_admin) && ! \App\Support\ShopContext::isViewMode($request);
        if ($isPlatformGlobal) {
            $auto = $this->settings->get('ai.autonomy', []);
            $auto = array_merge(is_array($auto) ? $auto : [], $levels);
            $this->setLogged($request, 'ai.autonomy', $auto);
            $this->setLogged($request, 'ai.working_hours', (string) ($data['working_hours'] ?? ''));
        }

        // Always persist for the active shop (including admin's own shop when not in view-as)
        // so Settings > AI & Auto Reply reload reflects the saved channel modes & seller_settings.
        $biz = $this->shopBiz($request);
        if ($biz > 0) {
            $current = (array) $this->settings->bizGet($biz, "ai.{$biz}.autonomy", 'ai.autonomy', []);
            $merged = array_merge($current, $levels);
            // Preserve the shop's own Pause All AI flag if it was already set on ai.{biz}.autonomy;
            // never copy platform-global panic into a shop row.
            $ownRaw = $this->settings->get("ai.{$biz}.autonomy", null);
            if (is_array($ownRaw) && array_key_exists('panic', $ownRaw)) {
                $merged['panic'] = (bool) $ownRaw['panic'];
            } else {
                unset($merged['panic']);
            }
            $this->setLoggedBiz($request, $biz, "ai.{$biz}.autonomy", 'ai.autonomy', $merged);
            $this->setLoggedBiz($request, $biz, "ai.{$biz}.working_hours", 'ai.working_hours', (string) ($data['working_hours'] ?? ''));
            if (array_key_exists('default_product_mode', $data) && $data['default_product_mode']) {
                $dpMode = (string) $data['default_product_mode'];
                $this->setLogged($request, "ai.{$biz}.default_product_mode", $dpMode);
                if ($dpMode === 'specific' && ! empty($data['default_product_id'])) {
                    $validProd = \App\Models\Product::where('business_id', $biz)->whereKey((int) $data['default_product_id'])->exists();
                    $this->setLogged($request, "ai.{$biz}.default_product_id", $validProd ? (int) $data['default_product_id'] : null);
                } else {
                    $this->setLogged($request, "ai.{$biz}.default_product_id", null);
                }
            }

            if (\App\Services\Ai\SchemaGuard::hasTable('seller_settings')) {
                $attrs = [
                    'ai_mode' => $data['facebook'],
                ];
                if (\App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'channel_modes_json')) {
                    $attrs['channel_modes_json'] = $levels;
                }
                if (array_key_exists('tone', $data) && $data['tone']) {
                    $attrs['tone'] = $data['tone'];
                }
                if (array_key_exists('languages', $data) && is_array($data['languages']) && $data['languages'] !== []) {
                    $attrs['languages_json'] = array_values(array_unique($data['languages']));
                }
                if (array_key_exists('outside_hours_action', $data) && $data['outside_hours_action']) {
                    $attrs['outside_hours_action'] = $data['outside_hours_action'];
                }
                if (array_key_exists('handoff_sla_minutes', $data) && $data['handoff_sla_minutes'] !== null) {
                    $attrs['handoff_sla_minutes'] = (int) $data['handoff_sla_minutes'];
                }
                if (array_key_exists('ai_disclosure_enabled', $data) && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'ai_disclosure_enabled')) {
                    $attrs['ai_disclosure_enabled'] = (bool) $data['ai_disclosure_enabled'];
                }
                if (array_key_exists('business_hours', $data) && is_array($data['business_hours'])) {
                    $cleanHours = ['timezone' => 'Asia/Dhaka'];
                    foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $day) {
                        if (isset($data['business_hours'][$day]) && is_array($data['business_hours'][$day])) {
                            $d = $data['business_hours'][$day];
                            $cleanHours[$day] = [
                                'open' => (bool) ($d['open'] ?? true),
                                'start' => preg_match('/^\d{1,2}:\d{2}$/', (string) ($d['start'] ?? '')) ? (string) $d['start'] : '00:00',
                                'end' => preg_match('/^\d{1,2}:\d{2}$/', (string) ($d['end'] ?? '')) ? (string) $d['end'] : '23:59',
                            ];
                        }
                    }
                    $attrs['business_hours_json'] = $cleanHours;
                }
                \App\Models\SellerSetting::updateOrCreate(['business_id' => $biz], $attrs);
            }
        }

        return back()->with('success', __('AI Reply settings saved'));
    }

    public function updateAiTalker(Request $request): RedirectResponse
    {
        // ai.talker holds the platform's own Gemini/Claude API keys.
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'normal_provider' => ['required', 'string', 'in:gemini,claude'],
            'normal_model' => ['required', 'string', 'max:80'],
            'complex_provider' => ['required', 'string', 'in:gemini,claude'],
            'complex_model' => ['required', 'string', 'max:80'],
            'route_angry' => ['required', 'boolean'],
            'route_long_bargain' => ['required', 'boolean'],
            'gemini_key' => ['nullable', 'string', 'max:300'],
            'claude_key' => ['nullable', 'string', 'max:300'],
        ]);
        $cfg = $this->settings->get('ai.talker', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $cfg = array_merge($cfg, [
            'enabled' => (bool) $data['enabled'],
            'normal_provider' => $data['normal_provider'],
            'normal_model' => trim($data['normal_model']),
            'complex_provider' => $data['complex_provider'],
            'complex_model' => trim($data['complex_model']),
            'route_angry' => (bool) $data['route_angry'],
            'route_long_bargain' => (bool) $data['route_long_bargain'],
        ]);
        // Blank key field = keep the saved key, exactly like channel tokens.
        foreach (['gemini', 'claude'] as $provider) {
            $plain = trim((string) ($data[$provider . '_key'] ?? ''));
            if ($plain !== '') {
                $cfg[$provider . '_key_enc'] = \Illuminate\Support\Facades\Crypt::encryptString($plain);
            }
        }
        $this->setLogged($request, 'ai.talker', $cfg);

        return back()->with('success', __('AI Model settings saved'));
    }

    public function testAiTalker(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'string', 'in:gemini,claude'],
            'key' => ['nullable', 'string', 'max:300'],
        ]);
        // The check changes nothing and never exposes the saved key: it
        // runs one minimal call ("Reply with exactly: OK") and reports
        // ok/failed. A key typed into the form is tested as typed, but
        // only for platform admins - the provider form (and its keys)
        // is the platform's; a seller's check always tests the saved
        // platform key, so a seller can confirm the AI model is
        // reachable without ever touching the keys.
        $typed = (bool) ($request->user()?->is_platform_admin) ? ($data['key'] ?? null) : null;
        $result = app(\App\Services\AiTalkerService::class)->testConnection($data['provider'], $typed);

        return response()->json($result);
    }

    public function updateAiNegotiation(Request $request): RedirectResponse
    {
        // Each shop's own discount ladder: shop users save under
        // ai.{biz}.negotiation; a platform admin edits the defaults.
        $data = $request->validate([
            'max_discount' => ['required', 'integer', 'min:0', 'max:90'],
            'step' => ['required', 'integer', 'min:1', 'max:50'],
            'free_delivery_min' => ['required', 'numeric', 'min:0'],
        ]);
        if ((bool) ($request->user()?->is_platform_admin) && ! \App\Support\ShopContext::isViewMode($request)) {
            $this->setLogged($request, 'ai.negotiation', $data);
        } else {
            $biz = $this->shopBiz($request);
            $this->setLoggedBiz($request, $biz, "ai.{$biz}.negotiation", 'ai.negotiation', $data);
        }

        return back()->with('success', __('Negotiation settings saved'));
    }

    /** Bulk update per-product max_discount_pct (null = shop default, 0 = fixed price, 1..90 = custom %). */
    public function updateProductDiscounts(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_if($biz <= 0, 403);

        $data = $request->validate([
            'items' => ['required', 'array', 'max:250'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.max_discount_pct' => ['nullable', 'integer', 'min:0', 'max:90'],
        ]);

        foreach ($data['items'] as $row) {
            $pid = (int) $row['product_id'];
            $pct = $row['max_discount_pct'] === '' || $row['max_discount_pct'] === null
                ? null
                : (int) $row['max_discount_pct'];
            \App\Models\Product::where('business_id', $biz)
                ->where('id', $pid)
                ->update(['max_discount_pct' => $pct]);
        }

        return back()->with('success', __('Per-product negotiation discounts saved'));
    }

    public function updateAiBehavior(Request $request): RedirectResponse
    {
        // Each shop's own AI behaviour (tone, holding line, its daily
        // model-call cap, burst wait): shop users save under
        // ai.{biz}.behavior; a platform admin edits the defaults.
        $data = $request->validate([
            'angry_holding' => ['required', 'boolean'],
            'honorific' => ['required', 'string', 'in:auto,apu,bhaiya,none'],
            'daily_llm_cap' => ['required', 'integer', 'min:0', 'max:100000'],
            'debounce_seconds' => ['required', 'integer', 'min:0', 'max:60'],
        ]);
        if ((bool) ($request->user()?->is_platform_admin) && ! \App\Support\ShopContext::isViewMode($request)) {
            $this->setLogged($request, 'ai.behavior', $data);
        } else {
            $biz = $this->shopBiz($request);
            $this->setLoggedBiz($request, $biz, "ai.{$biz}.behavior", 'ai.behavior', $data);
        }

        return back()->with('success', __('AI behaviour settings saved'));
    }

    public function storeKnowledge(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate(['title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:4000']]);
        $entry = \App\Models\KnowledgeEntry::create($data + ['business_id' => $biz]);
        $this->reindexKnowledgeSource($biz, 'knowledge_entry', (int) $entry->id, $entry);

        return back()->with('success', __('Knowledge added'));
    }

    public function updateKnowledge(Request $request, \App\Models\KnowledgeEntry $entry): RedirectResponse
    {
        $biz = \App\Support\ShopContext::id($request);
        abort_unless((int) $entry->business_id === $biz, 403);
        $data = $request->validate(['title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'max:4000']]);
        $entry->update($data);
        $this->reindexKnowledgeSource($biz, 'knowledge_entry', (int) $entry->id, $entry->fresh());

        return back()->with('success', __('Knowledge saved'));
    }

    public function deleteKnowledge(Request $request, \App\Models\KnowledgeEntry $entry): RedirectResponse
    {
        $biz = \App\Support\ShopContext::id($request);
        abort_unless((int) $entry->business_id === $biz, 403);
        $entryId = (int) $entry->id;
        $entry->delete();
        $this->reindexKnowledgeSource($biz, 'knowledge_entry', $entryId, null);

        return back()->with('success', __('Knowledge deleted'));
    }

    /** Save structured policy (delivery, payment, return, exchange, warranty, sizing, cod) & re-index. */
    public function savePolicy(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'type' => ['required', 'string', 'in:delivery,payment,return,exchange,warranty,sizing,cod'],
            'title' => ['required', 'string', 'max:160'],
            'content' => ['required', 'string', 'max:4000'],
            'is_active' => ['sometimes', 'boolean'],
            'inside_dhaka' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'outside_dhaka' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'free_delivery_min' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ]);

        if (! \App\Services\Ai\SchemaGuard::hasTable('policies')) {
            return back()->with('error', __('Policies table is not migrated yet.'));
        }

        $structured = null;
        if ($data['type'] === 'delivery') {
            $structured = array_filter([
                'inside_dhaka' => isset($data['inside_dhaka']) && $data['inside_dhaka'] !== '' ? (float) $data['inside_dhaka'] : null,
                'outside_dhaka' => isset($data['outside_dhaka']) && $data['outside_dhaka'] !== '' ? (float) $data['outside_dhaka'] : null,
                'free_delivery_min' => isset($data['free_delivery_min']) && $data['free_delivery_min'] !== '' ? (float) $data['free_delivery_min'] : null,
            ], fn ($v) => $v !== null);

            if (isset($structured['inside_dhaka'])) {
                $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', $structured['inside_dhaka']);
            }
            if (isset($structured['outside_dhaka'])) {
                $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', $structured['outside_dhaka']);
            }
        }

        $policy = \App\Models\Policy::updateOrCreate(
            ['business_id' => $biz, 'type' => $data['type']],
            [
                'title' => trim($data['title']),
                'content' => trim($data['content']),
                'structured_json' => $structured,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'updated_by' => $request->user()?->id,
            ],
        );

        $this->reindexKnowledgeSource($biz, 'policy', (int) $policy->id, $policy);
        app(\App\Services\Ai\AiAuditService::class)->record(
            action: 'policy_saved',
            actor: $request->user(),
            businessId: $biz,
            targetType: 'policy',
            targetId: (int) $policy->id,
            to: $data['type'].': '.mb_substr(trim($data['content']), 0, 200, 'UTF-8'),
        );

        return back()->with('success', __('Policy saved'));
    }

    /** Map a Facebook/Instagram post or ad ID to a product in this shop. */
    public function savePostMapping(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'post_id' => ['required', 'string', 'max:120'],
            'product_id' => ['nullable', 'integer'],
        ]);

        $postId = trim($data['post_id']);
        $productId = ! empty($data['product_id']) ? (int) $data['product_id'] : null;

        if ($productId !== null) {
            $product = \App\Models\Product::where('business_id', $biz)->find($productId);
            abort_unless($product !== null, 403);
        }

        if (\App\Services\Ai\SchemaGuard::hasColumn('products', 'post_ids')) {
            $allProducts = \App\Models\Product::where('business_id', $biz)->whereNotNull('post_ids')->get();
            foreach ($allProducts as $p) {
                $ids = array_values(array_filter(array_map('strval', (array) ($p->post_ids ?? [])), fn ($x) => $x !== $postId));
                if (count($ids) !== count((array) ($p->post_ids ?? []))) {
                    $p->post_ids = $ids;
                    $p->save();
                }
            }
            if ($productId !== null) {
                $target = \App\Models\Product::where('business_id', $biz)->find($productId);
                if ($target) {
                    $ids = array_values(array_unique(array_merge(array_map('strval', (array) ($target->post_ids ?? [])), [$postId])));
                    $target->post_ids = $ids;
                    $target->save();
                }
            }
        }

        if (\App\Services\Ai\SchemaGuard::hasTable('context_sources')) {
            $updated = \App\Models\ContextSource::forBusiness($biz)
                ->where('external_ref', $postId)
                ->update(['product_id' => $productId]);

            if ($updated === 0 && $productId !== null) {
                \App\Models\ContextSource::create([
                    'business_id' => $biz,
                    'conversation_id' => null,
                    'source_type' => 'post',
                    'external_ref' => $postId,
                    'product_id' => $productId,
                    'meta_json' => ['mapped_via' => 'settings_ui'],
                    'captured_at' => now(),
                ]);
            }
        }

        return back()->with('success', $productId ? __('Post mapped to product') : __('Post mapping cleared'));
    }

    /** Persist server-side Dismiss on an AI rule proposal so it stays hidden after reload. */
    public function dismissProposal(Request $request, \App\Models\AiRuleProposal $proposal): RedirectResponse
    {
        abort_unless((int) $proposal->business_id === \App\Support\ShopContext::id($request), 403);
        if (\App\Services\Ai\SchemaGuard::hasColumn('ai_rule_proposals', 'dismissed_at')) {
            $proposal->dismissed_at = now();
        } else {
            $proposal->status = 'dismissed';
        }
        $proposal->save();

        return back()->with('success', __('Suggestion dismissed'));
    }

    private function reindexKnowledgeSource(int $biz, string $sourceType, int $sourceId, mixed $model): void
    {
        try {
            if (! \App\Services\Ai\SchemaGuard::hasTable('knowledge_chunks')) {
                return;
            }
            $indexer = app(\App\Services\Ai\Pipeline\KnowledgeIndexer::class);
            if ($model === null) {
                $indexer->deleteSourceChunks($biz, $sourceType, $sourceId);
            } elseif ($sourceType === 'knowledge_entry' && $model instanceof \App\Models\KnowledgeEntry) {
                $indexer->indexKnowledgeEntry($model, false);
            } elseif ($sourceType === 'policy' && $model instanceof \App\Models\Policy) {
                $indexer->indexPolicy($model, false);
            }
            \App\Jobs\Ai\ReindexSellerKnowledgeJob::dispatch($biz, $sourceType, $sourceId, true);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function sellerAiSettingsPayload(int $biz): array
    {
        $svc = app(\App\Services\Ai\SellerAiSettingsService::class);
        $s = $svc->forBusiness($biz);
        $defaultHours = [];
        foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $day) {
            $defaultHours[$day] = ['open' => true, 'start' => '00:00', 'end' => '23:59'];
        }
        $storedHours = is_array($s->business_hours_json) ? $s->business_hours_json : [];
        foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $day) {
            if (isset($storedHours[$day]) && is_array($storedHours[$day])) {
                $defaultHours[$day] = [
                    'open' => (bool) ($storedHours[$day]['open'] ?? true),
                    'start' => (string) ($storedHours[$day]['start'] ?? '00:00'),
                    'end' => (string) ($storedHours[$day]['end'] ?? '23:59'),
                ];
            }
        }

        return [
            'ai_pipeline_mode' => $svc->rawPipelineMode($biz),
            'effective_pipeline_mode' => $svc->pipelineMode($biz),
            'force_legacy_all' => $svc->isForceLegacyAll(),
            'tone' => (string) ($s->tone ?: 'friendly'),
            'languages' => is_array($s->languages_json) && $s->languages_json !== [] ? array_values($s->languages_json) : ['bn', 'banglish', 'en'],
            'business_hours' => $defaultHours,
            'timezone' => 'Asia/Dhaka',
            'outside_hours_action' => in_array((string) $s->outside_hours_action, ['auto', 'draft', 'holding_reply'], true)
                ? (string) $s->outside_hours_action
                : 'auto',
            'handoff_sla_minutes' => (int) ($s->handoff_sla_minutes ?: 15),
            'ai_disclosure_enabled' => \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'ai_disclosure_enabled')
                ? (bool) ($s->ai_disclosure_enabled ?? false)
                : false,
            'daily_llm_cap' => \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'daily_llm_cap')
                ? (int) ($s->daily_llm_cap ?? 0)
                : 0,
            'channel_modes' => \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'channel_modes_json')
                ? (array) ($s->channel_modes_json ?? [])
                : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function policiesPayload(int $biz): array
    {
        if (! \App\Services\Ai\SchemaGuard::hasTable('policies')) {
            return [];
        }

        return \App\Models\Policy::forBusiness($biz)
            ->orderBy('type')
            ->get()
            ->map(fn (\App\Models\Policy $p) => [
                'id' => (int) $p->id,
                'type' => (string) $p->type,
                'title' => (string) $p->title,
                'content' => (string) $p->content,
                'structured_json' => (array) ($p->structured_json ?? []),
                'is_active' => (bool) $p->is_active,
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function postMappingsPayload(int $biz): array
    {
        $rows = [];
        $products = \App\Models\Product::where('business_id', $biz)->get(['id', 'name', 'sku'])->keyBy('id');

        if (\App\Services\Ai\SchemaGuard::hasColumn('products', 'post_ids')) {
            $mappedProds = \App\Models\Product::where('business_id', $biz)->whereNotNull('post_ids')->get(['id', 'name', 'post_ids']);
            foreach ($mappedProds as $p) {
                foreach ((array) ($p->post_ids ?? []) as $pid) {
                    $pidStr = trim((string) $pid);
                    if ($pidStr !== '') {
                        $rows[$pidStr] = [
                            'post_id' => $pidStr,
                            'source_type' => 'post',
                            'product_id' => (int) $p->id,
                            'product_name' => (string) $p->name,
                            'unmapped' => false,
                            'last_seen' => null,
                        ];
                    }
                }
            }
        }

        if (\App\Services\Ai\SchemaGuard::hasTable('context_sources')) {
            $sources = \App\Models\ContextSource::forBusiness($biz)
                ->whereNotNull('external_ref')
                ->whereIn('source_type', ['post', 'ad', 'comment', 'post_unmapped'])
                ->latest('id')
                ->limit(50)
                ->get();
            foreach ($sources as $s) {
                $ref = trim((string) $s->external_ref);
                if ($ref === '') {
                    continue;
                }
                $prodId = $s->product_id ? (int) $s->product_id : ($rows[$ref]['product_id'] ?? null);
                $rows[$ref] = [
                    'post_id' => $ref,
                    'source_type' => (string) $s->source_type,
                    'product_id' => $prodId,
                    'product_name' => $prodId ? ($products->get($prodId)?->name ?? '#'.$prodId) : null,
                    'unmapped' => $prodId === null,
                    'last_seen' => $s->captured_at ? \App\Support\DhakaTime::fmt($s->captured_at, 'd M, h:i A') : null,
                ];
            }
        }

        return array_values($rows);
    }

    /**
     * AI Training screen data: shop rules + delivery/COD + tone/language.
     * Delivery charges live in the same business keys the Rule Brain
     * reads for its {delivery_inside}/{delivery_outside} slots; the rest
     * is one per-shop training setting the talker prompt reads.
     */
    private function trainingData(int $biz): array
    {
        $t = (array) $this->settings->bizGet($biz, "ai.{$biz}.training", 'ai.training', []);

        return [
            'shop_rules' => array_values(array_filter((array) ($t['shop_rules'] ?? []), 'is_string')),
            'tone' => (string) ($t['tone'] ?? ''),
            'language' => in_array($t['language'] ?? '', ['auto', 'bn', 'en'], true) ? $t['language'] : 'auto',
            'delivery_inside' => (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60),
            'delivery_outside' => (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120),
            'delivery_time_inside' => (string) ($t['delivery_time_inside'] ?? ''),
            'delivery_time_outside' => (string) ($t['delivery_time_outside'] ?? ''),
            'cod_enabled' => (bool) ($t['cod_enabled'] ?? true),
            'advance_amount' => (string) ($t['advance_amount'] ?? ''),
            'bkash_number' => (string) ($t['bkash_number'] ?? ''),
            'exchange_rule' => (string) ($t['exchange_rule'] ?? ''),
            'return_rule' => (string) ($t['return_rule'] ?? ''),
            'shop_address' => (string) ($t['shop_address'] ?? ''),
            'opening_hours' => (string) ($t['opening_hours'] ?? ''),
            'suggestions' => array_values(array_filter((array) ($t['suggestions'] ?? []), 'is_array')),
        ];
    }

    private function saveTraining(Request $request, int $biz, array $patch): void
    {
        $current = (array) $this->settings->bizGet($biz, "ai.{$biz}.training", 'ai.training', []);
        $this->setLoggedBiz($request, $biz, "ai.{$biz}.training", 'ai.training', array_merge($current, $patch));
        try {
            \App\Jobs\Ai\ReindexSellerKnowledgeJob::dispatch($biz, 'training', $biz, false);
        } catch (\Throwable) {
        }
    }

    public function storeShopRule(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate(['rule' => ['required', 'string', 'max:300']]);
        $rules = $this->trainingData($biz)['shop_rules'];
        if (count($rules) >= 50) {
            return back()->with('error', __('50 shop rules is the limit - delete one first.'));
        }
        $rules[] = trim($data['rule']);
        $this->saveTraining($request, $biz, ['shop_rules' => array_slice($rules, 0, 50)]);

        return back()->with('success', __('Shop rule added'));
    }

    public function deleteShopRule(Request $request, int $index): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $rules = $this->trainingData($biz)['shop_rules'];
        abort_unless(isset($rules[$index]), 404);
        array_splice($rules, $index, 1);
        $this->saveTraining($request, $biz, ['shop_rules' => $rules]);

        return back()->with('success', __('Shop rule deleted'));
    }

    public function updateTrainingProfile(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'delivery_inside' => ['required', 'numeric', 'min:0', 'max:100000'],
            'delivery_outside' => ['required', 'numeric', 'min:0', 'max:100000'],
            'delivery_time_inside' => ['nullable', 'string', 'max:80'],
            'delivery_time_outside' => ['nullable', 'string', 'max:80'],
            'cod_enabled' => ['nullable', 'boolean'],
            'advance_amount' => ['nullable', 'string', 'max:80'],
            'bkash_number' => ['nullable', 'string', 'max:40'],
            'exchange_rule' => ['nullable', 'string', 'max:500'],
            'return_rule' => ['nullable', 'string', 'max:500'],
            'shop_address' => ['nullable', 'string', 'max:300'],
            'opening_hours' => ['nullable', 'string', 'max:80'],
            'tone' => ['nullable', 'string', 'max:500'],
            'language' => ['nullable', 'string', 'in:auto,bn,en'],
        ]);
        // Charges go to the business keys the brain already quotes from.
        $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', (float) $data['delivery_inside']);
        $this->setLoggedBiz($request, $biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', (float) $data['delivery_outside']);
        unset($data['delivery_inside'], $data['delivery_outside']);
        // The design's delivery form sends ONLY the two charges:
        // forcing defaults here wiped a saved COD-off / language on
        // every charge save. Absent fields stay as they were.
        if (array_key_exists('cod_enabled', $data) && $data['cod_enabled'] !== null) {
            $data['cod_enabled'] = (bool) $data['cod_enabled'];
        } else {
            unset($data['cod_enabled']);
        }
        if (empty($data['language'])) {
            unset($data['language']);
        }
        $data = array_filter($data, fn ($v) => $v !== null);
        $this->saveTraining($request, $biz, $data);

        // Mirror the facts into Knowledge so the brain can answer
        // delivery/COD questions from them (one entry, kept in sync).
        $t = $this->trainingData($biz);
        $lines = array_filter([
            'Delivery charge inside Dhaka ' . number_format($t['delivery_inside']) . ' taka, outside Dhaka ' . number_format($t['delivery_outside']) . ' taka.',
            $t['delivery_time_inside'] ? 'Delivery time inside Dhaka: ' . $t['delivery_time_inside'] . '.' : '',
            $t['delivery_time_outside'] ? 'Delivery time outside Dhaka: ' . $t['delivery_time_outside'] . '.' : '',
            $t['cod_enabled'] ? 'Cash on delivery (COD) is available.' : 'Cash on delivery is not available.',
            $t['advance_amount'] ? 'Advance payment: ' . $t['advance_amount'] . '.' : '',
            $t['bkash_number'] ? 'bKash number: ' . $t['bkash_number'] . '.' : '',
            $t['exchange_rule'] ? 'Exchange: ' . $t['exchange_rule'] : '',
            $t['return_rule'] ? 'Return: ' . $t['return_rule'] : '',
            $t['shop_address'] ? 'Shop address: ' . $t['shop_address'] . '.' : '',
            $t['opening_hours'] ? 'Opening hours: ' . $t['opening_hours'] . '.' : '',
        ]);
        \App\Models\KnowledgeEntry::updateOrCreate(
            ['business_id' => $biz, 'title' => 'Delivery & COD'],
            ['body' => implode("\n", $lines)]
        );

        return back()->with('success', __('AI training saved'));
    }

    /** Test box: ask as a customer; brain decides, talker phrases. */
    /** Live AI Test Bench: executes the EXACT SAME Unified AI v2 Pipeline in strict dry-run mode (zero side effects). */
    public function testTraining(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'text' => ['required', 'string', 'max:1000'],
            'channel' => ['nullable', 'string', 'in:tiktok,facebook,instagram,whatsapp'],
            'product_id' => ['nullable', 'integer'],
        ]);

        $channel = (string) ($data['channel'] ?? 'tiktok');
        $result = app(\App\Services\Ai\Pipeline\AiPipelineOrchestrator::class)->runDryRun(
            businessId: $biz,
            messageText: trim($data['text']),
            channel: $channel,
            opts: array_filter([
                'product_id' => $data['product_id'] ?? null,
            ]),
        );

        if (empty($result['matched'])) {
            $result['note'] = __('No reply generated for this input (Action: :action). Teach the right answer below if needed.', [
                'action' => (string) ($result['diagnostics']['final_action'] ?? 'NO_ACTION'),
            ]);
        }

        return response()->json($result);
    }

    /**
     * Right / Wrong Feedback & Layered Learning from Live AI Test Bench.
     * Routes seller corrections to the appropriate Knowledge / Policy layer:
     *   - right          -> logs positive approval in AiActivity
     *   - saved_qa       -> KnowledgeEntry (+ auto reindex)
     *   - brain_rule     -> AiRule (keyword rule across all 4 channels)
     *   - shop_rule      -> ai.{biz}.training['shop_rules'] (+ auto reindex)
     *   - style          -> ai.{biz}.training['tone']
     *   - price_product | order_parsing -> AiRuleProposal for validated review (+ optional Saved Q&A)
     */
    public function teachTraining(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'feedback' => ['nullable', 'string', 'in:right,wrong'],
            'correction_type' => ['nullable', 'string', 'in:saved_qa,brain_rule,shop_rule,price_product,style,order_parsing'],
            'question' => ['required', 'string', 'max:250'],
            'answer' => ['nullable', 'string', 'max:4000'],
            'keywords' => ['nullable', 'string', 'max:300'],
            'rule_action' => ['nullable', 'string', 'in:answer,draft,handover,hide'],
        ]);

        $feedback = (string) ($data['feedback'] ?? 'wrong');
        $question = trim((string) $data['question']);
        $answer = trim((string) ($data['answer'] ?? ''));

        if ($feedback === 'right') {
            if (\App\Services\Ai\SchemaGuard::hasTable('ai_activity')) {
                \App\Models\AiActivity::create([
                    'business_id' => $biz,
                    'action' => 'test_bench_approved',
                    'detail' => 'Approved Test Bench reply for: '.mb_substr($question, 0, 120, 'UTF-8'),
                    'source' => 'ai_first',
                ]);
            }

            return back()->with('success', __('Marked as correct — logged in AI diagnostics.'));
        }

        if ($answer === '') {
            return back()->with('error', __('Please write the correct answer or instruction.'));
        }

        $type = (string) ($data['correction_type'] ?? 'saved_qa');

        if ($type === 'brain_rule') {
            $matchText = trim((string) ($data['keywords'] ?? '')) ?: mb_substr($question, 0, 160, 'UTF-8');
            $ruleAction = (string) ($data['rule_action'] ?? 'answer');
            \App\Models\AiRule::updateOrCreate(
                ['business_id' => $biz, 'trigger_type' => 'keyword', 'match_text' => $matchText],
                [
                    'name' => 'Test Bench: '.mb_substr($question, 0, 80, 'UTF-8'),
                    'action' => $ruleAction,
                    'reply_template' => $ruleAction === 'hide' ? null : $answer,
                    'active' => true,
                ]
            );

            return back()->with('success', __('Brain Rule saved — active across TikTok, Messenger, Instagram, WhatsApp & Test Bench.'));
        }

        if ($type === 'shop_rule') {
            $rules = $this->trainingData($biz)['shop_rules'];
            if (! in_array($answer, $rules, true)) {
                $rules[] = mb_substr($answer, 0, 300, 'UTF-8');
                $this->saveTraining($request, $biz, ['shop_rules' => array_slice($rules, 0, 50)]);
            }

            return back()->with('success', __('Shop Rule added — synced across all channels.'));
        }

        if ($type === 'style') {
            $this->saveTraining($request, $biz, ['tone' => mb_substr($answer, 0, 500, 'UTF-8')]);

            return back()->with('success', __('Response style updated — applied across all channels.'));
        }

        if (in_array($type, ['price_product', 'order_parsing'], true)) {
            \App\Models\AiRuleProposal::create([
                'business_id' => $biz,
                'title' => ($type === 'price_product' ? 'Product/Price Correction: ' : 'Order/Parsing Issue: ').mb_substr($question, 0, 100, 'UTF-8'),
                'detail' => "Customer input: {$question}\nExpected reply/behavior: {$answer}",
                'rule_data' => [
                    'source' => 'test_bench',
                    'correction_type' => $type,
                    'new_rule' => [
                        'name' => 'Correction: '.mb_substr($question, 0, 70, 'UTF-8'),
                        'trigger_type' => 'keyword',
                        'match_text' => mb_substr($question, 0, 160, 'UTF-8'),
                        'action' => 'answer',
                        'reply_template' => $answer,
                    ],
                ],
                'status' => 'pending',
            ]);

            return back()->with('success', __('Correction submitted as a Rule Proposal for review (never mutates core catalog silently).'));
        }

        // Default (`saved_qa`): Save to KnowledgeEntry (auto-reindexed via AiKnowledgeReindexObserver)
        \App\Models\KnowledgeEntry::updateOrCreate(
            ['business_id' => $biz, 'title' => mb_substr($question, 0, 160, 'UTF-8')],
            ['body' => $answer]
        );

        return back()->with('success', __('Answer saved — the Unified AI will use it across all channels from now on.'));
    }

    /**
     * Learn from past chats: read recent customer messages + staff
     * replies (inbox + comments), ask the AI for shop rules / Q&A the
     * staff already follow. Suggestions only — nothing enters the
     * brain until the owner approves it below.
     */
    public function learnFromChats(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $pairs = [];
        $staff = \App\Models\ChatMessage::where('business_id', $biz)
            ->where('direction', 'out')->where('sender', 'staff')
            ->orderByDesc('id')->limit(60)->get();
        foreach ($staff as $msg) {
            $before = \App\Models\ChatMessage::where('conversation_id', $msg->conversation_id)
                ->where('direction', 'in')->where('id', '<', $msg->id)
                ->orderByDesc('id')->first();
            if ($before) {
                $pairs[] = 'Customer: ' . mb_substr((string) $before->body, 0, 200) . "\nStaff: " . mb_substr((string) $msg->body, 0, 300);
            }
        }
        $replies = \App\Models\CommentReply::where('business_id', $biz)
            ->where('sender', 'staff')->orderByDesc('id')->limit(40)->get();
        foreach ($replies as $reply) {
            $comment = \App\Models\Comment::find($reply->comment_id);
            if ($comment) {
                $pairs[] = 'Customer comment: ' . mb_substr((string) $comment->body, 0, 200) . "\nStaff: " . mb_substr((string) $reply->body, 0, 300);
            }
        }
        if ($pairs === []) {
            return back()->with('error', __('No past staff replies found yet. Reply to some customers first, then learn from those chats.'));
        }
        $known = $this->trainingData($biz);
        $prompt = "You learn how a Bangladeshi online shop answers customers, from real past chats.\n"
            . "Suggest at most 8 things worth teaching the shop's AI: shop rules staff follow, and saved question-answer pairs.\n"
            . "Only suggest what the chats actually show. Never invent prices, charges or promises. Skip anything already known.\n"
            . 'Already known shop rules: ' . json_encode($known['shop_rules'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Reply with ONLY a JSON array, each item either {\"type\":\"rule\",\"rule\":\"...\"} or {\"type\":\"qa\",\"question\":\"...\",\"answer\":\"...\"}. No other text.\n\n"
            . implode("\n---\n", array_slice($pairs, 0, 40));
        $result = app(\App\Services\AiTalkerService::class)->complete($biz, $prompt, 900);
        if (! $result) {
            return back()->with('error', __('The AI model is not available right now, so nothing was learned. Check AI Reply settings and try again.'));
        }
        $json = trim((string) $result['text']);
        $start = strpos($json, '[');
        $end = strrpos($json, ']');
        $items = ($start !== false && $end !== false) ? json_decode(substr($json, $start, $end - $start + 1), true) : null;
        $suggestions = [];
        foreach ((array) $items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (($item['type'] ?? '') === 'rule' && trim((string) ($item['rule'] ?? '')) !== '') {
                $suggestions[] = ['type' => 'rule', 'rule' => mb_substr(trim((string) $item['rule']), 0, 300)];
            } elseif (($item['type'] ?? '') === 'qa' && trim((string) ($item['question'] ?? '')) !== '' && trim((string) ($item['answer'] ?? '')) !== '') {
                $suggestions[] = ['type' => 'qa', 'question' => mb_substr(trim((string) $item['question']), 0, 160), 'answer' => mb_substr(trim((string) $item['answer']), 0, 1000)];
            }
        }
        if ($suggestions === []) {
            return back()->with('error', __('The AI found nothing new to learn from these chats.'));
        }
        $this->saveTraining($request, $biz, ['suggestions' => array_slice($suggestions, 0, 8)]);

        return back()->with('success', __('Suggestions ready - approve the ones that are right'));
    }

    public function approveSuggestion(Request $request, int $index): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $t = $this->trainingData($biz);
        abort_unless(isset($t['suggestions'][$index]), 404);
        $s = $t['suggestions'][$index];
        if (($s['type'] ?? '') === 'rule') {
            $rules = $t['shop_rules'];
            if (! in_array($s['rule'], $rules, true)) {
                $rules[] = $s['rule'];
            }
            $this->saveTraining($request, $biz, ['shop_rules' => array_slice($rules, 0, 50)]);
        } else {
            \App\Models\KnowledgeEntry::updateOrCreate(
                ['business_id' => $biz, 'title' => $s['question']],
                ['body' => $s['answer']]
            );
        }
        $rest = $t['suggestions'];
        array_splice($rest, $index, 1);
        $this->saveTraining($request, $biz, ['suggestions' => $rest]);

        return back()->with('success', __('Added to the brain'));
    }

    public function rejectSuggestion(Request $request, int $index): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $rest = $this->trainingData($biz)['suggestions'];
        abort_unless(isset($rest[$index]), 404);
        array_splice($rest, $index, 1);
        $this->saveTraining($request, $biz, ['suggestions' => $rest]);

        return back()->with('success', __('Suggestion removed'));
    }

    public function approveProposal(Request $request, \App\Models\AiRuleProposal $proposal): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        abort_unless((int) $proposal->business_id === $biz, 403);
        if ($proposal->status !== 'pending') {
            // State discipline (Hunt Y2-6): a decided proposal is
            // finished — approving again must never duplicate a rule
            // or append a template sentence twice.
            return back()->with('error', __('This proposal was already decided.'));
        }
        $data = $proposal->rule_data ?? [];
        $actionable = ! empty($data['new_rule']) || ! empty($data['edit_rule_match']);
        if (! empty($data['new_rule'])) {
            // The 3-corrections loop may already have created this
            // exact rule as a DRAFT (active = false, owner decision
            // 2026-12-20). Approving the proposal is the approval
            // that draft was waiting for: switch that row on instead
            // of creating a twin.
            $draft = \App\Models\AiRule::where('business_id', $biz)
                ->where('trigger_type', $data['new_rule']['trigger_type'] ?? 'keyword')
                ->where('match_text', $data['new_rule']['match_text'] ?? '')
                ->first();
            if ($draft) {
                $draft->update(['active' => true, 'reply_template' => $data['new_rule']['reply_template'] ?? $draft->reply_template,
                    'action' => $data['new_rule']['action'] ?? $draft->action]);
            } else {
                \App\Models\AiRule::create($data['new_rule'] + ['business_id' => $biz, 'active' => true]);
            }
        }
        if (! empty($data['edit_rule_match'])) {
            $rule = \App\Models\AiRule::where('business_id', $biz)->where('match_text', $data['edit_rule_match'])->first();
            if ($rule && ! empty($data['append_template'])) {
                $rule->reply_template = rtrim((string) $rule->reply_template) . $data['append_template'];
                $rule->save();
            }
        }
        $proposal->status = 'approved';
        $proposal->save();

        if (! $actionable) {
            // A staff-edit proposal carries no rule change (Hunt
            // Y2-7): approving it acknowledges the record, it does
            // not teach the AI anything — and the flash must not
            // claim a rule changed.
            return back()->with('success', __('Marked as noted - this proposal only records a staff edit, so no rule changed.'));
        }

        return back()->with('success', __('Proposal approved'));
    }

    public function rejectProposal(Request $request, \App\Models\AiRuleProposal $proposal): RedirectResponse
    {
        abort_unless((int) $proposal->business_id === \App\Support\ShopContext::id($request), 403);
        if ($proposal->status !== 'pending') {
            // Rejecting an already-approved proposal must not rewrite
            // its record while its rule stays live (Hunt Y2-6).
            return back()->with('error', __('This proposal was already decided.'));
        }
        $proposal->status = 'rejected';
        $proposal->save();

        return back()->with('success', __('Proposal rejected'));
    }

    // ---------- Messaging Channels (Meta connection) ----------

    /** The channels prop shape for non-platform users: same keys, no values. */
    private function emptyChannelView(array $extraKeys): array
    {
        $view = ['account_id' => '', 'token_set' => false];
        foreach ($extraKeys as $k) {
            $view[$k] = '';
        }

        return $view;
    }

    private function channelView(string $channel, array $extraKeys): array
    {
        $cfg = (array) $this->settings->get("channels.{$channel}", []);
        $view = [
            'account_id' => (string) ($cfg['account_id'] ?? ''),
            'token_set' => ! empty($cfg['token_enc']),
        ];
        foreach ($extraKeys as $k) {
            $view[$k] = (string) ($cfg[$k] ?? '');
        }

        return $view;
    }

    public function updateChannels(Request $request): RedirectResponse
    {
        // meta.* and channels.* are the PLATFORM's single Meta connection
        // (one app, one set of channel tokens for every shop). A seller
        // saving this tab would replace the credentials for the whole
        // platform, so it is platform admin only.
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate([
            'app_id' => ['nullable', 'string', 'max:40'],
            'app_secret' => ['nullable', 'string', 'max:200'],
            'facebook_account_id' => ['nullable', 'string', 'max:40'],
            'facebook_page_name' => ['nullable', 'string', 'max:120'],
            'facebook_token' => ['nullable', 'string', 'max:2000'],
            'whatsapp_account_id' => ['nullable', 'string', 'max:40'],
            'whatsapp_waba_id' => ['nullable', 'string', 'max:40'],
            'whatsapp_phone_number' => ['nullable', 'string', 'max:40'],
            'whatsapp_token' => ['nullable', 'string', 'max:2000'],
            'instagram_account_id' => ['nullable', 'string', 'max:40'],
            'instagram_username' => ['nullable', 'string', 'max:120'],
            'instagram_token' => ['nullable', 'string', 'max:2000'],
        ]);
        // All saves go through setLogged so the Change History shows
        // them like every other settings save (secret values are
        // masked at display time by maskHistoryValue).
        $this->setLogged($request, 'meta.app_id', trim((string) ($data['app_id'] ?? '')));
        $trimmedAppSecret = trim((string) ($data['app_secret'] ?? ''));
        if ($trimmedAppSecret !== '') {
            $this->setLogged($request, 'meta.app_secret_enc', \App\Services\MetaGraphService::encrypt($trimmedAppSecret));
        }
        if ((string) $this->settings->get('meta.verify_token', '') === '') {
            $this->setLogged($request, 'meta.verify_token', 'skaleup_' . \Illuminate\Support\Str::random(24));
        }
        $this->setLogged($request, 'channels.business_id', (int) ($request->user()?->business_id ?? 0) ?: (\App\Support\ShopContext::adminShopId() ?: (int) $this->settings->get('channels.business_id', 1)));
        $map = [
            'facebook' => ['account_id' => 'facebook_account_id', 'page_name' => 'facebook_page_name', 'token' => 'facebook_token'],
            'whatsapp' => ['account_id' => 'whatsapp_account_id', 'waba_id' => 'whatsapp_waba_id', 'phone_number' => 'whatsapp_phone_number', 'token' => 'whatsapp_token'],
            'instagram' => ['account_id' => 'instagram_account_id', 'username' => 'instagram_username', 'token' => 'instagram_token'],
        ];
        foreach ($map as $channel => $fields) {
            $cfg = (array) $this->settings->get("channels.{$channel}", []);
            foreach ($fields as $key => $input) {
                if ($key === 'token') {
                    if (! empty($data[$input])) {
                        $cfg['token_enc'] = \App\Services\MetaGraphService::encrypt($data[$input]);
                    }
                } else {
                    $cfg[$key] = trim((string) ($data[$input] ?? ''));
                }
            }
            $this->setLogged($request, "channels.{$channel}", $cfg);
        }

        // ধাপ ৫: keep the platform shop's connection ROW in sync with
        // this global form (creates it on first save, refreshes the
        // token on rotation), so per-seller routing and the platform
        // form never disagree about the platform's own connection.
        app(\App\Services\ChannelConnectionService::class)->migrateLegacyGlobal();

        return back()->with('success', __('Messaging channels saved'));
    }

    public function checkChannel(Request $request): \Illuminate\Http\JsonResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $channel = (string) $request->input('channel', '');
        abort_unless(in_array($channel, ['facebook', 'whatsapp', 'instagram'], true), 422);

        return response()->json(app(\App\Services\MetaGraphService::class)->check($channel));
    }

    // ---------- Seller Packages → Point Packs (M19; platform admin only) ----------

    private function packData(Request $request): array
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'price_bdt' => ['required', 'numeric', 'min:0'],
            'credits' => ['required', 'integer', 'min:1', 'max:100000000'],
            'validity_type' => ['required', \Illuminate\Validation\Rule::in(['monthly', 'yearly_wallet', 'custom'])],
            'validity_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'active' => ['sometimes', 'boolean'],
            'features' => ['sometimes', 'array'],
            'features.*' => [\Illuminate\Validation\Rule::in(array_keys(\App\Models\PointPack::FEATURE_CATALOG))],
            'custom_features' => ['nullable', 'string', 'max:2000'],
        ]);

        if (($data['validity_type'] ?? '') === 'custom' && empty($data['validity_days'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'validity_days' => __('Enter how many days this custom pack lasts (1 to 3650).'),
            ]);
        }

        return $data;
    }

    public function storePackage(Request $request): RedirectResponse
    {
        $data = $this->packData($request);
        $attrs = [
            'name' => $data['name'], 'price_bdt' => $data['price_bdt'], 'credits' => $data['credits'],
            'validity_type' => $data['validity_type'], 'features' => array_values($data['features'] ?? []),
            'is_active' => true, 'sort' => (int) (\App\Models\PointPack::max('sort') ?? 0) + 1,
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('point_packs', 'validity_days')) {
            // Days belong to custom packs only: a monthly pack is 30
            // days and a yearly wallet 12 months, so stray days left in
            // the hidden form field must never shorten/stretch them.
            $attrs['validity_days'] = $data['validity_type'] === 'custom'
                ? (int) $data['validity_days']
                : null;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('point_packs', 'custom_features')) {
            $attrs['custom_features'] = trim((string) ($data['custom_features'] ?? '')) ?: null;
        }
        \App\Models\PointPack::create($attrs);

        return back()->with('success', __('Pack created'));
    }

    public function updatePackage(Request $request, \App\Models\PointPack $package): RedirectResponse
    {
        $data = $this->packData($request);
        $attrs = [
            'name' => $data['name'], 'price_bdt' => $data['price_bdt'], 'credits' => $data['credits'],
            'validity_type' => $data['validity_type'], 'features' => array_values($data['features'] ?? []),
            'is_active' => (bool) ($data['active'] ?? $package->is_active),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('point_packs', 'validity_days')) {
            // Days belong to custom packs only (see storePackage): the
            // edit form carries the old effective days in a hidden
            // field, so switching custom->monthly or monthly->yearly
            // would otherwise keep 45/30 days under the new type.
            $attrs['validity_days'] = $data['validity_type'] === 'custom'
                ? (int) $data['validity_days']
                : null;
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('point_packs', 'custom_features')) {
            $attrs['custom_features'] = trim((string) ($data['custom_features'] ?? '')) ?: null;
        }
        $package->update($attrs);

        return back()->with('success', __('Pack saved'));
    }

    /** Save shared per-shop Meta App ID & App Secret used across Messenger & WhatsApp Direct (Step 3). */
    public function updateSharedMetaApp(Request $request): RedirectResponse
    {
        $biz = $this->shopBiz($request);
        $data = $request->validate([
            'app_id' => ['nullable', 'string', 'max:64'],
            'app_secret' => ['nullable', 'string', 'max:256'],
        ]);

        $appId = trim((string) ($data['app_id'] ?? ''));
        $appSecret = trim((string) ($data['app_secret'] ?? ''));

        $this->setLogged($request, "channels.{$biz}.meta_app_id", $appId);
        if ($appSecret !== '') {
            $enc = \App\Services\MetaGraphService::encrypt($appSecret);
            $this->setLogged($request, "channels.{$biz}.meta_app_secret_enc", $enc);
        }

        // Sync to existing Facebook channel connection so webhook signature checks stay in sync.
        if (\App\Services\Ai\SchemaGuard::hasTable('channel_connections')) {
            $fbConn = \App\Models\ChannelConnection::where('business_id', $biz)->where('channel', 'facebook')->first();
            if ($fbConn) {
                if ($appId !== '') {
                    $fbConn->app_id = $appId;
                }
                if ($appSecret !== '') {
                    $fbConn->app_secret_enc = \App\Services\MetaGraphService::encrypt($appSecret);
                }
                $fbConn->save();
            }
        }

        // Sync to existing WhatsApp Direct account if present.
        if (\App\Services\Ai\SchemaGuard::hasTable('whatsapp_accounts')) {
            $wa = \App\Models\WhatsAppAccount::forBusiness($biz)->latest('id')->first();
            if ($wa) {
                if ($appId !== '') {
                    $wa->app_id = $appId;
                }
                if ($appSecret !== '') {
                    $wa->app_secret_enc = $appSecret;
                }
                $wa->save();
            }
        }

        return back()->with('success', __('Shared Meta App credentials saved'));
    }

    /** Platform Admin: configure visible/hidden sidebar modules for a specific seller business (Step 4). */
    public function updateSellerFeaturesMenu(Request $request): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'hidden' => ['present', 'array'],
            'hidden.*' => ['string', 'max:60'],
        ]);
        $targetBiz = (int) $data['business_id'];
        if (\App\Support\ShopContext::isAdminShop($targetBiz)) {
            return back()->with('error', __('Cannot hide menus on the platform admin workspace.'));
        }
        $hidden = array_values(array_diff($data['hidden'], ['Dashboard', 'Settings']));
        $this->setLogged($request, "business.{$targetBiz}.hidden_menus", $hidden);

        return back()->with('success', __('Seller menu visibility updated'));
    }

    public function deletePackage(Request $request, \App\Models\PointPack $package): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        if (\App\Models\BusinessWallet::where('pack_id', $package->id)->exists()) {
            return back()->with('error', __('A seller is on this pack - deactivate it instead of deleting'));
        }
        $package->delete();

        return back()->with('success', __('Pack deleted'));
    }

    /** M19 pricing switches — everything about points is set here. */
    public function updatePricing(Request $request): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate([
            'points_per_order' => ['required', 'integer', 'min:1', 'max:100'],
            'onboarding_fee_bdt' => ['required', 'numeric', 'min:0'],
            'onboarding_fee_enabled' => ['required', 'boolean'],
            'low_balance_threshold' => ['required', 'integer', 'min:0', 'max:100000'],
            'payment_instructions' => ['nullable', 'string', 'max:1000'],
            'enforcement_enabled' => ['required', 'boolean'],
        ]);
        $this->setLogged($request, 'pricing.points_per_order', (int) $data['points_per_order']);
        $this->setLogged($request, 'pricing.onboarding_fee_bdt', (float) $data['onboarding_fee_bdt']);
        $this->setLogged($request, 'pricing.onboarding_fee_enabled', (bool) $data['onboarding_fee_enabled']);
        $this->setLogged($request, 'pricing.low_balance_threshold', (int) $data['low_balance_threshold']);
        $this->setLogged($request, 'pricing.payment_instructions', (string) ($data['payment_instructions'] ?? ''));
        $this->setLogged($request, 'pricing.enforcement_enabled', (bool) $data['enforcement_enabled']);

        return back()->with('success', __('Pricing settings saved'));
    }

    /** Registration verification switches — platform admin only. */
    public function updateRegistration(Request $request): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate([
            'verify_enabled' => ['required', 'boolean'],
            // Stored as a plain string — never let it become a number.
            'verify_channel' => ['required', 'string', \Illuminate\Validation\Rule::in(['sms', 'email', 'both'])],
        ]);
        $this->setLogged($request, 'registration.verify_enabled', (bool) $data['verify_enabled']);
        $this->setLogged($request, 'registration.verify_channel', (string) $data['verify_channel']);

        return back()->with('success', __('Registration verification settings saved'));
    }
}
