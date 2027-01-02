<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Seller & Admin endpoints for direct WhatsApp Cloud API credentials, 5-check test,
 * WABA subscription, template sync & purpose mapping, reconnect, disconnect, and admin toggle.
 */
class WhatsAppSettingsController extends Controller
{
    public function __construct(
        private readonly WhatsAppConnectionService $connections,
        private readonly WhatsAppTemplateService $templates,
        private readonly SellerAiSettingsService $sellerSettings,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $enabled = $this->sellerSettings->whatsappDirectEnabled($biz);
        $account = $this->connections->forBusiness($biz);

        $state = 'configuration_required';
        if (! $enabled) {
            $state = 'configuration_required';
        } elseif ($account) {
            $state = match ((string) $account->status) {
                \App\Models\WhatsAppAccount::STATUS_CONNECTED => 'connected',
                \App\Models\WhatsAppAccount::STATUS_PENDING => 'pending',
                \App\Models\WhatsAppAccount::STATUS_NEEDS_ATTENTION => 'needs_attention',
                \App\Models\WhatsAppAccount::STATUS_DISCONNECTED => 'disconnected',
                default => (string) $account->status,
            };
        }

        return response()->json([
            'ok' => true,
            'enabled' => $enabled,
            'state' => $state,
            'account' => $this->connections->safeSummary($account),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);

        $existing = $this->connections->forBusiness($biz);
        $data = $request->validate([
            'app_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]*$/'],
            'waba_id' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[0-9]+$/'],
            'phone_number_id' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[0-9]+$/'],
            'access_token' => [$existing ? 'nullable' : 'required', 'string', 'min:10', 'max:1000'],
            'app_secret' => [$existing ? 'nullable' : 'required', 'string', 'min:8', 'max:256'],
            'consent' => ['required', 'accepted'],
        ]);

        $this->connections->saveCredentials($biz, $data, $request->user());

        return back()->with('success', __('WhatsApp credentials saved. Copy the Callback URL and Verify Token into Meta, then run Test Connection.'));
    }

    public function reconnect(Request $request): RedirectResponse
    {
        return $this->connect($request);
    }

