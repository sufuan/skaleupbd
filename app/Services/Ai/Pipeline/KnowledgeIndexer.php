<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiRule;
use App\Models\Business;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\Policy;
use App\Models\Product;
use App\Services\Ai\AiConfigService;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\UsageMeterService;
use Illuminate\Support\Facades\Log;

/**
 * Indexes seller Products, KnowledgeEntries (BOTH title AND body!), Policies,
 * and active AiRules into tenant-scoped `knowledge_chunks`.
 *
 * - Normalizes `search_text` with MessageNormalizer so Bangla, Banglish, and
 *   common typos match reliably.
 * - Computes embeddings ONLY on save/explicit backfill using the SINGLE
 *   admin-configured `embedding_model`, with automatic lexical-only fallback on
 *   any API or budget failure.
 */
class KnowledgeIndexer
{
    private const MAX_CHUNK_CHARS = 1200;

    public function __construct(
        private readonly MessageNormalizer $normalizer,
        private readonly LLMClient $llm,
        private readonly AiConfigService $aiConfig,
        private readonly UsageMeterService $usage,
    ) {}

    /**
     * Reindex every indexable source for one business.
     *
     * @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int}
     */
    public function reindexBusiness(int $businessId, bool $withEmbeddings = true): array
    {
        if (! SchemaGuard::hasTable('knowledge_chunks')) {
            return ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        }

        $stats = ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];

        Product::where('business_id', $businessId)->where('is_active', true)->with('variants')->chunkById(50, function ($products) use (&$stats, $withEmbeddings) {
            foreach ($products as $product) {
                $r = $this->indexProduct($product, $withEmbeddings);
                $this->mergeStats($stats, $r);
            }
        });

        KnowledgeEntry::where('business_id', $businessId)->chunkById(50, function ($entries) use (&$stats, $withEmbeddings) {
            foreach ($entries as $entry) {
                $r = $this->indexKnowledgeEntry($entry, $withEmbeddings);
                $this->mergeStats($stats, $r);
            }
        });

        if (SchemaGuard::hasTable('policies')) {
            Policy::forBusiness($businessId)->where('is_active', true)->chunkById(50, function ($policies) use (&$stats, $withEmbeddings) {
                foreach ($policies as $policy) {
                    $r = $this->indexPolicy($policy, $withEmbeddings);
                    $this->mergeStats($stats, $r);
                }
            });
        }

        AiRule::where('business_id', $businessId)
            ->where('active', true)
            ->whereNotNull('reply_template')
            ->chunkById(50, function ($rules) use (&$stats, $withEmbeddings) {
                foreach ($rules as $rule) {
                    $r = $this->indexRule($rule, $withEmbeddings);
                    $this->mergeStats($stats, $r);
                }
            });

        $rTraining = $this->indexTraining($businessId, $withEmbeddings);
        $this->mergeStats($stats, $rTraining);

