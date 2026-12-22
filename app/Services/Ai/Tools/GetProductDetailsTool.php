<?php

namespace App\Services\Ai\Tools;

use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;

/**
 * Read-only live product details lookup with strict business_id ownership check.
 */
class GetProductDetailsTool implements AiTool
{
    public function name(): string
    {
        return 'GetProductDetailsTool';
    }

    public function description(): string
    {
        return 'Fetch authoritative live price, offer price, description, warranty, shipping note, and variants for one product.';
    }

    public function validateArgs(array $args): array
    {
        if (empty($args['product_id']) || ! is_numeric($args['product_id']) || (int) $args['product_id'] <= 0) {
            return ['product_id must be a positive integer'];
        }

        return [];
    }

    public function execute(int $businessId, array $args): array
    {
        $productId = (int) $args['product_id'];
        $product = Product::where('business_id', $businessId)
            ->with('variants')
            ->find($productId);

        if (! $product || (int) $product->business_id !== $businessId) {
            return ['found' => false, 'product_id' => $productId];
        }

        $variants = $product->variants->map(fn ($v) => [
            'id' => (int) $v->id,
            'name' => (string) $v->name,
            'sku' => $v->sku,
            'effective_price' => $v->effectivePrice(),
            'available_stock' => $v->available(),
        ])->values()->all();

        $totalAvailable = $product->variants->isNotEmpty()
            ? (int) $product->variants->sum(fn ($v) => $v->available())
            : max(0, $product->available());

        return [
            'found' => true,
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'regular_price' => (float) $product->price,
            'effective_price' => $product->effectivePrice(),
            'offer_active' => $product->offerActive(),
            'offer_price' => $product->offerActive() ? (float) $product->offer_price : null,
            'available_stock' => $totalAvailable,
            'manage_stock' => (bool) $product->manage_stock,
            'short_description' => $product->short_description,
            'long_description' => $product->long_description,
            'warranty_policy' => $product->warranty_policy,
            'shipping_note' => $product->shipping_note,
            'variants' => $variants,
        ];
    }
}
