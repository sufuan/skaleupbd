<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\KnowledgeChunk;
use App\Models\Product;
use App\Services\Ai\AiConfigService;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\UsageMeterService;
use Illuminate\Support\Facades\DB;

/**
 * Step 6 of the AI-first pipeline: HybridRetriever.
 *
 * Combines three configurable weighted signals strictly scoped to one seller:
 *   1. Exact signal: post-to-product context_sources, exact SKU / barcode / alias
 *      matches, and already-discussed products in the conversation.
 *   2. Lexical signal (dual-path for Bangla + Banglish per Phase 3 Step 0):
 *      - Normalized-token matching across BOTH title AND body (with Bangla suffix
 *        stripping and config/ai_banglish.php canonical expansion).
 *      - Optional MySQL FULLTEXT MATCH(search_text) AGAINST(... IN BOOLEAN MODE)
 *        boost for >=3 char Latin/Banglish tokens when running on MySQL.
 *   3. Semantic signal: cosine similarity in PHP over seller's
 *      knowledge_chunks.embedding_json using the single admin embedding model.
 *
 * Caps output at ~800 tokens (configurable) and ALWAYS preserves discussed products.
 */
class HybridRetriever
{
    public function __construct(
        private readonly MessageNormalizer $normalizer,
        private readonly LLMClient $llm,
        private readonly AiConfigService $aiConfig,
        private readonly UsageMeterService $usage,
    ) {}

