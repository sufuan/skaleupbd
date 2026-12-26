<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\Storefront;
use App\Models\User;
use App\Support\RouteRegistry;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class Module18SettingsPlatformAdminLockdownTest extends TestCase
{
    use RefreshDatabase;

    private function makeSeller(string $name = 'Seller Shop'): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'M18'.Str::upper(Str::random(6)),
            'status' => 'approved',
        ]);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'm18-'.strtolower(Str::random(6)),
            'status' => 'published',
        ]);
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'is_platform_admin' => false,
            'email' => 'seller-'.strtolower(Str::random(6)).'@test.local',
        ]);

        return [$biz, $owner];
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email' => 'admin-'.strtolower(Str::random(6)).'@test.local',
        ]);
    }

    public function test_zero_code_production_lockdown_enforces_strict_403_isolation(): void
    {
        [$biz, $seller] = $this->makeSeller('Isolated Shop');
        $admin = $this->makeAdmin();

        // 1. Sellers can NEVER access admin routes, even when SIMULATION_MODE=true.
        config(['simulation.enabled' => true]);
        foreach (['/admin', '/admin/sellers', '/admin/claims', '/admin/storefronts'] as $url) {
            $this->actingAs($seller)->get($url)->assertStatus(403);
        }
        $this->actingAs($seller)->post("/admin/sellers/{$biz->id}/view")->assertStatus(403);

        // 2. When SIMULATION_MODE=true (purple toolbar ON): Admin can enter & exit View-as-Seller.
        $this->actingAs($admin)->post("/admin/sellers/{$biz->id}/view")->assertRedirect('/dashboard');
        $this->actingAs($admin)->post('/admin/view-as/exit')->assertRedirect('/admin/sellers');

        // 3. When SIMULATION_MODE=false (Production mode):
        //    - Sellers ALWAYS get 403 on all admin routes & view-as.
        //    - Platform Admin keeps ALL seller menus & direct access (own ADMIN_SHOP)
        //      plus Platform menus and View-as-Seller (owner rule 2026-12-26).
        config(['simulation.enabled' => false]);
        $this->assertFalse(ShopContext::crossPanelAllowed());

        // Admin outside view-as opens all seller modules directly in his own ADMIN_SHOP
        foreach (['/orders', '/pos', '/inventory/products', '/finance', '/hrm', '/tasks/board', '/billing', '/messages/inbox', '/reports'] as $shopUrl) {
            $this->actingAs($admin)->get($shopUrl)->assertStatus(200, "Expected 200 on {$shopUrl} for Platform Admin");
        }

        // Admin CAN enter View-as-Seller in production mode and work inside that shop, then exit cleanly
        $this->actingAs($admin)->post("/admin/sellers/{$biz->id}/view")->assertRedirect('/dashboard');
        $this->actingAs($admin)->get('/orders')->assertStatus(200);
        $this->actingAs($admin)->post('/admin/view-as/exit')->assertRedirect('/admin/sellers');
        $this->actingAs($admin)->get('/orders')->assertStatus(200);

        // Admin's OWN Platform routes still work 200 OK
        foreach (['/dashboard', '/admin', '/admin/sellers', "/admin/sellers/{$biz->id}", '/admin/claims', '/admin/storefronts', '/settings'] as $adminUrl) {
            $this->actingAs($admin)->get($adminUrl)->assertStatus(200, "Expected 200 on {$adminUrl}");
        }

        // Admin sidebar contains BOTH Platform sections and ALL Seller modules (same as simulation)
        $adminMenu = RouteRegistry::menuFor($admin);
        $allLabels = collect($adminMenu['sections'])->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all();
        $this->assertContains('Platform Home', $allLabels);
        $this->assertContains('Sellers', $allLabels);
        $this->assertContains('All Storefronts', $allLabels);
        $this->assertContains('Settings', $allLabels);
        $this->assertContains('Orders', $allLabels);
        $this->assertContains('POS', $allLabels);
        $this->assertContains('Inventory', $allLabels);
        $this->assertContains('Finance', $allLabels);
        $this->assertContains('Reports', $allLabels);
        $this->assertContains('Messages', $allLabels);
        $this->assertContains('HRM', $allLabels);

        // Seller STILL gets 403 on all admin routes & view-as
        $this->actingAs($seller)->get('/admin')->assertStatus(403);
        $this->actingAs($seller)->get('/admin/sellers')->assertStatus(403);
        $this->actingAs($seller)->post("/admin/sellers/{$biz->id}/view")->assertStatus(403);
    }

    public function test_seller_menu_access_cannot_be_bypassed_by_seller_and_is_enforced_server_side(): void
    {
        [$biz, $seller] = $this->makeSeller('Menu Locked Shop');
        $admin = $this->makeAdmin();

        // Seller cannot call legacy /settings/features-menu to undo Admin restrictions
        $this->actingAs($seller)->post('/settings/features-menu', ['hidden' => []])->assertStatus(403);

        // Admin hides Finance (and attempts to pass Dashboard/Settings which must be stripped)
        $this->actingAs($admin)->post('/admin/settings/seller-features-menu', [
            'business_id' => $biz->id,
            'hidden' => ['Finance', 'Dashboard', 'Settings'],
        ])->assertRedirect();

        // Direct URL access to /finance is blocked server-side with 403
        $this->actingAs($seller)->get('/finance')->assertStatus(403);
        // Dashboard and Settings can never be locked out
        $this->actingAs($seller)->get('/dashboard')->assertStatus(200);
        $this->actingAs($seller)->get('/settings')->assertStatus(200);
    }

    public function test_settings_scope_isolation_deep_links_business_sync_and_staff_token_rotation(): void
    {
        [$biz, $seller] = $this->makeSeller('Settings Sync Shop');
        $admin = $this->makeAdmin();

        // Platform Admin /settings does NOT receive seller forms (hasShop=false, paymentGateway=null, myChannels=null)
        $this->actingAs($admin)->get('/settings?group=gateway')->assertOk()->assertInertia(fn ($page) => $page
            ->where('hasShop', false)
            ->where('paymentGateway', null)
            ->where('myChannels', null)
            ->has('platformPaymentGateway')
        );

        // Deep link /settings?group=templates maps cleanly to calls + templates
        $this->actingAs($seller)->get('/settings?group=templates')->assertOk()->assertInertia(fn ($page) => $page
            ->where('group', 'calls')
            ->where('initialTab', 'templates')
        );

        // Security & Logs page is reachable for seller
        $this->actingAs($seller)->get('/settings?group=security')->assertOk()->assertInertia(fn ($page) => $page
            ->where('group', 'security')
            ->has('devices')
        );

        // Business profile update syncs owner_name & email to businesses table
        $this->actingAs($seller)->post('/settings/business', [
            'name' => 'Synced Shop Name',
            'owner_name' => 'Synced Owner',
            'email' => 'owner@synced.test',
            'mobile' => '01712345678',
            'address' => 'Dhaka',
            'invoice_slug' => 'SYN',
            'default_delivery_cost' => 60,
        ])->assertRedirect();
        $biz->refresh();
        $this->assertSame('Synced Owner', $biz->owner_name);
        $this->assertSame('owner@synced.test', $biz->email);

        // Staff deactivation rotates remember_token
        $staff = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'staff',
            'is_owner' => false,
            'is_platform_admin' => false,
            'staff_active' => true,
            'remember_token' => 'old_remember_token_value',
        ]);
        $this->actingAs($seller)->patch("/settings/staff/{$staff->id}", [
            'name' => $staff->name,
            'staff_active' => false,
        ])->assertRedirect();
        $staff->refresh();
        $this->assertFalse((bool) $staff->staff_active);
        $this->assertNotSame('old_remember_token_value', $staff->remember_token);

        // Platform Clear Cache forgets platform_dynamic_settings.v1
        Cache::put('platform_dynamic_settings.v1', ['cached' => true], 600);
        $this->actingAs($admin)->post('/settings/cache-clear')->assertRedirect();
        $this->assertFalse(Cache::has('platform_dynamic_settings.v1'));

        // REDX is accepted in CourierMethod::TYPES
        $this->assertContains('REDX', CourierMethod::TYPES);
    }

    public function test_platform_admin_guards_admin_shop_and_loads_dashboard_stats_with_suspended(): void
    {
        [$biz] = $this->makeSeller('Suspended Shop');
        $biz->update(['status' => 'rejected', 'status_note' => 'Policy review']);
        $admin = $this->makeAdmin();

        // Dashboard stats include suspended count cleanly
        $this->actingAs($admin)->get('/admin')->assertOk()->assertInertia(fn ($page) => $page
            ->where('stats.suspended', 1)
        );

        // Admin shop itself cannot be viewed/reset via /admin/sellers/{business}
        $adminShopId = ShopContext::adminShopId();
        $this->actingAs($admin)->get("/admin/sellers/{$adminShopId}")->assertStatus(404);
        $this->actingAs($admin)->post("/admin/sellers/{$adminShopId}/reset-data", [
            'mode' => 'full',
            'confirm_text' => 'RESET',
        ])->assertStatus(404);

        // /admin/storefronts excludes internal ADMIN_SHOP from seller storefront list
        $sfProps = $this->actingAs($admin)->get('/admin/storefronts')->assertOk()->viewData('page')['props'];
        $subdomains = array_column($sfProps['storefronts'] ?? [], 'subdomain');
        $this->assertNotContains(ShopContext::ADMIN_SHOP, $subdomains);
    }
}
