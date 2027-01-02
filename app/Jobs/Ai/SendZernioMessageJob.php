<?php

namespace App\Jobs\Ai;

use App\Models\AiFollowUp;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\SchemaGuard;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Unified retryable outbound Zernio send job for ALL Zernio-backed channels
 * (Facebook Messenger, TikTok Direct Messaging, and Instagram Messaging).
 *
 * Guarantees:
 * - Real Laravel queue dispatch (via SendZernioMessageJob::enqueueForMessage()).
 * - Strict tenant revalidation on every execution (message, conversation, connection).
 * - Duplicate suppression on queue replay (never double-sends an accepted message).
 * - Opt-out and active human-takeover protection while sitting in queue.
 * - WindowGuard enforcement (24h Messenger/Instagram, 48h + 8/10 cap TikTok).
 * - Centralized ZernioClient usage (Idempotency-Key, 429/5xx backoff, 402 billing_blocked).
 * - Distinct truthful status progression (queued -> provider_accepted/sent -> delivered/read | failed)
 *   and synchronization back to linked Phase 7 AiFollowUp records.
 */
class SendZernioMessageJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60];
    }

    public function __construct(
        public readonly int $chatMessageId,
        public readonly bool $isHumanReply = false,
    ) {}

    /**
     * Enqueue a ChatMessage through Laravel's real queue dispatcher (NEVER direct handle()).
     *
     * Under asynchronous queue drivers (database/redis) or Queue::fake(), the message remains
     * cleanly in `delivery_status = 'queued'` until a worker executes handle().
     * Under synchronous queue drivers (sync), Laravel runs the job immediately and the
     * refreshed ChatMessage state reflects the real outcome.
     *
     * @return array{queued: bool, ok: bool, error: ?string, retryable: bool, error_code: ?string}
     */
    public static function enqueueForMessage(ChatMessage $msg, bool $isHumanReply = false): array
    {
        $meta = (array) ($msg->meta ?? []);
        $meta['transport'] = 'zernio';
        $meta['send_status'] = 'queued';
        unset($meta['send_error']);
        $msg->meta = $meta;
        if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            $msg->delivery_status = 'queued';
        }
        $msg->save();

        self::dispatch((int) $msg->id, $isHumanReply);

        $msg->refresh();
        $freshMeta = (array) ($msg->meta ?? []);
        $deliveryStatus = strtolower((string) ($msg->delivery_status ?? ''));

        if ($deliveryStatus === 'queued' && (($freshMeta['send_status'] ?? '') === 'queued' || ($freshMeta['send_status'] ?? '') === 'retry_scheduled')) {
            return [
                'queued' => true,
                'ok' => true,
                'error' => null,
                'retryable' => false,
                'error_code' => null,
            ];
        }

        if (in_array($deliveryStatus, ['sent', 'delivered', 'read'], true)) {
            return [
                'queued' => false,
                'ok' => true,
                'error' => null,
                'retryable' => false,
                'error_code' => null,
            ];
        }

        return [
            'queued' => false,
            'ok' => false,
            'error' => (string) ($freshMeta['send_error'] ?? 'zernio_send_failed'),
            'retryable' => (bool) ($freshMeta['retryable'] ?? false),
            'error_code' => isset($freshMeta['error_code'])
                ? (string) $freshMeta['error_code']
                : (isset($freshMeta['reason_code']) ? (string) $freshMeta['reason_code'] : null),
        ];
    }

    public function handle(ZernioClient $client, WindowGuard $windowGuard): void
    {
        $msg = ChatMessage::find($this->chatMessageId);
        if (! $msg || $msg->direction !== 'out' || $msg->status !== 'sent') {
            return;
        }

        // Duplicate suppression on queue replay: if already accepted/delivered, never double-send.
        if (
            trim((string) ($msg->external_id ?? '')) !== ''
            && in_array(strtolower((string) ($msg->delivery_status ?? '')), ['sent', 'delivered', 'read'], true)
        ) {
            return;
        }

        // Final transport-level defense-in-depth guard: NEVER send raw AI tool-call JSON to Zernio
        if (! $this->isHumanReply && $msg->sender === 'ai' && ($leak = \App\Services\Ai\Pipeline\ToolLeakGuard::detect((string) $msg->body)) !== null) {
            Log::error('transport_tool_leak_blocked', [
                'transport' => 'SendZernioMessageJob',
                'business_id' => (int) $msg->business_id,
                'conversation_id' => (int) $msg->conversation_id,
                'message_id' => (int) $msg->id,
                'reason' => $leak,
            ]);
            $this->markFailed($msg, 'blocked_tool_leak:'.$leak, null, false, 'blocked_tool_leak', false);

            return;
        }

        $conv = Conversation::find($msg->conversation_id);
        if (! $conv || (int) $conv->business_id <= 0 || (int) $conv->business_id !== (int) $msg->business_id) {
            Log::warning('SendZernioMessageJob rejected cross-tenant mismatch', [
                'message_id' => (int) $msg->id,
                'message_business_id' => (int) $msg->business_id,
                'conversation_business_id' => $conv ? (int) $conv->business_id : null,
            ]);
            $this->markFailed($msg, 'tenant_mismatch', null, false, 'tenant_mismatch', false);

            return;
        }

        $channel = strtolower((string) $conv->channel);
        $isTikTok = $channel === 'tiktok';

        // Revalidate opt-out and active human takeover before sending queued AI messages.
        if (! $this->isHumanReply && $msg->sender === 'ai') {
            if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at') && $conv->ai_opted_out_at !== null) {
                $this->markFailed($msg, 'Customer has opted out of automated messages.', $conv, false, 'customer_opted_out', false);

                return;
            }
            $isHandoffReply = ! empty(($msg->meta ?? [])['is_handoff_reply']);
            if ((bool) $conv->ai_paused && ! $isHandoffReply) {
                $this->markFailed($msg, 'Automated messaging paused due to human takeover.', $conv, false, 'human_takeover_active', false);

                return;
            }
        }

        $conn = null;
        if ($conv->channel_connection_id) {
            $candidate = ChannelConnection::where('id', $conv->channel_connection_id)
                ->where('business_id', (int) $conv->business_id)
                ->where('channel', ZernioService::CHANNEL)
                ->first();
            if ($candidate && $candidate->isLive()) {
                $conn = $candidate;
            }
        }

        if (! $conn) {
            $this->markFailed($msg, 'No active channel connection for this conversation', $conv, false, 'connection_inactive', false);

            return;
        }

        // Verify billing-blocked pre-flight across ALL Zernio channels (Facebook, TikTok, Instagram).
        if ($client->isBillingBlocked()) {
            $this->markFailed($msg, 'Channel transport is paused due to billing block (HTTP 402).', $conv, $isTikTok, 'billing_blocked', false, 402);

            return;
        }

        // Step 4: TikTok kill switches (force_legacy_all, ai_panic, per-seller tiktok_enabled)
        if ($isTikTok && ! $this->isHumanReply) {
            $sellerAi = app(\App\Services\Ai\SellerAiSettingsService::class);
            if ($sellerAi->isForceLegacyAll()) {
                $this->markFailed($msg, 'blocked_by_force_legacy_all', $conv, true);

                return;
            }
            $settingsSvc = app(\App\Services\SettingsService::class);
            $globalAuto = (array) $settingsSvc->get('ai.autonomy', []);
            $shopAuto = (array) $settingsSvc->get('ai.'.(int) $conv->business_id.'.autonomy', []);
            if (! empty($globalAuto['panic']) || ! empty($shopAuto['panic'])) {
                $this->markFailed($msg, 'blocked_by_ai_panic', $conv, true);

                return;
            }
            if (\App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled')) {
                $ttOn = (bool) \App\Models\SellerSetting::where('business_id', (int) $conv->business_id)->value('tiktok_enabled');
                if (! $ttOn) {
                    $this->markFailed($msg, 'tiktok_disabled', $conv, true);

                    return;
                }
            }
        }

        // Simulation allowlist guard for real TikTok sends (never sends to non-allowlisted users on simulation)
        if ($isTikTok && app()->environment('simulation')) {
            $allowlist = (array) config('tiktok.simulation_allowlist', []);
            $cands = array_filter([
                strtolower(ltrim((string) $conv->external_id, '@')),
                strtolower(ltrim((string) $conv->customer_name, '@')),
                strtolower(ltrim((string) (($conv->state_data ?? [])['tiktok_username'] ?? ''), '@')),
            ]);
            $allowed = false;
            foreach ($cands as $cand) {
                if ($cand !== '' && in_array($cand, $allowlist, true)) {
                    $allowed = true;
                    break;
                }
            }
            if (! $allowed) {
                $this->markFailed($msg, 'blocked_by_simulation_allowlist', $conv, true);

                return;
            }
        }

        $decision = $windowGuard->check($conv, $this->isHumanReply);
        if (! $decision->allowed) {
            $errText = $windowGuard->blockMessage($decision);
            $this->markFailed($msg, $errText, $conv, $isTikTok, $decision->reason);

            return;
        }

        $state = (array) ($conv->state_data ?? []);
        $zernioConvId = (string) ($state['zernio_conversation_id'] ?? '');
        $eventId = (string) ($state['zernio_last_event_id'] ?? '');
        $idempotencyKey = ($eventId !== '' ? substr($eventId, 0, 180) : 'scalenow-ai').'-'.$msg->id;

        $attType = strtolower((string) ($msg->attachment_type ?? ''));
        $attMeta = (array) ($msg->attachment_meta ?? []);
        $attUrl = trim((string) ($attMeta['url'] ?? ''));
        if ($attUrl === '' && ! empty($msg->attachment_path)) {
            $attUrl = url('/storage/'.ltrim((string) $msg->attachment_path, '/'));
        }
        $attName = trim((string) ($attMeta['name'] ?? $attMeta['title'] ?? ''));

        if ($isTikTok) {
            if ($zernioConvId === '') {
                $this->markFailed($msg, 'No conversation id on this TikTok thread yet', $conv, true, 'missing_conversation_id');

                return;
            }
            $metaIn = (array) ($msg->meta ?? []);
            $imgUrl = ! empty($metaIn['tiktok_image_url'])
                ? (string) $metaIn['tiktok_image_url']
                : ($attType === 'image' && $attUrl !== '' ? $attUrl : null);
            $textBody = trim((string) $msg->body);

            if ($imgUrl !== null) {
                // TikTok forbids text+image in one request: send image(s) first, then caption text if present.
                $extraUrls = array_values(array_unique(array_filter(array_map('strval', (array) ($attMeta['all_urls'] ?? [])))));
                $imagesToSend = $extraUrls !== [] ? array_slice($extraUrls, 0, 3) : [$imgUrl];
                $res = $client->sendTikTokMessage($zernioConvId, (string) $conn->external_id, null, $imagesToSend[0], $idempotencyKey.'-img-0');
                if ($res['ok']) {
                    for ($i = 1; $i < count($imagesToSend); $i++) {
                        $client->sendTikTokMessage($zernioConvId, (string) $conn->external_id, null, $imagesToSend[$i], $idempotencyKey.'-img-'.$i);
                    }
                    if ($textBody !== '') {
                        $client->sendTikTokMessage($zernioConvId, (string) $conn->external_id, $textBody, null, $idempotencyKey.'-txt');
                    }
                }
            } elseif ($attType === 'document' && $attUrl !== '') {
                // TikTok DM API does not accept raw PDF/DOC uploads; deliver clean clickable document link.
                $label = $attName !== '' ? $attName : 'Document';
                $docLine = "📎 {$label}\n{$attUrl}";
                $combined = $textBody !== '' ? (str_contains($textBody, $attUrl) ? $textBody : "{$textBody}\n\n{$docLine}") : $docLine;
                $res = $client->sendTikTokMessage($zernioConvId, (string) $conn->external_id, $combined, null, $idempotencyKey);
            } else {
                $res = $client->sendTikTokMessage($zernioConvId, (string) $conn->external_id, $textBody, null, $idempotencyKey);
            }
        } else {
            $textBody = trim((string) $msg->body);
            $body = [
                'accountId' => (string) $conn->external_id,
            ];
            if ($textBody !== '') {
                $body['message'] = $textBody;
            }
            if ($attUrl !== '' && in_array($attType, ['image', 'document', 'file'], true)) {
                $body['attachmentUrl'] = $attUrl;
                $body['attachmentType'] = $attType === 'image' ? 'image' : 'file';
            }
            if ($zernioConvId !== '') {
                $body['conversationId'] = $zernioConvId;
            } elseif ((string) $conv->external_id !== '') {
                $body['platformConversationId'] = (string) $conv->external_id;
            } else {
                $this->markFailed($msg, 'No conversation id on this thread yet');

                return;
            }

            if ($decision->messageTag !== null) {
                $body['messageTag'] = $decision->messageTag;
            }

            $res = $client->sendMessage($body, $idempotencyKey);
            // Graceful fallback if Zernio/platform rejects raw file attachment: send clickable document link.
            if (! $res['ok'] && ! $res['retryable'] && $attUrl !== '' && in_array($attType, ['document', 'file'], true)) {
                unset($body['attachmentUrl'], $body['attachmentType']);
                $label = $attName !== '' ? $attName : 'Document';
                $docLine = "📎 {$label}\n{$attUrl}";
                $body['message'] = $textBody !== '' ? (str_contains($textBody, $attUrl) ? $textBody : "{$textBody}\n\n{$docLine}") : $docLine;
                $res = $client->sendMessage($body, $idempotencyKey.'-link');
            }
        }

        if ($res['ok']) {
            $meta = (array) ($msg->meta ?? []);
            $meta['send_status'] = 'delivered_to_zernio';
            $meta['transport'] = 'zernio';
            $meta['provider_accepted'] = true;
            $meta['provider_accepted_at'] = now()->toIso8601String();
            unset($meta['send_error'], $meta['error_code'], $meta['retryable'], $meta['http_status'], $meta['retry_scheduled'], $meta['retry_attempt'], $meta['next_retry_delay_s']);
            $msg->meta = $meta;
            $msg->delivery_status = 'sent';
            $sentId = (string) (
                $res['data']['messageId']
                ?? $res['data']['id']
                ?? $res['data']['message']['id']
                ?? $res['data']['data']['messageId']
                ?? $res['data']['data']['id']
                ?? $res['data']['platformMessageId']
                ?? ''
            );
            if ($sentId !== '') {
                $msg->external_id = $sentId;
            }
            $msg->save();

            $this->syncLinkedFollowUpSuccess($msg, $sentId);

            if ($isTikTok && SchemaGuard::hasTable('tiktok_send_log')) {
                \App\Models\TikTokSendLog::create([
                    'business_id' => (int) $conv->business_id,
                    'conversation_id' => (int) $conv->id,
                    'chat_message_id' => (int) $msg->id,
                    'direction' => 'out',
                    'sent_at' => now(),
                    'anchor_inbound_at' => $conv->last_inbound_at,
                    'source' => $this->isHumanReply ? 'human' : 'ai',
                    'zernio_message_id' => $sentId !== '' ? $sentId : null,
                    'outcome' => 'sent',
                ]);
            }

            return;
        }

        $errorCode = (string) ($res['error_code'] ?? ('http_'.((int) ($res['status'] ?? 0))));
        $httpStatus = isset($res['status']) ? (int) $res['status'] : null;

        // Terminal failure (e.g. 401/403/402 billing_blocked/400/404): record cleanly and NEVER retry storm.
        if (! $res['retryable']) {
            if ($isTikTok) {
                $mapped = \App\Services\Zernio\TikTokErrorMapper::map(
                    $errorCode,
                    (int) ($res['status'] ?? 0),
                    (string) ($res['error'] ?? '')
                );
                $this->markFailed($msg, $mapped['seller_message_bn'], $conv, true, $mapped['reason_code'], false, $httpStatus);
            } else {
                $this->markFailed($msg, (string) ($res['error'] ?? 'Message send rejected'), $conv, false, $errorCode, false, $httpStatus);
            }

            return;
        }

        // Transient 429/5xx/timeout: release back onto REAL async queue with exponential backoff.
        // Never treat a SyncJob/null-job release() no-op as a real retry!
        $hasRealAsyncQueueJob = $this->job !== null && ! ($this->job instanceof SyncJob);
        if ($hasRealAsyncQueueJob && $this->attempts() < $this->tries) {
            $delay = $this->backoff()[min(max(0, $this->attempts() - 1), count($this->backoff()) - 1)];
            $meta = (array) ($msg->meta ?? []);
            $meta['send_status'] = 'retry_scheduled';
            $meta['retry_scheduled'] = true;
            $meta['retry_attempt'] = $this->attempts();
            $meta['next_retry_delay_s'] = $delay;
            $meta['error_code'] = $errorCode;
            $meta['retryable'] = true;
            $meta['http_status'] = $httpStatus;
            $meta['send_error'] = substr((string) ($res['error'] ?? 'Transient provider error'), 0, 240);
            $msg->meta = $meta;
            $msg->delivery_status = 'queued';
            $msg->save();

            $this->release($delay);

            return;
        }

        $this->markFailed(
            $msg,
            (string) ($res['error'] ?? 'Message send failed after retries'),
            $conv,
            $isTikTok,
            $errorCode !== '' ? $errorCode : 'retries_exhausted',
            true,
            $httpStatus
        );
    }

    private function syncLinkedFollowUpSuccess(ChatMessage $msg, string $sentId): void
    {
        $fuId = (int) (($msg->meta ?? [])['ai_follow_up_id'] ?? 0);
        if ($fuId <= 0 || ! SchemaGuard::hasTable('ai_follow_ups')) {
            return;
        }
        $fu = AiFollowUp::forBusiness((int) $msg->business_id)->find($fuId);
        if (! $fu) {
            return;
        }
        $fu->chat_message_id = (int) $msg->id;
        $fu->status = AiFollowUp::STATUS_SENT;
        $fu->sent_at = $fu->sent_at ?? now();
        if ($sentId !== '') {
            $fu->provider_message_id = $sentId;
        }
        if (! in_array($fu->delivery_status, [AiFollowUp::DELIVERY_DELIVERED, AiFollowUp::DELIVERY_READ], true)) {
            $fu->delivery_status = $sentId !== '' ? AiFollowUp::DELIVERY_PROVIDER_ACCEPTED : AiFollowUp::DELIVERY_SENT;
        }
        $fu->last_error = null;
        $fu->next_retry_at = null;
        $fu->save();
    }

    private function syncLinkedFollowUpFailure(ChatMessage $msg, string $error, ?string $reasonCode): void
    {
        $fuId = (int) (($msg->meta ?? [])['ai_follow_up_id'] ?? 0);
        if ($fuId <= 0 || ! SchemaGuard::hasTable('ai_follow_ups')) {
            return;
        }
        $fu = AiFollowUp::forBusiness((int) $msg->business_id)->find($fuId);
        if (! $fu || in_array($fu->status, [AiFollowUp::STATUS_DELIVERED, AiFollowUp::STATUS_CANCELLED], true)) {
            return;
        }
        $blockedReasons = ['billing_blocked', 'connection_inactive', 'customer_opted_out', 'human_takeover_active', 'window_24h_expired', 'window_expired', 'send_cap_reached', 'tiktok_disabled'];
        $fu->status = in_array((string) $reasonCode, $blockedReasons, true)
            ? AiFollowUp::STATUS_BLOCKED
            : AiFollowUp::STATUS_FAILED;
        $fu->delivery_status = AiFollowUp::DELIVERY_FAILED;
        $fu->last_error = substr($error, 0, 240);
        $fu->save();
    }

    private function markFailed(
        ChatMessage $msg,
        string $error,
        ?Conversation $conv = null,
        bool $createTikTokHandoff = false,
        ?string $reasonCode = null,
        bool $retryable = false,
        ?int $httpStatus = null,
    ): void {
        $cleanErr = trim((string) preg_replace('/zernio/i', 'Channel', $error));
        $meta = (array) ($msg->meta ?? []);
        $meta['send_status'] = 'failed';
        $meta['send_error'] = substr($cleanErr, 0, 240);
        $meta['retryable'] = $retryable;
        if ($reasonCode !== null) {
            $meta['reason_code'] = $reasonCode;
            $meta['error_code'] = $reasonCode;
        }
        if ($httpStatus !== null) {
            $meta['http_status'] = $httpStatus;
        }
        $msg->meta = $meta;
        $msg->delivery_status = 'failed';
        $msg->save();

        $this->syncLinkedFollowUpFailure($msg, $cleanErr, $reasonCode);

        if ($createTikTokHandoff && $conv !== null) {
            if (SchemaGuard::hasTable('tiktok_send_log')) {
                \App\Models\TikTokSendLog::create([
                    'business_id' => (int) $conv->business_id,
                    'conversation_id' => (int) $conv->id,
                    'chat_message_id' => (int) $msg->id,
                    'direction' => 'out',
                    'sent_at' => now(),
                    'anchor_inbound_at' => $conv->last_inbound_at,
                    'source' => $this->isHumanReply ? 'human' : 'ai',
                    'outcome' => 'blocked',
                    'error_code' => $reasonCode ?? 'send_failed',
                ]);
            }
            if (SchemaGuard::hasTable('handoffs')) {
                app(\App\Services\Ai\Pipeline\HandoffService::class)->openOrTouch(
                    $conv,
                    $reasonCode ?? 'tiktok_send_blocked',
                    'normal',
                    null,
                );
            }
        }

        Log::warning('SendZernioMessageJob failed', [
            'message_id' => $msg->id,
            'business_id' => $msg->business_id,
            'reason_code' => $reasonCode,
            'retryable' => $retryable,
            'http_status' => $httpStatus,
        ]);
    }
}
