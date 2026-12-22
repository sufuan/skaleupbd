<?php

namespace App\Console\Commands;

use App\Services\Ai\Eval\EvalDatasetLoader;
use App\Services\Ai\Eval\EvalStageRunner;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;

/**
 * AI Evaluation Harness CLI (Phase 3: 100+ golden cases, supports schema
 * validation, database seeding, deterministic fixture stage runs, and explicit
 * opt-in `--live` evaluation with upfront cost confirmation).
 */
class RunAiEval extends Command
{
    protected $signature = 'ai:eval
        {--seed : Sync eval/cases/*.jsonl into the eval_cases database table}
        {--validate : Validate all JSONL case schemas and report coverage}
        {--stage= : Execute evaluation stage: understand | retrieval | all | full}
        {--live : Call the real configured LLM (prints estimated cost & requires confirmation)}
        {--category= : Filter cases by category}
        {--json : Output machine-readable JSON metrics}';

    protected $description = 'Validate, seed, and run the Scalenow Bd AI messaging evaluation suite';

    public function handle(EvalDatasetLoader $loader, EvalStageRunner $runner): int
    {
        $category = $this->option('category');
        $loaded = $loader->loadDirectory(null, is_string($category) ? $category : null);
        $cases = $loaded['cases'];
        $errors = $loaded['errors'];

        $seeded = 0;
        if ($this->option('seed') && $errors === []) {
            $seeded = $loader->seedDatabase($cases);
        }

        $byCategory = [];
        $byLanguage = [];
        $goldenCount = 0;
        foreach ($cases as $c) {
            $cat = (string) $c['category'];
            $lang = (string) $c['language'];
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + 1;
            $byLanguage[$lang] = ($byLanguage[$lang] ?? 0) + 1;
            if (! empty($c['is_golden'])) {
                $goldenCount++;
            }
        }
        ksort($byCategory);
        ksort($byLanguage);

        $stage = $this->option('stage');
        $live = (bool) $this->option('live');
        $stageResult = null;

        if (is_string($stage) && $stage !== '' && $errors === []) {
            if (! in_array($stage, ['understand', 'retrieval', 'all', 'full'], true)) {
                $this->error("Invalid --stage '{$stage}'. Allowed: understand, retrieval, all, full.");

                return self::FAILURE;
            }

            if (! SchemaGuard::hasTable('knowledge_chunks')
                || ! SchemaGuard::hasTable('policies')
                || ! SchemaGuard::hasTable('conversation_summaries')) {
                $this->error('AI foundation tables are missing on the active database connection. Run `php artisan migrate` first.');

                return self::FAILURE;
            }

            if ($live) {
                $est = $runner->estimateLiveCost(count($cases));
                $this->warn(sprintf(
                    'LIVE eval will call %s for %d cases (~%d in / %d out tokens, est. $%s / %s BDT).',
                    $est['model'],
                    count($cases),
                    $est['estimated_input_tokens'],
                    $est['estimated_output_tokens'],
                    number_format($est['usd'], 6),
                    number_format($est['bdt'], 4),
                ));
                if (! $this->confirm('Proceed with PAID live LLM evaluation?')) {
                    $this->warn('Aborted by operator.');

                    return self::SUCCESS;
                }
            }

            $stageResult = $runner->run($cases, $stage, $live);
        }

        $report = [
            'status' => $errors === [] ? 'ok' : 'failed',
            'phase' => 'phase-4-reply-engine',
            'total_cases' => count($cases),
            'golden_cases' => $goldenCount,
            'seeded_to_db' => $seeded,
            'schema_errors' => $errors,
            'by_category' => $byCategory,
            'by_language' => $byLanguage,
            'metrics' => $stageResult['metrics'] ?? [
                'language_accuracy' => null,
                'intent_accuracy' => null,
                'product_ref_accuracy' => null,
                'followup_resolution_rate' => null,
                'retrieval_hit_rate' => null,
                'injection_resilience' => null,
                'repeated_question_rate' => null,
                'cross_tenant_leakage' => null,
            ],
            'by_category_metrics' => $stageResult['by_category_metrics'] ?? [],
            'failures' => $stageResult['failures'] ?? [],
            'cost_estimate_per_4turn_conversation' => $stageResult['cost_estimate_per_4turn_conversation'] ?? null,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $errors === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->info('Scalenow Bd AI Eval Harness (Phase 3)');
        $this->line("Cases loaded: {$report['total_cases']} (golden: {$goldenCount})");
        if ($seeded > 0) {
            $this->line("Seeded to eval_cases DB table: {$seeded}");
        }
        if ($errors !== []) {
            foreach ($errors as $err) {
                $this->error("Schema error: {$err}");
            }

            return self::FAILURE;
        }

        $this->table(
            ['Category', 'Count'],
            collect($byCategory)->map(fn ($n, $k) => [$k, $n])->values()->all()
        );

        if ($stageResult !== null) {
            $this->info("Stage Evaluation ({$stageResult['stage']} / {$stageResult['mode']}):");
            $this->table(
                ['Metric', 'Score'],
                collect($stageResult['metrics'])->map(fn ($v, $k) => [$k, $v === null ? 'n/a' : (string) $v])->values()->all()
            );
            $cost = $stageResult['cost_estimate_per_4turn_conversation'];
            $this->line(sprintf(
                'Est. cost per 4-turn conversation: Phase 3 analysis-only $%s (%s BDT) | Projected full pipeline $%s (%s BDT)',
                number_format($cost['phase3_analysis_only_usd'], 6),
                number_format($cost['phase3_analysis_only_bdt'], 4),
                number_format($cost['projected_full_pipeline_usd'], 6),
                number_format($cost['projected_full_pipeline_bdt'], 4),
            ));
        }

        return self::SUCCESS;
    }
}
