<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiActivity;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\InboxQueryService;
use App\Services\MetaGraphService;
use App\Services\Zernio\WindowGuard;
use Illuminate\Support\Facades\Log;

/**
 * Phase 4 Part B7 — Unified outbound sender for the AI-first pipeline.
 *
 * Enforces:
 *   - WindowGuard (strict 24h; HUMAN_AGENT remains disabled behind config flag)
 *   - Seller ai_mode (`draft` saves as draft; `auto` / `full_auto` sends live)
 *   - Outside business hours (`outside_hours_action`: `draft` vs `holding_reply`)
 *   - Existing MetaGraphService / ZernioService transport (Idempotency-Key + echo-loop)
 *   - Provider failure handling (429/5xx/402 -> demotes to draft + opens handoff alert)
 */
class OutboundReplySender
{
    public function __construct(
        private readonly WindowGuard $windowGuard,
        private readonly MetaGraphService $graph,
        private readonly HandoffService $handoffs,
    ) {}

    /**
     * Deliver or draft a finalized reply for an `ai_first` conversation.
     *
     * @param  list<array{title: string, payload: string}>  $quickReplies
     * @param  array<string, mixed>  $meta
     * @return array{
     *     final_action: string,
     *     sent: bool,
     *     message_id: ?int,
     *     error: ?string,
     *     window_blocked: bool
     * }
     */
    public function deliver(
        Conversation $conversation,
        string $text,
        string $aiMode,
        bool $withinBusinessHours,
        string $outsideHoursAction,
        bool $isHandoffReply = false,
        int $fallbackLevel = 1,
        array $quickReplies = [],
        array $meta = [],
    ): array {
        $biz = (int) $conversation->business_id;
        if ($biz <= 0) {
            return [
                'final_action' => 'ignored',
                'sent' => false,
                'message_id' => null,
                'error' => 'invalid_business_id',
                'window_blocked' => false,
            ];
        }
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [
                'final_action' => $isHandoffReply ? 'handoff' : 'ignored',
                'sent' => false,
                'message_id' => null,
                'error' => 'blank_reply_blocked',
                'window_blocked' => false,
            ];
        }

        // Last-line zero-price safety guard: Full Auto or Brain Rule can NEVER bypass this!
        if (app(ReplyValidator::class)->containsZeroPrice($trimmed)) {
            $this->handoffs->openOrTouch($conversation, 'zero_price_blocked', 'high', null, 'Blocked outbound zero-price reply by Final Safety Validator.');

            return [
                'final_action' => 'ignored',
                'sent' => false,
                'message_id' => null,
                'error' => 'zero_price_reply_blocked',
                'window_blocked' => false,
            ];
        }

        // Last-line defense-in-depth guard (ALL channels: Messenger, TikTok, WhatsApp, Instagram):
        // NEVER send raw tool-call JSON, internal tool names, or JSON schema keys to any customer.
        // Block the raw text, log clearly (zero PII), open human handoff, and send a safe Bangla fallback instead.
        if (($toolLeak = ToolLeakGuard::detect($trimmed)) !== null) {
            Log::error('outbound_tool_leak_blocked', [
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'channel' => (string) ($conversation->channel ?: 'facebook'),
                'reason' => $toolLeak,
            ]);
            AiLog::error('outbound_tool_leak_blocked', [
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'channel' => (string) ($conversation->channel ?: 'facebook'),
                'reason' => $toolLeak,
            ]);
            $this->handoffs->openOrTouch(
                $conversation,
                'tool_leak_blocked',
                'high',
                null,
                "মানুষের সাহায্য দরকার — Blocked outbound raw tool/JSON leak ({$toolLeak})."
            );
            $safeRec = ToolLeakGuard::safeFallbackReply($conversation);
            $trimmed = $safeRec['text'];
            $isHandoffReply = true;
            $fallbackLevel = 4;
            $quickReplies = [];
            $meta['tool_leak_blocked'] = $toolLeak;
        }

