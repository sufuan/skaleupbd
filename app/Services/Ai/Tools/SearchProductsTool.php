<?php

namespace App\Services\Ai\Tools;

use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\Pipeline\HybridRetriever;

/**
 * Read-only product catalog search scoped strictly to $businessId.
 */
class SearchProductsTool implements AiTool
{
    public function __construct(private readonly HybridRetriever $retriever) {}

    public function name(): string
    {
        return 'SearchProductsTool';
    }

    public function description(): string
    {
        return 'Search live products for the current seller by name, SKU, barcode, alias, Banglish keywords, optional max_price/min_price budget filter, in_stock_only flag, or exclude_product_ids for alternatives.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (isset($args['query']) && ! is_string($args['query'])) {
            $errors[] = 'query must be a string';
        }
        if (isset($args['limit']) && (! is_numeric($args['limit']) || (int) $args['limit'] < 1 || (int) $args['limit'] > 20)) {
            $errors[] = 'limit must be between 1 and 20';
        }
        if (isset($args['max_price']) && $args['max_price'] !== null && (! is_numeric($args['max_price']) || (float) $args['max_price'] <= 0)) {
            $errors[] = 'max_price must be a positive number';
        }
        if (isset($args['min_price']) && $args['min_price'] !== null && (! is_numeric($args['min_price']) || (float) $args['min_price'] < 0)) {
            $errors[] = 'min_price must be a non-negative number';
        }
        if (isset($args['exclude_product_ids']) && ! is_array($args['exclude_product_ids'])) {
            $errors[] = 'exclude_product_ids must be an array of integers';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        $limit = max(1, min(10, (int) ($args['limit'] ?? 5)));
        $maxPrice = isset($args['max_price']) && is_numeric($args['max_price']) && (float) $args['max_price'] > 0
            ? (float) $args['max_price']
            : null;
        $minPrice = isset($args['min_price']) && is_numeric($args['min_price']) && (float) $args['min_price'] >= 0
            ? (float) $args['min_price']
            : null;
        $inStockOnly = ! empty($args['in_stock_only']);
        $excludeIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($args['exclude_product_ids'] ?? null) ? $args['exclude_product_ids'] : []),
            fn (int $id) => $id > 0
        )));

        $tokens = $this->retriever->tokenize($query);
        $products = Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->with('variants')
            ->get();

        $scored = [];
        foreach ($products as $p) {
            if ((int) $p->business_id !== $businessId) {
                continue;
            }
            if ($excludeIds !== [] && in_array((int) $p->id, $excludeIds, true)) {
                continue;
            }
            $effPrice = (float) $p->effectivePrice();
            if ($maxPrice !== null && $effPrice > $maxPrice) {
                continue;
            }
            if ($minPrice !== null && $effPrice < $minPrice) {
                continue;
            }

            $available = $p->variants->isNotEmpty()
                ? (int) $p->variants->sum(fn ($v) => $v->available())
                : max(0, $p->available());

            if ($inStockOnly && $available <= 0) {
                continue;
            }

            $haystack = mb_strtolower(implode(' ', array_filter([
                $p->name,
                $p->sku,
                $p->barcode,
                $p->aliases,
                $p->short_description,
                $p->variants->pluck('name')->implode(' '),
            ])), 'UTF-8');

            $score = 0.0;
            if ($query === '') {
                $score = $available > 0 ? 1.0 : 0.1;
            } else {
                $lowerQ = mb_strtolower($query, 'UTF-8');
                if ($p->sku && mb_strtolower((string) $p->sku, 'UTF-8') === $lowerQ) {
                    $score += 10.0;
                }
                if ($p->barcode && mb_strtolower((string) $p->barcode, 'UTF-8') === $lowerQ) {
                    $score += 10.0;
                }
                if (str_contains($haystack, $lowerQ)) {
                    $score += 4.0;
                }
                $docTokens = array_flip($this->retriever->tokenize($haystack));
                foreach ($tokens as $tok) {
                    if (isset($docTokens[$tok])) {
                        $score += 1.5;
                    } elseif (mb_strlen($tok, 'UTF-8') >= 3 && str_contains($haystack, $tok)) {
                        $score += 0.8;
                    }
                }
                if ($score === 0.0 && $maxPrice !== null && $available > 0) {
                    $score = 0.5;
                }
            }

            if ($score > 0.0) {
                $scored[] = ['product' => $p, 'score' => $score, 'available' => $available, 'eff_price' => $effPrice];
            }
        }

        usort($scored, function ($a, $b) {
            $cmp = $b['score'] <=> $a['score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            $aIn = $a['available'] > 0 ? 1 : 0;
            $bIn = $b['available'] > 0 ? 1 : 0;
            if ($aIn !== $bIn) {
                return $bIn <=> $aIn;
            }

            return $b['eff_price'] <=> $a['eff_price'];
        });

        $items = [];
        foreach (array_slice($scored, 0, $limit) as $row) {
            /** @var Product $p */
            $p = $row['product'];
            $availVariants = $p->variants
                ->filter(fn ($v) => $v->available() > 0)
                ->map(fn ($v) => trim((string) $v->name))
                ->filter()
                ->values()
                ->take(8)
                ->all();
            $shortDesc = trim((string) ($p->short_description ?? ''));
            $imageUrl = ! empty($p->image)
                ? (str_starts_with((string) $p->image, 'http') ? (string) $p->image : url('/storage/'.ltrim((string) $p->image, '/')))
                : null;

            $items[] = [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
                'sku' => $p->sku,
                'price' => (float) $p->price,
                'effective_price' => $p->effectivePrice(),
                'offer_active' => $p->offerActive(),
                'available_stock' => (int) $row['available'],
                'has_variants' => $p->variants->isNotEmpty(),
                'available_variants' => $availVariants,
                'short_description' => $shortDesc !== '' ? mb_substr($shortDesc, 0, 160, 'UTF-8') : null,
                'image_url' => $imageUrl,
                'match_score' => round($row['score'], 2),
            ];
        }

        return [
            'query' => $query,
            'max_price' => $maxPrice,
            'min_price' => $minPrice,
            'in_stock_only' => $inStockOnly,
            'excluded_product_ids' => $excludeIds,
            'count' => count($items),
            'products' => $items,
        ];
    }
}
