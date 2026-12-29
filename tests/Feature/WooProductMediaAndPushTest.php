<?php

namespace Tests\Feature;

use App\Jobs\Integrations\ImportWooProductsJob;
use App\Jobs\Integrations\ProcessWooWebhookJob;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceProductPushService;
use App\Services\Integrations\WooProductProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class WooProductMediaAndPushTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private IntegrationConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->biz = Business::create([
            'name'      => 'Zamzam Fashion',
            'public_id' => 'zamzam-shop',
            'status'    => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $this->biz->id,
            'balance'     => 100,
            'status'      => 'active',
        ]);
        $this->conn = IntegrationConnection::create([
            'business_id'          => $this->biz->id,
            'platform'             => 'woo',
            'site_url'             => 'https://shop.example.com',
            'status'               => 'active',
            'credentials_enc'      => ['ck' => 'ck_live', 'cs' => 'cs_live'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat('z', 44),
            'failure_count'        => 0,
        ]);
    }

    /** Minimal valid 1x1 PNG binary for realistic image download tests. */
    private function tinyPng(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );
    }

    public function test_woo_product_import_syncs_images_gallery_descriptions_category_pricing_and_specs(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response($this->tinyPng(), 200, ['Content-Type' => 'image/png']),
        ]);

        $wooProduct = [
            'id'                => 901,
            'name'              => 'দুই পিস জমজম এ প্লাস তিন পিস',
            'sku'               => 'ZZ-3PC',
            'type'              => 'simple',
            'status'            => 'publish',
            'price'             => '1500',
            'regular_price'     => '1800',
            'sale_price'        => '1500',
            'manage_stock'      => true,
            'stock_quantity'    => 25,
            'weight'            => '0.65',
            'short_description' => '<p>অরিজিনাল জমজম কটন থ্রি-পিস।</p>',
            'description'       => '<p>হাই কোয়ালিটি প্রিন্টেড কটন।</p><p>রং গ্যারান্টি আছে।</p>',
            'categories'        => [['id' => 12, 'name' => 'Three Piece']],
            'images'            => [
                ['id' => 1, 'src' => 'https://cdn.example.com/zamzam-main.png'],
                ['id' => 2, 'src' => 'https://cdn.example.com/zamzam-back.png'],
            ],
            'attributes'        => [
                ['name' => 'Fabric', 'options' => ['Cotton']],
                ['name' => 'Color', 'options' => ['Maroon', 'Blue']],
            ],
        ];

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getProducts')->andReturn([$wooProduct]);
        $client->shouldReceive('getVariations')->andReturn([]);

        (new ImportWooProductsJob($this->conn->id))->handle($client, app(WooProductProvisioner::class));

        $product = Product::where('business_id', $this->biz->id)->where('sku', 'ZZ-3PC')->firstOrFail();

        $this->assertNotEmpty($product->image);
        $this->assertStringStartsWith('products/woo-', (string) $product->image);
        Storage::disk('public')->assertExists((string) $product->image);
        $this->assertCount(1, (array) $product->gallery);
        Storage::disk('public')->assertExists((string) $product->gallery[0]);

        $this->assertSame('অরিজিনাল জমজম কটন থ্রি-পিস।', $product->short_description);
        $this->assertStringContainsString('রং গ্যারান্টি আছে।', (string) $product->long_description);
        $this->assertEquals(1800.0, (float) $product->price);
        $this->assertEquals(1800.0, (float) $product->original_price);
        $this->assertEquals(1500.0, (float) $product->offer_price);
        $this->assertEquals(1500.0, $product->effectivePrice());
        $this->assertEquals(0.65, (float) $product->weight);

        $cat = ProductCategory::find($product->category_id);
        $this->assertNotNull($cat);
        $this->assertSame('Three Piece', $cat->name);

        $this->assertSame('Cotton', $product->ai_specs['fabric'] ?? null);
        $this->assertSame('Maroon, Blue', $product->ai_specs['colors'] ?? null);
    }

    public function test_reimport_backfills_missing_image_and_details_on_already_linked_product(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response($this->tinyPng(), 200, ['Content-Type' => 'image/png']),
        ]);

        // Existing product imported before this fix: image & description were NULL
        $existing = Product::create([
            'business_id' => $this->biz->id,
            'name'        => 'Old Linked Dress',
            'sku'         => 'WOO-902',
            'price'       => 1500,
            'cost'        => 900,
            'stock_qty'   => 12,
            'is_active'   => true,
        ]);
        DB::table('external_products')->insert([
            'connection_id'         => $this->conn->id,
            'external_id'           => '902',
            'external_variation_id' => '',
            'sku'                   => 'WOO-902',
            'product_id'            => $existing->id,
            'state'                 => 'matched',
            'hash'                  => 'old-hash',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getProducts')->andReturn([[
            'id'                => 902,
            'name'              => 'Woo Renamed Dress',
            'sku'               => '',
            'type'              => 'simple',
            'status'            => 'publish',
            'price'             => '1500',
            'short_description' => '<p>Soft lawn cotton</p>',
            'images'            => [['src' => 'https://cdn.example.com/dress-902.png']],
        ]]);
        $client->shouldReceive('getVariations')->andReturn([]);

        (new ImportWooProductsJob($this->conn->id))->handle($client, app(WooProductProvisioner::class));

        $existing->refresh();
        $this->assertSame(1, Product::where('business_id', $this->biz->id)->count(), 'must not duplicate');
        $this->assertSame('Old Linked Dress', $existing->name, 'backfill keeps seller title');
        $this->assertNotEmpty($existing->image, 'missing image must be backfilled');
        $this->assertSame('Soft lawn cotton', $existing->short_description, 'missing description must be backfilled');
    }

    public function test_order_import_hydrates_missing_image_and_provisions_unlinked_woo_product_with_photo(): void
    {
        Http::fake([
            'https://cdn.example.com/*' => Http::response($this->tinyPng(), 200, ['Content-Type' => 'image/png']),
        ]);

        // Product 1: already linked, missing image
        $linked = Product::create([
            'business_id' => $this->biz->id,
            'name'        => 'Linked Saree',
            'sku'         => 'SR-1',
            'price'       => 2200,
            'cost'        => 1200,
            'stock_qty'   => 10,
            'is_active'   => true,
        ]);
        DB::table('external_products')->insert([
            'connection_id'         => $this->conn->id,
            'external_id'           => '301',
            'external_variation_id' => '',
            'sku'                   => 'SR-1',
            'product_id'            => $linked->id,
            'state'                 => 'matched',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        // Incoming WooCommerce order has BOTH linked (301) and brand-new unlinked (302) items with photos
        $wooOrder = [
            'id'             => 1055,
            'status'         => 'processing',
            'total'          => '3760',
            'shipping_total' => '60',
            'discount_total' => '0',
            'billing'        => [
                'first_name' => 'Amina',
                'last_name'  => 'Begum',
                'phone'      => '01711223344',
                'address_1'  => 'Dhanmondi',
                'city'       => 'Dhaka',
            ],
            'line_items'     => [
                [
                    'product_id'   => 301,
                    'variation_id' => 0,
                    'name'         => 'Linked Saree',
                    'sku'          => 'SR-1',
                    'quantity'     => 1,
                    'subtotal'     => '2200',
                    'price'        => 2200,
                    'image'        => ['id' => 10, 'src' => 'https://cdn.example.com/saree-301.png'],
                ],
                [
                    'product_id'   => 302,
                    'variation_id' => 0,
                    'name'         => 'Zamzam Three Piece',
                    'sku'          => 'ZZ-302',
                    'quantity'     => 1,
                    'subtotal'     => '1500',
                    'price'        => 1500,
                    'image'        => ['id' => 11, 'src' => 'https://cdn.example.com/zz-302.png'],
                ],
            ],
        ];

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($this->conn, $wooOrder, []);
        $this->assertNotNull($orderId);

        // Linked product now has its photo hydrated
        $this->assertNotEmpty($linked->fresh()->image);

        // Brand-new product from order was auto-provisioned into Inventory WITH its photo
        $newProd = Product::where('business_id', $this->biz->id)->where('sku', 'ZZ-302')->first();
        $this->assertNotNull($newProd);
        $this->assertSame('Zamzam Three Piece', $newProd->name);
        $this->assertEquals(1500.0, (float) $newProd->price);
        $this->assertNotEmpty($newProd->image);
        $this->assertDatabaseHas('external_products', [
            'connection_id' => $this->conn->id,
            'external_id'   => '302',
            'product_id'    => $newProd->id,
            'state'         => 'matched',
        ]);
    }

    public function test_inventory_to_woo_push_creates_updates_and_prevents_webhook_echo_loop(): void
    {
        $product = Product::create([
            'business_id'       => $this->biz->id,
            'name'              => 'Premium Cotton Panjabi',
            'sku'               => 'PNJ-99',
            'price'             => 1650,
            'cost'              => 950,
            'stock_qty'         => 15,
            'manage_stock'      => true,
            'is_active'         => true,
            'short_description' => 'Pure Egyptian cotton',
            'image'             => 'https://scalenowbd.com/storage/products/panjabi.jpg',
        ]);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('createProduct')
            ->once()
            ->withArgs(function ($siteUrl, $ck, $cs, $payload) {
                return $siteUrl === 'https://shop.example.com'
                    && $payload['name'] === 'Premium Cotton Panjabi'
                    && $payload['sku'] === 'PNJ-99'
                    && $payload['regular_price'] === '1650.00'
                    && ($payload['images'][0]['src'] ?? null) === 'https://scalenowbd.com/storage/products/panjabi.jpg';
            })
            ->andReturn(['id' => 8801, 'images' => [['src' => 'https://shop.example.com/wp-content/uploads/panjabi.jpg']]]);

        $svc = new WooCommerceProductPushService($client);
        $this->assertTrue($svc->pushProduct($this->conn, $product, true));

        $this->assertDatabaseHas('external_products', [
            'connection_id' => $this->conn->id,
            'external_id'   => '8801',
            'product_id'    => $product->id,
            'state'         => 'matched',
        ]);

        // Echo webhook immediately after our push must be skipped (no infinite loop!)
        $event = IntegrationEvent::create([
            'connection_id' => $this->conn->id,
            'direction'     => 'in',
            'topic'         => 'product.updated',
            'dedupe_key'    => 'echo-8801',
            'payload'       => json_encode(['id' => 8801, 'name' => 'Echo Name', 'sku' => 'PNJ-99']),
            'status'        => 'received',
        ]);
        $host = Mockery::mock(IntegrationHost::class);
        $host->shouldReceive('hasPoints')->andReturn(true);
        $importer = Mockery::mock(WooCommerceOrderImporter::class);

        (new ProcessWooWebhookJob($event->id))->handle($host, $importer, app(WooProductProvisioner::class));

        $this->assertSame('skipped', $event->fresh()->status);
        $this->assertSame('Premium Cotton Panjabi', $product->fresh()->name);
    }
}
