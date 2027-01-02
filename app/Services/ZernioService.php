<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Zernio is only the DOOR for Messenger/Instagram: Meta refuses our own
 * app's Messenger sends until pages_messaging is reviewed, while a
 * Page connected through Zernio can be answered through their API.
 * Nothing here writes a reply - the Rule Brain / Gemini pipeline
 * decides every word and every guard (money, stock, draft/auto,
 * zero points) exactly as on the Meta path; this class only carries
 * the finished message out and records the honest outcome.
 *
 * A shop's Zernio link is a channel_connections row with
 * channel='zernio', external_id = Zernio accountId,
 * parent_external_id = Zernio profileId, meta.page_id = Facebook
 * Page ID. A conversation/comment stamped with that row sends
 * through Zernio; every other row keeps the Meta path untouched, so
 * the two transports can never steal each other's threads.
 *
 * Docs (docs.zernio.com, checked 2026-12-21):
 *  - DM: POST https://api.zernio.com/v2/messages, body conversationId
 *    (+ optional accountId) and `message` (NOT text), required
 *    Idempotency-Key header. conversationId may be Zernio's id or
 *    the platform's; accountId + platformConversationId answers a
 *    message request (our fallback when no conversationId is stored).
 *  - Comment reply: POST /v2/comments/{commentId}/replies, body
 *    `text`, required Idempotency-Key. commentId is the composite
 *    {accountId}:{platformPostId}:{platformCommentId}, each part
 *    URL-encoded and the whole id URL-encoded again in the path.
 * Whether a v1 webhook conversationId is accepted by the v2 send is
 * documented as the same Zernio conversation id, but it is NOT yet
 * proven against the live account - a refusal lands in
 * meta.send_error verbatim instead of being hidden.
 */
class ZernioService
{
    public const CHANNEL = 'zernio';

    private const API = 'https://api.zernio.com/v2';

    public function __construct(private readonly SettingsService $settings) {}

    public function apiKey(): ?string
    {
        $key = MetaGraphService::decrypt($this->settings->get('zernio.api_key_enc'));

        return $key !== null && $key !== '' ? $key : null;
    }

    public function webhookSecret(): ?string
    {
        $secret = MetaGraphService::decrypt($this->settings->get('zernio.webhook_secret_enc'));

        return $secret !== null && $secret !== '' ? $secret : null;
    }

    /** The live Zernio row a conversation is stamped with, or null (Meta path). */
    public function connectionForConversation(Conversation $conv): ?ChannelConnection
    {
        return $this->stamped($conv->channel_connection_id, (int) $conv->business_id);
    }

    public function connectionForComment(Comment $comment): ?ChannelConnection
    {
        return $this->stamped($comment->channel_connection_id, (int) $comment->business_id);
    }

    private function stamped(mixed $id, int $businessId): ?ChannelConnection
    {
        if (! $id) {
            return null;
        }
        $conn = ChannelConnection::find($id);

        return $conn && $conn->channel === self::CHANNEL && $conn->isLive()
            && (int) $conn->business_id === $businessId ? $conn : null;
    }

    /**
     * Webhook routing: accountId is the exact key; a Page ID routes
     * only when exactly one live mapping carries it, and a bare
     * profileId only when that profile holds exactly one mapping.
     * Ambiguous or unknown = null (the caller logs and drops - a shop
     * is never guessed).
     */
    public function resolveMapping(string $accountId, string $pageId, string $profileId, string $igUserId = ''): ?ChannelConnection
    {
        if ($accountId !== '') {
            $conn = ChannelConnection::forWebhook(self::CHANNEL, $accountId);
            if ($conn) {
                return $conn;
            }
        }
        $live = ChannelConnection::where('channel', self::CHANNEL)->where('status', '!=', 'disconnected')->get();
        if ($pageId !== '') {
            $byPage = $live->filter(fn ($c) => (string) (($c->meta ?? [])['page_id'] ?? '') === $pageId);
            if ($byPage->count() === 1) {
                return $byPage->first();
            }
        }
        if ($igUserId !== '') {
            $byIg = $live->filter(function ($c) use ($igUserId) {
                $m = (array) ($c->meta ?? []);
                $plat = strtolower((string) ($m['platform'] ?? ''));

                return $plat === 'instagram'
                    && ((string) ($m['ig_user_id'] ?? '') === $igUserId || (string) ($m['platform_user_id'] ?? '') === $igUserId);
            });
            if ($byIg->count() === 1) {
                return $byIg->first();
            }
        }
        if ($profileId !== '') {
            $byProfile = $live->where('parent_external_id', $profileId);
            if ($byProfile->count() === 1) {
                return $byProfile->first();
            }
        }

        return null;
    }

