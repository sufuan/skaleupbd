<?php

namespace App\Services\Ai\FollowUp;

use App\Jobs\Ai\ProcessAiFollowUpJob;
use App\Models\AiFollowUp;
use App\Models\Conversation;
use App\Models\SellerSetting;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\SchemaGuard;
use App\Services\InboxQueryService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * Phase 7 — Persistent Follow-up Scheduler, Cancellation Manager & Due Sweeper.
 *
 * All scheduled follow-ups are stored in `ai_follow_ups` (surviving worker
 * restarts and deployments) and executed asynchronously via queued
 * `ProcessAiFollowUpJob::dispatch()`.
 */
class FollowUpSchedulerService
{
    public function __construct(
        private readonly FollowUpSettingsService $settings,
        private readonly FollowUpTriggerEngine $triggers,
        private readonly FollowUpEligibilityEngine $eligibility,
        private readonly AiAuditService $audit,
    ) {}

    /**
     * Evaluate and persist a scheduled follow-up for a conversation if eligible.
     *
     * @return array{
     *     scheduled: bool,
     *     duplicate: bool,
     *     follow_up: ?AiFollowUp,
     *     status: string,
     *     reason: ?string
     * }
     */
    public function scheduleForConversation(
        Conversation $conversation,
        int $stepNumber = 1,
        ?Carbon $now = null,
        ?array $overrideTrigger = null,
    ): array {
        if (! SchemaGuard::hasTable('ai_follow_ups')) {
            return ['scheduled' => false, 'duplicate' => false, 'follow_up' => null, 'status' => 'skipped', 'reason' => 'table_missing'];
        }

        $biz = (int) $conversation->business_id;
        $clock = ($now ?? now())->copy();
        $cfg = $this->settings->forBusiness($biz);

        if (! ($cfg['enabled'] ?? false)) {
            $this->audit->record(
                action: 'followup_suppressed',
                businessId: $biz,
                targetType: 'conversation',
                targetId: $conversation->id,
                to: 'seller_followup_disabled',
                meta: ['phase' => 'schedule'],
            );

            return ['scheduled' => false, 'duplicate' => false, 'follow_up' => null, 'status' => AiFollowUp::STATUS_SUPPRESSED, 'reason' => 'seller_followup_disabled'];
        }

        $trigger = $overrideTrigger ?? $this->triggers->evaluate($conversation, (string) $cfg['timezone'], $clock);
        if (empty($trigger['triggered'])) {
            return [
                'scheduled' => false,
                'duplicate' => false,
                'follow_up' => null,
                'status' => 'not_triggered',
                'reason' => (string) ($trigger['skip_reason'] ?? 'non_qualifying_inactivity'),
            ];
        }

        $triggerType = (string) $trigger['trigger_type'];
        $triggerRef = (string) ($trigger['trigger_reference'] ?? ('conv:'.$conversation->id));
        $productId = isset($trigger['product_id']) ? (int) $trigger['product_id'] : null;
        $orderId = isset($trigger['order_id']) ? (int) $trigger['order_id'] : null;

        // Pre-schedule eligibility check (checkChannelForDelivery=false here so missing connection is
        // checked cleanly at delivery time OR blocked clearly; window & opt-out & handoff checked immediately!)
        $elig = $this->eligibility->evaluate(
            businessId: $biz,
            conversation: $conversation,
            triggerType: $triggerType,
            followUp: null,
            now: $clock,
            checkChannelForDelivery: false,
            productId: $productId,
            orderId: $orderId,
        );

        if (! $elig['eligible']) {
            $this->audit->record(
                action: 'followup_suppressed',
                businessId: $biz,
                targetType: 'conversation',
                targetId: $conversation->id,
                to: (string) $elig['reason'],
                meta: [
                    'phase' => 'schedule',
                    'trigger_type' => $triggerType,
                    'status' => $elig['status'],
                    'checks' => $elig['checks'],
                ],
            );

            return [
                'scheduled' => false,
                'duplicate' => false,
                'follow_up' => null,
                'status' => (string) $elig['status'],
                'reason' => (string) $elig['reason'],
            ];
        }

        $step = max(1, $stepNumber);
        $intervals = (array) ($cfg['intervals_minutes'] ?? [30, 1440, 4320]);
        $defaultDelay = (int) ($intervals[$step - 1] ?? end($intervals) ?: 30);

        if (! empty($trigger['requested_at']) && $trigger['requested_at'] instanceof Carbon) {
            $targetAt = $trigger['requested_at']->copy();
        } elseif (! empty($trigger['requested_delay_minutes']) && is_numeric($trigger['requested_delay_minutes'])) {
            $targetAt = $clock->copy()->addMinutes((int) $trigger['requested_delay_minutes']);
        } else {
            $targetAt = $clock->copy()->addMinutes($defaultDelay);
        }

        // Respect seller quiet hours when computing scheduled_at
        $scheduledAt = $this->eligibility->nextAllowedTime($targetAt, $cfg);

        $idempotencyKey = substr("fu:{$biz}:{$conversation->id}:{$triggerType}:{$triggerRef}:s{$step}", 0, 160);

        $existing = AiFollowUp::where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            return [
                'scheduled' => false,
                'duplicate' => true,
                'follow_up' => $existing,
                'status' => (string) $existing->status,
                'reason' => 'duplicate_trigger',
            ];
        }

