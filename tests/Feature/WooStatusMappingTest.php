<?php

// Two-way Woo status mapping (owner-approved 2026-12-17, Claude's
// mapping answer): our statuses stay fixed, each store's Woo statuses
// (custom plugin ones included) map onto them; the push direction is
// a separate seller-editable map that the write-back actually reads.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\User;
use App\Models\WorkTask;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceWriteBackService;
use App\Services\Integrations\WooStatusMappingService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WooStatusMappingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Sitara-like Shop', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        app(TokenService::class)->manualCredit(1, 50, 'test grant', null);
    }

    private function makeConnection(array $extra = []): IntegrationConnection
    {
        return IntegrationConnection::create(array_merge([
            'business_id' => 1,
            'platform' => 'woo',
            'site_url' => 'https://testshop.example',
            'status' => 'active',
            'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token' => 'tok_' . str_repeat('b', 44),
            'failure_count' => 0,
            // Sitara-like store: custom call-confirmed + shipping.
            'woo_store_statuses' => json_encode([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 3],
                ['slug' => 'processing', 'name' => 'Processing', 'total' => 10],
                ['slug' => 'call-confirmed', 'name' => 'Call Confirmed', 'total' => 5],
                ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 2],
                ['slug' => 'completed', 'name' => 'Completed', 'total' => 8],
                ['slug' => 'cancelled', 'name' => 'Cancelled', 'total' => 1],
            ]),
            'woo_statuses_synced_at' => now(),
        ], $extra));
    }

    private function owner(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function payload(int $wooId, string $status): array
    {
        return [
            'id' => $wooId,
            'status' => $status,
            'billing' => [
                'first_name' => 'Test', 'last_name' => 'Customer',
                'phone' => '01711111111',
                'address_1' => 'House 1', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items' => [
                ['product_id' => 501, 'variation_id' => 0, 'name' => 'Cap', 'sku' => 'CAP-1', 'quantity' => 1, 'subtotal' => '350'],
            ],
            'discount_total' => '0', 'shipping_total' => '60', 'total' => '410',
        ];
    }

    private function import(IntegrationConnection $conn, int $wooId, string $status): int
    {
        return app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload($wooId, $status),
            WooStatusMappingService::effectiveInboundMap($conn->woo_status_map)
        );
    }

    private function extRow(IntegrationConnection $conn, int $wooId): object
    {
        return DB::table('external_orders')
            ->where('connection_id', $conn->id)
            ->where('external_order_id', (string) $wooId)
            ->first();
    }

    // ------------------------------------------------------------------ defaults

    public function test_default_inbound_and_push_maps(): void
    {
        $in = WooStatusMappingService::DEFAULT_INBOUND_MAP;
        $this->assertSame('Processing', $in['call-confirmed']);
        $this->assertSame('On Hold', $in['on-hold']);
        $this->assertSame('Incomplete', $in['failed']);
        $this->assertSame('Pending', $in['processing'], 'Woo processing still needs seller approval');

        $push = WooStatusMappingService::defaultPushMap(['call-confirmed', 'shipping']);
        $this->assertSame('call-confirmed', $push['Processing'], 'Ready to Ship pushes call-confirmed');
        $this->assertSame('shipping', $push['Shipped'], 'Shipped pushes the store custom shipping');
        $this->assertSame('cancelled', $push['Returned'], 'Returned defaults cancelled, never refunded');

        $core = WooStatusMappingService::defaultPushMap([]);
        $this->assertSame('processing', $core['Shipped']);
        $this->assertSame('processing', $core['Processing']);
    }

    public function test_saved_push_map_wins_and_null_means_no_update(): void
    {
        $map = WooStatusMappingService::effectivePushMap(
            json_encode(['Returned' => 'refunded', 'Shipped' => null]),
            ['shipping']
        );
        $this->assertSame('refunded', $map['Returned'], 'seller may choose refunded');
        $this->assertNull($map['Shipped'], 'saved blank = send no update');
        $this->assertSame('completed', $map['Delivered']);
    }

    public function test_suggestions_match_by_name(): void
    {
        $this->assertSame('Shipped', WooStatusMappingService::suggestInbound('dispatch-ready', 'Dispatch Ready'));
        $this->assertSame('Processing', WooStatusMappingService::suggestInbound('phone-confirmed', 'Phone Confirmed'));
        $this->assertSame('On Hold', WooStatusMappingService::suggestInbound('waiting-payment', 'Waiting'));
        $this->assertNull(WooStatusMappingService::suggestInbound('xyz-abc', 'Xyz'));
    }

    // ------------------------------------------------------------------ fetch store statuses

    public function test_fetch_store_statuses_includes_customs_and_caches(): void
    {
        Http::fake([
            '*/wp-json/wc/v3/reports/orders/totals' => Http::response([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 3],
                ['slug' => 'wc-call-confirmed', 'name' => 'Call Confirmed', 'total' => 5],
                ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 2],
            ], 200),
        ]);
        $conn = $this->makeConnection(['woo_store_statuses' => null, 'woo_statuses_synced_at' => null]);

        $result = app(WooStatusMappingService::class)->fetchStoreStatuses($conn);

        $this->assertTrue($result['fetched']);
        $this->assertSame(['pending', 'call-confirmed', 'shipping'], array_column($result['statuses'], 'slug'));
        $this->assertSame(
            ['pending', 'call-confirmed', 'shipping'],
            WooStatusMappingService::cachedStoreSlugs($conn->fresh())
        );
        Http::assertSent(fn ($r) => str_contains($r->url(), '/wp-json/wc/v3/reports/orders/totals'));
    }

    // ------------------------------------------------------------------ inbound landing

    public function test_on_hold_and_failed_land_on_hold_and_incomplete(): void
    {
        $conn = $this->makeConnection();

        $holdId = $this->import($conn, 9001, 'on-hold');
        $hold = Order::find($holdId);
        $this->assertSame('Pending', $hold->status);
        $this->assertSame('On Hold', $hold->processing_status);

        $failedId = $this->import($conn, 9002, 'failed');
        $this->assertSame('Incomplete', Order::find($failedId)->status);
    }

    public function test_unknown_status_lands_pending_flagged_and_seller_told_once(): void
    {
        $conn = $this->makeConnection();
        $this->owner();

        $first = $this->import($conn, 9011, 'ready-to-pack');
        $second = $this->import($conn, 9012, 'ready-to-pack');

        $this->assertSame('Pending', Order::find($first)->status);
        $this->assertSame('Pending', Order::find($second)->status);
        $this->assertTrue((bool) $this->extRow($conn, 9011)->status_unmapped);
        $this->assertSame('ready-to-pack', $this->extRow($conn, 9011)->last_seen_status, 'raw Woo status saved');
        $this->assertSame(
            1,
            WorkTask::where('business_id', 1)->where('title', 'like', '%ready-to-pack%')->count(),
            'seller told once per unmapped status'
        );
    }

    public function test_unknown_update_keeps_previous_status(): void
    {
        Http::fake();
        $conn = $this->makeConnection();
        $this->owner();

        $orderId = $this->import($conn, 9021, 'call-confirmed');
        $this->assertSame('Processing', Order::find($orderId)->status);

        $this->import($conn, 9021, 'some-plugin-status');

        $this->assertSame('Processing', Order::find($orderId)->status, 'previous status kept, never guessed');
        $this->assertTrue((bool) $this->extRow($conn, 9021)->status_unmapped);
        $this->assertSame('some-plugin-status', $this->extRow($conn, 9021)->last_seen_status);
    }

    // ------------------------------------------------------------------ push

    public function test_shipped_pushes_shipping_even_when_order_arrived_processing(): void
    {
        // The already-pushed bug: last_pushed_status seeded with the
        // arriving 'processing' used to make Shipped look done.
        Http::fake(['*' => Http::response(['id' => 9031, 'status' => 'shipping'], 200)]);
        $conn = $this->makeConnection();
        $orderId = $this->import($conn, 9031, 'processing');
        DB::table('external_orders')->where('connection_id', $conn->id)
            ->update(['last_pushed_status' => 'processing', 'last_pushed_at' => now()]);

        $ok = app(WooCommerceWriteBackService::class)->push($conn, $orderId, 'Shipped');

        $this->assertTrue($ok);
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && str_contains($r->url(), '/orders/9031')
            && ($r->data()['status'] ?? null) === 'shipping');
        $this->assertSame('shipping', $this->extRow($conn, 9031)->last_pushed_status);
        $this->assertSame('Shipped', $this->extRow($conn, 9031)->last_pushed_our_status);
    }

    public function test_ready_to_ship_pushes_call_confirmed_and_saved_map_is_read(): void
    {
        Http::fake(['*' => Http::response(['id' => 9041], 200)]);
        $conn = $this->makeConnection();
        $orderId = $this->import($conn, 9041, 'processing');

        $this->assertTrue(app(WooCommerceWriteBackService::class)->push($conn, $orderId, 'Processing'));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && ($r->data()['status'] ?? null) === 'call-confirmed');

        // Seller saved a different target: the saved map must win.
        $conn->update(['woo_push_map' => json_encode(['Returned' => 'refunded'])]);
        $this->assertTrue(app(WooCommerceWriteBackService::class)->push($conn->fresh(), $orderId, 'Returned'));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && ($r->data()['status'] ?? null) === 'refunded');
    }

    public function test_returned_defaults_to_cancelled_and_no_update_choice_sends_nothing(): void
    {
        Http::fake(['*' => Http::response(['id' => 9051], 200)]);
        $conn = $this->makeConnection();
        $orderId = $this->import($conn, 9051, 'processing');

        $this->assertTrue(app(WooCommerceWriteBackService::class)->push($conn, $orderId, 'Returned'));
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && ($r->data()['status'] ?? null) === 'cancelled');

        $conn->update(['woo_push_map' => json_encode(['Cancelled' => null])]);
        $before = count(Http::recorded());
        $this->assertTrue(app(WooCommerceWriteBackService::class)->push($conn->fresh(), $orderId, 'Cancelled'));
        $this->assertSame($before, count(Http::recorded()), 'blank push choice sends nothing');
    }

    public function test_echo_guard_matches_wc_prefixed_status(): void
    {
        $conn = $this->makeConnection();
        $orderId = $this->import($conn, 9061, 'processing');
        DB::table('external_orders')->where('connection_id', $conn->id)
            ->update(['last_pushed_status' => 'shipping', 'last_pushed_at' => now()]);

        $this->assertTrue(WooCommerceWriteBackService::isEcho($conn->id, 9061, 'wc-shipping'));
        $this->assertFalse(WooCommerceWriteBackService::isEcho($conn->id, 9061, 'completed'));
    }

    // ------------------------------------------------------------------ controller

    public function test_controller_shows_both_maps_and_saves_custom_choices(): void
    {
        $conn = $this->makeConnection();
        $owner = $this->owner();
        // An unmapped order waiting on the seller.
        $this->import($conn, 9071, 'ready-to-pack');

        $show = $this->actingAs($owner)->getJson('/storefront/integrations/woo/status-map');
        $show->assertOk()
            ->assertJsonPath('pushMap.Shipped', 'shipping')
            ->assertJsonPath('pushMap.Processing', 'call-confirmed')
            ->assertJsonPath('inboundMap.call-confirmed', 'Processing')
            ->assertJsonPath('unmapped.0.wooStatus', 'ready-to-pack');
        $slugs = array_column($show->json('storeStatuses'), 'slug');
        $this->assertContains('call-confirmed', $slugs);
        $this->assertContains('shipping', $slugs);

        $put = $this->actingAs($owner)->putJson('/storefront/integrations/woo/status-map', [
            'inboundMap' => ['ready-to-pack' => 'Processing', 'call-confirmed' => 'Processing'],
            'pushMap' => ['Shipped' => 'shipping', 'Returned' => 'cancelled', 'Incomplete' => null],
        ]);
        $put->assertOk()->assertJsonPath('ok', true);
        $this->assertFalse((bool) $this->extRow($conn, 9071)->status_unmapped, 'mapping clears the flag');
        $saved = json_decode($conn->fresh()->woo_push_map, true);
        $this->assertSame('shipping', $saved['Shipped']);
        $this->assertNull($saved['Incomplete']);

        // A push target that does not exist on the store is refused.
        $bad = $this->actingAs($owner)->putJson('/storefront/integrations/woo/status-map', [
            'pushMap' => ['Shipped' => 'no-such-status'],
        ]);
        $bad->assertStatus(422);
    }

    // ------------------------------------------------------------------ origin badge + universal customs

    public function test_universal_call_outcome_and_draft_defaults_for_any_seller(): void
    {
        $in = WooStatusMappingService::effectiveInboundMap(null);
        $this->assertSame('Pending', $in['no-answer']);
        $this->assertSame('Pending', $in['phone-off']);
        $this->assertSame('Pending', $in['call-later']);
        $this->assertSame('Incomplete', $in['checkout-draft']);
        // Name-based suggestion covers the same customs on any store,
        // even before the seller saves a mapping.
        $this->assertSame('Pending', WooStatusMappingService::suggestInbound('no-answer', 'No Answer'));
        $this->assertSame('Pending', WooStatusMappingService::suggestInbound('phone-off', 'Phone Off'));
        $this->assertSame('Pending', WooStatusMappingService::suggestInbound('call-later', 'Call Later'));
        $this->assertSame('Incomplete', WooStatusMappingService::suggestInbound('checkout-draft', 'Checkout Draft'));
        // Imported call-outcome orders land Pending, not unmapped.
        $conn = $this->makeConnection();
        $orderId = $this->import($conn, 9081, 'no-answer');
        $this->assertSame('Pending', Order::find($orderId)->status);
        $this->assertFalse((bool) $this->extRow($conn, 9081)->status_unmapped);
    }

    public function test_origin_badge_only_when_raw_woo_status_differs(): void
    {
        $this->assertSame(['slug' => 'call-confirmed', 'label' => 'Call Confirmed'],
            WooStatusMappingService::originBadge('call-confirmed', 'Processing'));
        $this->assertSame('Shipping', WooStatusMappingService::originBadge('wc-shipping', 'Shipped')['label']);
        $this->assertNull(WooStatusMappingService::originBadge('pending', 'Pending'));
        $this->assertNull(WooStatusMappingService::originBadge(null, 'Pending'));
        $this->assertNull(WooStatusMappingService::originBadge('', 'Pending'));
    }

    public function test_order_list_and_detail_carry_woo_origin_badge(): void
    {
        $conn = $this->makeConnection();
        $owner = $this->owner();
        $orderId = $this->import($conn, 9091, 'call-confirmed');

        $this->actingAs($owner)->get('/orders')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('rows.0.status', 'Processing')
                ->where('rows.0.woo_status', 'call-confirmed')
                ->where('rows.0.woo_status_label', 'Call Confirmed'));

        $this->actingAs($owner)->get("/orders/{$orderId}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('order.woo_status', 'call-confirmed')
                ->where('order.woo_status_label', 'Call Confirmed'));
    }
}
