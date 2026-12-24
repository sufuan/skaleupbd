<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\PointPack;
use App\Models\Storefront;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SettingsRefactorStep1And2Test extends TestCase
{
    use RefreshDatabase;

    private function makeSeller(array $features = []): array
    {
        $biz = Business::create([
            'name' => 'Refactor Shop '.uniqid(),
            'public_id' => 'sr-'.uniqid(),
            'status' => 'approved',
        ]);

        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'sr-'.uniqid(),
            'status' => 'published',
        ]);

        $pack = PointPack::create([
            'name' => 'Pack '.uniqid(),
            'price_bdt' => 1000,
            'credits' => 1000,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => $features,
        ]);

        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 1000,
            'pack_id' => $pack->id,
            'pack_snapshot' => ['name' => $pack->name, 'features' => $features],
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

    private function makePlatformAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'is_owner' => false,
            'email_verified_at' => now(),
        ]);
    }

    public function test_seller_settings_dashboard_and_all_five_connect_accounts_tabs_load_with_required_props(): void
    {
        [, $seller] = $this->makeSeller(['call_center']);

        $urls = [
            ['/settings', 'home', null],
            ['/settings?group=api&tab=courier', 'api', 'courier'],
            ['/settings?group=api&tab=channels', 'api', 'channels'],
            ['/settings?group=api&tab=website', 'api', 'website'],
            ['/settings?group=api&tab=ads', 'api', 'ads'],
            ['/settings?group=api&tab=sms', 'api', 'sms'],
            ['/settings?group=gateway', 'gateway', null],
            ['/settings?group=pbx', 'pbx', null],
            ['/settings?group=api&tab=gateway', 'api', 'gateway'],
            ['/settings?group=calls&tab=templates', 'calls', 'templates'],
            ['/settings?group=calls&tab=pbx', 'calls', 'pbx'],
        ];

        foreach ($urls as [$url, $expectedGroup, $expectedTab]) {
            $this->actingAs($seller)
                ->get($url)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Settings/Index')
                    ->where('group', $expectedGroup)
                    ->where('initialTab', $expectedTab)
                    ->has('adsConnections.meta')
                    ->has('adsConnections.tiktok')
                    ->has('adsConnections.google')
                    ->has('pixel')
                    ->has('m2.marketing_sms')
                    ->has('m2.integrations.ads_meta')
                    ->has('m2.integrations.pixel_count')
                    ->has('callCenterAccess.has_pack')
                );
        }
    }

    public function test_seller_can_save_tiktok_ad_and_sms_gateway_from_connect_accounts_tabs(): void
    {
        [, $seller] = $this->makeSeller([]);

        $this->actingAs($seller)
            ->post('/ads/platform/tiktok/connect', [
                'advertiser_id' => '7012345678901234567',
                'name' => 'Shop TikTok Ads',
                'token' => str_repeat('t', 32),
            ])
            ->assertRedirect();

        $this->actingAs($seller)
            ->post('/settings/marketing-sms', [
                'provider' => 'amarsms',
                'mode' => 'demo',
                'sender_id' => 'SCALENOW',
                'rate' => 1.75,
                'cap_day' => 2,
                'cap_week' => 5,
            ])
            ->assertRedirect();

        $this->actingAs($seller)
            ->get('/settings?group=api&tab=ads')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('adsConnections.tiktok.connected', true)
                ->where('adsConnections.tiktok.advertiser_id', '7012345678901234567')
                ->where('m2.integrations.ads_tiktok', true)
                ->where('m2.marketing_sms.provider', 'amarsms')
                ->where('m2.marketing_sms.sender_id', 'SCALENOW')
                ->where('m2.marketing_sms.rate', 1.75)
            );
    }

    public function test_ads_module_pages_return_200_with_zero_errors(): void
    {
        [, $seller] = $this->makeSeller([]);

        foreach (['/ads', '/ads/meta', '/ads/tiktok', '/ads/google', '/ads/record-spend', '/ads/ad-profit'] as $url) {
            $this->actingAs($seller)->get($url)->assertOk();
        }
    }

    public function test_platform_admin_settings_routes_return_200_without_403_or_404(): void
    {
        $admin = $this->makePlatformAdmin();

        foreach ([
            '/settings',
            '/settings?group=gateway',
            '/settings?group=pbx',
            '/settings?group=api&tab=channels',
            '/settings?group=platform_branding',
            '/settings?group=platform_landing',
            '/settings?group=packages',
            '/settings?group=platform_services',
            '/settings?group=platform_ai',
        ] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }
}
