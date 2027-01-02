<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Services\Zernio\ZernioConnectService;
use App\Services\Zernio\ZernioDisconnectService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Seller self-connect endpoints for Facebook Page (Messenger) via Zernio.
 *
 * Tenant safety: every action resolves the shop strictly from ShopContext::id($request)
 * (authenticated seller's own shop, or platform admin's active view-as shop).
 * Seller A can NEVER inspect, connect, callback, or disconnect Seller B.
 */
class ZernioConnectController extends Controller
{
    public function __construct(
        private readonly ZernioConnectService $connect,
        private readonly ZernioDisconnectService $disconnect,
    ) {}

    public function status(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $biz = ShopContext::id($request);

        return response()->json([
            'ok' => true,
            'zernio' => $this->connect->statusForBusiness($biz),
        ]);
    }

    public function start(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        $userId = (int) $request->user()->id;

        $data = $request->validate([
            'reconnect_account_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        // Allowlisted callback URL constructed strictly from our own route.
        $callbackUrl = route('settings.zernio.callback');
        $res = $this->connect->startConnect(
            $biz,
            $userId,
            $callbackUrl,
            isset($data['reconnect_account_id']) ? (string) $data['reconnect_account_id'] : null,
        );

        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'ok' => false,
                    'error' => $res['error'],
                    'error_code' => $res['error_code'],
                ], $res['status']);
            }

            return redirect('/settings?group=api&tab=channels')->with('error', $res['error']);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'auth_url' => $res['auth_url'],
            ]);
        }

        return redirect()->away((string) $res['auth_url']);
    }

    public function startTikTok(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        $userId = (int) $request->user()->id;

        $data = $request->validate([
            'reconnect_account_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        // Neutral seller-facing callback URL (zero internal transport name).
        $callbackUrl = route('settings.channels.tiktok.callback');
        $res = $this->connect->startConnect(
            $biz,
            $userId,
            $callbackUrl,
            isset($data['reconnect_account_id']) ? (string) $data['reconnect_account_id'] : null,
            'tiktok',
        );

        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'ok' => false,
                    'error' => $res['error'],
                    'error_code' => $res['error_code'],
                ], $res['status']);
            }

            return redirect('/settings?group=api&tab=channels&channel=tiktok')->with('error', $res['error']);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'auth_url' => $res['auth_url'],
            ]);
        }

        return redirect()->away((string) $res['auth_url']);
    }

    public function startInstagram(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        $userId = (int) $request->user()->id;

        $data = $request->validate([
            'reconnect_account_id' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        // Neutral seller-facing Instagram callback URL.
        $callbackUrl = route('settings.channels.instagram.callback');
        $res = $this->connect->startConnect(
            $biz,
            $userId,
            $callbackUrl,
            isset($data['reconnect_account_id']) ? (string) $data['reconnect_account_id'] : null,
            'instagram',
        );

        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'ok' => false,
                    'error' => $res['error'],
                    'error_code' => $res['error_code'],
                ], $res['status']);
            }

            return redirect('/settings?group=api&tab=channels&channel=instagram')->with('error', $res['error']);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'platform' => 'instagram',
                'auth_url' => $res['auth_url'],
            ]);
        }

        return redirect()->away((string) $res['auth_url']);
    }

    public function statusInstagram(Request $request): JsonResponse
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403);

        return response()->json([
            'ok' => true,
            'platform' => 'instagram',
            'instagram' => $this->connect->instagramStatusForBusiness($biz),
        ]);
    }

    public function disconnectInstagram(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403);

        $data = $request->validate([
            'connection_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $connId = isset($data['connection_id']) ? (int) $data['connection_id'] : null;
        if ($connId !== null) {
            $owner = ChannelConnection::where('id', $connId)->value('business_id');
            if ($owner !== null && (int) $owner !== $biz) {
                abort(403, 'You cannot disconnect another shop\'s Instagram account.');
            }
        }

        $res = $this->disconnect->disconnectBySeller($biz, $connId, (int) $request->user()->id, $connId === null ? 'instagram' : null);
        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['ok' => false, 'error' => 'No connected Instagram account found.'], 404);
            }

            return back()->with('error', __('No connected Instagram account found.'));
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(array_merge($res, ['platform' => 'instagram']));
        }

        return back()->with('success', __('Instagram account disconnected. You can reconnect within 7 days before the remote account is removed.'));
    }

    public function callback(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        $userId = (int) $request->user()->id;

        $res = $this->connect->handleCallback($biz, $userId, $request->query());
        $platform = strtolower((string) ($res['platform'] ?? 'facebook'));
        $isTikTok = $platform === 'tiktok';
        $isInstagram = $platform === 'instagram';
        $redirectTarget = $isTikTok
            ? '/settings?group=api&tab=channels&channel=tiktok'
            : ($isInstagram ? '/settings?group=api&tab=channels&channel=instagram' : '/settings?group=api&tab=channels');

        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'ok' => false,
                    'error' => $res['error'],
                    'error_code' => $res['error_code'],
                ], $res['status']);
            }

            return redirect($redirectTarget)->with('error', $res['error']);
        }

        $displayName = $res['connection']?->display_name ?: ($isTikTok ? 'TikTok Account' : ($isInstagram ? 'Instagram Account' : 'Facebook Page'));

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            if ($isTikTok) {
                return response()->json([
                    'ok' => true,
                    'platform' => 'tiktok',
                    'display_name' => $displayName,
                ]);
            }
            if ($isInstagram) {
                return response()->json([
                    'ok' => true,
                    'platform' => 'instagram',
                    'display_name' => $displayName,
                    'instagram' => $this->connect->instagramStatusForBusiness($biz),
                ]);
            }

            return response()->json([
                'ok' => true,
                'page_name' => $displayName,
                'zernio' => $this->connect->statusForBusiness($biz),
            ]);
        }

        return redirect($redirectTarget)->with(
            'success',
            $isTikTok
                ? __('TikTok account connected: :name', ['name' => $displayName])
                : ($isInstagram
                    ? __('Instagram account connected: :name', ['name' => $displayName])
                    : __('Facebook Page connected: :page', ['page' => $displayName]))
        );
    }

    public function disconnect(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        $data = $request->validate([
            'connection_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        // Ownership check: if a connection_id is passed, ensure it belongs to this shop.
        $connId = isset($data['connection_id']) ? (int) $data['connection_id'] : null;
        if ($connId !== null) {
            $owner = ChannelConnection::where('id', $connId)->value('business_id');
            if ($owner !== null && (int) $owner !== $biz) {
                abort(403, 'You cannot disconnect another shop\'s Facebook Page.');
            }
        }

        $res = $this->disconnect->disconnectBySeller($biz, $connId, (int) $request->user()->id, $connId === null ? 'facebook' : null);
        if (! $res['ok']) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['ok' => false, 'error' => 'No connected Facebook Page found.'], 404);
            }

            return back()->with('error', __('No connected Facebook Page found.'));
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($res);
        }

        return back()->with('success', __('Facebook Page disconnected. You can reconnect within 7 days before the remote account is removed.'));
    }
}
