<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Pushes product details (name, SKU, regular/sale price, descriptions,
 * stock, and public HTTPS images) from local Inventory to a connected
 * WooCommerce store.
 *
 * - Runs asynchronously from PushWooProductJob (never inline in a web request).
 * - Uses a short-lived echo cache key so WooCommerce's resulting
 *   product.created / product.updated webhook does not loop back.
 * - Never sends images when the local product has no public HTTPS image URLs,
 *   so editing text fields never wipes existing WooCommerce photos.
 */
final class WooCommerceProductPushService
{
    public function __construct(
        private readonly WooCommerceClient $client,
    ) {}

    public static function echoCacheKey(int $connectionId, int $wooProductId): string
    {
        return "woo:product_push_echo:{$connectionId}:{$wooProductId}";
    }

    public static function isEcho(int $connectionId, int $wooProductId): bool
    {
        return Cache::has(self::echoCacheKey($connectionId, $wooProductId));
    }

    public function pushProduct(IntegrationConnection $conn, Product $product, bool $createIfMissing = true): bool
    {
        if ($conn->status !== 'active' || $conn->platform !== 'woo') {
            return false;
        }

        // Packaging wraps are internal fulfillment supplies, never store listings.
        if ($product->type === 'wrap') {
            return false;
        }

        $creds = $conn->credentials_enc ?? [];
        $ck = (string) ($creds['ck'] ?? '');
        $cs = (string) ($creds['cs'] ?? '');
        if ($ck === '' || $cs === '' || empty($conn->site_url)) {
            return false;
        }

        $mapping = DB::table('external_products')
            ->where('connection_id', $conn->id)
            ->where('product_id', $product->id)
            ->where('external_variation_id', '')
            ->first(['id', 'external_id', 'sku']);

        $payload = $this->buildPayload($product);
        $available = $product->available();

        if ($mapping && (int) $mapping->external_id > 0) {
            $wooId = (int) $mapping->external_id;
            Cache::put(self::echoCacheKey($conn->id, $wooId), true, now()->addSeconds(120));

            $this->client->updateProduct((string) $conn->site_url, $ck, $cs, $wooId, $payload);

            DB::table('external_products')
                ->where('id', $mapping->id)
                ->update([
                    'sku'               => $product->sku ?: null,
                    'last_pushed_stock' => $available,
                    'updated_at'        => now(),
                ]);

            Log::info('WooProductPush: updated Woo product', [
                'connection_id' => $conn->id,
                'product_id'    => $product->id,
                'woo_id'        => $wooId,
            ]);

            return true;
        }

        if (! $createIfMissing) {
            return false;
        }

        $created = $this->client->createProduct((string) $conn->site_url, $ck, $cs, $payload);
        $wooId = (int) ($created['id'] ?? 0);

        if ($wooId <= 0) {
            return false;
        }

        Cache::put(self::echoCacheKey($conn->id, $wooId), true, now()->addSeconds(120));

        $now = now();
        $firstImage = (string) ($created['images'][0]['src'] ?? '');
        $hash = sha1(json_encode([$product->sku, $product->name, (string) $product->price, $firstImage]));

        DB::table('external_products')->updateOrInsert(
            [
                'connection_id'         => $conn->id,
                'external_id'           => (string) $wooId,
                'external_variation_id' => '',
            ],
            [
                'sku'               => $product->sku ?: null,
                'product_id'        => $product->id,
                'state'             => 'matched',
                'hash'              => $hash,
                'last_pushed_stock' => $available,
                'created_at'        => $now,
                'updated_at'        => $now,
            ]
        );

        Log::info('WooProductPush: created Woo product', [
            'connection_id' => $conn->id,
            'product_id'    => $product->id,
            'woo_id'        => $wooId,
        ]);

        return true;
    }

    /**
     * Build a WooCommerce REST API v3 product payload from a local Product.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(Product $product): array
    {
        $regular = (float) ($product->original_price && (float) $product->original_price > (float) $product->price
            ? $product->original_price
            : $product->price);
        $sale = $product->offerActive() && (float) $product->offer_price > 0 && (float) $product->offer_price < $regular
            ? (float) $product->offer_price
            : null;

        $available = $product->available();

        $payload = [
            'name'           => (string) $product->name,
            'type'           => 'simple',
            'status'         => $product->is_active ? 'publish' : 'draft',
            'regular_price'  => number_format(max(0.0, $regular), 2, '.', ''),
            'sale_price'     => $sale !== null ? number_format($sale, 2, '.', '') : '',
            'manage_stock'   => (bool) $product->manage_stock,
            'stock_quantity' => $available,
            'stock_status'   => ($available > 0 || ! $product->manage_stock) ? 'instock' : 'outofstock',
        ];

        $sku = trim((string) ($product->sku ?? ''));
        if ($sku !== '') {
            $payload['sku'] = $sku;
        }

        if ($product->short_description !== null && trim((string) $product->short_description) !== '') {
            $payload['short_description'] = (string) $product->short_description;
        }

        if ($product->long_description !== null && trim((string) $product->long_description) !== '') {
            $payload['description'] = (string) $product->long_description;
        }

        if ($product->weight !== null && (float) $product->weight > 0) {
            $payload['weight'] = (string) $product->weight;
        }

        $images = $this->publicImageUrls($product);
        if ($images !== []) {
            $payload['images'] = array_map(fn (string $u) => ['src' => $u], $images);
        }

        return $payload;
    }

    /**
     * Collect public HTTPS image URLs that WooCommerce's server can fetch.
     *
     * @return list<string>
     */
    private function publicImageUrls(Product $product): array
    {
        $raw = [];
        if (! empty($product->image)) {
            $raw[] = (string) $product->image;
        }
        foreach ((array) ($product->gallery ?? []) as $g) {
            $s = trim((string) $g);
            if ($s !== '') {
                $raw[] = $s;
            }
        }

        $urls = [];
        foreach (array_unique($raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '' || str_starts_with(strtolower($entry), 'blob:') || str_starts_with(strtolower($entry), 'data:')) {
                continue;
            }
            $full = preg_match('#^https?://#i', $entry)
                ? $entry
                : url(str_starts_with($entry, '/') ? $entry : '/storage/' . ltrim($entry, '/'));

            if (! str_starts_with(strtolower($full), 'https://')) {
                continue;
            }
            try {
                SafeHttp::validateShape($full);
                $urls[] = $full;
            } catch (UnsafeUrlException) {
                continue;
            }
        }

        return array_values(array_slice(array_unique($urls), 0, 8));
    }
}
