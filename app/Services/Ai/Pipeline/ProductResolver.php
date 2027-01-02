<?php

namespace App\Services\Ai\Pipeline;

use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\SchemaGuard;
use Illuminate\Support\Collection;

/**
 * Phase 4 Part A2 — Deterministic ProductResolver.
 *
 * Never relies on LLM confidence for product identity. Enforces strict
 * precedence rules:
 *   1. Explicit product mention in the CURRENT message ALWAYS overrides
 *      conversation focus (name, aliases, SKU, barcode, Bangla & Banglish
 *      spellings with Levenshtein + bigram/trigram typo tolerance).
 *   2. Current-turn post/ad context_source (with mapped product_id) overrides
 *      older conversation focus. If a post is unmapped, DO NOT fall back to
 *      stale focus — require clarification.
 *   3. Current-turn image match overrides older focus. If an image had no
 *      confident match, DO NOT fall back to stale focus — require clarification.
 *   4. Recent conversation focus (product_id + recent focus_at) is used ONLY
 *      when the current message names NO product and has no post/image conflict
 *      (e.g., lone "dam?", "ache?", "XL hobe?").
 *   5. Ambiguity: if 2+ products match closely (e.g. Cotton Panjabi ids 1 & 2)
 *      or nothing matches, set resolved_product_id = null, needs_clarification = true,
 *      and emit candidate_product_ids so ReplyGenerator asks "which one?".
 */
class ProductResolver
{
    private const RECENT_FOCUS_MINUTES = 60;

    private const AMBIGUITY_MARGIN = 0.12;

    private const MIN_MATCH_SCORE = 0.52;

    /** @var list<string> */
    private const PRODUCT_DEPENDENT_INTENTS = [
        'price', 'stock', 'size_color', 'place_order', 'bargain', 'authenticity',
    ];

    /** @var list<string> */
    private const GENERIC_STOP_WORDS = [
        'price', 'dam', 'daam', 'koto', 'kto', 'taka', 'tk', 'ache', 'ase', 'available',
        'stock', 'size', 'color', 'colour', 'rong', 'delivery', 'charge', 'dhaka',
        'vai', 'vaiya', 'bhai', 'apu', 'what', 'is', 'the', 'of', 'for', 'in', 'this',
        'that', 'eta', 'oita', 'ta', 'ti', 'ki', 'nibo', 'den', 'din', 'lagbe', 'hobe',
        'please', 'pls', 'plz', 'how', 'much', 'want', 'order', 'confirm', 'are', 'you',
        'do', 'have', 'any', 'er', 'r', 'gulo', 'gula', 'to', 'ar', 'aar', 'o', 'na',
        'naki', 'kono', 'kon', 'kemon', 'dibo', 'dimu', 'rakha', 'rakhte', 'parben',
        'parbo', 'jabe', 'ekta', 'akta', 'duita', 'piece', 'pcs', 'pic', 'pice',
        'apnar', 'amar', 'amader', 'dewa', 'dite', 'nite', 'chaile', 'chai', 'korte',
        'korbo', 'koren', 'korun',
        'কত', 'দাম', 'আছে', 'কি', 'কী', 'এটা', 'ওইটা', 'ভাই', 'আপু',
        'নিব', 'চাই', 'অর্ডার', 'ডেলিভারি', 'স্টক', 'সাইজ', 'রং', 'কালার',
        'এর', 'টা', 'টি', 'গুলো', 'গুলা', 'নাকি', 'কোন', 'কেমন', 'দিব', 'দিমু',
        'রাখা', 'যাবে', 'হবে', 'লাগবে', 'একটা', 'দুইটা', 'পিস', 'নিতে', 'দিতে',
    ];

    public function __construct(private readonly MessageNormalizer $normalizer) {}

