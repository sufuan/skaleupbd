<?php

// Goes in: app/Services/Integrations/WooProductProvisioner.php (new file).
// Owner order 2026-12-07: a WooCommerce product must land in the shop's own
// Inventory automatically. Before this, the import only recorded an
// "unmatched" row and the seller had to create the product by hand and match
// it — a non-technical seller never gets past that step.
//
// Resolution order for a product:
//   1. the SKU the site sent, matched against the shop's products
//   2. our generated SKU (WOO-<woo product id>) matched the same way
//   3. create a fresh local product from the Woo payload (name, price, stock)
// A mapping that already points at a product is never re-provisioned by the
// callers, so a seller's manual match always wins and re-imports never
// duplicate products.

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

class WooProductProvisioner
{
    public function provisionProduct(IntegrationConnection $conn, array $p): ?int
    {
        $businessId = (int) $conn->business_id;
        $externalId = (string) ($p['id'] ?? '');

        if ($externalId === '') {
            return null;
        }

        $sku = trim((string) ($p['sku'] ?? ''));

        if ($sku !== '') {
            $found = $this->findProductBySku($businessId, $sku);
            if ($found) {
                return $found;
            }
        }

        $generatedSku = 'WOO-' . $externalId;

        $found = $this->findProductBySku($businessId, $generatedSku);
        if ($found) {
            return $found;
        }

        $product = Product::create([
            'business_id'  => $businessId,
            'name'         => trim((string) ($p['name'] ?? '')) ?: ('Website product #' . $externalId),
            'sku'          => $sku !== '' ? $sku : $generatedSku,
            'price'        => $this->priceOf($p),
            'cost'         => 0,
            'stock_qty'    => $this->stockOf($p),
            'reserved_qty' => 0,
            'manage_stock' => (bool) ($p['manage_stock'] ?? true),
            'is_active'    => (($p['status'] ?? 'publish') === 'publish'),
        ]);

        return (int) $product->id;
    }

    /**
     * Ensure a Woo variation has a local variant under the given parent
     * product. Returns ['product_id' => int, 'variant_id' => int] or null.
     */
    public function provisionVariation(IntegrationConnection $conn, int $parentProductId, array $parent, array $v): ?array
    {
        $businessId   = (int) $conn->business_id;
        $parentExtId  = (string) ($parent['id'] ?? '');
        $variationId  = (string) ($v['id'] ?? '');

        if ($parentExtId === '' || $variationId === '') {
            return null;
        }

        $sku = trim((string) ($v['sku'] ?? ''));

        if ($sku !== '') {
            $found = $this->findVariantBySku($businessId, $sku);
            if ($found) {
                return $found;
            }
        }

        $generatedSku = 'WOO-' . $parentExtId . '-' . $variationId;

        $found = $this->findVariantBySku($businessId, $generatedSku);
        if ($found) {
            return $found;
        }

        $variant = ProductVariant::create([
            'business_id'  => $businessId,
            'product_id'   => $parentProductId,
            'name'         => $this->variationName($v),
            'sku'          => $sku !== '' ? $sku : $generatedSku,
            'price'        => $this->priceOf($v),
            'cost'         => 0,
            'stock_qty'    => $this->stockOf($v),
            'reserved_qty' => 0,
        ]);

        return ['product_id' => $parentProductId, 'variant_id' => (int) $variant->id];
    }

    private function findProductBySku(int $businessId, string $sku): ?int
    {
        $id = DB::table('products')
            ->where('business_id', $businessId)
            ->where('sku', $sku)
            ->value('id');

        return $id ? (int) $id : null;
    }

    private function findVariantBySku(int $businessId, string $sku): ?array
    {
        $row = DB::table('product_variants')
            ->where('business_id', $businessId)
            ->where('sku', $sku)
            ->first(['id', 'product_id']);

        return $row ? ['product_id' => (int) $row->product_id, 'variant_id' => (int) $row->id] : null;
    }

    private function priceOf(array $p): float
    {
        foreach (['price', 'regular_price', 'sale_price'] as $key) {
            $value = $p[$key] ?? null;
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return (float) $value;
            }
        }

        return 0.0;
    }

    private function stockOf(array $p): int
    {
        if (! empty($p['manage_stock']) && isset($p['stock_quantity']) && is_numeric($p['stock_quantity'])) {
            return (int) $p['stock_quantity'];
        }

        return 0;
    }

    private function variationName(array $v): string
    {
        $parts = [];

        foreach ((array) ($v['attributes'] ?? []) as $attr) {
            $name   = trim((string) ($attr['name'] ?? ''));
            $option = trim((string) ($attr['option'] ?? ''));
            if ($option !== '') {
                $parts[] = ($name !== '' ? $name . ': ' : '') . $option;
            }
        }

        return $parts ? implode(' / ', $parts) : ('Variation #' . (string) ($v['id'] ?? ''));
    }
}
