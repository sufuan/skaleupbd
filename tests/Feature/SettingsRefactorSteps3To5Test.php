<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SettingsRefactorSteps3To5Test extends TestCase
{
    use RefreshDatabase;

    private function makeShop(string $name): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 's35-'.uniqid(),
            'status' => 'approved',
        ]);

        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 's35-'.uniqid(),
            'status' => 'published',
        ]);

        $pack = PointPack::create([
            'name' => 'Starter '.uniqid(),
            'price_bdt' => 500,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => [],
        ]);

        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'pack_id' => $pack->id,
            'pack_snapshot' => ['name' => $pack->name, 'features' => []],
            'first_purchase_at' => now(),
        ]);

        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'email_verified_at' => now(),
        ]);

        return [$biz, $owner];
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'is_owner' => false,
            'email_verified_at' => now(),
        ]);
    }

    public function test_step_3_shared_meta_app_credentials_save_encrypted_and_preserve_secret_when_blank(): void
    {
        [, $seller] = $this->makeShop('Shared Meta Shop');

        $this->actingAs($seller)
            ->post('/settings/meta-app', [
                'app_id' => '1868393160858315',
                'app_secret' => 'super_secret_meta_9f8b',
            ])
            ->assertRedirect();

        $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sharedMetaApp.app_id', '1868393160858315')
                ->where('sharedMetaApp.app_secret_set', true)
                ->where('sharedMetaApp.app_secret_last4', '9f8b')
            );

        // Saving again with blank secret keeps existing secret intact.
        $this->actingAs($seller)
            ->post('/settings/meta-app', [
                'app_id' => '1868393160858315',
                'app_secret' => '',
            ])
            ->assertRedirect();

        $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sharedMetaApp.app_secret_set', true)
                ->where('sharedMetaApp.app_secret_last4', '9f8b')
            );
    }

    public function test_step_4_custom_package_features_sync_to_landing_and_pricing(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->post('/settings/packages', [
                'name' => 'Scale Pro Custom',
                'price_bdt' => 2400,
                'credits' => 2000,
                'validity_type' => 'monthly',
                'features' => ['call_center'],
                'custom_features' => "Priority WhatsApp onboarding\nFree store setup assistance",
            ])
            ->assertRedirect();

        $pack = PointPack::where('name', 'Scale Pro Custom')->firstOrFail();
        $this->assertSame(
            ['Priority WhatsApp onboarding', 'Free store setup assistance'],
            $pack->customFeatureLines(),
        );

        auth()->logout();

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->where('packs', function ($packs) {
                    $row = collect($packs)->firstWhere('name', 'Scale Pro Custom');

                    return $row !== null
                        && ($row['custom_features'] ?? null) === ['Priority WhatsApp onboarding', 'Free store setup assistance'];
                })
            );

        $this->get('/pricing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pricing')
                ->where('monthly', function ($packs) {
                    $row = collect($packs)->firstWhere('name', 'Scale Pro Custom');

                    return $row !== null
                        && ($row['custom_features'] ?? null) === ['Priority WhatsApp onboarding', 'Free store setup assistance'];
                })
            );
    }

    public function test_step_4_admin_per_seller_features_menu_isolates_shops_and_blocks_sellers(): void
    {
        $admin = $this->makeAdmin();
        [$biz1, $seller1] = $this->makeShop('Shop Alpha');
        [$biz2] = $this->makeShop('Shop Beta');

        $this->actingAs($seller1)
            ->post('/admin/settings/seller-features-menu', [
                'business_id' => $biz1->id,
                'hidden' => ['HRM'],
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->post('/admin/settings/seller-features-menu', [
                'business_id' => $biz1->id,
                'hidden' => ['HRM', 'Purchase'],
            ])
            ->assertRedirect();

        $settings = app(SettingsService::class);
        $this->assertSame(['HRM', 'Purchase'], $settings->get("business.{$biz1->id}.hidden_menus", []));
        $this->assertSame([], $settings->get("business.{$biz2->id}.hidden_menus", []));
    }

    public function test_step_4_admin_reset_shop_data_supports_selective_and_full_without_touching_other_shops(): void
    {
        $admin = $this->makeAdmin();
        [$biz1, $seller1] = $this->makeShop('Reset Target');
        [$biz2] = $this->makeShop('Untouched Neighbor');

        Order::create([
            'business_id' => $biz1->id,
            'invoice_no' => 'OB-R1',
            'customer_name' => 'Buyer 1',
            'customer_phone' => '01711111111',
            'status' => 'Pending',
            'grand_total' => 500,
        ]);
        Order::create([
            'business_id' => $biz2->id,
            'invoice_no' => 'OB-R2',
            'customer_name' => 'Buyer 2',
            'customer_phone' => '01722222222',
            'status' => 'Pending',
            'grand_total' => 600,
        ]);
        Product::create([
            'business_id' => $biz1->id,
            'name' => 'Target Shirt',
            'sku' => 'TS-01',
            'price' => 500,
            'cost' => 250,
            'stock_qty' => 10,
            'is_active' => true,
        ]);
        Customer::create([
            'business_id' => $biz1->id,
            'name' => 'Cust 1',
            'phone' => '01711111111',
        ]);

        // Seller cannot reset own shop via admin route.
        $this->actingAs($seller1)
            ->post("/admin/sellers/{$biz1->id}/reset-data", [
                'mode' => 'full',
                'confirm_text' => 'RESET',
            ])
            ->assertForbidden();

        // Selective reset deletes ONLY orders for biz1; products, customers, and biz2 remain intact.
        $this->actingAs($admin)
            ->post("/admin/sellers/{$biz1->id}/reset-data", [
                'mode' => 'selective',
                'categories' => ['orders'],
                'confirm_text' => 'RESET',
            ])
            ->assertRedirect();

        $this->assertSame(0, Order::where('business_id', $biz1->id)->count());
        $this->assertSame(1, Order::where('business_id', $biz2->id)->count());
        $this->assertSame(1, Product::where('business_id', $biz1->id)->count());
        $this->assertSame(1, Customer::where('business_id', $biz1->id)->count());

        // Full reset wipes products & customers for biz1 while keeping business, owner, wallet, and biz2.
        $this->actingAs($admin)
            ->post("/admin/sellers/{$biz1->id}/reset-data", [
                'mode' => 'full',
                'confirm_text' => 'RESET',
            ])
            ->assertRedirect();

        $this->assertSame(0, Product::where('business_id', $biz1->id)->count());
        $this->assertSame(0, Customer::where('business_id', $biz1->id)->count());
        $this->assertNotNull(Business::find($biz1->id));
        $this->assertNotNull(User::find($seller1->id));
        $this->assertSame(1, Order::where('business_id', $biz2->id)->count());
    }

    public function test_step_5_personal_seller_2fa_works_without_global_switch(): void
    {
        [, $seller1] = $this->makeShop('2FA Shop 1');
        [, $seller2] = $this->makeShop('2FA Shop 2');

        $totp = app(TotpService::class);
        $this->assertFalse($totp->enabled());

        // Seller 1 can open /totp/setup directly even when global switch is OFF.
        $this->actingAs($seller1)
            ->get('/totp/setup')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/TotpSetup'));

        // Simulate completing personal 2FA enrollment for Seller 1 only.
        $seller1->forceFill([
            'totp_secret' => $totp->generateSecret(),
            'totp_confirmed_at' => now(),
        ])->save();

        $this->assertTrue($totp->requiredFor($seller1->fresh()));
        $this->assertFalse($totp->requiredFor($seller2->fresh()));

        // Seller 1 can turn off their own personal 2FA.
        $this->actingAs($seller1)
            ->withSession(['totp_passed_at' => now()->toDateTimeString()])
            ->post('/totp/disable')
            ->assertRedirect();

        $this->assertFalse($seller1->fresh()->hasTotpEnabled());
        $this->assertFalse($totp->requiredFor($seller1->fresh()));
    }

    public function test_settings_response_omits_oversized_link_preload_header(): void
    {
        [, $seller] = $this->makeShop('Header Guard Shop');

        $res = $this->actingAs($seller)->get('/settings')->assertOk();
        $linkHeader = (string) $res->headers->get('Link', '');
        $this->assertLessThan(2048, strlen($linkHeader));
    }
}