    public function test(Request $request): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);

        $account = $this->connections->forBusiness($biz);
        if (! $account) {
            return response()->json(['ok' => false, 'message' => 'Save your WhatsApp credentials first.'], 422);
        }

        $data = $request->validate([
            'test_recipient' => ['nullable', 'string', 'max:32'],
        ]);

        $report = $this->connections->testConnection($account, $data['test_recipient'] ?? null);

        return response()->json([
            'ok' => $report['overall_ok'],
            'account' => $this->connections->safeSummary($account->fresh()),
            'report' => $report,
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);

        $account = $this->connections->forBusiness($biz);
        if (! $account) {
            return response()->json(['ok' => false, 'detail' => 'Save your WhatsApp credentials first.'], 422);
        }

        $res = $this->connections->subscribeWaba($account);

        return response()->json([
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'account' => $this->connections->safeSummary($account->fresh()),
        ], $res['ok'] ? 200 : 422);
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $biz = $this->resolveBusinessId($request);
        $account = $this->connections->forBusiness($biz);
        if ($account) {
            $this->connections->disconnect($account, $request->user());
        }

        return back()->with('success', __('WhatsApp disconnected. All conversation history is preserved.'));
    }

    /** Step 6: List synced templates for this shop (tenant-scoped). */
    public function templates(Request $request): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);
        $account = $this->connections->forBusiness($biz);

        return response()->json([
            'ok' => true,
            'templates' => $this->templates->listForBusiness($biz, $account),
            'purposes' => WhatsAppTemplateService::PURPOSES,
            'param_sources' => WhatsAppTemplateService::PARAM_SOURCES,
            'meta_templates_url' => (string) config('whatsapp.meta_urls.whatsapp_manager_templates', ''),
        ]);
    }

    /** Step 6: Sync message templates from the seller's WABA via Graph API. */
    public function syncTemplates(Request $request): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);

        $account = $this->connections->forBusiness($biz);
        if (! $account) {
            return response()->json(['ok' => false, 'message' => 'Save your WhatsApp credentials first.'], 422);
        }

        $res = $this->templates->syncForAccount($account, $request->user());

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** Step 6: Map/unmap a template to an order/utility purpose + ordered parameter list. */
    public function mapTemplatePurpose(Request $request, int $template): JsonResponse
    {
        $biz = $this->resolveBusinessId($request);
        $this->ensureEnabled($biz);

        $data = $request->validate([
            'purpose' => ['nullable', 'string', 'max:64'],
            'param_map' => ['nullable', 'array', 'max:10'],
            'param_map.*' => ['string', 'max:64'],
        ]);

        $updated = $this->templates->mapPurpose(
            businessId: $biz,
            templateId: $template,
            purpose: $data['purpose'] ?? null,
            paramMap: array_values((array) ($data['param_map'] ?? [])),
            actor: $request->user(),
        );

        $account = $this->connections->forBusiness($biz);

        return response()->json([
            'ok' => true,
            'template' => $this->templates->toArray($updated),
            'templates' => $this->templates->listForBusiness($biz, $account),
        ]);
    }

    /** Platform Admin switch: enable/disable direct WhatsApp for a seller (with audit log). */
    public function adminToggleDirect(Request $request, Business $business): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);

        $this->sellerSettings->setWhatsappDirectEnabled((int) $business->id, (bool) $data['enabled'], $request->user());

        return back()->with('success', __('WhatsApp Direct setting updated.'));
    }

    /** Step 9: Platform Admin per-seller WhatsApp usage summary (strictly zero secrets). */
    public function adminUsage(Request $request): JsonResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);

        $since24h = now()->subHours(24);
        $since30d = now()->subDays(30);

        $accounts = \App\Services\Ai\SchemaGuard::hasTable('whatsapp_accounts')
            ? \App\Models\WhatsAppAccount::all()->keyBy('business_id')
            : collect();

        $enabledMap = \App\Services\Ai\SchemaGuard::hasTable('seller_settings')
            && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'whatsapp_direct_enabled')
            ? \App\Models\SellerSetting::pluck('whatsapp_direct_enabled', 'business_id')->all()
            : [];

        $rows = Business::orderBy('id')->get(['id', 'name'])->map(function (Business $b) use ($accounts, $enabledMap, $since24h, $since30d) {
            $acc = $accounts->get($b->id);
            $waConvIds = \App\Models\Conversation::where('business_id', $b->id)
                ->where('channel', 'whatsapp')
                ->pluck('id');

            $in24h = $waConvIds->isEmpty() ? 0 : \App\Models\ChatMessage::whereIn('conversation_id', $waConvIds)
                ->where('direction', 'in')
                ->where('created_at', '>=', $since24h)
                ->count();
            $out24h = $waConvIds->isEmpty() ? 0 : \App\Models\ChatMessage::whereIn('conversation_id', $waConvIds)
                ->where('direction', 'out')
                ->where('created_at', '>=', $since24h)
                ->count();
            $out30d = $waConvIds->isEmpty() ? 0 : \App\Models\ChatMessage::whereIn('conversation_id', $waConvIds)
                ->where('direction', 'out')
                ->where('created_at', '>=', $since30d)
                ->count();

            $tplCount = \App\Services\Ai\SchemaGuard::hasTable('whatsapp_templates')
                ? \App\Models\WhatsAppTemplate::where('business_id', $b->id)->count()
                : 0;
            $tplApproved = \App\Services\Ai\SchemaGuard::hasTable('whatsapp_templates')
                ? \App\Models\WhatsAppTemplate::where('business_id', $b->id)->where('status', 'APPROVED')->count()
                : 0;
            $notif30d = \App\Services\Ai\SchemaGuard::hasTable('whatsapp_notification_log')
                ? \Illuminate\Support\Facades\DB::table('whatsapp_notification_log')
                    ->where('business_id', $b->id)
                    ->where('created_at', '>=', $since30d)
                    ->count()
                : 0;

            return [
                'business_id' => $b->id,
                'shop_name' => $b->name,
                'whatsapp_direct_enabled' => (bool) ($enabledMap[$b->id] ?? false),
                'account_status' => $acc?->status ?? 'not_configured',
                'display_phone_number' => $acc?->display_phone_number,
                'quality_rating' => $acc?->quality_rating,
                'messages_in_24h' => $in24h,
                'messages_out_24h' => $out24h,
                'messages_out_30d' => $out30d,
                'templates_count' => $tplCount,
                'templates_approved' => $tplApproved,
                'notification_logs_30d' => $notif30d,
            ];
        })->values()->all();

        return response()->json([
            'ok' => true,
            'sellers' => $rows,
        ]);
    }

    private function resolveBusinessId(Request $request): int
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403, 'Select a shop to manage WhatsApp settings.');

        return $biz;
    }

    private function ensureEnabled(int $biz): void
    {
        abort_unless($this->sellerSettings->whatsappDirectEnabled($biz), 403, 'WhatsApp Direct is not enabled for this shop yet.');
    }
}