        // 0. Fresh DB guard right before send/draft (protects against queued jobs
        // running after staff clicked "Take over chat", blocked the customer, or
        // switched AI mode to Off / Draft).
        $freshConv = Conversation::where('business_id', $biz)->find($conversation->id);
        if ($freshConv) {
            if ($freshConv->ai_paused) {
                return [
                    'final_action' => 'ignored',
                    'sent' => false,
                    'message_id' => null,
                    'error' => 'ai_paused_by_staff',
                    'window_blocked' => false,
                ];
            }
            if (! empty($freshConv->customer_phone)) {
                $normPhone = \App\Services\PhoneNormalizer::normalize((string) $freshConv->customer_phone);
                if ($normPhone !== '' && \App\Models\Customer::where('business_id', $biz)->where('phone', $normPhone)->where('is_blacklisted', true)->exists()) {
                    return [
                        'final_action' => 'ignored',
                        'sent' => false,
                        'message_id' => null,
                        'error' => 'customer_blocked',
                        'window_blocked' => false,
                    ];
                }
            }
            if (SchemaGuard::hasColumn('conversations', 'ai_mode_override') && ! empty($freshConv->ai_mode_override)) {
                $aiMode = (string) $freshConv->ai_mode_override;
            }
        }

        // Strict `off` mode: AI does nothing (no send, no draft).
        if ($aiMode === 'off') {
            return [
                'final_action' => 'ignored',
                'sent' => false,
                'message_id' => null,
                'error' => 'ai_mode_off',
                'window_blocked' => false,
            ];
        }

        // Enforced Brain Rule with action='draft' MUST stay draft even if conversation override is auto/full_auto.
        if (! empty($meta['force_draft'])) {
            $aiMode = 'draft';
        }

