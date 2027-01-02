<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Services\ChannelConnectionService;
use App\Services\MetaGraphService;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * ধাপ ৫ + Phase 8: a seller connects and manages their OWN messaging channels
 * (Settings → API Connection → Messaging Channels): Facebook Page, WhatsApp,
 * and Instagram Professional (Business/Creator) accounts. The business is
 * always resolved from the signed-in user via ShopContext — never
 * from the form — and the routes are owner-only (the settings module
 * key is non-delegable, ধাপ ৪). Tokens are stored encrypted and never
 * sent back to the browser; the page only receives the token-free
 * view from ChannelConnectionService.
 */
class ChannelConnectionsController extends Controller
{
    public function __construct(
        private readonly ChannelConnectionService $connections,
    ) {}

    private function shopId(Request $request): int
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403);

        return $biz;
    }

    /** Create or update the caller's own connection for one channel, then check it live. */
    public function store(Request $request): RedirectResponse
    {
        $biz = $this->shopId($request);
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:facebook,whatsapp,instagram'],
            'external_id' => ['required', 'string', 'max:60'],
            'parent_external_id' => ['nullable', 'string', 'max:60'],
            'display_name' => ['nullable', 'string', 'max:120'],
            'phone_number' => ['nullable', 'string', 'max:40'],
            'token' => ['nullable', 'string', 'max:2000'],
            'lookup_id' => ['nullable', 'string', 'max:80'],
            'app_id' => ['nullable', 'string', 'max:60'],
            'app_secret' => ['nullable', 'string', 'max:500'],
        ]);
        // Token-only connect: the seller confirmed a Page from Meta's
        // own list, so that Page's token comes from the shop-bound
        // lookup on the server - it never travelled through the browser.
        $lookedUp = null;
        if (empty($data['token']) && ! empty($data['lookup_id'])) {
            $lookedUp = $this->connections->resolvePageLookup($biz, (string) $data['lookup_id'], trim((string) $data['external_id']));
            if (! $lookedUp) {
                return back()->with('error', __('That Page list has expired. Paste the token again and pick your Page.'));
            }
            $data['token'] = $lookedUp['token'];
        }
        $channel = (string) $data['channel'];
        $externalId = trim((string) $data['external_id']);

        // One Page/number = one shop, platform-wide (the unique index
        // is the backstop; this is the plain-words refusal).
        $existing = ChannelConnection::where('channel', $channel)->where('external_id', $externalId)->first();
        if ($existing && (int) $existing->business_id !== $biz) {
            return back()->with('error', match ($channel) {
                'facebook' => __('This Facebook Page is already connected to another shop.'),
                'instagram' => __('This Instagram account is already connected to another shop.'),
                default => __('This WhatsApp number is already connected to another shop.'),
            });
        }
        $conn = $existing;
        if (! $conn) {
            if (empty($data['token'])) {
                return back()->with('error', __('Paste the access token to connect.'));
            }
            $conn = new ChannelConnection([
                'business_id' => $biz,
                'channel' => $channel,
                'external_id' => $externalId,
                'connect_method' => 'manual',
            ]);
        }
        if (empty($conn->token_enc) && empty($data['token'])) {
            // A reconnect after disconnect (the token was cleared) or a
            // first save without a token: there is nothing to check.
            return back()->with('error', __('Paste the access token to connect.'));
        }
        $conn->parent_external_id = in_array($channel, ['whatsapp', 'instagram'], true)
            ? (trim((string) ($data['parent_external_id'] ?? '')) ?: $conn->parent_external_id)
            : null;
        if (! empty($data['display_name'])) {
            $conn->display_name = trim((string) $data['display_name']);
        }
        if ($channel === 'whatsapp' && ! empty($data['phone_number'])) {
            $meta = (array) ($conn->meta ?? []);
            $meta['display_phone_number'] = trim((string) $data['phone_number']);
            $conn->meta = $meta;
            if (! $conn->display_name) {
                $conn->display_name = trim((string) $data['phone_number']);
            }
        }
        if (! empty($data['token'])) {
            $conn->token_enc = MetaGraphService::encrypt(trim((string) $data['token']));
            $conn->token_type = $channel === 'whatsapp' ? 'system_user' : 'page';
        }
        if ($lookedUp) {
            // Meta's own Page details from the lookup, so the card shows
            // the real photo/category even before the first check ends.
            $meta = (array) ($conn->meta ?? []);
            foreach (['picture_url', 'category', 'followers'] as $k) {
                if (! empty($lookedUp['page'][$k]) || ($lookedUp['page'][$k] ?? null) === 0) {
                    $meta[$k] = $lookedUp['page'][$k];
                }
            }
            $conn->meta = $meta;
            if (! empty($lookedUp['page']['name'])) {
                $conn->display_name = (string) $lookedUp['page']['name'];
            }
        }
        // The shop's own Meta app (our team fills this in). Blank means
        // keep what is saved; the secret is encrypted and never shown back.
        if (\Illuminate\Support\Facades\Schema::hasColumn('channel_connections', 'app_id')) {
            if (! empty($data['app_id'])) {
                $conn->app_id = trim((string) $data['app_id']);
            }
            if (! empty($data['app_secret'])) {
                $conn->app_secret_enc = MetaGraphService::encrypt(trim((string) $data['app_secret']));
            }
        }
        // One live connection per channel: typing a NEW Page/number
        // used to leave the old row connected too, so its messages
        // kept routing into this shop.
        ChannelConnection::where('business_id', $biz)->where('channel', $channel)
            ->where('external_id', '!=', $externalId)->where('status', '!=', 'disconnected')
            ->get()->each(fn ($old) => $this->connections->disconnect($old));
        $conn->connected_by = $request->user()?->id;
        $conn->status = 'connected';
        $conn->last_error = null;
        $conn->save();

        // Save AND check in one step: the seller never meets a separate
        // "check" concept. A failed check keeps the typed ids and puts
        // Meta's own error on the row, where the card shows it.
        $result = $this->connections->check($conn);
        if ($result['ok'] && $channel === 'facebook') {
            $sub = $this->connections->subscribeFacebook($conn);
            if (! $sub['ok']) {
                $conn->forceFill([
                    'status' => 'error',
                    'last_error' => $sub['detail'],
                    'last_checked_at' => now(),
                ])->save();

                return back()->with('error', __('Saved, but the app could not subscribe to this Page: :detail', ['detail' => $sub['detail']]));
            }
        }
        if ($result['ok'] && $channel === 'instagram' && ! empty($conn->parent_external_id)) {
            $sub = $this->connections->subscribeInstagram($conn);
            if (! $sub['ok']) {
                $conn->forceFill([
                    'status' => 'error',
                    'last_error' => $sub['detail'],
                    'last_checked_at' => now(),
                ])->save();

                return back()->with('error', __('Saved, but the app could not subscribe Instagram webhooks on the linked Page: :detail', ['detail' => $sub['detail']]));
            }
        }
        if (! $result['ok']) {
            return back()->with('error', __('Saved, but Meta check failed: :detail', ['detail' => $result['detail']]));
        }

        return back()->with('success', match ($channel) {
            'facebook' => __('Facebook Page connected'),
            'instagram' => __('Instagram Professional account connected'),
            default => __('WhatsApp connected'),
        });
    }

    /**
     * Token-only connect, step one: which Page(s) does this token belong
     * to? JSON for the page's own fetch. The token is used for read-only
     * Graph calls only - never saved to the database, never logged, and
     * no token comes back in the answer.
     */
    public function pages(Request $request): JsonResponse
    {
        $biz = $this->shopId($request);
        $token = trim((string) $request->input('token', ''));
        if ($token === '') {
            return response()->json(['ok' => false, 'error' => __('Paste your Page token first.')], 422);
        }
        if (mb_strlen($token) > 2000) {
            return response()->json(['ok' => false, 'error' => __('That token is too long to be valid - check what you pasted.')], 422);
        }
        if (mb_strlen($token) < 20) {
            return response()->json(['ok' => false, 'error' => __('That token looks incomplete. Meta tokens are usually over 100 characters long.')], 422);
        }
        $res = $this->connections->pagesForToken($biz, $token);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    /** "Check now" on the caller's own connection (JSON, like the platform check). */
    public function check(Request $request): JsonResponse
    {
        $biz = $this->shopId($request);
        $channel = (string) $request->input('channel', '');
        abort_unless(in_array($channel, ['facebook', 'whatsapp', 'instagram'], true), 422);
        $conn = ChannelConnection::forBusiness($biz, $channel);
        if (! $conn) {
            return response()->json(['ok' => false, 'detail' => 'Not connected yet']);
        }
        $result = $this->connections->check($conn);
        if ($result['ok'] && $channel === 'facebook') {
            $sub = $this->connections->subscribeFacebook($conn);
            if (! $sub['ok']) {
                $conn->forceFill(['status' => 'error', 'last_error' => $sub['detail'], 'last_checked_at' => now()])->save();
                $result = ['ok' => false, 'detail' => __('Saved, but the app could not subscribe to this Page: :detail', ['detail' => $sub['detail']])];
            }
        } elseif ($result['ok'] && $channel === 'instagram' && ! empty($conn->parent_external_id)) {
            $sub = $this->connections->subscribeInstagram($conn);
            if (! $sub['ok']) {
                $conn->forceFill(['status' => 'error', 'last_error' => $sub['detail'], 'last_checked_at' => now()])->save();
                $result = ['ok' => false, 'detail' => __('Saved, but the app could not subscribe Instagram webhooks: :detail', ['detail' => $sub['detail']])];
            }
        }

        return response()->json(['ok' => $result['ok'], 'detail' => $result['detail'], 'name' => $conn->fresh()?->display_name, 'status' => $conn->fresh()?->status]);
    }

    /** Disconnect the caller's own connection for one channel (token is cleared). */
    public function disconnect(Request $request): RedirectResponse
    {
        $biz = $this->shopId($request);
        $data = $request->validate([
            'channel' => ['required', 'string', 'in:facebook,whatsapp,instagram'],
        ]);
        $conn = ChannelConnection::forBusiness($biz, (string) $data['channel']);
        if (! $conn) {
            return back()->with('error', __('Nothing to disconnect'));
        }
        $this->connections->disconnect($conn);

        return back()->with('success', __('Disconnected'));
    }
}
