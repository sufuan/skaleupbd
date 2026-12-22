<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\Ai\Pipeline\KnowledgeIndexer;
use App\Services\Ai\SchemaGuard;
use Illuminate\Console\Command;

/**
 * Idempotent knowledge chunk & embedding backfill command.
 * Always prints a cost estimate before any embedding call and requires explicit
 * operator confirmation when --with-embeddings is requested.
 */
class BackfillAiKnowledge extends Command
{
    protected $signature = 'ai:backfill-knowledge
        {--dry-run : Show chunk & embedding cost estimate without writing}
        {--business= : Limit backfill to a single business_id}
        {--with-embeddings : Also compute vector embeddings (paid API call; requires confirmation)}
        {--force : Skip interactive confirmation prompt}';

    protected $description = 'Backfill seller products, knowledge entries, policies, and rules into knowledge_chunks';

    public function handle(KnowledgeIndexer $indexer): int
    {
        if (! SchemaGuard::hasTable('knowledge_chunks')) {
            $this->error('knowledge_chunks table does not exist yet. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $bizOpt = $this->option('business');
        $businessId = ($bizOpt !== null && $bizOpt !== '') ? (int) $bizOpt : null;
        if ($businessId !== null && ! Business::whereKey($businessId)->exists()) {
            $this->error("Business #{$businessId} not found.");

            return self::FAILURE;
        }

        $withEmbeddings = (bool) $this->option('with-embeddings');
        $dryRun = (bool) $this->option('dry-run');

        $estimate = $indexer->estimateBackfill($businessId);
        $this->info('AI Knowledge Backfill Estimate');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Businesses', $estimate['businesses']],
                ['Source records', $estimate['sources']],
                ['Estimated chunks', $estimate['estimated_chunks']],
                ['Estimated tokens', $estimate['estimated_tokens']],
                ['Embedding model', $estimate['embedding_model']],
                ['Mode', $withEmbeddings ? 'Lexical + Embeddings (PAID)' : 'Lexical only (FREE)'],
                ['Est. embedding cost (USD)', $withEmbeddings ? '$'.number_format($estimate['estimated_cost_usd'], 6) : '$0.000000'],
                ['Est. embedding cost (BDT)', $withEmbeddings ? number_format($estimate['estimated_cost_bdt'], 4).' BDT' : '0.0000 BDT'],
            ]
        );

        if ($dryRun) {
            $this->info('[DRY-RUN] No chunks written and no API calls made.');

            return self::SUCCESS;
        }

        if ($withEmbeddings && ! $this->option('force')) {
            if (! $this->confirm('Proceed with PAID embedding API calls?')) {
                $this->warn('Aborted by operator.');

                return self::SUCCESS;
            }
        }

        $bizIds = $businessId !== null
            ? [$businessId]
            : Business::pluck('id')->map(fn ($id) => (int) $id)->all();

        $totals = ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        foreach ($bizIds as $bid) {
            $res = $indexer->reindexBusiness($bid, $withEmbeddings);
            foreach ($totals as $k => $v) {
                $totals[$k] += $res[$k];
            }
        }

        $this->info(sprintf(
            'Backfill complete: written=%d, unchanged=%d, embeddings=%d, embed_failed=%d',
            $totals['chunks_written'],
            $totals['chunks_unchanged'],
            $totals['embeddings_computed'],
            $totals['embeddings_failed'],
        ));

        return self::SUCCESS;
    }
}
