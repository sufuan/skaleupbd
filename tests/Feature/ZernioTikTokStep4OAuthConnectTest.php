<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZernioTikTokStep4OAuthConnectTest extends TestCase
{
    use RefreshDatabase;

    private function setupSellerShop(): array
    {
        $biz = Business::create([
            'name' => 'Amira Fabrics',
            'public_id' => 'amira-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100, 'first_purchase_at' => now()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'amira-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        $settings = app(SettingsService::class);
        $settings->set('zernio.api_key_enc', MetaGraphService::encrypt('test-zernio-key-12345'));
        $settings->set('zernio.max_connected_accounts', 2);

        return [$biz, $seller];
    }

    public function test_step4_tiktok_1click_oauth_requires_admin_flag_and_saves_mapping_on_callback(): void
    {
        [$biz, $seller] = $this->setupSellerShop();

        // 1. Blocked when admin has NOT turned on 1-click connect access (OFF by default)
        $this->actingAs($seller)
            ->postJson('/settings/channels/tiktok/connect')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'feature_disabled');

        // 2. Turn ON 1-click connect access for this shop (and pre-assign profileId)
        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            [
                'zernio_connect_enabled' => true,
                'tiktok_enabled' => true,
                'zernio_profile_id' => 'prof_amira_01',
            ]
        );

        Http::fake([
            '*/connect/tiktok*' => Http::response([
                'authUrl' => 'https://www.tiktok.com/v2/auth/authorize/?client_key=fake_tt&state=upstream',
            ], 200),
            '*/accounts/tt_oauth_acc_99' => Http::response([
                'account' => [
                    '_id' => 'tt_oauth_acc_99',
                    'platform' => 'tiktok',
                    'profileId' => 'prof_amira_01',
                    'displayName' => 'AMIRA FABRICS',
                    'username' => '@amira.fabrics4',
                    'platformUserId' => 'tt_open_uid_777',
                    'profilePicture' => 'https://cdn.tiktok.com/avatar.jpg',
                    'connectionType' => 'business_app',
                    'scopes' => ['im.chat.read', 'im.chat.write'],
                ],
            ], 200),
        ]);

        // 3. Seller clicks Connect TikTok -> gets TikTok authorize URL via Zernio /connect/tiktok
        $startRes = $this->actingAs($seller)
            ->postJson('/settings/channels/tiktok/connect')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('auth_url', 'https://www.tiktok.com/v2/auth/authorize/?client_key=fake_tt&state=upstream');

        // Extract connect_state from the outbound Zernio /connect/tiktok request's redirect_url
        $capturedState = null;
        Http::assertSent(function ($req) use (&$capturedState) {
            if (! str_contains($req->url(), '/connect/tiktok')) {
                return false;
            }
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $redirect = (string) ($q['redirect_url'] ?? '');
            $this->assertStringContainsString('/settings/channels/tiktok/callback', $redirect);
            parse_str((string) parse_url($redirect, PHP_URL_QUERY), $rq);
            $capturedState = $rq['connect_state'] ?? null;

            return ($q['profileId'] ?? '') === 'prof_amira_01' && ! empty($capturedState);
        });
        $this->assertNotEmpty($capturedState);

        // 4. OAuth callback saves accountId, profileId, platform=tiktok, username=amira.fabrics4
        $this->actingAs($seller)
            ->get('/settings/channels/tiktok/callback?connect_state='.urlencode($capturedState).'&accountId=tt_oauth_acc_99&profileId=prof_amira_01')
            ->assertRedirect('/settings?group=api&tab=channels&channel=tiktok')
            ->assertSessionHas('success');

        $conn = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', 'tt_oauth_acc_99')
            ->first();

        $this->assertNotNull($conn);
        $this->assertSame($biz->id, (int) $conn->business_id);
        $this->assertSame('prof_amira_01', $conn->parent_external_id);
        $this->assertSame('AMIRA FABRICS', $conn->display_name);
        $this->assertSame('connected', $conn->status);
        $this->assertSame('oauth', $conn->connect_method);
        $this->assertSame('tiktok', $conn->meta['platform'] ?? null);
        $this->assertSame('amira.fabrics4', $conn->meta['username'] ?? null);
        $this->assertArrayNotHasKey('page_id', (array) $conn->meta);

        // 5. Replaying single-use state token is rejected
        $this->actingAs($seller)
            ->getJson('/settings/channels/tiktok/callback?connect_state='.urlencode($capturedState).'&accountId=tt_oauth_acc_99&profileId=prof_amira_01')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'replayed_state');

        // 6. Webhook routing resolves the OAuth-created TikTok mapping accurately
        $resolved = app(ZernioService::class)->resolveMapping('tt_oauth_acc_99', '', 'prof_amira_01');
        $this->assertSame($conn->id, $resolved?->id);
    }

    public function test_step4_facebook_oauth_flow_remains_intact_alongside_tiktok(): void
    {
        [$biz, $seller] = $this->setupSellerShop();
        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            [
                'zernio_connect_enabled' => true,
                'zernio_profile_id' => 'prof_fb_01',
            ]
        );

        Http::fake([
            '*/connect/facebook*' => Http::response([
                'authUrl' => 'https://www.facebook.com/v21.0/dialog/oauth?client_id=123',
            ], 200),
        ]);

        $this->actingAs($seller)
            ->postJson('/settings/channels/messenger/connect')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('auth_url', 'https://www.facebook.com/v21.0/dialog/oauth?client_id=123');
    }
}
