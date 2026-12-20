<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Storefront;
use App\Models\StorefrontDomain;
use App\Models\StorefrontReport;
use App\Models\User;
use App\Services\Integrations\SafeHttp;
use App\Services\Integrations\WooCommerceClient;
use App\Services\SettingsService;
use App\Services\StorefrontService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** StorefrontService with DNS stubbed out - no real lookup ever runs. */
class StorefrontCrudPartBDnsStub extends StorefrontService
{
    public array $txt = [];

    protected function dnsTxtRecords(string $host): array
    {
        return $this->txt;
    }
}

/**
 * Storefront CRUD gate, PART B (2026-12-20): Connect Website (page, key,
 * webhook, test order), integrations API keys, outbound webhook settings,
 * WooCommerce show/events/status-map/product mapping (external HTTP
 * mocked, the one-click connect flow untouched), custom domains,
 * platform-admin storefronts, and the public shop (home / page / product
 * / checkout order / success / report - there are no separate cart or
 * checkout routes; the order form on the product/page IS the checkout).
 * Every write is re-read from the database and a second shop proves
 * isolation.
 */
class StorefrontCrudPartBTest extends TestCase
{
    use RefreshDatabase;

    private StorefrontCrudPartBDnsStub $dns;

    protected function setUp(): void
    {
        parent::setUp();
        config(['storefront.domain' => 'scalenowbd.com', 'app.url' => 'https://scalenowbd.com',
            'simulation.enabled' => false]);
        $this->dns = new StorefrontCrudPartBDnsStub(app(SettingsService::class));
        $this->app->instance(StorefrontService::class, $this->dns);
        Queue::fake(); // webhook/import jobs never leave the machine
    }

