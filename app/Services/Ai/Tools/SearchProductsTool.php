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
        return 'Search live products for the current seller by name, SKU, barcode, alias, Banglish keywords, or optional max_price/min_price budget filter.';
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

            return $b['eff_price'] <=> $a['eff_price'];
        });

        $items = [];
        foreach (array_slice($scored, 0, $limit) as $row) {
            /** @var Product $p */
            $p = $row['product'];
            $items[] = [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
                'sku' => $p->sku,
                'price' => (float) $p->price,
                'effective_price' => $p->effectivePrice(),
                'offer_active' => $p->offerActive(),
                'available_stock' => (int) $row['available'],
                'has_variants' => $p->variants->isNotEmpty(),
                'match_score' => round($row['score'], 2),
            ];
        }

        return [
            'query' => $query,
            'max_price' => $maxPrice,
            'min_price' => $minPrice,
            'count' => count($items),
            'products' => $items,
        ];
    }
}
