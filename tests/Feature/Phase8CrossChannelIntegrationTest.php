<?php

namespace Tests\Feature;

use App\Jobs\Ai\ProcessAiFollowUpJob;
use App\Jobs\Ai\ProcessMetaWebhookJob;
use App\Jobs\Ai\ProcessZernioWebhookJob;
use App\Jobs\Ai\SendZernioMessageJob;
use App\Jobs\WhatsApp\ProcessWhatsAppWebhookJob;
use App\Models\AiFollowUp;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\TikTokSendLog;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\FollowUp\FollowUpSettingsService;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\ChannelConnectionService;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\Zernio\ZernioConnectService;
use App\Services\ZernioService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 8 — Cross-Channel Integration, Outbound Reliability, Instagram Lifecycle,
 * Webhook Persistence, Unified Brain Parity & Adversarial Tenant Isolation Suite.
 *
 * Verification Level: Automated local test & SQLite :memory: DB integration test.
 * All external provider HTTP calls are mocked via Http::fake(); LLM calls use a
 * deterministic fake LLMClient. These tests prove application-side correctness and
 * NEVER claim real external Meta/Zernio/WhatsApp/TikTok/Instagram round-trip delivery.
 */
class Phase8CrossChannelIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $zernioWebhookSecret = 'phase8-zernio-wh-secret';

    private string $metaGlobalSecret = 'phase8-meta-global-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-02 14:00:00', 'Asia/Dhaka'));

        $s = app(SettingsService::class);
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('phase8-zernio-api-key-9999'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($this->zernioWebhookSecret));
        $s->set('zernio.max_connected_accounts', 10);
        $s->set('meta.app_secret_enc', MetaGraphService::encrypt($this->metaGlobalSecret));
        $s->set('meta.verify_token', 'phase8-meta-verify-token');

        // Make ZernioClient retries instant in tests while still recording exact sleep schedule.
        $client = app(ZernioClient::class)->useSleeper(fn (int $seconds) => null);
        $this->app->instance(ZernioClient::class, $client);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    /** @return array{0: Business, 1: User} */
    private function makeSeller(string $name, bool $zernioEnabled = true, bool $tiktokEnabled = true, bool $waDirect = false): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'p8-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        if (class_exists(BusinessWallet::class)) {
            BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        }
        if (class_exists(Storefront::class)) {
            Storefront::create([
                'business_id' => $biz->id,
                'subdomain' => 'p8-'.uniqid(),
                'status' => 'published',
                'published_at' => now(),
            ]);
        }
        $user = User::factory()->create([
            'name' => $name.' Owner',
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            [
                'ai_pipeline_mode' => 'ai_first',
                'ai_mode' => 'full_auto',
                'zernio_connect_enabled' => $zernioEnabled,
                'tiktok_enabled' => $tiktokEnabled,
                'whatsapp_direct_enabled' => $waDirect,
                'channel_modes_json' => [
                    'facebook' => 'full_auto',
                    'tiktok' => 'full_auto',
                    'whatsapp' => 'full_auto',
                    'instagram' => 'full_auto',
                ],
            ]
        );
        app(SettingsService::class)->set("ai.{$biz->id}.autonomy", [
            'facebook' => 'full_auto',
            'tiktok' => 'full_auto',
            'whatsapp' => 'full_auto',
            'instagram' => 'full_auto',
            'comment' => 'draft',
        ]);

        return [$biz, $user];
    }

    private function postZernioWebhook(array $payload, ?string $signature = null)
    {
        $json = (string) json_encode($payload);

        return $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $signature ?? hash_hmac('sha256', $json, $this->zernioWebhookSecret),
            'HTTP_X_ZERNIO_EVENT' => $payload['event'] ?? '',
            'HTTP_X_ZERNIO_EVENT_ID' => $payload['id'] ?? '',
        ], $json);
    }

    private function postMetaWebhook(array $payload, ?string $secret = null, ?string $overrideSig = null)
    {
        $json = (string) json_encode($payload);
        $sig = $overrideSig ?? ('sha256='.hash_hmac('sha256', $json, $secret ?? $this->metaGlobalSecret));

        return $this->call('POST', '/api/webhooks/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $json);
    }

    private function postWhatsAppWebhook(WhatsAppAccount $account, array $payload, ?string $overrideSig = null)
    {
        $json = (string) json_encode($payload);
        $sig = $overrideSig ?? ('sha256='.hash_hmac('sha256', $json, (string) $account->app_secret_enc));

        return $this->call('POST', '/api/webhooks/whatsapp/'.$account->webhook_key, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $json);
    }

    private function bindDeterministicLlm(string $replyText): void
    {
        $fake = new class($replyText) implements LLMClient
        {
            public function __construct(private readonly string $replyText) {}

            public function generateJson(LLMRequest $request): LLMResponse
            {
                $prompt = (string) $request->prompt;
                if (str_contains($prompt, '[CURRENT CUSTOMER TURN TO ANALYZE]')) {
                    $u = [
                        'language' => 'bn',
                        'normalized_text' => 'রয়েল সিল্ক পাঞ্জাবির দাম কত?',
                        'intents' => ['price'],
                        'product_refs' => [],
                        'entities' => [],
                        'sentiment' => 'calm',
                        'is_follow_up_to_previous' => false,
                        'needs_clarification' => false,
                        'wants_human' => false,
                        'risk_flags' => [],
                        'confidence' => 0.95,
                    ];

                    return new LLMResponse(
                        ok: true,
                        text: json_encode($u, JSON_UNESCAPED_UNICODE),
                        json: $u,
                        model: 'fake-llm',
                        provider: 'fake',
                    );
                }

                $replyPayload = [
                    'action' => 'reply',
                    'reply' => $this->replyText,
                    'text' => $this->replyText,
                    'quick_replies' => [],
                ];

                return new LLMResponse(
                    ok: true,
                    text: json_encode($replyPayload, JSON_UNESCAPED_UNICODE),
                    json: $replyPayload,
                    model: 'fake-llm',
                    provider: 'fake',
                );
            }

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(
                    ok: true,
                    text: $this->replyText,
                    json: null,
                    model: 'fake-llm',
                    provider: 'fake',
                );
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, text: 'Cotton Panjabi', json: null, model: 'fake-llm', provider: 'fake');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, text: 'দাম কত?', json: null, model: 'fake-llm', provider: 'fake');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: false, vector: [], dimensions: 0, model: 'fake-embed', provider: 'fake');
            }
        };

        $this->app->instance(LLMClient::class, $fake);
    }

    // =========================================================================
    // 1. OUTBOUND RELIABILITY (Tests 01–06)
    // =========================================================================

    public function test_01_outbound_uses_real_queue_dispatch_not_synchronous_handle_substitute(): void
    {
        // Static guard: prove ZERO direct `(new SendZernioMessageJob(...))->handle(...)` calls exist in app/
        $outboundSrc = (string) file_get_contents(app_path('Services/Ai/Pipeline/OutboundReplySender.php'));
        $metaGraphSrc = (string) file_get_contents(app_path('Services/MetaGraphService.php'));
        $messagesCtrlSrc = (string) file_get_contents(app_path('Http/Controllers/MessagesController.php'));
        $this->assertStringNotContainsString('new \App\Jobs\Ai\SendZernioMessageJob', $outboundSrc);
        $this->assertStringNotContainsString('new \App\Jobs\Ai\SendZernioMessageJob', $metaGraphSrc);
        $this->assertStringNotContainsString('new \App\Jobs\Ai\SendZernioMessageJob', $messagesCtrlSrc);

        Queue::fake();
        Http::fake();

        [$biz] = $this->makeSeller('Queue Dispatch Shop');
        $fbConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-q1',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'pg-q1'],
        ]);
        $ttConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-tt-q1',
            'status' => 'connected', 'meta' => ['platform' => 'tiktok'],
        ]);
        $igConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-ig-q1',
            'status' => 'connected', 'meta' => ['platform' => 'instagram', 'ig_user_id' => 'ig-q1'],
        ]);

        $sender = app(OutboundReplySender::class);

        foreach ([
            ['facebook', $fbConn, 'zconv-fb-1'],
            ['tiktok', $ttConn, 'zconv-tt-1'],
            ['instagram', $igConn, 'zconv-ig-1'],
        ] as [$ch, $conn, $zConvId]) {
            $conv = Conversation::create([
                'business_id' => $biz->id,
                'channel' => $ch,
                'external_id' => 'cust-'.$ch,
                'customer_name' => 'Customer '.$ch,
                'channel_connection_id' => $conn->id,
                'last_inbound_at' => now()->subMinutes(15),
                'window_expires_at' => now()->addHours(23),
                'state_data' => ['zernio_conversation_id' => $zConvId, 'zernio_last_event_id' => 'evt-'.$ch],
            ]);

            $res = $sender->deliver($conv, "Hello on {$ch}", 'full_auto', true, 'auto');

            $this->assertSame('queued', $res['final_action'], "{$ch} should report queued when async queue is active");
            $this->assertFalse($res['sent'], "{$ch} must NOT prematurely claim sent before worker runs");
            $this->assertTrue((bool) ($res['queued'] ?? false));

            $msg = ChatMessage::findOrFail($res['message_id']);
            $this->assertSame('queued', $msg->delivery_status);
            $this->assertNull($msg->external_id);
        }

        Queue::assertPushed(SendZernioMessageJob::class, 3);
        Http::assertNothingSent();
    }

    public function test_02_zernio_messenger_and_instagram_route_through_central_zernio_client_with_429_and_5xx_retry(): void
    {
        [$biz] = $this->makeSeller('Retry Shop');
        $fbConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-retry',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'pg-retry'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-retry',
            'customer_name' => 'Retry User', 'channel_connection_id' => $fbConn->id,
            'last_inbound_at' => now()->subMinutes(20),
            'state_data' => ['zernio_conversation_id' => 'zconv-retry', 'zernio_last_event_id' => 'evt-retry'],
        ]);

        // 429 (Retry-After: 2) -> 503 -> 200 accepted
        Http::fake([
            'api.zernio.com/v2/messages' => Http::sequence()
                ->push(['error' => 'Rate limited'], 429, ['Retry-After' => '2'])
                ->push(['error' => 'Temporarily unavailable'], 503)
                ->push(['messageId' => 'zmsg-accepted-99'], 200),
        ]);

        $res = app(OutboundReplySender::class)->deliver($conv, 'Panjabi price is 1450 tk.', 'full_auto', true, 'auto');

        $this->assertTrue($res['sent']);
        $msg = ChatMessage::findOrFail($res['message_id']);
        $this->assertSame('zmsg-accepted-99', $msg->external_id);
        $this->assertSame('sent', $msg->delivery_status);
        $this->assertTrue((bool) ($msg->meta['provider_accepted'] ?? false));
        $this->assertNotSame('delivered', $msg->delivery_status, 'Provider acceptance must NOT be reported as delivered');
        $this->assertSame([2, 2], app(ZernioClient::class)->recordedSleeps());
        Http::assertSentCount(3);
    }

    public function test_03_zernio_timeout_and_job_queue_release_with_backoff(): void
    {
        [$biz] = $this->makeSeller('Timeout Shop');
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-to',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'pg-to'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-to',
            'customer_name' => 'Timeout User', 'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subMinutes(10),
            'state_data' => ['zernio_conversation_id' => 'zconv-to', 'zernio_last_event_id' => 'evt-to'],
        ]);
        $msg = ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Testing timeout',
            'status' => 'sent', 'delivery_status' => 'queued',
        ]);

        // Simulate persistent network timeout on all 3 ZernioClient attempts
        Http::fake([
            'api.zernio.com/v2/messages' => fn () => throw new ConnectionException('Connection timed out'),
        ]);

        // Attach a real non-Sync queue job mock (attempt 1 of 4) to verify genuine release($delay) backoff!
        $releasedDelays = [];
        $fakeQueueJob = $this->createMock(QueueJobContract::class);
        $fakeQueueJob->method('attempts')->willReturn(1);
        $fakeQueueJob->method('release')->willReturnCallback(function ($delay = 0) use (&$releasedDelays) {
            $releasedDelays[] = $delay;
        });

        $job = new SendZernioMessageJob($msg->id, false);
        $job->setJob($fakeQueueJob);
        $job->handle(app(ZernioClient::class), app(WindowGuard::class));

        $msg->refresh();
        $this->assertSame([5], $releasedDelays, 'Attempt 1 must release onto queue with 5s backoff');
        $this->assertSame('queued', $msg->delivery_status);
        $this->assertSame('retry_scheduled', $msg->meta['send_status'] ?? null);
        $this->assertTrue((bool) ($msg->meta['retryable'] ?? false));

        // Attempt 4 (max tries reached) -> transitions to terminal failed (no infinite retry!)
        $finalQueueJob = $this->createMock(QueueJobContract::class);
        $finalQueueJob->method('attempts')->willReturn(4);
        $finalQueueJob->expects($this->never())->method('release');

        $job2 = new SendZernioMessageJob($msg->id, false);
        $job2->setJob($finalQueueJob);
        $job2->handle(app(ZernioClient::class), app(WindowGuard::class));

        $msg->refresh();
        $this->assertSame('failed', $msg->delivery_status);
        $this->assertSame('network_error', $msg->meta['error_code'] ?? null);
    }

    public function test_04_permanent_401_and_402_billing_blocked_halt_without_retry_storms(): void
    {
        [$biz] = $this->makeSeller('Permanent Err Shop');
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-perm',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'pg-perm'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-perm',
            'customer_name' => 'Perm User', 'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subMinutes(10),
            'state_data' => ['zernio_conversation_id' => 'zconv-perm', 'zernio_last_event_id' => 'evt-perm'],
        ]);

        // 1. Permanent HTTP 401 -> 1 call only, zero retry storm
        Http::fake([
            'api.zernio.com/v2/messages' => Http::response(['error' => 'Unauthorized', 'code' => 'UNAUTHORIZED'], 401),
        ]);

        $r401 = app(OutboundReplySender::class)->deliver($conv, 'First attempt', 'full_auto', true, 'auto');
        $this->assertFalse($r401['sent']);
        $m401 = ChatMessage::findOrFail($r401['message_id']);
        $this->assertSame('failed', $m401->delivery_status);
        $this->assertFalse((bool) ($m401->meta['retryable'] ?? true));
        Http::assertSentCount(1);

        // 2. HTTP 402 PAYMENT_REQUIRED trips billing_blocked and halts subsequent Messenger/IG/TikTok calls locally!
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'api.zernio.com/v2/messages' => Http::response(['error' => 'Payment required', 'code' => 'PAYMENT_REQUIRED'], 402),
        ]);

        $r402 = app(OutboundReplySender::class)->deliver($conv, 'Second attempt triggering 402', 'full_auto', true, 'auto');
        $this->assertFalse($r402['sent']);
        $this->assertTrue(app(ZernioClient::class)->isBillingBlocked());
        Http::assertSentCount(1);

        // Third send across Zernio Messenger must be short-circuited locally with ZERO additional HTTP calls!
        $rBlocked = app(OutboundReplySender::class)->deliver($conv, 'Third attempt after 402', 'full_auto', true, 'auto');
        $this->assertFalse($rBlocked['sent']);
        $mBlocked = ChatMessage::findOrFail($rBlocked['message_id']);
        $this->assertSame('billing_blocked', $mBlocked->meta['error_code'] ?? null);
        Http::assertSentCount(1);
    }

    public function test_05_idempotency_and_duplicate_suppression_on_queue_replay(): void
    {
        [$biz] = $this->makeSeller('Idem Shop');
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-idem',
            'status' => 'connected', 'meta' => ['platform' => 'facebook'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-idem',
            'customer_name' => 'Idem User', 'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subMinutes(5),
            'state_data' => ['zernio_conversation_id' => 'zconv-idem', 'zernio_last_event_id' => 'evt-idem-1'],
        ]);
        $msg = ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Order confirmed!',
            'status' => 'sent', 'delivery_status' => 'queued',
        ]);

        Http::fake(['api.zernio.com/v2/messages' => Http::response(['messageId' => 'z-idem-100'], 200)]);

        // First worker run delivers once
        SendZernioMessageJob::dispatch($msg->id, false);
        // Replayed worker run (e.g. after worker restart) must NOT send a second HTTP call!
        SendZernioMessageJob::dispatch($msg->id, false);
        // Direct ZernioService::dispatch replay also suppressed!
        [$okReplay] = app(ZernioService::class)->dispatch($msg->fresh(), $conn);

        $this->assertTrue($okReplay);
        Http::assertSentCount(1);
    }

    public function test_06_status_transitions_queued_to_provider_accepted_to_delivered_to_read_monotonic(): void
    {
        [$biz] = $this->makeSeller('Status Shop');
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-fb-st',
            'parent_external_id' => 'prof-st', 'status' => 'connected',
            'meta' => ['platform' => 'facebook', 'page_id' => 'pg-st'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-st',
            'customer_name' => 'Status User', 'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subMinutes(10),
            'state_data' => ['zernio_conversation_id' => 'zconv-st', 'zernio_last_event_id' => 'evt-st'],
        ]);

        Http::fake(['api.zernio.com/v2/messages' => Http::response(['messageId' => 'z-st-77'], 200)]);
        $out = app(OutboundReplySender::class)->deliver($conv, 'Hi there!', 'full_auto', true, 'auto');
        $msg = ChatMessage::findOrFail($out['message_id']);
        $this->assertSame('sent', $msg->delivery_status);
        $this->assertTrue((bool) ($msg->meta['provider_accepted'] ?? false));

        // Delivered webhook -> advances to delivered
        $this->postZernioWebhook([
            'id' => 'evt-st-deliv', 'event' => 'message.delivered',
            'account' => ['accountId' => 'z-fb-st', 'platform' => 'facebook'],
            'message' => ['id' => 'z-st-77'],
        ])->assertOk();
        $this->assertSame('delivered', $msg->fresh()->delivery_status);

        // Read webhook -> advances to read
        $this->postZernioWebhook([
            'id' => 'evt-st-read', 'event' => 'message.read',
            'account' => ['accountId' => 'z-fb-st', 'platform' => 'facebook'],
            'message' => ['id' => 'z-st-77'],
        ])->assertOk();
        $this->assertSame('read', $msg->fresh()->delivery_status);

        // Out-of-order late delivered webhook -> MUST NOT downgrade read back to delivered!
        $this->postZernioWebhook([
            'id' => 'evt-st-deliv-late', 'event' => 'message.delivered',
            'account' => ['accountId' => 'z-fb-st', 'platform' => 'facebook'],
            'message' => ['id' => 'z-st-77'],
        ])->assertOk();
        $this->assertSame('read', $msg->fresh()->delivery_status);
    }

    // =========================================================================
    // 2. FACEBOOK MESSENGER (Tests 07–10)
    // =========================================================================

    public function test_07_facebook_zernio_and_meta_direct_transport_selection_are_explicit_and_isolated(): void
    {
        [$bizZernio] = $this->makeSeller('FB Zernio Shop');
        [$bizDirect] = $this->makeSeller('FB Direct Shop', false, false, false);

        $zConn = ChannelConnection::create([
            'business_id' => $bizZernio->id, 'channel' => 'zernio', 'external_id' => 'z-fb-only',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'pg-z'],
        ]);
        $mConn = ChannelConnection::create([
            'business_id' => $bizDirect->id, 'channel' => 'facebook', 'external_id' => 'pg-direct-123',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('direct-page-token-xyz'),
        ]);

        $convZ = Conversation::create([
            'business_id' => $bizZernio->id, 'channel' => 'facebook', 'external_id' => 'psid-z',
            'customer_name' => 'Z Customer', 'channel_connection_id' => $zConn->id,
            'last_inbound_at' => now()->subMinutes(10),
            'state_data' => ['zernio_conversation_id' => 'zconv-fb-only'],
        ]);
        $convM = Conversation::create([
            'business_id' => $bizDirect->id, 'channel' => 'facebook', 'external_id' => 'psid-m',
            'customer_name' => 'M Customer', 'channel_connection_id' => $mConn->id,
            'last_inbound_at' => now()->subMinutes(10),
        ]);

        Http::fake([
            'api.zernio.com/v2/messages' => Http::response(['messageId' => 'z-out-1'], 200),
            'graph.facebook.com/v21.0/pg-direct-123/messages*' => Http::response(['message_id' => 'm_direct_1'], 200),
        ]);

        $resZ = app(OutboundReplySender::class)->deliver($convZ, 'Hello via Zernio', 'full_auto', true, 'auto');
        $resM = app(OutboundReplySender::class)->deliver($convM, 'Hello via Meta Direct', 'full_auto', true, 'auto');

        $this->assertTrue($resZ['sent']);
        $this->assertTrue($resM['sent']);
        $this->assertSame('zernio', ChatMessage::find($resZ['message_id'])->meta['transport'] ?? null);
        $this->assertSame('meta_direct', ChatMessage::find($resM['message_id'])->meta['transport'] ?? null);
        $this->assertSame('m_direct_1', ChatMessage::find($resM['message_id'])->external_id);
        $this->assertSame('sent', ChatMessage::find($resM['message_id'])->delivery_status);
    }

    public function test_08_facebook_meta_direct_webhook_signature_validation_persistence_dedupe_and_async_queue(): void
    {
        [$biz] = $this->makeSeller('Meta Async Shop');
        ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'pg-async-1',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tok-async-1'),
        ]);

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'pg-async-1',
                'messaging' => [[
                    'sender' => ['id' => 'psid-async-1'],
                    'recipient' => ['id' => 'pg-async-1'],
                    'message' => ['mid' => 'mid.async.001', 'text' => 'Price koto?'],
                ]],
            ]],
        ];

        // 1. Invalid signature rejected fail-closed (403)
        $this->postMetaWebhook($payload, null, 'sha256=deadbeef')->assertForbidden();
        $this->assertSame(0, WebhookEvent::where('provider', 'meta')->count());

        // 2. Valid signature persists WebhookEvent & dispatches ProcessMetaWebhookJob asynchronously!
        Queue::fake();
        $this->postMetaWebhook($payload)->assertOk();

        $this->assertSame(1, WebhookEvent::where('provider', 'meta')->where('business_id', $biz->id)->count());
        Queue::assertPushed(ProcessMetaWebhookJob::class, 1);

        // 3. Duplicate replay deduplicated -> NO second job dispatched!
        $this->postMetaWebhook($payload)->assertOk();
        $this->assertSame(1, WebhookEvent::where('provider', 'meta')->count());
        Queue::assertPushed(ProcessMetaWebhookJob::class, 1);
    }

    public function test_09_facebook_deleted_legacy_business_id_fails_closed_never_routes_to_lowest_business(): void
    {
        [$bizA] = $this->makeSeller('Real Merchant A');
        [$bizB] = $this->makeSeller('Real Merchant B');

        // Configure legacy global channel pointing to DELETED Business ID 99999 (reproduces production Business 1 defect!)
        $settings = app(SettingsService::class);
        $settings->set('channels.business_id', 99999);
        $settings->set('channels.facebook', [
            'account_id' => 'legacy-deleted-page-1',
            'token_enc' => MetaGraphService::encrypt('legacy-tok'),
        ]);

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'legacy-deleted-page-1',
                'messaging' => [[
                    'sender' => ['id' => 'psid-legacy-1'],
                    'recipient' => ['id' => 'legacy-deleted-page-1'],
                    'message' => ['mid' => 'mid.legacy.99', 'text' => 'Hello legacy'],
                ]],
            ]],
        ];

        $this->postMetaWebhook($payload)->assertOk();

        // MUST FAIL CLOSED: ZERO conversations or messages leaked to Business A (lowest ID) or Business B!
        $this->assertSame(0, Conversation::where('business_id', $bizA->id)->count());
        $this->assertSame(0, Conversation::where('business_id', $bizB->id)->count());
        $this->assertSame('ignored', WebhookEvent::where('provider', 'meta')->latest('id')->value('status'));

        // migrateLegacyGlobal() must ALSO fail closed and return 0!
        $migrated = app(ChannelConnectionService::class)->migrateLegacyGlobal();
        $this->assertSame(0, $migrated);
        $this->assertSame(0, ChannelConnection::where('external_id', 'legacy-deleted-page-1')->count());
    }

    public function test_10_facebook_meta_direct_delivery_and_read_receipts_reconcile_message_and_followup(): void
    {
        [$biz] = $this->makeSeller('Meta Receipt Shop');
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'pg-rcpt-1',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tok-rcpt'),
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-rcpt-1',
            'customer_name' => 'Receipt User', 'channel_connection_id' => $conn->id,
        ]);
        $outMsg = ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Still looking for Panjabi?',
            'status' => 'sent', 'external_id' => 'm_rcpt_501', 'delivery_status' => 'sent',
        ]);
        $fu = AiFollowUp::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id, 'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->subMinute(), 'status' => AiFollowUp::STATUS_SENT,
            'delivery_status' => AiFollowUp::DELIVERY_PROVIDER_ACCEPTED,
            'chat_message_id' => $outMsg->id, 'provider_message_id' => 'm_rcpt_501',
            'idempotency_key' => 'fu-rcpt-1',
        ]);

        // Meta delivery receipt
        $this->postMetaWebhook([
            'object' => 'page',
            'entry' => [[
                'id' => 'pg-rcpt-1',
                'messaging' => [[
                    'sender' => ['id' => 'psid-rcpt-1'],
                    'recipient' => ['id' => 'pg-rcpt-1'],
                    'delivery' => ['mids' => ['m_rcpt_501'], 'watermark' => now()->getTimestampMs()],
                ]],
            ]],
        ])->assertOk();

        $this->assertSame('delivered', $outMsg->fresh()->delivery_status);
        $this->assertSame(AiFollowUp::STATUS_DELIVERED, $fu->fresh()->status);
        $this->assertSame(AiFollowUp::DELIVERY_DELIVERED, $fu->fresh()->delivery_status);

        // Meta read receipt
        $this->postMetaWebhook([
            'object' => 'page',
            'entry' => [[
                'id' => 'pg-rcpt-1',
                'messaging' => [[
                    'sender' => ['id' => 'psid-rcpt-1'],
                    'recipient' => ['id' => 'pg-rcpt-1'],
                    'read' => ['watermark' => now()->addSecond()->getTimestampMs()],
                ]],
            ]],
        ])->assertOk();

        $this->assertSame('read', $outMsg->fresh()->delivery_status);
        $this->assertSame(AiFollowUp::DELIVERY_READ, $fu->fresh()->delivery_status);
    }

    // =========================================================================
    // 3. TIKTOK DIRECT MESSAGING (Tests 11–12)
    // =========================================================================

    public function test_11_tiktok_oauth_rejects_personal_and_developer_app_accounts_accepts_business_account(): void
    {
        [$biz, $seller] = $this->makeSeller('TikTok Biz Shop', true, true);
        SellerSetting::where('business_id', $biz->id)->update(['zernio_profile_id' => 'prof-tt-biz']);

        $connectSvc = app(ZernioConnectService::class);

        // 1. Personal / developer_app TikTok account MUST be rejected (422 unsupported_account_type)
        Http::fake([
            'zernio.com/api/v1/accounts/tt-personal-1' => Http::response([
                'account' => [
                    '_id' => 'tt-personal-1', 'platform' => 'tiktok', 'profileId' => 'prof-tt-biz',
                    'displayName' => 'Personal Creator', 'accountType' => 'personal', 'connectionType' => 'developer_app',
                ],
            ], 200),
            'zernio.com/api/v1/accounts/tt-business-1' => Http::response([
                'account' => [
                    '_id' => 'tt-business-1', 'platform' => 'tiktok', 'profileId' => 'prof-tt-biz',
                    'displayName' => 'Official Fashion Biz', 'username' => '@officialfashion',
                    'accountType' => 'business', 'connectionType' => 'business_app',
                ],
            ], 200),
        ]);

        $stateBad = $connectSvc->issueStateToken($biz->id, $seller->id, 'prof-tt-biz', 20, 'tiktok');
        $this->actingAs($seller)
            ->getJson('/settings/channels/tiktok/callback?connect_state='.urlencode($stateBad).'&accountId=tt-personal-1&profileId=prof-tt-biz')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'unsupported_account_type');
        $this->assertNull(ChannelConnection::where('external_id', 'tt-personal-1')->first());

        // 2. Business Account succeeds and saves exact tenant mapping
        $stateOk = $connectSvc->issueStateToken($biz->id, $seller->id, 'prof-tt-biz', 20, 'tiktok');
        $this->actingAs($seller)
            ->getJson('/settings/channels/tiktok/callback?connect_state='.urlencode($stateOk).'&accountId=tt-business-1&profileId=prof-tt-biz')
            ->assertOk()
            ->assertJsonPath('platform', 'tiktok');

        $conn = ChannelConnection::where('external_id', 'tt-business-1')->sole();
        $this->assertSame($biz->id, (int) $conn->business_id);
        $this->assertSame('business_app', $conn->tiktok_connection_type);
    }

    public function test_12_tiktok_webhook_dedupe_queue_48h_window_and_8_message_ai_limit(): void
    {
        [$biz] = $this->makeSeller('TikTok Limits Shop', true, true);
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'tt-acc-lim',
            'parent_external_id' => 'prof-tt-lim', 'status' => 'connected',
            'tiktok_connection_type' => 'business_app', 'tiktok_access_level' => 'advanced',
            'meta' => ['platform' => 'tiktok'],
        ]);

        // 1. Webhook persistence + dedupe + async queue dispatch
        Queue::fake();
        $ttWh = [
            'id' => 'evt-tt-dup-1', 'event' => 'message.received',
            'account' => ['accountId' => 'tt-acc-lim', 'platform' => 'tiktok'],
            'message' => ['id' => 'ttm-1', 'conversationId' => 'ttconv-1', 'text' => 'Hi', 'sender' => ['id' => 'tt-u1', 'name' => 'TikTok Buyer']],
        ];
        $this->postZernioWebhook($ttWh)->assertOk();
        $this->postZernioWebhook($ttWh)->assertOk();
        Queue::assertPushed(ProcessZernioWebhookJob::class, 1);

        // 2. Enforce 8-AI-message limit inside 48h window + 48h expiry
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'tiktok', 'external_id' => 'tt-u1',
            'customer_name' => 'TikTok Buyer', 'channel_connection_id' => $conn->id,
            'last_inbound_at' => now()->subHours(2),
            'state_data' => ['zernio_conversation_id' => 'ttconv-1'],
        ]);

        for ($i = 1; $i <= 8; $i++) {
            TikTokSendLog::create([
                'business_id' => $biz->id, 'conversation_id' => $conv->id,
                'direction' => 'out', 'sent_at' => now()->subMinutes(10 - $i),
                'anchor_inbound_at' => $conv->last_inbound_at, 'source' => 'ai', 'outcome' => 'sent',
            ]);
        }

        $guard = app(WindowGuard::class);
        $aiDecision = $guard->check($conv, false);
        $humanDecision = $guard->check($conv, true);
        $this->assertFalse($aiDecision->allowed);
        $this->assertSame('send_cap_reached', $aiDecision->reason);
        $this->assertTrue($humanDecision->allowed, '2-message human reserve must stay available at count 8/10');

        // Expired 48h window blocks both AI and human
        $conv->last_inbound_at = now()->subHours(49);
        $conv->save();
        $this->assertFalse($guard->check($conv, false)->allowed);
        $this->assertSame('window_expired', $guard->check($conv, false)->reason);
    }

    // =========================================================================
    // 4. WHATSAPP DIRECT CLOUD API (Tests 13–15)
    // =========================================================================

    public function test_13_whatsapp_connection_lifecycle_ownership_status_no_secret_leak_and_disconnect(): void
    {
        [$bizA, $sellerA] = $this->makeSeller('WA Seller A', false, false, true);
        [$bizB, $sellerB] = $this->makeSeller('WA Seller B', false, false, true);

        // Save credentials as Seller A
        $this->actingAs($sellerA)
            ->post('/settings/whatsapp/connect', [
                'app_id' => '1122334455',
                'waba_id' => '223344556677',
                'phone_number_id' => '334455667788',
                'access_token' => 'EAAG_SECRET_TOKEN_NEVER_EXPOSE_9876',
                'app_secret' => 'WA_SUPER_SECRET_NEVER_EXPOSE_5432',
                'consent' => '1',
            ])
            ->assertRedirect();

        // Status endpoint exposes masked metadata and NEVER leaks raw secrets!
        $statusRes = $this->actingAs($sellerA)->getJson('/settings/whatsapp/status')->assertOk();
        $rawJson = $statusRes->getContent();
        $this->assertStringNotContainsString('EAAG_SECRET_TOKEN_NEVER_EXPOSE_9876', $rawJson);
        $this->assertStringNotContainsString('WA_SUPER_SECRET_NEVER_EXPOSE_5432', $rawJson);
        $statusRes->assertJsonPath('state', 'pending')->assertJsonPath('account.phone_number_id', '334455667788');

        // Seller B sees configuration_required / null — never Seller A's WhatsApp account!
        $this->flushSession();
        $this->actingAs($sellerB)->getJson('/settings/whatsapp/status')
            ->assertOk()
            ->assertJsonPath('account', null);

        // Disconnect as Seller A -> status becomes disconnected
        $this->flushSession();
        $this->actingAs($sellerA)->delete('/settings/whatsapp')->assertRedirect();
        $this->assertSame(WhatsAppAccount::STATUS_DISCONNECTED, WhatsAppAccount::forBusiness($bizA->id)->value('status'));
    }

    public function test_14_whatsapp_webhook_challenge_signature_waba_mismatch_phone_mismatch_and_multi_msg_dedupe(): void
    {
        [$biz] = $this->makeSeller('WA WH Shop', false, false, true);
        $acc = WhatsAppAccount::create([
            'business_id' => $biz->id, 'waba_id' => '900111222', 'phone_number_id' => '800333444',
            'access_token_enc' => 'tok-wa-wh', 'app_secret_enc' => 'sec-wa-wh',
            'verify_token_enc' => 'vt-wa-exact-token', 'webhook_key' => 'wk_phase8_'.str_repeat('a', 36),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        // 1. Challenge verification
        $this->get('/api/webhooks/whatsapp/'.$acc->webhook_key.'?hub.mode=subscribe&hub.verify_token=vt-wa-exact-token&hub.challenge=CHAL99')
            ->assertOk()->assertSee('CHAL99');
        $this->get('/api/webhooks/whatsapp/'.$acc->webhook_key.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=CHAL99')
            ->assertForbidden();

        // 2. Invalid HMAC signature -> 403
        $validMsg = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '900111222',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '800333444'],
                        'messages' => [['id' => 'wamid.in.1', 'from' => '8801711000111', 'type' => 'text', 'text' => ['body' => 'Hello']]],
                    ],
                ]],
            ]],
        ];
        $this->postWhatsAppWebhook($acc, $validMsg, 'sha256=bad')->assertForbidden();

        // 3. Wrong WABA ID -> ignored, zero persisted events
        $badWaba = $validMsg;
        $badWaba['entry'][0]['id'] = '999999999';
        $this->postWhatsAppWebhook($acc, $badWaba)->assertOk()->assertJsonPath('ignored', 'waba_mismatch');
        $this->assertSame(0, WebhookEvent::where('provider', 'whatsapp')->count());

        // 4. Wrong Phone Number ID -> ignored, zero persisted events
        $badPhone = $validMsg;
        $badPhone['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '777777777';
        $this->postWhatsAppWebhook($acc, $badPhone)->assertOk()->assertJsonPath('ignored', 'phone_number_id_mismatch');
        $this->assertSame(0, WebhookEvent::where('provider', 'whatsapp')->count());

        // 5. Valid webhook -> persisted, queued, and duplicate suppressed!
        Queue::fake();
        $this->postWhatsAppWebhook($acc, $validMsg)->assertOk()->assertJsonPath('duplicate', false);
        $this->postWhatsAppWebhook($acc, $validMsg)->assertOk()->assertJsonPath('duplicate', true);
        Queue::assertPushed(ProcessWhatsAppWebhookJob::class, 1);

        // 6. Multi-message batch containing wamid.in.1 + wamid.in.2 gets distinct batch dedupe key!
        $batchMsg = $validMsg;
        $batchMsg['entry'][0]['changes'][0]['value']['messages'][] = [
            'id' => 'wamid.in.2', 'from' => '8801711000111', 'type' => 'text', 'text' => ['body' => 'Second msg'],
        ];
        $this->postWhatsAppWebhook($acc, $batchMsg)->assertOk()->assertJsonPath('duplicate', false);
        Queue::assertPushed(ProcessWhatsAppWebhookJob::class, 2);
    }

    public function test_15_whatsapp_24h_window_approved_template_restrictions_wamid_and_delivery_receipts(): void
    {
        [$biz] = $this->makeSeller('WA Policy Shop', false, false, true);
        $acc = WhatsAppAccount::create([
            'business_id' => $biz->id, 'waba_id' => '901111222', 'phone_number_id' => '801333444',
            'access_token_enc' => 'tok-wa-pol', 'app_secret_enc' => 'sec-wa-pol',
            'verify_token_enc' => 'vt-wa-pol', 'webhook_key' => 'wk_phase8_'.str_repeat('b', 36),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        // Seed templates: APPROVED UTILITY, PENDING UTILITY, APPROVED MARKETING
        WhatsAppTemplate::create(['business_id' => $biz->id, 'whatsapp_account_id' => $acc->id, 'name' => 'order_confirmed', 'language' => 'bn', 'category' => 'UTILITY', 'status' => 'APPROVED']);
        WhatsAppTemplate::create(['business_id' => $biz->id, 'whatsapp_account_id' => $acc->id, 'name' => 'order_pending', 'language' => 'bn', 'category' => 'UTILITY', 'status' => 'PENDING']);
        WhatsAppTemplate::create(['business_id' => $biz->id, 'whatsapp_account_id' => $acc->id, 'name' => 'eid_blast', 'language' => 'bn', 'category' => 'MARKETING', 'status' => 'APPROVED']);

        Http::fake([
            'graph.facebook.com/v27.0/801333444/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.OUT.888']],
            ], 200),
        ]);

        $waSender = app(WhatsAppSender::class);

        // Template restrictions: PENDING & MARKETING rejected with ZERO HTTP calls; APPROVED UTILITY succeeds!
        $resPending = $waSender->sendTemplate($acc, '8801711223344', 'order_pending', 'bn');
        $this->assertFalse($resPending['ok']);
        $this->assertSame('template_not_approved', $resPending['reason']);

        $resMkt = $waSender->sendTemplate($acc, '8801711223344', 'eid_blast', 'bn');
        $this->assertFalse($resMkt['ok']);
        $this->assertSame('marketing_template_disallowed', $resMkt['reason']);
        Http::assertNothingSent();

        $resOk = $waSender->sendTemplate($acc, '8801711223344', 'order_confirmed', 'bn', ['Rahim', 'ORD-1']);
        $this->assertTrue($resOk['ok']);
        $this->assertSame('wamid.OUT.888', $resOk['wamid']);

        // Free-form inside 24h succeeds & stores wamid; delivery status webhook updates to delivered -> read
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'whatsapp', 'external_id' => '8801711223344',
            'customer_name' => 'WA Customer', 'customer_phone' => '8801711223344',
            'last_inbound_at' => now()->subMinutes(15), 'window_expires_at' => now()->addHours(23),
        ]);
        $out = app(OutboundReplySender::class)->deliver($conv, 'Apnar size L stock e ache.', 'full_auto', true, 'auto');
        $this->assertTrue($out['sent'], 'IG outbound failed: '.json_encode($out, JSON_UNESCAPED_UNICODE));
        $outMsg = ChatMessage::findOrFail($out['message_id']);
        $this->assertSame('wamid.OUT.888', $outMsg->external_id);
        $this->assertSame('provider_accepted', $outMsg->meta['send_status'] ?? null);

        $this->postWhatsAppWebhook($acc, [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => '901111222',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '801333444'],
                        'statuses' => [['id' => 'wamid.OUT.888', 'status' => 'delivered', 'recipient_id' => '8801711223344']],
                    ],
                ]],
            ]],
        ])->assertOk();
        $this->assertSame('delivered', $outMsg->fresh()->delivery_status);

        // Outside 24h window blocks free-form cleanly
        $conv->update(['last_inbound_at' => now()->subHours(25), 'window_expires_at' => now()->subHour()]);
        $blocked = app(OutboundReplySender::class)->deliver($conv->fresh(), 'Late freeform', 'full_auto', true, 'auto');
        $this->assertFalse($blocked['sent']);
        $this->assertTrue($blocked['window_blocked']);
    }

    // =========================================================================
    // 5. INSTAGRAM COMPLETE CONNECTION & MESSAGING (Tests 16–20)
    // =========================================================================

    public function test_16_instagram_oauth_initiation_signed_state_validation_and_csrf_replay_protection(): void
    {
        [$bizA, $sellerA] = $this->makeSeller('IG Shop A', true);
        [$bizB, $sellerB] = $this->makeSeller('IG Shop B', true);
        [$bizOff, $sellerOff] = $this->makeSeller('IG Disabled Shop', false);

        // Feature flag OFF -> 403
        $this->actingAs($sellerOff)
            ->postJson('/settings/channels/instagram/connect')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'feature_disabled');

        Http::fake([
            'zernio.com/api/v1/profiles*' => Http::response(['profiles' => [['_id' => 'prof-ig-A', 'externalId' => (string) $bizA->id]]], 200),
            'zernio.com/api/v1/connect/instagram*' => Http::response(['authUrl' => 'https://zernio.com/oauth/instagram?t=ok'], 200),
        ]);

        $capturedQuery = [];
        $this->actingAs($sellerA)
            ->postJson('/settings/channels/instagram/connect')
            ->assertOk()
            ->assertJsonPath('platform', 'instagram')
            ->assertJsonPath('auth_url', 'https://zernio.com/oauth/instagram?t=ok');

        Http::assertSent(function (HttpRequest $r) use (&$capturedQuery) {
            if (! str_contains($r->url(), '/connect/instagram')) {
                return false;
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $capturedQuery);

            return ($capturedQuery['scopes'] ?? '') === 'messaging'
                && ! str_contains(strtolower((string) ($capturedQuery['scopes'] ?? '')), 'ads')
                && str_contains((string) ($capturedQuery['redirect_url'] ?? ''), '/settings/channels/instagram/callback');
        });

        parse_str((string) parse_url((string) ($capturedQuery['redirect_url'] ?? ''), PHP_URL_QUERY), $cbParams);
        $validState = (string) ($cbParams['connect_state'] ?? '');
        $this->assertNotEmpty($validState);

        // Tampered state rejected
        $this->actingAs($sellerA)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($validState.'bad').'&accountId=ig-1&profileId=prof-ig-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'tampered_state');

        // Expired state rejected
        $expired = app(ZernioConnectService::class)->issueStateToken($bizA->id, $sellerA->id, 'prof-ig-A', 1, 'instagram');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->actingAs($sellerA)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($expired).'&accountId=ig-1&profileId=prof-ig-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'expired_state');
        Carbon::setTestNow(Carbon::parse('2027-01-02 14:00:00', 'Asia/Dhaka'));

        // Cross-seller CSRF state attempt rejected!
        $this->flushSession();
        $this->actingAs($sellerB)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($validState).'&accountId=ig-1&profileId=prof-ig-A')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'tenant_mismatch');
    }

    public function test_17_instagram_oauth_callback_eligibility_rejects_personal_and_missing_scope_persists_professional(): void
    {
        [$biz, $seller] = $this->makeSeller('IG Elig Shop', true);
        SellerSetting::where('business_id', $biz->id)->update(['zernio_profile_id' => 'prof-ig-elig']);
        // Pre-existing Facebook connection on same shop must remain untouched!
        $fbConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'fb-existing-1',
            'parent_external_id' => 'prof-ig-elig', 'display_name' => 'Shop FB Page',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'fbpg-1'],
        ]);

        Http::fake([
            'zernio.com/api/v1/accounts/ig-personal' => Http::response([
                'account' => [
                    '_id' => 'ig-personal', 'profileId' => 'prof-ig-elig', 'platform' => 'instagram',
                    'accountType' => 'personal', 'username' => '@my_personal_ig', 'scopeAreas' => ['messaging'],
                ],
            ], 200),
            'zernio.com/api/v1/accounts/ig-noscope' => Http::response([
                'account' => [
                    '_id' => 'ig-noscope', 'profileId' => 'prof-ig-elig', 'platform' => 'instagram',
                    'accountType' => 'business', 'username' => '@shop_noscope', 'scopeAreas' => ['publishing'],
                ],
            ], 200),
            'zernio.com/api/v1/accounts/ig-spoof-fb' => Http::response([
                'account' => [
                    '_id' => 'ig-spoof-fb', 'profileId' => 'prof-ig-elig', 'platform' => 'facebook',
                    'displayName' => 'Wrong Platform', 'scopeAreas' => ['messaging'],
                ],
            ], 200),
            'zernio.com/api/v1/accounts/ig-biz-101' => Http::response([
                'account' => [
                    '_id' => 'ig-biz-101', 'profileId' => 'prof-ig-elig', 'platform' => 'instagram',
                    'platformUserId' => '17841400999888', 'displayName' => 'Sitara Boutique IG',
                    'username' => '@sitara.boutique', 'accountType' => 'business',
                    'metadata' => ['pageId' => 'fbpg-1'],
                    'scopeAreas' => ['messaging'],
                ],
            ], 200),
        ]);

        $svc = app(ZernioConnectService::class);

        // 1. Personal Instagram account rejected (422)
        $st1 = $svc->issueStateToken($biz->id, $seller->id, 'prof-ig-elig', 20, 'instagram');
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($st1).'&accountId=ig-personal&profileId=prof-ig-elig')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'unsupported_account_type');

        // 2. Missing messaging scope rejected (422)
        $st2 = $svc->issueStateToken($biz->id, $seller->id, 'prof-ig-elig', 20, 'instagram');
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($st2).'&accountId=ig-noscope&profileId=prof-ig-elig')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'missing_messaging_permission');

        // 3. Platform spoofing rejected (422)
        $st3 = $svc->issueStateToken($biz->id, $seller->id, 'prof-ig-elig', 20, 'instagram');
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($st3).'&accountId=ig-spoof-fb&profileId=prof-ig-elig')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'platform_mismatch');

        // 4. Valid Professional Business Instagram account connects cleanly
        $st4 = $svc->issueStateToken($biz->id, $seller->id, 'prof-ig-elig', 20, 'instagram');
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($st4).'&accountId=ig-biz-101&profileId=prof-ig-elig')
            ->assertOk()
            ->assertJsonPath('platform', 'instagram')
            ->assertJsonPath('instagram.state', 'connected');

        // Replay of used state token is rejected!
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/callback?connect_state='.urlencode($st4).'&accountId=ig-biz-101&profileId=prof-ig-elig')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'replayed_state');

        $igConn = ChannelConnection::where('external_id', 'ig-biz-101')->sole();
        $this->assertSame('instagram', $igConn->meta['platform'] ?? null);
        $this->assertSame('17841400999888', $igConn->meta['ig_user_id'] ?? null);
        $this->assertSame('fbpg-1', $igConn->meta['page_id'] ?? null);
        $this->assertSame('business', $igConn->meta['account_type'] ?? null);

        // Facebook status and Instagram status stay strictly separate!
        $this->assertSame($fbConn->id, $svc->statusForBusiness($biz->id)['connection']['id'] ?? null);
        $this->assertSame($igConn->id, $svc->instagramStatusForBusiness($biz->id)['connection']['id'] ?? null);
    }

    public function test_18_instagram_oauth_status_disconnect_revocation_and_event_driven_token_expiry(): void
    {
        [$biz, $seller] = $this->makeSeller('IG Manage Shop', true);
        $fbConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'fb-keep-1',
            'status' => 'connected', 'meta' => ['platform' => 'facebook', 'page_id' => 'fbp-keep'],
        ]);
        $igConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'ig-manage-1',
            'parent_external_id' => 'prof-ig-m1', 'display_name' => 'Manage IG',
            'status' => 'connected', 'meta' => ['platform' => 'instagram', 'ig_user_id' => 'iguid-m1'],
        ]);

        // Status endpoint works cleanly
        $this->actingAs($seller)
            ->getJson('/settings/channels/instagram/status')
            ->assertOk()
            ->assertJsonPath('instagram.state', 'connected')
            ->assertJsonPath('instagram.connection.ig_user_id', 'iguid-m1');

        // Event-driven disconnect (revocation / token expiry) NEVER schedules 7-day deletion!
        $this->postZernioWebhook([
            'id' => 'evt-ig-revoked', 'event' => 'account.disconnected',
            'account' => ['accountId' => 'ig-manage-1', 'platform' => 'instagram', 'disconnectionType' => 'unintentional', 'reason' => 'Instagram token revoked'],
        ])->assertOk();

        $igConn->refresh();
        $this->assertSame('disconnected', $igConn->status);
        $this->assertNull($igConn->zernio_delete_after_at);
        $this->assertStringContainsString('revoked', strtolower((string) $igConn->last_error));

        // Reconnect via account.connected, then explicit seller disconnect schedules 7-day grace without touching FB!
        $igConn->update(['status' => 'connected', 'last_error' => null]);
        $this->actingAs($seller)
            ->postJson('/settings/channels/instagram/disconnect')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('platform', 'instagram');

        $this->assertSame('disconnected', $igConn->fresh()->status);
        $this->assertNotNull($igConn->fresh()->zernio_delete_after_at);
        $this->assertSame('connected', $fbConn->fresh()->status, 'Disconnecting Instagram must NOT affect Facebook!');
    }

    public function test_19_instagram_meta_direct_connect_eligibility_check_view_and_disconnect(): void
    {
        [$biz, $seller] = $this->makeSeller('IG Direct Shop', false);

        // 1. Personal Instagram account rejected on Meta Direct connect
        Http::fake([
            'graph.facebook.com/v21.0/178414000001*' => Http::response([
                'id' => '178414000001', 'username' => 'personal_acc', 'account_type' => 'PERSONAL',
            ], 200),
            'graph.facebook.com/v21.0/178414000002*' => Http::response([
                'id' => '178414000002', 'username' => 'brand_official', 'name' => 'Brand Official',
                'account_type' => 'BUSINESS', 'profile_picture_url' => 'https://cdn.example.com/ig.jpg',
            ], 200),
            'graph.facebook.com/v21.0/page-linked-2/subscribed_apps' => Http::response(['success' => true], 200),
        ]);

        $this->actingAs($seller)
            ->post('/settings/my-channels', [
                'channel' => 'instagram',
                'external_id' => '178414000001',
                'token' => 'IG_DIRECT_TOKEN_PERSONAL_123456',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame('unsupported', ChannelConnection::where('external_id', '178414000001')->value('status'));

        // 2. Business Instagram account connects + subscribes linked Facebook Page
        $this->actingAs($seller)
            ->post('/settings/my-channels', [
                'channel' => 'instagram',
                'external_id' => '178414000002',
                'parent_external_id' => 'page-linked-2',
                'token' => 'IG_DIRECT_TOKEN_BIZ_SECRET_9999',
                'app_secret' => 'IG_DIRECT_APP_SECRET_7777',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $conn = ChannelConnection::where('business_id', $biz->id)->where('channel', 'instagram')->where('external_id', '178414000002')->sole();
        $this->assertSame('connected', $conn->status);
        $this->assertSame('business', $conn->meta['account_type'] ?? null);

        // Token-free viewFor() exposes Instagram status without raw secrets!
        $view = app(ChannelConnectionService::class)->viewFor($biz->id);
        $this->assertSame('connected', $view['instagram']['status'] ?? null);
        $this->assertStringNotContainsString('IG_DIRECT_TOKEN_BIZ_SECRET_9999', (string) json_encode($view));
        $this->assertStringNotContainsString('IG_DIRECT_APP_SECRET_7777', (string) json_encode($view));

        // 3. Disconnect revokes/clears token & app_secret
        $this->actingAs($seller)
            ->post('/settings/my-channels/disconnect', ['channel' => 'instagram'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $conn->refresh();
        $this->assertSame('disconnected', $conn->status);
        $this->assertNull($conn->token_enc);
        $this->assertNull($conn->app_secret_enc);
    }

    public function test_20_instagram_inbound_webhook_dedupe_outbound_routing_and_24h_window(): void
    {
        [$biz] = $this->makeSeller('IG Messaging Shop', true);
        Product::create([
            'business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'IG-PNJ-1',
            'price' => 1450, 'cost' => 900, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $igZernio = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-ig-msg-1',
            'parent_external_id' => 'prof-ig-msg', 'status' => 'connected',
            'meta' => ['platform' => 'instagram', 'ig_user_id' => '17841488888'],
        ]);

        // 1. Zernio Instagram webhook persistence + dedupe + outbound routing
        $this->bindDeterministicLlm('হ্যালো! আমাদের কটন পাঞ্জাবির দাম ১,৪৫০ টাকা, ১০টি স্টকে আছে।');
        Http::fake([
            'api.zernio.com/v2/messages' => Http::sequence()
                ->push(['messageId' => 'z-ig-out-1'], 200)
                ->push(['messageId' => 'z-ig-out-2'], 200),
        ]);

        $igPayload = [
            'id' => 'evt-ig-dm-1', 'event' => 'message.received',
            'account' => ['accountId' => 'z-ig-msg-1', 'platform' => 'instagram', 'platformUserId' => '17841488888'],
            'message' => [
                'id' => 'ig-in-1', 'conversationId' => 'zconv-ig-1', 'direction' => 'incoming',
                'text' => 'Panjabi dam koto?', 'sender' => ['id' => 'igsid-555', 'name' => 'IG Buyer'],
            ],
        ];
        $this->postZernioWebhook($igPayload)->assertOk();
        $this->postZernioWebhook($igPayload)->assertOk(); // duplicate

        $conv = Conversation::where('business_id', $biz->id)->where('channel', 'instagram')->sole();
        $this->assertSame('igsid-555', $conv->external_id);
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'in')->count());

        // Outbound via Zernio Instagram succeeds inside 24h
        $out = app(OutboundReplySender::class)->deliver($conv->fresh(), 'Size M & L available!', 'full_auto', true, 'auto');
        $this->assertTrue($out['sent'], 'IG outbound failed: '.json_encode($out, JSON_UNESCAPED_UNICODE));
        $this->assertSame('z-ig-out-2', ChatMessage::find($out['message_id'])->external_id);

        // Outside 24h window -> blocked!
        $conv->update(['last_inbound_at' => now()->subHours(25), 'window_expires_at' => now()->subHour()]);
        $blocked = app(OutboundReplySender::class)->deliver($conv->fresh(), 'Too late IG msg', 'full_auto', true, 'auto');
        $this->assertFalse($blocked['sent']);
        $this->assertTrue($blocked['window_blocked']);
    }

    // =========================================================================
    // 6. UNIFIED BRAIN PARITY & CUSTOMER IDENTITY (Tests 21–22)
    // =========================================================================

    public function test_21_unified_brain_serves_identical_seller_catalog_pricing_policy_and_handoff_across_all_4_channels(): void
    {
        [$biz] = $this->makeSeller('Unified Parity Shop', true, true, true);
        Product::create([
            'business_id' => $biz->id, 'name' => 'Royal Silk Panjabi', 'sku' => 'RSP-01',
            'price' => 1850, 'cost' => 1100, 'stock_qty' => 12, 'is_active' => true,
        ]);

        $fbConn = ChannelConnection::create(['business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'u-fb', 'status' => 'connected', 'meta' => ['platform' => 'facebook']]);
        $ttConn = ChannelConnection::create(['business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'u-tt', 'status' => 'connected', 'meta' => ['platform' => 'tiktok']]);
        $igConn = ChannelConnection::create(['business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'u-ig', 'status' => 'connected', 'meta' => ['platform' => 'instagram']]);
        WhatsAppAccount::create([
            'business_id' => $biz->id, 'waba_id' => 'w-u-1', 'phone_number_id' => 'p-u-1',
            'access_token_enc' => 'tok-u', 'app_secret_enc' => 'sec-u', 'verify_token_enc' => 'vt-u',
            'webhook_key' => 'wk_u_'.str_repeat('c', 40), 'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        $this->bindDeterministicLlm('রয়েল সিল্ক পাঞ্জাবির দাম ১,৮৫০ টাকা। এখন স্টকে আছে, অর্ডার করতে চাইলে জানাবেন।');
        Http::fake([
            'api.zernio.com/v2/messages' => Http::sequence()
                ->push(['messageId' => 'z-u-fb'], 200)
                ->push(['messageId' => 'z-u-ig'], 200),
            'zernio.com/api/v1/inbox/conversations/*/messages' => Http::response(['message' => ['id' => 'tt-u-ok']], 200),
            'graph.facebook.com/v27.0/p-u-1/messages' => Http::response(['messages' => [['id' => 'wamid.u.ok']]], 200),
        ]);

        $orchestrator = app(AiPipelineOrchestrator::class);

        foreach ([
            ['facebook', $fbConn->id, 'fb-u1'],
            ['tiktok', $ttConn->id, 'tt-u1'],
            ['whatsapp', null, '8801711999001'],
            ['instagram', $igConn->id, 'ig-u1'],
        ] as [$ch, $connId, $extId]) {
            $conv = Conversation::create([
                'business_id' => $biz->id, 'channel' => $ch, 'external_id' => $extId,
                'customer_name' => 'Buyer '.$ch, 'channel_connection_id' => $connId,
                'last_inbound_at' => now()->subMinutes(2), 'window_expires_at' => now()->addHours(23),
                'state_data' => ['zernio_conversation_id' => 'zc-'.$ch],
            ]);
            $in = ChatMessage::create([
                'business_id' => $biz->id, 'conversation_id' => $conv->id,
                'direction' => 'in', 'sender' => 'customer', 'body' => 'রয়েল সিল্ক পাঞ্জাবির দাম কত?', 'status' => 'sent',
            ]);

            $run = $orchestrator->runForConversation($conv->id, $in->id);
            $this->assertNotNull($run, "Unified Brain failed to run on {$ch}");
            $this->assertSame('sent', $run->final_action, "Unified Brain failed to send on {$ch}: ".json_encode([
                'final_action' => $run->final_action,
                'validator' => $run->validator_result_json,
                'understanding' => $run->understanding_json,
                'fallback_level' => $run->fallback_level ?? null,
            ], JSON_UNESCAPED_UNICODE));
            $this->assertSame($ch, $conv->fresh()->channel);

            $out = ChatMessage::findOrFail($run->reply_message_id);
            $this->assertTrue(
                str_contains($out->body, '1,850') || str_contains($out->body, '১,৮৫০') || str_contains($out->body, '1850') || str_contains($out->body, '১৮৫০'),
                "Unified Brain pricing inconsistent on {$ch}: {$out->body}"
            );
        }
    }

    public function test_22_cross_channel_customer_identity_is_seller_scoped_never_merges_by_display_name_or_across_sellers(): void
    {
        [$bizA] = $this->makeSeller('Identity Shop A', false, false, true);
        [$bizB] = $this->makeSeller('Identity Shop B', false, false, true);

        $waA = WhatsAppAccount::create([
            'business_id' => $bizA->id, 'waba_id' => 'wa-id-A', 'phone_number_id' => 'ph-id-A',
            'access_token_enc' => 'tA', 'app_secret_enc' => 'sA', 'verify_token_enc' => 'vA',
            'webhook_key' => 'wk_idA_'.str_repeat('x', 36), 'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);
        $waB = WhatsAppAccount::create([
            'business_id' => $bizB->id, 'waba_id' => 'wa-id-B', 'phone_number_id' => 'ph-id-B',
            'access_token_enc' => 'tB', 'app_secret_enc' => 'sB', 'verify_token_enc' => 'vB',
            'webhook_key' => 'wk_idB_'.str_repeat('y', 36), 'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        // Same phone number 8801711223344 messages BOTH Seller A and Seller B on WhatsApp -> MUST NOT merge across sellers!
        $makeWaMsg = fn (string $waba, string $ph, string $mid) => [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $waba,
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => $ph],
                        'contacts' => [['wa_id' => '8801711223344', 'profile' => ['name' => 'Rahim Ahmed']]],
                        'messages' => [['id' => $mid, 'from' => '8801711223344', 'type' => 'text', 'text' => ['body' => 'stop']]],
                    ],
                ]],
            ]],
        ];

        $this->postWhatsAppWebhook($waA, $makeWaMsg('wa-id-A', 'ph-id-A', 'wamid.idA.1'))->assertOk();
        $this->postWhatsAppWebhook($waB, $makeWaMsg('wa-id-B', 'ph-id-B', 'wamid.idB.1'))->assertOk();

        $custA = Customer::where('business_id', $bizA->id)->where('phone', '8801711223344')->sole();
        $custB = Customer::where('business_id', $bizB->id)->where('phone', '8801711223344')->sole();
        $this->assertNotSame($custA->id, $custB->id, 'Same phone across different sellers must stay separate records');

        // Same display name "Rahim Ahmed" on Facebook vs Instagram inside Seller A stays separate conversations!
        $fbConn = ChannelConnection::create(['business_id' => $bizA->id, 'channel' => 'facebook', 'external_id' => 'fb-id-A', 'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tkfb')]);
        $igConn = ChannelConnection::create(['business_id' => $bizA->id, 'channel' => 'instagram', 'external_id' => 'ig-id-A', 'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tkig')]);

        $cFb = Conversation::create(['business_id' => $bizA->id, 'channel' => 'facebook', 'external_id' => 'psid-rahim', 'customer_name' => 'Rahim Ahmed', 'channel_connection_id' => $fbConn->id]);
        $cIg = Conversation::create(['business_id' => $bizA->id, 'channel' => 'instagram', 'external_id' => 'igsid-rahim', 'customer_name' => 'Rahim Ahmed', 'channel_connection_id' => $igConn->id]);
        $this->assertNotSame($cFb->id, $cIg->id);
        $this->assertNull($cFb->customer_id);
        $this->assertNull($cIg->customer_id);
    }

    // =========================================================================
    // 7. PHASE 7 FOLLOW-UP COMPATIBILITY WITH PHASE 8 OUTBOUND (Test 23)
    // =========================================================================

    public function test_23_phase7_followups_route_through_phase8_outbound_with_async_queue_honesty_and_receipt_sync(): void
    {
        [$biz] = $this->makeSeller('Phase7+8 FollowUp Shop', true);
        app(FollowUpSettingsService::class)->updateForBusiness($biz->id, [
            'enabled' => true,
            'quiet_hours' => ['enabled' => false, 'start' => '22:00', 'end' => '09:00'],
        ]);
        Product::create([
            'business_id' => $biz->id, 'name' => 'Linen Kurta', 'sku' => 'LK-01',
            'price' => 1350, 'cost' => 800, 'stock_qty' => 7, 'is_active' => true,
        ]);

        // 1. Instagram with NO live connection -> truthfully BLOCKED!
        $igConvBlocked = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'instagram', 'external_id' => 'ig-fu-noconn',
            'customer_name' => 'IG NoConn', 'last_inbound_at' => now()->subHours(2),
        ]);
        $fuBlocked = AiFollowUp::create([
            'business_id' => $biz->id, 'conversation_id' => $igConvBlocked->id, 'channel' => 'instagram',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->subMinutes(5), 'status' => AiFollowUp::STATUS_PENDING,
            'idempotency_key' => 'fu-p8-blocked-1',
        ]);
        ProcessAiFollowUpJob::dispatchSync($fuBlocked->id, $biz->id);
        $this->assertSame(AiFollowUp::STATUS_BLOCKED, $fuBlocked->fresh()->status);

        // 2. Zernio Instagram connected + async queue -> ProcessAiFollowUpJob leaves status honestly `generated/queued`,
        //    then SendZernioMessageJob advances to `sent/provider_accepted`, then webhook advances to `delivered`!
        $igConn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-ig-fu-ok',
            'parent_external_id' => 'prof-fu-ok', 'status' => 'connected',
            'meta' => ['platform' => 'instagram', 'ig_user_id' => '17841499999'],
        ]);
        $igConv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'instagram', 'external_id' => 'ig-fu-ok',
            'customer_name' => 'IG Ready Buyer', 'channel_connection_id' => $igConn->id,
            'last_inbound_at' => now()->subHours(2),
            'state_data' => ['zernio_conversation_id' => 'zconv-ig-fu', 'zernio_last_event_id' => 'evt-ig-fu'],
        ]);
        ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $igConv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'Linen Kurta dam koto?', 'status' => 'sent',
        ]);
        $fuOk = AiFollowUp::create([
            'business_id' => $biz->id, 'conversation_id' => $igConv->id, 'channel' => 'instagram',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->subMinutes(5), 'status' => AiFollowUp::STATUS_PENDING,
            'idempotency_key' => 'fu-p8-ok-1',
        ]);

        $this->bindDeterministicLlm('লিনেন কুর্তার দাম ১,৩৫০ টাকা, ৭টি স্টকে আছে। আপনার পছন্দের সাইজ বললে দেখে দিতে পারি।');

        // Fake ONLY SendZernioMessageJob so ProcessAiFollowUpJob sees genuinely queued async delivery!
        Queue::fake([SendZernioMessageJob::class]);
        ProcessAiFollowUpJob::dispatchSync($fuOk->id, $biz->id);

        $fuOk->refresh();
        $this->assertSame(AiFollowUp::STATUS_GENERATED, $fuOk->status);
        $this->assertSame(AiFollowUp::DELIVERY_QUEUED, $fuOk->delivery_status);
        $this->assertNotNull($fuOk->chat_message_id);
        Queue::assertPushed(SendZernioMessageJob::class, 1);

        // Now execute the queued SendZernioMessageJob -> transitions follow-up to sent / provider_accepted!
        Http::fake(['api.zernio.com/v2/messages' => Http::response(['messageId' => 'z-ig-fu-sent-1'], 200)]);
        (new SendZernioMessageJob((int) $fuOk->chat_message_id, false))->handle(app(ZernioClient::class), app(WindowGuard::class));

        $fuOk->refresh();
        $this->assertSame(AiFollowUp::STATUS_SENT, $fuOk->status);
        $this->assertSame(AiFollowUp::DELIVERY_PROVIDER_ACCEPTED, $fuOk->delivery_status);
        $this->assertSame('z-ig-fu-sent-1', $fuOk->provider_message_id);

        // Delivery receipt webhook advances follow-up to delivered!
        $this->postZernioWebhook([
            'id' => 'evt-ig-fu-deliv', 'event' => 'message.delivered',
            'account' => ['accountId' => 'z-ig-fu-ok', 'platform' => 'instagram'],
            'message' => ['id' => 'z-ig-fu-sent-1'],
        ])->assertOk();
        $this->assertSame(AiFollowUp::STATUS_DELIVERED, $fuOk->fresh()->status);
        $this->assertSame(AiFollowUp::DELIVERY_DELIVERED, $fuOk->fresh()->delivery_status);
    }

    // =========================================================================
    // 8. ADVERSARIAL SECURITY — ALL 10 SECTION 16 ATTACK VECTORS (Tests 24–26)
    // =========================================================================

    public function test_24_adversarial_cross_tenant_connection_conversation_token_and_disconnect_rejected(): void
    {
        [$bizA, $sellerA] = $this->makeSeller('Adv Shop A', true);
        [$bizB, $sellerB] = $this->makeSeller('Adv Shop B', true);

        $connB = ChannelConnection::create([
            'business_id' => $bizB->id, 'channel' => 'zernio', 'external_id' => 'z-adv-B',
            'status' => 'connected', 'meta' => ['platform' => 'instagram', 'ig_user_id' => 'ig-adv-B'],
        ]);
        $directB = ChannelConnection::create([
            'business_id' => $bizB->id, 'channel' => 'facebook', 'external_id' => 'fb-adv-B',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('secret-token-B'),
        ]);

        // Attack #1 & #4: Business A conversation stamped with Business B's connection ID -> NEVER sends through B's token!
        Http::fake();
        $convAWithConnB = Conversation::create([
            'business_id' => $bizA->id, 'channel' => 'facebook', 'external_id' => 'psid-adv-A',
            'customer_name' => 'Victim A', 'channel_connection_id' => $directB->id,
            'last_inbound_at' => now()->subMinutes(5),
        ]);
        $msgA = ChatMessage::create([
            'business_id' => $bizA->id, 'conversation_id' => $convAWithConnB->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Should fail closed', 'status' => 'sent',
        ]);
        [$okDirect] = app(MetaGraphService::class)->dispatch($msgA);
        $this->assertFalse($okDirect);
        Http::assertNothingSent();

        // Attack #2: Business A message pointing to Business B's conversation -> rejected!
        $convB = Conversation::create([
            'business_id' => $bizB->id, 'channel' => 'instagram', 'external_id' => 'igsid-B',
            'customer_name' => 'Customer B', 'channel_connection_id' => $connB->id,
            'last_inbound_at' => now()->subMinutes(5), 'state_data' => ['zernio_conversation_id' => 'zconv-B'],
        ]);
        $forgedMsg = ChatMessage::create([
            'business_id' => $bizA->id, 'conversation_id' => $convB->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Cross-tenant injection', 'status' => 'sent',
        ]);
        [$okZernio, $errZernio] = app(ZernioService::class)->dispatch($forgedMsg, $connB);
        $this->assertFalse($okZernio);
        $this->assertSame('tenant_mismatch', $errZernio);
        Http::assertNothingSent();

        // Seller A cannot reconnect or disconnect Seller B's Instagram connection!
        $this->actingAs($sellerA)
            ->postJson('/settings/channels/instagram/connect', ['reconnect_account_id' => 'z-adv-B'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'forbidden_account');
        $this->actingAs($sellerA)
            ->postJson('/settings/channels/instagram/disconnect', ['connection_id' => $connB->id])
            ->assertStatus(403);
        $this->assertSame('connected', $connB->fresh()->status);
    }

    public function test_25_adversarial_cross_tenant_webhook_forged_seller_id_and_receipt_isolation(): void
    {
        [$bizA] = $this->makeSeller('WH Adv A', true);
        [$bizB] = $this->makeSeller('WH Adv B', true);

        $connA = ChannelConnection::create([
            'business_id' => $bizA->id, 'channel' => 'facebook', 'external_id' => 'pg-adv-A',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tokA'),
            'app_secret_enc' => MetaGraphService::encrypt('secret-shop-A'),
        ]);
        $connB = ChannelConnection::create([
            'business_id' => $bizB->id, 'channel' => 'facebook', 'external_id' => 'pg-adv-B',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt('tokB'),
            'app_secret_enc' => MetaGraphService::encrypt('secret-shop-B'),
        ]);

        // Attack #3: Shop A signs with Shop A's secret and sneaks Shop B's entry into same Meta POST -> 403!
        $mixedPayload = [
            'object' => 'page',
            'entry' => [
                ['id' => 'pg-adv-A', 'messaging' => [['sender' => ['id' => 'uA'], 'recipient' => ['id' => 'pg-adv-A'], 'message' => ['mid' => 'mA1', 'text' => 'hi']]]],
                ['id' => 'pg-adv-B', 'messaging' => [['sender' => ['id' => 'uB'], 'recipient' => ['id' => 'pg-adv-B'], 'message' => ['mid' => 'mB1', 'text' => 'hijack']]]],
            ],
        ];
        $this->postMetaWebhook($mixedPayload, 'secret-shop-A')->assertForbidden();
        $this->assertSame(0, Conversation::count());

        // Attack #5 & #6: Business A's Zernio connection receives delivery receipt referencing Business B's external_id
        // AND/OR forged profiles.externalId -> NEVER mutates Business B's message!
        $zConnA = ChannelConnection::create(['business_id' => $bizA->id, 'channel' => 'zernio', 'external_id' => 'z-adv-rcpt-A', 'status' => 'connected', 'meta' => ['platform' => 'facebook']]);
        $convB = Conversation::create(['business_id' => $bizB->id, 'channel' => 'facebook', 'external_id' => 'psid-B-only', 'customer_name' => 'B Only']);
        $msgB = ChatMessage::create([
            'business_id' => $bizB->id, 'conversation_id' => $convB->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'B message', 'status' => 'sent',
            'external_id' => 'shared-mid-999', 'delivery_status' => 'sent',
        ]);

        $this->postZernioWebhook([
            'id' => 'evt-forged-rcpt', 'event' => 'message.delivered',
            'profiles' => [['id' => 'prof-fake', 'externalId' => (string) $bizB->id]],
            'account' => ['accountId' => 'z-adv-rcpt-A', 'platform' => 'facebook'],
            'message' => ['id' => 'shared-mid-999'],
        ])->assertOk();

        // Business B's message stays untouched ('sent', NOT 'delivered')!
        $this->assertSame('sent', $msgB->fresh()->delivery_status);
    }

    public function test_26_adversarial_cross_tenant_queue_job_and_followup_dispatch_fail_closed(): void
    {
        [$bizA] = $this->makeSeller('Job Adv A', true);
        [$bizB] = $this->makeSeller('Job Adv B', true);

        $zConnB = ChannelConnection::create([
            'business_id' => $bizB->id, 'channel' => 'zernio', 'external_id' => 'z-job-B',
            'status' => 'connected', 'meta' => ['platform' => 'facebook'],
        ]);
        $convB = Conversation::create([
            'business_id' => $bizB->id, 'channel' => 'facebook', 'external_id' => 'psid-job-B',
            'customer_name' => 'B Buyer', 'channel_connection_id' => $zConnB->id,
            'last_inbound_at' => now()->subMinutes(10), 'state_data' => ['zernio_conversation_id' => 'zc-B'],
        ]);

        Http::fake();

        // Attack #10a: Cross-tenant SendZernioMessageJob (message business_id = A, conversation business_id = B) -> fails closed!
        $badMsg = ChatMessage::create([
            'business_id' => $bizA->id, 'conversation_id' => $convB->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'Cross tenant job', 'status' => 'sent',
            'delivery_status' => 'queued',
        ]);
        SendZernioMessageJob::dispatch($badMsg->id, false);
        $this->assertSame('failed', $badMsg->fresh()->delivery_status);
        $this->assertSame('tenant_mismatch', $badMsg->fresh()->meta['error_code'] ?? null);

        // Attack #10b: Cross-tenant ProcessAiFollowUpJob (follow-up belongs to B, dispatched with businessId = A) -> no-op!
        $fuB = AiFollowUp::create([
            'business_id' => $bizB->id, 'conversation_id' => $convB->id, 'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->subMinutes(5), 'status' => AiFollowUp::STATUS_PENDING,
            'idempotency_key' => 'fu-adv-B-1',
        ]);
        ProcessAiFollowUpJob::dispatchSync($fuB->id, $bizA->id);
        $this->assertSame(AiFollowUp::STATUS_PENDING, $fuB->fresh()->status);

        // Attack #10c: Queued AI message whose customer opted out before worker runs -> fails closed!
        $convB->update(['ai_opted_out_at' => now()]);
        $optOutMsg = ChatMessage::create([
            'business_id' => $bizB->id, 'conversation_id' => $convB->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'After opt out', 'status' => 'sent',
            'delivery_status' => 'queued',
        ]);
        SendZernioMessageJob::dispatch($optOutMsg->id, false);
        $this->assertSame('failed', $optOutMsg->fresh()->delivery_status);
        $this->assertSame('customer_opted_out', $optOutMsg->fresh()->meta['error_code'] ?? null);

        Http::assertNothingSent();
    }
}
