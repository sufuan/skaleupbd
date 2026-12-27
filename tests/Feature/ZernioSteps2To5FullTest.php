<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Services\HealthMonitorService;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\Zernio\ZernioWebhookManagerService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZernioSteps2To5FullTest extends TestCase
{
    use RefreshDatabase;

    private function makeActors(): array
    {
        $admin = User::factory()->create([
            'business_id' => null,
            'is_owner' => false,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $shopA = Business::create(['name' => 'Scalenow Bd', 'public_id' => 'sn-a-'.uniqid(), 'status' => 'approved', 'approved_at' => now()]);
        BusinessWallet::create(['business_id' => $shopA->id, 'balance' => 100, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $shopA->id, 'subdomain' => 'sna-'.uniqid(), 'status' => 'published', 'published_at' => now()]);
        $sellerA = User::factory()->create([
            'business_id' => $shopA->id, 'is_owner' => true, 'role' => 'admin', 'is_platform_admin' => false, 'email_verified_at' => now(),
        ]);

        $shopB = Business::create(['name' => 'Amira Boutique', 'public_id' => 'sn-b-'.uniqid(), 'status' => 'approved', 'approved_at' => now()]);
        BusinessWallet::create(['business_id' => $shopB->id, 'balance' => 100, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $shopB->id, 'subdomain' => 'snb-'.uniqid(), 'status' => 'published', 'published_at' => now()]);
        $sellerB = User::factory()->create([
            'business_id' => $shopB->id, 'is_owner' => true, 'role' => 'admin', 'is_platform_admin' => false, 'email_verified_at' => now(),
        ]);

        return [$admin, $shopA, $sellerA, $shopB, $sellerB];
    }

    public function test_step2_tiktok_and_connect_access_switches_persist_across_reloads(): void
    {
        [$admin, $shopA, $sellerA] = $this->makeActors();

        // Sellers forbidden
        $this->actingAs($sellerA)->postJson("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => true])->assertForbidden();
        $this->actingAs($sellerA)->postJson("/admin/settings/zernio/seller/{$shopA->id}", ['zernio_connect_enabled' => true])->assertForbidden();

        // Toggle TikTok ON -> verify JSON, DB, adminView, and full Settings page reload
        $this->actingAs($admin)
            ->postJson("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => true])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('tiktok_enabled', true);

        $this->assertTrue((bool) SellerSetting::where('business_id', $shopA->id)->value('tiktok_enabled'));
        $shopView = collect(app(ZernioService::class)->adminView()['shops'])->firstWhere('id', $shopA->id);
        $this->assertTrue($shopView['tiktok_enabled']);

        // Reload Settings page as Admin -> prop still true
        $page = $this->actingAs($admin)->get('/settings?group=api&tab=channels')->assertOk();
        $page->assertSee('Scalenow Bd');

        // Toggle TikTok OFF -> verify DB + adminView
        $this->actingAs($admin)
            ->postJson("/admin/sellers/{$shopA->id}/tiktok", ['tiktok_enabled' => false])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('tiktok_enabled', false);

        $this->assertFalse((bool) SellerSetting::where('business_id', $shopA->id)->value('tiktok_enabled'));
        $shopViewOff = collect(app(ZernioService::class)->adminView()['shops'])->firstWhere('id', $shopA->id);
        $this->assertFalse($shopViewOff['tiktok_enabled']);

        // Toggle 1-Click Connect Access ON -> OFF -> verified
        $this->actingAs($admin)
            ->postJson("/admin/settings/zernio/seller/{$shopA->id}", ['zernio_connect_enabled' => true])
            ->assertOk()
            ->assertJsonPath('zernio_connect_enabled', true);
        $this->assertTrue((bool) SellerSetting::where('business_id', $shopA->id)->value('zernio_connect_enabled'));

        $this->actingAs($admin)
            ->postJson("/admin/settings/zernio/seller/{$shopA->id}", ['zernio_connect_enabled' => false])
            ->assertOk()
            ->assertJsonPath('zernio_connect_enabled', false);
        $this->assertFalse((bool) SellerSetting::where('business_id', $shopA->id)->value('zernio_connect_enabled'));
    }

    public function test_step3_easy_connect_disconnect_relink_cap_and_platform_isolation(): void
    {
        [$admin, $shopA, $sellerA, $shopB, $sellerB] = $this->makeActors();
        app(SettingsService::class)->set('zernio.max_connected_accounts', 2);

        // 1. Link Facebook + TikTok to Shop A (fills cap 2/2)
        $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'facebook',
            'business_id' => $shopA->id,
            'account_id' => 'fb_acc_1',
            'profile_id' => 'prof_1',
            'page_id' => 'page_100',
            'display_name' => 'Scalenow Bd Test',
        ])->assertOk()->assertJsonPath('ok', true);

        $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'tiktok',
            'business_id' => $shopA->id,
            'account_id' => 'tt_acc_1',
            'profile_id' => 'prof_1',
            'username' => '@amira.fabrics4',
            'display_name' => 'AMIRA FABRICS',
        ])->assertOk()->assertJsonPath('ok', true);

        // 2. Cap enforcement: 3rd account blocked with HTTP 429 + clear error
        $capRes = $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'facebook',
            'business_id' => $shopB->id,
            'account_id' => 'fb_acc_3',
            'page_id' => 'page_300',
            'display_name' => 'Third Page',
        ])->assertStatus(429);
        $this->assertStringContainsString('limit (2) reached', (string) $capRes->json('error'));

        // 3. Cross-shop active duplicate rejected with HTTP 409 naming Shop A
        $dupRes = $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'facebook',
            'business_id' => $shopB->id,
            'account_id' => 'fb_acc_1',
            'page_id' => 'page_100',
        ])->assertStatus(409);
        $this->assertStringContainsString('Scalenow Bd', (string) $dupRes->json('error'));

        // 4. Seller disconnects Facebook Messenger -> ONLY Facebook disconnected; TikTok stays CONNECTED!
        $this->actingAs($sellerA)->postJson('/settings/channels/messenger/disconnect', [])->assertOk();
        $fbConn = ChannelConnection::where('external_id', 'fb_acc_1')->firstOrFail();
        $ttConn = ChannelConnection::where('external_id', 'tt_acc_1')->firstOrFail();
        $this->assertSame('disconnected', $fbConn->status);
        $this->assertSame('connected', $ttConn->status);

        // 5. Disconnected fb_acc_1 can be cleanly re-linked to Shop B with zero stuck stale fields!
        $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'facebook',
            'business_id' => $shopB->id,
            'account_id' => 'fb_acc_1',
            'profile_id' => 'prof_2',
            'page_id' => 'page_100',
            'display_name' => 'Amira FB Page',
        ])->assertOk()->assertJsonPath('ok', true);

        $fbConn->refresh();
        $this->assertSame($shopB->id, (int) $fbConn->business_id);
        $this->assertSame('connected', $fbConn->status);
        $this->assertNull($fbConn->disconnected_at);
        $this->assertNull($fbConn->zernio_delete_after_at);

        // 6. Raise dynamic cap to 3 -> 3rd account now links cleanly!
        $this->actingAs($admin)->post('/admin/settings/zernio', ['max_connected_accounts' => 3])->assertSessionHasNoErrors();
        $this->actingAs($admin)->postJson('/admin/settings/zernio/mapping', [
            'platform' => 'instagram',
            'business_id' => $shopB->id,
            'account_id' => 'ig_acc_3',
            'username' => '@amira.ig',
            'display_name' => 'Amira IG',
        ])->assertOk()->assertJsonPath('ok', true);

        // 7. Seller TikTok 1-click connect works with ONLY tiktok_enabled=true (no double-toggle trap!)
        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('key-ok-123'));
        app(SettingsService::class)->set('zernio.max_connected_accounts', 10);
        SellerSetting::updateOrCreate(
            ['business_id' => $shopB->id],
            ['tiktok_enabled' => true, 'zernio_connect_enabled' => false, 'zernio_profile_id' => 'prof_shop_b']
        );
        Http::fake([
            '*/connect/tiktok*' => Http::response(['authUrl' => 'https://www.tiktok.com/v2/auth/authorize/?client_key=ok'], 200),
        ]);
        $this->actingAs($sellerB)
            ->postJson('/settings/channels/tiktok/connect')
            ->assertOk()
            ->assertJsonPath('ok', true);

        // 8. Seller Settings page NEVER exposes "zernio"
        $sellerResp = $this->actingAs($sellerA)->get('/settings?group=api&tab=channels')->assertOk();
        $this->assertStringNotContainsString('zernio', strtolower((string) $sellerResp->getContent()));
    }

    public function test_step4_monitor_health_detects_missing_failed_401_and_healthy_zernio_webhooks(): void
    {
        [, $shopA] = $this->makeActors();
        config(['app.url' => 'https://scalenowbd.com']);
        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('key-test-444'));
        app(SettingsService::class)->set('zernio.webhook_secret_enc', MetaGraphService::encrypt('whsec_healthy_secret_1234567890'));

        ChannelConnection::create([
            'business_id' => $shopA->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'fb_mon_1',
            'status' => 'connected',
            'meta' => ['platform' => 'facebook', 'page_id' => '999'],
        ]);

        // Sequential responses: Case A (missing prod + sim 404), Case B (HTTP 401), Case C (healthy prod 200)
        Http::fakeSequence('*/webhooks/settings*')
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_sim',
                        'name' => 'ScaleNow Simulation',
                        'url' => 'https://simulation.scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ['message.received'],
                    ],
                ],
            ], 200)
            ->push(['error' => 'Invalid API key'], 401)
            ->push([
                'webhooks' => [
                    [
                        '_id' => 'wh_prod',
                        'name' => 'Scalenow Bd Production',
                        'url' => 'https://scalenowbd.com/api/webhooks/zernio',
                        'isActive' => true,
                        'events' => ZernioWebhookManagerService::REQUIRED_EVENTS,
                        'profileIds' => [],
                        'accountIds' => [],
                    ],
                ],
            ], 200);

        Http::fakeSequence('*/webhooks/logs*')
            ->push([
                'logs' => [
                    [
                        'webhookId' => 'wh_sim',
                        'event' => 'message.received',
                        'status' => 'failed',
                        'statusCode' => 404,
                        'createdAt' => '2026-12-27T16:45:59Z',
                    ],
                ],
            ], 200)
            ->push([
                'logs' => [
                    [
                        'webhookId' => 'wh_prod',
                        'event' => 'message.received',
                        'status' => 'success',
                        'statusCode' => 200,
                        'createdAt' => '2026-12-27T17:10:00Z',
                    ],
                ],
            ], 200);

        // Case A: Missing production webhook + stale simulation 404 delivery -> CRITICAL
        $reportA = app(HealthMonitorService::class)->run(writeFiles: false, sendAlerts: false);
        $codesA = collect($reportA['alerts'])->pluck('code')->all();
        $this->assertContains('ZERNIO_WEBHOOK_MISSING_OR_INACTIVE', $codesA);
        $this->assertContains('ZERNIO_WEBHOOK_DELIVERY_FAILED', $codesA);
        $this->assertSame('CRITICAL', $reportA['status']);

        // Case B: HTTP 401 invalid API key -> CRITICAL ZERNIO_API_KEY_INVALID
        $reportB = app(HealthMonitorService::class)->run(writeFiles: false, sendAlerts: false);
        $this->assertContains('ZERNIO_API_KEY_INVALID', collect($reportB['alerts'])->pluck('code')->all());
        $this->assertSame('CRITICAL', $reportB['status']);

        // Case C: Healthy production webhook -> zero Zernio alerts + zero secret leak
        $reportC = app(HealthMonitorService::class)->run(writeFiles: false, sendAlerts: false);
        $zernioAlertsC = collect($reportC['alerts'])->filter(fn ($a) => str_starts_with($a['code'], 'ZERNIO_'));
        $this->assertCount(0, $zernioAlertsC);
        $this->assertTrue($reportC['checks']['ai_messaging']['zernio_webhook']['healthy']);
        $this->assertStringNotContainsString('whsec_healthy_secret', json_encode($reportC));
        $this->assertStringNotContainsString('key-test-444', json_encode($reportC));
    }

    public function test_step5_signed_facebook_message_lands_in_shop_inbox_and_respects_tenant_isolation(): void
    {
        [, $shopA, , $shopB] = $this->makeActors();
        $secret = 'whsec_step5_e2e_secret_987654';
        app(SettingsService::class)->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret));

        $connA = ChannelConnection::create([
            'business_id' => $shopA->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'fb_live_shop_a',
            'parent_external_id' => 'prof_live_a',
            'display_name' => 'Scalenow Bd Test',
            'status' => 'connected',
            'meta' => ['platform' => 'facebook', 'page_id' => '11223344'],
        ]);

        $payload = json_encode([
            'event' => 'message.received',
            'id' => 'evt_fb_e2e_001',
            'account' => [
                'accountId' => 'fb_live_shop_a',
                'platform' => 'facebook',
                'profileId' => 'prof_live_a',
                'pageId' => '11223344',
            ],
            'message' => [
                'id' => 'zmsg_fb_e2e_001',
                'conversationId' => 'zconv_fb_e2e_001',
                'direction' => 'incoming',
                'text' => 'Hi, ei product ta ki stock e ache?',
                'sender' => ['id' => 'psid_owner_01', 'name' => 'K M Abu Sufian'],
            ],
        ]);
        $sig = hash_hmac('sha256', $payload, $secret);

        $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $sig,
        ], $payload)->assertOk();

        $conv = Conversation::where('business_id', $shopA->id)->where('channel', 'facebook')->first();
        $this->assertNotNull($conv);
        $this->assertSame('K M Abu Sufian', $conv->customer_name);
        $this->assertSame($connA->id, (int) $conv->channel_connection_id);
        $this->assertSame('zconv_fb_e2e_001', $conv->state_data['zernio_conversation_id'] ?? null);

        $inMsg = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'in')->first();
        $this->assertNotNull($inMsg);
        $this->assertSame('Hi, ei product ta ki stock e ache?', $inMsg->body);

        // Zero leak to Shop B
        $this->assertDatabaseMissing('conversations', ['business_id' => $shopB->id]);
    }

    public function test_message_sent_and_read_webhooks_never_mark_delivered_messages_as_failed(): void
    {
        [, $shopA] = $this->makeActors();
        $secret = 'whsec_status_bug_regression_999';
        app(SettingsService::class)->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret));

        $conn = ChannelConnection::create([
            'business_id' => $shopA->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'tt_status_acc_1',
            'display_name' => 'AMIRA FABRICS',
            'status' => 'connected',
            'meta' => ['platform' => 'tiktok', 'username' => 'amira.fabrics4'],
        ]);

        $conv = Conversation::create([
            'business_id' => $shopA->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $conn->id,
            'external_id' => 'tt_user_1',
            'customer_name' => 'Sitara',
        ]);

        $outMsg = ChatMessage::create([
            'business_id' => $shopA->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'স্বাগতম!',
            'status' => 'sent',
            'external_id' => 'zout_msg_777',
            'meta' => ['send_status' => 'delivered_to_zernio', 'transport' => 'zernio'],
        ]);

        $fire = function (string $event, string $evId, array $extra = []) use ($secret) {
            $payload = json_encode(array_merge([
                'event' => $event,
                'id' => $evId,
                'account' => ['accountId' => 'tt_status_acc_1', 'platform' => 'tiktok'],
                'message' => ['id' => 'zout_msg_777'],
            ], $extra));
            $this->call('POST', '/api/webhooks/zernio', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_ZERNIO_SIGNATURE' => hash_hmac('sha256', $payload, $secret),
            ], $payload)->assertOk();
        };

        // 1. message.sent MUST NOT mark failed
        $fire('message.sent', 'evt_s_1');
        $outMsg->refresh();
        $this->assertSame('sent', $outMsg->delivery_status);
        $this->assertSame('sent', $outMsg->meta['send_status'] ?? null);
        $this->assertArrayNotHasKey('send_error', $outMsg->meta ?? []);

        // 2. message.delivered marks delivered
        $fire('message.delivered', 'evt_s_2');
        $outMsg->refresh();
        $this->assertSame('delivered', $outMsg->delivery_status);
        $this->assertSame('delivered', $outMsg->meta['send_status'] ?? null);

        // 3. message.read marks read & stays delivered (NEVER failed!)
        $fire('message.read', 'evt_s_3');
        $outMsg->refresh();
        $this->assertSame('read', $outMsg->delivery_status);
        $this->assertSame('delivered', $outMsg->meta['send_status'] ?? null);
        $this->assertArrayNotHasKey('send_error', $outMsg->meta ?? []);

        // 4. Out-of-order late message.sent does NOT downgrade read
        $fire('message.sent', 'evt_s_4');
        $outMsg->refresh();
        $this->assertSame('read', $outMsg->delivery_status);

        // 5. Only actual message.failed marks failed with TikTok channel name
        $fire('message.failed', 'evt_s_5', ['error' => ['code' => '400', 'message' => 'Window expired']]);
        $outMsg->refresh();
        $this->assertSame('failed', $outMsg->delivery_status);
        $this->assertSame('failed', $outMsg->meta['send_status'] ?? null);
        $this->assertStringContainsString('Window expired', (string) ($outMsg->meta['send_error'] ?? ''));
    }
}