    /**
     * @param  array<string, mixed>|null  $understanding
     * @return array{
     *     chunks: list<array<string, mixed>>,
     *     retrieved_ids: list<array{id: int, source_type: string, source_id: ?int, score: float}>,
     *     discussed_product_ids: list<int>,
     *     total_tokens: int,
     *     semantic_used: bool
     * }
     */
    public function retrieve(
        int $businessId,
        string $queryText,
        ?Conversation $conversation = null,
        ?array $understanding = null,
        bool $allowSemantic = true,
    ): array {
        if (! SchemaGuard::hasTable('knowledge_chunks')) {
            return [
                'chunks' => [],
                'retrieved_ids' => [],
                'discussed_product_ids' => [],
                'total_tokens' => 0,
                'semantic_used' => false,
            ];
        }

        $weights = (array) config('ai_retrieval.retrieval.weights', [
            'exact' => 0.45,
            'lexical' => 0.35,
            'semantic' => 0.20,
        ]);
        $maxTokens = (int) config('ai_retrieval.retrieval.max_tokens', 800);
        $topK = (int) config('ai_retrieval.retrieval.top_k', 8);

        $discussedProductIds = $this->collectDiscussedProductIds($businessId, $conversation, $understanding);
        $exactProductIds = $this->findExactProductMatches($businessId, $queryText, $understanding);
        $priorityProductIds = array_values(array_unique(array_merge($discussedProductIds, $exactProductIds)));

        $queryTerms = $this->buildQueryTokens($queryText, $understanding);

        // Fetch seller's chunks (strict tenant isolation: always business_id = $businessId).
        $chunks = KnowledgeChunk::forBusiness($businessId)->get();
        if ($chunks->isEmpty()) {
            return [
                'chunks' => [],
                'retrieved_ids' => [],
                'discussed_product_ids' => $discussedProductIds,
                'total_tokens' => 0,
                'semantic_used' => false,
            ];
        }

        // Optional MySQL FULLTEXT boost for >=3-char Latin/Banglish terms.
        $ftBoostIds = $this->mysqlFulltextMatches($businessId, $queryTerms);

        // Optional semantic query embedding (only when chunks carry embeddings for the canonical model).
        $queryVector = null;
        $embedModel = $this->aiConfig->embeddingModel();
        $hasEmbeddings = $allowSemantic && $embedModel !== '' && $chunks->contains(
            fn (KnowledgeChunk $c) => $c->embedding_model === $embedModel && is_array($c->embedding_json) && $c->embedding_json !== []
        );

        if ($hasEmbeddings && trim($queryText) !== '') {
            $budget = $this->usage->checkBudget($businessId, $conversation?->id);
            if ($budget['allowed']) {
                $emb = $this->llm->embedText($this->normalizer->normalizeText($queryText) ?: $queryText, $businessId);
                $this->usage->recordCall($businessId, [
                    'conversation_id' => $conversation?->id,
                    'task_type' => 'embedding_query',
                    'provider' => $this->aiConfig->provider(),
                    'api_configuration_id' => $emb->apiConfigurationId,
                    'model' => $emb->model ?: $embedModel,
                    'status' => $emb->ok ? 'ok' : 'failed',
                    'error_reason' => $emb->errorReason,
                    'error_type' => $emb->errorType,
                    'embed_calls' => 1,
                    'latency_ms' => $emb->latencyMs,
                ]);
                if ($emb->ok && $emb->vector !== []) {
                    $queryVector = $emb->vector;
                }
            }
        }

        $scored = [];
        foreach ($chunks as $chunk) {
            // 1. Exact signal
            $exactScore = 0.0;
            if ($chunk->source_type === 'product' && $chunk->source_id !== null) {
                if (in_array((int) $chunk->source_id, $exactProductIds, true)) {
                    $exactScore = 1.0;
                } elseif (in_array((int) $chunk->source_id, $discussedProductIds, true)) {
                    $exactScore = 0.85;
                }
            }

            // 2. Lexical signal (normalized token overlap across BOTH title AND body + MySQL FT boost)
            $lexicalScore = $this->lexicalScore($queryTerms, (string) $chunk->search_text);
            if (isset($ftBoostIds[$chunk->id])) {
                $lexicalScore = min(1.0, $lexicalScore + 0.25);
            }

            // 3. Semantic signal (cosine similarity in PHP, same seller & same embedding model)
            $semanticScore = 0.0;
            if ($queryVector !== null && $chunk->embedding_model === $embedModel && is_array($chunk->embedding_json) && $chunk->embedding_json !== []) {
                $semanticScore = max(0.0, $this->cosineSimilarity($queryVector, $chunk->embedding_json));
            }

            // Re-normalize weights when semantic embeddings are unavailable so lexical+exact stay well-scaled.
            $wExact = (float) ($weights['exact'] ?? 0.45);
            $wLex = (float) ($weights['lexical'] ?? 0.35);
            $wSem = $queryVector !== null ? (float) ($weights['semantic'] ?? 0.20) : 0.0;
            $wSum = max(0.0001, $wExact + $wLex + $wSem);

            $combined = (($exactScore * $wExact) + ($lexicalScore * $wLex) + ($semanticScore * $wSem)) / $wSum;

            $isDiscussedProduct = $chunk->source_type === 'product'
                && $chunk->source_id !== null
                && in_array((int) $chunk->source_id, $priorityProductIds, true);

            if ($combined <= 0.01 && ! $isDiscussedProduct) {
                continue;
            }

            $scored[] = [
                'chunk' => $chunk,
                'score' => round($combined, 4),
                'exact' => round($exactScore, 4),
                'lexical' => round($lexicalScore, 4),
                'semantic' => round($semanticScore, 4),
                'priority' => $isDiscussedProduct,
            ];
        }

        // Always prioritize discussed/exact products first, then highest combined score.
        usort($scored, function ($a, $b) {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] <=> $a['priority'];
            }

            return $b['score'] <=> $a['score'];
        });

        $selected = [];
        $retrievedIds = [];
        $usedTokens = 0;

        foreach ($scored as $item) {
            if (count($selected) >= $topK) {
                break;
            }
            /** @var KnowledgeChunk $c */
            $c = $item['chunk'];
            $toks = max(1, (int) ($c->token_count ?: ceil(mb_strlen((string) $c->content, 'UTF-8') / 3.5)));

            // Always include at least the first discussed/exact product chunk even if slightly tight.
            if ($usedTokens + $toks > $maxTokens && $selected !== [] && ! ($item['priority'] && $usedTokens < $maxTokens)) {
                continue;
            }

            $usedTokens += $toks;
            $selected[] = [
                'id' => (int) $c->id,
                'source_type' => (string) $c->source_type,
                'source_id' => $c->source_id !== null ? (int) $c->source_id : null,
                'title' => (string) $c->title,
                'content' => (string) $c->content,
                'score' => $item['score'],
                'signals' => [
                    'exact' => $item['exact'],
                    'lexical' => $item['lexical'],
                    'semantic' => $item['semantic'],
                ],
                'token_count' => $toks,
            ];
            $retrievedIds[] = [
                'id' => (int) $c->id,
                'source_type' => (string) $c->source_type,
                'source_id' => $c->source_id !== null ? (int) $c->source_id : null,
                'score' => $item['score'],
            ];
        }

        return [
            'chunks' => $selected,
            'retrieved_ids' => $retrievedIds,
            'discussed_product_ids' => $discussedProductIds,
            'total_tokens' => $usedTokens,
            'semantic_used' => $queryVector !== null,
        ];
    }

    /**
     * Tokenize Bangla + Banglish + English text, stripping common Bangla suffixes
     * and expanding editable Banglish synonyms.
     *
     * @param  array<string, mixed>|null  $understanding
     * @return list<string>
     */
    public function buildQueryTokens(string $queryText, ?array $understanding = null): array
    {
        $parts = [$queryText];
        if (is_array($understanding)) {
            if (! empty($understanding['normalized_text'])) {
                $parts[] = (string) $understanding['normalized_text'];
            }
            foreach ((array) ($understanding['product_refs'] ?? []) as $ref) {
                if (is_array($ref) && ! empty($ref['text'])) {
                    $parts[] = (string) $ref['text'];
                }
            }
            foreach ((array) ($understanding['intents'] ?? []) as $intent) {
                $parts[] = str_replace('_', ' ', (string) $intent);
            }
        }

        $combined = implode(' ', $parts);
        $normalized = $this->normalizer->normalizeText($combined);

        return $this->tokenize($combined.' '.$normalized);
    }

    /** @return list<string> */
    public function tokenize(string $text): array
    {
        $lower = mb_strtolower($text, 'UTF-8');
        // Include \p{M} so Bengali vowel signs & virama stay attached to their base letters.
        $rawTokens = preg_split('/[^\p{L}\p{M}\p{N}\-]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $suffixes = (array) config('ai_banglish.bangla_suffixes', []);
        $aliases = (array) config('ai_banglish.token_aliases', []);
        $stop = ['the', 'and', 'for', 'are', 'you', 'this', 'that', 'with', 'have', 'কি', 'কী', 'এর', 'আর', 'একটা', 'একটি'];

        $tokens = [];
        foreach ($rawTokens as $tok) {
            if (mb_strlen($tok, 'UTF-8') < 2 || in_array($tok, $stop, true)) {
                continue;
            }
            $tokens[] = $tok;
            if (isset($aliases[$tok])) {
                $tokens[] = (string) $aliases[$tok];
            }
            foreach ($suffixes as $suf) {
                if (str_ends_with($tok, $suf) && mb_strlen($tok, 'UTF-8') > mb_strlen($suf, 'UTF-8') + 1) {
                    $stem = mb_substr($tok, 0, mb_strlen($tok, 'UTF-8') - mb_strlen($suf, 'UTF-8'), 'UTF-8');
                    $tokens[] = $stem;
                    if (isset($aliases[$stem])) {
                        $tokens[] = (string) $aliases[$stem];
                    }
                    break;
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    /** @param list<string> $queryTokens */
    private function lexicalScore(array $queryTokens, string $searchText): float
    {
        if ($queryTokens === [] || trim($searchText) === '') {
            return 0.0;
        }
        $haystack = mb_strtolower($searchText, 'UTF-8');
        $docTokens = array_flip($this->tokenize($haystack));

        $hits = 0.0;
        foreach ($queryTokens as $qt) {
            if (isset($docTokens[$qt])) {
                $hits += 1.0;
            } elseif (mb_strlen($qt, 'UTF-8') >= 3 && str_contains($haystack, $qt)) {
                $hits += 0.65;
            }
        }

        return min(1.0, $hits / max(1, min(6, count($queryTokens))));
    }

    /**
     * @param  list<string>  $queryTokens
     * @return array<int, true>
     */
    private function mysqlFulltextMatches(int $businessId, array $queryTokens): array
    {
        if (DB::getDriverName() !== 'mysql') {
            return [];
        }
        $asciiTerms = array_values(array_filter($queryTokens, fn ($t) => preg_match('/^[a-z0-9]{3,}$/', $t) === 1));
        if ($asciiTerms === []) {
            return [];
        }
        $booleanQuery = implode(' ', array_map(fn ($t) => $t.'*', array_slice($asciiTerms, 0, 8)));

        try {
            $ids = KnowledgeChunk::forBusiness($businessId)
                ->whereRaw('MATCH(search_text) AGAINST(? IN BOOLEAN MODE)', [$booleanQuery])
                ->limit(25)
                ->pluck('id')
                ->all();

            return array_fill_keys(array_map('intval', $ids), true);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>|null  $understanding
     * @return list<int>
     */
    private function collectDiscussedProductIds(int $businessId, ?Conversation $conversation, ?array $understanding): array
    {
        $ids = [];

        // Phase 4 A2: When the deterministic ProductResolver already ran for this turn,
        // trust ONLY its verified candidate list! Never let stale conversation.product_id
        // or stale summary products_discussed hijack an explicit/ambiguous/post/image turn.
        if (is_array($understanding) && array_key_exists('product_resolution_source', $understanding)) {
            foreach ((array) ($understanding['candidate_product_ids'] ?? []) as $cid) {
                if (is_numeric($cid) && (int) $cid > 0) {
                    $ids[] = (int) $cid;
                }
            }
            if (! empty($understanding['resolved_product_id']) && is_numeric($understanding['resolved_product_id'])) {
                $ids[] = (int) $understanding['resolved_product_id'];
            }

            $ids = array_values(array_unique($ids));
            if ($ids === []) {
                return [];
            }

            return Product::where('business_id', $businessId)
                ->whereIn('id', $ids)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if ($conversation && $conversation->product_id) {
            $ids[] = (int) $conversation->product_id;
        }

        if ($conversation && SchemaGuard::hasTable('context_sources')) {
            $srcIds = ContextSource::forBusiness($businessId)
                ->where('conversation_id', $conversation->id)
                ->whereNotNull('product_id')
                ->latest('id')
                ->limit(5)
                ->pluck('product_id')
                ->all();
            foreach ($srcIds as $id) {
                $ids[] = (int) $id;
            }
        }

        if ($conversation && SchemaGuard::hasTable('conversation_summaries')) {
            $summary = ConversationSummary::forBusiness($businessId)
                ->where('conversation_id', $conversation->id)
                ->first();
            $data = (array) ($summary?->summary_json_enc ?? []);
            foreach ((array) ($data['products_discussed'] ?? []) as $p) {
                if (is_array($p) && ! empty($p['id']) && is_numeric($p['id'])) {
                    $ids[] = (int) $p['id'];
                }
            }
        }

        if (is_array($understanding)) {
            foreach ((array) ($understanding['product_refs'] ?? []) as $ref) {
                if (is_array($ref) && ! empty($ref['product_id']) && is_numeric($ref['product_id'])) {
                    $ids[] = (int) $ref['product_id'];
                }
            }
        }

        $ids = array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        // Enforce strict tenant ownership — never leak another business's product ID.
        return Product::where('business_id', $businessId)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Match exact SKU, barcode, or seller-configured alias for this business.
     *
     * @param  array<string, mixed>|null  $understanding
     * @return list<int>
     */
    private function findExactProductMatches(int $businessId, string $queryText, ?array $understanding): array
    {
        $haystack = mb_strtolower($queryText.' '.(string) ($understanding['normalized_text'] ?? ''), 'UTF-8');
        if (trim($haystack) === '') {
            return [];
        }

        $matched = [];
        $products = Product::where('business_id', $businessId)
            ->get(['id', 'name', 'sku', 'barcode', 'aliases']);

        foreach ($products as $p) {
            foreach ([$p->sku, $p->barcode] as $code) {
                $c = mb_strtolower(trim((string) $code), 'UTF-8');
                if ($c !== '' && mb_strlen($c, 'UTF-8') >= 3 && str_contains($haystack, $c)) {
                    $matched[] = (int) $p->id;

                    continue 2;
                }
            }
            $aliases = preg_split('/[,;\n]+/u', (string) $p->aliases, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($aliases as $alias) {
                $a = mb_strtolower(trim($alias), 'UTF-8');
                if ($a !== '' && mb_strlen($a, 'UTF-8') >= 3 && str_contains($haystack, $a)) {
                    $matched[] = (int) $p->id;
                    break;
                }
            }
        }

        return array_values(array_unique($matched));
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $normA += $va * $va;
            $normB += $vb * $vb;
        }
        $denom = sqrt($normA) * sqrt($normB);

        return $denom > 0.0 ? $dot / $denom : 0.0;
    }
}