    /**
     * Resolve product deterministically for one turn.
     *
     * @param  array<string, mixed>  $turnSignals
     *                                             Keys: matched_product_id (?int), image_unmatched (bool),
     *                                             context_source_id (?int), post_unmapped (?array),
     *                                             intents (list<string>)
     * @return array{
     *     resolved_product_id: ?int,
     *     candidate_product_ids: list<int>,
     *     source: string,
     *     needs_clarification: bool,
     *     explicit_match_found: bool,
     *     scores: array<int, float>
     * }
     */
    public function resolve(
        int $businessId,
        string $currentTurnText,
        Conversation $conversation,
        array $turnSignals = [],
    ): array {
        $products = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->get(['id', 'business_id', 'name', 'sku', 'barcode', 'aliases', 'price', 'stock_qty', 'reserved_qty']);

        if ($products->isEmpty()) {
            return $this->emptyResult('catalog_empty', true);
        }

        // 1. Score explicit mentions in the CURRENT message against the shop's catalog.
        $scored = $this->scoreCatalog($currentTurnText, $products);

        if ($scored !== []) {
            $topScore = $scored[0]['score'];
            $topId = $scored[0]['id'];
            $closeCandidates = [];
            foreach ($scored as $row) {
                if (($topScore - $row['score']) <= self::AMBIGUITY_MARGIN) {
                    $closeCandidates[] = $row['id'];
                }
            }
            $scoreMap = [];
            foreach (array_slice($scored, 0, 5) as $r) {
                $scoreMap[$r['id']] = round($r['score'], 4);
            }

            if (count($closeCandidates) === 1) {
                return [
                    'resolved_product_id' => $topId,
                    'candidate_product_ids' => [$topId],
                    'source' => 'explicit_text',
                    'needs_clarification' => false,
                    'explicit_match_found' => true,
                    'scores' => $scoreMap,
                ];
            }

            // 2+ closely matching products (e.g. Cotton Panjabi ids 1 & 2) -> ask "which one?"
            return [
                'resolved_product_id' => null,
                'candidate_product_ids' => array_slice($closeCandidates, 0, 4),
                'source' => 'explicit_ambiguous',
                'needs_clarification' => true,
                'explicit_match_found' => true,
                'scores' => $scoreMap,
            ];
        }

        // 2. Current-turn post/ad context_source overrides older focus.
        if (! empty($turnSignals['post_unmapped'])) {
            return $this->emptyResult('post_unmapped', true);
        }

        $contextProductId = $this->resolveCurrentTurnContextProduct($businessId, $conversation, $turnSignals['context_source_id'] ?? null);
        if ($contextProductId !== null) {
            return [
                'resolved_product_id' => $contextProductId,
                'candidate_product_ids' => [$contextProductId],
                'source' => 'context_source',
                'needs_clarification' => false,
                'explicit_match_found' => false,
                'scores' => [$contextProductId => 1.0],
            ];
        }

        // 3. Current-turn image match (Category-First ProductVisualMatchService + pHash).
        // CRITICAL FALSE-AVAILABILITY GUARD: If ProductVisualMatchService returned NOT_FOUND (e.g. Men's Trouser
        // photo sent to a Women's Three-Piece shop!), NEVER score vision keywords or fall back to stale focus!
        $visualResult = is_array($turnSignals['image_visual_result'] ?? null) ? $turnSignals['image_visual_result'] : null;
        if ($visualResult !== null) {
            $verdict = strtoupper((string) ($visualResult['verdict'] ?? ''));
            if (in_array($verdict, ['NOT_FOUND', 'IRRELEVANT', 'BLURRY'], true)) {
                return $this->emptyResult('vision_'.strtolower($verdict), true);
            }
            if ($verdict === 'UNSURE') {
                $visCands = array_values(array_filter(
                    array_map('intval', (array) ($visualResult['candidate_ids'] ?? [])),
                    fn (int $id) => $products->contains('id', $id)
                ));

                return [
                    'resolved_product_id' => null,
                    'candidate_product_ids' => array_slice($visCands, 0, 4),
                    'source' => 'vision_similar_unsure',
                    'needs_clarification' => true,
                    'explicit_match_found' => false,
                    'scores' => [],
                ];
            }
        }

        if (! empty($turnSignals['matched_product_id'])) {
            $pid = (int) $turnSignals['matched_product_id'];
            if ($products->contains('id', $pid)) {
                return [
                    'resolved_product_id' => $pid,
                    'candidate_product_ids' => [$pid],
                    'source' => 'image_match',
                    'needs_clarification' => false,
                    'explicit_match_found' => false,
                    'scores' => [$pid => 0.95],
                ];
            }
        }
        $visionDesc = trim((string) ($turnSignals['image_description'] ?? ''));
        if ($visionDesc !== '') {
            $visionScored = $this->scoreCatalog($visionDesc, $products);
            if ($visionScored !== []) {
                $topScore = $visionScored[0]['score'];
                $topId = $visionScored[0]['id'];
                $close = [];
                foreach ($visionScored as $row) {
                    if (($topScore - $row['score']) <= self::AMBIGUITY_MARGIN) {
                        $close[] = $row['id'];
                    }
                }
                $scoreMap = [];
                foreach (array_slice($visionScored, 0, 5) as $r) {
                    $scoreMap[$r['id']] = round($r['score'], 4);
                }
                if (count($close) === 1) {
                    return [
                        'resolved_product_id' => $topId,
                        'candidate_product_ids' => [$topId],
                        'source' => 'vision_image_match',
                        'needs_clarification' => false,
                        'explicit_match_found' => true,
                        'scores' => $scoreMap,
                    ];
                }

                return [
                    'resolved_product_id' => null,
                    'candidate_product_ids' => array_slice($close, 0, 4),
                    'source' => 'vision_image_ambiguous',
                    'needs_clarification' => true,
                    'explicit_match_found' => true,
                    'scores' => $scoreMap,
                ];
            }
        }
        if (! empty($turnSignals['image_unmatched'])) {
            return $this->emptyResult('image_unmatched', true);
        }

        // 4. Recent conversation focus (used ONLY when message names no product and focus is recent).
        if ($conversation->product_id && $products->contains('id', (int) $conversation->product_id)) {
            $focusTime = $conversation->focus_at ?? $conversation->last_message_at;
            $isRecent = $focusTime !== null && $focusTime->gte(now()->subMinutes(self::RECENT_FOCUS_MINUTES));
            if ($isRecent) {
                $pid = (int) $conversation->product_id;

                return [
                    'resolved_product_id' => $pid,
                    'candidate_product_ids' => [$pid],
                    'source' => 'recent_focus',
                    'needs_clarification' => false,
                    'explicit_match_found' => false,
                    'scores' => [$pid => 0.80],
                ];
            }
        }

        // 4a. Recent conversation messages scan (last 6 messages within 60 min, newest first).
        //     Ensures newly discussed product(s) ALWAYS take precedence over stale conversation_summaries.
        //     If a recent message discusses 2+ products (multi-item order), return all of them as candidates
        //     instead of collapsing focus onto a single item!
        $recentMsgRes = $this->resolveFromRecentMessages($businessId, $conversation, $products);
        if ($recentMsgRes !== null) {
            return $recentMsgRes;
        }

        // 4b. Summary / open-order fallback when customer uses anaphora or order/variant follow-up
        //     (strictly tenant-scoped: resolved ID must exist in $products for $businessId).
        $summaryPid = $this->resolveFromConversationSummary($businessId, $conversation, $products, $currentTurnText, (array) ($turnSignals['intents'] ?? []));
        if ($summaryPid !== null) {
            return [
                'resolved_product_id' => $summaryPid,
                'candidate_product_ids' => [$summaryPid],
                'source' => 'summary_focus',
                'needs_clarification' => false,
                'explicit_match_found' => false,
                'scores' => [$summaryPid => 0.72],
            ];
        }

        // 4c. Single-product shop auto-detection (migrated from RuralAiReplyBrain commit acffc46):
        //     When a shop has ONLY ONE active product with a valid price (> 0), and the customer has
        //     a product/order/price/bargain intent (or sent no conflicting product name), resolve directly
        //     to that single product so the AI never asks "which product?" in a 1-product shop.
        $intents = (array) ($turnSignals['intents'] ?? []);
        $needsClarification = $intents === [] || array_intersect($intents, self::PRODUCT_DEPENDENT_INTENTS) !== [];
        if ($products->count() === 1 && $needsClarification) {
            /** @var Product $onlyProduct */
            $onlyProduct = $products->first();
            if ($onlyProduct && (float) $onlyProduct->price > 0) {
                $onlyId = (int) $onlyProduct->id;

                return [
                    'resolved_product_id' => $onlyId,
                    'candidate_product_ids' => [$onlyId],
                    'source' => 'single_product_shop',
                    'needs_clarification' => false,
                    'explicit_match_found' => false,
                    'scores' => [$onlyId => 0.78],
                ];
            }
        }

        // 5. Multiple-product shop and nothing matched: NEVER guess — require clarification.
        return $this->emptyResult('none', $needsClarification);
    }

