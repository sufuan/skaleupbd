<?php

namespace Tests\Feature;

use App\Jobs\Ai\SendZernioMessageJob;
use App\Models\AiRun;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\Zernio\ZernioConnectService;
use App\Services\Zernio\ZernioDisconnectService;
use App\Services\Zernio\ZernioProfileService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 2 Multi-Tenant Zernio Door (Facebook Page Messenger only) verification.
 * Every Zernio HTTP call is faked via Http::fake(); zero live network calls.
 */
class ZernioPhase2MultiTenantTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookSecret = 'phase2-zernio-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'Asia/Dhaka'));
        $s = app(SettingsService::class);
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('zernio-all-profiles-key-9999'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($this->webhookSecret));
        $s->set('zernio.max_connected_accounts', 2);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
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
            'email' => strtolower(str_replace(' ', '', $name)).uniqid().'@test.local',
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

    private function postZernioWebhook(array $payload)
    {
        $json = json_encode($payload);

        return $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => hash_hmac('sha256', $json, $this->webhookSecret),
            'HTTP_X_ZERNIO_EVENT' => $payload['event'] ?? '',
            'HTTP_X_ZERNIO_EVENT_ID' => $payload['id'] ?? '',
        ], $json);
    }

    public function test_feature_switch_off_by_default_blocks_connect(): void
    {
        [$biz, $seller] = $this->makeSeller('Locked Shop', false);

        $this->actingAs($seller)
            ->postJson('/settings/zernio/connect')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'feature_disabled');
    }

    public function test_profile_creation_is_idempotent_and_handles_conflict(): void
    {
        [$biz] = $this->makeSeller('Profile Shop', true);

        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::sequence()
                ->push(['profiles' => []], 200)
                ->push(['profile' => ['_id' => 'prof-biz-'.$biz->id, 'externalId' => (string) $biz->id]], 201),
        ]);

        $profiles = app(ZernioProfileService::class);
        $first = $profiles->ensureProfileForBusiness($biz->id);
        $second = $profiles->ensureProfileForBusiness($biz->id);

        $this->assertTrue($first['ok']);
        $this->assertSame('prof-biz-'.$biz->id, $first['profile_id']);
        $this->assertSame($first['profile_id'], $second['profile_id']);
        $this->assertSame('prof-biz-'.$biz->id, SellerSetting::forBusiness($biz->id)->value('zernio_profile_id'));

        // Only 2 HTTP calls total (GET lookup + POST create); second invocation hits local DB cache.
        Http::assertSentCount(2);
    }

    public function test_profile_creation_recovers_idempotently_from_409_conflict(): void
    {
        [$biz2] = $this->makeSeller('Conflict Shop', true);
        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::sequence()
                ->push(['profiles' => []], 200)
                ->push(['code' => 'profile_external_id_conflict', 'error' => 'Duplicate externalId'], 409)
                ->push(['profiles' => [['_id' => 'prof-recovered', 'externalId' => (string) $biz2->id]]], 200),
        ]);

        $res = app(ZernioProfileService::class)->ensureProfileForBusiness($biz2->id);
        $this->assertTrue($res['ok']);
        $this->assertSame('prof-recovered', $res['profile_id']);
    }

    public function test_connect_flow_excludes_ads_scopes_enforces_signed_single_use_state_and_tenant_isolation(): void
    {
        [$bizA, $sellerA] = $this->makeSeller('Shop Alpha', true);
        [$bizB, $sellerB] = $this->makeSeller('Shop Beta', true);

        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::sequence()
                ->push(['profiles' => [['_id' => 'prof-A', 'externalId' => (string) $bizA->id]]], 200),
            'zernio.com/api/v1/connect/facebook*' => Http::response([
                'authUrl' => 'https://zernio.com/oauth/start?token=abc',
                'state' => 'zernio-state',
            ], 200),
            'zernio.com/api/v1/accounts/acct-A' => Http::response([
                'account' => [
                    '_id' => 'acct-A',
                    'profileId' => 'prof-A',
                    'platform' => 'facebook',
                    'platformUserId' => '100000111111',
                    'displayName' => 'Alpha Fashion Page',
                    'username' => 'alphafashion',
                    'profilePicture' => 'https://cdn.example.com/alpha.jpg',
                    'scopeAreas' => ['messaging'],
                ],
            ], 200),
        ]);

        // Start connect as Seller A and capture the redirect_url sent to Zernio.
        $capturedQuery = [];
        $res = $this->actingAs($sellerA)
            ->postJson('/settings/zernio/connect')
            ->assertOk()
            ->assertJsonPath('auth_url', 'https://zernio.com/oauth/start?token=abc');

        Http::assertSent(function (HttpRequest $r) use (&$capturedQuery) {
            if (! str_contains($r->url(), '/connect/facebook')) {
                return false;
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $capturedQuery);

            return ($capturedQuery['scopes'] ?? '') === 'messaging'
                && ! str_contains(strtolower((string) ($capturedQuery['scopes'] ?? '')), 'ads')
                && ($capturedQuery['profileId'] ?? '') === 'prof-A';
        });

        parse_str((string) parse_url((string) ($capturedQuery['redirect_url'] ?? ''), PHP_URL_QUERY), $cbParams);
        $validState = (string) ($cbParams['connect_state'] ?? '');
        $this->assertNotEmpty($validState);

        // Tampered state is rejected.
        $this->actingAs($sellerA)
            ->getJson('/settings/zernio/callback?connect_state='.urlencode($validState.'tampered').'&accountId=acct-A&profileId=prof-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'tampered_state');

        // Expired state is rejected.
        $expiredState = app(ZernioConnectService::class)->issueStateToken($bizA->id, $sellerA->id, 'prof-A', 1);
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAs($sellerA)
            ->getJson('/settings/zernio/callback?connect_state='.urlencode($expiredState).'&accountId=acct-A&profileId=prof-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'expired_state');
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'Asia/Dhaka'));

        // Cross-tenant attempt: Seller B tries to redeem Seller A's valid state -> REJECTED!
        $crossState = app(ZernioConnectService::class)->issueStateToken($bizA->id, $sellerA->id, 'prof-A');
        $this->flushSession();
        $this->actingAs($sellerB)
            ->getJson('/settings/zernio/callback?connect_state='.urlencode($crossState).'&accountId=acct-A&profileId=prof-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'tenant_mismatch');

        // Seller A redeems their valid state -> succeeds and saves Page name & photo.
        $this->flushSession();
        $this->actingAs($sellerA)
            ->getJson('/settings/zernio/callback?connect_state='.urlencode($validState).'&accountId=acct-A&profileId=prof-A&connected=facebook')
            ->assertOk()
            ->assertJsonPath('page_name', 'Alpha Fashion Page');

        $connA = ChannelConnection::where('business_id', $bizA->id)->where('channel', 'zernio')->sole();
        $this->assertSame('acct-A', $connA->external_id);
        $this->assertSame('Alpha Fashion Page', $connA->display_name);
        $this->assertSame('100000111111', $connA->meta['page_id']);
        $this->assertSame('https://cdn.example.com/alpha.jpg', $connA->meta['picture_url']);

        // Replaying the exact same valid state a second time -> REJECTED!
        $this->actingAs($sellerA)
            ->getJson('/settings/zernio/callback?connect_state='.urlencode($validState).'&accountId=acct-A&profileId=prof-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'replayed_state');

        // Seller B cannot access internal Zernio status endpoint (admin-only), cannot see Seller A's connection, reconnect Seller A's account, or disconnect Seller A.
        $this->flushSession();
        $this->actingAs($sellerB)
            ->getJson('/settings/zernio/status')
            ->assertStatus(403);
        $this->assertNull(app(ZernioConnectService::class)->statusForBusiness($bizB->id)['connection']);

        $this->actingAs($sellerB)
            ->postJson('/settings/zernio/connect', ['reconnect_account_id' => 'acct-A'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'forbidden_account');

        $this->actingAs($sellerB)
            ->postJson('/settings/zernio/disconnect', ['connection_id' => $connA->id])
            ->assertStatus(403);

        $this->assertSame('connected', $connA->fresh()->status);

        // Open-redirect protection check.
        $this->assertFalse(app(ZernioConnectService::class)->isAllowedCallbackUrl('https://evil.example.com/settings/zernio/callback'));
    }

    public function test_global_account_cap_blocks_new_connections_and_alerts_admin_once_per_hour(): void
    {
        [$biz1] = $this->makeSeller('Shop One', true);
        [$biz2] = $this->makeSeller('Shop Two', true);
        [$biz3, $seller3] = $this->makeSeller('Shop Three', true);

        ChannelConnection::create(['business_id' => $biz1->id, 'channel' => 'zernio', 'external_id' => 'acct-1', 'status' => 'connected']);
        ChannelConnection::create(['business_id' => $biz2->id, 'channel' => 'zernio', 'external_id' => 'acct-2', 'status' => 'connected']);

        $this->actingAs($seller3)
            ->postJson('/settings/zernio/connect')
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'account_cap_reached');

        // Second attempt within 1 hour still blocked, admin notification deduplicated to 1.
        $this->actingAs($seller3)
            ->postJson('/settings/zernio/connect')
            ->assertStatus(429);

        $this->assertSame(
            1,
            AppNotification::whereNull('business_id')->where('kind', 'zernio_account_cap_reached')->count()
        );
    }

    public function test_zernio_client_handles_429_retry_after_5xx_backoff_and_402_billing_block_deduped(): void
    {
        $client = app(ZernioClient::class);
        $client->useSleeper(fn (int $s) => null);

        // 429 honoring Retry-After=3, then 500, then 200 success.
        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::sequence()
                ->push(['error' => 'Rate limited'], 429, ['Retry-After' => '3'])
                ->push(['error' => 'Server error'], 502)
                ->push(['profiles' => [['_id' => 'prof-ok']]], 200),
        ]);

        $res = $client->get('/profiles');
        $this->assertTrue($res['ok']);
        $this->assertSame([3, 2], $client->recordedSleeps());
    }

    public function test_zernio_client_402_trips_billing_block_pauses_calls_and_dedupes_admin_alert(): void
    {
        $client = app(ZernioClient::class);
        $client->useSleeper(fn (int $s) => null);

        // 402 PAYMENT_REQUIRED trips billing_blocked, pauses further calls, and deduplicates admin alert.
        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::response(['error' => 'Payment required', 'code' => 'PAYMENT_REQUIRED'], 402),
        ]);

        $res402 = $client->post('/profiles', ['name' => 'Shop X', 'externalId' => '999'], 'idem-402');
        $this->assertFalse($res402['ok']);
        $this->assertSame('billing_blocked', $res402['error_code']);
        $this->assertTrue($client->isBillingBlocked());

        // Subsequent call must short-circuit locally without hitting HTTP again.
        $blocked = $client->get('/profiles');
        $this->assertFalse($blocked['ok']);
        $this->assertSame('billing_blocked', $blocked['error_code']);
        Http::assertSentCount(1);

        // Even if billing block is temporarily cleared and another 402 hits within 1 hour,
        // the admin notification stays deduplicated to max 1 per hour.
        $client->clearBillingBlock();
        $client->post('/profiles', ['name' => 'Shop Y', 'externalId' => '998'], 'idem-402-2');
        $this->assertTrue($client->isBillingBlocked());
        $this->assertSame(
            1,
            AppNotification::whereNull('business_id')->where('kind', 'zernio_billing_blocked')->count()
        );
    }

    public function test_webhook_dedupe_unknown_account_delivery_tracking_and_event_disconnect_never_sets_delete_after(): void
    {
        [$biz, $seller] = $this->makeSeller('Webhook Shop', true);
        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'zernio',
            'external_id' => 'acct-wh-1',
            'parent_external_id' => 'prof-wh-1',
            'display_name' => 'WH Shop Page',
            'status' => 'connected',
            'meta' => ['page_id' => '99887766'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-wh-1',
            'customer_name' => 'Customer WH',
            'channel_connection_id' => $conn->id,
        ]);
        $outMsg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Price is 1,250 taka',
            'status' => 'sent',
            'external_id' => 'zout-100',
            'meta' => ['send_status' => 'delivered_to_zernio'],
        ]);

        // 1. Unknown account is ignored cleanly.
        $this->postZernioWebhook([
            'id' => 'evt-unknown-1',
            'event' => 'account.disconnected',
            'account' => ['accountId' => 'acct-does-not-exist', 'platform' => 'facebook', 'disconnectionType' => 'unintentional'],
        ])->assertOk();
        $this->assertSame('ignored', WebhookEvent::where('event_id', 'evt-unknown-1')->value('status'));

        // 2. message.delivered updates delivery_status and dedupes on duplicate event_id.
        $deliveredPayload = [
            'id' => 'evt-deliv-1',
            'event' => 'message.delivered',
            'profiles' => [['id' => 'prof-wh-1', 'externalId' => (string) $biz->id]],
            'account' => ['accountId' => 'acct-wh-1', 'platform' => 'facebook'],
            'message' => ['id' => 'zout-100', 'platformMessageId' => 'm_100'],
            'statusAt' => '2026-12-22T06:00:00Z',
        ];
        $this->postZernioWebhook($deliveredPayload)->assertOk();
        $this->postZernioWebhook($deliveredPayload)->assertOk(); // duplicate event_id ignored
        $this->assertSame(1, WebhookEvent::where('event_id', 'evt-deliv-1')->count());
        $this->assertSame('delivered', $outMsg->fresh()->delivery_status);

        // 3. message.failed updates delivery_status & meta.send_error (visible in Inbox).
        $this->postZernioWebhook([
            'id' => 'evt-fail-1',
            'event' => 'message.failed',
            'profiles' => [['id' => 'prof-wh-1', 'externalId' => (string) $biz->id]],
            'account' => ['accountId' => 'acct-wh-1', 'platform' => 'facebook'],
            'message' => ['id' => 'zout-100'],
            'error' => ['code' => '10', 'title' => 'Blocked', 'message' => 'Recipient unreachable'],
        ])->assertOk();
        $this->assertSame('failed', $outMsg->fresh()->delivery_status);
        $this->assertSame('failed', $outMsg->fresh()->meta['send_status']);
        $this->assertStringContainsString('Recipient unreachable', (string) $outMsg->fresh()->meta['send_error']);

        // 4. Event-driven account.disconnected (token expiry) NEVER sets zernio_delete_after_at & notifies seller.
        $this->postZernioWebhook([
            'id' => 'evt-disc-1',
            'event' => 'account.disconnected',
            'profiles' => [['id' => 'prof-wh-1', 'externalId' => (string) $biz->id]],
            'account' => [
                'accountId' => 'acct-wh-1',
                'profileId' => 'prof-wh-1',
                'platform' => 'facebook',
                'disconnectionType' => 'unintentional',
                'reason' => 'Facebook token expired',
            ],
        ])->assertOk();

        $conn->refresh();
        $this->assertSame('disconnected', $conn->status);
        $this->assertNull($conn->zernio_delete_after_at, 'Event-driven disconnect MUST NEVER set delete_after');
        $this->assertStringContainsString('token expired', strtolower((string) $conn->last_error));
        $this->assertSame(1, AppNotification::where('business_id', $biz->id)->where('kind', 'zernio_reconnect_required')->count());

        // Settings status reports needs_reconnect = true.
        $status = app(ZernioConnectService::class)->statusForBusiness($biz->id);
        $this->assertTrue($status['connection']['needs_reconnect']);

        // account.error also NEVER sets zernio_delete_after_at.
        $this->postZernioWebhook([
            'id' => 'evt-err-1',
            'event' => 'account.error',
            'profiles' => [['id' => 'prof-wh-1', 'externalId' => (string) $biz->id]],
            'account' => ['accountId' => 'acct-wh-1', 'profileId' => 'prof-wh-1', 'platform' => 'facebook', 'reason' => 'Permission revoked'],
        ])->assertOk();
        $this->assertNull($conn->fresh()->zernio_delete_after_at);
    }

    public function test_seller_disconnect_and_subscription_end_schedule_7d_deletion_reconnect_cancels_and_command_deletes(): void
    {
        [$biz, $seller] = $this->makeSeller('Disconnect Shop', true);
        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'zernio',
            'external_id' => 'acct-del-1',
            'parent_external_id' => 'prof-del-1',
            'display_name' => 'Del Page',
            'status' => 'connected',
        ]);

        // Seller clicks Disconnect -> marks disconnected + sets delete_after = now + 7 days.
        $this->actingAs($seller)
            ->postJson('/settings/zernio/disconnect')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $conn->refresh();
        $this->assertSame('disconnected', $conn->status);
        $this->assertNotNull($conn->zernio_delete_after_at);
        $this->assertTrue($conn->zernio_delete_after_at->equalTo(now()->addDays(7)));

        // Reconnect before deadline (via account.connected) cancels deletion.
        $this->postZernioWebhook([
            'id' => 'evt-reconn-1',
            'event' => 'account.connected',
            'profiles' => [['id' => 'prof-del-1', 'externalId' => (string) $biz->id]],
            'account' => ['accountId' => 'acct-del-1', 'profileId' => 'prof-del-1', 'platform' => 'facebook', 'displayName' => 'Del Page'],
        ])->assertOk();
        $this->assertSame('connected', $conn->fresh()->status);
        $this->assertNull($conn->fresh()->zernio_delete_after_at);

        // Subscription-end callable hook schedules 7-day deletion too.
        $count = app(ZernioDisconnectService::class)->scheduleDisconnectForSubscriptionEnd($biz->id);
        $this->assertSame(1, $count);
        $this->assertNotNull($conn->fresh()->zernio_delete_after_at);

        // Advance 8 days -> dry-run does NOT call HTTP or clear deadline.
        Carbon::setTestNow(now()->addDays(8));
        Http::fake(['zernio.com/api/v1/accounts/acct-del-1' => Http::response(['message' => 'Deleted'], 200)]);

        Artisan::call('zernio:delete-expired-accounts', ['--dry-run' => true]);
        $this->assertStringContainsString('[DRY-RUN]', Artisan::output());
        Http::assertNothingSent();
        $this->assertNotNull($conn->fresh()->zernio_delete_after_at);

        // Live run calls DELETE /v1/accounts/acct-del-1 and clears deadline.
        Artisan::call('zernio:delete-expired-accounts');
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/v1/accounts/acct-del-1'));
        $this->assertNull($conn->fresh()->zernio_delete_after_at);
        $this->assertNotEmpty($conn->fresh()->meta['zernio_deleted_at'] ?? null);
    }

    public function test_window_guard_enforces_strict_24h_and_human_agent_disabled_by_default(): void
    {
        [$biz] = $this->makeSeller('Window Shop', true);
        $guard = app(WindowGuard::class);

        $inside = new Conversation([
            'business_id' => $biz->id,
            'last_inbound_at' => now()->subHours(23),
        ]);
        $d1 = $guard->check($inside, false);
        $this->assertTrue($d1->allowed);
        $this->assertSame('allow', $d1->action);

        $outside = new Conversation([
            'business_id' => $biz->id,
            'last_inbound_at' => now()->subHours(25),
        ]);
        $d2 = $guard->check($outside, false);
        $this->assertFalse($d2->allowed);
        $this->assertSame('window_24h_expired', $d2->reason);

        // HUMAN_AGENT stays disabled by default even for human replies!
        $d3 = $guard->check($outside, true);
        $this->assertFalse($d3->allowed);
        $this->assertNull($d3->messageTag);

        // When explicitly enabled via config: human replies within 7d get HUMAN_AGENT, AI NEVER does.
        config()->set('services.zernio.human_agent_enabled', true);
        $dHuman = $guard->check($outside, true);
        $this->assertTrue($dHuman->allowed);
        $this->assertSame('HUMAN_AGENT', $dHuman->messageTag);

        $dAi = $guard->check($outside, false);
        $this->assertFalse($dAi->allowed);
        $this->assertNull($dAi->messageTag);
    }

    public function test_send_zernio_message_job_sends_with_idempotency_and_respects_window_guard(): void
    {
        [$biz] = $this->makeSeller('Job Shop', true);
        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'zernio',
            'external_id' => 'acct-job-1',
            'status' => 'connected',
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-job-1',
            'customer_name' => 'Job Customer',
            'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subHours(2),
            'state_data' => ['zernio_conversation_id' => 'zconv-job-1', 'zernio_last_event_id' => 'evt-job-1'],
        ]);
        $msg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Hello from new pipeline',
            'status' => 'sent',
        ]);

        Http::fake(['api.zernio.com/v2/messages' => Http::response(['messageId' => 'zsent-55'], 200)]);

        (new SendZernioMessageJob($msg->id))->handle(app(ZernioClient::class), app(WindowGuard::class));

        $msg->refresh();
        $this->assertSame('sent', $msg->delivery_status);
        $this->assertSame('zsent-55', $msg->external_id);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.zernio.com/v2/messages'
            && $r->header('Idempotency-Key')[0] === 'evt-job-1-'.$msg->id);
    }

    public function test_data_retention_command_dry_run_and_purge_never_touch_conversations_messages_or_orders(): void
    {
        [$biz] = $this->makeSeller('Retention Shop', false);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-ret-1',
            'customer_name' => 'Ret Customer',
        ]);
        $msg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'old message stays forever',
            'status' => 'sent',
        ]);
        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'INV-RET-1',
            'customer_name' => 'Ret Customer',
            'customer_phone' => '01711223344',
            'status' => 'Pending',
            'grand_total' => 1200,
        ]);

        // Old (>30d) and recent (<30d) webhook events.
        $oldWebhook = WebhookEvent::create([
            'provider' => 'zernio',
            'event_id' => 'evt-old-35d',
            'event_type' => 'message.received',
            'business_id' => $biz->id,
            'payload_enc' => ['text' => 'old'],
            'status' => 'processed',
            'received_at' => now()->subDays(35),
        ]);
        $recentWebhook = WebhookEvent::create([
            'provider' => 'zernio',
            'event_id' => 'evt-new-5d',
            'event_type' => 'message.received',
            'business_id' => $biz->id,
            'payload_enc' => ['text' => 'recent'],
            'status' => 'processed',
            'received_at' => now()->subDays(5),
        ]);

        // Old (>90d) and recent (<90d) AI run snapshots.
        $oldRun = AiRun::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'pipeline_mode' => 'shadow',
            'context_snapshot_enc' => ['history' => 'old snapshot'],
            'final_action' => 'shadow',
        ]);
        $oldRun->forceFill(['created_at' => now()->subDays(95)])->save();

        $recentRun = AiRun::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'pipeline_mode' => 'shadow',
            'context_snapshot_enc' => ['history' => 'recent snapshot'],
            'final_action' => 'shadow',
        ]);

        // Dry-run mutates nothing.
        Artisan::call('ai:purge-retention', ['--dry-run' => true]);
        $out = Artisan::output();
        $this->assertStringContainsString('[DRY-RUN]', $out);
        $this->assertTrue(WebhookEvent::whereKey($oldWebhook->id)->exists());
        $this->assertNotNull($oldRun->fresh()->context_snapshot_enc);

        // Live purge removes only >30d webhook_events & clears >90d snapshots; core tables untouched.
        Artisan::call('ai:purge-retention');
        $this->assertFalse(WebhookEvent::whereKey($oldWebhook->id)->exists());
        $this->assertTrue(WebhookEvent::whereKey($recentWebhook->id)->exists());
        $this->assertNull($oldRun->fresh()->context_snapshot_enc);
        $this->assertNotNull($recentRun->fresh()->context_snapshot_enc);

        $this->assertTrue(Conversation::whereKey($conv->id)->exists());
        $this->assertTrue(ChatMessage::whereKey($msg->id)->exists());
        $this->assertTrue(Order::whereKey($order->id)->exists());
    }
}
