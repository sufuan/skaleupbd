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
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'max_connected_accounts' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'clear_billing_block' => ['sometimes', 'boolean'],
        ]);
        foreach (['api_key' => 'zernio.api_key_enc', 'webhook_secret' => 'zernio.webhook_secret_enc'] as $field => $key) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value !== '') {
                $this->settings->set($key, MetaGraphService::encrypt($value), (int) $request->user()->id);
            }
        }
        if (array_key_exists('max_connected_accounts', $data) && $data['max_connected_accounts'] !== null) {
            app(\App\Services\Zernio\ZernioConnectService::class)
                ->setMaxConnectedAccounts((int) $data['max_connected_accounts'], (int) $request->user()->id);
        }
        if (! empty($data['clear_billing_block'])) {
            app(\App\Services\Zernio\ZernioClient::class)->clearBillingBlock((int) $request->user()->id);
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

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'zernio_connect_enabled' => (bool) $setting->zernio_connect_enabled]);
        }

        return back()->with('success', __('Zernio self-connect updated for :shop', ['shop' => $business->name]));
    }

    /** Link one Zernio account (Facebook or TikTok) to one shop (re-saving the same account updates it). */
    public function mapping(Request $request): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'platform' => ['sometimes', 'nullable', 'string', 'in:facebook,tiktok'],
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'account_id' => ['required', 'string', 'max:60'],
            'profile_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'page_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'username' => ['required_if:platform,tiktok', 'nullable', 'string', 'max:100'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);

        $platform = strtolower(trim((string) ($data['platform'] ?? 'facebook')));
        if (! in_array($platform, ['facebook', 'tiktok'], true)) {
            $platform = 'facebook';
        }

        $accountId = trim($data['account_id']);
        $existing = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', $accountId)->first();
        if ($existing && (int) $existing->business_id !== (int) $data['business_id']) {
            return back()->with('error', __('This Zernio account is already linked to another shop: :shop', [
                'shop' => (string) Business::whereKey($existing->business_id)->value('name'),
            ]));
        }

        $meta = (array) ($existing?->meta ?? []);
        $meta['platform'] = $platform;

        if ($platform === 'tiktok') {
            $cleanUsername = ltrim(trim((string) ($data['username'] ?? '')), '@');
            if ($cleanUsername === '') {
                return back()->withErrors(['username' => __('TikTok username is required.')]);
            }
            $meta['username'] = $cleanUsername;
            unset($meta['page_id']);
            $displayName = trim((string) ($data['display_name'] ?? '')) ?: $cleanUsername;
        } else {
            $meta['page_id'] = trim((string) ($data['page_id'] ?? ''));
            unset($meta['username']);
            $displayName = trim((string) ($data['display_name'] ?? '')) ?: null;
        }

        ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            [
                'business_id' => (int) $data['business_id'],
                'parent_external_id' => trim((string) ($data['profile_id'] ?? '')) ?: null,
                'display_name' => $displayName,
                'connect_method' => 'manual',
                'status' => 'connected',
                'connected_by' => (int) $request->user()->id,
                'meta' => $meta,
            ],
        );

        return back()->with('success', __('Zernio account linked to the shop'));
    }

    /** Platform-admin only: live Zernio /accounts fetch for honest status + 1-click link prefill. */
    public function accounts(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $res = app(ZernioService::class)->liveRemoteAccounts();

        return response()->json($res, $res['ok'] || ! $res['configured'] ? 200 : 502);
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
