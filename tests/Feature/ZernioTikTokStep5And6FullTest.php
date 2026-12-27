<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\User;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZernioTikTokStep5And6FullTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdminAndShops(): array
    {
        $admin = User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $shopA = Business::create(['name' => 'Amira Fabrics', 'public_id' => 'amira-'.uniqid(), 'status' => 'approved']);
        $sellerA = User::factory()->create([
            'business_id' => $shopA->id, 'is_owner' => true, 'role' => 'admin', 'is_platform_admin' => false, 'email_verified_at' => now(),
        ]);

        $shopB = Business::create(['name' => 'Second Shop', 'public_id' => 'second-'.uniqid(), 'status' => 'approved']);

        return [$admin, $shopA, $sellerA, $shopB];
    }

    public function test_step5_live_zernio_accounts_endpoint_reports_errors_honestly_and_lists_linked_vs_unlinked(): void
    {
        [$admin, $shopA, $sellerA] = $this->makeAdminAndShops();

        // 1. Seller forbidden (403)
        $this->actingAs($sellerA)->getJson('/admin/settings/zernio/accounts')->assertForbidden();

        // 2. Missing API key returns configured=false (never silent 0 ok)
        $this->actingAs($admin)->getJson('/admin/settings/zernio/accounts')
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('configured', false);

        // Configure API key
        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('invalid-key-123'));

        // 3. Invalid API key (401 from Zernio) returns HTTP 502 + clear error (NEVER silent 0!),
        //    followed by valid Zernio /accounts response with 1 TikTok (linked) + 1 Facebook (unlinked).
        Http::fakeSequence('*/accounts*')
            ->push(['error' => ['message' => 'Invalid API key']], 401)
            ->push([
                'accounts' => [
                    [
                        '_id' => 'tt_amira_live_1',
                        'platform' => 'tiktok',
                        'profileId' => 'prof_scalenow_01',
                        'displayName' => 'AMIRA FABRICS',
                        'username' => '@amira.fabrics4',
                        'isActive' => true,
                    ],
                    [
                        '_id' => 'fb_scalenow_live_2',
                        'platform' => 'facebook',
                        'profileId' => 'prof_scalenow_01',
                        'displayName' => 'Scalenow Bd Test',
                        'platformUserId' => '9988776655',
                        'isActive' => true,
                    ],
                ],
            ], 200);

        $errRes = $this->actingAs($admin)->getJson('/admin/settings/zernio/accounts')
            ->assertStatus(502)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('configured', true);
        $this->assertStringContainsString('Invalid API key', (string) $errRes->json('error'));

        // 4. Valid Zernio /accounts response with 1 Facebook + 1 TikTok (one linked, one unlinked)
        ChannelConnection::create([
            'business_id' => $shopA->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'tt_amira_live_1',
            'parent_external_id' => 'prof_scalenow_01',
            'display_name' => 'AMIRA FABRICS',
            'status' => 'connected',
            'meta' => ['platform' => 'tiktok', 'username' => 'amira.fabrics4'],
        ]);

        $res = $this->actingAs($admin)->getJson('/admin/settings/zernio/accounts')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total', 2);

        $accounts = collect($res->json('accounts'))->keyBy('account_id');
        $this->assertTrue($accounts['tt_amira_live_1']['linked']);
        $this->assertSame('Amira Fabrics', $accounts['tt_amira_live_1']['linked_shop_name']);
        $this->assertSame('amira.fabrics4', $accounts['tt_amira_live_1']['username']);

        $this->assertFalse($accounts['fb_scalenow_live_2']['linked']);
        $this->assertSame('9988776655', $accounts['fb_scalenow_live_2']['page_id']);
    }

    public function test_step6_full_crud_and_webhook_routing_for_tiktok_and_facebook(): void
    {
        [$admin, $shopA, , $shopB] = $this->makeAdminAndShops();
        $secret = 'step6-webhook-secret-xyz';
        app(SettingsService::class)->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret));

        // --- CREATE TikTok & Facebook mappings ---
        $this->actingAs($admin)->post('/admin/settings/zernio/mapping', [
            'platform' => 'tiktok',
            'business_id' => $shopA->id,
            'account_id' => 'tt_crud_1',
            'profile_id' => 'prof_crud_1',
            'username' => '@amira.fabrics4',
            'display_name' => 'AMIRA FABRICS',
        ])->assertSessionHasNoErrors();

        $this->actingAs($admin)->post('/admin/settings/zernio/mapping', [
            'platform' => 'facebook',
            'business_id' => $shopB->id,
            'account_id' => 'fb_crud_2',
            'profile_id' => 'prof_crud_2',
            'page_id' => '777666555',
            'display_name' => 'Scalenow Bd Test',
        ])->assertSessionHasNoErrors();

        $ttConn = ChannelConnection::where('external_id', 'tt_crud_1')->firstOrFail();
        $fbConn = ChannelConnection::where('external_id', 'fb_crud_2')->firstOrFail();

        // --- UPDATE both ---
        $this->actingAs($admin)->post('/admin/settings/zernio/mapping', [
            'platform' => 'tiktok',
            'business_id' => $shopA->id,
            'account_id' => 'tt_crud_1',
            'profile_id' => 'prof_crud_1',
            'username' => '@amira.fabrics4',
            'display_name' => 'AMIRA FABRICS BD',
        ])->assertSessionHasNoErrors();
        $this->assertSame('AMIRA FABRICS BD', $ttConn->fresh()->display_name);

        // --- WEBHOOK ROUTING: TikTok by accountId -> Shop A; Facebook by pageId -> Shop B; Unknown -> null ---
        $svc = app(ZernioService::class);
        $this->assertSame($shopA->id, (int) $svc->resolveMapping('tt_crud_1', '', 'prof_crud_1')?->business_id);
        $this->assertSame($shopB->id, (int) $svc->resolveMapping('', '777666555', '')?->business_id);
        $this->assertNull($svc->resolveMapping('unknown_acc_999', '', ''));

        // Live signed webhook POST for TikTok inbound DM lands on Shop A as channel=tiktok
        $payload = json_encode([
            'event' => 'message.received',
            'id' => 'evt_tt_step6_1',
            'account' => [
                'accountId' => 'tt_crud_1',
                'platform' => 'tiktok',
                'profileId' => 'prof_crud_1',
            ],
            'message' => [
                'id' => 'zmsg_tt_101',
                'conversationId' => 'zconv_tt_101',
                'direction' => 'incoming',
                'text' => 'Bhai ei panjabi er dam koto?',
                'sender' => ['id' => 'tt_cust_55', 'name' => 'Sabbir Test', 'username' => 'sabbir.test'],
            ],
        ]);
        $sig = hash_hmac('sha256', $payload, $secret);
        $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $sig,
        ], $payload)->assertOk();

        $conv = Conversation::where('business_id', $shopA->id)->where('channel', 'tiktok')->first();
        $this->assertNotNull($conv, 'TikTok webhook must create a tiktok conversation on Shop A');
        $this->assertSame('zconv_tt_101', $conv->state_data['zernio_conversation_id'] ?? null);
        $this->assertDatabaseMissing('conversations', ['business_id' => $shopB->id, 'channel' => 'tiktok']);

        // --- DELETE / UNLINK both ---
        $this->actingAs($admin)->delete("/admin/settings/zernio/mapping/{$ttConn->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('channel_connections', ['id' => $ttConn->id]);

        $this->actingAs($admin)->delete("/admin/settings/zernio/mapping/{$fbConn->id}")
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('channel_connections', ['id' => $fbConn->id]);
        $this->assertSame(0, app(ZernioService::class)->adminView()['active_connected_accounts']);
    }
}