    /** The shop's live Zernio mapping for a Facebook Page ID, if any. */
    public static function linkedForPage(int $businessId, string $pageId): ?ChannelConnection
    {
        if ($pageId === '') {
            return null;
        }

        return ChannelConnection::where('business_id', $businessId)
            ->where('channel', self::CHANNEL)->where('status', '!=', 'disconnected')->get()
            ->first(fn ($c) => (string) (($c->meta ?? [])['page_id'] ?? '') === $pageId);
    }

    /** The shop's live Zernio mapping for an Instagram Professional account ID, if any. */
    public static function linkedForInstagram(int $businessId, string $igUserId): ?ChannelConnection
    {
        if ($igUserId === '') {
            return null;
        }

        return ChannelConnection::where('business_id', $businessId)
            ->where('channel', self::CHANNEL)->where('status', '!=', 'disconnected')->get()
            ->first(function (ChannelConnection $c) use ($igUserId) {
                $m = (array) ($c->meta ?? []);
                if (strtolower((string) ($m['platform'] ?? '')) !== 'instagram') {
                    return false;
                }

                return (string) ($m['ig_user_id'] ?? '') === $igUserId
                    || (string) ($m['platform_user_id'] ?? '') === $igUserId;
            });
    }

    /**
     * Send one finished chat message through Zernio. Same gating and
     * bookkeeping as MetaGraphService::dispatch: only an outgoing
     * 'sent' row goes out, the 24-hour window is honoured, and the
     * outcome (including Zernio's own error text) is recorded on the
     * message so the inbox can show it. Returns [ok, error|null].
     */
    public function dispatch(ChatMessage $msg, ChannelConnection $conn): array
    {
        if ($msg->direction !== 'out' || $msg->status !== 'sent') {
            return [true, null];
        }
        // Idempotent replay guard: never double-send an already accepted message.
        if (
            trim((string) ($msg->external_id ?? '')) !== ''
            && in_array(strtolower((string) ($msg->delivery_status ?? '')), ['sent', 'delivered', 'read'], true)
        ) {
            return [true, null];
        }
        if ($msg->sender === 'ai' && ($leak = \App\Services\Ai\Pipeline\ToolLeakGuard::detect((string) $msg->body)) !== null) {
            Log::error('transport_tool_leak_blocked', [
                'transport' => 'ZernioService::dispatch',
                'business_id' => (int) $msg->business_id,
                'conversation_id' => (int) $msg->conversation_id,
                'message_id' => (int) $msg->id,
                'reason' => $leak,
            ]);

            return [false, 'blocked_tool_leak:'.$leak];
        }
        $conv = $msg->conversation ?? Conversation::find($msg->conversation_id);
        if (! $conv) {
            return [true, null];
        }
        if (
            (int) $conv->business_id <= 0
            || (int) $conv->business_id !== (int) $msg->business_id
            || (int) $conn->business_id !== (int) $conv->business_id
        ) {
            Log::warning('ZernioService::dispatch blocked cross-tenant mismatch', [
                'message_id' => (int) $msg->id,
                'message_business_id' => (int) $msg->business_id,
                'conversation_business_id' => (int) $conv->business_id,
                'connection_business_id' => (int) $conn->business_id,
            ]);

            return [false, 'tenant_mismatch'];
        }
        $meta = (array) ($msg->meta ?? []);
        $fail = function (string $error, ?string $errorCode = null, bool $retryable = false, ?int $httpStatus = null) use ($msg, $meta): array {
            $meta['send_status'] = 'failed';
            $meta['send_error'] = substr($error, 0, 240);
            $meta['transport'] = 'zernio';
            if ($errorCode !== null) {
                $meta['error_code'] = $errorCode;
            }
            $meta['retryable'] = $retryable;
            if ($httpStatus !== null) {
                $meta['http_status'] = $httpStatus;
            }
            $msg->meta = $meta;
            if (\App\Services\Ai\SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
                $msg->delivery_status = 'failed';
            }
            $msg->save();
            Log::warning('Zernio send failed', [
                'message_id' => $msg->id,
                'business_id' => (int) $msg->business_id,
                'error_code' => $errorCode,
                'retryable' => $retryable,
            ]);

            return [false, $error];
        };
        if (! $conn->isLive()) {
            return $fail('Channel connection is disconnected or expired.', 'connection_inactive', false);
        }
        $windowDecision = app(\App\Services\Zernio\WindowGuard::class)->check($conv, $msg->sender === 'staff');
        if (! $windowDecision->allowed) {
            return $fail(app(\App\Services\Zernio\WindowGuard::class)->blockMessage($windowDecision), $windowDecision->reason, false);
        }
        $state = (array) ($conv->state_data ?? []);
        $conversationId = (string) ($state['zernio_conversation_id'] ?? '');
        $textBody = trim((string) $msg->body);
        $attType = strtolower((string) ($msg->attachment_type ?? ''));
        $attMeta = (array) ($msg->attachment_meta ?? []);
        $attUrl = trim((string) ($attMeta['url'] ?? ''));
        if ($attUrl === '' && ! empty($msg->attachment_path)) {
            $attUrl = url('/storage/'.ltrim((string) $msg->attachment_path, '/'));
        }
        $attName = trim((string) ($attMeta['name'] ?? $attMeta['title'] ?? ''));

        $body = ['accountId' => (string) $conn->external_id];
        if ($textBody !== '') {
            $body['message'] = $textBody;
        }
        if ($attUrl !== '' && in_array($attType, ['image', 'document', 'file'], true)) {
            $body['attachmentUrl'] = $attUrl;
            $body['attachmentType'] = $attType === 'image' ? 'image' : 'file';
        }
        if (! isset($body['message']) && ! isset($body['attachmentUrl'])) {
            $body['message'] = (string) $msg->body;
        }
        if ($conversationId !== '') {
            $body['conversationId'] = $conversationId;
        } elseif ((string) $conv->external_id !== '') {
            $body['platformConversationId'] = (string) $conv->external_id;
        } else {
            return $fail('No Zernio conversation id on this thread yet - the customer must message first', 'missing_conversation_id', false);
        }
        if ($windowDecision->messageTag !== null) {
            $body['messageTag'] = $windowDecision->messageTag;
        }

        // Route ALL Zernio DM sends centrally through ZernioClient so Messenger & Instagram
        // inherit 429/5xx backoff retries, 402 billing_blocked circuit-breaker, and Idempotency-Key.
        $eventId = (string) ($state['zernio_last_event_id'] ?? '');
        $idempotency = ($eventId !== '' ? substr($eventId, 0, 180) : 'scalenow') . '-' . $msg->id;
        $client = app(\App\Services\Zernio\ZernioClient::class);
        $res = $client->sendMessage($body, $idempotency);

        // Graceful fallback when platform rejects raw file attachment permanently: send clickable document URL
        if (! $res['ok'] && ! $res['retryable'] && $attUrl !== '' && in_array($attType, ['document', 'file'], true)) {
            unset($body['attachmentUrl'], $body['attachmentType']);
            $label = $attName !== '' ? $attName : 'Document';
            $docLine = "📎 {$label}\n{$attUrl}";
            $body['message'] = $textBody !== '' ? (str_contains($textBody, $attUrl) ? $textBody : "{$textBody}\n\n{$docLine}") : $docLine;
            $res = $client->sendMessage($body, $idempotency . '-link');
        }

        if (! $res['ok']) {
            return $fail(
                (string) ($res['error'] ?? 'Zernio send failed'),
                $res['error_code'] ?? null,
                (bool) ($res['retryable'] ?? false),
                isset($res['status']) ? (int) $res['status'] : null,
            );
        }

        $meta['send_status'] = 'delivered_to_zernio';
        $meta['transport'] = 'zernio';
        $meta['provider_accepted'] = true;
        $meta['provider_accepted_at'] = now()->toIso8601String();
        unset($meta['send_error'], $meta['error_code'], $meta['retryable'], $meta['http_status']);
        $msg->meta = $meta;
        if (\App\Services\Ai\SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            $msg->delivery_status = 'sent';
        }
        $data = (array) ($res['data'] ?? []);
        $sentId = (string) (
            $data['messageId']
            ?? $data['id']
            ?? $data['message']['id']
            ?? $data['data']['messageId']
            ?? $data['data']['id']
            ?? $data['platformMessageId']
            ?? ''
        );
        if ($sentId !== '') {
            $msg->external_id = $sentId;
        }
        $msg->save();

        return [true, null];
    }

