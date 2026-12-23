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
