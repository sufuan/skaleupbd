<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\Ai\SchemaGuard;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\Zernio\ZernioConnectService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Phase 2.1 Verification across Platform Admin, Seller, and Admin View-As-Seller:
 * 1. Zernio Messenger Transport card lives in Admin Settings > API Connection > Messaging Channels (not AI Integration).
 * 2. Seller card carries exact approved Bangla + English "Marketing Connector" notice & short reconnect notice,
 *    and stays hidden when self-connect is disabled.
 * 3. Un-migrated database (missing columns/tables) never causes HTTP 500 on Settings, Channels, Inbox, or Zernio webhook.
 * 4. `php artisan app:preflight` detects pending migrations and missing schema and exits non-zero.
 */
class ZernioPhase21FixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SchemaGuard::reset();
    }

    protected function tearDown(): void
    {
        SchemaGuard::reset();
        parent::tearDown();
    }

    private function makeAdmin(): User
    {
        return User::create([
            'name' => 'Platform Admin',
            'email' => 'admin-'.uniqid().'@test.local',
            'password' => bcrypt('password'),
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    /** @return array{0: Business, 1: User} */
    private function makeSeller(string $name, bool $zernioEnabled = false): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'shop-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $user = User::create([
            'name' => $name.' Owner',
            'email' => 'seller-'.uniqid().'@test.local',
            'password' => bcrypt('password'),
            'business_id' => $biz->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        if (class_exists(BusinessWallet::class)) {
            BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100]);
        }
        if (class_exists(Storefront::class)) {
            Storefront::create([
                'business_id' => $biz->id,
                'subdomain' => 'sub-'.uniqid(),
                'status' => 'published',
                'published_at' => now(),
            ]);
        }
        if ($zernioEnabled) {
            app(ZernioConnectService::class)->setEnabledForBusiness($biz->id, true);
        }

        return [$biz, $user];
    }

    public function test_admin_settings_channels_carries_zernio_card_and_existing_routes_keep_working(): void
    {
        $admin = $this->makeAdmin();
        [$biz] = $this->makeSeller('Alpha Shop', false);

        // Existing admin POST endpoints keep working identically and values load back.
        $this->actingAs($admin)
            ->post('/admin/settings/zernio', [
                'api_key' => 'zernio-live-key-4321',
                'webhook_secret' => 'zernio-live-sec-8765',
                'max_connected_accounts' => 5,
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post("/admin/settings/zernio/seller/{$biz->id}", [
                'zernio_connect_enabled' => true,
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('group', 'api')
                ->where('initialTab', 'channels')
                ->where('channelsPlatform', true)
                ->where('zernio.api_key_set', true)
                ->where('zernio.api_key_last4', '4321')
                ->where('zernio.webhook_secret_set', true)
                ->where('zernio.max_connected_accounts', 5)
            );

        // Verify source placement: removed from PlatformAiIntegration, mounted in Settings/Index Api channels tab.
        $aiIntegrationJs = (string) file_get_contents(resource_path('js/Pages/Settings/PlatformAiIntegration.jsx'));
        $settingsIndexJs = (string) file_get_contents(resource_path('js/Pages/Settings/Index.jsx'));
        $this->assertStringNotContainsString('ZernioSettingsCard', $aiIntegrationJs);
        $this->assertStringContainsString('<ZernioSettingsCard', $settingsIndexJs);
    }

    public function test_seller_sees_bilingual_marketing_connector_notice_when_enabled_and_hidden_when_disabled(): void
    {
        [$disabledBiz, $disabledSeller] = $this->makeSeller('Disabled Shop', false);
        [$enabledBiz, $enabledSeller] = $this->makeSeller('Enabled Shop', true);

        // Disabled shop: no admin zernio prop, seller self-connect is false & connection is null (card hidden).
        $this->actingAs($disabledSeller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('channelsPlatform', false)
                ->missing('zernio')
                ->where('myChannels.messenger_oauth.enabled', false)
                ->where('myChannels.messenger_oauth.connection', null)
            );

        // Enabled shop: exact approved Bangla + English notice + short reconnect notice present on props.
        $this->flushSession();
        $this->actingAs($enabledSeller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('channelsPlatform', false)
                ->missing('zernio')
                ->where('myChannels.messenger_oauth.enabled', true)
                ->where('myChannels.messenger_oauth.notice_bn', ZernioConnectService::BANGLA_CONNECT_NOTICE)
                ->where('myChannels.messenger_oauth.notice_en', ZernioConnectService::ENGLISH_CONNECT_NOTICE)
                ->where('myChannels.messenger_oauth.reconnect_notice_bn', ZernioConnectService::BANGLA_RECONNECT_NOTICE)
                ->where('myChannels.messenger_oauth.reconnect_notice_en', ZernioConnectService::ENGLISH_RECONNECT_NOTICE)
            );
    }

    public function test_admin_in_view_as_seller_sees_seller_zernio_card_and_not_admin_card(): void
    {
        $admin = $this->makeAdmin();
        [$biz] = $this->makeSeller('Viewed Shop', true);

        $this->actingAs($admin)
            ->post("/admin/sellers/{$biz->id}/view")
            ->assertRedirect();

        $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('channelsPlatform', false)
                ->missing('zernio')
                ->where('myChannels.messenger_oauth.enabled', true)
                ->where('myChannels.messenger_oauth.notice_bn', ZernioConnectService::BANGLA_CONNECT_NOTICE)
                ->where('myChannels.messenger_oauth.notice_en', ZernioConnectService::ENGLISH_CONNECT_NOTICE)
            );
    }

    public function test_unmigrated_database_missing_columns_does_not_500_on_settings_channels_inbox_or_webhook(): void
    {
        $admin = $this->makeAdmin();
        [$biz, $seller] = $this->makeSeller('PreMigrate Shop', true);

        $s = app(SettingsService::class);
        $secret = 'unmigrated-wh-secret';
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('unmigrated-key-1111'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret));

        Product::create([
            'business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-1',
            'price' => 1250, 'cost' => 800, 'stock_qty' => 10, 'is_active' => true,
        ]);
        ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'zernio',
            'external_id' => 'acct-unmig-1',
            'parent_external_id' => 'prof-unmig-1',
            'display_name' => 'Unmigrated Page',
            'status' => 'connected',
            'meta' => ['page_id' => '777777'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-unmig-1',
            'customer_name' => 'PreMigrate Customer',
        ]);
        ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Hello',
            'status' => 'sent',
            'external_id' => 'zout-unmig-1',
        ]);

        // Simulate code deployed BEFORE migrations ran: drop new Phase 2/1 columns & webhook_events table.
        Schema::dropIfExists('webhook_events');
        Schema::table('seller_settings', function (Blueprint $table) {
            $table->dropIndex('seller_settings_zernio_profile_idx');
            $table->dropColumn(['zernio_connect_enabled', 'zernio_profile_id']);
        });
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->dropIndex('channel_conn_status_del_idx');
            $table->dropColumn(['disconnected_at', 'zernio_delete_after_at', 'scopes_json']);
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('delivery_status');
        });
        SchemaGuard::reset();

        // 1. Admin Settings > Channels works (200 OK, no 500).
        $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk();

        // 2. Seller Settings > Channels works (200 OK, feature safely OFF).
        $this->flushSession();
        $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('myChannels.messenger_oauth.enabled', false)
            );

        // 3. Seller Inbox works (200 OK, no 500).
        $this->actingAs($seller)
            ->get('/messages/inbox')
            ->assertOk();

        // 4. Signed Zernio webhook works via un-migrated fallback (200 OK, no 500).
        Http::fake(['api.zernio.com/*' => Http::response(['messageId' => 'sent-fb-1'], 200)]);
        $payload = [
            'id' => 'evt-unmig-1',
            'event' => 'message.delivered',
            'profiles' => [['id' => 'prof-unmig-1', 'externalId' => (string) $biz->id]],
            'account' => ['accountId' => 'acct-unmig-1', 'pageId' => '777777', 'platform' => 'facebook'],
            'message' => ['id' => 'zout-unmig-1'],
        ];
        $json = json_encode($payload);
        $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => hash_hmac('sha256', $json, $secret),
            'HTTP_X_ZERNIO_EVENT' => 'message.delivered',
        ], $json)->assertOk();

        // 5. Preflight exits non-zero and lists the missing schema items clearly.
        $exit = Artisan::call('app:preflight', ['--json' => true]);
        $this->assertSame(1, $exit);
        $report = json_decode(Artisan::output(), true);
        $this->assertFalse($report['ok']);
        $this->assertContains('table:webhook_events', $report['missing_schema']);
        $this->assertContains('seller_settings.zernio_connect_enabled', $report['missing_schema']);
        $this->assertContains('channel_connections.zernio_delete_after_at', $report['missing_schema']);
    }

    public function test_app_preflight_passes_when_migrated_and_fails_when_migration_pending(): void
    {
        $exitOk = Artisan::call('app:preflight', ['--json' => true]);
        $this->assertSame(0, $exitOk);
        $okReport = json_decode(Artisan::output(), true);
        $this->assertTrue($okReport['ok']);
        $this->assertSame([], $okReport['pending_migrations']);
        $this->assertSame([], $okReport['missing_schema']);

        // Simulate a pending migration by removing one migration record from migrations table.
        DB::table('migrations')
            ->where('migration', '2026_12_22_000131_add_zernio_multitenant_columns_to_seller_settings')
            ->delete();

        $exitFail = Artisan::call('app:preflight', ['--json' => true]);
        $this->assertSame(1, $exitFail);
        $failReport = json_decode(Artisan::output(), true);
        $this->assertFalse($failReport['ok']);
        $this->assertContains(
            '2026_12_22_000131_add_zernio_multitenant_columns_to_seller_settings',
            $failReport['pending_migrations']
        );
    }

    public function test_admin_can_save_meta_app_secret_from_messaging_channels_and_only_last4_is_shown_to_admin(): void
    {
        $admin = $this->makeAdmin();
        [$biz, $seller] = $this->makeSeller('Secret Isolation Shop', true);

        // Before saving: admin sees app_secret_set = false, last4 = null.
        $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channels.app_secret_set', false)
                ->where('channels.app_secret_last4', null)
            );

        // Admin saves Meta App Secret from Messaging Channels page.
        $rawSecret = 'meta-super-secret-value-9876';
        $this->actingAs($admin)
            ->post('/settings/channels', [
                'app_id' => '1868393160858315',
                'app_secret' => $rawSecret,
            ])
            ->assertRedirect();

        // Admin sees app_secret_set = true and last4 = '9876' — NEVER the raw secret value.
        $adminResp = $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channels.app_secret_set', true)
                ->where('channels.app_secret_last4', '9876')
            );
        $this->assertStringNotContainsString($rawSecret, $adminResp->getContent());

        // webhooks:check-secrets now reports global_meta_secret = SET.
        Artisan::call('webhooks:check-secrets', ['--json' => true]);
        $check = json_decode(Artisan::output(), true);
        $this->assertSame('SET', $check['global_meta_secret']);

        // Admin in view-as-seller mode does NOT see platform Meta App Secret.
        $this->actingAs($admin)->post("/admin/sellers/{$biz->id}/view")->assertRedirect();
        $this->actingAs($admin)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channels.app_secret_set', false)
                ->where('channels.app_secret_last4', null)
            );

        // Normal seller NEVER sees platform Meta App Secret.
        $this->flushSession();
        $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('channels.app_secret_set', false)
                ->where('channels.app_secret_last4', null)
            );
    }
}
