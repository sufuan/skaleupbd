<?php

// Goes in: tests/Feature/WooReconciliationTest.php (new file).
// Regression tests for the defects the 2026-12-07 sim full-cycle test found
// in WooReconciliationJob:
//   1. The already-imported check queried external_orders.external_id —
//      the column is external_order_id, so every run failed with a
//      "Column not found" error and missing orders were never imported.
//   2. woo_webhook_ids is stored as a JSON string; reading it with a bare
//      (array) cast turned the ids into [0], so every run believed the
//      webhooks were missing and re-registered them.

namespace Tests\Feature;

use App\Jobs\Integrations\WooReconciliationJob;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceStockPushService;
use App\Services\TokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class WooReconciliationTest extends TestCase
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
        $conn = IntegrationConnection::create([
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

        // Stored exactly as production stores it: a JSON string.
        DB::table('integration_connections')->where('id', $conn->id)
            ->update(['woo_webhook_ids' => json_encode([21, 22, 23, 24])]);

        return $conn->fresh();
    }

    public function test_reconciliation_imports_the_missing_order_and_represents_the_known_one(): void
    {
        $conn = $this->makeConnection();

        // Woo order 29 is already imported; order 30 is not.
        DB::table('external_orders')->insert([
            'connection_id' => $conn->id, 'external_order_id' => '29', 'order_id' => 999,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $host = Mockery::mock(IntegrationHost::class);
        $host->shouldReceive('pointsAvailable')->andReturn(true);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listWebhooks')->andReturn([
            ['id' => 21, 'status' => 'active'], ['id' => 22, 'status' => 'active'],
            ['id' => 23, 'status' => 'active'], ['id' => 24, 'status' => 'active'],
        ]);
        $client->shouldReceive('getOrdersModifiedAfter')->andReturn([
            ['id' => 29, 'status' => 'processing'],
            ['id' => 30, 'status' => 'processing'],
        ]);
        // With the webhook-id bug, the job re-registers (creates) webhooks
        // on every run — forbid any webhook write on the client.
        $client->shouldNotReceive('createWebhook');
        $client->shouldNotReceive('deleteWebhook');

        // importOrder is invoked for BOTH orders now: the missing one is
        // created, the known one is re-presented so the importer can
        // apply an inbound status move (Woo 'shipping' → our Shipped).
        // That only the missing one is actually CREATED is proven with
        // the real importer in WooCustomStatusMapTest.
        $seen = [];
        $importer = Mockery::mock(WooCommerceOrderImporter::class);
        $importer->shouldReceive('importOrder')
            ->twice()
            ->with(Mockery::type(IntegrationConnection::class),
                   Mockery::on(function ($o) use (&$seen) {
                       $seen[] = (int) ($o['id'] ?? 0);

                       return true;
                   }),
                   Mockery::type('array'));

        // Final class — use the real service; with no mapped products in
        // this fixture its pushAll has nothing to send.
        $stockPush = app(WooCommerceStockPushService::class);

        $connectService = Mockery::mock(WooCommerceConnectService::class);

        (new WooReconciliationJob($conn->id))->handle($host, $client, $connectService, $importer, $stockPush);

        sort($seen);
        $this->assertSame([29, 30], $seen);
        $this->assertNotNull($conn->fresh()->woo_reconciled_at);
    }

    public function test_reconciliation_import_wears_the_woo_creation_date(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $host = Mockery::mock(IntegrationHost::class);
        $host->shouldReceive('pointsAvailable')->andReturn(true);

        // A processing order the customer placed two days ago; the
        // sweep only reaches it now. It must land wearing its own Woo
        // date (owner order 2026-12-09), not today's arrival date.
        $wooMoment = Carbon::parse(now()->subDays(2)->format('Y-m-d H:i:s'));

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listWebhooks')->andReturn([
            ['id' => 21, 'status' => 'active'], ['id' => 22, 'status' => 'active'],
            ['id' => 23, 'status' => 'active'], ['id' => 24, 'status' => 'active'],
        ]);
        $client->shouldReceive('getOrdersModifiedAfter')->andReturn([[
            'id' => 31, 'status' => 'processing',
            'date_created_gmt' => $wooMoment->format('Y-m-d\TH:i:s'),
            'date_modified_gmt' => now()->format('Y-m-d\TH:i:s'),
            'billing' => [
                'first_name' => 'Sweep', 'last_name' => 'Buyer',
                'phone' => '01744444444',
                'address_1' => 'House 7, Road 1', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items' => [
                ['product_id' => 11, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => '', 'quantity' => 1, 'subtotal' => '350'],
            ],
            'discount_total' => '0',
            'shipping_total' => '60',
        ]]);
        $client->shouldNotReceive('createWebhook');
        $client->shouldNotReceive('deleteWebhook');

        $connectService = Mockery::mock(WooCommerceConnectService::class);
        $stockPush = app(WooCommerceStockPushService::class);

        // The REAL importer this time — the date rule lives in it.
        (new WooReconciliationJob($conn->id))->handle($host, $client, $connectService, app(WooCommerceOrderImporter::class), $stockPush);

        $order = Order::where('external_ref', 'woo:31')->first();
        $this->assertNotNull($order, 'the sweep should have imported the missing order');
        $this->assertTrue(
            $order->created_at->equalTo($wooMoment),
            'expected the swept order to wear '.$wooMoment->toDateTimeString().', got '.$order->created_at->toDateTimeString()
        );
        $this->assertSame('Pending', $order->status);
        $this->assertSame(9, app(TokenService::class)->balance(1), 'the sweep charges exactly one point on entry, like every live import');
    }
}
