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
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceStockPushService;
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

    public function test_reconciliation_imports_only_the_missing_order(): void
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

        $importer = Mockery::mock(WooCommerceOrderImporter::class);
        $importer->shouldReceive('importOrder')
            ->once()
            ->with(Mockery::type(IntegrationConnection::class),
                   Mockery::on(fn ($o) => (int) ($o['id'] ?? 0) === 30),
                   Mockery::type('array'));

        // Final class — use the real service; with no mapped products in
        // this fixture its pushAll has nothing to send.
        $stockPush = app(WooCommerceStockPushService::class);

        $connectService = Mockery::mock(WooCommerceConnectService::class);

        (new WooReconciliationJob($conn->id))->handle($host, $client, $connectService, $importer, $stockPush);

        $this->assertNotNull($conn->fresh()->woo_reconciled_at);
    }
}
