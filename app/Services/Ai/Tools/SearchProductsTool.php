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
        return 'Search live products for the current seller by name, SKU, barcode, alias, or Banglish keywords.';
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

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        $limit = max(1, min(10, (int) ($args['limit'] ?? 5)));

        $tokens = $this->retriever->tokenize($query);
        $products = Product::where('business_id', $businessId)
            ->with('variants')
            ->get();

        $scored = [];
        foreach ($products as $p) {
            if ((int) $p->business_id !== $businessId) {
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
                $score = 0.1;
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
            }

            if ($score > 0.0) {
                $scored[] = ['product' => $p, 'score' => $score];
            }
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        $items = [];
        foreach (array_slice($scored, 0, $limit) as $row) {
            /** @var Product $p */
            $p = $row['product'];
            $available = $p->variants->isNotEmpty()
                ? (int) $p->variants->sum(fn ($v) => $v->available())
                : max(0, $p->available());

            $items[] = [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
                'sku' => $p->sku,
                'price' => (float) $p->price,
                'effective_price' => $p->effectivePrice(),
                'offer_active' => $p->offerActive(),
                'available_stock' => $available,
                'has_variants' => $p->variants->isNotEmpty(),
                'match_score' => round($row['score'], 2),
            ];
        }

        return [
            'query' => $query,
            'count' => count($items),
            'products' => $items,
        ];
    }
}
