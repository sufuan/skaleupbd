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

        $this->assertSame('OB1', $a1);
        $this->assertSame('OB2', $a2);
        $this->assertSame('OB3', $a3);
        $this->assertSame('OB1', $b1);
        $this->assertSame('OB2', $b2);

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

        $orders = app(OrderService::class);
        $this->assertSame('OB328', $orders->nextInvoice($shop->id));
        $this->assertSame('OB329', $orders->nextInvoice($shop->id));
    }

    public function test_q3_001_next_invoice_ignores_stale_cache_and_stays_unique_under_rapid_allocations(): void
    {
        [$shop] = $this->makeShop('Race Shop', 'SN');
        $orders = app(OrderService::class);

        $first = $orders->nextInvoice($shop->id);
        $this->assertSame('SN1', $first);

        // Poison the cache with a stale lower counter to simulate concurrent cache race.
        Cache::forever("settings.business.{$shop->id}.invoice_seq", ['found' => true, 'value' => 0]);

        $batch = [];
        for ($i = 0; $i < 15; $i++) {
            $batch[] = $orders->nextInvoice($shop->id);
        }

        $this->assertCount(15, array_unique($batch));
        $this->assertSame('SN2', $batch[0]);
        $this->assertSame('SN16', $batch[14]);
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
}
