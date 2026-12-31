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

        $qty = isset($args['quantity']) && is_numeric($args['quantity']) && (float) $args['quantity'] > 0
            ? (float) $args['quantity']
            : 1.0;
        $deliveryCharge = isset($args['delivery_charge']) && is_numeric($args['delivery_charge'])
            ? (float) $args['delivery_charge']
            : null;
        $pricing = app(\App\Services\NegotiationService::class)->calculateLinePricing($product, $qty, null, $deliveryCharge);

        return [
            'found' => true,
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'sale_type' => (string) ($product->sale_type ?: 'single'),
            'unit_label' => (string) ($product->unit_label ?: 'পিস'),
            'units_per_pack' => (float) ($product->units_per_pack ?: 1),
            'min_order_qty' => (float) ($product->min_order_qty ?: 1),
            'qty_step' => (float) ($product->qty_step ?: 1),
            'volume_discounts' => is_array($product->volume_discounts) ? $product->volume_discounts : [],
            'regular_price' => (float) $product->price,
            'effective_price' => $product->effectivePrice(),
            'offer_active' => $product->offerActive(),
            'offer_price' => $product->offerActive() ? (float) $product->offer_price : null,
            'pricing_breakdown' => $pricing,
            'available_stock' => $totalAvailable,
            'manage_stock' => (bool) $product->manage_stock,
            'has_image' => ! empty($product->image),
            'gallery_count' => is_array($product->gallery) ? count(array_filter($product->gallery)) : 0,
            'short_description' => $product->short_description,
            'long_description' => $product->long_description,
            'warranty_policy' => $product->warranty_policy,
            'shipping_note' => $product->shipping_note,
            'variants' => $variants,
        ];
    }
}
