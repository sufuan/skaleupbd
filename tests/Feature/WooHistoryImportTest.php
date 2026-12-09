<?php

// Goes in: tests/Feature/WooHistoryImportTest.php (new file).
// Owner order 2026-12-09: at connect time the seller picks how many
// days of old WooCommerce orders to bring in (24 hours / 7 days /
// 30 days / none) and the import runs immediately. Covers the wizard
// endpoint (validation, "only new orders", dispatch) and the job
// itself: EVERY imported old order lands as a record with its real
// Woo date and total — no points charged, no stock moved. Still-open
// orders (processing / on-hold) land as Pending the same way; the
// seller approves them from the dashboard afterwards.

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
use Inertia\Testing\AssertableInertia as Assert;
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

    public function test_job_imports_every_order_as_a_record_and_charges_no_points(): void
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

        // The still-open order landed the same way: a Pending record
        // wearing its own Woo date, waiting for the seller's approval.
        $pending = Order::where('external_ref', 'woo:9002')->first();
        $this->assertNotNull($pending);
        $this->assertSame('Pending', $pending->status);
        $this->assertSame('2026-11-28 09:00:00', $pending->created_at->format('Y-m-d H:i:s'));

        // Points: NO imported old order ever deducts — the wallet is
        // exactly where the grant left it.
        $this->assertSame(10, app(TokenService::class)->balance(1));

        // Stock: neither record moved anything; a Pending record
        // reserves nothing (reservation happens at approval).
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
        $this->assertSame(10, app(TokenService::class)->balance(1));
    }

    // ------------------------------------------------------------------ state payload (A2)

    public function test_state_reports_the_last_order_the_history_import_brought_in(): void
    {
        $conn = $this->makeConnection();

        $completed = [
            'id' => 9010, 'status' => 'completed',
            'date_created_gmt' => '2026-11-25T10:15:00',
            'date_completed_gmt' => '2026-11-26T12:00:00',
            'payment_method' => 'cod', 'payment_method_title' => 'Cash on delivery',
            'customer_note' => '',
            'billing' => [
                'first_name' => 'Hist', 'last_name' => 'Buyer', 'phone' => '01722222222',
                'address_1' => 'House 9, Road 3', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items' => [
                ['product_id' => 777, 'variation_id' => 0, 'name' => 'Cotton Panjabi', 'sku' => '', 'quantity' => 1, 'subtotal' => '1250'],
            ],
            'discount_total' => '0', 'shipping_total' => '60', 'total' => '1310',
        ];

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getOrdersCreatedAfter')->andReturn([$completed], []);

        (new ImportWooHistoryJob($conn->id, 30))->handle(app(WooCommerceOrderImporter::class), $client);

        $imported = Order::where('external_ref', 'woo:9010')->first();
        $this->assertNotNull($imported);

        // The Connect health card's "Last order received" comes from the
        // state payload: it must name the imported order's own Woo date,
        // not stay at "None yet" just because no webhook ever fired.
        $this->actingAs($this->seller())
            ->getJson('/storefront/integrations/woo')
            ->assertOk()
            ->assertJsonPath('last_order_at', '2026-11-25T10:15:00+00:00');

        // And the page's "Latest orders from your website" table (an
        // Inertia prop on a fresh page load) lists the imported order.
        $this->actingAs($this->seller())
            ->get('/storefront/connect')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Storefront/Connect')
                ->where('apiOrders.0.invoice', $imported->invoice_no)
                ->where('apiOrders.0.total', 1310));
    }
}
