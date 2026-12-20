<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\FinanceService;
use App\Services\MetaAdsService;
use App\Services\MetaGraphService;
use App\Services\OrderService;
use App\Services\PixelService;
use App\Services\PlatformDynamicSettings;
use App\Services\StorefrontService;
use App\Services\TokenService;
use App\Support\RouteRegistry;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Part 2 Deep Scan & Full Cycle Test Suite:
 * - New Design Fixes E2E (approve_now, sidebar dedupe, maintenance admin login, branding props, hand delivery)
 * - Form Fuzzing (bad data, empty, huge, negative money, cross-tenant foreign IDs)
 * - Security (bad file uploads PHP/SVG, cross-shop photo delete attack, Inertia props secret/token leak audit)
 * - Staff Every Permission Module + Owner-only modules
 * - Points & Money Edge Cases (view-as seller point, test order, hand delivery COD, no double-count)
 * - Query Count / N+1 Audit on major pages
 */
class Part2DeepScanFullCycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'storefront.domain' => 'scalenowbd.com',
            'app.url' => 'https://scalenowbd.com',
            'simulation.enabled' => false,
            'couriers.mock' => true,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Platform Admin',
            'email' => 'admin-deep@scalenow.test',
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
        ShopContext::adminShopId();
    }

    private function sellerShop(string $name, string $sub, int $points = 200): array
    {
        $u = User::factory()->create([
            'name' => $name.' Owner',
            'email' => Str::slug($name).'-'.Str::random(4).'@deep.test',
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $b = app(BusinessProvisioner::class)->provision($u, $name);
        $b->update(['status' => 'approved', 'approved_at' => now()]);
        $pack = PointPack::firstOrCreate(
            ['name' => 'Deep Pack'],
            ['price_bdt' => 500, 'credits' => $points, 'validity_type' => 'monthly', 'features' => ['call_center'], 'is_active' => true]
        );
        app(TokenService::class)->purchase($b->id, $pack->id, 500.0, 'bKash', 'Seed', $this->admin->id);

        Storefront::updateOrCreate(['business_id' => $b->id], ['subdomain' => $sub, 'status' => 'draft']);
        $sf = app(StorefrontService::class)->ensureFor($b->id);
        $sf->update(['subdomain' => $sub, 'status' => 'published', 'published_at' => now()]);
        if ($root = $sf->rootPage()) {
            $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        }

        return [$b->fresh(), $u->fresh(), $sf->fresh()];
    }

    public function test_design_fixes_e2e_approve_now_sidebar_dedupe_maintenance_admin_login_and_hand_delivery(): void
    {
        [$b, $s] = $this->sellerShop('Design Fix Shop', 'design-fix', 100);
        $prod = Product::create(['business_id' => $b->id, 'name' => 'Shirt', 'sku' => 'SH-1', 'price' => 800, 'cost' => 400, 'stock_qty' => 10, 'manage_stock' => true, 'is_active' => true]);

        // 1. Sidebar dedupe: Admin menu has Call Center ONCE and Settings ONCE, with ALL routes still reachable!
        $menu = RouteRegistry::menuFor($this->admin);
        $allLabels = [];
        $allHrefs = [];
        foreach ($menu['sections'] as $sec) {
            foreach ($sec['items'] as $it) {
                $allLabels[] = $it['label'];
                foreach ($it['children'] ?? [] as $c) {
                    if (! empty($c['href'])) {
                        $allHrefs[] = $c['href'];
                    }
                }
            }
        }
        $this->assertSame(1, count(array_filter($allLabels, fn ($l) => $l === 'Call Center')));
        $this->assertSame(1, count(array_filter($allLabels, fn ($l) => $l === 'Settings')));
        $this->assertContains('/admin/call-center', $allHrefs);
        $this->assertContains('/call-center/missed', $allHrefs);
        $this->assertContains('/admin/audit-log', $allHrefs);

        // 2. New Order with approve_now: true saves directly as Processing & reserves stock ONCE; without it saves Pending!
        $this->actingAs($s)->post('/orders', [
            'customer_name' => 'Approved Buyer', 'customer_phone' => '01711112222', 'customer_address' => 'Mirpur',
            'district' => 'Dhaka', 'source' => 'FB', 'delivery_charge' => 60, 'approve_now' => true,
            'items' => [['product_id' => $prod->id, 'name' => 'Shirt', 'qty' => 2, 'price' => 800]],
        ])->assertRedirect();
        $oApp = Order::where('business_id', $b->id)->where('customer_phone', '01711112222')->firstOrFail();
        $this->assertSame('Processing', $oApp->status);
        $this->assertNotNull($oApp->approved_at);
        $this->assertSame(2, (int) $prod->fresh()->reserved_qty);

        // Mark Hand Delivered -> Delivered immediately & COD Cash posted once!
        $cashAcc = FinanceAccount::where('business_id', $b->id)->where('type', 'cash')->firstOrFail();
        $cashBefore = app(FinanceService::class)->accountBalance($cashAcc);
        $this->actingAs($s)->postJson('/delivery/scan', ['code' => $oApp->invoice_no, 'type' => 'delivered'])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'Delivered']);
        $this->assertSame('Delivered', $oApp->fresh()->status);
        $this->assertNotNull($oApp->fresh()->delivered_at);
        $this->assertEquals(round($cashBefore + 1660.0, 2), round(app(FinanceService::class)->accountBalance($cashAcc->fresh()), 2));

        // New Order without approve_now saves as Pending
        $this->actingAs($s)->post('/orders', [
            'customer_name' => 'Pending Buyer', 'customer_phone' => '01711113333', 'customer_address' => 'Uttara',
            'district' => 'Dhaka', 'source' => 'FB', 'delivery_charge' => 60, 'approve_now' => false,
            'items' => [['product_id' => $prod->id, 'name' => 'Shirt', 'qty' => 1, 'price' => 800]],
        ])->assertRedirect();
        $oPend = Order::where('business_id', $b->id)->where('customer_phone', '01711113333')->firstOrFail();
        $this->assertSame('Pending', $oPend->status);

        // Dashboard donut prop includes pending count = 1
        $dashProps = $this->actingAs($s)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertSame(1, (int) ($dashProps['ov']['pending'] ?? 0));

        // Maintenance mode: blocks seller, allows platform admin to sign in!
        app(PlatformDynamicSettings::class)->save('branding', ['maintenance_mode' => true, 'maintenance_message' => 'Upgrading'], $this->admin->id);
        $this->actingAs($s)->get('/orders')->assertStatus(503);
        $this->flushSession();
        $this->actingAs($this->admin)->get('/admin')->assertOk();
        app(PlatformDynamicSettings::class)->save('branding', ['maintenance_mode' => false], $this->admin->id);
    }

    public function test_form_fuzzing_negative_money_huge_inputs_and_cross_tenant_foreign_ids(): void
    {
        [$b1, $s1] = $this->sellerShop('Shop One', 'shop-one-fuzz', 100);
        [$b2, $s2] = $this->sellerShop('Shop Two', 'shop-two-fuzz', 100);

        $b1Prod = Product::create(['business_id' => $b1->id, 'name' => 'Own Item', 'sku' => 'O-1', 'price' => 500, 'cost' => 250, 'stock_qty' => 10, 'manage_stock' => true, 'is_active' => true]);
        $b2Prod = Product::create(['business_id' => $b2->id, 'name' => 'Foreign Item', 'sku' => 'F-1', 'price' => 999, 'cost' => 500, 'stock_qty' => 10, 'manage_stock' => true, 'is_active' => true]);
        $b2Cat = ProductCategory::create(['business_id' => $b2->id, 'name' => 'Foreign Cat']);
        $b2Sup = Supplier::create(['business_id' => $b2->id, 'name' => 'Foreign Sup', 'phone' => '01799887766']);
        $b2Acc = FinanceAccount::where('business_id', $b2->id)->firstOrFail();
        $b2Courier = CourierMethod::create(['business_id' => $b2->id, 'name' => 'Foreign Courier', 'courier_type' => 'STEADFAST', 'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'credentials' => []]);
        $b2Role = Role::create(['business_id' => $b2->id, 'name' => 'Foreign Role', 'slug' => 'foreign-role', 'permissions' => ['orders' => ['view' => true]]]);

        // 1. Order fuzzing: negative price, qty 0, discount > subtotal, advance > grand_total, invalid phone, huge address
        $this->actingAs($s1)->post('/orders', [
            'customer_name' => 'Bad', 'customer_phone' => '01711112222', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'items' => [['name' => 'Neg', 'qty' => 1, 'price' => -50]],
        ])->assertSessionHasErrors('items.0.price');

        $this->actingAs($s1)->post('/orders', [
            'customer_name' => 'Bad', 'customer_phone' => '01711112222', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'discount' => 9999, 'items' => [['product_id' => $b1Prod->id, 'name' => 'Own Item', 'qty' => 1, 'price' => 500]],
        ])->assertSessionHasErrors('discount');

        $this->actingAs($s1)->post('/orders', [
            'customer_name' => 'Bad', 'customer_phone' => '01711112222', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'advance' => 9999, 'items' => [['product_id' => $b1Prod->id, 'name' => 'Own Item', 'qty' => 1, 'price' => 500]],
        ])->assertSessionHasErrors('advance');

        $this->actingAs($s1)->post('/orders', [
            'customer_name' => 'Bad', 'customer_phone' => 'not-a-phone', 'customer_address' => str_repeat('X', 600), 'source' => 'FB',
            'items' => [['name' => 'Item', 'qty' => 0, 'price' => 100]],
        ])->assertSessionHasErrors(['customer_address', 'items.0.qty']);

        // 2. Product fuzzing: negative price/cost/stock + foreign category_id
        $this->actingAs($s1)->post('/inventory/products', [
            'name' => 'Bad Prod', 'price' => -10, 'cost' => -5, 'stock_qty' => -3, 'category_id' => $b2Cat->id,
        ])->assertSessionHasErrors(['price', 'cost', 'stock_qty', 'category_id']);

        // 3. POS fuzzing: foreign product_id & negative discount
        $this->actingAs($s1)->postJson('/pos', [
            'items' => [['product_id' => $b2Prod->id, 'qty' => 1]], 'payment_method' => 'Cash',
        ])->assertStatus(422);

        $this->actingAs($s1)->postJson('/pos', [
            'items' => [['product_id' => $b1Prod->id, 'qty' => 1]], 'discount' => -10, 'payment_method' => 'Cash',
        ])->assertStatus(422);

        // 4. Purchase fuzzing: foreign supplier_id & negative unit_cost
        $this->actingAs($s1)->post('/purchases', [
            'supplier_id' => $b2Sup->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $b1Prod->id, 'qty' => 5, 'unit_cost' => 100]],
        ])->assertStatus(404);

        $this->actingAs($s1)->post('/purchases', [
            'supplier_id' => 1, 'date' => now()->toDateString(),
            'items' => [['product_id' => $b1Prod->id, 'qty' => 5, 'unit_cost' => -50]],
        ])->assertSessionHasErrors('items.0.unit_cost');

        // 5. Finance fuzzing: foreign account_id & negative amount
        $this->actingAs($s1)->post('/finance/transactions', [
            'account_id' => $b2Acc->id, 'kind' => 'expense', 'amount' => 500, 'txn_date' => now()->toDateString(),
        ])->assertStatus(404);

        $this->actingAs($s1)->post('/finance/transactions', [
            'account_id' => FinanceAccount::where('business_id', $b1->id)->firstOrFail()->id,
            'kind' => 'expense', 'amount' => -500, 'txn_date' => now()->toDateString(),
        ])->assertSessionHasErrors('amount');

        // 6. Staff foreign role_id refused
        $this->actingAs($s1)->post('/settings/staff', [
            'name' => 'Cross Role', 'email' => 'cross@one.test', 'password' => 'Pass12345!', 'role_id' => $b2Role->id,
        ])->assertSessionHasErrors('role_id');

        // 7. Courier send with foreign courier_method_id refused
        $o1 = app(OrderService::class)->create($b1->id, [
            'customer_name' => 'A', 'customer_phone' => '01722223333', 'customer_address' => 'Dhaka', 'status' => 'Processing',
            'items' => [['product_id' => $b1Prod->id, 'name' => 'Own Item', 'qty' => 1, 'price' => 500]],
        ], $s1);
        $sendRes = $this->actingAs($s1)->post('/delivery/send', ['order_id' => $o1->id, 'method_id' => $b2Courier->id]);
        $this->assertContains($sendRes->getStatusCode(), [302, 403, 404, 422]);
        $this->assertNotSame('Shipped', $o1->fresh()->status);

        // 8. Custom package invalid days (0, -5, 9999) refused
        $this->flushSession();
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'Bad Days', 'price_bdt' => 100, 'credits' => 50, 'validity_type' => 'custom', 'validity_days' => 9999,
        ])->assertSessionHasErrors('validity_days');
    }

    public function test_security_bad_uploads_cross_shop_photo_delete_and_inertia_token_leak_audit(): void
    {
        Storage::fake('public');
        Http::fake(['*' => Http::response(['name' => 'AdAcc', 'currency' => 'USD', 'account_status' => 1], 200)]);

        [$b1, $s1] = $this->sellerShop('Sec Shop 1', 'sec-shop-1', 100);
        [$b2, $s2] = $this->sellerShop('Sec Shop 2', 'sec-shop-2', 100);

        // 1. Bad file uploads (.php, .svg) MUST be rejected across Product, Storefront Logo, Order Attachment, Platform Branding
        $phpFile = UploadedFile::fake()->create('shell.php', 10, 'application/x-httpd-php');
        $svgFile = UploadedFile::fake()->create('xss.svg', 10, 'image/svg+xml');

        $this->actingAs($s1)->post('/inventory/products', [
            'name' => 'Shell Prod', 'price' => 100, 'image' => $phpFile,
        ])->assertSessionHasErrors('image');

        $this->actingAs($s1)->post('/inventory/products', [
            'name' => 'Svg Prod', 'price' => 100, 'image' => $svgFile,
        ])->assertSessionHasErrors('image');

        $this->actingAs($s1)->post('/storefront/logo', ['logo' => $phpFile])->assertSessionHasErrors('logo');
        $this->actingAs($s1)->post('/storefront/logo', ['logo' => $svgFile])->assertSessionHasErrors('logo');

        $this->actingAs($s1)->post('/orders', [
            'customer_name' => 'A', 'customer_phone' => '01733334444', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'items' => [['name' => 'Item', 'qty' => 1, 'price' => 100]], 'attachment' => $phpFile,
        ])->assertSessionHasErrors('attachment');

        // 2. Cross-shop photo deletion attack: Seller 2 has a storefront logo; Seller 1 injects its path via image_url and deletes product -> Seller 2's file MUST survive!
        $victimPath = "storefront/{$b2->id}/victim-logo.webp";
        Storage::disk('public')->put($victimPath, 'VICTIM_LOGO_BYTES');
        $platformPath = 'platform/branding/secret-logo.png';
        Storage::disk('public')->put($platformPath, 'PLATFORM_LOGO_BYTES');

        $this->actingAs($s1)->post('/inventory/products', [
            'name' => 'Attack Prod', 'sku' => 'ATK-1', 'price' => 100, 'stock_qty' => 0, 'image_url' => $victimPath,
        ])->assertSessionHas('success');
        $atkProd = Product::where('business_id', $b1->id)->where('sku', 'ATK-1')->firstOrFail();
        $this->assertNull($atkProd->image); // Local disk path refused!

        // Even if a malicious local path somehow existed in DB, deleteStoredProductImage refuses anything outside products/
        $atkProd->forceFill(['image' => $platformPath])->save();
        $this->actingAs($s1)->delete("/inventory/products/{$atkProd->id}")->assertSessionHas('success');
        Storage::disk('public')->assertExists($victimPath);
        Storage::disk('public')->assertExists($platformPath);

        // 3. Token leak audit in Inertia props: store real secrets in Meta Ads, Pixel, Messaging Channel, Courier -> verify NO raw secret leaks into page props!
        $secretMeta = 'EAA_SUPER_SECRET_META_ADS_TOKEN_987654321';
        $secretPixel = 'EAA_SUPER_SECRET_CAPI_PIXEL_TOKEN_555666777';
        $secretPage = 'EAA_SUPER_SECRET_FB_PAGE_TOKEN_111222333';
        $secretCourier = 'STEADFAST_SUPER_SECRET_API_KEY_444555666';

        app(MetaAdsService::class)->connect($b1->id, '1234567890', $secretMeta, $s1);
        app(PixelService::class)->save($b1->id, 'meta', ['id' => '99887766', 'token' => $secretPixel], $s1);
        ChannelConnection::create([
            'business_id' => $b1->id, 'channel' => 'facebook', 'external_id' => '1234567',
            'connect_method' => 'manual', 'status' => 'connected',
            'token_enc' => MetaGraphService::encrypt($secretPage), 'token_type' => 'page',
        ]);
        CourierMethod::create([
            'business_id' => $b1->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['api_key' => $secretCourier, 'api_secret' => 'STEADFAST_SEC_999'],
        ]);

        foreach (['/settings', '/settings?group=api', '/ads', '/ads/meta', '/delivery/ready', '/storefront/connect'] as $url) {
            $html = $this->actingAs($s1)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString($secretMeta, $html, "Meta Ads token leaked on {$url}");
            $this->assertStringNotContainsString($secretPixel, $html, "Pixel token leaked on {$url}");
            $this->assertStringNotContainsString($secretPage, $html, "Page token leaked on {$url}");
            $this->assertStringNotContainsString($secretCourier, $html, "Courier API key leaked on {$url}");
            $this->assertStringNotContainsString('STEADFAST_SEC_999', $html, "Courier API secret leaked on {$url}");
        }
    }

    public function test_view_as_deducts_seller_point_and_admin_own_shop_is_exempt_and_staff_all_modules(): void
    {
        [$b, $s] = $this->sellerShop('ViewAs Target', 'viewas-target', 50);

        // 1. Admin ordering in OWN shop deducts 0 points
        $adminShopId = ShopContext::adminShopId();
        $this->actingAs($this->admin)->post('/orders', [
            'customer_name' => 'Admin Own', 'customer_phone' => '01744445555', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'items' => [['name' => 'Test', 'qty' => 1, 'price' => 300]],
        ])->assertRedirect();
        $this->assertSame(0, app(TokenService::class)->balance($adminShopId));

        // 2. Admin in view-as ordering for Seller deducts 1 point from SELLER's wallet (50 -> 49)!
        $this->actingAs($this->admin)->post("/admin/sellers/{$b->id}/view")->assertRedirect('/dashboard');
        $this->actingAs($this->admin)->post('/orders', [
            'customer_name' => 'ViewAs Buyer', 'customer_phone' => '01744446666', 'customer_address' => 'Dhaka', 'source' => 'FB',
            'items' => [['name' => 'Test', 'qty' => 1, 'price' => 300]],
        ])->assertRedirect();
        $this->assertSame(49, app(TokenService::class)->balance($b->id));
        $this->actingAs($this->admin)->post('/admin/view-as/exit')->assertRedirect('/admin/sellers');

        // 3. Staff permission matrix across modules: each module opens ONLY when ticked, owner-only never delegable!
        $moduleRoutes = [
            'orders' => '/orders',
            'delivery' => '/delivery/parcels',
            'inventory' => '/inventory/products',
            'purchase' => '/purchases',
            'pos' => '/pos',
            'messages' => '/messages/inbox',
            'customers' => '/customers',
            'ads' => '/ads',
            'marketing' => '/marketing',
            'workinbox' => '/work-inbox/control',
            'hrm' => '/hrm',
            'finance' => '/finance',
            'reports' => '/reports',
            'storefront' => '/storefront',
        ];
        $role = Role::create([
            'business_id' => $b->id, 'name' => 'Finance Only', 'slug' => 'finance-only',
            'permissions' => ['finance' => ['view' => true]],
        ]);
        $staff = User::factory()->create([
            'business_id' => $b->id, 'name' => 'Fin Staff', 'email' => 'fin-staff@deep.test',
            'role' => 'staff', 'role_id' => $role->id, 'staff_active' => true, 'email_verified_at' => now(),
        ]);

        $this->flushSession();
        foreach ($moduleRoutes as $mod => $route) {
            $res = $this->actingAs($staff)->get($route);
            if ($mod === 'finance') {
                $this->assertSame(200, $res->getStatusCode(), "Ticked module {$mod} should open");
            } else {
                $this->assertSame(403, $res->getStatusCode(), "Unticked module {$mod} ({$route}) MUST be 403");
            }
        }
        // Owner-only routes always 403 for staff
        $this->actingAs($staff)->get('/billing')->assertForbidden();
        $this->actingAs($staff)->get('/settings')->assertForbidden();
    }

    public function test_query_count_and_performance_audit_across_core_pages(): void
    {
        [$b, $s] = $this->sellerShop('Perf Shop', 'perf-shop', 200);
        // Seed 25 products + 20 orders to detect any N+1 explosion
        for ($i = 1; $i <= 25; $i++) {
            Product::create(['business_id' => $b->id, 'name' => "Prod {$i}", 'sku' => "P-{$i}", 'price' => 500 + $i, 'cost' => 250, 'stock_qty' => 20, 'is_active' => true]);
        }
        $p1 = Product::where('business_id', $b->id)->firstOrFail();
        for ($i = 1; $i <= 20; $i++) {
            app(OrderService::class)->create($b->id, [
                'customer_name' => "Cust {$i}", 'customer_phone' => '0175000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'customer_address' => 'Dhaka', 'district' => 'Dhaka', 'source' => 'FB', 'delivery_charge' => 60,
                'items' => [['product_id' => $p1->id, 'name' => $p1->name, 'qty' => 1, 'price' => $p1->price]],
            ], $s);
        }

        // Warm cache once on /settings, then measure real steady-state query count across all 9 core pages
        $this->actingAs($s)->get('/settings')->assertOk();
        $pages = ['/dashboard', '/orders', '/inventory/products', '/customers', '/finance', '/reports', '/delivery/parcels', '/pos', '/settings'];
        $counts = [];
        foreach ($pages as $url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($s)->get($url)->assertOk();
            $qCount = count(DB::getQueryLog());
            DB::disableQueryLog();
            $counts[$url] = $qCount;
            // Guard against runaway N+1 (> 150 queries on 20 rows)
            $this->assertLessThan(150, $qCount, "Excessive queries ({$qCount}) on {$url}");
        }
        $this->assertNotEmpty($counts);
    }
}
