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

            if ($variantHint !== '' && str_contains(mb_strtolower((string) $v->name, 'UTF-8'), $variantHint)) {
                $matchedVariant = $row;
            }
        }

        $productAvail = $product->variants->isNotEmpty()
            ? (int) collect($variants)->sum('available')
            : max(0, $product->available());

        return [
            'found' => true,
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
}
