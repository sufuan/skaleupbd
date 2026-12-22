<?php

namespace App\Console\Commands;

use App\Services\Ai\Eval\EvalDatasetLoader;
use Illuminate\Console\Command;

/**
 * AI Evaluation Harness CLI (Phase 1 skeleton with 50 golden seed cases;
 * expands to live pipeline scoring in Phase 3-4 and 300+ cases in Phase 6).
 */
class RunAiEval extends Command
{
    protected $signature = 'ai:eval
        {--seed : Sync eval/cases/*.jsonl into the eval_cases database table}
        {--validate : Validate all JSONL case schemas and report coverage}
        {--category= : Filter cases by category}
        {--json : Output machine-readable JSON metrics}';

    protected $description = 'Validate, seed, and run the Scalenow Bd AI messaging evaluation suite';

    public function handle(EvalDatasetLoader $loader): int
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

        $report = [
            'status' => $errors === [] ? 'ok' : 'failed',
            'phase' => 'phase-1-harness',
            'total_cases' => count($cases),
            'golden_cases' => $goldenCount,
            'seeded_to_db' => $seeded,
            'schema_errors' => $errors,
            'by_category' => $byCategory,
            'by_language' => $byLanguage,
            // Metric slots wired for CI gates in Phase 3-4 pipeline execution:
            'metrics' => [
                'response_rate' => null,
                'intent_accuracy' => null,
                'correct_action_rate' => null,
                'hallucinated_fact_rate' => null,
                'handoff_precision' => null,
                'language_match_rate' => null,
                'context_use_accuracy' => null,
                'repeated_question_rate' => null,
                'cross_tenant_leakage' => null,
            ],
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $errors === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->info('Scalenow Bd AI Eval Harness');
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
        $this->table(
            ['Language', 'Count'],
            collect($byLanguage)->map(fn ($n, $k) => [$k, $n])->values()->all()
        );

        return self::SUCCESS;
    }
}