        // Strict `auto` (safe replies only) vs `full_auto` (includes price bargaining):
        // Under `auto`, bargaining replies are drafted for human review rather than auto-sent.
        $isBargaining = ! empty($meta['used_negotiation_offer']) || ! empty($meta['has_bargain_intent']);
        if ($aiMode === 'auto' && $isBargaining && ! $isHandoffReply) {
            $draftMsg = $this->persistMessage($biz, $conversation, $trimmed, 'draft', array_merge($meta, [
                'ai_mode' => 'auto',
                'draft_reason' => 'bargain_requires_human_in_auto_mode',
                'fallback_level' => $fallbackLevel,
                'quick_replies' => $quickReplies !== [] ? $quickReplies : null,
            ]));
            $this->handoffs->openOrTouch($conversation, 'bargain_review', 'normal', null, 'Auto (safe replies) mode routed price bargaining to human.');
            $this->logActivity($biz, $conversation, 'draft_created', $trimmed, array_merge($meta, [
                'message_id' => $draftMsg->id,
                'ai_mode' => 'auto',
                'draft_reason' => 'bargain_requires_human_in_auto_mode',
            ]));

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => null,
                'window_blocked' => false,
            ];
        }

        // 1. Strict 24-hour Meta messaging window check (HUMAN_AGENT stays disabled).
        $window = $this->windowGuard->check($conversation, false);
        if (! $window->allowed) {
            $draftMsg = $this->persistMessage($biz, $conversation, $trimmed, 'draft', array_merge($meta, [
                'window_blocked' => true,
                'window_reason' => $window->reason,
                'fallback_level' => $fallbackLevel,
            ]));
            $this->handoffs->openOrTouch($conversation, 'window_closed_24h', 'normal', null, '24h messaging window closed before AI reply could send.');
            $this->logActivity($biz, $conversation, 'draft_created', $trimmed, array_merge($meta, [
                'message_id' => $draftMsg->id,
                'draft_reason' => 'window_closed_24h',
            ]));

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => $window->reason,
                'window_blocked' => true,
            ];
        }

        // 2. Outside business hours check (unless it is already an outside-hours holding reply).
        if (! $withinBusinessHours && ! $isHandoffReply && $outsideHoursAction === 'draft') {
            $draftMsg = $this->persistMessage($biz, $conversation, $trimmed, 'draft', array_merge($meta, [
                'outside_hours' => true,
                'fallback_level' => $fallbackLevel,
            ]));
            $this->logActivity($biz, $conversation, 'draft_created', $trimmed, array_merge($meta, [
                'message_id' => $draftMsg->id,
                'draft_reason' => 'outside_business_hours',
            ]));

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => null,
                'window_blocked' => false,
            ];
        }

        // Short-window identical-body dedupe guard (covers BOTH sent and draft so queue retries never double-reply!).
        $recentDup = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->whereIn('status', ['sent', 'draft'])
            ->where('created_at', '>=', now()->subSeconds(30))
            ->latest('id')
            ->first(['id', 'body']);
        if ($recentDup && trim((string) $recentDup->body) === $trimmed) {
            return [
                'final_action' => 'ignored',
                'sent' => false,
                'message_id' => (int) $recentDup->id,
                'error' => 'duplicate_reply_suppressed',
                'window_blocked' => false,
            ];
        }

        // 3. Seller `draft` mode: save as draft for seller approval, never auto-send.
        if ($aiMode === 'draft') {
            $draftMsg = $this->persistMessage($biz, $conversation, $trimmed, 'draft', array_merge($meta, [
                'ai_mode' => 'draft',
                'fallback_level' => $fallbackLevel,
                'quick_replies' => $quickReplies !== [] ? $quickReplies : null,
            ]));
            $this->logActivity($biz, $conversation, 'draft_created', $trimmed, array_merge($meta, [
                'message_id' => $draftMsg->id,
                'ai_mode' => 'draft',
                'draft_reason' => 'draft_only_mode',
            ]));

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => null,
                'window_blocked' => false,
            ];
        }

        // 4. Live send (`auto` or `full_auto`).
        // Route direct WhatsApp Cloud API conversations through WhatsAppSender;
        // route ALL Zernio-backed channels (TikTok, Zernio Messenger, Zernio Instagram)
        // through real queued SendZernioMessageJob::enqueueForMessage() -> ZernioClient;
        // route Meta Direct Messenger/Instagram through MetaGraphService.
        $msg = $this->persistMessage($biz, $conversation, $trimmed, 'sent', array_merge($meta, [
            'ai_pipeline' => 'ai_first',
            'fallback_level' => $fallbackLevel,
            'is_handoff_reply' => $isHandoffReply ? true : null,
            'quick_replies' => $quickReplies !== [] ? $quickReplies : null,
        ]));

        $queuedAsync = false;
        try {
            $waSender = app(\App\Services\WhatsApp\WhatsAppSender::class);
            $zernioSvc = app(\App\Services\ZernioService::class);
            $channel = strtolower((string) $conversation->channel);

            $zConn = $zernioSvc->connectionForConversation($conversation);
            if ($channel === 'whatsapp' && $waSender->hasActiveAccount($biz)) {
                $dedupeKey = ! empty($meta['dedupe_key']) ? (string) $meta['dedupe_key'] : ('ai-msg-'.$msg->id);
                [$ok, $error] = $waSender->sendForConversation($conversation, $msg, $quickReplies, $dedupeKey);
            } elseif ($zConn !== null) {
                $queuedRes = \App\Jobs\Ai\SendZernioMessageJob::enqueueForMessage($msg, false);
                $queuedAsync = (bool) $queuedRes['queued'];
                $ok = (bool) $queuedRes['ok'];
                $error = $queuedRes['error'];
            } elseif ($channel === 'tiktok') {
                // Pre-flight guard: never enqueue a doomed TikTok job when no live Zernio connection exists.
                $ok = false;
                $error = 'No active channel connection for this conversation';
            } elseif ($quickReplies !== [] && method_exists($this->graph, 'dispatchQuickReplies')) {
                [$ok, $error] = $this->graph->dispatchQuickReplies($msg, $quickReplies);
            } else {
                [$ok, $error] = $this->graph->dispatch($msg);
            }
        } catch (\Throwable $e) {
            $ok = false;
            $error = get_class($e);
            AiLog::warning('outbound_send_exception', [
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'error_class' => get_class($e),
            ]);
        }

        if ($queuedAsync) {
            $conversation->last_message_at = now();
            $conversation->save();

            $this->logActivity(
                $biz,
                $conversation,
                'queued',
                $trimmed,
                array_merge($meta, [
                    'message_id' => $msg->id,
                    'ai_mode' => $aiMode,
                    'fallback_level' => $fallbackLevel,
                ]),
            );

            return [
                'final_action' => 'queued',
                'sent' => false,
                'queued' => true,
                'message_id' => $msg->id,
                'error' => null,
                'window_blocked' => false,
            ];
        }

        if (! $ok) {
            $m = (array) ($msg->meta ?? []);
            $m['send_failed_demoted'] = true;
            $m['send_error'] = substr((string) $error, 0, 240);
            $msg->status = 'draft';
            $msg->meta = $m;
            $msg->save();

            $this->handoffs->openOrTouch(
                $conversation,
                'provider_send_failed',
                'high',
                null,
                'Outbound delivery failed ('.substr((string) $error, 0, 120).'); reply saved as draft.'
            );
            $this->logActivity($biz, $conversation, 'draft_created', $trimmed, array_merge($meta, [
                'message_id' => $msg->id,
                'draft_reason' => 'provider_send_failed',
            ]));

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $msg->id,
                'error' => (string) $error,
                'window_blocked' => false,
            ];
        }

        $conversation->last_message_at = now();
        $conversation->save();

        // Phase 1 (3.5): once a real AI reply succeeds, clear any stale voice_transcription_failed handoff.
        if (! $isHandoffReply && $fallbackLevel < 4) {
            $this->handoffs->autoResolveStaleVoiceHandoffs($conversation, 'Auto-resolved: subsequent AI reply succeeded');
        }

        $this->logActivity(
            $biz,
            $conversation,
            $isHandoffReply ? 'handed_human' : 'auto_sent',
            $trimmed,
            array_merge($meta, [
                'message_id' => $msg->id,
                'ai_mode' => $aiMode,
                'fallback_level' => $fallbackLevel,
            ]),
        );

        $finalAction = $isHandoffReply
            ? 'handoff'
            : ($fallbackLevel >= 2 ? 'fallback' : 'sent');

        return [
            'final_action' => $finalAction,
            'sent' => true,
            'message_id' => $msg->id,
            'error' => null,
            'window_blocked' => false,
        ];
    }

    /** Record every AI-first send, draft, or handoff into ai_activity so AI Activity log matches stats 1:1. */
    private function logActivity(int $biz, Conversation $conv, string $action, string $replyText, array $meta = []): void
    {
        if (! SchemaGuard::hasTable('ai_activity')) {
            return;
        }
        try {
            $chNorm = InboxQueryService::normalizeChannel($conv->channel);
            $chLabel = match ($chNorm) {
                'whatsapp' => 'WhatsApp',
                'instagram' => 'Instagram',
                'tiktok' => 'TikTok',
                default => 'Messenger',
            };
            $cust = InboxQueryService::cleanUtf8($conv->customer_name ?: 'Customer');
            $snip = InboxQueryService::safeSnippet($replyText, 80);

            AiActivity::create([
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'action' => $action,
                'detail' => "{$cust} ({$chLabel}) — {$snip}",
                'source' => 'ai_first',
                'latency_ms' => isset($meta['latency_ms']) ? (int) $meta['latency_ms'] : null,
                'tokens' => isset($meta['total_tokens']) ? (int) $meta['total_tokens'] : null,
                'meta' => json_encode(array_filter([
                    'channel' => $chNorm,
                    'message_id' => $meta['message_id'] ?? null,
                    'model' => $meta['talker_model'] ?? ($meta['model'] ?? null),
                    'cost_bdt' => $meta['cost_bdt'] ?? null,
                    'ai_mode' => $meta['ai_mode'] ?? null,
                    'draft_reason' => $meta['draft_reason'] ?? null,
                    'fallback_level' => $meta['fallback_level'] ?? null,
                ], fn ($v) => $v !== null)),
            ]);
        } catch (\Throwable) {
            // Never break outbound delivery if activity logging hits a transient error.
        }
    }

    /** @param array<string, mixed> $meta */
    private function persistMessage(int $biz, Conversation $conv, string $body, string $status, array $meta): ChatMessage
    {
        $prodImg = is_array($meta['product_image_attachment'] ?? null) ? $meta['product_image_attachment'] : null;
        unset($meta['product_image_attachment']);

        $attrs = [
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => $body,
            'status' => $status,
            'meta' => array_filter($meta, fn ($v) => $v !== null),
        ];
        if ($prodImg !== null) {
            $attrs['attachment_type'] = (string) ($prodImg['type'] ?? 'image');
            $attrs['attachment_path'] = $prodImg['path'] ?? null;
            $attrs['attachment_meta'] = (array) ($prodImg['meta'] ?? []);
        }
        if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            $attrs['delivery_status'] = $status === 'sent' ? 'pending' : null;
        }
        if (! empty($meta['ai_rule_id']) && SchemaGuard::hasColumn('chat_messages', 'ai_rule_id')) {
            $attrs['ai_rule_id'] = (int) $meta['ai_rule_id'];
        }

        return ChatMessage::create($attrs);
    }
}
