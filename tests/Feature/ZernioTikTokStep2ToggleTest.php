<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\SellerSetting;
use App\Models\User;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZernioTikTokStep2ToggleTest extends TestCase
{
    use RefreshDatabase;

    private function makePlatformAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function makeShop(string $name): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'shop-'.uniqid(),
            'status' => 'approved',
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        return [$biz, $seller];
    }

    public function test_step2_admin_tiktok_enable_toggle_persists_independently_of_1click_connect(): void
    {
        $admin = $this->makePlatformAdmin();
        [$shopA, $sellerA] = $this->makeShop('Amira Fabrics');
        [$shopB] = $this->makeShop('Second Shop');

        // Default is OFF in adminView()
        $initial = collect(app(ZernioService::class)->adminView()['shops'])->firstWhere('id', $shopA->id);
        $this->assertFalse($initial['tiktok_enabled']);
        $this->assertFalse($initial['zernio_connect_enabled']);

        // Seller cannot toggle TikTok (403)
        $this->actingAs($sellerA)
            ->post("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => true])
            ->assertForbidden();

        // Admin enables TikTok for Shop A via existing route POST /admin/sellers/{business}/tiktok
        $this->actingAs($admin)
            ->post("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => true])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertTrue((bool) SellerSetting::where('business_id', $shopA->id)->value('tiktok_enabled'));
        $afterOn = collect(app(ZernioService::class)->adminView()['shops'])->keyBy('id');
        $this->assertTrue($afterOn[$shopA->id]['tiktok_enabled']);
        $this->assertFalse($afterOn[$shopA->id]['zernio_connect_enabled']);
        $this->assertFalse($afterOn[$shopB->id]['tiktok_enabled']);

        // Enabling 1-click connect on Shop A does not disturb tiktok_enabled
        $this->actingAs($admin)
            ->post("/admin/settings/zernio/seller/{$shopA->id}", ['zernio_connect_enabled' => true])
            ->assertSessionHasNoErrors();

        $afterBoth = collect(app(ZernioService::class)->adminView()['shops'])->firstWhere('id', $shopA->id);
        $this->assertTrue($afterBoth['tiktok_enabled']);
        $this->assertTrue($afterBoth['zernio_connect_enabled']);

        // Admin disables TikTok for Shop A -> persists OFF, 1-click connect stays ON
        $this->actingAs($admin)
            ->post("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => false])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $afterOff = collect(app(ZernioService::class)->adminView()['shops'])->firstWhere('id', $shopA->id);
        $this->assertFalse($afterOff['tiktok_enabled']);
        $this->assertTrue($afterOff['zernio_connect_enabled']);
    }
}
