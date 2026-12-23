<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Seller & Admin endpoints for direct WhatsApp Cloud API credentials, 5-check test,
 * WABA subscription, reconnect, disconnect, and admin per-seller enable switch.
 */
class WhatsAppSettingsController extends Controller
{
    public function __construct(
        private readonly WhatsAppConnectionService $connections,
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
