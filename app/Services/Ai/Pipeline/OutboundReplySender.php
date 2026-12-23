<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\MetaGraphService;
use App\Services\Zernio\WindowGuard;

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
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [
                'final_action' => $isHandoffReply ? 'handoff' : 'ignored',
                'sent' => false,
                'message_id' => null,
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

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => null,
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

            return [
                'final_action' => 'draft',
                'sent' => false,
                'message_id' => $draftMsg->id,
                'error' => null,
                'window_blocked' => false,
            ];
        }

        // 4. Live send (`auto` or `full_auto`).
        // Short-window identical-body dedupe guard: never send the exact same text twice within 30 seconds.
        $recentDup = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->where('status', 'sent')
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

        // Route direct WhatsApp Cloud API conversations through WhatsAppSender;
        // Messenger & Instagram continue through MetaGraphService / ZernioService untouched.
        $msg = $this->persistMessage($biz, $conversation, $trimmed, 'sent', array_merge($meta, [
            'ai_pipeline' => 'ai_first',
            'fallback_level' => $fallbackLevel,
            'quick_replies' => $quickReplies !== [] ? $quickReplies : null,
        ]));

        try {
            $waSender = app(\App\Services\WhatsApp\WhatsAppSender::class);
            if ((string) $conversation->channel === 'whatsapp' && $waSender->hasActiveAccount($biz)) {
                $dedupeKey = ! empty($meta['dedupe_key']) ? (string) $meta['dedupe_key'] : ('ai-msg-'.$msg->id);
                [$ok, $error] = $waSender->sendForConversation($conversation, $msg, $quickReplies, $dedupeKey);
            } elseif ((string) $conversation->channel === 'tiktok') {
                (new \App\Jobs\Ai\SendZernioMessageJob((int) $msg->id, false))
                    ->handle(app(\App\Services\Zernio\ZernioClient::class), app(\App\Services\Zernio\WindowGuard::class));
                $msg->refresh();
                $ok = $msg->delivery_status === 'sent';
                $error = $ok ? null : (string) (($msg->meta ?? [])['send_error'] ?? 'tiktok_send_failed');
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

    /** @param array<string, mixed> $meta */
    private function persistMessage(int $biz, Conversation $conv, string $body, string $status, array $meta): ChatMessage
    {
        $attrs = [
            'business_id' => $biz,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => $body,
            'status' => $status,
            'meta' => array_filter($meta, fn ($v) => $v !== null),
        ];
        if (SchemaGuard::hasColumn('chat_messages', 'delivery_status')) {
            $attrs['delivery_status'] = $status === 'sent' ? 'pending' : null;
        }

        return ChatMessage::create($attrs);
    }
}
