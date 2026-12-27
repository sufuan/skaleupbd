<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Comment;
use App\Models\SellerSetting;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\SchemaGuard;
use App\Services\Zernio\TikTokCommentModerationService;
use App\Services\Zernio\ZernioDisconnectService;
use App\Services\ZernioService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Steps 5 & 6: TikTok channel controls (seller preferences, seller disconnect,
 * admin per-seller switch) and seller-only TikTok comment moderation actions.
 */
class TikTokChannelController extends Controller
{
    public function __construct(
        private readonly TikTokCommentModerationService $moderation,
        private readonly ZernioDisconnectService $disconnects,
        private readonly AiAuditService $audit,
    ) {}

    /** Platform Admin switch: enable/disable TikTok for a seller (with audit log). */
    public function adminToggle(Request $request, Business $business): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate(['tiktok_enabled' => ['required', 'boolean']]);

        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled')) {
            $err = 'Pending migrations required before changing TikTok access. Run php artisan migrate.';
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['ok' => false, 'error' => $err], 503);
            }

            return back()->with('error', $err);
        }

        $next = (bool) $data['tiktok_enabled'];
        $prev = (bool) (SellerSetting::where('business_id', $business->id)->value('tiktok_enabled') ?? false);
        $setting = SellerSetting::updateOrCreate(
            ['business_id' => $business->id],
            ['tiktok_enabled' => $next]
        );
        $saved = (bool) ($setting->fresh()?->tiktok_enabled ?? $next);

        $this->audit->record(
            action: 'tiktok_enabled_changed',
            actor: $request->user(),
            businessId: (int) $business->id,
            targetType: 'seller_setting',
            targetId: (int) $business->id,
            from: $prev ? 'enabled' : 'disabled',
            to: $saved ? 'enabled' : 'disabled',
        );

        $message = $saved
            ? __('TikTok enabled for :shop', ['shop' => $business->name])
            : __('TikTok disabled for :shop', ['shop' => $business->name]);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'business_id' => (int) $business->id,
                'tiktok_enabled' => $saved,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /** Seller: update TikTok comment auto-reply preferences. */
    public function updatePreferences(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403);

        $data = $request->validate([
            'tiktok_comment_auto_reply' => ['sometimes', 'boolean'],
            'tiktok_public_reply_allow_price' => ['sometimes', 'boolean'],
        ]);

        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'tiktok_comment_auto_reply')) {
            SellerSetting::updateOrCreate(['business_id' => $biz], $data);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true]);
        }

        return back()->with('success', __('TikTok preferences saved.'));
    }

    /** Seller: explicit Disconnect schedules 7-day grace deletion (never on token expiry). */
    public function disconnect(Request $request): RedirectResponse|JsonResponse
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403);

        $conn = ChannelConnection::where('business_id', $biz)
            ->where('channel', ZernioService::CHANNEL)
            ->get()
            ->first(fn (ChannelConnection $c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'tiktok');

        if (! $conn) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['ok' => false, 'error' => 'No connected TikTok account found.'], 404);
            }

            return back()->with('error', __('No connected TikTok account found.'));
        }

        $res = $this->disconnects->disconnectBySeller($biz, (int) $conn->id, (int) $request->user()->id);
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($res);
        }

        return back()->with('success', __('TikTok account disconnected.'));
    }

    /** Step 6: Seller-only TikTok comment moderation (reply, hide, unhide, pin, unpin, like, delete). */
    public function moderateComment(Request $request, Comment $comment): JsonResponse|RedirectResponse
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0 || (int) $comment->business_id !== $biz, 403);

        $data = $request->validate([
            'action' => ['required', 'string', 'in:reply,hide,unhide,pin,unpin,like,delete'],
            'reply_text' => ['required_if:action,reply', 'nullable', 'string', 'max:500'],
        ]);

        $res = $this->moderation->moderate($biz, $comment, (string) $data['action'], $data['reply_text'] ?? null);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($res, $res['ok'] ? 200 : 422);
        }

        return $res['ok']
            ? back()->with('success', __('TikTok comment updated.'))
            : back()->with('error', (string) ($res['error'] ?? __('Action failed.')));
    }
}
