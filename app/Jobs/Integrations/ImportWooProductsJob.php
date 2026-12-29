<?php

// Goes in: app/Jobs/Integrations/ImportWooProductsJob.php (new file).
// Dispatched by RegisterWooWebhooksJob after a successful connection test.
// Fetches WooCommerce products in chunks of 50, upserts them into external_products,
// and auto-matches by SKU (same logic as custom-site product upsert in stage 2).
// Sets connection status to 'active' once complete (it was already set by connectAndRegister,
// but this confirms the product import finished).
//
// 2026-12-07 (owner order): a product with no SKU match is no longer left
// "unmatched" — WooProductProvisioner creates it in the shop's Inventory
// (name, price, stock from the site) and the row is stored matched.

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooProductProvisioner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportWooProductsJob implements ShouldQueue
{
    use Queueable;

    public int $tries   = 2;
    /** @var array<int, int> */
    public array $backoff = [30, 120];
    public int $timeout = 300; // 5 minutes; product imports can be large

    public function __construct(public int $connectionId, public int $page = 1)
    {
    }

    public function handle(WooCommerceClient $client, WooProductProvisioner $provisioner): void
    {
        $conn = IntegrationConnection::find($this->connectionId);

        if (! $conn || $conn->status === 'disabled') {
            return;
        }

        $creds = $conn->credentials_enc ?? [];
        $ck    = (string) ($creds['ck'] ?? '');
        $cs    = (string) ($creds['cs'] ?? '');

        $products = $client->getProducts($conn->site_url, $ck, $cs, $this->page, 50);

        if (empty($products)) {
            Log::info('integration.woo.products.import_done', ['connection_id' => $this->connectionId]);

            return;
        }

        $now = now();

        foreach ($products as $wooProduct) {
            $this->upsertProduct($conn, $wooProduct, $now, $provisioner);

            // Handle variable products: fetch and upsert each variation.
            if (($wooProduct['type'] ?? '') === 'variable') {
                $variations = $client->getVariations($conn->site_url, $ck, $cs, (int) ($wooProduct['id'] ?? 0));
                foreach ($variations as $variation) {
                    $this->upsertVariation($conn, $wooProduct, $variation, $now, $provisioner);
                }
            }
        }

        // If a full page was returned, there may be more — queue the next page.
        if (count($products) === 50) {
            dispatch(new self($this->connectionId, $this->page + 1));
        }
    }

    private function upsertProduct(IntegrationConnection $conn, array $p, \Carbon\Carbon $now, WooProductProvisioner $provisioner): void
    {
        $externalId = (string) ($p['id'] ?? '');
        $sku        = (string) ($p['sku'] ?? '');

        if ($externalId === '') {
            return;
        }

        $hash = sha1(json_encode([$sku, $p['name'] ?? null]));

        $existing = DB::table('external_products')
            ->where('connection_id', $conn->id)
            ->where('external_id', $externalId)
            ->where('external_variation_id', '')
            ->first(['id', 'state', 'product_id', 'hash']);

        if ($existing && $existing->product_id) {
            // Already linked (manual match or an earlier auto-create) — the
            // link wins, AND we backfill any missing photo / details from Woo
            // so existing Inventory products never stay without their images.
            if ($local = Product::where('business_id', (int) $conn->business_id)->find((int) $existing->product_id)) {
                $provisioner->hydrateProduct($local, $p, false);
            }
            if ($existing->state !== 'matched' || $existing->hash !== $hash) {
                DB::table('external_products')->where('id', $existing->id)->update([
                    'sku'        => $sku ?: null,
                    'state'      => 'matched',
                    'hash'       => $hash,
                    'updated_at' => $now,
                ]);
            }

            return;
        }

        // SKU match first; if the shop has no such product, create it in
        // Inventory from the site's data so the product simply arrives.
        $productId = $sku ? $this->matchBySku((int) $conn->business_id, $sku) : null;
        if ($productId) {
            if ($local = Product::where('business_id', (int) $conn->business_id)->find($productId)) {
                $provisioner->hydrateProduct($local, $p, false);
            }
        } else {
            $productId = $provisioner->provisionProduct($conn, $p);
        }
        $state = $productId ? 'matched' : 'unmatched';

        if (! $existing) {
            DB::table('external_products')->insert([
                'connection_id'         => $conn->id,
                'external_id'           => $externalId,
                'external_variation_id' => '',
                'sku'                   => $sku ?: null,
                'product_id'            => $productId,
                'state'                 => $state,
                'hash'                  => $hash,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        } else {
            DB::table('external_products')->where('id', $existing->id)->update([
                'sku'        => $sku ?: null,
                'product_id' => $productId,
                'state'      => $state,
                'hash'       => $hash,
                'updated_at' => $now,
            ]);
        }
    }

    private function upsertVariation(IntegrationConnection $conn, array $parent, array $v, \Carbon\Carbon $now, WooProductProvisioner $provisioner): void
    {
        $externalId  = (string) ($parent['id'] ?? '');
        $variationId = (string) ($v['id'] ?? '');
        $sku         = (string) ($v['sku'] ?? '');

        if ($externalId === '' || $variationId === '') {
            return;
        }

        $hash = sha1(json_encode([$sku]));

        $existing = DB::table('external_products')
            ->where('connection_id', $conn->id)
            ->where('external_id', $externalId)
            ->where('external_variation_id', $variationId)
            ->first(['id', 'state', 'product_id', 'variant_id']);

        if ($existing && $existing->variant_id) {
            return; // already linked — never overwrite an existing link
        }

        // The parent's local product: its mapping row was written just above.
        $parentProductId = DB::table('external_products')
            ->where('connection_id', $conn->id)
            ->where('external_id', $externalId)
            ->where('external_variation_id', '')
            ->value('product_id');

        if (! $parentProductId) {
            $parentProductId = $provisioner->provisionProduct($conn, $parent);
        }

        $link = null;
        if ($parentProductId) {
            $link = $provisioner->provisionVariation($conn, (int) $parentProductId, $parent, $v);
        }

        $productId = $link['product_id'] ?? null;
        $variantId = $link['variant_id'] ?? null;
        $state     = $variantId ? 'matched' : 'unmatched';

        if (! $existing) {
            DB::table('external_products')->insert([
                'connection_id'         => $conn->id,
                'external_id'           => $externalId,
                'external_variation_id' => $variationId,
                'sku'                   => $sku ?: null,
                'product_id'            => $productId,
                'variant_id'            => $variantId,
                'state'                 => $state,
                'hash'                  => $hash,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        } else {
            DB::table('external_products')->where('id', $existing->id)->update([
                'sku'        => $sku ?: null,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'state'      => $state,
                'hash'       => $hash,
                'updated_at' => $now,
            ]);
        }
    }

    private function matchBySku(int $businessId, string $sku): ?int
    {
        if ($sku === '') {
            return null;
        }

        return DB::table('products')  // ADAPT: table/column name
            ->where('business_id', $businessId)
            ->where('sku', $sku)
            ->value('id');
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ImportWooProductsJob failed permanently', [
            'connection_id' => $this->connectionId,
            'page' => $this->page,
            'error' => $e->getMessage(),
        ]);
    }
}
