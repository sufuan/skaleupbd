<?php

// Owner's standing no-filter rule (2026-12-09, replacing the earlier
// status-filter design): WooCommerce order status is NOT our concern.
// No status is ever skipped on any import path — whatever the store's
// API returns, in whatever status (including custom statuses invented
// by any plugin, and 'autosave'), the order is imported, so the totals
// here can match the store's totals. Known statuses land at their
// sensible workflow equivalents; anything unknown lands as Pending
// with the raw Woo status recorded on external_orders.last_seen_status
// and kept in sync by every later update.

namespace Tests\Feature;

use App\Jobs\Integrations\ImportWooHistoryJob;
use App\Jobs\Integrations\ProcessWooWebhookJob;
use App\Jobs\Integrations\WooReconciliationJob;
use App\Models\IntegrationConnection;
use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceStockPushService;
use App\Services\OrderService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class WooCustomStatusMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function makeConnection(?string $statusMap = null): IntegrationConnection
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
            'woo_status_map'       => $statusMap,
        ]);
    }

    private function owner(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    /** A local product matched to Woo product 501, with 10 units on the shelf. */
    private function matchedProduct(IntegrationConnection $conn): Product
    {
        $product = Product::create([
            'business_id' => 1, 'name' => 'Baseball Cap', 'sku' => 'CAP-1',
            'price' => 350, 'cost' => 200, 'stock_qty' => 10, 'reserved_qty' => 0, 'is_active' => true,
        ]);
        DB::table('external_products')->insert([
            'connection_id' => $conn->id, 'external_id' => '501', 'external_variation_id' => '',
            'sku' => 'CAP-1', 'product_id' => $product->id, 'state' => 'matched', 'hash' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $product;
    }

    private function payload(int $wooId, string $status, array $extra = []): array
    {
        return array_merge([
            'id'             => $wooId,
            'status'         => $status,
            'billing'        => [
                'first_name' => 'Test', 'last_name' => 'Customer',
                'phone'      => '01711111111',
                'address_1'  => 'House 1, Road 2', 'city' => 'Dhaka', 'state' => '',
            ],
            'line_items'     => [
                ['product_id' => 501, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => 'CAP-1', 'quantity' => 2, 'subtotal' => '700'],
            ],
            'discount_total' => '0',
            'shipping_total' => '60',
            'total'          => '760',
        ], $extra);
    }

    private function orderUpdatedEvent(IntegrationConnection $conn, array $payload): IntegrationEvent
    {
        return IntegrationEvent::create([
            'connection_id' => $conn->id,
            'direction'     => 'in',
            'topic'         => 'order.updated',
            'dedupe_key'    => sha1($conn->id . '|order.updated|' . json_encode($payload) . '|' . uniqid()),
            'payload'       => json_encode($payload),
            'status'        => 'received',
            'attempts'      => 0,
        ]);
    }

    private function runWebhookEvent(IntegrationEvent $event): void
    {
        (new ProcessWooWebhookJob($event->id))->handle(
            app(IntegrationHost::class),
            app(WooCommerceOrderImporter::class),
        );
    }

    private function lastSeen(int $connId, int $wooId)
    {
        return DB::table('external_orders')
            ->where('connection_id', $connId)
            ->where('external_order_id', (string) $wooId)
            ->value('last_seen_status');
    }

    // ------------------------------------------------------------------ the maps

    public function test_the_known_status_tables_agree_and_cover_the_bd_custom_statuses(): void
    {
        $this->assertSame(
            WooCommerceOrderImporter::STATUS_MAP,
            WooCommerceOrderImporter::HISTORICAL_STATUS_MAP,
            'the historical name is an alias of the one shared table'
        );

        $default = WooCommerceConnectService::DEFAULT_STATUS_MAP;
        $known   = WooCommerceOrderImporter::STATUS_MAP;
        ksort($default);
        ksort($known);
        $this->assertSame($default, $known, 'the connect default and the importer table must never drift apart');

        $this->assertSame('Processing', $known['call-confirmed'], 'call-confirmed lands Ready to Ship');
        $this->assertSame('On Hold', $known['on-hold']);
        $this->assertSame('Incomplete', $known['failed']);
        $this->assertSame('Shipped', $known['shipping']);
        $this->assertSame('Delivered', $known['completed']);
        $this->assertSame('Cancelled', $known['cancelled']);
    }

    public function test_effective_map_merges_a_stored_map_over_the_defaults(): void
    {
        // Sitara Fashion's stored map, saved before the new defaults
        // existed: exactly the old two entries. The merge must fill the
        // gaps from the defaults instead of replacing them wholesale.
        $effective = WooCommerceConnectService::effectiveStatusMap('{"processing":"Pending","on-hold":"Pending"}');
        $this->assertSame('Processing', $effective['call-confirmed']);
        $this->assertSame('Shipped', $effective['shipping']);
        $this->assertSame('Delivered', $effective['completed']);

        // A stored entry that names a status still wins.
        $custom = WooCommerceConnectService::effectiveStatusMap('{"shipping":"Processing"}');
        $this->assertSame('Processing', $custom['shipping']);

        // No stored map at all: the plain defaults.
        $this->assertSame(WooCommerceConnectService::DEFAULT_STATUS_MAP, WooCommerceConnectService::effectiveStatusMap(null));
        $this->assertSame(WooCommerceConnectService::DEFAULT_STATUS_MAP, WooCommerceConnectService::effectiveStatusMap('not json'));
    }

    public function test_a_stored_map_can_never_drop_an_order(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);

        // Even a stored map that tries to switch statuses off with
        // nulls: null reads as "no opinion", the known table fills in,
        // and the order still arrives.
        $conn = $this->makeConnection('{"processing":null,"shipping":null}');
        $map  = WooCommerceConnectService::effectiveStatusMap($conn->woo_status_map);

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $this->payload(8701, 'shipping'), $map);

        $this->assertNotNull($orderId);
        $this->assertSame('Shipped', Order::find($orderId)->status);
        $this->assertSame(9, app(TokenService::class)->balance(1));
    }

    // ------------------------------------------------------------------ live create

    public function test_live_create_call_confirmed_lands_processing_and_charges_one_point(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        // The connection still carries the old two-entry stored map —
        // the merge is what lets call-confirmed through.
        $conn = $this->makeConnection('{"processing":"Pending","on-hold":"Pending"}');
        $map  = WooCommerceConnectService::effectiveStatusMap($conn->woo_status_map);

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $this->payload(8711, 'call-confirmed'), $map);

        $this->assertNotNull($orderId);
        $this->assertSame('Processing', Order::find($orderId)->status, 'call-confirmed is Ready to Ship');
        $this->assertSame(9, app(TokenService::class)->balance(1), 'exactly one point on entry');
        $this->assertSame('call-confirmed', $this->lastSeen($conn->id, 8711));
    }

    public function test_live_create_shipping_lands_shipped_one_point_and_moves_no_stock(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn    = $this->makeConnection();
        $product = $this->matchedProduct($conn);

        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8712, 'shipping'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );

        $this->assertNotNull($orderId);
        $this->assertSame('Shipped', Order::find($orderId)->status);
        $this->assertSame(9, app(TokenService::class)->balance(1), 'exactly one point on entry');

        // "Consistent" for a direct Shipped landing means the same as
        // for a direct Delivered landing through OrderService::create:
        // NO stock movement at all. The goods already left the STORE's
        // shelf, so taking a reservation here would strand a phantom
        // hold in reserved_qty that no local transition owns, and
        // decrementing would double-count against the store-side
        // movement. Available (stock - reserved) is untouched.
        $fresh = $product->fresh();
        $this->assertSame(10, (int) $fresh->stock_qty);
        $this->assertSame(0, (int) $fresh->reserved_qty);
        $this->assertSame(0, DB::table('stock_ledger')->where('order_id', $orderId)->count());
        $this->assertSame('shipping', $this->lastSeen($conn->id, 8712));
    }

    public function test_live_create_unknown_custom_status_lands_pending_with_raw_status_stored(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8713, 'ready-to-pack'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );

        $this->assertNotNull($orderId, 'an unknown custom status must still import — never skipped');
        $this->assertSame('Pending', Order::find($orderId)->status);
        $this->assertSame(9, app(TokenService::class)->balance(1));
        $this->assertSame('ready-to-pack', $this->lastSeen($conn->id, 8713));
    }

    public function test_live_create_autosave_imports_as_pending(): void
    {
        // Pins the no-exceptions rule: even 'autosave' — a WooCommerce
        // draft artifact — imports, because the owner forbade carving
        // out exceptions (store totals must be able to match).
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8714, 'autosave'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );

        $this->assertNotNull($orderId);
        $this->assertSame('Pending', Order::find($orderId)->status);
        $this->assertSame(9, app(TokenService::class)->balance(1));
        $this->assertSame('autosave', $this->lastSeen($conn->id, 8714));
    }

    // ------------------------------------------------------------------ webhook updates

    public function test_webhook_update_to_shipping_ships_a_processing_order_like_a_manual_ship(): void
    {
        Http::fake();
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn    = $this->makeConnection();
        $owner   = $this->owner();
        $product = $this->matchedProduct($conn);
        $importer = app(WooCommerceOrderImporter::class);

        $orderId = $importer->importOrder($conn, $this->payload(8721, 'processing'), WooCommerceConnectService::DEFAULT_STATUS_MAP);
        $order   = Order::find($orderId);
        $this->assertSame('Pending', $order->status);

        // The seller approves: the reservation is taken (2 units held).
        app(OrderService::class)->approve($order, $owner);
        $this->assertSame('Processing', $order->fresh()->status);
        $this->assertSame(2, (int) $product->fresh()->reserved_qty);

        // The store marks the order 'shipping' (handed to the courier).
        $event = $this->orderUpdatedEvent($conn, $this->payload(8721, 'shipping'));
        $this->runWebhookEvent($event);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame('Shipped', $order->fresh()->status);

        // Finalised exactly like a manual ship: the held units are
        // consumed — stock drops by the shipped quantity, the hold is
        // released, and a ship_out ledger row records the movement.
        $fresh = $product->fresh();
        $this->assertSame(8, (int) $fresh->stock_qty);
        $this->assertSame(0, (int) $fresh->reserved_qty);
        $this->assertSame(2, (int) DB::table('stock_ledger')->where('order_id', $orderId)->where('type', 'ship_out')->sum('qty'));

        // Updates never charge: the balance is still post-entry.
        $this->assertSame(9, app(TokenService::class)->balance(1));
        $this->assertSame('shipping', $this->lastSeen($conn->id, 8721));
    }

    public function test_webhook_update_to_a_custom_status_refreshes_raw_status_only(): void
    {
        Http::fake();
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn  = $this->makeConnection();
        $owner = $this->owner();
        $this->matchedProduct($conn);
        $importer = app(WooCommerceOrderImporter::class);

        $orderId = $importer->importOrder($conn, $this->payload(8722, 'processing'), WooCommerceConnectService::DEFAULT_STATUS_MAP);
        $order   = Order::find($orderId);
        app(OrderService::class)->approve($order, $owner);
        $this->assertSame('Processing', $order->fresh()->status);

        // The store moves the order to a plugin status nobody mapped.
        $event = $this->orderUpdatedEvent($conn, $this->payload(8722, 'ready-to-pack'));
        $this->runWebhookEvent($event);

        $this->assertSame('processed', $event->fresh()->status, 'an unknown status must not error the update');
        $this->assertSame('Processing', $order->fresh()->status, 'the local workflow status is untouched');
        $this->assertSame('ready-to-pack', $this->lastSeen($conn->id, 8722), 'the raw status still syncs');
        $this->assertSame(1, Order::count(), 'no duplicate order');
        $this->assertSame(9, app(TokenService::class)->balance(1), 'no second point');
    }

    public function test_webhook_update_call_confirmed_approves_a_pending_order(): void
    {
        Http::fake();
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();
        $this->owner();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8723, 'processing'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );
        $this->assertSame('Pending', Order::find($orderId)->status);

        $event = $this->orderUpdatedEvent($conn, $this->payload(8723, 'call-confirmed'));
        $this->runWebhookEvent($event);

        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame('Processing', Order::find($orderId)->status, 'call-confirmed approves to Ready to Ship');
        $this->assertSame('call-confirmed', $this->lastSeen($conn->id, 8723));
        $this->assertSame(1, Order::count());
        $this->assertSame(9, app(TokenService::class)->balance(1));
    }

    public function test_webhook_update_never_drags_a_delivered_order_back(): void
    {
        Http::fake();
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn = $this->makeConnection();

        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8724, 'completed'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );
        $this->assertSame('Delivered', Order::find($orderId)->status);

        // A stale store update reporting an earlier status must refresh
        // the raw record but never reopen a delivered order.
        $event = $this->orderUpdatedEvent($conn, $this->payload(8724, 'processing'));
        $this->runWebhookEvent($event);

        $this->assertSame('Delivered', Order::find($orderId)->status);
        $this->assertSame('processing', $this->lastSeen($conn->id, 8724));
        $this->assertSame(9, app(TokenService::class)->balance(1));
    }

    // ------------------------------------------------------------------ history import

    public function test_history_import_lands_shipping_call_confirmed_unknown_and_autosave_records_without_points(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn    = $this->makeConnection();
        $product = $this->matchedProduct($conn);

        $shipping = $this->payload(8731, 'shipping', [
            'date_created_gmt' => '2026-11-20T08:30:00',
        ]);
        $confirmed = $this->payload(8732, 'call-confirmed', [
            'date_created_gmt' => '2026-11-21T09:00:00',
        ]);
        $custom = $this->payload(8733, 'ready-to-pack', [
            'date_created_gmt' => '2026-11-22T10:00:00',
        ]);
        $autosave = $this->payload(8734, 'autosave', [
            'date_created_gmt' => '2026-11-23T11:00:00',
        ]);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getOrdersCreatedAfter')->andReturn([$shipping, $confirmed, $custom, $autosave], []);

        (new ImportWooHistoryJob($conn->id, 30))->handle(app(WooCommerceOrderImporter::class), $client);

        $shipped = Order::where('external_ref', 'woo:8731')->first();
        $this->assertNotNull($shipped);
        $this->assertSame('Shipped', $shipped->status);
        $this->assertSame('2026-11-20 08:30:00', $shipped->created_at->format('Y-m-d H:i:s'), 'the record wears its real Woo date');
        $this->assertSame('2026-11-20 08:30:00', $shipped->approved_at->format('Y-m-d H:i:s'), 'a shipped record entered the pipeline on the store');
        $this->assertEquals(0.0, (float) $shipped->advance, 'not delivered: nothing collected yet');

        $confirmedRecord = Order::where('external_ref', 'woo:8732')->first();
        $this->assertNotNull($confirmedRecord);
        $this->assertSame('Processing', $confirmedRecord->status, 'history call-confirmed records Ready to Ship');
        foreach ([8733, 8734] as $wooId) {
            $record = Order::where('external_ref', 'woo:' . $wooId)->first();
            $this->assertNotNull($record, "woo order {$wooId} must be imported — no status is skipped");
            $this->assertSame('Pending', $record->status);
        }
        $this->assertSame('2026-11-21 09:00:00', Order::where('external_ref', 'woo:8732')->first()->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('ready-to-pack', $this->lastSeen($conn->id, 8733));
        $this->assertSame('autosave', $this->lastSeen($conn->id, 8734));

        // History never charges and never moves stock.
        $this->assertSame(10, app(TokenService::class)->balance(1));
        $fresh = $product->fresh();
        $this->assertSame(10, (int) $fresh->stock_qty);
        $this->assertSame(0, (int) $fresh->reserved_qty);

        $this->assertSame(4, $conn->fresh()->woo_history_count, 'every returned order counts toward the store total');
    }

    // ------------------------------------------------------------------ reconciliation

    public function test_reconciliation_fetches_orders_of_any_status(): void
    {
        Http::fake(['*' => Http::response([], 200)]);

        app(WooCommerceClient::class)->getOrdersModifiedAfter(
            'https://testshop.example', 'ck_test', 'cs_test', '2026-12-01T00:00:00+00:00', 1, 50
        );

        Http::assertSent(fn ($request) => str_contains($request->url(), 'status=any')
            && ! str_contains($request->url(), 'status=processing'));
    }

    public function test_reconciliation_syncs_a_known_order_that_moved_to_shipping(): void
    {
        Http::fake();
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);
        $conn    = $this->makeConnection();
        $owner   = $this->owner();
        $product = $this->matchedProduct($conn);

        // The order is already here, approved and reserved.
        $orderId = app(WooCommerceOrderImporter::class)->importOrder(
            $conn, $this->payload(8741, 'processing'), WooCommerceConnectService::DEFAULT_STATUS_MAP
        );
        $order = Order::find($orderId);
        app(OrderService::class)->approve($order, $owner);
        $this->assertSame(2, (int) $product->fresh()->reserved_qty);

        DB::table('integration_connections')->where('id', $conn->id)
            ->update(['woo_webhook_ids' => json_encode([21, 22, 23, 24])]);
        $conn = $conn->fresh();

        $host = Mockery::mock(IntegrationHost::class);
        $host->shouldReceive('pointsAvailable')->andReturn(true);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listWebhooks')->andReturn([
            ['id' => 21, 'status' => 'active'], ['id' => 22, 'status' => 'active'],
            ['id' => 23, 'status' => 'active'], ['id' => 24, 'status' => 'active'],
        ]);
        $client->shouldReceive('getOrdersModifiedAfter')->andReturn([
            $this->payload(8741, 'shipping', ['date_modified_gmt' => now()->format('Y-m-d\TH:i:s')]),
        ]);
        $client->shouldNotReceive('createWebhook');
        $client->shouldNotReceive('deleteWebhook');

        (new WooReconciliationJob($conn->id))->handle(
            $host, $client, Mockery::mock(WooCommerceConnectService::class),
            app(WooCommerceOrderImporter::class), app(WooCommerceStockPushService::class)
        );

        $this->assertSame('Shipped', $order->fresh()->status, 'the sweep applies the mapped move, not just the create');
        $fresh = $product->fresh();
        $this->assertSame(8, (int) $fresh->stock_qty);
        $this->assertSame(0, (int) $fresh->reserved_qty);
        $this->assertSame(1, Order::count(), 'no duplicate order');
        $this->assertSame(9, app(TokenService::class)->balance(1), 'the sync charges nothing');
        $this->assertSame('shipping', $this->lastSeen($conn->id, 8741));
    }
}
