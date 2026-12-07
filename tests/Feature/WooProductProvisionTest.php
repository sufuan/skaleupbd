<?php

// Goes in: tests/Feature/WooProductProvisionTest.php (new file).
// Owner order 2026-12-07: WooCommerce products must land in the shop's
// Inventory automatically on connect/import — not sit as "unmatched" rows
// the seller has to fix by hand. Covers the import job and the product
// webhook path, including idempotency and variable products.

namespace Tests\Feature;

use App\Jobs\Integrations\ImportWooProductsJob;
use App\Jobs\Integrations\ProcessWooWebhookJob;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Product;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooProductProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class WooProductProvisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function makeConnection(): IntegrationConnection
    {
        return IntegrationConnection::create([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'active',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat('a', 44),
            'failure_count'        => 0,
        ]);
    }

    private function wooClient(array $products, array $variations = []): WooCommerceClient
    {
        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getProducts')->andReturn($products);
        $client->shouldReceive('getVariations')->andReturn($variations);

        return $client;
    }

    private function runImport(IntegrationConnection $conn, WooCommerceClient $client): void
    {
        (new ImportWooProductsJob($conn->id))->handle($client, app(WooProductProvisioner::class));
    }

    // ------------------------------------------------------------------ import: auto-create

    public function test_import_creates_inventory_product_when_site_product_has_no_sku(): void
    {
        $conn = $this->makeConnection();

        $this->runImport($conn, $this->wooClient([
            ['id' => 501, 'name' => 'Woo Cap', 'sku' => '', 'type' => 'simple', 'status' => 'publish',
             'price' => '250', 'regular_price' => '250', 'manage_stock' => true, 'stock_quantity' => 43],
        ]));

        $product = Product::where('business_id', 1)->first();
        $this->assertNotNull($product, 'the website product must be created in Inventory');
        $this->assertSame('Woo Cap', $product->name);
        $this->assertSame('WOO-501', $product->sku);
        $this->assertEquals(250.0, (float) $product->price);
        $this->assertSame(43, (int) $product->stock_qty);

        $this->assertDatabaseHas('external_products', [
            'connection_id' => $conn->id,
            'external_id'   => '501',
            'product_id'    => $product->id,
            'state'         => 'matched',
        ]);
    }

    public function test_import_matches_existing_product_by_sku_without_creating(): void
    {
        $existing = Product::create([
            'business_id' => 1, 'name' => 'Local Panjabi', 'sku' => 'PNJ-1',
            'price' => 1200, 'cost' => 0, 'stock_qty' => 5, 'reserved_qty' => 0, 'is_active' => true,
        ]);

        $conn = $this->makeConnection();

        $this->runImport($conn, $this->wooClient([
            ['id' => 502, 'name' => 'Woo Panjabi', 'sku' => 'PNJ-1', 'type' => 'simple', 'status' => 'publish',
             'price' => '1300', 'regular_price' => '1300', 'manage_stock' => true, 'stock_quantity' => 14],
        ]));

        $this->assertSame(1, Product::where('business_id', 1)->count(), 'no duplicate product may be created');
        $this->assertDatabaseHas('external_products', [
            'connection_id' => $conn->id,
            'external_id'   => '502',
            'product_id'    => $existing->id,
            'state'         => 'matched',
        ]);
    }

    public function test_reimport_does_not_duplicate_the_auto_created_product(): void
    {
        $conn = $this->makeConnection();
        $payload = [
            ['id' => 501, 'name' => 'Woo Cap', 'sku' => '', 'type' => 'simple', 'status' => 'publish',
             'price' => '250', 'regular_price' => '250', 'manage_stock' => true, 'stock_quantity' => 43],
        ];

        $this->runImport($conn, $this->wooClient($payload));
        $this->runImport($conn, $this->wooClient($payload));

        $this->assertSame(1, Product::where('business_id', 1)->count());
        $this->assertSame(1, DB::table('external_products')->where('connection_id', $conn->id)->count());
    }

    public function test_previously_unmatched_row_is_provisioned_on_next_import(): void
    {
        $conn = $this->makeConnection();

        // The state the rehearsal found on 2026-12-07: an unmatched row, no product.
        DB::table('external_products')->insert([
            'connection_id' => $conn->id, 'external_id' => '501', 'external_variation_id' => '',
            'sku' => null, 'product_id' => null, 'state' => 'unmatched', 'hash' => 'old',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->runImport($conn, $this->wooClient([
            ['id' => 501, 'name' => 'Woo Cap', 'sku' => '', 'type' => 'simple', 'status' => 'publish',
             'price' => '250', 'regular_price' => '250', 'manage_stock' => true, 'stock_quantity' => 43],
        ]));

        $this->assertSame(1, Product::where('business_id', 1)->count());
        $this->assertDatabaseHas('external_products', [
            'connection_id' => $conn->id, 'external_id' => '501', 'state' => 'matched',
        ]);
    }

    // ------------------------------------------------------------------ import: variations

    public function test_variable_product_creates_parent_and_variant(): void
    {
        $conn = $this->makeConnection();

        $parent = ['id' => 601, 'name' => 'Woo Shirt', 'sku' => '', 'type' => 'variable', 'status' => 'publish',
                   'price' => '', 'regular_price' => '', 'manage_stock' => false, 'stock_quantity' => null];
        $variation = ['id' => 602, 'sku' => '', 'price' => '800', 'regular_price' => '800',
                      'manage_stock' => true, 'stock_quantity' => 9,
                      'attributes' => [['name' => 'Size', 'option' => 'L']]];

        $this->runImport($conn, $this->wooClient([$parent], [$variation]));

        $product = Product::where('business_id', 1)->where('sku', 'WOO-601')->first();
        $this->assertNotNull($product);

        $variant = DB::table('product_variants')
            ->where('product_id', $product->id)->where('sku', 'WOO-601-602')->first();
        $this->assertNotNull($variant, 'the variation must become a local variant');
        $this->assertSame('Size: L', $variant->name);
        $this->assertSame(9, (int) $variant->stock_qty);

        $this->assertDatabaseHas('external_products', [
            'connection_id'         => $conn->id,
            'external_id'           => '601',
            'external_variation_id' => '602',
            'variant_id'            => $variant->id,
            'state'                 => 'matched',
        ]);
    }

    // ------------------------------------------------------------------ webhook path

    public function test_product_created_webhook_provisions_the_product(): void
    {
        $conn = $this->makeConnection();

        $payload = ['id' => 701, 'name' => 'Webhook Kurta', 'sku' => '', 'type' => 'simple', 'status' => 'publish',
                    'price' => '950', 'regular_price' => '950', 'manage_stock' => true, 'stock_quantity' => 7];

        $event = IntegrationEvent::create([
            'connection_id' => $conn->id,
            'direction'     => 'in',
            'topic'         => 'product.created',
            'dedupe_key'    => 'test-product-created-701',
            'payload'       => json_encode($payload),
            'status'        => 'received',
        ]);

        $host = Mockery::mock(IntegrationHost::class);
        $host->shouldReceive('hasPoints')->andReturn(true);
        $importer = Mockery::mock(WooCommerceOrderImporter::class);

        (new ProcessWooWebhookJob($event->id))->handle($host, $importer, app(WooProductProvisioner::class));

        $product = Product::where('business_id', 1)->where('sku', 'WOO-701')->first();
        $this->assertNotNull($product, 'a product.created webhook must create the product in Inventory');
        $this->assertSame('Webhook Kurta', $product->name);
        $this->assertSame(7, (int) $product->stock_qty);

        $this->assertDatabaseHas('external_products', [
            'connection_id' => $conn->id, 'external_id' => '701',
            'product_id' => $product->id, 'state' => 'matched',
        ]);
        $this->assertSame('processed', $event->fresh()->status);
    }
}
