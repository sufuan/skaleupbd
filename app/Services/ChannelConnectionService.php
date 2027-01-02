<?php

namespace App\Services;

use App\Support\DhakaTime;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Comment;
use App\Models\Conversation;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * ধাপ ৫: everything about a shop's own channel connections that is not
 * the raw Graph call itself — the legacy-config migration, the health
 * check that keeps a row's status honest, the Facebook app
 * subscription that makes webhooks flow, disconnect, and the
 * token-free view the Settings page renders.
 */
class ChannelConnectionService
{
    private const API = 'https://graph.facebook.com/v21.0';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly MetaGraphService $graph,
    ) {}

    /**
     * Move the platform's existing global connection (channels.* keys)
     * into channel_connections rows owned by the shop the old routing
     * pointed at, and stamp that shop's historical conversations and
     * comments. Idempotent: a Page/number that already has a row is
     * left exactly as it is. The global keys stay in place afterwards —
     * the send path keeps them as a transition fallback.
     */
    public function migrateLegacyGlobal(): int
    {
        if (! Schema::hasTable('channel_connections')) {
            return 0;
        }
        $configuredBiz = (int) $this->settings->get('channels.business_id', 0);
        if ($configuredBiz > 0) {
            if (! Business::whereKey($configuredBiz)->exists()) {
                Log::warning('ChannelConnectionService::migrateLegacyGlobal refused: channels.business_id points to deleted/nonexistent business', [
                    'configured_business_id' => $configuredBiz,
                ]);

                return 0;
            }
            $biz = $configuredBiz;
        } elseif (Business::count() === 1) {
            $biz = (int) (Business::orderBy('id')->value('id') ?? 0);
        } else {
            return 0;
        }
        if ($biz <= 0) {
            return 0;
        }
        $created = 0;
        $nameKeys = ['facebook' => 'page_name', 'whatsapp' => 'phone_number', 'instagram' => 'username'];
        foreach ($nameKeys as $channel => $nameKey) {
            $cfg = (array) $this->settings->get("channels.{$channel}", []);
            $accountId = trim((string) ($cfg['account_id'] ?? ''));
            $tokenEnc = (string) ($cfg['token_enc'] ?? '');
            if ($accountId === '' || $tokenEnc === '') {
                continue;
            }
            $row = ChannelConnection::where('channel', $channel)->where('external_id', $accountId)->first();
            if ($row && (int) $row->business_id !== $biz) {
                continue; // the Page already belongs to another shop — never reassign it here
            }
            if ($row && $row->status !== 'disconnected') {
                // The platform re-saved its global config (a token
                // rotation): refresh the row so the platform shop's
                // connection never goes stale against its own form.
                $row->forceFill([
                    'token_enc' => $tokenEnc,
                    'parent_external_id' => $channel === 'whatsapp' ? (($cfg['waba_id'] ?? '') ?: $row->parent_external_id) : $row->parent_external_id,
                    'display_name' => (($cfg[$nameKey] ?? '') ?: $row->display_name),
                ])->save();
            }
            if (! $row) {
                $row = ChannelConnection::create([
                    'business_id' => $biz,
                    'channel' => $channel,
                    'external_id' => $accountId,
                    'parent_external_id' => $channel === 'whatsapp' ? (($cfg['waba_id'] ?? '') ?: null) : null,
                    'display_name' => (($cfg[$nameKey] ?? '') ?: null),
                    'token_enc' => $tokenEnc,
                    'token_type' => 'manual',
                    'connect_method' => 'manual',
                    'status' => 'connected',
                    'meta' => $channel === 'whatsapp' && ! empty($cfg['phone_number'])
                        ? ['display_phone_number' => (string) $cfg['phone_number']] : null,
                ]);
                $created++;
            }
            if ($row->status !== 'disconnected') {
                Conversation::where('business_id', $biz)->where('channel', $channel)
                    ->whereNull('channel_connection_id')->update(['channel_connection_id' => $row->id]);
                if ($channel !== 'whatsapp') {
                    Comment::where('business_id', $biz)->where('channel', $channel)
                        ->whereNull('channel_connection_id')->update(['channel_connection_id' => $row->id]);
                }
            }
        }

        return $created;
    }


    /** Plain-words Graph refusal; never includes the token. */
    private function pageTokenError($res): string
    {
        $code = (int) $res->json('error.code');
        $sub = (int) $res->json('error.error_subcode');
        $msg = (string) ($res->json('error.message') ?? '');
        if ($sub === 463 || str_contains(strtolower($msg), 'expired')) {
            return __('This Page token has expired. Ask our team for a new Page token, then paste that.');
        }
        if (in_array($code, [102, 190, 467, 2500], true)) {
            return __('This token is not valid. Check that you pasted the whole Page token, or ask our team for a new one.');
        }
        if (in_array($code, [3, 10, 200, 294], true) || str_contains(strtolower($msg), 'permission')) {
            return __('This token works, but it does not have the needed permission (pages_messaging, pages_manage_engagement, pages_manage_metadata). Our team must turn those on in the Meta app and make a new token.');
        }

        return __('Meta refused this token.') . ($msg !== '' ? ' ' . __('Meta said:') . ' ' . $msg : '');
    }

    private function pageView(array $a): array
    {
        return [
            'id' => (string) ($a['id'] ?? ''),
            'name' => (string) ($a['name'] ?? $a['id'] ?? ''),
            'category' => (string) ($a['category'] ?? ''),
            'picture_url' => (string) ($a['picture']['data']['url'] ?? ''),
            'followers' => isset($a['followers_count']) ? (int) $a['followers_count']
                : (isset($a['fan_count']) ? (int) $a['fan_count'] : null),
        ];
    }

    /**
     * Token-only connect, step one (same shape as the Ads account
     * picker): the seller pastes ONLY a token and Meta itself says
     * which Page(s) it belongs to. A user/system-user token lists its
     * Pages via /me/accounts (each with that Page's own token); a Page
     * token answers /me with the Page itself. Nothing is saved to the
     * database and no token is logged or sent back to the browser: the
     * Page tokens wait encrypted in a 10-minute, shop-bound cache entry
     * and the page only receives names/photos plus the lookup id.
     * Confirming a Page is what saves anything.
     */
    public function pagesForToken(int $businessId, string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            return ['ok' => false, 'error' => __('Paste your Page token first.')];
        }
        $fields = 'id,name,category,fan_count,followers_count,picture.type(large)';
        $pages = [];   // token-free views
        $tokens = [];  // page id => that Page's token (server side only)
        try {
            $accounts = Http::timeout(15)->get(self::API . '/me/accounts', [
                'fields' => $fields . ',access_token', 'limit' => 100, 'access_token' => $token,
            ]);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => __('Meta could not be reached. Check the internet connection and try again - nothing was saved.')];
        }
        if ($accounts->successful() && is_array($accounts->json('data')) && $accounts->json('data') !== []) {
            foreach ($accounts->json('data') as $a) {
                if (empty($a['id'])) {
                    continue;
                }
                $pages[] = $this->pageView((array) $a);
                $tokens[(string) $a['id']] = (string) ($a['access_token'] ?? $token);
            }
        } elseif ($accounts->successful()) {
            // A working token that lists no Page at all: a user/system
            // token with no Page attached. /me would be the person, not
            // a Page, so do not offer it as one.
            return ['ok' => false, 'error' => __('This token is valid, but no Facebook Page is attached to it. Our team must give the Meta app access to your Page, then make the token again.')];
        } else {
            $code = (int) $accounts->json('error.code');
            if (in_array($code, [3, 10, 102, 190, 200, 294, 467, 2500], true)) {
                // Invalid/expired, or a working token without Page
                // permission - say which; /me would only be the person.
                return ['ok' => false, 'error' => $this->pageTokenError($accounts)];
            }
            // A Page token cannot list accounts - it IS one Page.
            try {
                $me = Http::timeout(15)->get(self::API . '/me', ['fields' => $fields, 'access_token' => $token]);
                if (! $me->successful() && (int) $me->json('error.code') === 100) {
                    // Some Pages refuse an optional field (fan_count and
                    // friends); the Page itself is still connectable.
                    $me = Http::timeout(15)->get(self::API . '/me', ['fields' => 'id,name,picture.type(large)', 'access_token' => $token]);
                }
            } catch (\Throwable) {
                return ['ok' => false, 'error' => __('Meta could not be reached. Check the internet connection and try again - nothing was saved.')];
            }
            if (! $me->successful() || empty($me->json('id'))) {
                return ['ok' => false, 'error' => $this->pageTokenError($me->successful() ? $accounts : $me)];
            }
            $pages[] = $this->pageView((array) $me->json());
            $tokens[(string) $me->json('id')] = $token;
        }
        if ($pages === []) {
            return ['ok' => false, 'error' => __('This token is valid, but no Facebook Page is attached to it. Our team must give the Meta app access to your Page, then make the token again.')];
        }
        // Say up front when a Page already belongs to another shop, so
        // nobody confirms a Page only to be refused afterwards.
        $taken = ChannelConnection::where('channel', 'facebook')
            ->whereIn('external_id', array_column($pages, 'id'))->get()
            ->keyBy(fn ($c) => (string) $c->external_id);
        foreach ($pages as &$page) {
            $row = $taken[$page['id']] ?? null;
            $page['already_connected'] = $row && (int) $row->business_id !== $businessId;
            $page['is_current'] = $row && (int) $row->business_id === $businessId && $row->status !== 'disconnected';
        }
        unset($page);
        $lookupId = Str::random(40);
        Cache::put('fb_page_lookup_' . $lookupId, MetaGraphService::encrypt(json_encode([
            'business_id' => $businessId, 'tokens' => $tokens,
            'pages' => collect($pages)->keyBy('id')->all(),
        ])), now()->addMinutes(10));

        return ['ok' => true, 'pages' => $pages, 'lookup_id' => $lookupId];
    }

    /**
     * The Page token (and Meta's own Page details) behind a lookup id,
     * for THIS shop and THIS Page only. A lookup made by another shop,
     * an expired one, or a Page that was not in it resolves to null.
     *
     * @return array{token: string, page: array}|null
     */
    public function resolvePageLookup(int $businessId, string $lookupId, string $pageId): ?array
    {
        if ($lookupId === '' || ! preg_match('/^[A-Za-z0-9]{20,80}$/', $lookupId)) {
            return null;
        }
        $raw = MetaGraphService::decrypt(Cache::get('fb_page_lookup_' . $lookupId));
        $data = $raw ? json_decode($raw, true) : null;
        if (! is_array($data) || (int) ($data['business_id'] ?? 0) !== $businessId || empty($data['tokens'][$pageId])) {
            return null;
        }

        return ['token' => (string) $data['tokens'][$pageId], 'page' => (array) ($data['pages'][$pageId] ?? [])];
    }

    /**
     * This shop's own webhook details to paste into its Meta app: the
     * one callback URL plus a verify token generated for this shop
     * alone (the platform's global verify token is never shared with a
     * seller). MetaWebhookController accepts either.
     */
    public function webhookFor(int $businessId): array
    {
        $key = "meta_webhook.{$businessId}.verify_token";
        $verify = (string) $this->settings->get($key, '');
        if ($verify === '') {
            $verify = Str::random(40);
            $this->settings->set($key, $verify);
        }

        return ['url' => url('/api/webhooks/meta'), 'verify_token' => $verify];
    }

    /** Is this verify token any shop's own? Constant-time per candidate. */
    public static function shopVerifyTokenMatches(string $given): bool
    {
        if ($given === '') {
            return false;
        }
        foreach (\App\Models\Setting::where('key', 'like', 'meta_webhook.%.verify_token')->get() as $row) {
            $own = (string) $row->decodedValue();
            if ($own !== '' && hash_equals($own, $given)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run the Meta check against one connection row and record the
     * outcome on the row: a pass marks it connected and refreshes the
     * display name from Meta's own answer; a failure marks it error
     * with Meta's message, which is what the Settings card and the
     * Work Inbox channel_broken rule read.
     */
    public function check(ChannelConnection $conn): array
    {
        $result = $this->graph->checkConfig((string) $conn->channel, $conn->config());
        $patch = [
            'last_checked_at' => now(),
            'status' => $result['ok'] ? 'connected' : (! empty($result['unsupported']) ? 'unsupported' : 'error'),
            'last_error' => $result['ok'] ? null : (string) $result['detail'],
        ];
        if ($result['ok'] && ! empty($result['name'])) {
            $patch['display_name'] = (string) $result['name'];
        }
        $meta = (array) ($conn->meta ?? []);
        $metaChanged = false;
        if ($result['ok'] && ! empty($result['phone'])) {
            $meta['display_phone_number'] = (string) $result['phone'];
            $metaChanged = true;
        }
        if ($result['ok'] && ! empty($result['picture'])) {
            $meta['picture_url'] = (string) $result['picture'];
            $metaChanged = true;
        }
        if ($result['ok'] && ! empty($result['username'])) {
            $meta['username'] = ltrim((string) $result['username'], '@');
            $metaChanged = true;
        }
        if ($result['ok'] && ! empty($result['account_type'])) {
            $meta['account_type'] = strtolower((string) $result['account_type']);
            $metaChanged = true;
        }
        if ($metaChanged) {
            $patch['meta'] = $meta;
        }
        $conn->forceFill($patch)->save();

        return $result;
    }

    /**
     * Subscribe the linked Facebook Page so Instagram Messaging webhooks reach MetaWebhookController.
     */
    public function subscribeInstagram(ChannelConnection $conn): array
    {
        $token = $conn->token();
        $pageId = trim((string) ($conn->parent_external_id ?? ''));
        if (! $token) {
            return ['ok' => false, 'detail' => 'Token is missing'];
        }
        if ($pageId === '') {
            return ['ok' => false, 'detail' => 'Linked Facebook Page ID is required for Instagram webhook subscription'];
        }
        try {
            $res = Http::timeout(12)->post(self::API . "/{$pageId}/subscribed_apps", [
                'access_token' => $token,
                'subscribed_fields' => 'messages,messaging_postbacks,message_echoes,message_deliveries,message_reads,message_reactions',
            ]);
            if ($res->successful() && $res->json('success')) {
                return ['ok' => true, 'detail' => 'Subscribed'];
            }

            return ['ok' => false, 'detail' => (string) ($res->json('error.message') ?? ('HTTP ' . $res->status()))];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Subscribe the platform app to a Page so its messages and feed
     * comments actually reach the webhook. Uses the Page's own token.
     */
    public function subscribeFacebook(ChannelConnection $conn): array
    {
        $token = $conn->token();
        if (! $token) {
            return ['ok' => false, 'detail' => 'Token is missing'];
        }
        try {
            $res = Http::timeout(12)->post(self::API . "/{$conn->external_id}/subscribed_apps", [
                'access_token' => $token,
                // Every field MetaWebhookController actually handles. feed =
                // comments; echoes/deliveries/reads/reactions were handled
                // in code but never subscribed, so they never arrived.
                'subscribed_fields' => 'messages,messaging_postbacks,message_echoes,message_deliveries,message_reads,message_reactions,feed',
            ]);
            if ($res->successful() && $res->json('success')) {
                return ['ok' => true, 'detail' => 'Subscribed'];
            }

            return ['ok' => false, 'detail' => (string) ($res->json('error.message') ?? ('HTTP ' . $res->status()))];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    /** Best-effort unsubscribe on disconnect; our drop rule covers a failure. */
    public function unsubscribeFacebook(ChannelConnection $conn): void
    {
        $token = $conn->token();
        if (! $token) {
            return;
        }
        try {
            Http::timeout(12)->delete(self::API . "/{$conn->external_id}/subscribed_apps", [
                'access_token' => $token,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Channel unsubscribe failed', ['connection_id' => $conn->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Disconnect: unsubscribe first (Facebook/Instagram), then mark the row
     * disconnected and CLEAR the token & app secret — a disconnected row must not
     * keep any usable credential. Ids stay so reconnect can prefill.
     */
    public function disconnect(ChannelConnection $conn): void
    {
        if ($conn->channel === 'facebook') {
            $this->unsubscribeFacebook($conn);
        }
        $patch = ['status' => 'disconnected', 'token_enc' => null, 'last_error' => null];
        if (Schema::hasColumn('channel_connections', 'app_secret_enc')) {
            $patch['app_secret_enc'] = null; // no usable credential stays behind
        }
        if (Schema::hasColumn('channel_connections', 'disconnected_at')) {
            $patch['disconnected_at'] = now();
        }
        $conn->forceFill($patch)->save();
    }

    /**
     * The token-free view of one connection for the Settings page:
     * ids and display data, a token set-flag and (outside view-as) the
     * token's last 4 characters. The token value never crosses.
     */
    public function view(ChannelConnection $conn, bool $redactLast4 = false): array
    {
        $exp = $conn->effectiveTokenExpiresAt();
        $isExpired = $conn->isTokenExpired();
        $isExpiringSoon = $conn->isTokenExpiringSoon(7);

        return [
            'id' => (int) $conn->id,
            'channel' => (string) $conn->channel,
            'external_id' => (string) $conn->external_id,
            'parent_external_id' => (string) ($conn->parent_external_id ?? ''),
            'display_name' => (string) ($conn->display_name ?? ''),
            'picture_url' => (string) (($conn->meta['picture_url'] ?? null) ?? ''),
            'phone_number' => (string) (($conn->meta['display_phone_number'] ?? null) ?? ''),
            'token_set' => ! empty($conn->token_enc),
            'token_last4' => $redactLast4 ? null : $conn->tokenLast4(),
            'status' => $isExpired ? 'expired' : (string) $conn->status,
            'is_expired' => $isExpired,
            'is_expiring_soon' => $isExpiringSoon,
            'token_expires_at' => $exp?->toIso8601String(),
            'token_expires_at_label' => $exp ? DhakaTime::fmt($exp, 'd/m/Y') : null,
            'last_error' => (string) ($conn->last_error ?? ''),
            'last_checked_at' => DhakaTime::fmt($conn->last_checked_at, 'd M Y, h:i A'),
            'connect_method' => (string) $conn->connect_method,
            'category' => (string) (($conn->meta['category'] ?? null) ?? ''),
            'followers' => isset($conn->meta['followers']) ? (int) $conn->meta['followers'] : null,
            // The Meta app behind this shop's webhook. The secret value
            // never crosses - a set-flag and (outside view-as) its last 4.
            'app_id' => (string) ($conn->app_id ?? ''),
            'app_secret_set' => ! empty($conn->app_secret_enc),
            'app_secret_last4' => $redactLast4 || empty($conn->app_secret_enc)
                ? null : substr((string) MetaGraphService::decrypt($conn->app_secret_enc), -4),
        ];
    }

    /** The seller Channels prop: Facebook, WhatsApp, Instagram (Direct + OAuth), and TikTok — strictly token-free. */
    public function viewFor(int $businessId, bool $redactLast4 = false): ?array
    {
        if ($businessId <= 0) {
            return null;
        }
        $out = [];
        foreach (['facebook', 'whatsapp', 'instagram'] as $channel) {
            $conn = ChannelConnection::forBusiness($businessId, $channel);
            $out[$channel] = $conn ? $this->view($conn, $redactLast4) : null;
        }
        $out['webhook'] = $this->webhookFor($businessId);
        $zernioConnect = app(\App\Services\Zernio\ZernioConnectService::class);
        $out['messenger_oauth'] = $zernioConnect->statusForBusiness($businessId);
        $out['instagram_oauth'] = $zernioConnect->instagramStatusForBusiness($businessId);

        $waSvc = app(\App\Services\WhatsApp\WhatsAppConnectionService::class);
        $waAccount = $waSvc->forBusiness($businessId);
        $out['whatsapp_direct'] = $waAccount ? $waSvc->safeSummary($waAccount) : null;

        // Step 5: seller-safe TikTok status (zero account_id, zero profile_id, zero internal transport name)
        $ttEnabled = \App\Services\Ai\SchemaGuard::hasTable('seller_settings')
            && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled')
            && (bool) \App\Models\SellerSetting::where('business_id', $businessId)->value('tiktok_enabled');
        $ttAutoCmt = \App\Services\Ai\SchemaGuard::hasTable('seller_settings')
            && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'tiktok_comment_auto_reply')
            && (bool) \App\Models\SellerSetting::where('business_id', $businessId)->value('tiktok_comment_auto_reply');
        $ttConn = ChannelConnection::where('business_id', $businessId)
            ->where('channel', \App\Services\ZernioService::CHANNEL)
            ->get()
            ->first(fn (ChannelConnection $c) => strtolower((string) (($c->meta ?? [])['platform'] ?? '')) === 'tiktok');

        $ttExp = $ttConn?->effectiveTokenExpiresAt();
        $ttExpired = $ttConn !== null && $ttConn->isTokenExpired();
        $ttExpiringSoon = $ttConn !== null && $ttConn->isTokenExpiringSoon(7);
        $ttConnected = $ttConn !== null && $ttConn->status !== 'disconnected' && ! $ttExpired;

        $zernioClient = app(\App\Services\Zernio\ZernioClient::class);
        $ttConnectEnabled = $zernioConnect->isEnabledForBusiness($businessId);
        $ttBillingBlocked = $zernioClient->isBillingBlocked();
        $ttCapReached = ! $ttConnected && $zernioConnect->activeConnectedAccountCount() >= $zernioConnect->maxConnectedAccounts();

        $out['tiktok'] = [
            'enabled' => $ttEnabled,
            'connect_enabled' => $ttConnectEnabled,
            'billing_blocked' => $ttBillingBlocked,
            'cap_reached' => $ttCapReached,
            'comment_auto_reply' => $ttAutoCmt,
            'connection' => $ttConn ? [
                'is_connected' => $ttConnected,
                'is_expired' => $ttExpired,
                'is_expiring_soon' => $ttExpiringSoon,
                'needs_reconnect' => $ttExpired || $ttConn->status === 'disconnected',
                'status' => $ttExpired ? 'expired' : $ttConn->status,
                'display_name' => (string) ($ttConn->display_name ?? ''),
                'username' => (string) (($ttConn->meta ?? [])['username'] ?? ''),
                'picture_url' => (string) (($ttConn->meta ?? [])['picture_url'] ?? ''),
                'token_expires_at' => $ttExp?->toIso8601String(),
                'token_expires_at_label' => $ttExp ? DhakaTime::fmt($ttExp, 'd/m/Y') : null,
            ] : null,
        ];

        return $out;
    }
}