    /** Public reply under a comment that arrived through Zernio. Returns [ok, error|null]. */
    public function replyToComment(Comment $comment, string $text, ChannelConnection $conn): array
    {
        $key = $this->apiKey();
        if (! $key) {
            return [false, 'Zernio API key is not set - add it in Settings, AI Integration, Zernio'];
        }
        $platformPostId = (string) $comment->post_ref;
        $platformCommentId = (string) $comment->external_id;
        if ($platformPostId === '' || $platformCommentId === '') {
            return [false, 'This comment carries no Zernio post/comment id to reply to'];
        }
        $composite = implode(':', array_map('rawurlencode', [(string) $conn->external_id, $platformPostId, $platformCommentId]));
        try {
            $res = Http::timeout(12)->withToken($key)
                ->withHeaders(['Idempotency-Key' => 'comment-' . sha1($composite . '|' . $text)])
                ->post(self::API . '/comments/' . rawurlencode($composite) . '/replies', ['text' => $text]);
        } catch (\Throwable $e) {
            return [false, $e->getMessage()];
        }

        return $res->successful() ? [true, null] : [false, $this->errorText($res)];
    }

    private function errorText(Response $res): string
    {
        $error = $res->json('error');
        $text = is_array($error) ? (string) ($error['message'] ?? $error['code'] ?? '') : (string) ($error ?? '');
        if ($text === '') {
            $text = (string) ($res->json('message') ?? '');
        }

        return 'Zernio HTTP ' . $res->status() . ($text !== '' ? ': ' . $text : '');
    }

