<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Module1OrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function makeShop(string $name, string $slug = 'OB', array $features = ['call_center']): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'm1-'.uniqid(),
            'status' => 'approved',
        ]);
        DB::table('storefronts')->insert([
            'business_id' => $biz->id,
            'subdomain' => 'm1-'.uniqid(),
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pack = PointPack::create([
            'name' => 'Pack '.uniqid(),
            'price_bdt' => 1000,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => $features,
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'status' => 'active',
            'pack_id' => $pack->id,
            'pack_snapshot' => ['features' => $features],
            'first_purchase_at' => now(),
        ]);
        app(SettingsService::class)->set("business.{$biz->id}.invoice_slug", $slug);
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
        ]);

        return [$biz, $owner];
    }

    // ---------------------------------------------------------------- Q3-001

    public function test_q3_001_invoice_sequence_is_strictly_isolated_per_shop(): void
    {
        [$shopA] = $this->makeShop('Shop Alpha', 'OB');
        [$shopB] = $this->makeShop('Shop Beta', 'OB');
        $orders = app(OrderService::class);

        $a1 = $orders->nextInvoice($shopA->id);
        $a2 = $orders->nextInvoice($shopA->id);
        $a3 = $orders->nextInvoice($shopA->id);

        // Shop B must start its own sequence independently, unaffected by Shop A's 3 allocations.
        $b1 = $orders->nextInvoice($shopB->id);
        $b2 = $orders->nextInvoice($shopB->id);

        $ym = \App\Support\DhakaTime::now()->format('ym');
        $this->assertSame("ORD-{$ym}-0001", $a1);
        $this->assertSame("ORD-{$ym}-0002", $a2);
        $this->assertSame("ORD-{$ym}-0003", $a3);
        $this->assertSame("ORD-{$ym}-0001", $b1);
        $this->assertSame("ORD-{$ym}-0002", $b2);

        $this->assertNotNull(Setting::where('key', "business.{$shopA->id}.invoice_seq")->first());
        $this->assertNotNull(Setting::where('key', "business.{$shopB->id}.invoice_seq")->first());
    }

    public function test_q3_001_existing_shop_continues_without_gap_or_duplicate_on_first_per_shop_allocation(): void
    {
        [$shop] = $this->makeShop('Legacy Shop', 'OB');
        Order::create([
            'business_id' => $shop->id,
            'invoice_no' => 'OB325',
            'customer_name' => 'Legacy One',
            'customer_phone' => '01711000001',
            'status' => 'Processing',
            'subtotal' => 1000,
            'grand_total' => 1000,
        ]);
        Order::create([
            'business_id' => $shop->id,
            'invoice_no' => 'OB327',
            'customer_name' => 'Legacy Two',
            'customer_phone' => '01711000002',
            'status' => 'Processing',
            'subtotal' => 1000,
            'grand_total' => 1000,
        ]);

        $ym = \App\Support\DhakaTime::now()->format('ym');
        $orders = app(OrderService::class);
        $this->assertSame("ORD-{$ym}-0328", $orders->nextInvoice($shop->id));
        $this->assertSame("ORD-{$ym}-0329", $orders->nextInvoice($shop->id));
    }

    public function test_q3_001_next_invoice_ignores_stale_cache_and_stays_unique_under_rapid_allocations(): void
    {
        [$shop] = $this->makeShop('Race Shop', 'SN');
        $orders = app(OrderService::class);
        $ym = \App\Support\DhakaTime::now()->format('ym');

        $first = $orders->nextInvoice($shop->id);
        $this->assertSame("SN-{$ym}-0001", $first);

        // Poison the cache with a stale lower counter to simulate concurrent cache race.
        Cache::forever("settings.business.{$shop->id}.invoice_seq", ['found' => true, 'value' => 0]);

        $batch = [];
        for ($i = 0; $i < 15; $i++) {
            $batch[] = $orders->nextInvoice($shop->id);
        }

        $this->assertCount(15, array_unique($batch));
        $this->assertSame("SN-{$ym}-0002", $batch[0]);
        $this->assertSame("SN-{$ym}-0016", $batch[14]);
        $this->assertSame(16, (int) app(SettingsService::class)->get("business.{$shop->id}.invoice_seq"));
    }

    // ---------------------------------------------------------------- M1.2 Orders Dashboard removed

    public function test_orders_dashboard_is_removed_from_sidebar_and_redirects_to_order_list_in_all_three_contexts(): void
    {
        [$shop, $owner] = $this->makeShop('Seller Shop');
        $admin = User::factory()->platformAdmin()->create();

        foreach ([
            \App\Support\RouteRegistry::menuFor($owner),
            \App\Support\RouteRegistry::menuFor($admin),
            \App\Support\RouteRegistry::menuFor($admin, $shop->id),
        ] as $menu) {
            $json = json_encode($menu);
            $this->assertStringNotContainsString('/orders/dashboard', $json);
            $this->assertStringNotContainsString('Orders Dashboard', $json);
        }

        // Direct visits redirect cleanly to Order List (preserving query filters) across all 3 contexts.
        $this->actingAs($owner)->get('/orders/dashboard?status=Pending')
            ->assertRedirect(route('orders.index', ['status' => 'Pending']));
        $this->actingAs($admin)->get('/orders/dashboard')
            ->assertRedirect(route('orders.index'));
        $this->actingAs($admin)->withSession([
            \App\Support\ShopContext::SESSION_BUSINESS => $shop->id,
            \App\Support\ShopContext::SESSION_ADMIN => $admin->id,
            \App\Support\ShopContext::SESSION_STARTED => now()->timestamp,
        ])->get('/orders/dashboard?status=Processing')
            ->assertRedirect(route('orders.index', ['status' => 'Processing']));
    }

    // ---------------------------------------------------------------- M1.3 UserError + structured logging

    public function test_q3_004_user_error_helper_hides_raw_details_masks_phones_and_redacts_secrets(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use (&$logged) {
                $logged = ['message' => $message, 'context' => $context];

                return true;
            });

        $raw = new \RuntimeException('SQLSTATE[42S02] Base table /var/www/app/orders not found for 01712345678');
        $out = \App\Support\UserError::report($raw, 'orders.test', null, [
            'order_id' => 42,
            'customer_phone' => '01712345678',
            'api_token' => 'EAAG-SUPER-SECRET',
        ]);

        // Seller-facing string is friendly Bangla with reference code and zero internal leak.
        $this->assertMatchesRegularExpression('/\(রেফারেন্স: ERR-[A-F0-9]{6}\)$/', $out);
        $this->assertStringNotContainsString('SQLSTATE', $out);
        $this->assertStringNotContainsString('/var/www', $out);
        $this->assertStringNotContainsString('01712345678', $out);

        // Server log masks phones and redacts secrets.
        $this->assertStringNotContainsString('01712345678', $logged['context']['message']);
        $this->assertStringContainsString('*******5678', $logged['context']['message']);
        $this->assertSame('*******5678', $logged['context']['meta']['customer_phone']);
        $this->assertSame('[REDACTED]', $logged['context']['meta']['api_token']);
    }

    // ---------------------------------------------------------------- M1.4 Order List table counts & PBX pack gate

    public function test_order_list_grouped_counts_and_pbx_pack_flag_across_three_contexts(): void
    {
        [$shopNoPack, $sellerNoPack] = $this->makeShop('No Pack Shop', 'NP', []);
        [$shopWithPack, $sellerWithPack] = $this->makeShop('With Pack Shop', 'WP', ['call_center']);
        $admin = User::factory()->platformAdmin()->create();

        // Seed orders in shopNoPack across statuses + archived + POS (excluded from Order List)
        Order::create(['business_id' => $shopNoPack->id, 'invoice_no' => 'NP1', 'customer_name' => 'A', 'customer_phone' => '01710000001', 'status' => 'Pending', 'source' => 'FB', 'subtotal' => 500, 'grand_total' => 500]);
        Order::create(['business_id' => $shopNoPack->id, 'invoice_no' => 'NP2', 'customer_name' => 'B', 'customer_phone' => '01710000002', 'status' => 'Processing', 'source' => 'WEB', 'subtotal' => 600, 'grand_total' => 600]);
        Order::create(['business_id' => $shopNoPack->id, 'invoice_no' => 'NP3', 'customer_name' => 'C', 'customer_phone' => '01710000003', 'status' => 'Delivered', 'source' => 'FB', 'subtotal' => 700, 'grand_total' => 700, 'archived_at' => now()]);
        Order::create(['business_id' => $shopNoPack->id, 'invoice_no' => 'NP4', 'customer_name' => 'D', 'customer_phone' => '01710000004', 'status' => 'Delivered', 'source' => 'POS', 'subtotal' => 800, 'grand_total' => 800]);
        // Cross-tenant order in another shop must never leak into shopNoPack counts
        Order::create(['business_id' => $shopWithPack->id, 'invoice_no' => 'WP1', 'customer_name' => 'E', 'customer_phone' => '01710000005', 'status' => 'Pending', 'source' => 'FB', 'subtotal' => 900, 'grand_total' => 900]);

        $resNoPack = $this->actingAs($sellerNoPack)->get('/orders')->assertOk();
        $propsNoPack = $resNoPack->viewData('page')['props'];
        $this->assertSame(2, $propsNoPack['counts']['All']);
        $this->assertSame(1, $propsNoPack['counts']['Pending']);
        $this->assertSame(1, $propsNoPack['counts']['Processing']);
        $this->assertSame(0, $propsNoPack['counts']['Delivered']);
        $this->assertSame(1, $propsNoPack['counts']['Archived']);
        $this->assertFalse($propsNoPack['pbx']['has_pack'], 'Seller without Call Center pack must not see Connect PBX 403 link');

        $resWithPack = $this->actingAs($sellerWithPack)->get('/orders')->assertOk();
        $this->assertTrue($resWithPack->viewData('page')['props']['pbx']['has_pack']);

        $resAdmin = $this->actingAs($admin)->get('/orders')->assertOk();
        $this->assertTrue($resAdmin->viewData('page')['props']['pbx']['has_pack']);

        $resViewAs = $this->actingAs($admin)->withSession([
            \App\Support\ShopContext::SESSION_BUSINESS => $shopNoPack->id,
            \App\Support\ShopContext::SESSION_ADMIN => $admin->id,
            \App\Support\ShopContext::SESSION_STARTED => now()->timestamp,
        ])->get('/orders')->assertOk();
        $this->assertTrue($resViewAs->viewData('page')['props']['pbx']['has_pack']);
        $this->assertSame(2, $resViewAs->viewData('page')['props']['counts']['All']);
    }

    // ---------------------------------------------------------------- M2.1 Full Orders CRUD + Notification Badge

    public function test_module1_orders_full_crud_and_notification_badges_lifecycle(): void
    {
        [$shop, $owner] = $this->makeShop('CRUD Shop', 'CR');
        $product = \App\Models\Product::create([
            'business_id' => $shop->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CP-CRUD-1',
            'price' => 1200,
            'cost' => 600,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'is_active' => true,
        ]);
        $extraProduct = \App\Models\Product::create([
            'business_id' => $shop->id,
            'name' => 'Leather Wallet',
            'sku' => 'LW-CRUD-2',
            'price' => 500,
            'cost' => 250,
            'stock_qty' => 5,
            'reserved_qty' => 0,
            'is_active' => true,
        ]);

        // 1. CREATE order via HTTP POST /orders
        $createRes = $this->actingAs($owner)->post('/orders', [
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01715551111',
            'customer_address' => 'House 10, Dhanmondi, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'discount' => 0,
            'advance' => 0,
            'items' => [
                ['product_id' => $product->id, 'name' => $product->name, 'qty' => 2, 'price' => 1200],
            ],
        ]);
        $createRes->assertRedirect();
        $order = Order::where('business_id', $shop->id)->firstOrFail();
        $this->assertSame('CR-'.\App\Support\DhakaTime::now()->format('ym').'-0001', $order->invoice_no);
        $this->assertSame('Pending', $order->status);
        $this->assertEquals(2460.0, (float) $order->grand_total);

        // Notification badges immediately reflect the new Pending order + bell notification
        $counts = $this->actingAs($owner)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $counts['orders_list']);
        $this->assertGreaterThanOrEqual(1, $counts['notifications_unread']);

        // 2. READ order list + detail page + clear orders_list watermark
        $this->actingAs($owner)->get('/orders')->assertOk();
        $this->actingAs($owner)->get("/orders/{$order->id}")->assertOk();
        $cleared = $this->actingAs($owner)->postJson('/sidebar-counts/seen', ['key' => 'orders_list'])->assertOk()->json();
        $this->assertSame(0, $cleared['orders_list']);

        // 3. UPDATE order fields + items CRUD (Add, Update qty, Delete extra item)
        $this->actingAs($owner)->patch("/orders/{$order->id}", [
            'delivery_note' => 'Deliver before 5 PM',
            'shipping_note' => 'Fragile parcel',
        ])->assertRedirect();
        $this->assertSame('Deliver before 5 PM', $order->fresh()->delivery_note);

        $this->actingAs($owner)->post("/orders/{$order->id}/items", [
            'product_id' => $extraProduct->id,
            'qty' => 1,
            'price' => 500,
        ])->assertRedirect();
        $addedItem = $order->fresh()->items()->where('product_id', $extraProduct->id)->firstOrFail();
        $this->assertEquals(2960.0, (float) $order->fresh()->grand_total);

        $this->actingAs($owner)->patch("/orders/{$order->id}/items/{$addedItem->id}", [
            'qty' => 2,
            'price' => 500,
        ])->assertRedirect();
        $this->assertEquals(3460.0, (float) $order->fresh()->grand_total);

        $this->actingAs($owner)->delete("/orders/{$order->id}/items/{$addedItem->id}")->assertRedirect();
        $this->assertEquals(2460.0, (float) $order->fresh()->grand_total);

        // 4. APPROVE -> moves to Processing, reserves 2 units, lights up delivery_ready badge
        $this->actingAs($owner)->post("/orders/{$order->id}/approve")->assertRedirect();
        $this->assertSame('Processing', $order->fresh()->status);
        $this->assertSame(2, (int) $product->fresh()->reserved_qty);
        $afterApprove = $this->actingAs($owner)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $afterApprove['delivery_ready']);

        // 5. BLOCKLIST CRUD (Create -> Read -> Delete)
        $this->actingAs($owner)->post('/orders/block-list', [
            'type' => 'phone',
            'value' => '01799887766',
            'reason' => 'Fake order test',
        ])->assertRedirect();
        $block = \App\Models\IpPhoneBlock::where('business_id', $shop->id)->where('value', '01799887766')->firstOrFail();
        $this->actingAs($owner)->get('/orders/block-list')->assertOk();
        $this->actingAs($owner)->delete("/orders/block-list/{$block->id}")->assertRedirect();
        $this->assertDatabaseMissing('ip_phone_blocks', ['id' => $block->id]);

        // 6. DELIVER -> ARCHIVE -> UNARCHIVE lifecycle
        $this->actingAs($owner)->post('/orders/bulk-status', ['ids' => [$order->id], 'status' => 'Delivered'])->assertRedirect();
        $this->assertSame('Delivered', $order->fresh()->status);
        $this->actingAs($owner)->post("/orders/{$order->id}/archive")->assertRedirect();
        $this->assertNotNull($order->fresh()->archived_at);
        $this->actingAs($owner)->post("/orders/{$order->id}/unarchive")->assertRedirect();
        $this->assertNull($order->fresh()->archived_at);

        // 7. DELETE unbooked Processing order -> releases reserved stock cleanly
        $this->actingAs($owner)->post('/orders', [
            'customer_name' => 'Delete Candidate',
            'customer_phone' => '01715552222',
            'customer_address' => 'Mirpur, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'mode' => 'approved',
            'items' => [
                ['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 1200],
            ],
        ])->assertRedirect();
        $toDelete = Order::where('business_id', $shop->id)
            ->where('invoice_no', 'CR-'.\App\Support\DhakaTime::now()->format('ym').'-0002')
            ->firstOrFail();
        $this->assertSame('Processing', $toDelete->status);
        $reservedBefore = (int) $product->fresh()->reserved_qty;
        $this->assertSame(1, $reservedBefore);

        $this->actingAs($owner)->delete("/orders/{$toDelete->id}", ['reason' => 'CRUD verification cleanup'])->assertRedirect(route('orders.index'));
        $this->assertDatabaseMissing('orders', ['id' => $toDelete->id]);
        $this->assertSame(0, (int) $product->fresh()->reserved_qty, 'Deleting unbooked Processing order releases reserved stock');
    }
}
