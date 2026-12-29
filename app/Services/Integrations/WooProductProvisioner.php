<?php

// Goes in: app/Services/Integrations/WooProductProvisioner.php
// Owner order 2026-12-07 & 2026-12-29: a WooCommerce product must land in
// the shop's own Inventory automatically WITH its product photos (main image +
// gallery) and available details (descriptions, category, regular/sale price,
// weight, attributes/specs).
//
// Resolution order for a product:
//   1. the SKU the site sent, matched against the shop's products
//   2. our generated SKU (WOO-<woo product id>) matched the same way
//   3. create a fresh local product from the Woo payload (name, price, stock,
//      images, descriptions, category, weight, specs)
// Existing matched products are hydrated (only empty fields filled by default;
// full sync on product.updated webhook) without duplicating products.

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Services\Ai\SchemaGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
                if ($existing = Product::where('business_id', $businessId)->find($found)) {
                    $this->hydrateProduct($existing, $p, false);
                }

                return $found;
            }
        }

        $generatedSku = 'WOO-' . $externalId;

        $found = $this->findProductBySku($businessId, $generatedSku);
        if ($found) {
            if ($existing = Product::where('business_id', $businessId)->find($found)) {
                $this->hydrateProduct($existing, $p, false);
            }

            return $found;
        }

        $pricing = $this->pricingOf($p);
        [$mainImage, $gallery] = $this->resolveImages($p);
        $categoryId = $this->resolveCategoryId($businessId, $p);
        $shortDesc = $this->cleanText($p['short_description'] ?? null, 1500);
        $longDesc = $this->cleanText($p['description'] ?? null, 8000);
        $weight = $this->weightOf($p);

        $attrs = [
            'business_id'       => $businessId,
            'name'              => trim((string) ($p['name'] ?? '')) ?: ('Website product #' . $externalId),
            'sku'               => $sku !== '' ? $sku : $generatedSku,
            'price'             => $pricing['price'],
            'original_price'    => $pricing['original_price'],
            'offer_price'       => $pricing['offer_price'],
            'cost'              => 0,
            'stock_qty'         => $this->stockOf($p),
            'reserved_qty'      => 0,
            'manage_stock'      => (bool) ($p['manage_stock'] ?? true),
            'is_active'         => (($p['status'] ?? 'publish') === 'publish'),
            'image'             => $mainImage,
            'gallery'           => $gallery ?: null,
            'category_id'       => $categoryId,
            'short_description' => $shortDesc,
            'long_description'  => $longDesc,
            'weight'            => $weight,
        ];

        if (SchemaGuard::hasColumn('products', 'ai_specs')) {
            $specs = $this->extractSpecs($p);
            if ($specs !== null) {
                $attrs['ai_specs'] = $specs;
            }
        }

        $product = Product::create($attrs);

        return (int) $product->id;
    }

    /**
     * Hydrate an existing local Inventory product with WooCommerce photos and
     * details. When $overwrite is false (import / backfill), only missing
     * fields are populated so seller edits are preserved. When $overwrite is
     * true (product.updated webhook), changed Woo fields refresh the local
     * product while never wiping an existing local image if Woo sends none.
     */
    public function hydrateProduct(Product $product, array $p, bool $overwrite = false): bool
    {
        $updates = [];

        $hasIncomingImages = ! empty($p['images']) || ! empty($p['image']['src']);
        $needsMainImage = empty($product->image);
        $needsGallery = empty($product->gallery);

        if ($hasIncomingImages && ($overwrite || $needsMainImage || $needsGallery)) {
            [$mainImage, $gallery] = $this->resolveImages($p);
            if ($mainImage !== null && ($overwrite || $needsMainImage)) {
                $updates['image'] = $mainImage;
            }
            if ($gallery !== [] && ($overwrite || $needsGallery)) {
                $updates['gallery'] = $gallery;
            }
        }

        $shortDesc = $this->cleanText($p['short_description'] ?? null, 1500);
        if ($shortDesc !== null && ($overwrite || trim((string) $product->short_description) === '')) {
            $updates['short_description'] = $shortDesc;
        }

        $longDesc = $this->cleanText($p['description'] ?? null, 8000);
        if ($longDesc !== null && ($overwrite || trim((string) $product->long_description) === '')) {
            $updates['long_description'] = $longDesc;
        }

        if ($overwrite || empty($product->category_id)) {
            $catId = $this->resolveCategoryId((int) $product->business_id, $p);
            if ($catId !== null) {
                $updates['category_id'] = $catId;
            }
        }

        $weight = $this->weightOf($p);
        if ($weight !== null && ($overwrite || empty($product->weight))) {
            $updates['weight'] = $weight;
        }

        if (SchemaGuard::hasColumn('products', 'ai_specs')) {
            $specs = $this->extractSpecs($p);
            if ($specs !== null && ($overwrite || empty($product->ai_specs))) {
                $updates['ai_specs'] = $specs;
            }
        }

        if ($overwrite) {
            $name = trim((string) ($p['name'] ?? ''));
            if ($name !== '') {
                $updates['name'] = $name;
            }
            $pricing = $this->pricingOf($p);
            if ($pricing['price'] > 0) {
                $updates['price'] = $pricing['price'];
                $updates['original_price'] = $pricing['original_price'];
                $updates['offer_price'] = $pricing['offer_price'];
            }
            if (isset($p['status'])) {
                $updates['is_active'] = ($p['status'] === 'publish');
            }
        } elseif ((float) $product->price <= 0) {
            $pricing = $this->pricingOf($p);
            if ($pricing['price'] > 0) {
                $updates['price'] = $pricing['price'];
                $updates['original_price'] = $pricing['original_price'];
                $updates['offer_price'] = $pricing['offer_price'];
            }
        }

        if ($updates === []) {
            return false;
        }

        $product->fill($updates)->save();

        return true;
    }

    /**
     * When a WooCommerce order arrives and carries a line_item image, fill any
     * missing main photo on the matched local Inventory product immediately.
     */
    public function hydrateFromOrderLineItem(Product $product, array $lineItem): bool
    {
        if (! empty($product->image)) {
            return false;
        }

        $src = $this->extractSingleImageSrc($lineItem);
        if ($src === null) {
            return false;
        }

        $stored = $this->persistWooImage($src);
        if ($stored === null) {
            return false;
        }

        $product->image = $stored;
        $product->save();

        return true;
    }

    /**
     * Ensure a WooCommerce order line item with a real product_id has a local
     * Inventory product and external_products link (with its line-item photo).
     * Never throws — returns null if the line item has no product_id.
     */
    public function provisionFromOrderLineItem(IntegrationConnection $conn, array $lineItem): ?int
    {
        $wooProductId = (int) ($lineItem['product_id'] ?? 0);
        if ($wooProductId <= 0) {
            return null;
        }

        $qty = max(1, (int) ($lineItem['quantity'] ?? 1));
        $unitPrice = isset($lineItem['price']) && is_numeric($lineItem['price'])
            ? (float) $lineItem['price']
            : (max(0.0, (float) ($lineItem['subtotal'] ?? 0)) / $qty);

        $syntheticPayload = [
            'id'           => $wooProductId,
            'name'         => (string) ($lineItem['name'] ?? ''),
            'sku'          => (string) ($lineItem['sku'] ?? ''),
            'price'        => (string) round(max(0.0, $unitPrice), 2),
            'status'       => 'publish',
            'manage_stock' => true,
            'stock_quantity' => 0,
        ];

        $imgSrc = $this->extractSingleImageSrc($lineItem);
        if ($imgSrc !== null) {
            $syntheticPayload['images'] = [['src' => $imgSrc]];
        }

        $productId = $this->provisionProduct($conn, $syntheticPayload);
        if (! $productId) {
            return null;
        }

        $sku = trim((string) ($lineItem['sku'] ?? ''));
        $now = now();
        $existing = DB::table('external_products')
            ->where('connection_id', $conn->id)
            ->where('external_id', (string) $wooProductId)
            ->where('external_variation_id', '')
            ->first(['id', 'product_id']);

        if (! $existing) {
            DB::table('external_products')->insert([
                'connection_id'         => $conn->id,
                'external_id'           => (string) $wooProductId,
                'external_variation_id' => '',
                'sku'                   => $sku ?: null,
                'product_id'            => $productId,
                'state'                 => 'matched',
                'hash'                  => sha1(json_encode([$sku, $syntheticPayload['name']])),
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        } elseif (! $existing->product_id) {
            DB::table('external_products')->where('id', $existing->id)->update([
                'sku'        => $sku ?: null,
                'product_id' => $productId,
                'state'      => 'matched',
                'updated_at' => $now,
            ]);
        }

        return $productId;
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

        // If the parent product still has no photo, a variation photo can fill it.
        $varImg = $this->extractSingleImageSrc($v);
        if ($varImg !== null) {
            $parentModel = Product::where('business_id', $businessId)->find($parentProductId);
            if ($parentModel && empty($parentModel->image)) {
                $stored = $this->persistWooImage($varImg);
                if ($stored !== null) {
                    $parentModel->image = $stored;
                    $parentModel->save();
                }
            }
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

    // ------------------------------------------------------------------ image & detail helpers

    /**
     * Resolve WooCommerce product images into [mainImage, gallery[]].
     * Downloads locally to public storage when reachable so photos never break
     * due to hotlink rules; falls back to the validated HTTPS URL if download
     * fails so the photo always shows in Inventory.
     *
     * @return array{0: ?string, 1: list<string>}
     */
    private function resolveImages(array $p): array
    {
        $urls = [];
        foreach ((array) ($p['images'] ?? []) as $img) {
            $src = is_array($img) ? trim((string) ($img['src'] ?? '')) : trim((string) $img);
            if ($this->isValidImageUrl($src)) {
                $urls[] = $src;
            }
        }
        if ($urls === [] && ($single = $this->extractSingleImageSrc($p)) !== null) {
            $urls[] = $single;
        }
        $urls = array_values(array_unique(array_slice($urls, 0, 8)));

        if ($urls === []) {
            return [null, []];
        }

        $stored = [];
        foreach ($urls as $url) {
            $path = $this->persistWooImage($url);
            if ($path !== null) {
                $stored[] = $path;
            }
        }

        if ($stored === []) {
            return [null, []];
        }

        $main = array_shift($stored);

        return [$main, array_values($stored)];
    }

    private function extractSingleImageSrc(array $payload): ?string
    {
        $img = $payload['image'] ?? null;
        $src = is_array($img) ? trim((string) ($img['src'] ?? '')) : (is_string($img) ? trim($img) : '');

        return $this->isValidImageUrl($src) ? $src : null;
    }

    private function isValidImageUrl(string $url): bool
    {
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return false;
        }
        // Skip WooCommerce's built-in blank placeholder image.
        if (str_contains(strtolower($url), 'woocommerce-placeholder')) {
            return false;
        }

        return true;
    }

    /**
     * Download a WooCommerce image into public disk (`products/woo-<hash>.<ext>`)
     * with SSRF shape checks and content verification. Falls back to the clean
     * external http(s) URL if download is unavailable so the product still gets
     * its real image.
     */
    private function persistWooImage(string $url): ?string
    {
        if (! $this->isValidImageUrl($url)) {
            return null;
        }

        $hash = substr(sha1($url), 0, 24);
        foreach (['jpg', 'png', 'webp', 'gif'] as $ext) {
            $existingPath = 'products/woo-' . $hash . '.' . $ext;
            if (Storage::disk('public')->exists($existingPath)) {
                return $existingPath;
            }
        }

        try {
            // Only attempt server-side download for public HTTPS URLs.
            if (str_starts_with(strtolower($url), 'https://')) {
                SafeHttp::validateShape($url);
                $resp = Http::timeout(8)
                    ->withHeaders(['User-Agent' => 'ScalenowBd/1.0 (+https://scalenowbd.com)'])
                    ->withOptions(['allow_redirects' => true, 'max_redirects' => 2])
                    ->get($url);

                if ($resp->successful()) {
                    $body = $resp->body();
                    if ($body !== '' && strlen($body) <= 5 * 1024 * 1024 && @getimagesizefromstring($body) !== false) {
                        $mime = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
                        $ext = [
                            'image/jpeg' => 'jpg',
                            'image/jpg'  => 'jpg',
                            'image/png'  => 'png',
                            'image/webp' => 'webp',
                            'image/gif'  => 'gif',
                        ][$mime] ?? null;
                        if ($ext === null) {
                            $urlExt = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
                            if (in_array($urlExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                                $ext = $urlExt === 'jpeg' ? 'jpg' : $urlExt;
                            }
                        }
                        if ($ext !== null) {
                            $path = 'products/woo-' . $hash . '.' . $ext;
                            Storage::disk('public')->put($path, $body);

                            return $path;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::info('WooProductProvisioner: image download fallback to URL', [
                'host'  => parse_url($url, PHP_URL_HOST) ?: 'invalid',
                'error' => substr($e->getMessage(), 0, 140),
            ]);
        }

        return $url;
    }

    private function resolveCategoryId(int $businessId, array $p): ?int
    {
        $cats = (array) ($p['categories'] ?? []);
        if ($cats === []) {
            return null;
        }

        $picked = null;
        foreach ($cats as $cat) {
            $name = trim(html_entity_decode((string) ($cat['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($name === '') {
                continue;
            }
            if (strtolower($name) !== 'uncategorized') {
                $picked = $name;
                break;
            }
            $picked ??= $name;
        }

        if ($picked === null) {
            return null;
        }

        $row = ProductCategory::firstOrCreate(
            ['business_id' => $businessId, 'name' => mb_substr($picked, 0, 120)],
        );

        return (int) $row->id;
    }

    private function cleanText(mixed $html, int $maxLen): ?string
    {
        $raw = (string) ($html ?? '');
        if (trim($raw) === '') {
            return null;
        }

        $withBreaks = preg_replace('/<\s*(br|\/p|\/div|\/li|\/h[1-6])\b[^>]*>/i', "\n", $raw);
        $plain = html_entity_decode(strip_tags((string) $withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace("/[ \t]+/", ' ', $plain);
        $plain = preg_replace("/\n{3,}/", "\n\n", (string) $plain);
        $plain = trim((string) $plain);

        return $plain !== '' ? mb_substr($plain, 0, $maxLen) : null;
    }

    /**
     * @return array{price: float, original_price: ?float, offer_price: ?float}
     */
    private function pricingOf(array $p): array
    {
        $regular = isset($p['regular_price']) && $p['regular_price'] !== '' && is_numeric($p['regular_price'])
            ? (float) $p['regular_price']
            : null;
        $sale = isset($p['sale_price']) && $p['sale_price'] !== '' && is_numeric($p['sale_price'])
            ? (float) $p['sale_price']
            : null;
        $price = $this->priceOf($p);

        if ($regular !== null && $sale !== null && $sale > 0 && $sale < $regular) {
            return [
                'price'          => $regular,
                'original_price' => $regular,
                'offer_price'    => $sale,
            ];
        }

        return [
            'price'          => $price,
            'original_price' => $regular && $regular > $price ? $regular : null,
            'offer_price'    => null,
        ];
    }

    private function weightOf(array $p): ?float
    {
        $w = $p['weight'] ?? null;
        if ($w !== null && $w !== '' && is_numeric($w) && (float) $w > 0) {
            return round((float) $w, 3);
        }

        return null;
    }

    /**
     * Map WooCommerce product attributes (Color, Fabric, Size, etc.) into our
     * structured ai_specs array so both Inventory and AI replies know them.
     *
     * @return array<string, string>|null
     */
    private function extractSpecs(array $p): ?array
    {
        $attributes = (array) ($p['attributes'] ?? []);
        if ($attributes === []) {
            return null;
        }

        $specs = [];
        $extra = [];

        foreach ($attributes as $attr) {
            if (! is_array($attr)) {
                continue;
            }
            $name = trim((string) ($attr['name'] ?? ''));
            $options = array_values(array_filter(array_map(
                fn ($v) => trim((string) $v),
                (array) ($attr['options'] ?? (isset($attr['option']) ? [$attr['option']] : []))
            )));
            if ($name === '' || $options === []) {
                continue;
            }
            $val = implode(', ', $options);
            $low = strtolower($name);

            if (str_contains($low, 'color') || str_contains($low, 'colour') || str_contains($low, 'কালার') || str_contains($low, 'রং')) {
                $specs['colors'] = mb_substr($val, 0, 200);
            } elseif (str_contains($low, 'fabric') || str_contains($low, 'material') || str_contains($low, 'কাপড়') || str_contains($low, 'কাপড়')) {
                $specs['fabric'] = mb_substr($val, 0, 160);
            } elseif (str_contains($low, 'width') || str_contains($low, 'বহর')) {
                $specs['width'] = mb_substr($val, 0, 80);
            } elseif (str_contains($low, 'yard') || str_contains($low, 'length') || str_contains($low, 'গজ') || str_contains($low, 'মাপ')) {
                $specs['yards'] = mb_substr($val, 0, 80);
            } elseif (str_contains($low, 'design') || str_contains($low, 'ডিজাইন')) {
                $specs['designs'] = mb_substr($val, 0, 200);
            } else {
                $extra[] = "{$name}: {$val}";
            }
        }

        if ($extra !== []) {
            $specs['extra_notes'] = mb_substr(implode(' | ', $extra), 0, 300);
        }

        return $specs !== [] ? $specs : null;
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
