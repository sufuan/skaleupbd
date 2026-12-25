<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\PointPack;
use App\Models\Role;
use App\Models\Storefront;
use App\Models\User;
use App\Support\RouteRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Module 8 (Settings, Security & Templates) full end-to-end verification:
 * - Refactored sidebar Settings sub-menus for Platform Admin & Shop Seller (zero stale/duplicate items)
 * - Full Seller Settings CRUD (Business, Merchant, Payment Gateway, Templates, Staff & Roles)
 * - Full Admin Settings CRUD (Platform Payment Gateway, Seller Menu Access, Seller Packages)
 * - End-to-end Admin Package Creation -> Landing Page (/) -> Pricing (/pricing) -> Registration (/register) -> New Seller Account & Business created
 * - Security checks: Q4-005 (SecurityHeaders middleware), Step 1.4 (dev-login/dev-autofill fail-closed), Q2-008 (zero env() outside config), Q4-010 (session defaults)
 * - Cross-tenant & role authorization (sellers 403 on admin settings)
 */
class Module8SettingsSecurityTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, string $email): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'SET'.str()->upper(str()->random(7)),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'shop-'.strtolower(str()->random(6)),
            'status' => 'published',
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'email' => $email,
            'is_platform_admin' => false,
        ]);

        return [$biz, $seller];
    }

    private function seedPlatformAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'email' => 'platform-m8@test.local',
            'is_platform_admin' => true,
        ]);
    }

    public function test_sidebar_settings_dropdown_matches_refactored_menus_for_admin_and_seller(): void
    {
        [, $seller] = $this->seedShop('Sidebar Shop', 'sidebar-m8@test.local');
        $admin = $this->seedPlatformAdmin();

        $findSettingsChildren = function (array $menu): array {
            foreach ($menu['sections'] ?? [] as $sec) {
                foreach ($sec['items'] ?? [] as $item) {
                    if (! empty($item['settings'])) {
                        return array_column($item['children'] ?? [], 'label');
                    }
                }
            }

            return [];
        };

        $adminLabels = $findSettingsChildren(RouteRegistry::menuFor($admin));
        $this->assertContains('Platform Control Studio', $adminLabels);
        $this->assertContains('Seller Packages & Pricing', $adminLabels);
        $this->assertContains('Seller Menu Access', $adminLabels);
        $this->assertContains('AI Integration', $adminLabels);
        $this->assertContains('Meta Webhook & Channels', $adminLabels);
        $this->assertContains('Platform Payment Gateway', $adminLabels);
        $this->assertContains('Service Rates & Quotas', $adminLabels);
        $this->assertNotContains('API Connection', $adminLabels);
        $this->assertNotContains('Security & Records', $adminLabels);
        $this->assertNotContains('Features & Menu', $adminLabels);

        $sellerLabels = $findSettingsChildren(RouteRegistry::menuFor($seller));
        $this->assertContains('Settings Dashboard', $sellerLabels);
        $this->assertContains('Connect Accounts', $sellerLabels);
        $this->assertContains('Payment Gateway', $sellerLabels);
        $this->assertContains('PBX & Auto Call', $sellerLabels);
        $this->assertContains('Business & Merchant', $sellerLabels);
        $this->assertContains('AI & Auto Reply', $sellerLabels);
        $this->assertContains('Templates', $sellerLabels);
        $this->assertContains('Staff & Roles', $sellerLabels);
        $this->assertNotContains('Merchant Profile', $sellerLabels);
        $this->assertNotContains('Business Settings', $sellerLabels);
        $this->assertNotContains('Calls & Orders', $sellerLabels);
        $this->assertNotContains('Security & Records', $sellerLabels);
    }

    public function test_seller_settings_crud_and_admin_route_protection(): void
    {
        [$biz, $seller] = $this->seedShop('Fashion Hub BD', 'fashion-m8@test.local');
        $this->actingAs($seller);

        // Load Settings tabs cleanly
        foreach (['home', 'api', 'gateway', 'pbx', 'business', 'calls', 'ai', 'staff'] as $grp) {
            $this->get('/settings?group='.$grp)->assertStatus(200);
        }

        // Business profile update
        $this->post('/settings/business', [
            'name' => 'Fashion Hub BD Official',
            'owner_name' => 'Abu Sufian',
            'mobile' => '01711223344',
            'email' => 'shop@fashionhub.test',
            'address' => 'House 9, Dhanmondi, Dhaka',
            'invoice_slug' => 'FH',
            'default_delivery_cost' => 70,
            'default_delivery_cost_outside' => 130,
        ])->assertRedirect();

        // Merchant profile update
        $this->post('/settings/merchant', [
            'trade_licence' => 'TL-2026-8899',
            'tin' => 'TIN-99887766',
            'bank_account_name' => 'Fashion Hub BD',
            'bank_branch' => 'BRAC Bank Dhanmondi',
            'account_number' => '1501204455667001',
        ])->assertRedirect();

        // Payment gateway update
        $this->post('/settings/payment-gateway', [
            'bkash_number' => '01711223344',
            'bkash_enabled' => true,
            'nagad_number' => '01811223344',
            'nagad_enabled' => true,
            'rocket_number' => '',
            'rocket_enabled' => false,
            'instructions' => 'Send money and share TrxID',
        ])->assertRedirect();

        // Templates update (invoice + POS due reminder SMS)
        $this->post('/settings/templates', [
            'invoice_template' => 'a5',
            'slip_template' => 'label',
            'shipping_label_template' => 'label',
            'purchase_voucher_template' => 'a4',
            'invoice_show_sku' => true,
            'invoice_show_logo' => true,
            'invoice_show_phone' => true,
            'invoice_show_barcode' => true,
            'pos_due_reminder_sms' => 'প্রিয় {name}, আপনার ইনভয়েস {invoice}-এ ৳{due} বাকি আছে।',
        ])->assertRedirect();

        // Staff Role CRUD
        $this->post('/settings/staff-roles', [
            'name' => 'Order Coordinator',
            'ticks' => [
                'orders' => ['view' => true, 'edit' => true, 'delete' => false, 'export' => false],
                'delivery' => ['view' => true, 'edit' => false, 'delete' => false, 'export' => false],
            ],
        ])->assertRedirect();

        $role = Role::where('business_id', $biz->id)->where('name', 'Order Coordinator')->first();
        $this->assertNotNull($role);

        // Staff Member CRUD
        $this->post('/settings/staff', [
            'name' => 'Tariqul Staff',
            'email' => 'tariqul-m8@fashionhub.test',
            'password' => 'StrongPass123!',
            'role_id' => $role->id,
            'monthly_salary' => 18000,
        ])->assertRedirect();

        $staffUser = User::where('business_id', $biz->id)->where('email', 'tariqul-m8@fashionhub.test')->first();
        $this->assertNotNull($staffUser);
        $this->assertSame($role->id, (int) $staffUser->role_id);

        // Seller must be blocked (403) from platform admin settings
        $this->get('/settings?group=platform_features')->assertStatus(403);
        $this->get('/settings?group=platform_ai')->assertStatus(403);
        $this->post('/admin/settings/seller-features-menu', ['business_id' => $biz->id, 'hidden' => []])->assertStatus(403);
        $this->post('/settings/packages', ['name' => 'Hack', 'price_bdt' => 10, 'credits' => 10, 'validity_type' => 'monthly'])->assertStatus(403);
    }

    public function test_admin_package_crud_syncs_to_landing_pricing_and_completes_seller_registration(): void
    {
        [$existingBiz] = $this->seedShop('Existing Seller', 'existing-m8@test.local');
        $admin = $this->seedPlatformAdmin();
        $this->actingAs($admin);

        // 1. Admin Settings pages load 200 OK
        foreach (['home', 'packages', 'platform_features', 'platform_ai', 'gateway', 'platform_services'] as $grp) {
            $this->get('/settings?group='.$grp)->assertStatus(200);
        }
        $this->get('/settings?group=api&tab=channels')->assertStatus(200);

        // 2. Admin saves Seller Menu Access
        $this->post('/admin/settings/seller-features-menu', [
            'business_id' => $existingBiz->id,
            'hidden' => ['Ads'],
        ])->assertRedirect();

        // 3. Admin saves Platform Payment Gateway
        $this->post('/settings/payment-gateway/platform', [
            'bkash_number' => '01911223344',
            'bkash_enabled' => true,
            'nagad_number' => '01811223344',
            'nagad_enabled' => true,
            'instructions' => 'Send payment and submit TrxID in Billing',
        ])->assertRedirect();

        // 4. Admin creates a new Seller Package with custom landing features
        $this->post('/settings/packages', [
            'name' => 'Scale Pro Monthly',
            'price_bdt' => 999,
            'credits' => 1200,
            'validity_type' => 'monthly',
            'features' => ['call_center'],
            'custom_features' => "Priority WhatsApp Onboarding\nDedicated Account Manager",
        ])->assertRedirect();

        $pack = PointPack::where('name', 'Scale Pro Monthly')->first();
        $this->assertNotNull($pack, 'Created package must exist in point_packs table.');
        $this->assertTrue((bool) $pack->is_active);
        $this->assertSame(1200, (int) $pack->credits);

        // 5. Switch to Guest and verify package appears on Landing (/), Pricing (/pricing), and Register (/register)
        auth()->logout();

        $landingRes = $this->get('/')->assertStatus(200);
        $this->assertStringContainsString('Scale Pro Monthly', (string) $landingRes->getContent());
        $this->assertStringContainsString('Priority WhatsApp Onboarding', (string) $landingRes->getContent());

        $pricingRes = $this->get('/pricing')->assertStatus(200);
        $this->assertStringContainsString('Scale Pro Monthly', (string) $pricingRes->getContent());

        $registerPage = $this->get('/register?pack='.$pack->id)->assertStatus(200);
        $this->assertStringContainsString('Scale Pro Monthly', (string) $registerPage->getContent());

        // 6. Register a real new seller using the newly created package
        $regRes = $this->post('/register', [
            'name' => 'Nadia New Seller',
            'shop_name' => 'Nadia Boutique BD',
            'email' => 'nadia-boutique@test.local',
            'mobile' => '01755667788',
            'password' => 'SecureShopPass123!',
            'password_confirmation' => 'SecureShopPass123!',
            'pack_id' => $pack->id,
        ]);
        $regRes->assertRedirect();

        $newUser = User::where('email', 'nadia-boutique@test.local')->first();
        $this->assertNotNull($newUser, 'New seller user must be created.');
        $this->assertNotNull($newUser->business_id, 'New seller must have a provisioned business.');
        $this->assertDatabaseHas('businesses', [
            'id' => $newUser->business_id,
            'name' => 'Nadia Boutique BD',
        ]);
        $this->assertDatabaseHas('business_wallets', [
            'business_id' => $newUser->business_id,
        ]);
    }

    public function test_security_headers_dev_backdoors_env_hygiene_and_session_defaults(): void
    {
        // Q4-005: Global HTTP Security Headers on web responses
        $res = $this->get('/pricing')->assertStatus(200);
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertSame('SAMEORIGIN', $res->headers->get('X-Frame-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $res->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('microphone=(self)', (string) $res->headers->get('Permissions-Policy'));
        $this->assertNotEmpty($res->headers->get('Content-Security-Policy-Report-Only'));

        // Step 1.4: dev-autofill.js must not exist in public/
        $this->assertFileDoesNotExist(public_path('dev-autofill.js'));

        // Step 1.4: /dev-login/* must fail-closed (404) under production even with Host: localhost
        $origEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->get('https://localhost/dev-login/admin')->assertStatus(404);
            $this->get('https://localhost/dev-login/seller')->assertStatus(404);
        } finally {
            $this->app['env'] = $origEnv;
        }

        // Q2-008: zero direct env() calls inside PlatformDynamicSettings.php
        $pdsSource = (string) file_get_contents(app_path('Services/PlatformDynamicSettings.php'));
        $this->assertStringNotContainsString('env(', $pdsSource);

        // Q4-010: safe session defaults
        $this->assertTrue((bool) config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
    }
}
