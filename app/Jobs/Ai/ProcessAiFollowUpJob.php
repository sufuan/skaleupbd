<?php

namespace App\Jobs\Ai;

use App\Models\AiFollowUp;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\AiLog;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\FollowUp\FollowUpEligibilityEngine;
use App\Services\Ai\FollowUp\FollowUpMessageGenerator;
use App\Services\Ai\FollowUp\FollowUpSettingsService;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\SellerAiSettingsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 7 — Real asynchronous queued job to execute ONE persistent AiFollowUp.
 *
 * Guarantees:
 *   - Atomic status claim (pending|failed -> processing) + Cache::lock prevents
 *     duplicate sends across concurrent workers or job replays.
 *   - Strict tenant scoping (`business_id === conversation.business_id`).
 *   - Full fresh-state eligibility recheck immediately before generating/sending.
 *   - Routes exclusively through OutboundReplySender (never bypasses orchestrator).
 *   - Distinguishes transient vs permanent failures with exponential backoff.
 *   - Never claims external delivery without a real provider message ID.
 *   - Never corrupts the conversation's commerce_state or sales_stage.
 */
class ProcessAiFollowUpJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 4;

    /** @return list<int> Exponential backoff delays in seconds */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function __construct(
        public readonly int $followUpId,
        public readonly int $businessId,
    ) {}

    public function handle(
        FollowUpSettingsService $followUpSettings,
        FollowUpEligibilityEngine $eligibility,
        FollowUpMessageGenerator $generator,
        OutboundReplySender $outbound,
        SellerAiSettingsService $sellerAiSettings,
        PolicyEngine $policyEngine,
        ConversationStateMachine $stateMachine,
        AiAuditService $audit,
    ): void {
        if ($this->followUpId <= 0 || $this->businessId <= 0) {
            return;
        }

        $lock = Cache::lock("ai-followup-exec:{$this->followUpId}", 60);
        if (! $lock->get()) {
            return;
        }

        try {
            // Atomic tenant-scoped claim so concurrent workers or duplicate jobs can NEVER double-execute!
            $claimed = DB::table('ai_follow_ups')
                ->where('id', $this->followUpId)
                ->where('business_id', $this->businessId)
                ->whereIn('status', [AiFollowUp::STATUS_PENDING, AiFollowUp::STATUS_FAILED])
                ->update([
                    'status' => AiFollowUp::STATUS_PROCESSING,
                    'attempt_count' => DB::raw('attempt_count + 1'),
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);

            if ($claimed !== 1) {
                return;
            }

            /** @var AiFollowUp|null $followUp */
            $followUp = AiFollowUp::forBusiness($this->businessId)->find($this->followUpId);
            if (! $followUp) {
                return;
            }

            $conv = Conversation::where('business_id', $this->businessId)->find($followUp->conversation_id);
            if (! $conv || (int) $conv->business_id !== $this->businessId) {
                $this->markTerminal($followUp, AiFollowUp::STATUS_SUPPRESSED, 'tenant_mismatch', null, $audit);

                return;
            }

            // Snapshot journey stage before execution to guarantee follow-up never corrupts it
            $commerceStateBefore = $stateMachine->current($conv);
            $salesStageBefore = $stateMachine->getSalesMemory($conv)['sales_stage'];

            // 1. Fresh-state eligibility recheck immediately before generating/sending!
            $elig = $eligibility->evaluate(
                businessId: $this->businessId,
                conversation: $conv,
                triggerType: (string) $followUp->trigger_type,
                followUp: $followUp,
                now: now(),
                checkChannelForDelivery: true,
                productId: $followUp->product_id,
                orderId: $followUp->order_id,
                triggerSince: $followUp->created_at,
            );

            if (! $elig['eligible']) {
                // Quiet hours -> defer cleanly back to pending without burning an attempt!
                if ($elig['status'] === AiFollowUp::STATUS_PENDING && $elig['defer_until'] !== null) {
                    $followUp->status = AiFollowUp::STATUS_PENDING;
                    $followUp->scheduled_at = $elig['defer_until'];
                    $followUp->attempt_count = max(0, (int) $followUp->attempt_count - 1);
                    $followUp->suppression_reason = (string) $elig['reason'];
                    $followUp->save();

                    $audit->record(
                        action: 'followup_deferred_quiet_hours',
                        businessId: $this->businessId,
                        targetType: 'ai_follow_up',
                        targetId: $followUp->id,
                        to: $elig['defer_until']->toIso8601String(),
                        meta: ['conversation_id' => $conv->id, 'reason' => $elig['reason']],
                    );

                    return;
                }

                $this->markTerminal(
                    $followUp,
                    $elig['status'] === AiFollowUp::STATUS_BLOCKED ? AiFollowUp::STATUS_BLOCKED : AiFollowUp::STATUS_SUPPRESSED,
                    (string) $elig['reason'],
                    $elig['checks'],
                    $audit
                );

                return;
            }

            // 2. Grounded message generation via Unified Brain + live DB facts + ReplyValidator
            $sellerCfg = $followUpSettings->forBusiness($this->businessId);
            $gen = $generator->generate($followUp, $conv, $sellerCfg);

            if (! $gen['ok'] || empty($gen['text'])) {
                $reason = $gen['identical_suppressed']
                    ? 'identical_message_suppressed'
                    : ('generation_rejected:'.implode(',', $gen['violations'] ?: ['empty']));
                $this->markTerminal($followUp, AiFollowUp::STATUS_SUPPRESSED, $reason, ['violations' => $gen['violations']], $audit);

                return;
            }

            $followUp->message_content = $gen['text'];
            $followUp->message_hash = $gen['hash'];
            $followUp->status = AiFollowUp::STATUS_GENERATED;
            $followUp->delivery_status = AiFollowUp::DELIVERY_QUEUED;
            $followUp->save();

            // 3. Deliver STRICTLY through OutboundReplySender (never bypassing the orchestrator!)
            $sellerSetting = $sellerAiSettings->forBusiness($this->businessId);
            $aiMode = $policyEngine->effectiveAiMode($this->businessId, $sellerSetting, (string) $followUp->channel, $conv);

            $delivery = $outbound->deliver(
                conversation: $conv,
                text: $gen['text'],
                aiMode: $aiMode,
                withinBusinessHours: true,
                outsideHoursAction: 'auto',
                isHandoffReply: false,
                fallbackLevel: 1,
                quickReplies: [],
                meta: [
                    'source' => 'ai_followup',
                    'ai_follow_up_id' => $followUp->id,
                    'trigger_type' => $followUp->trigger_type,
                    'dedupe_key' => $followUp->idempotency_key,
                ],
            );

            // Guarantee conversation journey stage is NEVER overwritten by a follow-up!
            $this->preserveConversationJourney($conv->fresh(), $commerceStateBefore, $salesStageBefore);

            $followUp->chat_message_id = $delivery['message_id'] ? (int) $delivery['message_id'] : null;

            // 4. Honest status classification based strictly on real provider evidence
            // Queued asynchronously on background worker: stay honestly in `generated/queued`
            // until SendZernioMessageJob receives provider acceptance (NEVER claim delivered early!).
            if (($delivery['queued'] ?? false) === true) {
                $followUp->status = AiFollowUp::STATUS_GENERATED;
                $followUp->delivery_status = AiFollowUp::DELIVERY_QUEUED;
                $followUp->last_error = null;
                $followUp->next_retry_at = null;
                $followUp->save();

                $audit->record(
                    action: 'followup_queued_for_delivery',
                    businessId: $this->businessId,
                    targetType: 'ai_follow_up',
                    targetId: $followUp->id,
                    from: AiFollowUp::STATUS_GENERATED,
                    to: AiFollowUp::STATUS_GENERATED,
                    meta: [
                        'conversation_id' => $conv->id,
                        'channel' => $followUp->channel,
                        'chat_message_id' => $followUp->chat_message_id,
                        'delivery_status' => AiFollowUp::DELIVERY_QUEUED,
                    ],
                );

                return;
            }

            if ($delivery['sent']) {
                $chatMsg = $followUp->chat_message_id ? ChatMessage::where('business_id', $this->businessId)->find($followUp->chat_message_id) : null;
                $providerMsgId = trim((string) ($chatMsg?->external_id ?? ''));

                $followUp->status = AiFollowUp::STATUS_SENT;
                $followUp->sent_at = now();
                $followUp->provider_message_id = $providerMsgId !== '' ? $providerMsgId : null;
                $followUp->delivery_status = $providerMsgId !== ''
                    ? AiFollowUp::DELIVERY_PROVIDER_ACCEPTED
                    : AiFollowUp::DELIVERY_SENT;
                $followUp->last_error = null;
                $followUp->next_retry_at = null;
                $followUp->save();

                $audit->record(
                    action: 'followup_sent',
                    businessId: $this->businessId,
                    targetType: 'ai_follow_up',
                    targetId: $followUp->id,
                    from: AiFollowUp::STATUS_GENERATED,
                    to: $followUp->status,
                    meta: [
                        'conversation_id' => $conv->id,
                        'channel' => $followUp->channel,
                        'chat_message_id' => $followUp->chat_message_id,
                        'provider_message_id' => $followUp->provider_message_id,
                        'delivery_status' => $followUp->delivery_status,
                        'generation_source' => $gen['source'],
                    ],
                );

                return;
            }

            // Seller in `draft` mode: saved as draft cleanly — NEVER report as `sent` or `delivered`!
            if (($delivery['final_action'] ?? '') === 'draft' && empty($delivery['error'])) {
                $followUp->status = AiFollowUp::STATUS_GENERATED;
                $followUp->delivery_status = AiFollowUp::DELIVERY_DRAFT_ONLY;
                $followUp->suppression_reason = 'seller_draft_mode_only';
                $followUp->next_retry_at = null;
                $followUp->save();

                $audit->record(
                    action: 'followup_drafted',
                    businessId: $this->businessId,
                    targetType: 'ai_follow_up',
                    targetId: $followUp->id,
                    to: AiFollowUp::STATUS_GENERATED,
                    meta: ['conversation_id' => $conv->id, 'chat_message_id' => $followUp->chat_message_id],
                );

                return;
            }

            // Delivery failed or blocked -> classify transient vs permanent error
            $errorText = trim((string) ($delivery['error'] ?? 'unknown_delivery_failure'));
            if (! empty($delivery['window_blocked'])) {
                $this->markTerminal($followUp, AiFollowUp::STATUS_BLOCKED, 'channel_window_closed:'.$errorText, null, $audit);

                return;
            }

            $isTransient = $this->isTransientError($errorText);
            $attemptsUsed = (int) $followUp->attempt_count;
            $maxAttempts = max(1, (int) $followUp->max_attempts);

            if ($isTransient && $attemptsUsed < $maxAttempts) {
                $delays = $this->backoff();
                $delaySeconds = $delays[min($attemptsUsed - 1, count($delays) - 1)];

                $followUp->status = AiFollowUp::STATUS_FAILED;
                $followUp->delivery_status = AiFollowUp::DELIVERY_FAILED;
                $followUp->last_error = mb_substr($errorText, 0, 500, 'UTF-8');
                $followUp->next_retry_at = now()->addSeconds($delaySeconds);
                $followUp->save();

                // Transient retryable failure: clear the transient `provider_send_failed` handoff opened
                // by OutboundReplySender so the upcoming retry is NOT falsely suppressed as human_handoff_active!
                $this->clearTransientSendFailureHandoff($this->businessId, $conv->id);

                $audit->record(
                    action: 'followup_retry_scheduled',
                    businessId: $this->businessId,
                    targetType: 'ai_follow_up',
                    targetId: $followUp->id,
                    to: AiFollowUp::STATUS_FAILED,
                    meta: [
                        'conversation_id' => $conv->id,
                        'attempt' => $attemptsUsed,
                        'max_attempts' => $maxAttempts,
                        'delay_seconds' => $delaySeconds,
                        'error' => $followUp->last_error,
                    ],
                );

                // If running via real Laravel queue worker, release with exponential backoff;
                // `next_retry_at` also guarantees scheduler recovery if worker restarts!
                if ($this->job !== null) {
                    $this->release($delaySeconds);
                }

                return;
            }

            $terminalStatus = $this->isPolicyOrConnectionBlock($errorText)
                ? AiFollowUp::STATUS_BLOCKED
                : AiFollowUp::STATUS_FAILED;

            $followUp->status = $terminalStatus;
            $followUp->delivery_status = AiFollowUp::DELIVERY_FAILED;
            $followUp->last_error = mb_substr($errorText, 0, 500, 'UTF-8');
            $followUp->next_retry_at = null;
            if ($terminalStatus === AiFollowUp::STATUS_BLOCKED) {
                $followUp->suppression_reason = mb_substr($errorText, 0, 120, 'UTF-8');
            }
            $followUp->save();

            $audit->record(
                action: $terminalStatus === AiFollowUp::STATUS_BLOCKED ? 'followup_blocked' : 'followup_failed_permanent',
                businessId: $this->businessId,
                targetType: 'ai_follow_up',
                targetId: $followUp->id,
                to: $terminalStatus,
                meta: [
                    'conversation_id' => $conv->id,
                    'attempt' => $attemptsUsed,
                    'error' => $followUp->last_error,
                ],
            );
        } catch (\Throwable $e) {
            AiLog::error('ai_followup_job_exception', [
                'follow_up_id' => $this->followUpId,
                'business_id' => $this->businessId,
                'error_class' => get_class($e),
            ]);

            $fu = AiFollowUp::forBusiness($this->businessId)->find($this->followUpId);
            if ($fu && $fu->status === AiFollowUp::STATUS_PROCESSING) {
                $attemptsUsed = (int) $fu->attempt_count;
                $maxAttempts = max(1, (int) $fu->max_attempts);
                $fu->status = AiFollowUp::STATUS_FAILED;
                $fu->delivery_status = AiFollowUp::DELIVERY_FAILED;
                $fu->last_error = get_class($e).': '.mb_substr($e->getMessage(), 0, 400, 'UTF-8');
                $fu->next_retry_at = $attemptsUsed < $maxAttempts ? now()->addSeconds(60) : null;
                $fu->save();
            }
        } finally {
            optional($lock)->release();
        }
    }

    public function isTransientError(string $error): bool
    {
        $low = strtolower($error);
        if ($this->isPolicyOrConnectionBlock($error)) {
            return false;
        }

        foreach (['429', '500', '502', '503', '504', 'rate_limit', 'rate limit', 'timeout', 'timed out', 'temporarily', 'send_lock_busy', 'connection refused', 'curl error 28'] as $sig) {
            if (str_contains($low, $sig)) {
                return true;
            }
        }

        return false;
    }

    private function isPolicyOrConnectionBlock(string $error): bool
    {
        $low = strtolower($error);
        foreach (['not connected', 'channel_not_connected', 'billing_blocked', '402', '401', '403', 'token_invalid', '190', 'window_closed', 'blocked_tool_leak', 'zero_price', 'customer_blocked', 'ai_paused', 'tenant_mismatch', 'simulation_allowlist', 'tiktok_disabled'] as $sig) {
            if (str_contains($low, $sig)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed>|null $meta */
    private function markTerminal(
        AiFollowUp $followUp,
        string $status,
        string $reason,
        ?array $meta,
        AiAuditService $audit,
    ): void {
        $followUp->status = $status;
        $followUp->suppression_reason = mb_substr($reason, 0, 120, 'UTF-8');
        $followUp->next_retry_at = null;
        $followUp->save();

        $audit->record(
            action: $status === AiFollowUp::STATUS_BLOCKED ? 'followup_blocked' : 'followup_suppressed',
            businessId: $this->businessId,
            targetType: 'ai_follow_up',
            targetId: $followUp->id,
            to: $status,
            meta: array_merge(['conversation_id' => $followUp->conversation_id, 'reason' => $reason], $meta ?? []),
        );
    }

    private function clearTransientSendFailureHandoff(int $businessId, int $conversationId): void
    {
        if (! \App\Services\Ai\SchemaGuard::hasTable('handoffs')) {
            return;
        }
        $cleared = \App\Models\Handoff::forBusiness($businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'open')
            ->where('reason_code', 'provider_send_failed')
            ->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolution_note' => 'Auto-cleared for transient follow-up retry',
                'updated_at' => now(),
            ]);

        if ($cleared > 0) {
            $stillOpen = \App\Models\Handoff::forBusiness($businessId)
                ->where('conversation_id', $conversationId)
                ->whereIn('status', ['open', 'claimed'])
                ->exists();
            if (! $stillOpen) {
                $conv = Conversation::where('business_id', $businessId)->find($conversationId);
                if ($conv && $conv->needs_human && ($conv->handoff_reason === 'provider_send_failed' || empty($conv->handoff_reason))) {
                    $conv->needs_human = false;
                    if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'handoff_reason')) {
                        $conv->handoff_reason = null;
                    }
                    $conv->save();
                }
            }
        }
    }

    private function preserveConversationJourney(?Conversation $conv, string $commerceStateBefore, string $salesStageBefore): void
    {
        if (! $conv) {
            return;
        }
        $dirty = false;
        if (\App\Services\Ai\SchemaGuard::hasColumn('conversations', 'commerce_state') && (string) ($conv->commerce_state ?? '') !== $commerceStateBefore) {
            $conv->commerce_state = $commerceStateBefore;
            $dirty = true;
        }
        $state = (array) ($conv->state_data ?? []);
        if (($state['commerce_state'] ?? null) !== $commerceStateBefore) {
            $state['commerce_state'] = $commerceStateBefore;
            $dirty = true;
        }
        if (is_array($state['sales_memory'] ?? null) && ($state['sales_memory']['sales_stage'] ?? null) !== $salesStageBefore) {
            $state['sales_memory']['sales_stage'] = $salesStageBefore;
            $dirty = true;
        }
        if ($dirty) {
            $conv->state_data = $state;
            $conv->save();
        }
    }
}
