<?php

// Goes in: tests/Feature/WooHistoryImportTest.php (new file).
// Owner order 2026-12-09: at connect time the seller picks how many
// days of old WooCommerce orders to bring in (24 hours / 7 days /
// 30 days / none) and the import runs immediately. Covers the wizard
// endpoint (validation, "only new orders", dispatch) and the job
// itself: finished orders land as records with their real Woo dates
// and totals — no points charged, no stock moved — while still-open
// orders go through the normal live importer.

namespace Tests\Feature;

use App\Jobs\Integrations\ImportWooHistoryJob;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class WooHistoryImportTest extends TestCase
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

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    // ------------------------------------------------------------------ endpoint

    public function test_import_history_rejects_a_day_choice_we_do_not_offer(): void
    {
        $this->makeConnection();

        $this->actingAs($this->seller())
            ->postJson('/storefront/integrations/woo/import-history', ['days' => 5])
            ->assertStatus(422);
    }

    public function test_zero_days_marks_the_wizard_skipped_and_dispatches_nothing(): void
    {
        Queue::fake();
        $conn = $this->makeConnection();

        $this->actingAs($this->seller())
            ->postJson('/storefront/integrations/woo/import-history', ['days' => 0])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('connection.history_status', 'skipped');

        $fresh = $conn->fresh();
        $this->assertSame('skipped', $fresh->woo_history_status);
        $this->assertSame(0, $fresh->woo_history_days);
        Queue::assertNotPushed(ImportWooHistoryJob::class);
    }

    public function test_seven_days_marks_queued_and_dispatches_the_import_job(): void
    {
        Queue::fake();
        $conn = $this->makeConnection();

        $this->actingAs($this->seller())
            ->postJson('/storefront/integrations/woo/import-history', ['days' => 7])
            ->assertOk()
            ->assertJsonPath('connection.history_status', 'queued');

        $fresh = $conn->fresh();
        $this->assertSame('queued', $fresh->woo_history_status);
        $this->assertSame(7, $fresh->woo_history_days);
        Queue::assertPushed(ImportWooHistoryJob::class);
    }

    // ------------------------------------------------------------------ the job

    public function test_job_imports_finished_orders_as_records_and_open_orders_live(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $product = Product::create([
            'business_id' => 1, 'name' => 'Baseball Cap', 'sku' => 'CAP-1',
            'price' => 350, 'cost' => 200, 'stock_qty' => 10, 'reserved_qty' => 0, 'is_active' => true,
        ]);
        DB::table('external_products')->insert([
            'connection_id' => $conn->id, 'external_id' => '501', 'external_variation_id' => '',
            'sku' => 'CAP-1', 'product_id' => $product->id, 'state' => 'matched', 'hash' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $completed = [
            'id' => 9001, 'status' => 'completed',
            'date_created_gmt' => '2026-11-25T10:15:00',
            'date_completed_gmt' => '2026-11-26T12:00:00',
            'payment_method' => 'cod', 'payment_method_title' => 'Cash on delivery',
            'customer_note' => '',
            'billing' => [
                'first_name' => 'Hist', 'last_name' => 'Buyer', 'phone' => '01722222222',
                'address_1' => 'House 9, Road 3', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items' => [
                ['product_id' => 501, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => 'CAP-1', 'quantity' => 2, 'subtotal' => '700'],
            ],
            'discount_total' => '0', 'shipping_total' => '60', 'total' => '760',
        ];

        $processing = [
            'id' => 9002, 'status' => 'processing',
            'date_created_gmt' => '2026-11-28T09:00:00',
            'billing' => [
                'first_name' => 'Live', 'last_name' => 'Buyer', 'phone' => '01733333333',
                'address_1' => 'House 4, Road 8', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items' => [
                ['product_id' => 501, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => 'CAP-1', 'quantity' => 1, 'subtotal' => '350'],
            ],
            'discount_total' => '0', 'shipping_total' => '60', 'total' => '410',
        ];

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getOrdersCreatedAfter')->andReturn([$completed, $processing], []);

        (new ImportWooHistoryJob($conn->id, 30))->handle(app(WooCommerceOrderImporter::class), $client);

        // The finished order is a record: Delivered, wearing its own Woo
        // date and the Woo total as the authoritative figure.
        $delivered = Order::where('external_ref', 'woo:9001')->first();
        $this->assertNotNull($delivered);
        $this->assertSame('Delivered', $delivered->status);
        $this->assertSame('2026-11-25 10:15:00', $delivered->created_at->format('Y-m-d H:i:s'));
        $this->assertEquals(760.0, (float) $delivered->grand_total);
        $this->assertEquals(760.0, (float) $delivered->advance);

        // Points: exactly one deduction happened — the live (processing)
        // import's. The historical record charged nothing.
        $this->assertSame(9, app(TokenService::class)->balance(1));

        // Stock: the completed order moved nothing, and the open order
        // landed Pending (the default map), which reserves nothing.
        $freshProduct = $product->fresh();
        $this->assertSame(10, (int) $freshProduct->stock_qty);
        $this->assertSame(0, (int) $freshProduct->reserved_qty);

        // Both orders are registered, so nothing can import them twice.
        $this->assertDatabaseHas('external_orders', ['connection_id' => $conn->id, 'external_order_id' => '9001']);
        $this->assertDatabaseHas('external_orders', ['connection_id' => $conn->id, 'external_order_id' => '9002']);

        $freshConn = $conn->fresh();
        $this->assertSame('done', $freshConn->woo_history_status);
        $this->assertSame(2, $freshConn->woo_history_count);
        $this->assertSame(30, $freshConn->woo_history_days);

        // A second run over the same page imports nothing again and
        // charges nothing again (dedupe via external_orders).
        $orderCount = Order::count();
        $clientAgain = Mockery::mock(WooCommerceClient::class);
        $clientAgain->shouldReceive('getOrdersCreatedAfter')->andReturn([$completed, $processing], []);
        (new ImportWooHistoryJob($conn->id, 30))->handle(app(WooCommerceOrderImporter::class), $clientAgain);

        $this->assertSame($orderCount, Order::count());
        $this->assertSame(9, app(TokenService::class)->balance(1));
    }
}
