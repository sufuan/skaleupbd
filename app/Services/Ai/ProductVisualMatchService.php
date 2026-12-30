<?php

namespace App\Services\Ai;

use App\Models\Product;
use App\Models\ProductImageEmbedding;
use App\Services\Ai\Clients\GeminiClient;
use App\Services\AiTalkerService;
use App\Services\ImageMatchService;
use Illuminate\Support\Facades\Storage;

/**
 * Category-first Visual & Image-Embedding Product Matcher (Section 2).
 *
 * Prevents false "আছে" replies when a customer sends an unrelated item
 * (e.g. trousers/shoes in a three-piece shop):
 *   1. Indexes seller product images in `product_image_embeddings` (dHash + visual category/summary + embedding vector).
 *   2. Retrieves Top-K closest seller products (strictly scoped to `business_id`).
 *   3. Runs category-first visual comparison via Gemini Vision (`visionMulti`) comparing customer photo
 *      against actual seller product photos.
 *   4. Applies deterministic thresholds from `config/ai_commerce.php` -> MATCH | UNSURE | NOT_FOUND
 *      (plus PAYMENT_PROOF | BLURRY | MULTI_PRODUCT | IRRELEVANT | VISION_FAILED).
 *   5. NEVER guesses a single-product shop's item when category doesn't match or vision fails!
 */
class ProductVisualMatchService
{
    public function __construct(
        private readonly AiTalkerService $talker,
        private readonly ImageMatchService $hasher,
        private readonly ?GeminiClient $gemini = null,
    ) {}

    /**
     * Index a product's main & gallery images (strictly scoped to product's business_id).
     */
    public function indexProduct(Product $product, bool $useVisionSummary = true): int
    {
        if (! SchemaGuard::hasTable('product_image_embeddings')) {
            return 0;
        }
        $biz = (int) $product->business_id;
        $paths = $this->localImagePaths($product);
        $indexed = 0;

        foreach (array_slice($paths, 0, 3) as $relPath) {
            $abs = Storage::disk('public')->path($relPath);
            if (! is_file($abs)) {
                continue;
            }
            $bytes = (string) file_get_contents($abs);
            if ($bytes === '') {
                continue;
            }

            $dhash = $this->hasher->dHash($bytes);
            $categoryLabel = null;
            $visualSummary = null;
            $embedding = null;
            $modelUsed = null;

            if ($useVisionSummary) {
                $mime = (string) (mime_content_type($abs) ?: 'image/jpeg');
                $prompt = "Describe this e-commerce product photo strictly as JSON:\n"
                    . '{"category":"short English product category e.g. three_piece_salwar_kameez, saree, trouser_pants, panjabi, kurti, shoe, watch, bag, food_grocery, cosmetics",'
                    . '"summary":"concise 15-word visual description of garment/item type, primary colors, print/embroidery/work"}';
                $vRes = $this->talker->vision($biz, $prompt, $bytes, $mime);
                if ($vRes !== null) {
                    $parsed = $this->extractJsonObject($vRes['text']);
                    if (is_array($parsed)) {
                        $categoryLabel = mb_substr(trim((string) ($parsed['category'] ?? '')), 0, 80) ?: null;
                        $visualSummary = trim((string) ($parsed['summary'] ?? '')) ?: null;
                        $modelUsed = $vRes['model'] ?? null;
                    }
                }
            }

            $embedText = trim(implode(' | ', array_filter([
                $categoryLabel,
                $product->name,
                $visualSummary,
                is_array($product->ai_specs) ? implode(', ', array_filter($product->ai_specs)) : null,
                $product->short_description,
            ])));

            if ($embedText !== '') {
                $embedding = $this->embedTextSafe($embedText);
            }

            ProductImageEmbedding::updateOrCreate(
                [
                    'business_id' => $biz,
                    'product_id' => $product->id,
                    'image_path' => mb_substr($relPath, 0, 255),
                ],
                [
                    'category_label' => $categoryLabel,
                    'visual_summary' => $visualSummary,
                    'embedding_json' => $embedding,
                    'dhash' => $dhash,
                    'model' => $modelUsed,
                ]
            );
            $indexed++;
        }

        return $indexed;
    }