        // Cancel outdated pending follow-ups on the same conversation before creating a newer step/trigger
        $this->cancelPendingForConversation($biz, $conversation->id, 'superseded_by_new_schedule');

        $channel = InboxQueryService::normalizeChannel($conversation->channel);

        try {
            $followUp = AiFollowUp::create([
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'customer_id' => $conversation->customer_id ? (int) $conversation->customer_id : null,
                'channel' => $channel,
                'product_id' => $productId ?: null,
                'order_id' => $orderId ?: null,
                'trigger_type' => $triggerType,
                'trigger_reference' => substr($triggerRef, 0, 120),
                'trigger_reason' => substr((string) ($trigger['trigger_reason'] ?? ''), 0, 255),
                'step_number' => $step,
                'idempotency_key' => $idempotencyKey,
                'scheduled_at' => $scheduledAt,
                'timezone' => (string) ($cfg['timezone'] ?? FollowUpSettingsService::DEFAULT_TIMEZONE),
                'status' => AiFollowUp::STATUS_PENDING,
                'attempt_count' => 0,
                'max_attempts' => (int) ($cfg['max_attempts'] ?? 3),
                'context_snapshot_json' => [
                    'evidence' => (array) ($trigger['evidence'] ?? []),
                    'schedule_checks' => $elig['checks'],
                    'requested_delay_minutes' => $trigger['requested_delay_minutes'] ?? null,
                ],
            ]);
        } catch (QueryException $e) {
            $dup = AiFollowUp::where('idempotency_key', $idempotencyKey)->first();
            if ($dup) {
                return ['scheduled' => false, 'duplicate' => true, 'follow_up' => $dup, 'status' => (string) $dup->status, 'reason' => 'duplicate_trigger'];
            }
            throw $e;
        }

        $this->audit->record(
            action: 'followup_scheduled',
            businessId: $biz,
            targetType: 'ai_follow_up',
            targetId: $followUp->id,
            to: $followUp->status,
            meta: [
                'conversation_id' => $conversation->id,
                'channel' => $channel,
                'trigger_type' => $triggerType,
                'scheduled_at' => $scheduledAt->toIso8601String(),
                'step_number' => $step,
            ],
        );

