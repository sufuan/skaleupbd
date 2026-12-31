<?php

namespace App\Jobs\Ai;

use App\Models\AiRule;
use App\Models\KnowledgeEntry;
use App\Models\Policy;
use App\Models\Product;
use App\Services\Ai\Pipeline\KnowledgeIndexer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reindexes a single seller knowledge source (or a full shop) into
 * `knowledge_chunks` asynchronously on save. Embeddings run in the job with
 * automatic fallback to lexical-only chunks on failure.
 */
class ReindexSellerKnowledgeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $uniqueFor = 60;

    public function __construct(
        public readonly int $businessId,
        public readonly ?string $sourceType = null,
        public readonly ?int $sourceId = null,
        public readonly bool $withEmbeddings = true,
    ) {}

    public function uniqueId(): string
    {
        return "ai-reindex-{$this->businessId}-".($this->sourceType ?: 'all').'-'.($this->sourceId ?? 0);
    }

    public function handle(KnowledgeIndexer $indexer): void
    {
        if ($this->sourceType === null) {
            $indexer->reindexBusiness($this->businessId, $this->withEmbeddings);

            return;
        }

        if ($this->sourceId === null) {
            return;
        }

        match ($this->sourceType) {
            'product' => ($m = Product::where('business_id', $this->businessId)->find($this->sourceId))
                ? $indexer->indexProduct($m, $this->withEmbeddings)
                : $indexer->deleteSourceChunks($this->businessId, 'product', $this->sourceId),
            'knowledge_entry' => ($m = KnowledgeEntry::where('business_id', $this->businessId)->find($this->sourceId))
                ? $indexer->indexKnowledgeEntry($m, $this->withEmbeddings)
                : $indexer->deleteSourceChunks($this->businessId, 'knowledge_entry', $this->sourceId),
            'policy' => ($m = Policy::forBusiness($this->businessId)->find($this->sourceId))
                ? $indexer->indexPolicy($m, $this->withEmbeddings)
                : $indexer->deleteSourceChunks($this->businessId, 'policy', $this->sourceId),
            'rule' => ($m = AiRule::where('business_id', $this->businessId)->find($this->sourceId))
                ? $indexer->indexRule($m, $this->withEmbeddings)
                : $indexer->deleteSourceChunks($this->businessId, 'rule', $this->sourceId),
            'training' => $indexer->indexTraining($this->businessId, $this->withEmbeddings),
            default => null,
        };
    }
}
