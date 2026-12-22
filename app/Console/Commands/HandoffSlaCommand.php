<?php

namespace App\Console\Commands;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Services\Ai\Pipeline\FallbackResponder;
use App\Services\Ai\Pipeline\HandoffService;
use App\Services\Ai\Pipeline\LanguageDetector;
use App\Services\Ai\SchemaGuard;
use App\Services\MetaGraphService;
use App\Services\Zernio\WindowGuard;
use Illuminate\Console\Command;

/**
 * Phase 4 Part B5 — Scheduled SLA watchdog & Level 5 closing-window responder.
 *
 * - Finds open handoffs whose sla_due_at has passed and notifies the seller.
 * - If the 24h Meta window is closing (within 2 hours of expiry, still open),
 *   sends ONE final Level 5 holding message inside the window and marks urgent.
 */
class HandoffSlaCommand extends Command
{
    protected $signature = 'ai:handoff-sla {--dry-run : Report overdue handoffs without sending or mutating}';

    protected $description = 'Check overdue AI handoff SLAs, notify sellers, and send Level 5 closing-window holding messages';

    public function handle(
        HandoffService $handoffService,
        FallbackResponder $fallback,
        WindowGuard $windowGuard,
        MetaGraphService $graph,
        LanguageDetector $langDetector,
    ): int {
        if (! SchemaGuard::hasTable('handoffs')) {
            $this->info('handoffs table not migrated yet; skipping.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $overdue = Handoff::where('status', 'open')
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<=', now())
            ->orderBy('sla_due_at')
            ->limit(200)
            ->get();

        $alerted = 0;
        $level5Sent = 0;

        foreach ($overdue as $handoff) {
            $conv = Conversation::where('business_id', (int) $handoff->business_id)->find((int) $handoff->conversation_id);
            if (! $conv) {
                continue;
            }

            if ($dryRun) {
                $alerted++;

                continue;
            }

            $handoffService->notifyOverdue($handoff, $conv);
            $alerted++;

            // Level 5: if 24h window is closing (<= 2 hours left and still open) and Level 5 not yet sent.
            $alreadyLevel5 = SchemaGuard::hasColumn('handoffs', 'level5_sent_at') && $handoff->level5_sent_at !== null;
            if ($alreadyLevel5) {
                continue;
            }

            $decision = $windowGuard->check($conv, false);
            $expiresAt = $decision->expiresAt;
            $closingSoon = $decision->allowed
                && $expiresAt !== null
                && $expiresAt->lte(now()->addHours(2));

            if (! $closingSoon) {
                continue;
            }

            $lastCustBody = (string) (ChatMessage::where('business_id', (int) $handoff->business_id)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->latest('id')
                ->value('body') ?? '');
            $lang = $langDetector->detect($lastCustBody, 'bn');
            $body = $fallback->level5WindowClosing($lang);

            $out = ChatMessage::create([
                'business_id' => (int) $handoff->business_id,
                'conversation_id' => $conv->id,
                'direction' => 'out',
                'sender' => 'ai',
                'body' => $body,
                'status' => 'sent',
                'meta' => ['kind' => 'handoff_level5', 'handoff_id' => $handoff->id],
            ]);

            [$ok] = $graph->dispatch($out);
            if ($ok) {
                $handoff->priority = 'urgent';
                if (SchemaGuard::hasColumn('handoffs', 'level5_sent_at')) {
                    $handoff->level5_sent_at = now();
                }
                if (SchemaGuard::hasColumn('handoffs', 'last_holding_sent_at')) {
                    $handoff->last_holding_sent_at = now();
                }
                $handoff->save();
                $level5Sent++;
            } else {
                $out->status = 'draft';
                $out->save();
            }
        }

        $this->info($dryRun
            ? "[DRY-RUN] Overdue handoffs found: {$alerted}"
            : "Handoff SLA check complete: alerted={$alerted}, level5_sent={$level5Sent}");

        return self::SUCCESS;
    }
}
