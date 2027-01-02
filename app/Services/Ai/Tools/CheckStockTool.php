<?php

namespace App\Services\Ai\Tools;

use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;

/**
 * Read-only live stock check: available = max(0, stock_qty - reserved_qty)
 * computed per product and per variant, strictly scoped to $businessId.
 */
class CheckStockTool implements AiTool
{
    public function name(): string
    {
        return 'CheckStockTool';
    }

    public function description(): string
    {
        return 'Check live available stock (stock_qty minus reserved_qty) for a product and its variants.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['product_id']) || ! is_numeric($args['product_id']) || (int) $args['product_id'] <= 0) {
            $errors[] = 'product_id must be a positive integer';
        }
        if (isset($args['quantity']) && (! is_numeric($args['quantity']) || (int) $args['quantity'] < 1)) {
            $errors[] = 'quantity must be >= 1';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $productId = (int) $args['product_id'];
        $requestedQty = max(1, (int) ($args['quantity'] ?? 1));
        $variantHint = mb_strtolower(trim((string) ($args['variant'] ?? '')), 'UTF-8');

        $product = Product::where('business_id', $businessId)
            ->with('variants')
            ->find($productId);

        if (! $product || (int) $product->business_id !== $businessId) {
            return ['found' => false, 'product_id' => $productId];
        }

        if (isset($product->is_active) && ! (bool) $product->is_active) {
            return [
                'found' => true,
                'is_active' => false,
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'manage_stock' => (bool) $product->manage_stock,
                'requested_qty' => $requestedQty,
                'available_total' => 0,
                'in_stock' => false,
                'matched_variant' => null,
                'variants' => [],
            ];
        }

        $variants = [];
        $matchedVariant = null;
        foreach ($product->variants as $v) {
            $avail = max(0, (int) $v->stock_qty - (int) $v->reserved_qty);
            $row = [
                'id' => (int) $v->id,
                'name' => (string) $v->name,
                'stock_qty' => (int) $v->stock_qty,
                'reserved_qty' => (int) $v->reserved_qty,
                'available' => $avail,
                'in_stock' => $avail >= $requestedQty,
            ];
            $variants[] = $row;

            if ($variantHint !== '' && $this->variantMatchesHint((string) $v->name, $variantHint)) {
                $matchedVariant = $row;
            }
        }

        $productAvail = $product->variants->isNotEmpty()
            ? (int) collect($variants)->sum('available')
            : max(0, $product->available());

        return [
            'found' => true,
            'is_active' => true,
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->name,
            'manage_stock' => (bool) $product->manage_stock,
            'requested_qty' => $requestedQty,
            'available_total' => $productAvail,
            'in_stock' => ! $product->manage_stock || $productAvail >= $requestedQty,
            'matched_variant' => $matchedVariant,
            'variants' => $variants,
        ];
    }

    /**
     * Match variant names with standard Bangladesh garment chest-size equivalences
     * (S=38, M=40, L=42, XL=44, XXL=46, 3XL=48) so "42" matches variant "L" and vice versa.
     */
    private function variantMatchesHint(string $variantName, string $hint): bool
    {
        $vLower = mb_strtolower(trim($variantName), 'UTF-8');
        if (str_contains($vLower, $hint)) {
            return true;
        }

        $sizeMap = [
            '38' => 's', 's' => '38',
            '40' => 'm', 'm' => '40',
            '42' => 'l', 'l' => '42',
            '44' => 'xl', 'xl' => '44',
            '46' => 'xxl', 'xxl' => '46',
            '48' => '3xl', '3xl' => '48',
        ];

        $hintTokens = preg_split('/[\s\/,\-()]+/u', $hint, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $vTokens = preg_split('/[\s\/,\-()]+/u', $vLower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($hintTokens as $ht) {
            if (in_array($ht, $vTokens, true)) {
                return true;
            }
            if (isset($sizeMap[$ht]) && in_array($sizeMap[$ht], $vTokens, true)) {
                return true;
            }
        }

        return false;
    }
}
