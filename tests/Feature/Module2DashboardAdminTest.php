<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkTask;
use App\Services\OrderService;
use App\Support\RouteRegistry;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class Module2DashboardAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function makeShop(string $name, bool $withStorefront = true, array $features = ['call_center'], string $status = 'approved'): array
    {
        $biz = Business::create([
            'name' => $name,
            'owner_name' => $name.' Owner',
            'public_id' => 'm2-'.uniqid(),
            'status' => $status,
        ]);
        if ($withStorefront) {
            DB::table('storefronts')->insert([
                'business_id' => $biz->id,
                'subdomain' => 'm2-'.uniqid(),
                'status' => 'published',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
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
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'password' => Hash::make('SecretPass123!'),
        ]);

        return [$biz, $owner];
    }

    // ---------------------------------------------------------------- Q7-003 View-as-Seller E2E

    public function test_q7_003_admin_view_as_enters_shop_dashboard_unlocked_with_full_power_and_exits_cleanly(): void
    {
        // Deliberately test a shop WITHOUT a hosted storefront (the exact condition that broke Q7-003).
        [$shop, $seller] = $this->makeShop('No-Store Seller Shop', withStorefront: false);
        $admin = User::factory()->platformAdmin()->create();

        // Regular seller can never enter view-as.
        $this->actingAs($seller)->post("/admin/sellers/{$shop->id}/view")->assertForbidden();
        $this->flushSession();

        // Admin enters view-as from /admin/sellers -> redirects to /dashboard.
        $enter = $this->actingAs($admin)->post("/admin/sellers/{$shop->id}/view");
        $enter->assertRedirect('/dashboard');
        $enter->assertSessionHas(ShopContext::SESSION_BUSINESS, $shop->id);
        $enter->assertSessionHas(ShopContext::SESSION_ADMIN, $admin->id);

        // Follow redirect to /dashboard: must render Seller Dashboard (never Storefront/Setup),
        // with viewAs banner populated and full unlocked seller sidebar nav.
        $dash = $this->actingAs($admin)->get('/dashboard');
        $dash->assertOk();
        $page = $dash->viewData('page');
        $this->assertSame('Dashboard', $page['component']);
        $this->assertSame('shop', $page['props']['auth']['context']);
        $this->assertSame($shop->id, $page['props']['viewAs']['business_id']);
        $this->assertSame('No-Store Seller Shop', $page['props']['viewAs']['shop_name']);
        $this->assertNull($page['props']['storeSetup']);
        // Sidebar nav must have real shop menus (Orders, Inventory, Settings), never locked.
        $navJson = json_encode($page['props']['nav']);
        $this->assertStringContainsString('/orders', $navJson);
        $this->assertStringContainsString('/settings', $navJson);
        $this->assertStringNotContainsString('"locked":true', $navJson);

        // Full seller power inside view-as: admin can create an order in the viewed shop.
        $product = Product::create([
            'business_id' => $shop->id,
            'name' => 'ViewAs Shirt',
            'sku' => 'VA-1',
            'price' => 950,
            'cost' => 450,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'is_active' => true,
        ]);
        $this->actingAs($admin)->post('/orders', [
            'customer_name' => 'ViewAs Buyer',
            'customer_phone' => '01715559999',
            'customer_address' => 'Banani, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'items' => [['product_id' => $product->id, 'name' => 'ViewAs Shirt', 'qty' => 1, 'price' => 950]],
        ])->assertRedirect();
        $this->assertDatabaseHas('orders', ['business_id' => $shop->id, 'customer_name' => 'ViewAs Buyer']);

        // Exit view-as cleanly back to /admin/sellers.
        $exit = $this->actingAs($admin)->post('/admin/view-as/exit');
        $exit->assertRedirect('/admin/sellers');
        $exit->assertSessionMissing(ShopContext::SESSION_BUSINESS);

        // Back on /dashboard as platform admin -> renders Platform/Dashboard with viewAs null.
        $backHome = $this->actingAs($admin)->get('/dashboard')->assertOk()->viewData('page');
        $this->assertSame('Platform/Dashboard', $backHome['component']);
        $this->assertNull($backHome['props']['viewAs']);
    }

    // ---------------------------------------------------------------- Notification Badges Across Modules

    public function test_notification_badges_work_across_modules_and_respect_tenancy_and_view_as(): void
    {
        [$shopA, $sellerA] = $this->makeShop('Badge Shop A', withStorefront: true);
        [$shopB, $sellerB] = $this->makeShop('Badge Shop B', withStorefront: true);
        $admin = User::factory()->platformAdmin()->create();
        // Pending seller for Admin sellers_pending badge
        $this->makeShop('Pending New Shop', withStorefront: false, features: [], status: 'pending');

        $productA = Product::create([
            'business_id' => $shopA->id, 'name' => 'Kurti', 'sku' => 'K-1',
            'price' => 800, 'cost' => 400, 'stock_qty' => 20, 'reserved_qty' => 0, 'is_active' => true,
        ]);

        // 1. Order created via OrderService (AI/Woo/etc. path) lights up BOTH orders_list & notifications_unread (exactly 1 bell row)
        $order = app(OrderService::class)->create($shopA->id, [
            'customer_name' => 'Mina Begum',
            'customer_phone' => '01718881111',
            'customer_address' => 'Uttara, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'items' => [['product_id' => $productA->id, 'name' => 'Kurti', 'qty' => 1, 'price' => 800]],
        ], $sellerA, 'AI chat');

        $this->assertSame(1, AppNotification::where('business_id', $shopA->id)->where('link', "/orders/{$order->id}")->count());

        // 2. Unread conversation lights up messages_inbox
        Conversation::create([
            'business_id' => $shopA->id,
            'channel' => 'messenger',
            'external_id' => 'ext-badge-1',
            'customer_name' => 'Chat Buyer',
            'unread_count' => 3,
            'status' => 'open',
        ]);

        // 3. Pending purchase lights up purchases_toreceive
        $supplier = Supplier::create(['business_id' => $shopA->id, 'name' => 'Dhaka Textile']);
        $po = Purchase::create([
            'business_id' => $shopA->id,
            'supplier_id' => $supplier->id,
            'date' => now()->toDateString(),
            'total' => 4000,
            'kind' => 'bill',
        ]);
        PurchaseItem::create([
            'purchase_id' => $po->id,
            'business_id' => $shopA->id,
            'product_id' => $productA->id,
            'qty_ordered' => 10,
            'qty_received' => 0,
            'qty_damaged' => 0,
            'unit_cost' => 400,
        ]);

        // 4. Open WorkTask lights up work_control
        WorkTask::create([
            'business_id' => $shopA->id,
            'rule_key' => 'badge_test',
            'source' => 'orders',
            'priority' => 'urgent',
            'title' => 'Check pending order',
            'status' => 'open',
        ]);

        // Verify ALL badges for Seller A at once
        $countsA = $this->actingAs($sellerA)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $countsA['orders_list']);
        $this->assertSame(1, $countsA['messages_inbox']);
        $this->assertSame(1, $countsA['purchases_toreceive']);
        $this->assertSame(1, $countsA['work_control']);
        $this->assertSame(1, $countsA['notifications_unread']);

        // Seller B sees ZERO of Seller A's badges or notifications
        $this->flushSession();
        $countsB = $this->actingAs($sellerB)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(0, $countsB['orders_list']);
        $this->assertSame(0, $countsB['messages_inbox']);
        $this->assertSame(0, $countsB['purchases_toreceive']);
        $this->assertSame(0, $countsB['work_control']);
        $this->assertSame(0, $countsB['notifications_unread']);

        // Cross-tenant mark-read attempt by Seller B must be a silent no-op
        $notifA = AppNotification::where('business_id', $shopA->id)->firstOrFail();
        $this->actingAs($sellerB)->post("/notifications/{$notifA->id}/read")->assertRedirect();
        $this->assertNull($notifA->fresh()->read_at);

        // Marking orders_list seen clears it, and a SECOND new order re-lights it to 1
        $this->flushSession();
        $afterSeen = $this->actingAs($sellerA)->postJson('/sidebar-counts/seen', ['key' => 'orders_list'])->assertOk()->json();
        $this->assertSame(0, $afterSeen['orders_list']);

        app(OrderService::class)->create($shopA->id, [
            'customer_name' => 'Second Buyer',
            'customer_phone' => '01718882222',
            'customer_address' => 'Gulshan, Dhaka',
            'district' => 'Dhaka',
            'source' => 'FB',
            'delivery_charge' => 60,
            'items' => [['product_id' => $productA->id, 'name' => 'Kurti', 'qty' => 1, 'price' => 800]],
        ], $sellerA, 'Manual');
        $afterSecond = $this->actingAs($sellerA)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $afterSecond['orders_list']);
        $this->assertSame(2, $afterSecond['notifications_unread']);

        // Admin sees sellers_pending = 1 in platform context, and sees Shop A's bell notifications inside View-as
        $this->flushSession();
        $adminCounts = $this->actingAs($admin)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(1, $adminCounts['sellers_pending']);

        $this->actingAs($admin)->post("/admin/sellers/{$shopA->id}/view")->assertRedirect('/dashboard');
        $viewAsCounts = $this->actingAs($admin)->getJson('/sidebar-counts')->assertOk()->json();
        $this->assertSame(2, $viewAsCounts['notifications_unread']);
        $this->actingAs($admin)->post('/notifications/read-all')->assertRedirect();
        $this->assertSame(0, AppNotification::where('business_id', $shopA->id)->whereNull('read_at')->count());
    }

    // ---------------------------------------------------------------- Translation, Quick Search, Dashboard & Auth

    public function test_translation_switching_quick_search_isolation_and_dashboard_ranges(): void
    {
        [$shop, $seller] = $this->makeShop('Locale Shop', withStorefront: true, features: []);

        // Switch locale to Bangla and verify Inertia shares bn locale + Bangla dictionary
        $this->actingAs($seller)->post('/locale/bn')->assertRedirect();
        $bnProps = $this->actingAs($seller)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertSame('bn', $bnProps['locale']);
        $this->assertNotEmpty($bnProps['translations']);

        // Switch back to English; invalid locale 404s
        $this->actingAs($seller)->post('/locale/en')->assertRedirect();
        $enProps = $this->actingAs($seller)->get('/dashboard')->assertOk()->viewData('page')['props'];
        $this->assertSame('en', $enProps['locale']);
        $this->actingAs($seller)->post('/locale/zz')->assertNotFound();

        // Dashboard date range & basis variants + earnings JSON
        $this->actingAs($seller)->get('/dashboard?from=2026-12-01&to=2026-12-24&basis=created')->assertOk();
        $this->actingAs($seller)->get('/dashboard?from=2026-12-18&to=2026-12-24&basis=courier')->assertOk();
        $earnings = $this->actingAs($seller)->getJson('/dashboard/earnings')->assertOk()->json();
        $this->assertArrayHasKey('months', $earnings);
        $this->assertCount(12, $earnings['months']);

        // Quick Search source (props.nav.sections): seller sees NO admin routes, NO Orders Dashboard, NO Call Center (no pack), NO zernio
        $navJson = strtolower(json_encode(RouteRegistry::menuFor($seller)));
        $this->assertStringNotContainsString('/admin', $navJson);
        $this->assertStringNotContainsString('/orders/dashboard', $navJson);
        $this->assertStringNotContainsString('/call-center', $navJson);
        $this->assertStringNotContainsString('zernio', $navJson);
    }

    public function test_login_and_logout_full_flow_for_seller_and_platform_admin(): void
    {
        [, $seller] = $this->makeShop('Auth Shop', withStorefront: true);
        $admin = User::factory()->platformAdmin()->create([
            'password' => Hash::make('AdminPass123!'),
        ]);

        // Guest redirected away from protected pages to /admin/login
        $this->get('/dashboard')->assertRedirect('/admin/login');
        $this->get('/orders')->assertRedirect('/admin/login');

        // Wrong password rejected
        $this->post('/admin/login', [
            'email' => $seller->email,
            'password' => 'WrongPassword!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Valid seller login reaches /dashboard
        $this->post('/admin/login', [
            'email' => $seller->email,
            'password' => 'SecretPass123!',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($seller);
        $this->get('/dashboard')->assertOk();

        // Logout invalidates session and blocks /dashboard again
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/admin/login');

        // Valid admin login reaches /admin and /dashboard (Platform/Dashboard)
        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'AdminPass123!',
        ])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        $this->get('/admin')->assertOk();
        $this->assertSame('Platform/Dashboard', $this->get('/dashboard')->assertOk()->viewData('page')['component']);
    }

    // ---------------------------------------------------------------- Platform Admin & Sellers CRUD

    public function test_platform_admin_sellers_crud_approve_reject_points_and_zero_403_404(): void
    {
        [$pendingShop] = $this->makeShop('Pending CRUD Shop', withStorefront: false, features: [], status: 'pending');
        $admin = User::factory()->platformAdmin()->create();

        // Admin core pages all return 200 OK
        foreach (['/admin', '/admin/sellers', "/admin/sellers/{$pendingShop->id}", '/admin/claims', '/admin/audit-log', '/admin/storefronts'] as $uri) {
            $this->actingAs($admin)->get($uri)->assertOk();
        }

        // UPDATE seller details
        $this->actingAs($admin)->patch("/admin/sellers/{$pendingShop->id}", [
            'name' => 'Renamed CRUD Shop',
            'owner_name' => 'Karim Owner',
            'phone' => '01719990000',
            'address' => 'Banani, Dhaka',
        ])->assertRedirect();
        $this->assertSame('Renamed CRUD Shop', $pendingShop->fresh()->name);

        // ADD points manually
        $beforeBalance = (int) BusinessWallet::where('business_id', $pendingShop->id)->value('balance');
        $this->actingAs($admin)->post("/admin/sellers/{$pendingShop->id}/points", [
            'amount' => 250,
            'note' => 'Module 2 CRUD bonus',
        ])->assertRedirect();
        $this->assertSame($beforeBalance + 250, (int) BusinessWallet::where('business_id', $pendingShop->id)->value('balance'));

        // APPROVE seller
        $this->actingAs($admin)->post("/admin/sellers/{$pendingShop->id}/approve")->assertRedirect();
        $this->assertSame('approved', $pendingShop->fresh()->status);

        // REJECT seller with reason
        $this->actingAs($admin)->post("/admin/sellers/{$pendingShop->id}/reject", [
            'status_note' => 'Verification docs incomplete',
        ])->assertRedirect();
        $this->assertSame('rejected', $pendingShop->fresh()->status);
        $this->assertSame('Verification docs incomplete', $pendingShop->fresh()->status_note);
    }
}
