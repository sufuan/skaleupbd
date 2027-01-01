<?php

namespace App\Jobs\Ai;

use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Retryable outbound Messenger send job for the NEW AI-first pipeline only.
 * Legacy ZernioService::dispatch() remains untouched for legacy shops.
 *
 * Enforces WindowGuard (strict 24h), attaches Idempotency-Key, retries transient
 * 429/5xx with exponential backoff, and halts cleanly on 402 billing_blocked.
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

    public function handle(ZernioClient $client, WindowGuard $windowGuard): void
    {
        $msg = ChatMessage::find($this->chatMessageId);
        if (! $msg || $msg->direction !== 'out' || $msg->status !== 'sent') {
            return;
        }

        // Final transport-level defense-in-depth guard: NEVER send raw AI tool-call JSON to TikTok/Zernio
        if (! $this->isHumanReply && $msg->sender === 'ai' && ($leak = \App\Services\Ai\Pipeline\ToolLeakGuard::detect((string) $msg->body)) !== null) {
            Log::error('transport_tool_leak_blocked', [
                'transport' => 'SendZernioMessageJob',
                'business_id' => (int) $msg->business_id,
                'conversation_id' => (int) $msg->conversation_id,
                'message_id' => (int) $msg->id,
                'reason' => $leak,
            ]);
            $this->markFailed($msg, 'blocked_tool_leak:'.$leak);

            return;
        }

        $conv = Conversation::find($msg->conversation_id);
        if (! $conv || (int) $conv->business_id !== (int) $msg->business_id) {
            return;
        }

        $conn = $conv->channel_connection_id
            ? ChannelConnection::where('id', $conv->channel_connection_id)
                ->where('business_id', (int) $conv->business_id)
                ->where('channel', ZernioService::CHANNEL)
                ->where('status', '!=', 'disconnected')
                ->first()
            : null;

        if (! $conn) {
            $this->markFailed($msg, 'No active channel connection for this conversation');

            return;
        }

        $isTikTok = strtolower((string) $conv->channel) === 'tiktok';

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
            $meta['send_status'] = 'sent';
            unset($meta['send_error']);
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

            if ($isTikTok && \App\Services\Ai\SchemaGuard::hasTable('tiktok_send_log')) {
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

        // Terminal failure (e.g. 402 billing_blocked or 4xx): record cleanly and do not retry.
        if (! $res['retryable']) {
            if ($isTikTok) {
                $mapped = \App\Services\Zernio\TikTokErrorMapper::map(
                    (string) ($res['error_code'] ?? ''),
                    (int) ($res['status'] ?? 0),
                    (string) ($res['error'] ?? '')
                );
                $this->markFailed($msg, $mapped['seller_message_bn'], $conv, true, $mapped['reason_code']);
            } else {
                $this->markFailed($msg, (string) ($res['error'] ?? 'Message send rejected'));
            }

            return;
        }

        // Transient 429/5xx after client retries: release back onto queue with job backoff.
        if ($this->attempts() < $this->tries) {
            $delay = $this->backoff()[min($this->attempts() - 1, count($this->backoff()) - 1)];
            $this->release($delay);

            return;
        }

        $this->markFailed($msg, (string) ($res['error'] ?? 'Message send failed after retries'), $conv, $isTikTok, (string) ($res['error_code'] ?? 'retries_exhausted'));
    }

    private function markFailed(
        ChatMessage $msg,
        string $error,
        ?Conversation $conv = null,
        bool $createTikTokHandoff = false,
        ?string $reasonCode = null,
    ): void {
        $cleanErr = trim((string) preg_replace('/zernio/i', 'Channel', $error));
        $meta = (array) ($msg->meta ?? []);
        $meta['send_status'] = 'failed';
        $meta['send_error'] = substr($cleanErr, 0, 240);
        if ($reasonCode !== null) {
            $meta['reason_code'] = $reasonCode;
        }
        $msg->meta = $meta;
        $msg->delivery_status = 'failed';
        $msg->save();

        if ($createTikTokHandoff && $conv !== null) {
            if (\App\Services\Ai\SchemaGuard::hasTable('tiktok_send_log')) {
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
            if (\App\Services\Ai\SchemaGuard::hasTable('handoffs')) {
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
        ]);
    }
}
