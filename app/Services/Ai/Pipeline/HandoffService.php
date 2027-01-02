<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AppNotification;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;

/**
 * Phase 4 Part B5 — Manages structured handoffs, SLA deadlines, seller
 * AppNotification alerts, and conversation human-attention flags.
 */
class HandoffService
{
    public function __construct(private readonly SellerAiSettingsService $sellerSettings) {}

    public function findOpen(int $businessId, int $conversationId): ?Handoff
    {
        if (! SchemaGuard::hasTable('handoffs')) {
            return null;
        }

        return Handoff::forBusiness($businessId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'open')
            ->latest('id')
            ->first();
    }

    /**
     * Open a new handoff row (or update priority/note on an existing open handoff)
     * and notify the seller via the existing AppNotification stream.
     */
    public function openOrTouch(
        Conversation $conversation,
        string $reasonCode,
        string $priority = 'normal',
        ?int $aiRunId = null,
        ?string $summaryNote = null,
    ): ?Handoff {
        $biz = (int) $conversation->business_id;
        $priority = in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : 'normal';

        // Always mark conversation for human attention.
        $conversation->needs_human = true;
        if (SchemaGuard::hasColumn('conversations', 'handoff_reason')) {
            $conversation->handoff_reason = substr($reasonCode, 0, 50);
        }
        $conversation->save();

        // Phase 7: pause/cancel pending AI follow-ups whenever a human handoff is active.
        if (SchemaGuard::hasTable('ai_follow_ups')) {
            try {
                app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                    ->pauseForHandoff($biz, $conversation->id, 'human_handoff_active:'.substr($reasonCode, 0, 40));
            } catch (\Throwable) {
            }
        }

        if (! SchemaGuard::hasTable('handoffs')) {
            return null;
        }

        $existing = $this->findOpen($biz, $conversation->id);
        if ($existing) {
            $rank = ['low' => 1, 'normal' => 2, 'high' => 3, 'urgent' => 4];
            if (($rank[$priority] ?? 2) > ($rank[(string) $existing->priority] ?? 2)) {
                $existing->priority = $priority;
            }
            if ($aiRunId !== null) {
                $existing->ai_run_id = $aiRunId;
            }
            if ($summaryNote !== null && trim($summaryNote) !== '') {
                $existing->summary_note = mb_substr(trim($summaryNote), 0, 1000, 'UTF-8');
            }
            $existing->save();

            return $existing;
        }

        $setting = $this->sellerSettings->forBusiness($biz);
        $slaMinutes = max(1, (int) ($setting->handoff_sla_minutes ?: 15));

        $handoff = Handoff::create([
            'business_id' => $biz,
            'conversation_id' => $conversation->id,
            'ai_run_id' => $aiRunId,
            'reason_code' => substr($reasonCode, 0, 50),
            'priority' => $priority,
            'status' => 'open',
            'summary_note' => $summaryNote ? mb_substr(trim($summaryNote), 0, 1000, 'UTF-8') : null,
            'sla_due_at' => now()->addMinutes($slaMinutes),
            'notified_at' => now(),
        ]);

        $this->notifySeller($biz, $conversation, $handoff);

        return $handoff;
    }

    public function markHoldingSent(Handoff $handoff): void
    {
        if (SchemaGuard::hasColumn('handoffs', 'last_holding_sent_at')) {
            $handoff->last_holding_sent_at = now();
            $handoff->save();
        }
    }

    /**
     * Inbox Phase 1 (3.5): Auto-resolve stale `voice_transcription_failed` handoffs
     * once a subsequent transcription or AI/staff reply succeeds on this conversation.
     */
    public function autoResolveStaleVoiceHandoffs(Conversation $conversation, string $note = 'Auto-resolved after successful reply'): int
    {
        if (! SchemaGuard::hasTable('handoffs')) {
            return 0;
        }

        $biz = (int) $conversation->business_id;
        $updated = Handoff::forBusiness($biz)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', ['open', 'claimed'])
            ->where('reason_code', 'voice_transcription_failed')
            ->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolution_note' => $note,
                'updated_at' => now(),
            ]);

        if ($updated > 0) {
            $stillOpen = Handoff::forBusiness($biz)
                ->where('conversation_id', $conversation->id)
                ->whereIn('status', ['open', 'claimed'])
                ->exists();
            if (! $stillOpen && $conversation->needs_human) {
                $conversation->needs_human = false;
                if (SchemaGuard::hasColumn('conversations', 'handoff_reason') && $conversation->handoff_reason === 'voice_transcription_failed') {
                    $conversation->handoff_reason = null;
                }
                $conversation->save();
            }
        }

        return $updated;
    }

    public function notifyOverdue(Handoff $handoff, Conversation $conversation): void
    {
        try {
            if (! SchemaGuard::hasTable('app_notifications')) {
                return;
            }
            $recentDup = AppNotification::where('business_id', (int) $handoff->business_id)
                ->where('kind', 'ai_handoff_overdue')
                ->where('link', '/messages?conversation='.$conversation->id)
                ->where('created_at', '>=', now()->subHour())
                ->exists();
            if ($recentDup) {
                return;
            }

            AppNotification::create([
                'business_id' => (int) $handoff->business_id,
                'kind' => 'ai_handoff_overdue',
                'title' => 'SLA overdue: '.($conversation->customer_name ?: 'Customer'),
                'body' => "Handoff ({$handoff->reason_code}) passed its SLA deadline and needs immediate attention.",
                'link' => '/messages?conversation='.$conversation->id,
            ]);
        } catch (\Throwable) {
        }
    }

    private function notifySeller(int $businessId, Conversation $conversation, Handoff $handoff): void
    {
        try {
            if (! SchemaGuard::hasTable('app_notifications')) {
                return;
            }
            AppNotification::create([
                'business_id' => $businessId,
                'kind' => 'ai_handoff',
                'title' => 'Human attention needed: '.($conversation->customer_name ?: 'Customer'),
                'body' => "Reason: {$handoff->reason_code} (priority: {$handoff->priority}).",
                'link' => '/messages?conversation='.$conversation->id,
            ]);
        } catch (\Throwable) {
        }
    }
}