        return $stats;
    }

    /**
     * Index seller AI Training & Shop Rules (`ai.{biz}.training`) into knowledge_chunks.
     *
     * @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int}
     */
    public function indexTraining(int $businessId, bool $withEmbeddings = true): array
    {
        $block = trim(app(BrainRuleEngine::class)->formatTrainingPromptBlock($businessId));
        if ($block === '') {
            $this->deleteSourceChunks($businessId, 'training', $businessId);

            return ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        }

        return $this->syncSourceChunks($businessId, 'training', $businessId, 'Shop Rules & AI Training', $block, $withEmbeddings);
    }

    /** @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int} */
    public function indexProduct(Product $product, bool $withEmbeddings = true): array
    {
        $biz = (int) $product->business_id;
        $variants = $product->relationLoaded('variants') ? $product->variants : $product->variants()->get();
        $variantText = $variants->map(fn ($v) => trim((string) $v->name).($v->sku ? " (SKU {$v->sku})" : ''))->filter()->implode(', ');

        $body = implode("\n", array_filter([
            'Product: '.trim((string) $product->name),
            $product->sku ? 'SKU: '.$product->sku : null,
            $product->barcode ? 'Barcode: '.$product->barcode : null,
            $product->aliases ? 'Aliases: '.$product->aliases : null,
            $variantText !== '' ? 'Variants: '.$variantText : null,
            $product->short_description ? 'Summary: '.trim((string) $product->short_description) : null,
            $product->long_description ? 'Details: '.trim((string) $product->long_description) : null,
            $product->warranty_policy ? 'Warranty: '.trim((string) $product->warranty_policy) : null,
            $product->shipping_note ? 'Shipping Note: '.trim((string) $product->shipping_note) : null,
        ]));

        return $this->syncSourceChunks($biz, 'product', (int) $product->id, (string) $product->name, $body, $withEmbeddings);
    }

    /**
     * Indexes BOTH title AND body of a KnowledgeEntry (fixes legacy title-only bug!).
     *
     * @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int}
     */
    public function indexKnowledgeEntry(KnowledgeEntry $entry, bool $withEmbeddings = true): array
    {
        $title = trim((string) $entry->title);
        $body = trim((string) $entry->body);
        $full = trim($title."\n".$body);

        return $this->syncSourceChunks((int) $entry->business_id, 'knowledge_entry', (int) $entry->id, $title ?: 'Knowledge', $full, $withEmbeddings);
    }

    /** @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int} */
    public function indexPolicy(Policy $policy, bool $withEmbeddings = true): array
    {
        if (! $policy->is_active) {
            $this->deleteSourceChunks((int) $policy->business_id, 'policy', (int) $policy->id);

            return ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        }
        $title = "[{$policy->type}] ".trim((string) $policy->title);
        $full = trim($title."\n".(string) $policy->content);

        return $this->syncSourceChunks((int) $policy->business_id, 'policy', (int) $policy->id, $title, $full, $withEmbeddings);
    }

    /** @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int} */
    public function indexRule(AiRule $rule, bool $withEmbeddings = true): array
    {
        if (! $rule->active || trim((string) $rule->reply_template) === '') {
            $this->deleteSourceChunks((int) $rule->business_id, 'rule', (int) $rule->id);

            return ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        }
        $title = trim((string) $rule->name);
        $full = trim("Rule: {$title}\nKeywords: ".(string) $rule->match_text."\nGuidance: ".(string) $rule->reply_template);

        return $this->syncSourceChunks((int) $rule->business_id, 'rule', (int) $rule->id, $title ?: 'Rule', $full, $withEmbeddings);
    }

    public function deleteSourceChunks(int $businessId, string $sourceType, int $sourceId): void
    {
        if (! SchemaGuard::hasTable('knowledge_chunks')) {
            return;
        }
        KnowledgeChunk::forBusiness($businessId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->delete();
    }

    /**
     * Estimate how many chunks & approximate embedding cost a backfill would incur.
     *
     * @return array{businesses: int, sources: int, estimated_chunks: int, estimated_tokens: int, embedding_model: string, estimated_cost_usd: float, estimated_cost_bdt: float}
     */
    public function estimateBackfill(?int $businessId = null): array
    {
        $bizIds = $businessId !== null
            ? [$businessId]
            : Business::pluck('id')->map(fn ($id) => (int) $id)->all();

        $sources = 0;
        $chunks = 0;
        $tokens = 0;

        foreach ($bizIds as $bid) {
            $pCount = Product::where('business_id', $bid)->count();
            $kCount = KnowledgeEntry::where('business_id', $bid)->count();
            $polCount = SchemaGuard::hasTable('policies') ? Policy::forBusiness($bid)->where('is_active', true)->count() : 0;
            $rCount = AiRule::where('business_id', $bid)->where('active', true)->whereNotNull('reply_template')->count();

            $sources += ($pCount + $kCount + $polCount + $rCount);
            $chunks += ($pCount + $kCount + $polCount + $rCount);
            $tokens += ($pCount * 140) + ($kCount * 180) + ($polCount * 160) + ($rCount * 80);
        }

        // Standard embedding pricing ~ $0.02 - $0.15 per 1M tokens (conservative estimate $0.15/1M).
        $usd = round(($tokens / 1_000_000) * 0.15, 6);
        $bdt = round($usd * $this->aiConfig->usdToBdt(), 4);

        return [
            'businesses' => count($bizIds),
            'sources' => $sources,
            'estimated_chunks' => $chunks,
            'estimated_tokens' => $tokens,
            'embedding_model' => $this->aiConfig->embeddingModel() ?: '(not configured - lexical only)',
            'estimated_cost_usd' => $usd,
            'estimated_cost_bdt' => $bdt,
        ];
    }

    /** @return array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int} */
    private function syncSourceChunks(
        int $businessId,
        string $sourceType,
        int $sourceId,
        string $title,
        string $fullText,
        bool $withEmbeddings,
    ): array {
        $stats = ['chunks_written' => 0, 'chunks_unchanged' => 0, 'embeddings_computed' => 0, 'embeddings_failed' => 0];
        if (! SchemaGuard::hasTable('knowledge_chunks')) {
            return $stats;
        }

        $pieces = $this->splitText($fullText);
        if ($pieces === []) {
            $this->deleteSourceChunks($businessId, $sourceType, $sourceId);

            return $stats;
        }

        $embedModel = $this->aiConfig->embeddingModel();
        $canEmbed = $withEmbeddings && $embedModel !== '';

        // Remove stale trailing chunks if the document got shorter.
        KnowledgeChunk::forBusiness($businessId)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('chunk_index', '>=', count($pieces))
            ->delete();

        foreach ($pieces as $idx => $piece) {
            $searchText = trim($title.' '.$piece.' '.$this->normalizer->normalizeText($title.' '.$piece));
            $hash = hash('sha256', $title.'|'.$piece);
            $tokenCount = max(1, (int) ceil(mb_strlen($piece, 'UTF-8') / 3.5));

            $existing = KnowledgeChunk::forBusiness($businessId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('chunk_index', $idx)
                ->first();

            // Skip re-embedding unchanged chunks that already carry an embedding for the canonical model.
            if ($existing
                && $existing->content_hash === $hash
                && (! $canEmbed || ($existing->embedding_model === $embedModel && ! empty($existing->embedding_json)))) {
                $stats['chunks_unchanged']++;

                continue;
            }

            $embeddingVec = null;
            $storedModel = null;
            if ($canEmbed) {
                $budget = $this->usage->checkBudget($businessId);
                if ($budget['allowed']) {
                    try {
                        $emb = $this->llm->embedText($searchText, $businessId);
                        $this->usage->recordCall($businessId, [
                            'task_type' => 'embedding',
                            'provider' => $this->aiConfig->provider(),
                            'api_configuration_id' => $emb->apiConfigurationId,
                            'model' => $emb->model ?: $embedModel,
                            'status' => $emb->ok ? 'ok' : 'failed',
                            'error_reason' => $emb->errorReason,
                            'error_type' => $emb->errorType,
                            'input_tokens' => $tokenCount,
                            'embed_calls' => 1,
                            'latency_ms' => $emb->latencyMs,
                        ]);
                        if ($emb->ok && $emb->vector !== []) {
                            $embeddingVec = $emb->vector;
                            $storedModel = $emb->model ?: $embedModel;
                            $stats['embeddings_computed']++;
                        } else {
                            $stats['embeddings_failed']++;
                        }
                    } catch (\Throwable $e) {
                        $stats['embeddings_failed']++;
                        Log::warning('KnowledgeIndexer embedding failed; storing lexical chunk', [
                            'business_id' => $businessId,
                            'source_type' => $sourceType,
                            'source_id' => $sourceId,
                            'error_class' => get_class($e),
                        ]);
                    }
                }
            }

            KnowledgeChunk::updateOrCreate(
                [
                    'business_id' => $businessId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'chunk_index' => $idx,
                ],
                [
                    'title' => mb_substr($title, 0, 200, 'UTF-8'),
                    'content' => $piece,
                    'search_text' => $searchText,
                    'embedding_model' => $storedModel,
                    'embedding_json' => $embeddingVec,
                    'token_count' => $tokenCount,
                    'content_hash' => $hash,
                ],
            );
            $stats['chunks_written']++;
        }

        return $stats;
    }

    /** @return list<string> */
    private function splitText(string $text): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return [];
        }
        if (mb_strlen($clean, 'UTF-8') <= self::MAX_CHUNK_CHARS) {
            return [$clean];
        }

        $chunks = [];
        $paragraphs = preg_split("/\r?\n\r?\n/", $clean) ?: [$clean];
        $buffer = '';
        foreach ($paragraphs as $para) {
            $para = trim($para);
            if ($para === '') {
                continue;
            }
            if ($buffer !== '' && mb_strlen($buffer."\n\n".$para, 'UTF-8') > self::MAX_CHUNK_CHARS) {
                $chunks[] = $buffer;
                $buffer = $para;
            } else {
                $buffer = $buffer === '' ? $para : $buffer."\n\n".$para;
            }
        }
        if ($buffer !== '') {
            $chunks[] = $buffer;
        }

        return $chunks;
    }

    /**
     * @param  array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int}  $target
     * @param  array{chunks_written: int, chunks_unchanged: int, embeddings_computed: int, embeddings_failed: int}  $delta
     */
    private function mergeStats(array &$target, array $delta): void
    {
        foreach ($delta as $k => $v) {
            $target[$k] = ($target[$k] ?? 0) + $v;
        }
    }
}
