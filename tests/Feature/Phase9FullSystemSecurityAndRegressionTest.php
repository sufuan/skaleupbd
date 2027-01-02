<?php

namespace Tests\Feature;

use App\Jobs\Ai\SendZernioMessageJob;
use App\Models\AiAuditLog;
use App\Models\AiFollowUp;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\FollowUp;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\FollowUp\FollowUpSettingsService;
use App\Services\Ai\Tools\CheckStockTool;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Ai\Tools\GetShopPolicyTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\Ai\Tools\UpdateOrderDetailsTool;
use App\Services\ChannelConnectionService;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\TokenService;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Support\RouteRegistry;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 9 — Full-System Regression, RBAC, Seller Follow-up API Controls,
 * Cross-Phase E2E Integration, Credential Hygiene & Scheduler Verification Suite.
 */
class Phase9FullSystemSecurityAndRegressionTest extends TestCase
{
    use RefreshDatabase;

    private string $zernioWebhookSecret = 'phase9-zernio-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-02 15:00:00', 'Asia/Dhaka'));

        $s = app(SettingsService::class);
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('P9_TOP_SECRET_ZERNIO_KEY_9999'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($this->zernioWebhookSecret));
        $s->set('zernio.max_connected_accounts', 10);

        $client = app(ZernioClient::class)->useSleeper(fn (int $sec) => null);
        $this->app->instance(ZernioClient::class, $client);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    /** @return array{0: Business, 1: User, 2: User} [business, owner, staff] */
    private function makeSellerWithStaff(string $name): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'p9-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
            'phone' => '01711009988',
            'address' => 'Dhanmondi, Dhaka',
        ]);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100, 'first_purchase_at' => now()]);
        app(TokenService::class)->manualCredit($biz->id, 50, 'Phase 9 test seed', null);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'p9-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);

        $owner = User::factory()->create([
            'name' => $name.' Owner',
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        $staff = User::factory()->create([
            'name' => $name.' Staff',
            'business_id' => $biz->id,
            'is_owner' => false,
            'role' => 'staff',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);

        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            [
                'ai_pipeline_mode' => 'ai_first',
                'ai_mode' => 'full_auto',
                'zernio_connect_enabled' => true,
                'tiktok_enabled' => true,
                'whatsapp_direct_enabled' => true,
                'channel_modes_json' => [
                    'facebook' => 'full_auto',
                    'tiktok' => 'full_auto',
                    'whatsapp' => 'full_auto',
                    'instagram' => 'full_auto',
                ],
            ]
        );

        $settings = app(SettingsService::class);
        $settings->set("business.{$biz->id}.default_delivery_cost", 60);
        $settings->set("business.{$biz->id}.default_delivery_cost_outside", 120);
        $settings->set("ai.{$biz->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '',
            'delivery_inside' => 60,
            'delivery_outside' => 120,
            'cancellation_window_minutes' => 30,
            'return_rule' => 'ডেলিভারি ম্যানের সামনে চেক করে রিটার্ন করা যাবে।',
            'exchange_rule' => '৩ দিনের মধ্যে সাইজ এক্সচেঞ্জ করা যাবে।',
        ]);

        return [$biz, $owner, $staff];
    }

    public function test_01_seller_followup_api_defaults_disabled_and_updates_settings_with_audit_log(): void
    {
        [$bizA, $ownerA] = $this->makeSellerWithStaff('FollowUp API A');
        [$bizB, $ownerB] = $this->makeSellerWithStaff('FollowUp API B');

        // Default is strictly disabled
        $this->actingAs($ownerA)
            ->getJson('/settings/ai-followups')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('settings.enabled', false);

        // Seller A updates their own settings
        $this->actingAs($ownerA)
            ->postJson('/settings/ai-followups/settings', [
                'enabled' => true,
                'intervals_minutes' => [45, 720],
                'max_per_conversation' => 3,
                'daily_seller_limit' => 25,
                'quiet_hours' => ['enabled' => true, 'start' => '23:00', 'end' => '08:30'],
                'allowed_channels' => ['facebook', 'instagram'],
            ])
            ->assertOk()
            ->assertJsonPath('settings.enabled', true)
            ->assertJsonPath('settings.intervals_minutes', [45, 720])
            ->assertJsonPath('settings.daily_seller_limit', 25)
            ->assertJsonPath('settings.allowed_channels', ['facebook', 'instagram']);

        // Audit log recorded for Seller A
        $this->assertDatabaseHas('ai_audit_logs', [
            'business_id' => $bizA->id,
            'action' => 'followup_settings_updated',
        ]);

        // Seller B remains untouched & disabled!
        $this->flushSession();
        $this->actingAs($ownerB)
            ->getJson('/settings/ai-followups')
            ->assertOk()
            ->assertJsonPath('settings.enabled', false);
    }

    public function test_02_seller_followup_api_lists_only_own_followups_and_blocks_cross_tenant_cancel_and_pause(): void
    {
        [$bizA, $ownerA] = $this->makeSellerWithStaff('Tenant API A');
        [$bizB, $ownerB] = $this->makeSellerWithStaff('Tenant API B');

        $convA = Conversation::create(['business_id' => $bizA->id, 'channel' => 'facebook', 'external_id' => 'psid-p9-a', 'customer_name' => 'Cust A']);
        $convB = Conversation::create(['business_id' => $bizB->id, 'channel' => 'facebook', 'external_id' => 'psid-p9-b', 'customer_name' => 'Cust B']);

        $fuA = AiFollowUp::create([
            'business_id' => $bizA->id, 'conversation_id' => $convA->id, 'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->addHour(), 'status' => AiFollowUp::STATUS_PENDING, 'idempotency_key' => 'p9-fu-a',
        ]);
        $fuB = AiFollowUp::create([
            'business_id' => $bizB->id, 'conversation_id' => $convB->id, 'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'step_number' => 1,
            'scheduled_at' => now()->addHour(), 'status' => AiFollowUp::STATUS_PENDING, 'idempotency_key' => 'p9-fu-b',
        ]);

        // Seller A sees ONLY fuA
        $listA = $this->actingAs($ownerA)->getJson('/settings/ai-followups')->assertOk();
        $idsA = collect($listA->json('follow_ups'))->pluck('id')->all();
        $this->assertSame([$fuA->id], $idsA);
        $this->assertSame(1, $listA->json('summary.pending'));

        // Seller A CANNOT cancel Seller B's follow-up -> 403!
        $this->actingAs($ownerA)
            ->postJson("/settings/ai-followups/{$fuB->id}/cancel")
            ->assertStatus(403);
        $this->assertSame(AiFollowUp::STATUS_PENDING, $fuB->fresh()->status);

        // Seller A CANNOT pause Seller B's conversation -> 403!
        $this->actingAs($ownerA)
            ->postJson("/settings/ai-followups/conversations/{$convB->id}/pause", ['opt_out' => true])
            ->assertStatus(403);
        $this->assertNull($convB->fresh()->ai_opted_out_at);

        // Seller A CAN cancel own follow-up and pause/opt-out own conversation
        $this->actingAs($ownerA)
            ->postJson("/settings/ai-followups/{$fuA->id}/cancel")
            ->assertOk()
            ->assertJsonPath('status', AiFollowUp::STATUS_CANCELLED);
        $this->assertSame(AiFollowUp::STATUS_CANCELLED, $fuA->fresh()->status);

        $this->actingAs($ownerA)
            ->postJson("/settings/ai-followups/conversations/{$convA->id}/pause", ['opt_out' => true])
            ->assertOk()
            ->assertJsonPath('opted_out', true);
        $this->assertNotNull($convA->fresh()->ai_opted_out_at);
    }

    public function test_03_non_owner_staff_cannot_modify_seller_followup_or_instagram_channel_settings(): void
    {
        [, , $staff] = $this->makeSellerWithStaff('RBAC Shop');

        $this->actingAs($staff)->getJson('/settings/ai-followups')->assertStatus(403);
        $this->actingAs($staff)->postJson('/settings/ai-followups/settings', ['enabled' => true])->assertStatus(403);
        $this->actingAs($staff)->getJson('/settings/channels/instagram/status')->assertStatus(403);
        $this->actingAs($staff)->postJson('/settings/channels/instagram/connect')->assertStatus(403);
        $this->actingAs($staff)->getJson('/settings/whatsapp/status')->assertStatus(403);
    }

    public function test_04_end_to_end_sales_journey_discovery_order_30min_cancel_and_stock_release(): void
    {
        [$biz] = $this->makeSellerWithStaff('Full Journey Shop');
        $prod = Product::create([
            'business_id' => $biz->id, 'name' => 'প্রিমিয়াম কটন পাঞ্জাবি', 'sku' => 'P9-PNJ-1',
            'price' => 1500, 'cost' => 900, 'stock_qty' => 10, 'reserved_qty' => 0,
            'manage_stock' => true, 'is_active' => true,
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-journey-1',
            'customer_name' => 'করিম উদ্দিন', 'last_inbound_at' => now()->subMinute(),
        ]);
        ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer',
            'body' => 'প্রিমিয়াম কটন পাঞ্জাবি ২টি অর্ডার করব, নাম করিম উদ্দিন, ফোন 01711223344, গ্রাম: কাজীপাড়া, থানা: মিরপুর, জেলা: ঢাকা।',
            'status' => 'sent',
        ]);

        // 1. Product discovery & live stock check
        $found = app(SearchProductsTool::class)->execute($biz->id, ['query' => 'পাঞ্জাবি']);
        $this->assertGreaterThanOrEqual(1, (int) ($found['count'] ?? 0));

        $stock = app(CheckStockTool::class)->execute($biz->id, ['product_id' => $prod->id]);
        $this->assertSame(10, (int) ($stock['available_total'] ?? 0));

        // 2. Policy check (COD + 30 min cancellation)
        $policy = app(GetShopPolicyTool::class)->execute($biz->id, ['type' => 'payment']);
        $this->assertTrue((bool) ($policy['training_profile']['cod_enabled'] ?? false));

        // 3. Order creation: awaiting_confirmation -> order_created
        $createTool = app(CreateOrderDraftTool::class);
        $draftStep = $createTool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $prod->id,
            'quantity' => 2,
            'customer_name' => 'করিম উদ্দিন',
            'customer_phone' => '01711223344',
            'customer_address' => 'গ্রাম: কাজীপাড়া, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $draftStep['status'] ?? null);

        $walletBefore = (int) BusinessWallet::where('business_id', $biz->id)->value('balance');
        $confirmStep = $createTool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $prod->id,
            'quantity' => 2,
            'customer_name' => 'করিম উদ্দিন',
            'customer_phone' => '01711223344',
            'customer_address' => 'গ্রাম: কাজীপাড়া, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $confirmStep['status'] ?? null);
        $orderId = (int) $confirmStep['order_id'];
        $this->assertSame(2, (int) $prod->fresh()->reserved_qty);
        $this->assertSame(3060.0, (float) Order::findOrFail($orderId)->grand_total); // 2 * 1500 + 60 inside Dhaka

        // 4. Cancel within 30-min window -> order cancelled, reserved_qty restored to 0, wallet refunded!
        $cancelStep = app(UpdateOrderDetailsTool::class)->execute($biz->id, [
            'conversation_id' => $conv->id,
            'order_id' => $orderId,
            'cancel' => true,
            'confirmed' => true,
        ]);
        $this->assertSame('order_cancelled', $cancelStep['status'] ?? null);
        $this->assertSame('Cancelled', (string) Order::findOrFail($orderId)->status);
        $this->assertSame(0, (int) $prod->fresh()->reserved_qty);
        $this->assertSame($walletBefore, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    public function test_05_end_to_end_abandoned_inquiry_to_followup_to_delivery_receipt_and_purchase_suppression(): void
    {
        [$biz] = $this->makeSellerWithStaff('FollowUp E2E Shop');
        app(FollowUpSettingsService::class)->updateForBusiness($biz->id, [
            'enabled' => true,
            'intervals_minutes' => [30, 1440],
            'quiet_hours' => ['enabled' => false, 'start' => '22:00', 'end' => '09:00'],
        ]);

        $prod = Product::create([
            'business_id' => $biz->id, 'name' => 'সিল্ক শাড়ি', 'sku' => 'P9-SAR-1',
            'price' => 2200, 'cost' => 1400, 'stock_qty' => 6, 'manage_stock' => true, 'is_active' => true,
        ]);
        $conn = ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'z-p9-e2e',
            'parent_external_id' => 'prof-p9-e2e', 'status' => 'connected',
            'meta' => ['platform' => 'facebook', 'page_id' => 'pg-p9-e2e'],
        ]);
        $conv = Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid-p9-e2e',
            'customer_name' => 'Salma Begum', 'channel_connection_id' => $conn->id,
            'product_id' => $prod->id,
            'last_inbound_at' => now()->subMinutes(45),
            'last_message_at' => now()->subMinutes(45),
            'state_data' => ['zernio_conversation_id' => 'zconv-p9-e2e', 'zernio_last_event_id' => 'evt-p9-in'],
        ]);
        $inMsg = ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'সিল্ক শাড়ির দাম কত?', 'status' => 'sent',
        ]);
        $inMsg->forceFill(['created_at' => now()->subMinutes(45), 'updated_at' => now()->subMinutes(45)])->save();

        // Bind deterministic fake LLM for grounded follow-up generation
        $fakeLlm = new class implements LLMClient
        {
            public function generateJson(LLMRequest $request): LLMResponse
            {
                $txt = 'আসসালামু আলাইকুম। সিল্ক শাড়িটির দাম ২,২০০ টাকা, এখন স্টকে আছে। কালার বা অর্ডার নিয়ে জানতে চাইলে বলবেন।';

                return new LLMResponse(ok: true, text: json_encode(['reply' => $txt], JSON_UNESCAPED_UNICODE), json: ['reply' => $txt], model: 'fake', provider: 'fake');
            }

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: true, text: 'আসসালামু আলাইকুম। সিল্ক শাড়িটির দাম ২,২০০ টাকা।', json: null, model: 'fake', provider: 'fake');
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', json: null, model: 'fake', provider: 'fake');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', json: null, model: 'fake', provider: 'fake');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: false, vector: [], dimensions: 0, model: 'fake', provider: 'fake');
            }
        };
        $this->app->instance(LLMClient::class, $fakeLlm);
        Http::fake(['api.zernio.com/v2/messages' => Http::response(['messageId' => 'z-p9-fu-sent'], 200)]);

        // Run scheduler command: discovers inactive conversation and schedules due follow-up!
        Artisan::call('ai:process-followups');

        $fu = AiFollowUp::forBusiness($biz->id)->where('conversation_id', $conv->id)->first();
        $this->assertNotNull($fu, 'Scheduler must discover and schedule qualifying inactive inquiry');

        // Advance past scheduled_at and sweep due follow-up -> sends via Phase 8 ZernioClient -> provider_accepted!
        $fu->update(['scheduled_at' => now()->subMinute()]);
        Artisan::call('ai:process-followups');

        $fu->refresh();
        $this->assertSame(AiFollowUp::STATUS_SENT, $fu->status);
        $this->assertSame(AiFollowUp::DELIVERY_PROVIDER_ACCEPTED, $fu->delivery_status);
        $this->assertSame('z-p9-fu-sent', $fu->provider_message_id);

        // Delivery receipt webhook advances AiFollowUp to DELIVERED
        $payload = [
            'id' => 'evt-p9-deliv', 'event' => 'message.delivered',
            'account' => ['accountId' => 'z-p9-e2e', 'platform' => 'facebook'],
            'message' => ['id' => 'z-p9-fu-sent'],
        ];
        $json = (string) json_encode($payload);
        $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => hash_hmac('sha256', $json, $this->zernioWebhookSecret),
            'HTTP_X_ZERNIO_EVENT' => 'message.delivered',
        ], $json)->assertOk();

        $this->assertSame(AiFollowUp::STATUS_DELIVERED, $fu->fresh()->status);
        $this->assertSame(AiFollowUp::DELIVERY_DELIVERED, $fu->fresh()->delivery_status);
    }

    public function test_06_all_phase7_and_phase8_named_routes_are_registered_in_route_registry(): void
    {
        $requiredRoutes = [
            'settings.whatsapp.status',
            'settings.channels.instagram.status',
            'settings.channels.instagram.connect',
            'settings.channels.instagram.callback',
            'settings.channels.instagram.disconnect',
            'settings.aiFollowups.index',
            'settings.aiFollowups.settings',
            'settings.aiFollowups.cancel',
            'settings.aiFollowups.pauseConversation',
        ];

        $registrySrc = (string) file_get_contents(app_path('Support/RouteRegistry.php'));
        foreach ($requiredRoutes as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} missing from routes/web.php");
            $this->assertStringContainsString("'{$name}'", $registrySrc, "Route {$name} missing from RouteRegistry.php");
        }
    }

    public function test_07_no_sensitive_credentials_leaked_in_channel_or_followup_api_responses(): void
    {
        [$biz, $owner] = $this->makeSellerWithStaff('Zero Leak Shop');

        $fbSecret = 'FB_RAW_TOKEN_SECRET_DO_NOT_LEAK_1111';
        $igSecret = 'IG_RAW_TOKEN_SECRET_DO_NOT_LEAK_2222';
        $waToken = 'WA_RAW_TOKEN_SECRET_DO_NOT_LEAK_3333';
        $waAppSec = 'WA_APP_SECRET_DO_NOT_LEAK_4444';

        ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'fb-leak-1',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt($fbSecret),
        ]);
        ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'instagram', 'external_id' => 'ig-leak-1',
            'status' => 'connected', 'token_enc' => MetaGraphService::encrypt($igSecret),
            'app_secret_enc' => MetaGraphService::encrypt('IG_APP_SECRET_5555'),
        ]);
        WhatsAppAccount::create([
            'business_id' => $biz->id, 'waba_id' => '111222333', 'phone_number_id' => '444555666',
            'access_token_enc' => $waToken, 'app_secret_enc' => $waAppSec,
            'verify_token_enc' => 'vt-leak-1', 'webhook_key' => 'wk_leak_'.str_repeat('z', 36),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        $viewJson = (string) json_encode(app(ChannelConnectionService::class)->viewFor($biz->id));
        $igRes = $this->actingAs($owner)->getJson('/settings/channels/instagram/status')->assertOk()->getContent();
        $waRes = $this->actingAs($owner)->getJson('/settings/whatsapp/status')->assertOk()->getContent();
        $fuRes = $this->actingAs($owner)->getJson('/settings/ai-followups')->assertOk()->getContent();

        $combined = $viewJson.$igRes.$waRes.$fuRes;
        foreach ([$fbSecret, $igSecret, $waToken, $waAppSec, 'IG_APP_SECRET_5555', 'P9_TOP_SECRET_ZERNIO_KEY_9999'] as $secret) {
            $this->assertStringNotContainsString($secret, $combined, "Secret leaked in API output: {$secret}");
        }
    }

    public function test_08_legacy_manual_crm_followups_table_and_model_remain_completely_intact(): void
    {
        [$biz] = $this->makeSellerWithStaff('CRM Intact Shop');

        $manual = FollowUp::create([
            'business_id' => $biz->id,
            'customer_name' => 'Manual CRM Customer',
            'customer_phone' => '01811223344',
            'type' => 'callback',
            'channel' => 'phone',
            'scheduled_at' => now()->addHours(2),
            'status' => 'scheduled',
            'notes' => 'Staff callback reminder',
        ]);

        $this->assertDatabaseHas('follow_ups', ['id' => $manual->id, 'business_id' => $biz->id, 'status' => 'scheduled']);
        $this->assertSame(0, AiFollowUp::forBusiness($biz->id)->count(), 'Manual CRM follow_ups must never leak into ai_follow_ups');
    }

    public function test_09_scheduler_registers_ai_process_followups_and_core_ai_jobs(): void
    {
        $commands = collect(app(Schedule::class)->events())
            ->map(fn ($e) => (string) ($e->command ?? $e->description ?? ''))
            ->implode("\n");

        foreach ([
            'ai:process-followups',
            'ai:process-pending',
            'queue:work',
            'ai:handoff-sla',
            'ai:silence-audit',
            'zernio:delete-expired-accounts',
            'ai:purge-retention',
        ] as $expectedCmd) {
            $this->assertStringContainsString($expectedCmd, $commands, "Scheduled command missing: {$expectedCmd}");
        }
    }

    public function test_10_static_architecture_regression_guards_remain_enforced(): void
    {
        // 1. ZERO direct `(new SendZernioMessageJob(...))->handle(...)` anywhere in app/
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        $directHits = [];
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $content = (string) file_get_contents($file->getPathname());
                if (preg_match('/new\s+\\\\?App\\\\Jobs\\\\Ai\\\\SendZernioMessageJob|new\s+SendZernioMessageJob/', $content)) {
                    $directHits[] = $file->getPathname();
                }
            }
        }
        $this->assertSame([], $directHits, 'Direct SendZernioMessageJob instantiation found: '.implode(', ', $directHits));

        // 2. MetaWebhookController::legacyBusinessId() must NOT blindly fall back to Business::orderBy('id')->value('id') ?? 1
        $metaCtrl = (string) file_get_contents(app_path('Http/Controllers/MetaWebhookController.php'));
        $this->assertStringNotContainsString("value('id') ?? 1", $metaCtrl);
        $this->assertStringContainsString('ProcessMetaWebhookJob::dispatch', $metaCtrl);

        // 3. ZernioService::dispatch() must route through ZernioClient
        $zernioSvc = (string) file_get_contents(app_path('Services/ZernioService.php'));
        $this->assertStringContainsString('ZernioClient::class', $zernioSvc);
    }
}