    /**
     * Enforce A2 rule: drop any LLM `product_refs` ID that is NOT in the
     * resolver's verified candidate list (a wrong product's ID/price can NEVER pass).
     *
     * @param  array<string, mixed>  $understanding
     * @param  array<string, mixed>  $resolution
     * @return array<string, mixed>
     */
    public function applyToUnderstanding(array $understanding, array $resolution, int $businessId): array
    {
        $allowedIds = array_map('intval', (array) ($resolution['candidate_product_ids'] ?? []));
        $resolvedId = $resolution['resolved_product_id'] !== null ? (int) $resolution['resolved_product_id'] : null;

        // Sanitize LLM product_refs: drop any product_id outside the resolver's candidate list!
        $sanitizedRefs = [];
        foreach ((array) ($understanding['product_refs'] ?? []) as $ref) {
            if (! is_array($ref)) {
                continue;
            }
            $pid = isset($ref['product_id']) && is_numeric($ref['product_id']) ? (int) $ref['product_id'] : null;
            if ($pid !== null && ! in_array($pid, $allowedIds, true)) {
                $pid = null;
            }
            $sanitizedRefs[] = [
                'text' => (string) ($ref['text'] ?? ''),
                'product_id' => $pid,
                'confidence' => (float) ($ref['confidence'] ?? 0.5),
            ];
        }

        if ($resolvedId !== null) {
            $prodName = (string) (Product::where('business_id', $businessId)->whereKey($resolvedId)->value('name') ?? '');
            $hasId = false;
            foreach ($sanitizedRefs as &$r) {
                if ($r['product_id'] === $resolvedId) {
                    $hasId = true;
                    break;
                }
            }
            unset($r);
            if (! $hasId) {
                array_unshift($sanitizedRefs, [
                    'text' => $prodName !== '' ? $prodName : "product#{$resolvedId}",
                    'product_id' => $resolvedId,
                    'confidence' => 1.0,
                ]);
            }
        }

        $understanding['product_refs'] = $sanitizedRefs;
        $understanding['resolved_product_id'] = $resolvedId;
        $understanding['candidate_product_ids'] = $allowedIds;
        $understanding['product_resolution_source'] = (string) ($resolution['source'] ?? 'none');

        if (! empty($resolution['needs_clarification'])) {
            $intents = (array) ($understanding['intents'] ?? []);
            $needsProd = $intents === [] || array_intersect($intents, self::PRODUCT_DEPENDENT_INTENTS) !== []
                || in_array((string) ($resolution['source'] ?? ''), ['explicit_ambiguous', 'image_unmatched', 'post_unmapped'], true);
            if ($needsProd) {
                $understanding['needs_clarification'] = true;
            }
        } elseif ($resolvedId !== null && in_array((string) ($resolution['source'] ?? ''), ['explicit_text', 'context_source', 'recent_focus', 'recent_message_focus', 'summary_focus', 'image_match', 'vision_image_match', 'single_product_shop'], true)) {
            // Deterministic single product resolved cleanly -> clear product-ambiguity clarification,
            // EXCEPT when the turn still needs order/customer details (place_order, collect_info, order_status).
            $intents = (array) ($understanding['intents'] ?? []);
            $needsNonProductClarification = array_intersect($intents, ['place_order', 'collect_info', 'order_status']) !== [];
            if (! $needsNonProductClarification) {
                $understanding['needs_clarification'] = false;
            }
        }

        return $understanding;
    }

