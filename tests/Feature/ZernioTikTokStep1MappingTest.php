<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\User;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZernioTikTokStep1MappingTest extends TestCase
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

    public function test_step1_admin_can_link_tiktok_and_facebook_accounts_with_platform_validation_and_routing(): void
    {
        $admin = $this->makePlatformAdmin();
        [$shopA, $sellerA] = $this->makeShop('Amira Fabrics');
        [$shopB] = $this->makeShop('Other Shop');

        // 1. Seller cannot call admin mapping endpoint (403)
        $this->actingAs($sellerA)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'tiktok',
                'business_id' => $shopA->id,
                'account_id' => 'tt_acc_01',
                'username' => '@amira.fabrics4',
            ])
            ->assertForbidden();

        // 2. TikTok requires username (page_id NOT required)
        $this->actingAs($admin)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'tiktok',
                'business_id' => $shopA->id,
                'account_id' => 'tt_acc_01',
                'profile_id' => 'prof_scalenow_01',
                'display_name' => 'AMIRA FABRICS',
            ])
            ->assertSessionHasErrors('username');

        // 3. Link TikTok account (@amira.fabrics4) without page_id
        $this->actingAs($admin)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'tiktok',
                'business_id' => $shopA->id,
                'account_id' => 'tt_acc_01',
                'profile_id' => 'prof_scalenow_01',
                'username' => '@amira.fabrics4',
                'display_name' => 'AMIRA FABRICS',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $ttConn = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', 'tt_acc_01')
            ->first();

        $this->assertNotNull($ttConn);
        $this->assertSame($shopA->id, (int) $ttConn->business_id);
        $this->assertSame('prof_scalenow_01', $ttConn->parent_external_id);
        $this->assertSame('AMIRA FABRICS', $ttConn->display_name);
        $this->assertSame('connected', $ttConn->status);
        $this->assertSame('tiktok', $ttConn->meta['platform'] ?? null);
        $this->assertSame('amira.fabrics4', $ttConn->meta['username'] ?? null);
        $this->assertArrayNotHasKey('page_id', (array) $ttConn->meta);

        // 4. Link Facebook account on same shop & profile; page_id routing stays intact
        $this->actingAs($admin)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'facebook',
                'business_id' => $shopA->id,
                'account_id' => 'fb_acc_01',
                'profile_id' => 'prof_scalenow_01',
                'page_id' => '109876543210',
                'display_name' => 'Scalenow Bd Test',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $fbConn = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', 'fb_acc_01')
            ->first();

        $this->assertNotNull($fbConn);
        $this->assertSame('facebook', $fbConn->meta['platform'] ?? null);
        $this->assertSame('109876543210', $fbConn->meta['page_id'] ?? null);
        $this->assertArrayNotHasKey('username', (array) $fbConn->meta);

        // 5. Cross-shop duplicate accountId is rejected with the existing shop's name
        $this->actingAs($admin)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'tiktok',
                'business_id' => $shopB->id,
                'account_id' => 'tt_acc_01',
                'username' => '@amira.fabrics4',
            ])
            ->assertSessionHas('error', fn ($msg) => str_contains((string) $msg, 'Amira Fabrics'));

        $this->assertSame($shopA->id, (int) $ttConn->fresh()->business_id);

        // 6. Re-saving same TikTok account on same shop updates display_name/username cleanly
        $this->actingAs($admin)
            ->post('/admin/settings/zernio/mapping', [
                'platform' => 'tiktok',
                'business_id' => $shopA->id,
                'account_id' => 'tt_acc_01',
                'profile_id' => 'prof_scalenow_01',
                'username' => 'amira.fabrics4',
                'display_name' => 'AMIRA FABRICS OFFICIAL',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, ChannelConnection::where('channel', ZernioService::CHANNEL)->count());
        $this->assertSame('AMIRA FABRICS OFFICIAL', $ttConn->fresh()->display_name);

        // 7. Webhook routing resolves both TikTok (by accountId) and Facebook (by pageId & accountId)
        $svc = app(ZernioService::class);
        $this->assertSame($ttConn->id, $svc->resolveMapping('tt_acc_01', '', 'prof_scalenow_01')?->id);
        $this->assertSame($fbConn->id, $svc->resolveMapping('', '109876543210', '')?->id);
        $this->assertSame($fbConn->id, $svc->resolveMapping('fb_acc_01', '', 'prof_scalenow_01')?->id);

        // 8. adminView() exposes platform, username, page_id, display_name & by_platform counts cleanly
        $view = $svc->adminView();
        $this->assertSame(2, $view['active_connected_accounts']);
        $this->assertSame(1, $view['by_platform']['facebook']);
        $this->assertSame(1, $view['by_platform']['tiktok']);

        $ttRow = collect($view['mappings'])->firstWhere('account_id', 'tt_acc_01');
        $fbRow = collect($view['mappings'])->firstWhere('account_id', 'fb_acc_01');
        $this->assertSame('tiktok', $ttRow['platform']);
        $this->assertSame('amira.fabrics4', $ttRow['username']);
        $this->assertSame('AMIRA FABRICS OFFICIAL', $ttRow['display_name']);
        $this->assertSame('facebook', $fbRow['platform']);
        $this->assertSame('109876543210', $fbRow['page_id']);
    }
}
