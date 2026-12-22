<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Conversation;
use App\Services\Ai\AiConfigService;
use App\Services\Ai\Pipeline\SummaryUpdater;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;

/**
 * Backfills encrypted structured conversation summaries for recent active
 * conversations. Always prints an estimated LLM cost first, asks for explicit
 * confirmation, and never runs automatically.
 */
class BackfillAiSummaries extends Command
{
    protected $signature = 'ai:backfill-summaries
        {--dry-run : Show eligible conversations and cost estimate without calling any LLM}
        {--business= : Limit backfill to a single business_id}
        {--days=30 : Look back N days of active conversations}
        {--force : Skip interactive confirmation prompt}';

    protected $description = 'Backfill encrypted structured conversation summaries for recent conversations';

    public function handle(SummaryUpdater $updater, AiConfigService $aiConfig): int
    {
        if (! SchemaGuard::hasTable('conversation_summaries')) {
            $this->error('conversation_summaries table does not exist yet. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $bizOpt = $this->option('business');
        $businessId = ($bizOpt !== null && $bizOpt !== '') ? (int) $bizOpt : null;
        if ($businessId !== null && ! Business::whereKey($businessId)->exists()) {
            $this->error("Business #{$businessId} not found.");

            return self::FAILURE;
        }

        $days = max(1, min(365, (int) $this->option('days')));
        $cutoff = now()->subDays($days);

        $query = Conversation::query()
            ->when($businessId !== null, fn ($q) => $q->where('business_id', $businessId))
            ->where(function ($q) use ($cutoff) {
                $q->where('last_message_at', '>=', $cutoff)->orWhere('updated_at', '>=', $cutoff);
            });

        $count = (clone $query)->count();
        $lightModel = $aiConfig->modelFor('light') ?: 'light-model';
        // Estimate ~1200 input tokens and ~250 output tokens per conversation summary.
        $est = $aiConfig->estimateCost($lightModel, $count * 1200, $count * 250);

        $this->info('AI Conversation Summaries Backfill Estimate');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Business filter', $businessId !== null ? "#{$businessId}" : 'All businesses'],
                ['Lookback days', $days],
                ['Eligible conversations', $count],
                ['Model (light slot)', $lightModel],
                ['Est. cost (USD)', '$'.number_format($est['usd'], 6)],
                ['Est. cost (BDT)', number_format($est['bdt'], 4).' BDT'],
            ]
        );

        if ($this->option('dry-run')) {
            $this->info('[DRY-RUN] No LLM calls made and no summaries modified.');

            return self::SUCCESS;
        }

        if ($count === 0) {
            $this->info('No eligible conversations found.');

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            if (! $this->confirm("Run PAID summary generation for {$count} conversation(s)?")) {
                $this->warn('Aborted by operator.');

                return self::SUCCESS;
            }
        }

        $ok = 0;
        $failed = 0;
        $query->chunkById(50, function ($conversations) use ($updater, &$ok, &$failed) {
            foreach ($conversations as $conv) {
                $res = $updater->updateForConversation($conv, true);
                if ($res['ok']) {
                    $ok++;
                } else {
                    $failed++;
                }
            }
        });

        $this->info("Summary backfill complete: updated={$ok}, failed={$failed}");

        return self::SUCCESS;
    }
}