    private function shop(int $balance = 500, bool $paid = true, string $name = 'Part B Shop'): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => $balance,
            'first_purchase_at' => $paid ? now() : null]);
        $user = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true, 'name' => 'Owner '.$biz->id]);

        return [$biz, $user];
    }

    private function addressed(Business $biz, ?string $sub = null): Storefront
    {
        Storefront::updateOrCreate(['business_id' => $biz->id],
            ['subdomain' => $sub ?? 'partb-'.$biz->id, 'status' => 'draft']);

        return app(StorefrontService::class)->ensureFor($biz->id);
    }

    private function published(Business $biz, ?string $sub = null): Storefront
    {
        $sf = $this->addressed($biz, $sub);
        $root = $sf->rootPage();
        $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        $sf->update(['status' => 'published', 'published_at' => now()]);

        return $sf->fresh();
    }

    private function product(Business $biz, array $over = []): Product
    {
        return Product::create(array_merge([
            'business_id' => $biz->id, 'name' => 'Kurti '.uniqid(), 'sku' => 'SKU-'.uniqid(),
            'price' => 1000, 'stock_qty' => 10, 'is_active' => true,
        ], $over));
    }

    private function connection(Business $biz, string $platform = 'woo', array $over = []): IntegrationConnection
    {
        return IntegrationConnection::create(array_merge([
            'business_id' => $biz->id, 'platform' => $platform, 'status' => 'active',
            'site_url' => 'https://woo-'.$biz->id.'.example.test', 'public_token' => str_repeat('t', 24).$biz->id.$platform,
            'failure_count' => 0,
        ], $over));
    }

    // ------------------------------------------------------------ connect page / key

    public function test_connect_page_renders_own_state_and_admin_own_shop(): void
    {
        [$biz, $user] = $this->shop();
        $this->addressed($biz);
        $this->actingAs($user)->get('/storefront/connect')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Connect')
                ->where('businessPublicId', $biz->public_id)
                ->where('apiKey', null)->where('wooState.configured', false));

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get('/storefront/connect')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Connect'));
        $this->actingAs($admin)->getJson('/storefront/integrations/keys')->assertOk();
        $this->actingAs($admin)->getJson('/storefront/integrations/woo')->assertOk();
    }

    public function test_connect_key_create_rotate_keeps_scoped_keys_and_webhook(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');
        $this->addressed($biz);
        $scoped = $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => ['orders.read']])
            ->assertOk()->json('id');

        $this->actingAs($user)->post('/storefront/connect/key')->assertRedirect('/storefront/connect')
            ->assertSessionHas('fresh_api_key');
        $fresh = session('fresh_api_key');
        $this->assertStringStartsWith('sk_', $fresh);
        $key = ApiKey::where('business_id', $biz->id)->where('label', 'Storefront Connect Website')->firstOrFail();
        $this->assertSame(hash('sha256', $fresh), $key->key_hash); // hashed at rest, shown once
        $this->assertSame(substr($fresh, -4), $key->last4);

        // The webhook saved in the integrations section must survive a
        // connection-key rotation (the Connect page reads it off the key).
        $this->actingAs($user)->putJson('/storefront/integrations/webhook',
            ['url' => 'https://mysite.example.com/hooks/scalenow'])->assertOk();
        $this->actingAs($user)->post('/storefront/connect/key')->assertSessionHas('fresh_api_key');
        $rotated = ApiKey::where('business_id', $biz->id)->where('label', 'Storefront Connect Website')->get();
        $this->assertCount(1, $rotated);
        $this->assertNotSame($key->key_hash, $rotated[0]->key_hash);
        $this->assertSame('https://mysite.example.com/hooks/scalenow', $rotated[0]->webhook_url);
        $this->assertDatabaseHas('api_keys', ['id' => $scoped, 'revoked_at' => null]); // scoped untouched
        $this->assertSame(0, ApiKey::where('business_id', $bizB->id)->count());
        $this->actingAs($userB)->getJson('/storefront/integrations/keys')->assertJsonCount(0, 'keys');
    }

    public function test_connect_webhook_saves_the_real_outbound_connection(): void
    {
        [$biz, $user] = $this->shop();
        $this->addressed($biz);
        // No key yet: honest error, nothing saved.
        $this->actingAs($user)->post('/storefront/connect/webhook', ['webhook_url' => 'https://x.example.com/h'])
            ->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/connect/key');

        // Internal / plain-http addresses are refused like the
        // integrations section refuses them.
        foreach (['http://mysite.example.com/h', 'https://169.254.169.254/h', 'https://localhost/h'] as $bad) {
            $this->actingAs($user)->post('/storefront/connect/webhook', ['webhook_url' => $bad])
                ->assertSessionHas('error');
        }
        $this->assertSame(0, IntegrationConnection::where('business_id', $biz->id)->count());

        $this->actingAs($user)->post('/storefront/connect/webhook',
            ['webhook_url' => 'https://mysite.example.com/hooks/scalenow'])->assertSessionHas('success');
        // Not just the api_keys mirror: the outbound service reads the
        // custom connection, so that row must exist, be active and signed.
        $conn = IntegrationConnection::where('business_id', $biz->id)->where('platform', 'custom')->firstOrFail();
        $this->assertSame('https://mysite.example.com/hooks/scalenow', $conn->webhook_url);
        $this->assertSame('active', $conn->status);
        $this->assertNotEmpty($conn->webhook_secret_enc);
        $this->actingAs($user)->getJson('/storefront/integrations/webhook')->assertOk()
            ->assertJson(['configured' => true, 'url' => 'https://mysite.example.com/hooks/scalenow']);

        // Clearing it turns updates off instead of leaving a ghost target.
        $this->actingAs($user)->post('/storefront/connect/webhook', ['webhook_url' => ''])->assertSessionHas('success');
        $this->assertNull($conn->fresh()->webhook_url);
        $this->assertSame('disabled', $conn->fresh()->status);
        $this->assertNull(ApiKey::where('business_id', $biz->id)->first()->webhook_url);
    }

    public function test_connect_test_order_repeatable_and_honest(): void
    {
        [$biz, $user] = $this->shop();
        $this->addressed($biz);
        $p = $this->product($biz, ['name' => 'Test Kurti', 'price' => 850]);
        $this->actingAs($user)->post('/storefront/connect/test-order')->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/connect/key');
        $this->actingAs($user)->post('/storefront/connect/test-order', ['simulate_error' => 'key_wrong'])
            ->assertSessionHas('error');
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());

        // Pressing Test twice used to die on the unique
        // (business_id, external_ref) index - both presses must work.
        $this->actingAs($user)->post('/storefront/connect/test-order')->assertSessionHas('success');
        $this->actingAs($user)->post('/storefront/connect/test-order')->assertSessionHas('success');
        $orders = Order::where('business_id', $biz->id)->orderBy('id')->get();
        $this->assertCount(2, $orders);
        $this->assertNotSame($orders[0]->external_ref, $orders[1]->external_ref);
        $this->assertSame('WEB', $orders[0]->source);
        $this->assertSame(850.0, (float) $orders[0]->grand_total);
        $this->assertSame($p->id, (int) $orders[0]->items[0]->product_id);
        // Points: one deduction per order that entered, never refunded.
        $this->assertLessThan(500, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    // ------------------------------------------------------------ API keys CRUD

    public function test_api_keys_crud_scopes_limit_and_isolation(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');

        $r = $this->actingAs($user)->postJson('/storefront/integrations/keys/',
            ['scopes' => ['orders.read', 'orders.read', 'stock.read']])->assertOk();
        $id = $r->json('id');
        $this->assertStringStartsWith('sk_', $r->json('key'));
        $this->assertSame(['orders.read', 'stock.read'], ApiKey::find($id)->scopes); // no duplicate badges
        $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => ['*']])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => []])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => ['admin']])->assertUnprocessable();

        $list = $this->actingAs($user)->getJson('/storefront/integrations/keys/')->assertOk()->json('keys');
        $this->assertCount(1, $list);
        $this->assertArrayNotHasKey('key', $list[0]); // raw key once only
        $this->assertArrayNotHasKey('key_hash', $list[0]);

        // Another shop can neither see nor revoke it.
        $this->actingAs($userB)->deleteJson('/storefront/integrations/keys/'.$id)->assertNotFound();
        $this->assertNull(ApiKey::find($id)->revoked_at);

        $this->actingAs($user)->deleteJson('/storefront/integrations/keys/'.$id)->assertOk()->assertJson(['ok' => true]);
        $this->assertNotNull(ApiKey::find($id)->revoked_at);
        $this->actingAs($user)->deleteJson('/storefront/integrations/keys/'.$id)->assertNotFound(); // already revoked
        $this->actingAs($user)->getJson('/storefront/integrations/keys')->assertJsonCount(0, 'keys');

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => ['orders.read']])->assertOk();
        }
        $this->actingAs($user)->postJson('/storefront/integrations/keys', ['scopes' => ['orders.read']])
            ->assertUnprocessable()->assertJson(['ok' => false]);
        $this->assertSame(0, ApiKey::where('business_id', $bizB->id)->count());
    }

    // ------------------------------------------------------------ webhook settings

    public function test_webhook_settings_save_test_secret_enable_disable(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');

        $this->actingAs($user)->getJson('/storefront/integrations/webhook')->assertOk()
            ->assertJson(['configured' => false]);
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/test')->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/secret')->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/enable')->assertUnprocessable();
        $this->actingAs($user)->putJson('/storefront/integrations/webhook', ['url' => 'http://x.example.com/h'])
            ->assertUnprocessable();

        $r = $this->actingAs($user)->putJson('/storefront/integrations/webhook',
            ['url' => 'https://mysite.example.com/hooks/scalenow'])->assertOk();
        $secret = $r->json('secret');
        $this->assertStringStartsWith('whsec_', $secret);
        $conn = IntegrationConnection::where('business_id', $biz->id)->where('platform', 'custom')->firstOrFail();
        $this->assertSame($secret, $conn->webhook_secret_enc); // encrypted cast round-trips
        $this->assertStringNotContainsString($secret,
            (string) DB::table('integration_connections')->where('id', $conn->id)->value('webhook_secret_enc'));

        // Re-saving keeps the secret (shown once); state never leaks it.
        $r2 = $this->actingAs($user)->putJson('/storefront/integrations/webhook',
            ['url' => 'https://mysite.example.com/hooks/v2'])->assertOk();
        $this->assertNull($r2->json('secret'));
        $this->assertSame('https://mysite.example.com/hooks/v2', $conn->fresh()->webhook_url);
        $state = $this->actingAs($user)->getJson('/storefront/integrations/webhook')->assertOk();
        $this->assertStringNotContainsString($secret, $state->getContent());
        $state->assertJson(['configured' => true, 'status' => 'active', 'secret_last4' => substr($secret, -4)]);

        // Test: one queued outbound event, no real HTTP (Queue::fake).
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/test')->assertOk();
        $this->assertDatabaseHas('integration_events',
            ['connection_id' => $conn->id, 'direction' => 'out', 'topic' => 'webhook.test', 'status' => 'received']);

        // Rotate: new secret, last4 follows.
        $new = $this->actingAs($user)->postJson('/storefront/integrations/webhook/secret')->assertOk()->json('secret');
        $this->assertNotSame($secret, $new);
        $this->assertSame(substr($new, -4), $conn->fresh()->webhook_secret_last4);

        // Disable skips what is waiting; test then refuses; enable revives.
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/disable')->assertOk();
        $this->assertSame('disabled', $conn->fresh()->status);
        $this->assertDatabaseHas('integration_events', ['connection_id' => $conn->id, 'topic' => 'webhook.test', 'status' => 'skipped']);
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/test')->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/integrations/webhook/enable')->assertOk();
        $this->assertSame('active', $conn->fresh()->status);
        $this->assertSame(0, (int) $conn->fresh()->failure_count);

        // Isolation: shop B sees nothing and its disable touches nothing.
        $this->actingAs($userB)->getJson('/storefront/integrations/webhook')->assertJson(['configured' => false]);
        $this->actingAs($userB)->postJson('/storefront/integrations/webhook/disable')->assertOk();
        $this->assertSame('active', $conn->fresh()->status);
    }

    // ------------------------------------------------------------ Woo show / events / health

    public function test_woo_show_events_and_health_own_shop_only(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');
        $this->actingAs($user)->getJson('/storefront/integrations/woo')->assertOk()->assertJson(['configured' => false]);
        $this->actingAs($user)->getJson('/storefront/integrations/woo/events')->assertOk()->assertJsonCount(0, 'events');

        $conn = $this->connection($biz, 'woo', ['woo_history_status' => 'done', 'woo_history_days' => 7, 'woo_history_count' => 3]);
        $connB = $this->connection($bizB, 'woo');
        foreach ([[$conn->id, 'in', 'order.created', 'received'], [$conn->id, 'in', 'order.updated', 'processed'],
            [$conn->id, 'out', 'order.shipped', 'received'], [$connB->id, 'in', 'order.created', 'received']] as $i => [$cid, $dir, $topic, $st]) {
            DB::table('integration_events')->insert(['connection_id' => $cid, 'direction' => $dir, 'topic' => $topic,
                'dedupe_key' => 'partb-'.$i, 'status' => $st, 'attempts' => 0, 'subject_id' => 100 + $i,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($user)->getJson('/storefront/integrations/woo')->assertOk()
            ->assertJson(['configured' => true, 'status' => 'active', 'site_url' => $conn->site_url,
                'pending_in' => 1, 'history_status' => 'done', 'history_days' => 7, 'history_count' => 3])
            ->assertJsonMissingPath('credentials_enc');
        $events = $this->actingAs($user)->getJson('/storefront/integrations/woo/events')->assertOk()->json('events');
        $this->assertCount(2, $events); // inbound only, never shop B's
        $this->assertSame([101, 100], array_column($events, 'orderId'));

        $this->actingAs($user)->getJson('/storefront/integrations/connections/'.$conn->id.'/health')->assertOk()
            ->assertJson(['connection_id' => $conn->id, 'pending_inbound' => 1, 'pending_outbound' => 1, 'has_points' => true]);
        $this->actingAs($user)->getJson('/storefront/integrations/connections/'.$connB->id.'/health')->assertNotFound();
        $this->actingAs($userB)->getJson('/storefront/integrations/woo')->assertJson(['site_url' => $connB->site_url]);
    }

    public function test_woo_status_map_show_update_refresh_and_atomic_refusal(): void
    {
        // Store HTTP mocked before the controller is first resolved.
        $mock = new class(app(SafeHttp::class)) extends WooCommerceClient
        {
            public function getOrderStatusTotals(string $siteUrl, string $ck, string $cs): array
            {
                return [['slug' => 'pending', 'name' => 'Pending payment', 'total' => 9],
                    ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 4]];
            }
        };
        $this->app->instance(WooCommerceClient::class, $mock);
        $this->app->instance(\App\Services\Integrations\WooStatusMappingService::class,
            new \App\Services\Integrations\WooStatusMappingService($mock));
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');
        $this->actingAs($user)->getJson('/storefront/integrations/woo/status-map')->assertOk()
            ->assertJson(['connected' => false]);
        $this->actingAs($user)->putJson('/storefront/integrations/woo/status-map', ['inboundMap' => []])
            ->assertUnprocessable();

        $conn = $this->connection($biz, 'woo', [
            'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'woo_store_statuses' => json_encode([
                ['slug' => 'pending', 'name' => 'Pending payment', 'total' => 2],
                ['slug' => 'call-confirmed', 'name' => 'Call Confirmed', 'total' => 5],
                ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 1],
                ['slug' => 'courier-returned', 'name' => 'Courier Returned', 'total' => 0],
            ]),
        ]);
        $connB = $this->connection($bizB, 'woo');
        $order = Order::create(['business_id' => $biz->id, 'invoice_no' => 'PB-1', 'customer_name' => 'A',
            'customer_phone' => '01711111111', 'status' => 'Pending']);
        DB::table('external_orders')->insert(['connection_id' => $conn->id, 'external_order_id' => '77',
            'order_id' => $order->id, 'last_seen_status' => 'courier-returned', 'status_unmapped' => true,
            'created_at' => now(), 'updated_at' => now()]);

        $show = $this->actingAs($user)->getJson('/storefront/integrations/woo/status-map')->assertOk();
        $show->assertJson(['connected' => true]);
        $this->assertSame('call-confirmed', $show->json('pushMap.Processing'));
        $this->assertSame('Processing', $show->json('inboundMap.call-confirmed'));

        // An unknown push slug refuses the WHOLE save: the inbound map
        // must not land and the unmapped flag must not clear either.
        $this->actingAs($user)->putJson('/storefront/integrations/woo/status-map', [
            'inboundMap' => ['courier-returned' => 'Returned'],
            'pushMap' => ['Shipped' => 'no-such-status'],
        ])->assertUnprocessable();
        $this->assertNull($conn->fresh()->woo_status_map);
        $this->assertSame(1, (int) DB::table('external_orders')->where('connection_id', $conn->id)->value('status_unmapped'));

        $this->actingAs($user)->putJson('/storefront/integrations/woo/status-map', [
            'inboundMap' => ['courier-returned' => 'Returned', 'wc-shipping' => 'Shipped', 'bad slug!' => 'Pending'],
            'pushMap' => ['Shipped' => 'shipping', 'Incomplete' => '', 'Pending' => 'pending'],
        ])->assertOk();
        $savedIn = json_decode($conn->fresh()->woo_status_map, true);
        $this->assertSame(['courier-returned' => 'Returned', 'shipping' => 'Shipped'], $savedIn);
        $savedPush = json_decode($conn->fresh()->woo_push_map, true);
        $this->assertSame('shipping', $savedPush['Shipped']);
        $this->assertNull($savedPush['Incomplete']); // send no update
        $this->assertArrayNotHasKey('Pending', $savedPush); // not pushable
        $this->assertSame(0, (int) DB::table('external_orders')->where('connection_id', $conn->id)->value('status_unmapped'));
        $this->assertNull($connB->fresh()->woo_status_map);
        $this->actingAs($user)->putJson('/storefront/integrations/woo/status-map',
            ['inboundMap' => ['pending' => 'Nonsense']])->assertUnprocessable();

        // ?refresh=1 with the store HTTP mocked (bound above): statuses cache in DB.
        $r = $this->actingAs($user)->getJson('/storefront/integrations/woo/status-map?refresh=1')->assertOk();
        $r->assertJson(['fetched' => true]);
        $this->assertSame(['pending', 'shipping'], array_column($r->json('storeStatuses'), 'slug'));
        $this->assertNotNull($conn->fresh()->woo_statuses_synced_at);
        $this->actingAs($userB)->getJson('/storefront/integrations/woo/status-map')->assertOk()
            ->assertJson(['connected' => true]);
    }

    public function test_product_mapping_crud_search_auto_match_summary(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');
        $this->actingAs($user)->getJson('/storefront/integrations/products/unmatched')->assertJson(['total' => 0]);
        $this->actingAs($user)->getJson('/storefront/integrations/products/summary')->assertJson(['matched' => 0, 'unmatched' => 0]);
        $this->actingAs($user)->postJson('/storefront/integrations/products/auto-match')->assertJson(['matched' => 0]);

        // Stored 'paused' is a derived zero-points state, never a dead
        // connection - its mapping screen must still work.
        $conn = $this->connection($biz, 'woo', ['status' => 'paused']);
        $connB = $this->connection($bizB, 'woo');
        $local = $this->product($biz, ['name' => 'Red Kurti', 'sku' => 'RK-1']);
        $blankSku = $this->product($biz, ['name' => 'Blank SKU thing', 'sku' => '']);
        $localB = $this->product($bizB, ['name' => 'Red Kurti B', 'sku' => 'RK-1']);
        $mk = fn ($cid, $ext, $sku) => DB::table('external_products')->insertGetId([
            'connection_id' => $cid, 'external_id' => $ext, 'external_variation_id' => '', 'sku' => $sku,
            'product_id' => null, 'state' => 'unmatched', 'hash' => sha1($ext), 'created_at' => now(), 'updated_at' => now()]);
        $ext1 = $mk($conn->id, 'WP-1', 'RK-1');
        $ext2 = $mk($conn->id, 'WP-2', '');
        $ext3 = $mk($conn->id, 'WP-3', 'NOPE');
        $extB = $mk($connB->id, 'WP-9', 'RK-1');

        $items = $this->actingAs($user)->getJson('/storefront/integrations/products/unmatched?page=1')
            ->assertOk()->assertJson(['total' => 3])->json('items');
        $this->assertNotContains('WP-9', array_column($items, 'externalId'));
        $found = $this->actingAs($user)->getJson('/storefront/integrations/products/local?q=Red%20Kurti')
            ->assertOk()->json('products');
        $this->assertSame([$local->id], array_column($found, 'id'));

        // Auto-match by real SKU only: a blank SKU must never "match"
        // the shop's blank-SKU product.
        $this->actingAs($user)->postJson('/storefront/integrations/products/auto-match')->assertOk()
            ->assertJson(['matched' => 1, 'stillUnmatched' => 2]);
        $this->assertDatabaseHas('external_products', ['id' => $ext1, 'product_id' => $local->id, 'state' => 'matched']);
        $this->assertDatabaseHas('external_products', ['id' => $ext2, 'product_id' => null, 'state' => 'unmatched']);
        $this->assertDatabaseHas('external_products', ['id' => $extB, 'product_id' => null]);

        // Manual match / clear / isolation.
        $this->actingAs($user)->postJson('/storefront/integrations/products/match',
            ['externalProductId' => $ext3, 'localProductId' => $blankSku->id])->assertOk();
        $this->actingAs($user)->getJson('/storefront/integrations/products/summary')->assertJson(['matched' => 2, 'unmatched' => 1]);
        $this->actingAs($user)->postJson('/storefront/integrations/products/match',
            ['externalProductId' => $ext3, 'localProductId' => null])->assertOk();
        $this->assertDatabaseHas('external_products', ['id' => $ext3, 'product_id' => null, 'state' => 'unmatched']);
        $this->actingAs($user)->postJson('/storefront/integrations/products/match',
            ['externalProductId' => $extB, 'localProductId' => $local->id])->assertNotFound();
        $this->actingAs($user)->postJson('/storefront/integrations/products/match',
            ['externalProductId' => $ext3, 'localProductId' => $localB->id])->assertNotFound();
    }

    // ------------------------------------------------------------ domains

    public function test_domains_request_verify_primary_delete_and_lock(): void
    {
        [$biz, $user] = $this->shop();
        [$bizB, $userB] = $this->shop(name: 'Other Shop');
        $sf = $this->addressed($biz);
        $this->addressed($bizB);

        foreach (['not a domain', 'shop.scalenowbd.com', 'scalenowbd.com', 'example'] as $bad) {
            $this->actingAs($user)->post('/storefront/domains', ['domain' => $bad])->assertSessionHas('error');
        }
        $this->actingAs($user)->post('/storefront/domains', ['domain' => 'https://www.MyShop.com.bd/path'])
            ->assertSessionHas('success');
        $d1 = StorefrontDomain::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('myshop.com.bd', $d1->domain);
        $this->assertSame('pending_dns', $d1->status);
        $this->assertTrue((bool) $d1->is_primary);
        $this->assertNotEmpty($d1->txt_token);
        $this->assertSame('myshop.com.bd', $sf->fresh()->custom_domain); // mirror

        // Taken by another shop; another shop cannot touch the row.
        $this->actingAs($userB)->post('/storefront/domains', ['domain' => 'myshop.com.bd'])->assertSessionHas('error');
        $this->actingAs($userB)->post('/storefront/domains/'.$d1->id.'/verify')->assertNotFound();
        $this->actingAs($userB)->post('/storefront/domains/'.$d1->id.'/primary')->assertNotFound();
        $this->actingAs($userB)->delete('/storefront/domains/'.$d1->id)->assertNotFound();

        // TXT not there yet, then there (DNS stubbed).
        $this->actingAs($user)->post('/storefront/domains/'.$d1->id.'/verify')->assertSessionHas('error');
        $this->assertSame('pending_dns', $d1->fresh()->status);
        $this->dns->txt = [$d1->txt_token];
        $this->actingAs($user)->post('/storefront/domains/'.$d1->id.'/verify')->assertSessionHas('success');
        $this->assertSame('verified', $d1->fresh()->status);
        $this->assertNotNull($d1->fresh()->verified_at);

        // Re-adding the same domain must not reset a verified (or live)
        // domain back to pending with a brand-new TXT token.
        $token = $d1->fresh()->txt_token;
        $this->actingAs($user)->post('/storefront/domains', ['domain' => 'myshop.com.bd']);
        $this->assertSame('verified', $d1->fresh()->status);
        $this->assertSame($token, $d1->fresh()->txt_token);
        $this->assertSame(1, StorefrontDomain::where('business_id', $biz->id)->count());

        // Second domain, active; Check now on a live domain never
        // downgrades it, and only an active domain can be made main.
        $this->actingAs($user)->post('/storefront/domains', ['domain' => 'second-shop.com'])->assertSessionHas('success');
        $d2 = StorefrontDomain::where('domain', 'second-shop.com')->firstOrFail();
        $this->actingAs($user)->post('/storefront/domains/'.$d2->id.'/primary')->assertSessionHas('error');
        $this->assertTrue((bool) $d1->fresh()->is_primary);
        $d2->update(['status' => 'active', 'verified_at' => now(), 'added_at' => now()]);
        $this->dns->txt = [$d2->txt_token];
        $this->actingAs($user)->post('/storefront/domains/'.$d2->id.'/verify')->assertSessionHas('success');
        $this->assertSame('active', $d2->fresh()->status);

        $this->actingAs($user)->post('/storefront/domains/'.$d2->id.'/primary')->assertSessionHas('success');
        $this->assertTrue((bool) $d2->fresh()->is_primary);
        $this->assertFalse((bool) $d1->fresh()->is_primary);
        $this->assertSame('second-shop.com', $sf->fresh()->custom_domain);
        $this->assertSame('active', $sf->fresh()->domain_status);

        // Removing the main domain promotes the next and re-mirrors.
        $this->actingAs($user)->delete('/storefront/domains/'.$d2->id)->assertSessionHas('success');
        $this->assertDatabaseMissing('storefront_domains', ['id' => $d2->id]);
        $this->assertTrue((bool) $d1->fresh()->is_primary);
        $this->assertSame('myshop.com.bd', $sf->fresh()->custom_domain);
        $this->actingAs($user)->delete('/storefront/domains/'.$d1->id)->assertSessionHas('success');
        $this->assertNull($sf->fresh()->custom_domain);
        $this->assertSame('none', $sf->fresh()->domain_status);

        // Address lock: no purchase and no address yet.
        [$unpaid, $unpaidUser] = $this->shop(paid: false, name: 'Unpaid Shop');
        $this->actingAs($unpaidUser)->post('/storefront/domains', ['domain' => 'locked-shop.com'])
            ->assertSessionHas('error');
        $this->assertSame(0, StorefrontDomain::where('business_id', $unpaid->id)->count());
    }

    // ------------------------------------------------------------ admin storefronts

    public function test_admin_storefronts_index_takedown_restore_domain_report(): void
    {
        [$biz, $user] = $this->shop(name: 'Queue Shop');
        $sf = $this->published($biz);
        $this->product($biz);
        $this->product($biz);
        // Primary still pending, a SECOND domain verified: the admin
        // queue must show (and be able to activate) the verified one.
        $pending = StorefrontDomain::create(['storefront_id' => $sf->id, 'business_id' => $biz->id,
            'domain' => 'pending-shop.com', 'status' => 'pending_dns', 'is_primary' => true, 'txt_token' => 't1']);
        $verified = StorefrontDomain::create(['storefront_id' => $sf->id, 'business_id' => $biz->id,
            'domain' => 'verified-shop.com', 'status' => 'verified', 'is_primary' => false,
            'txt_token' => 't2', 'verified_at' => now()]);
        app(StorefrontService::class)->syncDomainMirror($sf);
        $report = StorefrontReport::create(['storefront_id' => $sf->id, 'business_id' => $biz->id,
            'reason' => 'Fake product', 'contact' => '01711111111', 'status' => 'open']);
        $admin = User::factory()->platformAdmin()->create();

        $index = $this->actingAs($admin)->get('/admin/storefronts')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Platform/Storefronts'));
        $props = $index->viewData('page')['props'];
        $row = collect($props['storefronts'])->firstWhere('id', $sf->id);
        $this->assertSame('Queue Shop', $row['shop']);
        $this->assertSame('verified-shop.com', $row['customDomain']);
        $this->assertSame('verified', $row['domainStatus']);
        $this->assertSame(2, $row['products']);
        $this->assertSame('Owner '.$biz->id, $row['sellerName']);
        $this->assertNotEmpty($row['createdAt']);
        $this->assertSame(1, $row['openReports']);
        $this->assertSame('Fake product', $props['reports'][0]['reason']);

        $this->actingAs($admin)->post('/admin/storefronts/'.$sf->id.'/domain-added')->assertSessionHas('success');
        $this->assertSame('active', $verified->fresh()->status);
        $this->assertNotNull($verified->fresh()->added_at);
        $this->assertSame('pending_dns', $pending->fresh()->status); // untouched
        // Nothing verified left: refused, and the queue badge word for a
        // pending domain is the one the admin design filters on.
        $this->actingAs($admin)->post('/admin/storefronts/'.$sf->id.'/domain-added')->assertSessionHas('error');
        $again = $this->actingAs($admin)->get('/admin/storefronts')->assertOk();
        $this->assertSame('pending',
            collect($again->viewData('page')['props']['storefronts'])->firstWhere('id', $sf->id)['domainStatus']);

        // Restore on a live shop must never unpublish it.
        $this->actingAs($admin)->post('/admin/storefronts/'.$sf->id.'/restore')->assertSessionHas('error');
        $this->assertSame('published', $sf->fresh()->status);

        $this->actingAs($admin)->post('/admin/storefronts/'.$sf->id.'/takedown', ['note' => 'Abuse confirmed'])
            ->assertSessionHas('success');
        $this->assertSame('taken_down', $sf->fresh()->status);
        $this->assertSame('Abuse confirmed', $sf->fresh()->admin_note);
        $this->get('https://'.$sf->subdomain.'.scalenowbd.com/')->assertOk()->assertDontSee('অর্ডার করুন', false);

        $this->actingAs($admin)->post('https://scalenowbd.com/admin/storefronts/'.$sf->id.'/restore')->assertSessionHas('success');
        $this->assertSame('draft', $sf->fresh()->status);
        $this->assertNull($sf->fresh()->admin_note);

        $this->actingAs($admin)->post('https://scalenowbd.com/admin/storefronts/reports/'.$report->id.'/resolve',
            ['status' => 'open'])->assertSessionHasErrors('status');
        $this->actingAs($admin)->post('https://scalenowbd.com/admin/storefronts/reports/'.$report->id.'/resolve',
            ['status' => 'resolved', 'note' => 'Checked'])->assertSessionHas('success');
        $this->assertSame('resolved', $report->fresh()->status);
        $this->assertSame('Checked', $report->fresh()->admin_note);
    }

    public function test_admin_domain_added_legacy_mirror_and_cap(): void
    {
        [$biz] = $this->shop(name: 'Legacy Shop');
        $sf = $this->addressed($biz);
        $sf->update(['custom_domain' => 'legacy-shop.com', 'domain_status' => 'verified']);
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->post('/admin/storefronts/'.$sf->id.'/domain-added')->assertSessionHas('success');
        $this->assertSame('active', $sf->fresh()->domain_status);
        $this->assertNotNull($sf->fresh()->domain_added_at);

        // Cap reached: the next verified domain waits, nothing activates.
        app(SettingsService::class)->set('storefront.custom_domain_cap', 1);
        [$bizB] = $this->shop(name: 'Waitlist Shop');
        $sfB = $this->addressed($bizB);
        $row = StorefrontDomain::create(['storefront_id' => $sfB->id, 'business_id' => $bizB->id,
            'domain' => 'waitlist-shop.com', 'status' => 'verified', 'is_primary' => true, 'txt_token' => 't']);
        $this->actingAs($admin)->post('/admin/storefronts/'.$sfB->id.'/domain-added')->assertSessionHas('error');
        $this->assertSame('verified', $row->fresh()->status);
    }

    public function test_seller_is_forbidden_on_every_admin_storefront_route(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->published($biz);
        $report = StorefrontReport::create(['storefront_id' => $sf->id, 'business_id' => $biz->id,
            'reason' => 'x', 'status' => 'open']);
        $this->actingAs($user)->get('/admin/storefronts')->assertForbidden();
        $this->actingAs($user)->post('/admin/storefronts/'.$sf->id.'/takedown', ['note' => 'x'])->assertForbidden();
        $this->actingAs($user)->post('/admin/storefronts/'.$sf->id.'/restore')->assertForbidden();
        $this->actingAs($user)->post('/admin/storefronts/'.$sf->id.'/domain-added')->assertForbidden();
        $this->actingAs($user)->post('/admin/storefronts/reports/'.$report->id.'/resolve',
            ['status' => 'resolved'])->assertForbidden();
        $this->assertSame('published', $sf->fresh()->status);
        $this->assertSame('open', $report->fresh()->status);
        // Guests never reach the seller section either.
        auth()->logout();
        $this->get('/storefront/connect')->assertRedirect();
        $this->getJson('/storefront/integrations/keys')->assertUnauthorized();
    }

    // ------------------------------------------------------------ public shop

    public function test_public_home_page_product_and_host_isolation(): void
    {
        [$biz] = $this->shop(name: 'Public Shop');
        [$bizB] = $this->shop(name: 'Secret Shop');
        $sf = $this->published($biz, 'public-shop');
        $this->published($bizB, 'secret-shop');
        $p = $this->product($biz, ['name' => 'Public Kurti', 'price' => 1200]);
        $pB = $this->product($bizB, ['name' => 'Secret Kurti']);
        $inactive = $this->product($biz, ['name' => 'Hidden Kurti', 'is_active' => false]);
        $page = $sf->pages()->create(['business_id' => $biz->id, 'name' => 'Offer', 'slug' => 'eid-offer',
            'template' => 'store', 'status' => 'live',
            'draft_blocks' => $sf->rootPage()->draft_blocks, 'published_blocks' => $sf->rootPage()->published_blocks, 'sort' => 1]);
        $sf->pages()->create(['business_id' => $biz->id, 'name' => 'Draft', 'slug' => 'draft-page',
            'template' => 'store', 'status' => 'draft', 'draft_blocks' => $sf->rootPage()->draft_blocks, 'sort' => 2]);

        $this->get('https://public-shop.scalenowbd.com/')->assertOk()->assertSee('Public Shop', false);
        $this->get('https://public-shop.scalenowbd.com/eid-offer')->assertOk();
        $this->get('https://public-shop.scalenowbd.com/draft-page')->assertNotFound();
        $this->get('https://public-shop.scalenowbd.com/no-such-page')->assertNotFound();
        $this->get('https://public-shop.scalenowbd.com/p/'.$p->id)->assertOk()
            ->assertSee('Public Kurti', false)->assertSee('/order', false);
        $this->get('https://public-shop.scalenowbd.com/p/'.$pB->id)->assertNotFound(); // other shop
        $this->get('https://public-shop.scalenowbd.com/p/'.$inactive->id)->assertNotFound();
        $this->get('https://nobody-here.scalenowbd.com/')->assertNotFound();
        $this->get('https://scalenowbd.com/p/'.$p->id)->assertNotFound(); // platform host
        // No cart / checkout routes exist by design: on a tenant host
        // they are unknown page slugs, never the dashboard.
        $this->get('https://public-shop.scalenowbd.com/cart')->assertNotFound();
        $this->get('https://public-shop.scalenowbd.com/dashboard')->assertNotFound();
        $this->assertNotNull($page->id);
    }

    private function checkout(array $over = []): array
    {
        return array_merge([
            'customer_name' => 'Rahim Uddin', 'customer_phone' => '01711111111',
            'customer_address' => 'House 5, Road 2, Mirpur', 'district' => 'Dhaka',
            'qty' => 1, 'idem' => 'idem-'.uniqid(),
        ], $over);
    }

    public function test_public_checkout_order_money_idempotency_and_success_token(): void
    {
        [$biz] = $this->shop(name: 'Checkout Shop');
        $sf = $this->published($biz, 'checkout-shop');
        $p = $this->product($biz, ['name' => 'Checkout Kurti', 'price' => 1000, 'stock_qty' => 5]);
        $host = 'https://checkout-shop.scalenowbd.com';

        // Tampered price / delivery in the form are ignored: DB price,
        // Dhaka charge from store settings.
        $data = $this->checkout(['product_id' => $p->id, 'qty' => 2, 'price' => 1, 'delivery_charge' => 0,
            'grand_total' => 1, 'utm_source' => 'facebook']);
        $r = $this->post($host.'/order', $data);
        $order = Order::where('business_id', $biz->id)->firstOrFail();
        $r->assertRedirectContains('/order-success/'.$order->invoice_no);
        $this->assertSame(2060.0, (float) $order->grand_total);
        $this->assertSame(60.0, (float) $order->delivery_charge);
        $this->assertSame($sf->id, (int) $order->storefront_id);
        $this->assertSame('facebook', $order->utm_source);
        $this->assertSame(2, (int) $order->items[0]->qty);
        $balance = (int) BusinessWallet::where('business_id', $biz->id)->value('balance');
        $this->assertLessThan(500, $balance);

        // Double-tap replay: same order, no second point.
        $this->post($host.'/order', $data)->assertRedirectContains('/order-success/'.$order->invoice_no);
        $this->assertSame(1, Order::where('business_id', $biz->id)->count());
        $this->assertSame($balance, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));

        // Success page: token only, real address shown.
        $this->get($host.'/order-success/'.$order->invoice_no)->assertNotFound();
        $this->get($host.'/order-success/'.$order->invoice_no.'?t=wrong')->assertNotFound();
        $this->get($host.'/order-success/'.$order->invoice_no.'?t='.$order->success_token)
            ->assertOk()->assertSee($order->invoice_no, false)->assertSee('House 5, Road 2, Mirpur', false);

        // Outside Dhaka pays the outside charge.
        $this->post($host.'/order', $this->checkout(['product_id' => $p->id, 'district' => 'Khulna',
            'customer_phone' => '01822222222']));
        $this->assertSame(1120.0, (float) Order::where('business_id', $biz->id)->latest('id')->first()->grand_total);
    }

    public function test_public_checkout_refusals_burn_no_points(): void
    {
        [$biz] = $this->shop(name: 'Guard Shop');
        [$bizB] = $this->shop(name: 'Other Shop');
        $this->published($biz, 'guard-shop');
        $this->published($bizB, 'other-guard');
        $p = $this->product($biz, ['stock_qty' => 2]);
        $pB = $this->product($bizB);
        $host = 'https://guard-shop.scalenowbd.com';

        $cases = [
            ['product_id' => $pB->id],                                            // other shop's product
            ['product_id' => $p->id, 'qty' => 3],                                // over stock
            ['product_id' => $p->id, 'customer_phone' => '12345'],               // not a BD mobile
            ['product_id' => $p->id, 'customer_phone' => 'abcdefghijk'],
            ['product_id' => $p->id, 'district' => 'Atlantis'],
            ['product_id' => $p->id, 'customer_address' => 'short'],
            ['product_id' => $p->id, 'website' => 'spam'],                       // honeypot
            ['product_id' => 999999],
        ];
        foreach ($cases as $i => $over) {
            $this->post($host.'/order', $this->checkout($over + ['customer_phone' => $over['customer_phone'] ?? '0171111111'.$i]));
        }
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
        $this->assertSame(500, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));

        // Unpublished shop takes no orders; zero points neither.
        Storefront::where('business_id', $biz->id)->update(['status' => 'draft']);
        $this->post($host.'/order', $this->checkout(['product_id' => $p->id]))->assertOk();
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
        Storefront::where('business_id', $biz->id)->update(['status' => 'published']);
        BusinessWallet::where('business_id', $biz->id)->update(['balance' => 0]);
        $this->post($host.'/order', $this->checkout(['product_id' => $p->id, 'customer_phone' => '01933333333']));
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());
    }

    public function test_public_checkout_variant_rules(): void
    {
        [$biz] = $this->shop(name: 'Variant Shop');
        $this->published($biz, 'variant-shop');
        $host = 'https://variant-shop.scalenowbd.com';
        // Parent cheaper and stock unmanaged: skipping the required
        // variant must not sell at the parent price.
        $p = $this->product($biz, ['name' => 'Sized Kurti', 'price' => 500, 'stock_qty' => 0, 'manage_stock' => false]);
        $v = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $p->id, 'name' => 'XL', 'price' => 900, 'stock_qty' => 0, 'reserved_qty' => 0]);
        $other = $this->product($biz);
        $vOther = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $other->id, 'name' => 'M', 'price' => 100, 'stock_qty' => 5, 'reserved_qty' => 0]);

        // Unmanaged stock: the variant option must not render disabled.
        $this->get($host.'/p/'.$p->id)->assertOk()->assertDontSee('স্টক শেষ', false);

        $this->post($host.'/order', $this->checkout(['product_id' => $p->id]));
        $this->post($host.'/order', $this->checkout(['product_id' => $p->id, 'variant_id' => $vOther->id,
            'customer_phone' => '01822222222']));
        $this->assertSame(0, Order::where('business_id', $biz->id)->count());

        $this->post($host.'/order', $this->checkout(['product_id' => $p->id, 'variant_id' => $v->id,
            'customer_phone' => '01933333333']))->assertRedirectContains('/order-success/');
        $order = Order::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame(960.0, (float) $order->grand_total); // variant price + Dhaka
        $this->assertSame($v->id, (int) $order->items[0]->variant_id);
    }

    public function test_public_report_form_and_custom_domain_host(): void
    {
        [$biz] = $this->shop(name: 'Report Shop');
        $sf = $this->published($biz, 'report-shop');
        StorefrontDomain::create(['storefront_id' => $sf->id, 'business_id' => $biz->id,
            'domain' => 'report-shop.com', 'status' => 'active', 'is_primary' => true, 'txt_token' => 't']);

        $this->get('https://report-shop.com/')->assertOk()->assertSee('Report Shop', false);
        $this->get('https://www.report-shop.com/')->assertRedirect('https://report-shop.com/');
        $this->get('https://report-shop.scalenowbd.com/report')->assertOk();
        $this->post('https://report-shop.scalenowbd.com/report',
            ['reason' => 'Did not deliver', 'contact' => '01711111111', 'page_url' => '/p/1'])
            ->assertRedirectContains('reported=1');
        $this->assertDatabaseHas('storefront_reports',
            ['storefront_id' => $sf->id, 'business_id' => $biz->id, 'reason' => 'Did not deliver', 'status' => 'open']);
        // Honeypot / empty reason store nothing.
        $this->post('https://report-shop.scalenowbd.com/report', ['reason' => 'bot', 'website' => 'x']);
        $this->post('https://report-shop.scalenowbd.com/report', ['reason' => '']);
        $this->assertSame(1, StorefrontReport::count());
    }
}