    /** Platform-admin view: set-flags and last 4 only, never a secret value. */
    public function adminView(): array
    {
        $key = $this->apiKey();
        $secret = $this->webhookSecret();
        $connect = app(\App\Services\Zernio\ZernioConnectService::class);
        $client = app(\App\Services\Zernio\ZernioClient::class);
        $hasSellerToggle = \App\Services\Ai\SchemaGuard::hasTable('seller_settings')
            && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'zernio_connect_enabled');
        $hasTikTokToggle = \App\Services\Ai\SchemaGuard::hasTable('seller_settings')
            && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled');
        $hasDeleteAfter = \App\Services\Ai\SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at');
        $enabledByShop = $hasSellerToggle
            ? \App\Models\SellerSetting::pluck('zernio_connect_enabled', 'business_id')->all()
            : [];
        $tiktokEnabledByShop = $hasTikTokToggle
            ? \App\Models\SellerSetting::pluck('tiktok_enabled', 'business_id')->all()
            : [];

        $activeCount = $connect->activeConnectedAccountCount();
        $estimatedCostUsd = self::estimateMonthlyCostUsd($activeCount);
        $webhookLastAt = \App\Services\Ai\SchemaGuard::hasTable('webhook_events')
            ? \App\Models\WebhookEvent::where('provider', self::CHANNEL)->latest('received_at')->value('received_at')
            : null;
        $errors24h = \App\Services\Ai\SchemaGuard::hasTable('webhook_events')
            ? \App\Models\WebhookEvent::where('provider', self::CHANNEL)
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subHours(24))
                ->count()
            : 0;

        $allMappings = ChannelConnection::where('channel', self::CHANNEL)->with('business:id,name')->orderBy('id')->get();
        $byPlatform = ['facebook' => 0, 'tiktok' => 0, 'instagram' => 0];
        foreach ($allMappings as $mc) {
            if ($mc->status !== 'disconnected') {
                $plat = strtolower((string) (($mc->meta ?? [])['platform'] ?? 'facebook'));
                if (! isset($byPlatform[$plat])) {
                    $byPlatform[$plat] = 0;
                }
                $byPlatform[$plat]++;
            }
        }

        return [
            'webhook_url' => url('/api/webhooks/zernio'),
            'api_key_set' => $key !== null,
            'api_key_last4' => $key ? substr($key, -4) : null,
            'api_key_label' => (string) $this->settings->get('zernio.api_key_label', ''),
            'webhook_secret_set' => $secret !== null,
            'webhook_secret_last4' => $secret ? substr($secret, -4) : null,
            'webhook_last_received_at' => $webhookLastAt instanceof \Carbon\CarbonInterface ? $webhookLastAt->toIso8601String() : ($webhookLastAt ? (string) $webhookLastAt : null),
            'errors_last_24h' => $errors24h,
            'max_connected_accounts' => $connect->maxConnectedAccounts(),
            'active_connected_accounts' => $activeCount,
            'estimated_monthly_cost_usd' => $estimatedCostUsd,
            'by_platform' => $byPlatform,
            'billing_blocked' => $client->isBillingBlocked(),
            'billing_blocked_reason' => $client->billingBlockedReason(),
            'shops' => Business::orderBy('name')->get(['id', 'name'])
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'name' => $b->name,
                    'zernio_connect_enabled' => (bool) ($enabledByShop[$b->id] ?? false),
                    'tiktok_enabled' => (bool) ($tiktokEnabledByShop[$b->id] ?? false),
                ])->all(),
            'mappings' => $allMappings
                ->map(function ($c) use ($hasDeleteAfter) {
                    $del = $hasDeleteAfter ? $c->zernio_delete_after_at : null;

                    return [
                        'id' => $c->id,
                        'business_id' => $c->business_id,
                        'shop' => $c->business?->name,
                        'platform' => (string) (($c->meta ?? [])['platform'] ?? 'facebook'),
                        'account_id' => (string) $c->external_id,
                        'profile_id' => (string) ($c->parent_external_id ?? ''),
                        'page_id' => (string) (($c->meta ?? [])['page_id'] ?? ''),
                        'username' => (string) (($c->meta ?? [])['username'] ?? ''),
                        'display_name' => (string) ($c->display_name ?? ''),
                        'status' => $c->status,
                        'delete_after_at' => $del instanceof \Carbon\CarbonInterface ? $del->toIso8601String() : ($del ? (string) $del : null),
                    ];
                })->all(),
        ];
    }

    /**
     * Fetch live connected accounts directly from Zernio (/accounts) and cross-reference
     * with our channel_connections mappings. Never hides API failures behind 0.
     *
     * @return array{ok: bool, configured: bool, status: int, total: int, accounts: list<array<string, mixed>>, error: ?string, error_code: ?string}
     */
    public function liveRemoteAccounts(): array
    {
        if (! $this->apiKey()) {
            return [
                'ok' => false,
                'configured' => false,
                'status' => 0,
                'total' => 0,
                'accounts' => [],
                'error' => 'Zernio API key is not configured yet.',
                'error_code' => 'missing_api_key',
            ];
        }

        $client = app(\App\Services\Zernio\ZernioClient::class);
        $res = $client->get('/accounts');
        if (! $res['ok']) {
            $status = (int) ($res['status'] ?? 0);
            $errText = trim((string) ($res['error'] ?? ''));
            if ($errText === '') {
                $errText = $status > 0
                    ? "Zernio API request failed (HTTP {$status}). Check your API key."
                    : 'Could not reach Zernio API. Please try again.';
            }

            return [
                'ok' => false,
                'configured' => true,
                'status' => $status,
                'total' => 0,
                'accounts' => [],
                'error' => $errText,
                'error_code' => $res['error_code'] ?? 'api_error',
            ];
        }

        $rawAccounts = (array) ($res['data']['accounts'] ?? $res['data']['data'] ?? (is_array($res['data']) && array_is_list($res['data']) ? $res['data'] : []));
        $localByExternalId = ChannelConnection::where('channel', self::CHANNEL)
            ->with('business:id,name')
            ->get()
            ->keyBy('external_id');

        $accounts = [];
        foreach ($rawAccounts as $a) {
            if (! is_array($a)) {
                continue;
            }
            $accountId = trim((string) ($a['_id'] ?? $a['id'] ?? $a['accountId'] ?? ''));
            if ($accountId === '') {
                continue;
            }
            $rawProfile = $a['profileId'] ?? '';
            $profileId = is_array($rawProfile)
                ? trim((string) ($rawProfile['_id'] ?? $rawProfile['id'] ?? ''))
                : trim((string) $rawProfile);
            $platform = strtolower(trim((string) ($a['platform'] ?? 'facebook')));
            $username = ltrim(trim((string) ($a['username'] ?? '')), '@');
            $displayName = trim((string) ($a['displayName'] ?? $a['name'] ?? $username));
            $pageId = trim((string) ($a['platformUserId'] ?? $a['metadata']['pageId'] ?? ''));
            $isActive = array_key_exists('isActive', $a) ? (bool) $a['isActive'] : true;
            $remoteStatus = strtolower(trim((string) ($a['status'] ?? ($isActive ? 'connected' : 'disconnected'))));

            $local = $localByExternalId->get($accountId);
            $isLinked = $local !== null && $local->status !== 'disconnected';

            $accounts[] = [
                'account_id' => $accountId,
                'profile_id' => $profileId,
                'platform' => $platform,
                'display_name' => $displayName,
                'username' => $username,
                'page_id' => $platform === 'tiktok' ? '' : $pageId,
                'remote_status' => $remoteStatus !== '' ? $remoteStatus : 'connected',
                'linked' => $isLinked,
                'linked_connection_id' => $local?->id,
                'linked_shop_id' => $local ? (int) $local->business_id : null,
                'linked_shop_name' => $local?->business?->name,
                'linked_status' => $local?->status,
            ];
        }

        return [
            'ok' => true,
            'configured' => true,
            'status' => (int) ($res['status'] ?? 200),
            'total' => count($accounts),
            'accounts' => $accounts,
            'error' => null,
            'error_code' => null,
        ];
    }

    /**
     * Graduated Zernio pricing estimate (verified 2026-12-23):
     * 1-2 accounts: $0; 3-10: $6/each; 11-100: $3/each; 101+: $1/each.
     */
    public static function estimateMonthlyCostUsd(int $activeAccounts): int
    {
        if ($activeAccounts <= 2) {
            return 0;
        }
        $tier1 = min($activeAccounts, 10) - 2;
        $tier2 = max(0, min($activeAccounts, 100) - 10);
        $tier3 = max(0, $activeAccounts - 100);

        return ($tier1 * 6) + ($tier2 * 3) + ($tier3 * 1);
    }
}
