<?php

// Owner order 2026-12-07: a WooCommerce order arrived in the panel already
// in Delivery / Ready to Ship — it must land as Pending like every other
// order and reach delivery only after the seller approves it
// (Pending → Processing). Covers the new default status map, a real
// import through WooCommerceOrderImporter, and the data migration that
// rewrites stored maps still holding the old default.
//
// Owner order 2026-12-09 (second part): the imported order must wear
// the date the customer placed it on the store (date_created_gmt), not
// the arrival date — covered below for the live import path, with the
// future-clamp and missing-date fallbacks.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\TokenService;
use Carbon\Carbon;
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
        $this->assertSame('On Hold', WooCommerceConnectService::DEFAULT_STATUS_MAP['on-hold'], 'on-hold lands On Hold (2026-12-17 mapping)');
        $this->assertSame('Processing', WooCommerceConnectService::DEFAULT_STATUS_MAP['call-confirmed']);
        $this->assertSame('Incomplete', WooCommerceConnectService::DEFAULT_STATUS_MAP['failed']);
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

    /** A minimal live-path payload for the date tests below. */
    private function livePayload(int $wooId, array $extra = []): array
    {
        return array_merge([
            'id'             => $wooId,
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
        ], $extra);
    }

    public function test_imported_order_wears_the_woo_creation_date_not_the_arrival_date(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        // The customer placed this order on the store two days ago; it
        // only reaches us now (a delayed webhook / a reconciliation
        // sweep). The panel must show the order's own date.
        $wooMoment = Carbon::parse(now()->subDays(2)->format('Y-m-d H:i:s'));

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $this->livePayload(778, [
            'date_created_gmt' => $wooMoment->format('Y-m-d\TH:i:s'),
        ]), WooCommerceConnectService::DEFAULT_STATUS_MAP);

        $this->assertNotNull($orderId);
        $order = Order::find($orderId);
        $this->assertTrue(
            $order->created_at->equalTo($wooMoment),
            'expected the order to wear '.$wooMoment->toDateTimeString().', got '.$order->created_at->toDateTimeString()
        );

        // The point is still charged exactly once, on entry.
        $this->assertSame(9, app(TokenService::class)->balance(1));

        // ...but the deduction itself is booked at its real entry
        // time: only the order's own date syncs back to Woo.
        $ledger = DB::table('token_ledger')->where('idempotency_key', 'deduct:order:'.$orderId)->first();
        $this->assertNotNull($ledger);
        $this->assertTrue(
            Carbon::parse($ledger->created_at)->greaterThan(now()->subMinutes(5)),
            'the point ledger entry must keep its real entry time, not the Woo date'
        );
    }

    public function test_imported_order_with_a_future_woo_date_is_clamped_to_now(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $this->livePayload(779, [
            'date_created_gmt' => now()->addDay()->format('Y-m-d\TH:i:s'),
        ]), WooCommerceConnectService::DEFAULT_STATUS_MAP);

        $this->assertNotNull($orderId);
        $order = Order::find($orderId);
        $this->assertTrue($order->created_at->lessThanOrEqualTo(now()->addSeconds(5)));
        $this->assertTrue($order->created_at->greaterThan(now()->subMinutes(5)));
    }

    public function test_imported_order_without_a_woo_date_uses_now(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $this->livePayload(780), WooCommerceConnectService::DEFAULT_STATUS_MAP);

        $this->assertNotNull($orderId);
        $order = Order::find($orderId);
        $this->assertTrue($order->created_at->greaterThan(now()->subMinutes(5)));
        $this->assertTrue($order->created_at->lessThanOrEqualTo(now()->addSeconds(5)));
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
