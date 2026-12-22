<?php

namespace App\Console\Commands;

use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\SellerSetting;
use App\Services\Ai\AiAlertService;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;

/**
 * Phase 6 Task E — Silence audit (scheduled every 5 minutes).
 *
 * Finds inbound customer messages on active `ai_first` shops that have NO
 * outbound reply, NO draft, NO open handoff, and NO spam/opt-out ignore record
 * after N minutes, and fires a deduplicated operational alert so no customer
 * is ever silently abandoned.
 */
class AiSilenceAudit extends Command
{
    protected $signature = 'ai:silence-audit
        {--minutes=5 : Age threshold in minutes before an unanswered inbound message counts as silent}
        {--business= : Optional single business_id filter}
        {--json : Output machine-readable JSON}';

    protected $description = 'Detect unanswered inbound customer messages on ai_first shops and fire deduplicated alerts';

    public function handle(AiAlertService $alerts): int
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasTable('chat_messages')) {
            $this->warn('Required tables are not migrated yet.');

            return self::SUCCESS;
        }

        $minutes = max(1, min(1440, (int) $this->option('minutes')));
        $bizFilter = $this->option('business');
        $cutoffOld = now()->subMinutes($minutes);
        $lookback = now()->subHours(24);

        $aiFirstBusinesses = SellerSetting::query()
            ->where('ai_pipeline_mode', SellerSetting::PIPELINE_AI_FIRST)
            ->when($bizFilter !== null && $bizFilter !== '', fn ($q) => $q->where('business_id', (int) $bizFilter))
            ->pluck('business_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $silentCases = [];

        foreach ($aiFirstBusinesses as $bizId) {
            // Find the latest inbound customer message per conversation within the last 24h older than $minutes
            $latestInboundIds = ChatMessage::where('business_id', $bizId)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->where('created_at', '>=', $lookback)
                ->where('created_at', '<=', $cutoffOld)
                ->selectRaw('MAX(id) as max_id')
                ->groupBy('conversation_id')
                ->pluck('max_id')
                ->all();

            if ($latestInboundIds === []) {
                continue;
            }

            $inbounds = ChatMessage::whereIn('id', $latestInboundIds)->get();
            foreach ($inbounds as $inMsg) {
                $conv = Conversation::where('business_id', $bizId)->find($inMsg->conversation_id);
                if (! $conv || $conv->ai_paused) {
                    continue;
                }
                if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at') && $conv->ai_opted_out_at !== null) {
                    continue;
                }

                // 1. Any outbound reply or draft created after this inbound message?
                $hasReplyOrDraft = ChatMessage::where('business_id', $bizId)
                    ->where('conversation_id', $conv->id)
                    ->where('direction', 'out')
                    ->whereIn('status', ['sent', 'draft', 'flagged'])
                    ->where('id', '>', $inMsg->id)
                    ->exists();
                if ($hasReplyOrDraft) {
                    continue;
                }

                // 2. Any handoff opened/touched at or after this inbound message?
                $hasHandoff = SchemaGuard::hasTable('handoffs') && Handoff::forBusiness($bizId)
                    ->where('conversation_id', $conv->id)
                    ->whereIn('status', ['open', 'claimed'])
                    ->where('updated_at', '>=', $inMsg->created_at)
                    ->exists();
                if ($hasHandoff) {
                    continue;
                }

                // 3. Was this message deliberately ignored (spam/opt-out) or skipped (ai_mode off / human replied)?
                $hasDeliberateSkip = SchemaGuard::hasTable('ai_runs') && AiRun::forBusiness($bizId)
                    ->where('conversation_id', $conv->id)
                    ->where('inbound_message_id', '>=', $inMsg->id)
                    ->whereIn('final_action', ['ignored', 'skipped', 'handoff', 'draft', 'sent'])
                    ->exists();
                if ($hasDeliberateSkip) {
                    continue;
                }

                $ageMin = max($minutes, (int) $inMsg->created_at->diffInMinutes(now()));
                $silentCases[] = [
                    'business_id' => $bizId,
                    'conversation_id' => (int) $conv->id,
                    'inbound_message_id' => (int) $inMsg->id,
                    'age_minutes' => $ageMin,
                ];

                AiLog::warning('silence_detected', [
                    'business_id' => $bizId,
                    'conversation_id' => (int) $conv->id,
                    'inbound_message_id' => (int) $inMsg->id,
                    'age_minutes' => $ageMin,
                ]);
            }
        }

        // Fire deduplicated alerts per affected business
        $byBiz = [];
        foreach ($silentCases as $sc) {
            $byBiz[$sc['business_id']][] = $sc['conversation_id'];
        }
        $alertsFired = 0;
        foreach ($byBiz as $bizId => $convIds) {
            $count = count($convIds);
            $fired = $alerts->notify(
                kind: 'ai_silence_detected',
                title: "AI silence detected ({$count} unanswered chat".($count > 1 ? 's' : '').')',
                body: "{$count} inbound customer message(s) on shop #{$bizId} had no reply, draft, or handoff after {$minutes} minutes (conversations: ".implode(', ', array_slice($convIds, 0, 10)).').',
                businessId: (int) $bizId,
                link: '/messages/inbox',
                cooldownMinutes: 30,
            );
            if ($fired) {
                $alertsFired++;
            }
        }

        // Also run operational threshold alerts (LLM failure rate, 429 burst, webhook failure, backlog age)
        $ops = $alerts->evaluateOperationalThresholds(60);

        $report = [
            'ok' => $silentCases === [],
            'threshold_minutes' => $minutes,
            'ai_first_shops_checked' => count($aiFirstBusinesses),
            'silent_count' => count($silentCases),
            'silent_cases' => $silentCases,
            'silence_alerts_fired' => $alertsFired,
            'operational_alerts_triggered' => $ops['triggered'],
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('Scalenow Bd — AI Silence Audit');
        $this->line("Shops checked (ai_first): {$report['ai_first_shops_checked']} | Threshold: {$minutes} min");
        $this->line("Silent conversations found: {$report['silent_count']} | Alerts fired: {$alertsFired}");
        if ($silentCases !== []) {
            $this->table(
                ['Business ID', 'Conversation ID', 'Inbound Msg ID', 'Age (min)'],
                array_map(fn ($r) => [$r['business_id'], $r['conversation_id'], $r['inbound_message_id'], $r['age_minutes']], $silentCases)
            );
        }

        return self::SUCCESS;
    }
}
