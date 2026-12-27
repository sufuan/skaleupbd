<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Platform-admin only: the Zernio API key + webhook secret (encrypted,
 * blank keeps the saved value, only last-4 ever shown) and the
 * account-to-shop mapping. The key is the platform's, never a
 * seller's - sellers never see this surface.
 */
class ZernioSettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function status(Request $request): JsonResponse|\Inertia\Response
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);

        $biz = ShopContext::id($request);
        $adminView = app(ZernioService::class)->adminView();
        $shopStatus = $biz > 0
            ? app(\App\Services\Zernio\ZernioConnectService::class)->statusForBusiness($biz)
            : null;

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'zernio' => $adminView,
                'shop_status' => $shopStatus,
            ]);
        }

        return \Inertia\Inertia::render('Settings/AdminZernioStatus', [
            'zernio' => $adminView,
            'shopStatus' => $shopStatus,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'api_key_label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'max_connected_accounts' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'clear_billing_block' => ['sometimes', 'boolean'],
        ]);
        $apiKeyUpdated = false;
        $secretUpdated = false;
        foreach (['api_key' => 'zernio.api_key_enc', 'webhook_secret' => 'zernio.webhook_secret_enc'] as $field => $key) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value !== '') {
                $this->settings->set($key, MetaGraphService::encrypt($value), (int) $request->user()->id);
                if ($field === 'api_key') {
                    $apiKeyUpdated = true;
                } else {
                    $secretUpdated = true;
                }
            }
        }
        if (array_key_exists('api_key_label', $data)) {
            $this->settings->set('zernio.api_key_label', trim((string) ($data['api_key_label'] ?? '')), (int) $request->user()->id);
        }
        if (array_key_exists('max_connected_accounts', $data) && $data['max_connected_accounts'] !== null) {
            app(\App\Services\Zernio\ZernioConnectService::class)
                ->setMaxConnectedAccounts((int) $data['max_connected_accounts'], (int) $request->user()->id);
        }
        if (! empty($data['clear_billing_block'])) {
            app(\App\Services\Zernio\ZernioClient::class)->clearBillingBlock((int) $request->user()->id);
        }

        // Step 1: Automatically check & ensure production webhook whenever API key or webhook secret is updated.
        if (($apiKeyUpdated || $secretUpdated) && app(ZernioService::class)->apiKey() !== null) {
            $sync = app(\App\Services\Zernio\ZernioWebhookManagerService::class)
                ->ensureProductionWebhook((int) $request->user()->id, false);
            if ($sync['ok']) {
                return back()->with('success', __('Zernio settings saved and production webhook synced automatically.'));
            }

            return back()->with('error', __('Zernio settings saved, but automatic webhook sync failed: :reason', [
                'reason' => (string) ($sync['error'] ?? 'Unknown error'),
            ]));
        }

        return back()->with('success', __('Zernio settings saved'));
    }

    /** Platform-admin switch: enable or disable Zernio self-connect for one seller. */
    public function toggleSeller(Request $request, Business $business): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'zernio_connect_enabled' => ['required', 'boolean'],
        ]);

        try {
            $setting = app(\App\Services\Zernio\ZernioConnectService::class)
                ->setEnabledForBusiness($business->id, (bool) $data['zernio_connect_enabled']);
        } catch (\RuntimeException $e) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 503);
            }

            return back()->with('error', $e->getMessage());
        }

        $saved = (bool) ($setting->fresh()?->zernio_connect_enabled ?? $setting->zernio_connect_enabled);
        $message = $saved
            ? __('1-click connect enabled for :shop', ['shop' => $business->name])
            : __('1-click connect disabled for :shop', ['shop' => $business->name]);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'business_id' => (int) $business->id,
                'zernio_connect_enabled' => $saved,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /** Link one Zernio account (Facebook, TikTok, or Instagram) to one shop (re-saving the same account updates it). */
    public function mapping(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'platform' => ['sometimes', 'nullable', 'string', 'in:facebook,tiktok,instagram'],
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'account_id' => ['required', 'string', 'max:60'],
            'profile_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'page_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'username' => ['required_if:platform,tiktok', 'nullable', 'string', 'max:100'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);

        $wantsJson = $request->expectsJson() && ! $request->header('X-Inertia');
        $fail = function (string $msg, int $status = 422, ?string $field = null) use ($wantsJson): RedirectResponse|JsonResponse {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'error' => $msg], $status);
            }
            if ($field !== null) {
                return back()->withErrors([$field => $msg]);
            }

            return back()->with('error', $msg);
        };

        $platform = strtolower(trim((string) ($data['platform'] ?? 'facebook')));
        if (! in_array($platform, ['facebook', 'tiktok', 'instagram'], true)) {
            $platform = 'facebook';
        }

        $accountId = trim($data['account_id']);
        $targetBizId = (int) $data['business_id'];
        $existing = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', $accountId)->first();

        // Reject cross-shop duplicate ONLY while actively connected to another shop;
        // disconnected/unlinked rows can be cleanly re-linked to any shop with zero stuck stale data.
        if ($existing && $existing->status !== 'disconnected' && (int) $existing->business_id !== $targetBizId) {
            return $fail(__('This Zernio account is already linked to another shop: :shop. Unlink it first to reassign.', [
                'shop' => (string) Business::whereKey($existing->business_id)->value('name'),
            ]), 409);
        }

        // Enforce dynamic Max Connected Accounts cap when activating a new or disconnected mapping.
        $connectSvc = app(\App\Services\Zernio\ZernioConnectService::class);
        $alreadyActive = $existing !== null && $existing->status !== 'disconnected';
        $cap = $connectSvc->maxConnectedAccounts();
        if (! $alreadyActive && $connectSvc->activeConnectedAccountCount() >= $cap) {
            return $fail(__('Maximum connected accounts limit (:cap) reached. Increase Max Connected Accounts above or unlink an existing account first.', [
                'cap' => $cap,
            ]), 429);
        }

        $meta = ($existing && (int) $existing->business_id === $targetBizId)
            ? (array) ($existing->meta ?? [])
            : [];
        $meta['platform'] = $platform;
        unset($meta['disconnect_reason'], $meta['zernio_deleted_at']);

        if ($platform === 'tiktok' || $platform === 'instagram') {
            $cleanUsername = ltrim(trim((string) ($data['username'] ?? '')), '@');
            if ($platform === 'tiktok' && $cleanUsername === '') {
                return $fail(__('TikTok username is required.'), 422, 'username');
            }
            $meta['username'] = $cleanUsername;
            unset($meta['page_id']);
            $displayName = trim((string) ($data['display_name'] ?? '')) ?: ($cleanUsername ?: ucfirst($platform).' Account');
        } else {
            $meta['page_id'] = trim((string) ($data['page_id'] ?? ''));
            unset($meta['username']);
            $displayName = trim((string) ($data['display_name'] ?? '')) ?: null;
        }

        $attrs = [
            'business_id' => $targetBizId,
            'parent_external_id' => trim((string) ($data['profile_id'] ?? '')) ?: null,
            'display_name' => $displayName,
            'connect_method' => 'manual',
            'status' => 'connected',
            'connected_by' => (int) $request->user()->id,
            'last_error' => null,
            'last_checked_at' => now(),
            'meta' => $meta,
        ];
        if (\App\Services\Ai\SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
            $attrs['disconnected_at'] = null;
        }
        if (\App\Services\Ai\SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at')) {
            $attrs['zernio_delete_after_at'] = null;
        }

        $conn = ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            $attrs,
        );

        $shopName = (string) Business::whereKey($targetBizId)->value('name');
        $msg = __('Linked :platform account to :shop', [
            'platform' => ucfirst($platform),
            'shop' => $shopName,
        ]);

        if ($wantsJson) {
            return response()->json(['ok' => true, 'id' => $conn->id, 'message' => $msg]);
        }

        return back()->with('success', $msg);
    }

    /** Platform-admin only: live Zernio /accounts fetch for honest status + 1-click link prefill. */
    public function accounts(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $res = app(ZernioService::class)->liveRemoteAccounts();

        return response()->json($res, $res['ok'] || ! $res['configured'] ? 200 : 502);
    }

    /** Platform-admin only: live Zernio webhook status & recent delivery log inspection. */
    public function webhookStatus(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $res = app(\App\Services\Zernio\ZernioWebhookManagerService::class)->status();

        return response()->json($res, $res['ok'] || ! $res['configured'] ? 200 : ($res['permission_error'] ? 403 : 502));
    }

    /** Platform-admin only: "Fix Webhook Now" — auto-create/repair production webhook, sync secret & clean stale simulation webhooks. */
    public function fixWebhook(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $res = app(\App\Services\Zernio\ZernioWebhookManagerService::class)
            ->ensureProductionWebhook((int) $request->user()->id, true);

        return response()->json($res, $res['ok'] ? 200 : ((int) ($res['status'] ?: 502)));
    }

    /** Platform-admin only: unlink/delete a Zernio shop mapping row cleanly. */
    public function unmap(Request $request, ChannelConnection $connection): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        abort_unless($connection->channel === ZernioService::CHANNEL, 404);

        $connection->delete();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true]);
        }

        return back()->with('success', __('Zernio shop mapping removed.'));
    }
}