        return [
            'scheduled' => true,
            'duplicate' => false,
            'follow_up' => $followUp,
            'status' => $followUp->status,
            'reason' => null,
        ];
    }

    /**
     * Cancel all pending (or retry-pending failed) follow-ups for a tenant-scoped conversation.
     */
    public function cancelPendingForConversation(int $businessId, int $conversationId, string $reason): int
    {
        if ($businessId <= 0 || $conversationId <= 0 || ! SchemaGuard::hasTable('ai_follow_ups')) {
            return 0;
        }

        $pending = AiFollowUp::forBusiness($businessId)
            ->where('conversation_id', $conversationId)
            ->whereIn('status', [AiFollowUp::STATUS_PENDING, AiFollowUp::STATUS_FAILED])
            ->get();

        $count = 0;
        foreach ($pending as $fu) {
            $prev = (string) $fu->status;
            $fu->status = AiFollowUp::STATUS_CANCELLED;
            $fu->cancellation_reason = substr($reason, 0, 120);
            $fu->next_retry_at = null;
            $fu->save();
            $count++;

            $this->audit->record(
                action: 'followup_cancelled',
                businessId: $businessId,
                targetType: 'ai_follow_up',
                targetId: $fu->id,
                from: $prev,
                to: AiFollowUp::STATUS_CANCELLED,
                meta: ['conversation_id' => $conversationId, 'reason' => $reason],
            );
        }

        return $count;
    }

    /**
     * Cancel a specific follow-up strictly scoped to $businessId.
     */
    public function cancelById(int $businessId, int $followUpId, string $reason = 'manual_cancel'): bool
    {
        if ($businessId <= 0 || $followUpId <= 0 || ! SchemaGuard::hasTable('ai_follow_ups')) {
            return false;
        }

        $fu = AiFollowUp::forBusiness($businessId)->find($followUpId);
        if (! $fu || ! in_array($fu->status, [AiFollowUp::STATUS_PENDING, AiFollowUp::STATUS_FAILED], true)) {
            return false;
        }

        $prev = (string) $fu->status;
        $fu->status = AiFollowUp::STATUS_CANCELLED;
        $fu->cancellation_reason = substr($reason, 0, 120);
        $fu->next_retry_at = null;
        $fu->save();

        $this->audit->record(
            action: 'followup_cancelled',
            businessId: $businessId,
            targetType: 'ai_follow_up',
            targetId: $fu->id,
            from: $prev,
            to: AiFollowUp::STATUS_CANCELLED,
            meta: ['conversation_id' => $fu->conversation_id, 'reason' => $reason],
        );

        return true;
    }

    /**
     * Pause/cancel pending follow-ups when human handoff or staff takeover activates.
     */
    public function pauseForHandoff(int $businessId, int $conversationId, string $reason = 'human_handoff_active'): int
    {
        if ($businessId <= 0 || $conversationId <= 0 || ! SchemaGuard::hasTable('ai_follow_ups')) {
            return 0;
        }

        $cfg = $this->settings->forBusiness($businessId);
        if (empty($cfg['pause_on_handoff'])) {
            return 0;
        }

        return $this->cancelPendingForConversation($businessId, $conversationId, $reason);
    }

    /**
     * Discover qualifying inactive conversations for opted-in sellers and schedule step-1 follow-ups.
     *
     * @return array{sellers_checked: int, conversations_scanned: int, scheduled: int}
     */
    public function discoverInactiveConversations(int $limitPerSeller = 50, ?Carbon $now = null): array
    {
        $stats = ['sellers_checked' => 0, 'conversations_scanned' => 0, 'scheduled' => 0];
        if (! SchemaGuard::hasTable('ai_follow_ups') || ! SchemaGuard::hasTable('seller_settings')) {
            return $stats;
        }

        $clock = ($now ?? now())->copy();
        $businessIds = SellerSetting::whereNotNull('follow_up_settings_json')->pluck('business_id')->all();

        foreach ($businessIds as $bizRaw) {
            $biz = (int) $bizRaw;
            $cfg = $this->settings->forBusiness($biz);
            if (! ($cfg['enabled'] ?? false)) {
                continue;
            }
            $stats['sellers_checked']++;

            $firstInterval = (int) (($cfg['intervals_minutes'][0] ?? 30));
            $inactiveBefore = $clock->copy()->subMinutes(max(1, $firstInterval));

            $convs = Conversation::where('business_id', $biz)
                ->whereNotIn('status', ['closed', 'archived'])
                ->where('ai_paused', false)
                ->where('needs_human', false)
                ->whereNotNull('last_inbound_at')
                ->where('last_inbound_at', '<=', $inactiveBefore)
                ->where('last_inbound_at', '>=', $clock->copy()->subHours(48))
                ->orderByDesc('last_inbound_at')
                ->limit($limitPerSeller)
                ->get();

            foreach ($convs as $conv) {
                $stats['conversations_scanned']++;
                $hasActivePending = AiFollowUp::forBusiness($biz)
                    ->where('conversation_id', $conv->id)
                    ->whereIn('status', [AiFollowUp::STATUS_PENDING, AiFollowUp::STATUS_PROCESSING])
                    ->exists();
                if ($hasActivePending) {
                    continue;
                }

                $res = $this->scheduleForConversation($conv, 1, $clock);
                if ($res['scheduled']) {
                    $stats['scheduled']++;
                }
            }
        }

        return $stats;
    }

    /**
     * Sweep all due follow-ups (and due retries) and dispatch real queued ProcessAiFollowUpJob instances.
     * Survives worker restarts because all state lives in `ai_follow_ups`.
     *
     * @return array{dispatched: int, skipped_lock: int}
     */
    public function sweepDue(int $limit = 100): array
    {
        $stats = ['dispatched' => 0, 'skipped_lock' => 0];
        if (! SchemaGuard::hasTable('ai_follow_ups')) {
            return $stats;
        }

        $dueRows = AiFollowUp::due()
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get(['id', 'business_id']);

        foreach ($dueRows as $row) {
            $guardKey = "ai-followup-dispatched:{$row->id}";
            if (! Cache::add($guardKey, true, now()->addSeconds(45))) {
                $stats['skipped_lock']++;

                continue;
            }

            ProcessAiFollowUpJob::dispatch((int) $row->id, (int) $row->business_id);
            $stats['dispatched']++;
        }

        return $stats;
    }
}