    /**
     * Score all products in the shop against the current message text.
     *
     * @param  Collection<int, Product>  $products
     * @return list<array{id: int, score: float}>
     */
    private function scoreCatalog(string $currentTurnText, $products, bool $allowSwitchSplit = true): array
    {
        // Unwrap [voice_transcript: ...] so spoken product mentions resolve deterministically!
        $unwrapped = (string) preg_replace('/\[voice_transcript:\s*([^\]]+)\]/iu', ' $1 ', $currentTurnText);
        $cleanRaw = trim((string) preg_replace('/\[[^\]]+\]/u', ' ', $unwrapped));
        if ($cleanRaw === '') {
            return [];
        }

        // Topic-switch / rejection cue ("Cotton Panjabi na, Leather Wallet..." or "Never mind the wallet, show me Silk Saree"):
        // score the replacement clause after the switch marker first so the rejected product doesn't tie with the wanted one!
        if ($allowSwitchSplit && preg_match('/(?:bad\s+den|বাদ\s+দিন|na\s*,|না\s*,|never\s+mind[^,]*,)\s*(.+)$/iu', $cleanRaw, $swMatch)) {
            $afterSwitch = trim($swMatch[1]);
            if ($afterSwitch !== '' && $afterSwitch !== $cleanRaw && mb_strlen($afterSwitch, 'UTF-8') >= 3) {
                $switchScores = $this->scoreCatalog($afterSwitch, $products, false);
                if ($switchScores !== []) {
                    return $switchScores;
                }
            }
        }

        $normalized = $this->normalizer->normalizeText($cleanRaw);
        $rawLower = mb_strtolower($cleanRaw, 'UTF-8');
        $normLower = mb_strtolower($normalized, 'UTF-8');
        $queryTokens = $this->extractMeaningfulTokens($cleanRaw.' '.$normalized);

        if ($queryTokens === []) {
            return [];
        }

        $results = [];
        foreach ($products as $p) {
            $score = 0.0;

            // 1. Exact SKU or barcode match
            foreach ([$p->sku, $p->barcode] as $code) {
                $c = mb_strtolower(trim((string) $code), 'UTF-8');
                if ($c !== '' && mb_strlen($c, 'UTF-8') >= 3 && (str_contains($rawLower, $c) || str_contains($normLower, $c))) {
                    $score = max($score, 1.0);
                }
            }

            // 2. Normalized product name & aliases (ignore optional leading bracket tag like "[NEW]" / "[AI-TEST]")
            $cleanProdName = trim((string) preg_replace('/^(?:\[[^\]]+\]\s*)+/u', '', (string) $p->name));
            $nameNorm = mb_strtolower($this->normalizer->normalizeText($cleanProdName ?: (string) $p->name), 'UTF-8');
            $nameRaw = mb_strtolower($cleanProdName ?: trim((string) $p->name), 'UTF-8');
            if ($nameRaw !== '' && mb_strlen($nameRaw, 'UTF-8') >= 3 && (str_contains($rawLower, $nameRaw) || ($nameNorm !== '' && str_contains($normLower, $nameNorm)))) {
                $score = max($score, 0.96);
            }

            $aliases = preg_split('/[,;\n]+/u', (string) $p->aliases, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($aliases as $alias) {
                $aRaw = mb_strtolower(trim($alias), 'UTF-8');
                $aNorm = mb_strtolower($this->normalizer->normalizeText($alias), 'UTF-8');
                if ($aRaw !== '' && mb_strlen($aRaw, 'UTF-8') >= 3 && (str_contains($rawLower, $aRaw) || ($aNorm !== '' && str_contains($normLower, $aNorm)))) {
                    $score = max($score, 0.90);
                }
            }

            // 3. Token & typo-tolerant matching (Levenshtein + bigram/trigram Dice) across name + aliases
            $prodText = trim((string) $p->name.' '.(string) $p->aliases.' '.$this->normalizer->normalizeText((string) $p->name.' '.(string) $p->aliases));
            $prodTokens = $this->extractMeaningfulTokens($prodText);

            if ($prodTokens !== []) {
                $tokenScoreSum = 0.0;
                $matchedQueryTokens = 0;

                foreach ($queryTokens as $qt) {
                    $bestTokSim = 0.0;
                    foreach ($prodTokens as $pt) {
                        $sim = $this->tokenSimilarity($qt, $pt);
                        if ($sim > $bestTokSim) {
                            $bestTokSim = $sim;
                        }
                    }
                    if ($bestTokSim >= 0.72) {
                        $matchedQueryTokens++;
                        $tokenScoreSum += $bestTokSim;
                    }
                }

                if ($matchedQueryTokens > 0) {
                    // Blend query coverage & product-name specificity so "cotton panjabi white"
                    // scores higher for Classic White than Premium Navy, while "cotton panjabi"
                    // scores identically for both and triggers ambiguity clarification!
                    $queryCoverage = $tokenScoreSum / count($queryTokens);
                    $nameTokens = $this->extractMeaningfulTokens(($cleanProdName ?: (string) $p->name).' '.$this->normalizer->normalizeText($cleanProdName ?: (string) $p->name));
                    $nameHits = 0.0;
                    foreach ($nameTokens as $nt) {
                        $bestN = 0.0;
                        foreach ($queryTokens as $qt) {
                            $s = $this->tokenSimilarity($qt, $nt);
                            if ($s > $bestN) {
                                $bestN = $s;
                            }
                        }
                        if ($bestN >= 0.72) {
                            $nameHits += $bestN;
                        }
                    }
                    $nameCoverage = $nameTokens !== [] ? ($nameHits / count($nameTokens)) : 0.0;
                    $fuzzyScore = (0.70 * $queryCoverage) + (0.30 * $nameCoverage);
                    // When ALL meaningful tokens of the product name appear (e.g. "white cotton panjabi" inside
                    // a longer sentence or Vision description), don't let surrounding filler words dilute the score.
                    if ($nameTokens !== [] && $nameCoverage >= 0.90) {
                        $fuzzyScore = max($fuzzyScore, 0.85 * $nameCoverage);
                    } elseif ($matchedQueryTokens >= 2 && $nameCoverage >= 0.65) {
                        $fuzzyScore = max($fuzzyScore, 0.68 * $nameCoverage);
                    }
                    $score = max($score, $fuzzyScore);
                }
            }

            if ($score >= self::MIN_MATCH_SCORE) {
                $results[] = ['id' => (int) $p->id, 'score' => $score];
            }
        }

        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return $results;
    }

    /** @return list<string> */
    private function extractMeaningfulTokens(string $text): array
    {
        $lower = mb_strtolower($text, 'UTF-8');
        // Include \p{M} (Unicode combining marks) so Bangla vowel matras (া ি ী ু ূ ে ৈ ো ৌ) and hasanta (্) are NEVER split!
        $raw = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $suffixes = (array) config('ai_banglish.bangla_suffixes', []);
        $aliases = (array) config('ai_banglish.token_aliases', []);
        $stopMap = array_flip(self::GENERIC_STOP_WORDS);

        // Additional Bangla-to-English product roots for cross-script deterministic matching.
        $scriptMap = [
            'কটন' => 'cotton',
            'সুতি' => 'cotton',
            'সিল্ক' => 'silk',
            'জামদানি' => 'jamdani',
            'পাঞ্জাবি' => 'panjabi',
            'পাঞ্জাবী' => 'panjabi',
            'পাঞ্জাবির' => 'panjabi',
            'শাড়ি' => 'saree',
            'শাড়ি' => 'saree',
            'শাড়ির' => 'saree',
            'থ্রিপিস' => 'threepiece',
            'কুর্তি' => 'kurti',
            'মানিব্যাগ' => 'wallet',
            'ওয়ালেট' => 'wallet',
            'ঘড়ি' => 'watch',
            'জ্যাকেট' => 'jacket',
            'জুতা' => 'shoe',
            'ব্যাগ' => 'bag',
        ];

        $out = [];
        foreach ($raw as $tok) {
            if (mb_strlen($tok, 'UTF-8') < 2 || isset($stopMap[$tok])) {
                continue;
            }
            $mapped = $scriptMap[$tok] ?? ($aliases[$tok] ?? $tok);
            if (! isset($stopMap[$mapped])) {
                $out[] = $mapped;
            }

            // Strip common Bangla suffixes (e.g., পাঞ্জাবির -> পাঞ্জাবি -> panjabi, পাঞ্জাবিটা -> পাঞ্জাবি)
            $allSuffixes = array_merge($suffixes, ['ের', 'র', 'টা', 'টি']);
            foreach ($allSuffixes as $suf) {
                if (str_ends_with($tok, $suf) && mb_strlen($tok, 'UTF-8') > mb_strlen($suf, 'UTF-8') + 1) {
                    $stem = mb_substr($tok, 0, mb_strlen($tok, 'UTF-8') - mb_strlen($suf, 'UTF-8'), 'UTF-8');
                    $stemMapped = $scriptMap[$stem] ?? ($aliases[$stem] ?? $stem);
                    if (! isset($stopMap[$stemMapped])) {
                        $out[] = $stemMapped;
                    }
                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private function tokenSimilarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        $lenA = mb_strlen($a, 'UTF-8');
        $lenB = mb_strlen($b, 'UTF-8');
        if ($lenA < 3 || $lenB < 3) {
            return 0.0;
        }

        // Prefix match for longer words (e.g., "panjab" -> "panjabi")
        if (str_starts_with($b, $a) || str_starts_with($a, $b)) {
            return min($lenA, $lenB) / max($lenA, $lenB);
        }

        // ASCII Levenshtein + trigram/bigram Dice for typo tolerance ("panjbi" <-> "panjabi")
        if (preg_match('/^[a-z0-9]+$/', $a) && preg_match('/^[a-z0-9]+$/', $b)) {
            $dist = levenshtein($a, $b);
            $maxLen = max($lenA, $lenB);
            $maxAllowed = $maxLen >= 7 ? 2 : 1;
            if ($dist <= $maxAllowed) {
                return 1.0 - ($dist / $maxLen);
            }
        }

        // Character bigram Dice similarity (works for both Bangla & Latin typos)
        return $this->ngramDice($a, $b, 2);
    }

    private function ngramDice(string $a, string $b, int $n): float
    {
        $gramsA = $this->ngrams($a, $n);
        $gramsB = $this->ngrams($b, $n);
        if ($gramsA === [] || $gramsB === []) {
            return 0.0;
        }
        $inter = count(array_intersect($gramsA, $gramsB));

        return (2.0 * $inter) / (count($gramsA) + count($gramsB));
    }

    /** @return list<string> */
    private function ngrams(string $s, int $n): array
    {
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($chars);
        if ($count < $n) {
            return [$s];
        }
        $grams = [];
        for ($i = 0; $i <= $count - $n; $i++) {
            $grams[] = implode('', array_slice($chars, $i, $n));
        }

        return array_values(array_unique($grams));
    }

    private function resolveCurrentTurnContextProduct(int $businessId, Conversation $conversation, ?int $contextSourceId): ?int
    {
        if (! SchemaGuard::hasTable('context_sources')) {
            return null;
        }
        if ($contextSourceId !== null) {
            $pid = ContextSource::forBusiness($businessId)
                ->where('conversation_id', $conversation->id)
                ->whereKey($contextSourceId)
                ->value('product_id');
            if ($pid) {
                return (int) $pid;
            }
        }

        // Also check very recent context_source captured within the last 10 minutes (e.g. standalone referral.received right before "eta ache?").
        $recentPid = ContextSource::forBusiness($businessId)
            ->where('conversation_id', $conversation->id)
            ->whereNotNull('product_id')
            ->where('captured_at', '>=', now()->subMinutes(10))
            ->latest('id')
            ->value('product_id');

        return $recentPid ? (int) $recentPid : null;
    }

    /**
     * Scan the most recent messages (within RECENT_FOCUS_MINUTES, newest first) for
     * product mentions so stale conversation summaries can never hijack a newer product.
     * - If a recent message matches 1 clear product -> return `recent_message_focus`.
     * - If a recent message matches 2+ distinct products (e.g. a multi-product cart summary) ->
     *   return ALL of them as `candidate_product_ids` (`recent_multi_product`) so live prices
     *   for every item in the cart are pre-fetched instead of collapsing onto one product!
     *
     * @param  Collection<int, Product>  $products
     * @return ?array{resolved_product_id: ?int, candidate_product_ids: list<int>, source: string, needs_clarification: bool, explicit_match_found: bool, scores: array<int, float>}
     */
    private function resolveFromRecentMessages(int $businessId, Conversation $conversation, Collection $products): ?array
    {
        if (! SchemaGuard::hasTable('chat_messages')) {
            return null;
        }

        $recentMsgs = ChatMessage::where('business_id', $businessId)
            ->where('conversation_id', $conversation->id)
            ->where('created_at', '>=', now()->subMinutes(self::RECENT_FOCUS_MINUTES))
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'body']);

        foreach ($recentMsgs as $msg) {
            $body = trim((string) $msg->body);
            if ($body === '') {
                continue;
            }
            $scored = $this->scoreCatalog($body, $products);
            if ($scored === []) {
                continue;
            }
            // If 2+ distinct products scored strongly (>= 0.65) in this message, preserve ALL of them
            // (e.g. "Silk Saree 3400, T-Shirt Pack 899, Cotton Panjabi - White 1250")!
            $strongIds = [];
            $scoreMap = [];
            foreach (array_slice($scored, 0, 5) as $row) {
                if ($row['score'] >= 0.65) {
                    $strongIds[] = (int) $row['id'];
                    $scoreMap[(int) $row['id']] = round($row['score'], 4);
                }
            }
            if (count($strongIds) >= 2) {
                return [
                    'resolved_product_id' => null,
                    'candidate_product_ids' => $strongIds,
                    'source' => 'recent_multi_product',
                    'needs_clarification' => false,
                    'explicit_match_found' => false,
                    'scores' => $scoreMap,
                ];
            }

            $topScore = $scored[0]['score'];
            $close = [];
            foreach ($scored as $row) {
                if (($topScore - $row['score']) <= self::AMBIGUITY_MARGIN) {
                    $close[] = (int) $row['id'];
                }
            }
            if (count($close) === 1) {
                return [
                    'resolved_product_id' => $close[0],
                    'candidate_product_ids' => [$close[0]],
                    'source' => 'recent_message_focus',
                    'needs_clarification' => false,
                    'explicit_match_found' => false,
                    'scores' => [$close[0] => 0.78],
                ];
            }

            // Newer message had an ambiguous product mention -> stop scanning older messages.
            return null;
        }

        return null;
    }

    /**
     * Resolve product from ConversationSummary (open_order_state / products_discussed)
     * ONLY when the customer's turn clearly references a prior discussed item
     * (anaphora, variant change, or order confirmation) and the product belongs to $businessId.
     *
     * @param  Collection<int, Product>  $products
     * @param  list<string>  $intents
     */
    private function resolveFromConversationSummary(
        int $businessId,
        Conversation $conversation,
        Collection $products,
        string $currentTurnText,
        array $intents,
    ): ?int {
        if (! SchemaGuard::hasTable('conversation_summaries')) {
            return null;
        }
        $lower = mb_strtolower(trim($currentTurnText), 'UTF-8');
        if ($lower === '') {
            return null;
        }

        $isFollowUpCue = (bool) preg_match(
            '/(oita|eita|eta|seta|sheta|ager\s*ta|agerta|same\s*ta|ওইটা|এটা|আগেরটা|একইটা|কনফার্ম|confirm|order|অর্ডার|\b(xl|xxl|l|m|s)\b|size|সাইজ|color|কালার|রং|black|white|blue|red|green|কালো|সাদা|নীল|লাল)/iu',
            $lower
        );
        if (! $isFollowUpCue && ! in_array('place_order', $intents, true) && ! in_array('size_color', $intents, true)) {
            return null;
        }

        $summaryRow = \App\Models\ConversationSummary::forBusiness($businessId)
            ->where('conversation_id', $conversation->id)
            ->first();
        if (! $summaryRow || ! is_array($summaryRow->summary_json_enc)) {
            return null;
        }

        $sum = $summaryRow->summary_json_enc;

        // 1. Open order state items (e.g. awaiting confirmation)
        foreach ((array) ($sum['open_order_state']['items'] ?? []) as $item) {
            $itemName = is_array($item) ? (string) ($item['name'] ?? '') : (string) $item;
            $itemId = is_array($item) && isset($item['product_id']) ? (int) $item['product_id'] : null;
            if ($itemId !== null && $products->contains('id', $itemId)) {
                return $itemId;
            }
            if ($itemName !== '') {
                $hit = $this->scoreCatalog($itemName, $products);
                if ($hit !== []) {
                    return (int) $hit[0]['id'];
                }
            }
        }

        // 2. Discussed products list (use most recently discussed valid product for this business)
        $discussed = array_reverse((array) ($sum['products_discussed'] ?? []));
        foreach ($discussed as $pd) {
            if (! is_array($pd)) {
                continue;
            }
            if (! empty($pd['id']) && $products->contains('id', (int) $pd['id'])) {
                return (int) $pd['id'];
            }
            if (! empty($pd['name'])) {
                $hit = $this->scoreCatalog((string) $pd['name'], $products);
                if ($hit !== []) {
                    return (int) $hit[0]['id'];
                }
            }
        }

        return null;
    }

    /** @return array{resolved_product_id: null, candidate_product_ids: list<int>, source: string, needs_clarification: bool, explicit_match_found: bool, scores: array<int, float>} */
    private function emptyResult(string $source, bool $needsClarification): array
    {
        return [
            'resolved_product_id' => null,
            'candidate_product_ids' => [],
            'source' => $source,
            'needs_clarification' => $needsClarification,
            'explicit_match_found' => false,
            'scores' => [],
        ];
    }
}