    /**
     * Match a customer's uploaded photo against ONLY this seller's active products.
     *
     * @return array{
     *     verdict: string,
     *     image_kind: string,
     *     product: ?Product,
     *     candidates: list<Product>,
     *     confidence: float,
     *     category_match: bool,
     *     detected_category: string,
     *     detected_item_bn: string,
     *     color_variant_diff: bool,
     *     reason: string,
     *     method: string
     * }
     */
    public function matchCustomerImage(
        int $businessId,
        string $imageBytes,
        string $mime,
        ?int $conversationId = null,
    ): array {
        $products = Product::where('business_id', $businessId)
            ->when(SchemaGuard::hasColumn('products', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->where('type', '!=', 'wrap')
            ->orderBy('id')
            ->get();

        if ($products->isEmpty()) {
            return $this->result('NOT_FOUND', 'product', null, [], 0.0, false, '', '', false, 'Shop has no active products', 'empty_catalog');
        }

        $topK = max(1, (int) config('ai_commerce.vision.top_k', 3));
        $matchThreshold = (float) config('ai_commerce.vision.match_threshold', 0.78);
        $unsureThreshold = (float) config('ai_commerce.vision.unsure_threshold', 0.48);

        // 1. Shortlist Top-K closest seller products via dHash + stored embeddings
        $customerHash = $this->hasher->dHash($imageBytes);
        $ranked = $this->rankTopCandidates($businessId, $products->all(), $customerHash, $topK);

        // 2. Build multi-image vision payload (Customer Photo + Top-K Seller Product Photos & Metadata)
        $visionImages = [
            ['label' => 'CUSTOMER_IMAGE (Photo sent by customer):', 'bytes' => $imageBytes, 'mime' => $mime ?: 'image/jpeg'],
        ];
        $catalogLines = [];
        $embeddingsByProduct = SchemaGuard::hasTable('product_image_embeddings')
            ? ProductImageEmbedding::where('business_id', $businessId)
                ->whereIn('product_id', array_map(fn (Product $p) => $p->id, $ranked))
                ->get()
                ->groupBy('product_id')
            : collect();

        foreach ($ranked as $p) {
            $embRow = $embeddingsByProduct->get($p->id)?->first();
            $catText = $embRow?->category_label ? " | category: {$embRow->category_label}" : '';
            $visText = $embRow?->visual_summary ? " | visual: {$embRow->visual_summary}" : '';
            $desc = mb_substr(trim(strip_tags((string) ($p->short_description ?: $p->aiSpecsSummary()))), 0, 140);
            $catalogLines[] = "- ID {$p->id}: {$p->name}{$catText}{$visText}" . ($desc !== '' ? " | info: {$desc}" : '');

            $localPaths = $this->localImagePaths($p);
            if ($localPaths !== []) {
                $abs = Storage::disk('public')->path($localPaths[0]);
                if (is_file($abs)) {
                    $pBytes = (string) file_get_contents($abs);
                    if ($pBytes !== '' && strlen($pBytes) <= 3 * 1024 * 1024) {
                        $visionImages[] = [
                            'label' => "SHOP_PRODUCT ID {$p->id} ({$p->name}):",
                            'bytes' => $pBytes,
                            'mime' => (string) (mime_content_type($abs) ?: 'image/jpeg'),
                        ];
                    }
                }
            }
        }

        $catalogText = implode("\n", $catalogLines);
        $prompt = <<<PROMPT
You are a strict e-commerce visual product verifier for an online shop in Bangladesh.
Compare CUSTOMER_IMAGE against ONLY the shop's catalog products listed below (and their attached SHOP_PRODUCT photos).

STRICT RULES:
1. First classify `image_kind`:
   - "payment_screenshot" (bKash/Nagad/Rocket/bank transfer receipt or TrxID screenshot)
   - "blurry_or_dark" (too blurry/dark/cropped to identify what item it is)
   - "multi_product" (shows 2+ distinct unrelated items where it's unclear which one customer wants)
   - "chat_screenshot" (screenshot of chat conversation)
   - "irrelevant" (meme, selfie, landscape, random non-shopping image)
   - "post_or_reel_screenshot" (screenshot of a social post/reel showing a product)
   - "product" (normal product photo)
2. CATEGORY-FIRST MATCHING (CRITICAL!):
   - Identify `detected_category` of CUSTOMER_IMAGE (e.g. "trousers_pants", "three_piece_salwar_kameez", "saree", "shoes", "watch", "panjabi", "bag", "shirt", "cosmetics").
   - Identify `detected_item_bn` (short Bangla noun, e.g. "ট্রাউজার/প্যান্ট", "জুতা", "ঘড়ি", "থ্রিপিস", "শাড়ি").
   - Compare `detected_category` with the shop's products FIRST.
   - If the customer's item is a DIFFERENT product category (for example: customer sent trousers/pants/shoes/watch/t-shirt, while the shop only sells women's three-piece / saree / kurti), you MUST return:
     `category_match: false`, `verdict: "NOT_FOUND"`, `matched_product_id: null`, `confidence: 0.0`!
   - NEVER guess or force-match a product just because the shop has only 1 product!
3. If `category_match` is true, compare color, design, print, fabric work:
   - Exact same product -> `verdict: "MATCH"`, `confidence`: 0.80–1.00
   - Same design but different color -> `verdict: "UNSURE"`, `color_variant_diff: true`, `confidence`: 0.55–0.75
   - Unclear / partial resemblance -> `verdict: "UNSURE"`, `confidence`: 0.50–0.75
   - Clearly different item not in catalog -> `verdict: "NOT_FOUND"`, `confidence`: 0.0–0.40

SHOP CATALOG:
{$catalogText}

Return STRICT JSON ONLY (no markdown, no explanation):
{"image_kind":"product","detected_category":"","detected_item_bn":"","category_match":false,"verdict":"NOT_FOUND","matched_product_id":null,"candidate_ids":[],"confidence":0.0,"color_variant_diff":false,"reason":""}
PROMPT;

        $vRes = $this->talker->visionMulti($businessId, $prompt, $visionImages, $conversationId);
        if ($vRes === null) {
            // Safe fallback (Owner Revision #6): NEVER guess single product when vision fails!
            return $this->result('VISION_FAILED', 'unknown', null, [], 0.0, false, '', '', false, 'Vision API unavailable', 'vision_failed');
        }

        $parsed = $this->extractJsonObject($vRes['text']);
        if (! is_array($parsed)) {
            return $this->result('VISION_FAILED', 'unknown', null, [], 0.0, false, '', '', false, 'Vision response unparseable', 'vision_parse_failed');
        }

        $imageKind = strtolower(trim((string) ($parsed['image_kind'] ?? 'product')));
        $detectedCat = trim((string) ($parsed['detected_category'] ?? ''));
        $detectedBn = trim((string) ($parsed['detected_item_bn'] ?? ''));
        $catMatch = (bool) ($parsed['category_match'] ?? false);
        $confidence = max(0.0, min(1.0, (float) ($parsed['confidence'] ?? 0.0)));
        $colorDiff = (bool) ($parsed['color_variant_diff'] ?? false);
        $reason = trim((string) ($parsed['reason'] ?? ''));

        // Special non-product image kinds handled deterministically
        if ($imageKind === 'payment_screenshot') {
            return $this->result('PAYMENT_PROOF', $imageKind, null, [], $confidence, false, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
        }
        if ($imageKind === 'blurry_or_dark') {
            return $this->result('BLURRY', $imageKind, null, [], $confidence, false, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
        }
        if ($imageKind === 'multi_product') {
            return $this->result('MULTI_PRODUCT', $imageKind, null, $ranked, $confidence, $catMatch, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
        }
        if (in_array($imageKind, ['irrelevant', 'chat_screenshot'], true)) {
            return $this->result('IRRELEVANT', $imageKind, null, [], $confidence, false, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
        }

        // Hard server guard: category mismatch ALWAYS forces NOT_FOUND!
        if (! $catMatch) {
            return $this->result('NOT_FOUND', $imageKind, null, [], 0.0, false, $detectedCat, $detectedBn, false, $reason ?: 'Category mismatch', 'vision_category_reject');
        }

        // Tenant-safe product lookup
        $productsById = $products->keyBy('id');
        $matchedId = is_numeric($parsed['matched_product_id'] ?? null) ? (int) $parsed['matched_product_id'] : null;
        $matchedProduct = ($matchedId !== null && $productsById->has($matchedId)) ? $productsById->get($matchedId) : null;

        $candList = [];
        foreach ((array) ($parsed['candidate_ids'] ?? []) as $cid) {
            if (is_numeric($cid) && $productsById->has((int) $cid)) {
                $candList[] = $productsById->get((int) $cid);
            }
        }
        if ($matchedProduct !== null && $candList === []) {
            $candList = [$matchedProduct];
        }

        $rawVerdict = strtoupper(trim((string) ($parsed['verdict'] ?? 'NOT_FOUND')));

        // Apply deterministic thresholds from config/ai_commerce.php
        if ($rawVerdict === 'MATCH' && $matchedProduct !== null && $confidence >= $matchThreshold && ! $colorDiff) {
            return $this->result('MATCH', $imageKind, $matchedProduct, $candList, $confidence, true, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
        }

        if (($rawVerdict === 'MATCH' || $rawVerdict === 'UNSURE') && $confidence >= $unsureThreshold && ($matchedProduct !== null || $candList !== [])) {
            return $this->result('UNSURE', $imageKind, $matchedProduct, $candList !== [] ? $candList : $ranked, $confidence, true, $detectedCat, $detectedBn, $colorDiff, $reason, 'vision_multi');
        }

        return $this->result('NOT_FOUND', $imageKind, null, [], $confidence, $catMatch, $detectedCat, $detectedBn, false, $reason, 'vision_multi');
    }

    /**
     * Rank top-K closest seller products using stored dHash distances (fast, zero API cost).
     *
     * @param  list<Product>  $products
     * @return list<Product>
     */
    private function rankTopCandidates(int $biz, array $products, ?string $customerHash, int $topK): array
    {
        if (count($products) <= $topK) {
            return $products;
        }

        $scores = [];
        foreach ($products as $idx => $p) {
            $scores[$p->id] = 64 + ($idx * 0.001);
        }

        if ($customerHash !== null && SchemaGuard::hasTable('product_image_embeddings')) {
            $rows = ProductImageEmbedding::where('business_id', $biz)
                ->whereNotNull('dhash')
                ->get(['product_id', 'dhash']);

            foreach ($rows as $row) {
                if (! isset($scores[$row->product_id])) {
                    continue;
                }
                $dist = $this->hasher->distance($customerHash, (string) $row->dhash);
                if ($dist < $scores[$row->product_id]) {
                    $scores[$row->product_id] = (float) $dist;
                }
            }
        }

        usort($products, fn (Product $a, Product $b) => ($scores[$a->id] ?? 99) <=> ($scores[$b->id] ?? 99));

        return array_slice($products, 0, $topK);
    }

    /** @return list<string> */
    private function localImagePaths(Product $product): array
    {
        $paths = [];
        $add = function (?string $raw) use (&$paths): void {
            $s = trim((string) $raw);
            if ($s === '' || str_starts_with($s, 'http')) {
                return;
            }
            $rel = ltrim(preg_replace('#^/storage/#', '', $s) ?? $s, '/');
            if ($rel !== '' && ! in_array($rel, $paths, true)) {
                $paths[] = $rel;
            }
        };

        $add($product->image);
        foreach ((array) ($product->gallery ?? []) as $g) {
            if (is_string($g)) {
                $add($g);
            }
        }

        return $paths;
    }

    /** @return list<float>|null */
    private function embedTextSafe(string $text): ?array
    {
        try {
            $client = $this->gemini ?? app(GeminiClient::class);
            $res = $client->embed($text);

            return ($res->ok && ! empty($res->vector)) ? $res->vector : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function extractJsonObject(string $raw): ?array
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $clean) ?? $clean;
        if (preg_match('/\{.*\}/s', $clean, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  list<Product>  $candidates
     * @return array<string, mixed>
     */
    private function result(
        string $verdict,
        string $imageKind,
        ?Product $product,
        array $candidates,
        float $confidence,
        bool $categoryMatch,
        string $detectedCategory,
        string $detectedItemBn,
        bool $colorVariantDiff,
        string $reason,
        string $method,
    ): array {
        return [
            'verdict' => $verdict,
            'image_kind' => $imageKind,
            'product' => $product,
            'candidates' => $candidates,
            'confidence' => round($confidence, 3),
            'category_match' => $categoryMatch,
            'detected_category' => $detectedCategory,
            'detected_item_bn' => $detectedItemBn,
            'color_variant_diff' => $colorVariantDiff,
            'reason' => $reason,
            'method' => $method,
        ];
    }
}
