<?php

namespace App\Services\Zernio;

use App\Jobs\CacheVoiceMediaJob;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\WebhookEvent;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\Messaging\AttachmentNormalizer;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Processes persisted Zernio webhook events asynchronously (via ProcessZernioWebhookJob).
 *
 * Handles:
 * - message.received / comment.received: preserves existing "One Page, One DM Door"
 *   dedupe (commit d28927c) and legacy Rule Brain inbound handling verbatim.
 * - account.connected: marks connected and cancels any pending 7-day deletion.
 * - account.disconnected / account.error / account.restricted / account.permissions_changed:
 *   marks disconnected, notifies seller, NEVER schedules deletion.
 * - message.delivered / message.failed: updates chat_messages.delivery_status and meta
 *   so delivery status/failures appear in the existing Inbox UI.
 */
class ZernioWebhookProcessor
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly RuleBrainService $brain,
        private readonly MetaGraphService $graph,
        private readonly ZernioService $zernio,
        private readonly ZernioDisconnectService $disconnects,
    ) {}

    public function process(WebhookEvent $webhookEvent): void
    {
        if (in_array($webhookEvent->status, ['processed', 'ignored'], true)) {
            return;
        }

        $webhookEvent->attempts = (int) $webhookEvent->attempts + 1;
        $payload = (array) ($webhookEvent->payload_enc ?? []);
        $event = (string) ($webhookEvent->event_type ?: ($payload['event'] ?? ''));

        try {
            $handled = match ($event) {
                'message.received' => $this->handleMessage($payload, $webhookEvent),
                'referral.received' => $this->handleReferral($payload, $webhookEvent),
                'comment.received' => $this->handleComment($payload, $webhookEvent),
                'comment.updated' => $this->handleCommentUpdated($payload, $webhookEvent),
                'comment.deleted' => $this->handleCommentDeleted($payload, $webhookEvent),
                'account.connected' => $this->handleAccountConnected($payload, $webhookEvent),
                'account.disconnected', 'account.error', 'account.restricted', 'account.permissions_changed' => $this->handleAccountProblem($event, $payload, $webhookEvent),
                'message.sent' => $this->handleMessageStatus('sent', $payload, $webhookEvent),
                'message.delivered' => $this->handleMessageStatus('delivered', $payload, $webhookEvent),
                'message.read' => $this->handleMessageStatus('read', $payload, $webhookEvent),
                'message.failed' => $this->handleMessageStatus('failed', $payload, $webhookEvent),
                default => 'ignored',
            };

            $webhookEvent->status = $handled;
            $webhookEvent->processed_at = now();
            $webhookEvent->error = null;
            $webhookEvent->save();
        } catch (\Throwable $e) {
            $webhookEvent->status = 'failed';
            $webhookEvent->error = substr($e->getMessage(), 0, 500);
            $webhookEvent->save();

            Log::error('Zernio webhook event processing failed', [
                'webhook_event_id' => $webhookEvent->id,
                'event' => $event,
                'error_class' => get_class($e),
            ]);
        }
    }

    /**
     * Un-migrated database fallback when webhook_events table does not exist yet:
     * processes the already-verified payload without persisting a WebhookEvent row.
     */
    public function processRawPayload(array $payload, string $event): string
    {
        $ephemeral = new WebhookEvent([
            'provider' => 'zernio',
            'event_type' => $event,
        ]);

        return match ($event) {
            'message.received' => $this->handleMessage($payload, $ephemeral),
            'referral.received' => $this->handleReferral($payload, $ephemeral),
            'comment.received' => $this->handleComment($payload, $ephemeral),
            'comment.updated' => $this->handleCommentUpdated($payload, $ephemeral),
            'comment.deleted' => $this->handleCommentDeleted($payload, $ephemeral),
            'account.connected' => $this->handleAccountConnected($payload, $ephemeral),
            'account.disconnected', 'account.error', 'account.restricted', 'account.permissions_changed' => $this->handleAccountProblem($event, $payload, $ephemeral),
            'message.sent' => $this->handleMessageStatus('sent', $payload, $ephemeral),
            'message.delivered' => $this->handleMessageStatus('delivered', $payload, $ephemeral),
            'message.read' => $this->handleMessageStatus('read', $payload, $ephemeral),
            'message.failed' => $this->handleMessageStatus('failed', $payload, $ephemeral),
            default => 'ignored',
        };
    }

    /**
     * Resolve the shop mapping from accountId, profile externalId (= business_id),
     * or unique pageId / profileId. Unknown account = null (never guess a shop).
     */
    private function resolveConnection(array $payload): ?ChannelConnection
    {
        $account = (array) ($payload['account'] ?? []);
        $profiles = (array) ($payload['profiles'] ?? []);
        $firstProfile = is_array($profiles[0] ?? null) ? $profiles[0] : [];

        $accountId = (string) ($account['accountId'] ?? $account['id'] ?? '');
        $pageId = (string) ($account['pageId'] ?? '');
        $igUserId = (string) ($account['instagramAccountId'] ?? $account['igUserId'] ?? ($this->channel($payload) === 'instagram' ? ($account['platformUserId'] ?? '') : ''));
        $profileId = (string) ($account['profileId'] ?? ($firstProfile['id'] ?? ''));

        $conn = $this->zernio->resolveMapping($accountId, $pageId, $profileId, $igUserId);
        if ($conn) {
            return $conn;
        }

        // Also match disconnected rows by exact accountId for account.connected / account.disconnected.
        if ($accountId !== '') {
            $anyConn = ChannelConnection::where('channel', ZernioService::CHANNEL)
                ->where('external_id', $accountId)
                ->first();
            if ($anyConn) {
                return $anyConn;
            }
        }

        // Fall back to explicit profile externalId (= our business_id) when present.
        $extBizId = $this->resolveBusinessIdFromProfiles($profiles);
        if ($extBizId !== null) {
            $byBiz = ChannelConnection::where('business_id', $extBizId)
                ->where('channel', ZernioService::CHANNEL)
                ->when($profileId !== '', fn ($q) => $q->where('parent_external_id', $profileId))
                ->latest('id')
                ->first();
            if ($byBiz) {
                return $byBiz;
            }
        }

        Log::warning('Zernio webhook for unmapped account', [
            'account_id' => $accountId,
            'profile_id' => $profileId,
            'page_id' => $pageId,
        ]);

        return null;
    }

    private function resolveBusinessIdFromProfiles(array $profiles): ?int
    {
        foreach ($profiles as $profile) {
            if (! is_array($profile)) {
                continue;
            }
            $ext = trim((string) ($profile['externalId'] ?? ''));
            if ($ext !== '' && ctype_digit($ext)) {
                $id = (int) $ext;
                if (Business::whereKey($id)->exists()) {
                    return $id;
                }
            }
        }

        return null;
    }

    private function channel(array $payload, string $fallback = 'facebook'): string
    {
        $platform = strtolower(trim((string) ($payload['account']['platform']
            ?? $payload['message']['platform'] ?? $payload['comment']['platform'] ?? $fallback)));

        if (in_array($platform, ['messenger', 'fb'], true)) {
            $platform = 'facebook';
        } elseif ($platform === 'wa') {
            $platform = 'whatsapp';
        } elseif ($platform === 'ig') {
            $platform = 'instagram';
        } elseif ($platform === 'tt') {
            $platform = 'tiktok';
        }

        return in_array($platform, ['facebook', 'instagram', 'whatsapp', 'tiktok'], true) ? $platform : $fallback;
    }

    private function handleAccountConnected(array $payload, WebhookEvent $webhookEvent): string
    {
        $account = (array) ($payload['account'] ?? []);
        $profiles = (array) ($payload['profiles'] ?? []);
        $accountId = trim((string) ($account['accountId'] ?? $account['id'] ?? ''));
        $profileId = trim((string) ($account['profileId'] ?? (($profiles[0]['id'] ?? '') ?: '')));
        if ($accountId === '') {
            return 'ignored';
        }

        $conn = $this->resolveConnection($payload);
        $bizId = $conn ? (int) $conn->business_id : $this->resolveBusinessIdFromProfiles($profiles);
        if ($bizId === null) {
            return 'ignored';
        }

        $webhookEvent->business_id = $bizId;
        $meta = (array) ($conn?->meta ?? []);
        $evtPlatform = $this->channel($payload, (string) ($meta['platform'] ?? 'facebook'));
        $meta['platform'] = $evtPlatform;
        if (! empty($account['pageId'])) {
            $meta['page_id'] = (string) $account['pageId'];
        }
        if ($evtPlatform === 'instagram') {
            $igUid = (string) ($account['instagramAccountId'] ?? $account['igUserId'] ?? $account['platformUserId'] ?? '');
            if ($igUid !== '') {
                $meta['ig_user_id'] = $igUid;
                $meta['platform_user_id'] = $igUid;
            }
        }
        if (! empty($account['username'])) {
            $meta['username'] = ltrim((string) $account['username'], '@');
        }
        unset($meta['disconnect_reason'], $meta['zernio_deleted_at']);

        $attrs = [
            'business_id' => $bizId,
            'parent_external_id' => $profileId !== '' ? $profileId : $conn?->parent_external_id,
            'display_name' => (string) ($account['displayName'] ?? $account['username'] ?? $conn?->display_name ?? 'Facebook Page'),
            'status' => 'connected',
            'last_error' => null,
            'last_checked_at' => now(),
            'meta' => $meta,
        ];
        if (SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
            $attrs['disconnected_at'] = null;
        }
        if (SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at')) {
            $attrs['zernio_delete_after_at'] = null; // Reconnect cancels any pending deletion.
        }

        ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            $attrs,
        );

        return 'processed';
    }

    private function handleAccountProblem(string $event, array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn) {
            return 'ignored';
        }

        $webhookEvent->business_id = (int) $conn->business_id;
        $account = (array) ($payload['account'] ?? []);
        $disconnectionType = strtolower((string) ($account['disconnectionType'] ?? 'unintentional'));
        $reason = (string) ($account['reason'] ?? $payload['error']['message'] ?? $payload['reason'] ?? 'Connection needs reconnect');

        if ($event === 'account.disconnected' && $disconnectionType === 'intentional') {
            // Intentional removal (e.g. from our scheduled delete command or Zernio dashboard):
            // mark disconnected without overriding any existing scheduled deletion timestamp.
            $conn->status = 'disconnected';
            if (SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
                $conn->disconnected_at = $conn->disconnected_at ?? now();
            }
            $conn->save();

            return 'processed';
        }

        // Unintentional disconnect / token expiry / account.error / account.restricted:
        // NEVER sets zernio_delete_after_at; notifies seller & shows reconnect banner.
        $this->disconnects->handleEventDrivenDisconnect($conn, $event, $reason);

        return 'processed';
    }

    private function handleMessageStatus(string $status, array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn) {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        $msgData = (array) ($payload['message'] ?? []);
        $candidates = array_values(array_filter(array_unique([
            trim((string) ($msgData['id'] ?? '')),
            trim((string) ($msgData['platformMessageId'] ?? '')),
        ])));

        if ($candidates === []) {
            return 'ignored';
        }

        $chatMessage = ChatMessage::where('business_id', $biz)
            ->where('direction', 'out')
            ->whereIn('external_id', $candidates)
            ->latest('id')
            ->first();

        if (! $chatMessage) {
            if ($status === 'sent') {
                return $this->syncExternalOutboundMessage($payload, $conn, $biz, $candidates);
            }

            return 'ignored';
        }

        $meta = (array) ($chatMessage->meta ?? []);
        $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        $curDelivery = strtolower((string) ($chatMessage->delivery_status ?? ($meta['delivery_status'] ?? '')));

        if ($status === 'failed') {
            if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
                $chatMessage->delivery_status = 'failed';
            }
            $meta['delivery_status'] = 'failed';
            $err = (array) ($payload['error'] ?? []);
            $parts = array_filter([
                isset($err['code']) ? (string) $err['code'] : '',
                isset($err['title']) ? (string) $err['title'] : '',
                isset($err['message']) ? (string) $err['message'] : '',
            ]);
            $chName = match ($this->channel($payload)) {
                'tiktok' => 'TikTok',
                'instagram' => 'Instagram',
                'whatsapp' => 'WhatsApp',
                default => 'Messenger',
            };
            $errorText = $parts !== [] ? implode(' - ', $parts) : "Delivery failed on {$chName}";
            $meta['send_status'] = 'failed';
            $meta['send_error'] = substr($errorText, 0, 240);
        } else {
            // Monotonic progression: sent -> delivered -> read (never downgrade read/delivered to sent,
            // and NEVER mark sent/delivered/read as failed!).
            $effectiveStatus = (($rank[$status] ?? 0) >= ($rank[$curDelivery] ?? 0)) ? $status : $curDelivery;
            if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
                $chatMessage->delivery_status = $effectiveStatus;
            }
            $meta['delivery_status'] = $effectiveStatus;
            $meta['send_status'] = $effectiveStatus === 'sent' ? 'sent' : 'delivered';
            if ($status === 'delivered') {
                $meta['delivered_at'] = (string) ($payload['statusAt'] ?? now()->toIso8601String());
            } elseif ($status === 'read') {
                $meta['read_at'] = (string) ($payload['statusAt'] ?? now()->toIso8601String());
            }
            unset($meta['send_error']);
        }

        $chatMessage->meta = $meta;
        $chatMessage->save();

        \App\Models\AiFollowUp::syncDeliveryReceipt(
            $biz,
            (int) $chatMessage->id,
            $status === 'failed' ? \App\Models\AiFollowUp::DELIVERY_FAILED : (string) ($chatMessage->delivery_status ?: $status),
            $status === 'failed' ? (string) ($meta['send_error'] ?? null) : null,
        );

        return 'processed';
    }

    /**
     * Persist an outgoing message echoed by Zernio (sent from TikTok app, Facebook Page Inbox,
     * Zernio dashboard, or our own platform before external_id was stamped) so sent replies
     * ALWAYS appear in the seller's Inbox without duplicates.
     *
     * @param  list<string>  $candidates
     */
    private function syncExternalOutboundMessage(array $payload, ChannelConnection $conn, int $biz, array $candidates): string
    {
        $msgData = (array) ($payload['message'] ?? []);
        $convData = (array) ($payload['conversation'] ?? []);
        $channel = $this->channel($payload);

        $text = trim((string) ($msgData['text'] ?? $msgData['content'] ?? ''));
        $metadata = (array) ($payload['metadata'] ?? []);
        $attachment = app(AttachmentNormalizer::class)->extractFromZernio($msgData, $metadata);
        $ttMsgType = strtolower(trim((string) ($metadata['tiktokMessageType'] ?? '')));

        if ($text === '' && $attachment === null) {
            if ($channel === 'tiktok' && $ttMsgType !== '') {
                $isVoiceLikely = in_array($ttMsgType, ['audio', 'voice', 'other'], true);
                $attachment = [
                    'type' => $isVoiceLikely ? 'audio' : 'unsupported',
                    'path' => null,
                    'meta' => array_filter([
                        'voice' => $isVoiceLikely ? true : null,
                        'tiktok_message_type' => $ttMsgType,
                        'voice_status' => $isVoiceLikely ? 'audio_pending' : null,
                        'platform_message_id' => ! empty($msgData['platformMessageId']) ? (string) $msgData['platformMessageId'] : null,
                    ], fn ($v) => $v !== '' && $v !== null),
                ];
            } else {
                return 'ignored';
            }
        } elseif ($attachment !== null && $attachment['type'] === 'audio') {
            $attachment['meta'] = array_merge((array) ($attachment['meta'] ?? []), array_filter([
                'voice' => true,
                'voice_status' => 'audio_pending',
                'platform_message_id' => ! empty($msgData['platformMessageId']) ? (string) $msgData['platformMessageId'] : null,
            ], fn ($v) => $v !== '' && $v !== null));
        }

        $zernioConvId = trim((string) ($msgData['conversationId'] ?? $convData['id'] ?? ''));
        $participantId = trim((string) ($convData['participantId'] ?? $msgData['recipient']['id'] ?? ''));
        $participantName = trim((string) ($convData['participantName'] ?? $convData['participantUsername'] ?? ''));

        $conv = null;
        if ($participantId !== '') {
            $conv = Conversation::where('business_id', $biz)
                ->where('channel', $channel)
                ->where('external_id', $participantId)
                ->first();
        }
        if (! $conv && $zernioConvId !== '') {
            $conv = Conversation::where('business_id', $biz)
                ->where('channel', $channel)
                ->where('state_data', 'like', '%'.$zernioConvId.'%')
                ->latest('id')
                ->first();
        }
        if (! $conv && $participantId !== '') {
            $defaultName = $channel === 'tiktok' ? 'TikTok user' : 'Messenger user';
            $conv = Conversation::create([
                'business_id' => $biz,
                'channel' => $channel,
                'external_id' => $participantId,
                'customer_name' => $participantName !== '' ? $participantName : $defaultName,
                'channel_connection_id' => $conn->id,
            ]);
        }
        if (! $conv) {
            return 'ignored';
        }

        $primaryExtId = $candidates[0] ?? '';

        // 1. Exact dedupe on any known candidate id
        if ($candidates !== []) {
            $existing = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->whereIn('external_id', $candidates)
                ->latest('id')
                ->first();
            if ($existing) {
                $m = (array) ($existing->meta ?? []);
                $m['send_status'] = 'sent';
                unset($m['send_error']);
                $existing->meta = $m;
                if (SchemaGuard::hasColumn('chat_messages', 'delivery_status') && ! in_array((string) $existing->delivery_status, ['delivered', 'read'], true)) {
                    $existing->delivery_status = 'sent';
                }
                $existing->save();

                return 'processed';
            }
        }

        $isPlatformApiEcho = strtolower(trim((string) ($msgData['sentVia'] ?? ''))) === 'api';

        // 2. Soft dedupe against local platform-sent rows (within 60s):
        //    Check BOTH unstamped rows AND AI rows whose external_id was stamped with Zernio's internal ID
        //    while the echo arrives with platformMessageId — prevents AI replies from ever being
        //    misclassified as `sender = 'staff'` (which falsely pauses AI!).
        $recentOut = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('status', 'sent')
            ->where(function ($q) {
                $q->whereNull('external_id')->orWhere('sender', 'ai');
            })
            ->where('created_at', '>=', now()->subSeconds(60))
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($recentOut as $row) {
            $sameText = $text !== '' && trim((string) $row->body) === $text;
            $sameAtt = $text === '' && $attachment !== null && (string) $row->attachment_type === (string) ($attachment['type'] ?? '');
            if ($sameText || $sameAtt) {
                if ($primaryExtId !== '' && empty($row->external_id)) {
                    $row->external_id = $primaryExtId;
                }
                $m = (array) ($row->meta ?? []);
                $m['send_status'] = 'sent';
                if (! empty($msgData['platformMessageId'])) {
                    $m['platform_message_id'] = (string) $msgData['platformMessageId'];
                }
                unset($m['send_error']);
                $row->meta = $m;
                if (SchemaGuard::hasColumn('chat_messages', 'delivery_status') && ! in_array((string) $row->delivery_status, ['delivered', 'read'], true)) {
                    $row->delivery_status = 'sent';
                }
                $row->save();

                return 'processed';
            }
        }

        // 2b. If this echo came from our own API (`sentVia === 'api'`), ALSO check recent AI/staff sent rows
        // (even if already stamped with another external_id) by exact text/image match within 45s so an AI reply
        // echo is NEVER duplicated as `sender='staff'` (which falsely triggers 30-min human takeover silence!).
        if ($isPlatformApiEcho) {
            $recentApiOut = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'out')
                ->where('status', 'sent')
                ->where('created_at', '>=', now()->subSeconds(60))
                ->orderByDesc('id')
                ->limit(10)
                ->get();
            foreach ($recentApiOut as $row) {
                $sameText = $text !== '' && trim((string) $row->body) === $text;
                $sameAtt = $text === '' && $attachment !== null && (string) $row->attachment_type === (string) ($attachment['type'] ?? '');
                if ($sameText || $sameAtt) {
                    $m = (array) ($row->meta ?? []);
                    $m['send_status'] = 'sent';
                    $m['sent_via'] = 'api';
                    if (! empty($msgData['platformMessageId'])) {
                        $m['platform_message_id'] = (string) $msgData['platformMessageId'];
                    }
                    unset($m['send_error']);
                    $row->meta = $m;
                    $row->save();

                    return 'processed';
                }
            }
        }

        // 3. Persist the external outbound reply so it shows up in our seller Inbox!
        // CRITICAL: If Zernio reports `sentVia === 'api'`, it originated from our platform API (usually AI),
        // NEVER classify it as `sender='staff'` or it will falsely lock out AI via `recent_human_reply`!
        $meta = array_filter([
            'send_status' => 'sent',
            'delivery_status' => 'sent',
            'source' => $isPlatformApiEcho ? 'platform_api_echo' : 'external_echo',
            'platform_message_id' => ! empty($msgData['platformMessageId']) ? (string) $msgData['platformMessageId'] : null,
            'sent_via' => ! empty($msgData['sentVia']) ? (string) $msgData['sentVia'] : null,
        ], fn ($v) => $v !== null);

        $attrs = [
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => $isPlatformApiEcho ? 'ai' : 'staff',
            'body' => $text,
            'status' => 'sent',
            'external_id' => $primaryExtId !== '' ? $primaryExtId : null,
            'attachment_type' => $attachment['type'] ?? null,
            'attachment_path' => $attachment['path'] ?? null,
            'attachment_meta' => $attachment['meta'] ?? null,
            'meta' => $meta,
        ];
        if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            $attrs['delivery_status'] = 'sent';
        }

        $created = ChatMessage::create($attrs);

        $state = (array) ($conv->state_data ?? []);
        if ($zernioConvId !== '' && empty($state['zernio_conversation_id'])) {
            $state['zernio_conversation_id'] = $zernioConvId;
            $conv->state_data = $state;
        }
        $conv->last_message_at = now();
        if (SchemaGuard::hasColumn('conversations', 'last_outbound_at')) {
            $conv->last_outbound_at = now();
        }
        $conv->needs_human = false;
        $conv->unread_count = 0;
        $conv->save();

        // Seller outgoing voice echo: recover/cache audio asynchronously for inbox playback.
        // NEVER triggers customer AI reply or transcription!
        if (($attachment['type'] ?? null) === 'audio') {
            try {
                CacheVoiceMediaJob::dispatch((int) $created->id)->delay(now()->addSeconds(5));
            } catch (\Throwable) {
            }
        }

        return 'processed';
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $metadata
     * @return array{type: string, path: ?string, meta: array<string, mixed>}|null
     */
    private function extractWebhookAttachment(array $message, array $metadata = []): ?array
    {
        return app(AttachmentNormalizer::class)->extractFromZernio($message, $metadata);
    }

    private function handleMessage(array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn || $conn->status === 'disconnected') {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        $message = (array) ($payload['message'] ?? []);
        if (isset($message['direction']) && $message['direction'] !== 'incoming') {
            if ($message['direction'] === 'outgoing') {
                $candidates = array_values(array_filter(array_unique([
                    trim((string) ($message['id'] ?? '')),
                    trim((string) ($message['platformMessageId'] ?? '')),
                ])));

                return $this->syncExternalOutboundMessage($payload, $conn, $biz, $candidates);
            }

            return 'ignored';
        }
        $senderId = (string) ($message['sender']['id'] ?? '');
        $pageId = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if ($senderId === '' || ($pageId !== '' && $senderId === $pageId)) {
            return 'ignored';
        }

        $externalId = (string) ($message['id'] ?? $payload['id'] ?? '');
        if ($externalId !== '') {
            $lock = Cache::lock('zernio-msg-'.sha1($externalId), 60);
            if (! $lock->acquire()) {
                return 'ignored';
            }
            try {
                $this->handleMessageLocked($payload, $conn, $biz, $message, $senderId, $externalId);
            } finally {
                $lock->release();
            }

            return 'processed';
        }

        $this->handleMessageLocked($payload, $conn, $biz, $message, $senderId, $externalId);

        return 'processed';
    }

    private function handleMessageLocked(array $payload, ChannelConnection $conn, int $biz, array $message, string $senderId, string $externalId): void
    {
        if ($externalId !== '' && ChatMessage::where('business_id', $biz)->where('external_id', $externalId)->exists()) {
            return;
        }
        $channel = $this->channel($payload);
        $text = trim((string) ($message['text'] ?? $message['content'] ?? ''));
        $metadata = (array) ($payload['metadata'] ?? []);
        $ttMsgType = strtolower(trim((string) ($metadata['tiktokMessageType'] ?? '')));
        $attachment = $this->extractWebhookAttachment($message, $metadata);

        // CRITICAL FIX: Never silently drop TikTok voice/media messages (`tiktokMessageType: "other"` with empty attachments).
        // Persist them cleanly in chat_messages with `voice_status = audio_pending` so VoiceMediaService attempts authorized
        // re-fetch recovery before concluding unavailability, and Unified AI v2 replies appropriately!
        if ($text === '' && $attachment === null) {
            if ($channel === 'tiktok' || $ttMsgType !== '') {
                $isVoiceLikely = in_array($ttMsgType, ['audio', 'voice', 'other', ''], true);
                $attachment = [
                    'type' => $isVoiceLikely ? 'audio' : 'unsupported',
                    'path' => null,
                    'meta' => array_filter([
                        'voice' => $isVoiceLikely ? true : null,
                        'tiktok_message_type' => $ttMsgType !== '' ? $ttMsgType : 'other',
                        'voice_status' => $isVoiceLikely ? 'audio_pending' : null,
                        'transcript_status' => $isVoiceLikely ? 'pending' : null,
                        'platform_message_id' => (string) ($message['platformMessageId'] ?? ''),
                    ], fn ($v) => $v !== '' && $v !== null),
                ];
            } else {
                return;
            }
        } elseif ($attachment !== null && $attachment['type'] === 'audio') {
            $attachment['meta'] = array_merge((array) ($attachment['meta'] ?? []), array_filter([
                'voice' => true,
                'voice_status' => 'audio_pending',
                'transcript_status' => 'pending',
                'platform_message_id' => (string) ($message['platformMessageId'] ?? ''),
            ], fn ($v) => $v !== '' && $v !== null));
        }
        $profile = $this->extractCustomerProfile($payload, $message);
        $defaultName = $channel === 'tiktok' ? 'TikTok user' : 'Messenger user';
        $conv = Conversation::firstOrCreate(
            ['business_id' => $biz, 'channel' => $channel, 'external_id' => $senderId],
            ['customer_name' => $profile['name'] ?? $defaultName, 'channel_connection_id' => $conn->id],
        );

        $state = (array) ($conv->state_data ?? []);
        if ($channel === 'tiktok') {
            $ttUsername = trim((string) ($message['sender']['username'] ?? $payload['sender']['username'] ?? ''));
            if ($ttUsername !== '') {
                $state['tiktok_username'] = ltrim($ttUsername, '@');
            }
        }
        $hasRealName = trim((string) ($state['parsed_customer']['name'] ?? ($state['real_customer_name'] ?? ($state['rural_collected']['name'] ?? '')))) !== ''
            || ! empty(($state['details_fresh'] ?? [])['name']);
        if (! $hasRealName && $profile['name'] !== null && ($conv->customer_name === '' || strcasecmp((string) $conv->customer_name, 'Messenger user') === 0 || strcasecmp((string) $conv->customer_name, 'TikTok user') === 0 || $conv->customer_name !== $profile['name'])) {
            $conv->customer_name = $profile['name'];
        }
        if ($profile['avatar'] !== null) {
            $prevUrl = (string) ($state['customer_avatar'] ?? '');
            $state['customer_avatar'] = $profile['avatar'];
            if ($prevUrl !== $profile['avatar'] || empty($state['customer_avatar_local'])) {
                $localPath = $this->cacheAvatarLocally($biz, (int) $conv->id, $profile['avatar']);
                if ($localPath !== null) {
                    $state['customer_avatar_local'] = $localPath;
                }
            }
        }
        $conversationId = (string) ($message['conversationId'] ?? $payload['conversation']['id'] ?? '');
        if ($conversationId !== '') {
            $state['zernio_conversation_id'] = $conversationId;
        }
        $state['zernio_last_event_id'] = (string) ($payload['id'] ?? $externalId);
        $conv->channel_connection_id = $conn->id;
        $conv->last_message_at = now();
        if (SchemaGuard::hasColumn('conversations', 'last_inbound_at')) {
            $conv->last_inbound_at = now();
        }
        if (SchemaGuard::hasColumn('conversations', 'window_expires_at')) {
            $conv->window_expires_at = now()->addHours($channel === 'tiktok' ? 48 : 24);
        }
        $conv->state_data = $state;
        $conv->save();

        $metadata = (array) ($payload['metadata'] ?? []);
        $isStandby = ! empty($metadata['standby']);
        $referral = is_array($metadata['referral'] ?? null)
            ? $metadata['referral']
            : (is_array($metadata['ad'] ?? null) ? $metadata['ad'] : (is_array($payload['referral'] ?? null) ? $payload['referral'] : null));

        $opts = [
            'external_id' => $externalId !== '' ? $externalId : null,
            'attachment' => $attachment,
            'referral' => $referral,
            'meta' => $isStandby ? ['standby' => true] : [],
        ];
        // Unified AI v2 Commerce Pipeline: TikTok and all Zernio-bridged channels route
        // exclusively through storeIncoming -> RunAiPipelineJob (no legacy brain or media/voice jobs).
        $this->brain->storeIncoming($conv, $text, $opts);
    }

    private function handleReferral(array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn || $conn->status === 'disconnected') {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        if (! SchemaGuard::hasTable('context_sources')) {
            return 'ignored';
        }

        $senderId = (string) ($payload['sender']['id'] ?? '');
        $referral = (array) ($payload['referral'] ?? ($payload['metadata']['referral'] ?? []));
        if ($senderId === '' || $referral === []) {
            return 'ignored';
        }

        $profile = $this->extractCustomerProfile($payload, []);
        $conv = Conversation::firstOrCreate(
            ['business_id' => $biz, 'channel' => $this->channel($payload), 'external_id' => $senderId],
            ['customer_name' => $profile['name'] ?? 'Messenger user', 'channel_connection_id' => $conn->id],
        );
        if ($profile['name'] !== null && (strcasecmp((string) $conv->customer_name, 'Messenger user') === 0 || $conv->customer_name === '')) {
            $conv->customer_name = $profile['name'];
            $conv->save();
        }

        // Single authoritative Ad / Referral context capture via MessageNormalizer (no duplicate ContextSource logic!)
        app(\App\Services\Ai\Pipeline\MessageNormalizer::class)->captureReferralContext($biz, $conv, $referral);

        return 'processed';
    }

    private function handleComment(array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn || $conn->status === 'disconnected') {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        // Preserve commit d28927c "One Page, One DM Door" mirror rule:
        // direct Meta connection owns free public comment replies.
        $mappedPage = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if ($mappedPage !== '' && ChannelConnection::where('business_id', $biz)
            ->where('channel', 'facebook')->where('external_id', $mappedPage)
            ->where('status', '!=', 'disconnected')->exists()) {
            return 'ignored';
        }
        $c = (array) ($payload['comment'] ?? []);
        $pageId = (string) (($conn->meta ?? [])['page_id'] ?? '');
        if (! empty($c['author']['isOwnAccount'])
            || ($pageId !== '' && (string) ($c['author']['id'] ?? '') === $pageId)) {
            return 'ignored';
        }
        $commentId = (string) ($c['id'] ?? '');
        if ($commentId === '' || Comment::where('business_id', $biz)->where('external_id', $commentId)->exists()) {
            return 'ignored';
        }
        $channel = $this->channel($payload);
        $postRef = (string) ($c['platformPostId'] ?? $payload['post']['platformPostId'] ?? $c['postId'] ?? '');
        $platformPrefix = $channel === 'tiktok' ? 'TikTok post ' : 'Facebook post ';
        $defaultAuthor = $channel === 'tiktok' ? 'TikTok user' : 'Facebook user';
        $comment = Comment::create([
            'business_id' => $biz,
            'channel' => $channel,
            'channel_connection_id' => $conn->id,
            'post_label' => $platformPrefix.substr($postRef, -6),
            'post_ref' => $postRef,
            'external_id' => $commentId,
            'author_name' => (string) ($c['author']['name'] ?? $c['author']['username'] ?? $defaultAuthor),
            'author_ref' => (string) ($c['author']['id'] ?? ''),
            'body' => (string) ($c['text'] ?? ''),
            'status' => 'awaiting',
        ]);

        // TikTok comment auto-reply is strictly OFF by default (seller_settings.tiktok_comment_auto_reply).
        if ($channel === 'tiktok') {
            $allowTikTokAuto = SchemaGuard::hasTable('seller_settings')
                && SchemaGuard::hasColumn('seller_settings', 'tiktok_comment_auto_reply')
                && (bool) \App\Models\SellerSetting::where('business_id', $biz)->value('tiktok_comment_auto_reply');
            if (! $allowTikTokAuto) {
                return 'processed';
            }
        }

        $reply = $this->brain->handleComment($comment);
        if ($reply && $reply->status === 'sent') {
            [$ok, $error] = $this->zernio->replyToComment($comment, (string) $reply->body, $conn);
            if (! $ok) {
                $reply->status = 'draft';
                $reply->save();
                Log::warning('Zernio comment reply send failed', ['comment_id' => $comment->id, 'error' => $error]);
            }
        }

        return 'processed';
    }

    private function handleCommentUpdated(array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn) {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        $c = (array) ($payload['comment'] ?? []);
        $commentId = (string) ($c['id'] ?? '');
        if ($commentId === '') {
            return 'ignored';
        }

        $comment = Comment::where('business_id', $biz)->where('external_id', $commentId)->first();
        if (! $comment) {
            return 'ignored';
        }

        if (isset($c['text']) && is_string($c['text'])) {
            $comment->body = $c['text'];
        }
        if (array_key_exists('hidden', $c) || array_key_exists('isHidden', $c)) {
            $comment->hidden_by_ai = (bool) ($c['hidden'] ?? $c['isHidden']);
        }
        if (array_key_exists('pinned', $c) && SchemaGuard::hasColumn('comments', 'pinned')) {
            $comment->pinned = (bool) $c['pinned'];
        }
        $comment->save();

        return 'processed';
    }

    private function handleCommentDeleted(array $payload, WebhookEvent $webhookEvent): string
    {
        $conn = $this->resolveConnection($payload);
        if (! $conn) {
            return 'ignored';
        }
        $biz = (int) $conn->business_id;
        $webhookEvent->business_id = $biz;

        $c = (array) ($payload['comment'] ?? []);
        $commentId = (string) ($c['id'] ?? $payload['commentId'] ?? '');
        if ($commentId === '') {
            return 'ignored';
        }

        $comment = Comment::where('business_id', $biz)->where('external_id', $commentId)->first();
        if (! $comment) {
            return 'ignored';
        }

        $comment->status = 'deleted';
        if (SchemaGuard::hasColumn('comments', 'deleted_externally_at')) {
            $comment->deleted_externally_at = now();
        }
        $comment->save();

        return 'processed';
    }

    private function debounceSeconds(int $biz): int
    {
        $behavior = (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', []);
        if (! empty($behavior['debounce_disabled'])) {
            return 0;
        }
        $val = isset($behavior['debounce_seconds']) && is_numeric($behavior['debounce_seconds'])
            ? (int) $behavior['debounce_seconds']
            : 4;

        return $val > 0 ? $val : 4;
    }

    /**
     * Extract customer real Facebook name and profile picture from Zernio webhook payloads.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $message
     * @return array{name: ?string, avatar: ?string}
     */
    private function extractCustomerProfile(array $payload, array $message): array
    {
        $nameCandidates = [
            $message['sender']['name'] ?? null,
            $payload['conversation']['participantName'] ?? null,
            $payload['sender']['name'] ?? null,
            $payload['contact']['name'] ?? null,
        ];
        $name = null;
        foreach ($nameCandidates as $cand) {
            $s = trim((string) $cand);
            if ($s !== '' && strcasecmp($s, 'Messenger user') !== 0 && strcasecmp($s, 'Facebook user') !== 0) {
                $name = $s;
                break;
            }
        }

        $avatarCandidates = [
            $message['sender']['picture'] ?? null,
            $payload['conversation']['participantPicture'] ?? null,
            $message['sender']['avatar'] ?? null,
            $payload['sender']['picture'] ?? null,
            $payload['contact']['picture'] ?? null,
        ];
        $avatar = null;
        foreach ($avatarCandidates as $cand) {
            $u = trim((string) $cand);
            if ($u !== '' && (str_starts_with($u, 'https://') || str_starts_with($u, 'http://'))) {
                $avatar = $u;
                break;
            }
        }

        return ['name' => $name, 'avatar' => $avatar];
    }

    private function cacheAvatarLocally(int $biz, int $conversationId, string $url): ?string
    {
        try {
            $resp = \Illuminate\Support\Facades\Http::timeout(4)->get($url);
            if (! $resp->successful()) {
                return null;
            }
            $bytes = $resp->body();
            if ($bytes === '' || strlen($bytes) > 512 * 1024) {
                return null;
            }
            $ct = strtolower((string) $resp->header('Content-Type', ''));
            $ext = str_contains($ct, 'png') ? 'png' : (str_contains($ct, 'webp') ? 'webp' : 'jpg');
            $rel = "chat-avatars/{$biz}/conv-{$conversationId}.{$ext}";
            \Illuminate\Support\Facades\Storage::disk('public')->put($rel, $bytes);

            return '/storage/'.$rel;
        } catch (\Throwable) {
            return null;
        }
    }
}
