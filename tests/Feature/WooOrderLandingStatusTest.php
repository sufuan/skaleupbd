<?php

// Owner order 2026-12-07: a WooCommerce order arrived in the panel already
// in Delivery / Ready to Ship — it must land as Pending like every other
// order and reach delivery only after the seller approves it
// (Pending → Processing). Covers the new default status map, a real
// import through WooCommerceOrderImporter, and the data migration that
// rewrites stored maps still holding the old default.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WooOrderLandingStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function makeConnection(?string $statusMap = null, string $tokenChar = 'a', int $businessId = 1): IntegrationConnection
    {
        return IntegrationConnection::create([
            'business_id'          => $businessId,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'active',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat($tokenChar, 44),
            'failure_count'        => 0,
            'woo_status_map'       => $statusMap,
        ]);
    }

    public function test_default_map_lands_woo_orders_as_pending(): void
    {
        $this->assertSame('Pending', WooCommerceConnectService::DEFAULT_STATUS_MAP['processing']);
        $this->assertSame('Pending', WooCommerceConnectService::DEFAULT_STATUS_MAP['on-hold']);
    }

    public function test_imported_processing_order_lands_pending_and_charges_one_point(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, [
            'id'             => 777,
            'status'         => 'processing',
            'billing'        => [
                'first_name' => 'Test', 'last_name' => 'Customer',
                'phone'      => '01711111111',
                'address_1'  => 'House 1, Road 2', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items'     => [
                ['product_id' => 11, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => '', 'quantity' => 1, 'subtotal' => '350'],
            ],
            'discount_total' => '0',
            'shipping_total' => '60',
        ], WooCommerceConnectService::DEFAULT_STATUS_MAP);

        $this->assertNotNull($orderId);
        $order = Order::find($orderId);
        $this->assertSame('Pending', $order->status, 'a fresh WooCommerce order must wait for the seller to approve it');
        $this->assertSame(9, app(TokenService::class)->balance(1), 'exactly one point is charged on entry, as for every order source');
    }

    public function test_migration_rewrites_only_the_old_default_map(): void
    {
        $oldDefault = '{"processing":"Processing","on-hold":"Pending"}';
        $customised = '{"processing":"Processing","on-hold":"Pending","completed":"Delivered"}';

        DB::table('businesses')->insert([
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $a = $this->makeConnection($oldDefault, 'a', 1);
        $b = $this->makeConnection($customised, 'b', 2);

        $migration = require database_path('migrations/2026_12_07_000073_woo_orders_land_as_pending.php');
        $migration->up();

        $this->assertSame('{"processing":"Pending","on-hold":"Pending"}', $a->fresh()->woo_status_map);
        $this->assertSame($customised, $b->fresh()->woo_status_map, 'a seller-customised map is never touched');
    }
}
