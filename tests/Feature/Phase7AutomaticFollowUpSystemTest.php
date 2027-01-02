<?php

namespace Tests\Feature;

use App\Jobs\Ai\ProcessAiFollowUpJob;
use App\Models\AiAuditLog;
use App\Models\AiFollowUp;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\FollowUp\FollowUpEligibilityEngine;
use App\Services\Ai\FollowUp\FollowUpMessageGenerator;
use App\Services\Ai\FollowUp\FollowUpSchedulerService;
use App\Services\Ai\FollowUp\FollowUpSettingsService;
use App\Services\Ai\FollowUp\FollowUpTriggerEngine;
use App\Services\Ai\Pipeline\HandoffService;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 7 — Automatic Follow-up System Comprehensive Automated Test Suite.
 *
 * NOTE ON MOCKING:
 *   - LLM calls use an explicit deterministic fake LLMClient (`bindFakeLlm`).
 *   - External HTTP provider calls (Meta Graph / Zernio) use `Http::fake()`.
 *   - These tests verify local SQLite DB integration, scheduling, eligibility,
 *     isolation, retry semantics, and orchestration — they do NOT claim real
 *     external platform delivery (which is deferred to Muse AI E2E testing).
 */
class Phase7AutomaticFollowUpSystemTest extends TestCase
{
    use RefreshDatabase;

    private Business $sellerA;

    private Business $sellerB;

    private Product $dressA;

    private Product $altA;

    private Product $prodB;

    private ChannelConnection $fbConnA;

    protected function setUp(): void
    {
        parent::setUp();
        // Fixed safe daytime timestamp in Asia/Dhaka (14:00 BDT = 08:00 UTC), well outside default 22:00-09:00 quiet hours
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 8, 0, 0, 'UTC'));

        $this->sellerA = Business::create(['name' => 'Phase7 Shop A', 'public_id' => 'p7-a-'.uniqid(), 'phone' => '01711000111', 'address' => 'Mirpur, Dhaka']);
        $this->sellerB = Business::create(['name' => 'Phase7 Shop B', 'public_id' => 'p7-b-'.uniqid(), 'phone' => '01822000222', 'address' => 'Sylhet']);

        foreach ([$this->sellerA, $this->sellerB] as $biz) {
            app(TokenService::class)->manualCredit($biz->id, 50, 'p7 seed', null);
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'full_auto',
                'channel_modes_json' => ['facebook' => 'full_auto', 'whatsapp' => 'full_auto', 'tiktok' => 'full_auto', 'instagram' => 'full_auto'],
                'tiktok_enabled' => false,
                'whatsapp_direct_enabled' => false,
            ]);
        }

        // Enable follow-ups explicitly for Seller A only (Seller B stays default OFF to prove safe defaults!)
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'intervals_minutes' => [30, 1440, 4320],
            'max_per_conversation' => 2,
            'max_per_customer_7d' => 4,
            'daily_seller_limit' => 50,
            'min_interval_minutes' => 30,
            'timezone' => 'Asia/Dhaka',
            'quiet_hours' => ['enabled' => true, 'start' => '22:00', 'end' => '09:00'],
        ]);

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->sellerA->id}.default_delivery_cost", 60);
        $settings->set("business.{$this->sellerA->id}.default_delivery_cost_outside", 120);
        $settings->set("ai.{$this->sellerA->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '',
            'delivery_inside' => 60,
            'delivery_outside' => 120,
        ]);

        $this->dressA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কালো জর্জেট ড্রেস',
            'sku' => 'P7-BLK-1',
            'price' => 1800,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->altA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কটন ডেইলি ড্রেস',
            'sku' => 'P7-COT-2',
            'price' => 1250,
            'stock_qty' => 15,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->prodB = Product::create([
            'business_id' => $this->sellerB->id,
            'name' => 'সেলার বি সিক্রেট ঘড়ি',
            'sku' => 'P7-B-9',
            'price' => 3900,
            'stock_qty' => 8,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        // Live connected Facebook Messenger connection for Seller A (used with Http::fake() in tests!)
        $this->fbConnA = ChannelConnection::create([
            'business_id' => $this->sellerA->id,
            'channel' => 'facebook',
            'external_id' => 'page-a-12345',
            'display_name' => 'Phase7 Shop A Page',
            'token_enc' => MetaGraphService::encrypt('fake-test-page-token'),
            'status' => 'connected',
        ]);

        $this->bindFakeLlm('আসসালামু আলাইকুম। আগে যে কালো জর্জেট ড্রেস (১৮০০ টাকা) দেখেছিলেন, সেটি নিয়ে আরও কোনো তথ্য বা সাইজ জানতে চাইলে বলবেন।');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bindFakeLlm(string $replyText, bool $ok = true): void
    {
        $fake = new class($replyText, $ok) implements LLMClient
        {
            public function __construct(private readonly string $reply, private readonly bool $ok) {}

            public function generateJson(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(
                    ok: $this->ok,
                    text: json_encode(['reply' => $this->reply], JSON_UNESCAPED_UNICODE),
                    json: $this->ok ? ['reply' => $this->reply] : null,
                    model: 'fake-test-model',
                    provider: 'fake',
                );
            }

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: $this->ok, text: $this->reply, json: null, model: 'fake-test-model', provider: 'fake');
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', json: null, model: 'fake-test-model', provider: 'fake');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', json: null, model: 'fake-test-model', provider: 'fake');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: false, vector: [], dimensions: 0, model: 'fake-embed', provider: 'fake');
            }
        };
        $this->app->instance(LLMClient::class, $fake);
    }

    private function makeConv(
        Business $biz,
        string $customerMsg,
        string $channel = 'facebook',
        ?int $productId = null,
        ?Customer $customer = null,
        array $stateData = [],
        ?Carbon $lastInboundAt = null,
        ?ChannelConnection $conn = null,
    ): Conversation {
        $inboundTime = $lastInboundAt ?? now()->subMinutes(40);
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => $channel,
            'external_id' => 'ext-'.$channel.'-'.uniqid(),
            'channel_connection_id' => $conn?->id,
            'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'রিনা বেগম',
            'customer_phone' => $customer?->phone,
            'product_id' => $productId,
            'status' => 'open',
            'last_inbound_at' => $inboundTime,
            'window_expires_at' => $inboundTime->copy()->addHours($channel === 'tiktok' ? 48 : 24),
            'state_data' => $stateData,
        ]);

        ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $customerMsg,
            'status' => 'sent',
            'created_at' => $inboundTime,
            'updated_at' => $inboundTime,
        ]);

        return $conv;
    }

    private function runFollowUpJob(AiFollowUp $fu): void
    {
        $job = new ProcessAiFollowUpJob($fu->id, (int) $fu->business_id);
        $this->app->call([$job, 'handle']);
    }

    // 1. Qualifying customer inactivity creates a follow-up.
    public function test_01_qualifying_customer_inactivity_creates_a_followup(): void
    {
        $conv = $this->makeConv($this->sellerA, 'এই কালো জর্জেট ড্রেসটার দাম কত? স্টকে আছে?', 'facebook', $this->dressA->id, null, [], now()->subMinutes(45), $this->fbConnA);

        $stats = app(FollowUpSchedulerService::class)->discoverInactiveConversations();
        $this->assertSame(1, $stats['scheduled']);

        $fu = AiFollowUp::forBusiness($this->sellerA->id)->where('conversation_id', $conv->id)->first();
        $this->assertNotNull($fu);
        $this->assertSame(AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, $fu->trigger_type);
        $this->assertSame(AiFollowUp::STATUS_PENDING, $fu->status);
        $this->assertSame($this->dressA->id, $fu->product_id);
    }

    // 2. Non-qualifying inactivity does not create one.
    public function test_02_non_qualifying_inactivity_and_clear_rejection_do_not_create_followup(): void
    {
        $bareOk = $this->makeConv($this->sellerA, 'ধন্যবাদ, ঠিক আছে', 'facebook', null, null, [], now()->subMinutes(45), $this->fbConnA);
        $rejected = $this->makeConv($this->sellerA, 'না লাগবে না, কিনব না', 'facebook', $this->dressA->id, null, [], now()->subMinutes(45), $this->fbConnA);

        $scheduler = app(FollowUpSchedulerService::class);
        $r1 = $scheduler->scheduleForConversation($bareOk);
        $r2 = $scheduler->scheduleForConversation($rejected);

        $this->assertFalse($r1['scheduled']);
        $this->assertSame('non_qualifying_inactivity', $r1['reason']);
        $this->assertFalse($r2['scheduled']);
        $this->assertSame('customer_clearly_rejected', $r2['reason']);
        $this->assertSame(0, AiFollowUp::forBusiness($this->sellerA->id)->count());
    }

    // 3. Follow-up is scheduled using seller configuration.
    public function test_03_followup_is_scheduled_using_seller_configuration(): void
    {
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'intervals_minutes' => [45, 720],
            'quiet_hours' => ['enabled' => false],
        ]);
        $conv = $this->makeConv($this->sellerA, 'ডেলিভারি চার্জ কত?', 'facebook', $this->dressA->id, null, [], now()->subMinutes(5), $this->fbConnA);

        $res = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now());
        $this->assertTrue($res['scheduled']);
        $this->assertSame(45, (int) now()->diffInMinutes($res['follow_up']->scheduled_at));
    }

    // 4. Different sellers can have different intervals.
    public function test_04_different_sellers_have_independent_configurable_intervals(): void
    {
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'intervals_minutes' => [30],
            'quiet_hours' => ['enabled' => false],
        ]);
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerB->id, [
            'enabled' => true,
            'intervals_minutes' => [120],
            'quiet_hours' => ['enabled' => false],
        ]);

        $convA = $this->makeConv($this->sellerA, 'সাইজ আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $convB = $this->makeConv($this->sellerB, 'দাম কত?', 'facebook', $this->prodB->id, null, [], now());

        $scheduler = app(FollowUpSchedulerService::class);
        $resA = $scheduler->scheduleForConversation($convA, 1, now());
        $resB = $scheduler->scheduleForConversation($convB, 1, now());

        $this->assertSame(30, (int) now()->diffInMinutes($resA['follow_up']->scheduled_at));
        $this->assertSame(120, (int) now()->diffInMinutes($resB['follow_up']->scheduled_at));
    }

    // 5. Tenant isolation is enforced.
    public function test_05_tenant_isolation_blocks_cross_seller_scheduling_execution_and_cancellation(): void
    {
        Http::fake();
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerB->id, ['enabled' => true]);

        $custB = Customer::create(['business_id' => $this->sellerB->id, 'name' => 'Seller B Cust', 'phone' => '01911112222']);
        $convB = $this->makeConv($this->sellerB, 'ঘড়ির দাম কত?', 'facebook', $this->prodB->id, $custB, [], now());

        // Seller A cannot evaluate eligibility for Seller B's conversation
        $elig = app(FollowUpEligibilityEngine::class)->evaluate($this->sellerA->id, $convB, AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE);
        $this->assertFalse($elig['eligible']);
        $this->assertSame('tenant_mismatch', $elig['reason']);

        // Seller A cannot cancel Seller B's follow-up by ID
        $resB = app(FollowUpSchedulerService::class)->scheduleForConversation($convB, 1, now());
        $fuB = $resB['follow_up'];
        $this->assertFalse(app(FollowUpSchedulerService::class)->cancelById($this->sellerA->id, $fuB->id, 'hijack'));
        $this->assertSame(AiFollowUp::STATUS_PENDING, $fuB->fresh()->status);

        // Forged cross-tenant follow-up pointing Seller A's follow-up at Seller B's conversation MUST suppress with zero HTTP
        $forged = AiFollowUp::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $convB->id,
            'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE,
            'idempotency_key' => 'forged-cross-tenant-'.uniqid(),
            'scheduled_at' => now()->subMinute(),
            'status' => AiFollowUp::STATUS_PENDING,
        ]);
        $this->runFollowUpJob($forged);
        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $forged->fresh()->status);
        $this->assertSame('tenant_mismatch', $forged->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 6. Customer opt-out suppresses follow-up.
    public function test_06_customer_opt_out_suppresses_followup(): void
    {
        Http::fake();
        $conv = $this->makeConv($this->sellerA, 'ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        // Customer opts out before follow-up fires
        $conv->ai_opted_out_at = now();
        $conv->save();

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $fu->fresh()->status);
        $this->assertSame('customer_opted_out', $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 7. Seller follow-up disabled suppresses follow-up (and defaults OFF for existing sellers!).
    public function test_07_seller_followup_disabled_by_default_and_suppresses_followup(): void
    {
        $this->assertFalse(app(FollowUpSettingsService::class)->isEnabled($this->sellerB->id));

        $convB = $this->makeConv($this->sellerB, 'ঘড়িটার দাম কত?', 'facebook', $this->prodB->id, null, [], now()->subHour());
        $res = app(FollowUpSchedulerService::class)->scheduleForConversation($convB);

        $this->assertFalse($res['scheduled']);
        $this->assertSame('seller_followup_disabled', $res['reason']);
    }

    // 8. Human takeover suppresses follow-up.
    public function test_08_human_takeover_suppresses_followup(): void
    {
        Http::fake();
        $conv = $this->makeConv($this->sellerA, 'ড্রেসের কালার কী কী?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        // Human staff sends a real reply inside takeover window
        ChatMessage::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'আমি নিজে দেখছি আপু',
            'status' => 'sent',
        ]);

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $fu->fresh()->status);
        $this->assertSame('recent_human_takeover', $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 9. Completed purchase suppresses abandoned-order follow-up (both reactively & at job recheck).
    public function test_09_completed_purchase_suppresses_and_cancels_abandoned_order_followup(): void
    {
        Http::fake();
        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'রিনা বেগম', 'phone' => '01712345678', 'address' => 'মিরপুর, ঢাকা']);
        $conv = $this->makeConv($this->sellerA, 'ড্রেসটা অর্ডার করব', 'facebook', $this->dressA->id, $cust, [
            'commerce_state' => ConversationStateMachine::AWAITING_CONFIRMATION,
            'ai_order_draft' => ['items' => [['product_id' => $this->dressA->id, 'quantity' => 1]]],
        ], now(), $this->fbConnA);

        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];
        $this->assertSame(AiFollowUp::TRIGGER_ABANDONED_DRAFT, $fu->trigger_type);

        // Customer completes order via CreateOrderDraftTool -> pending follow-up auto-cancelled!
        ChatMessage::create(['business_id' => $this->sellerA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'হ্যাঁ কনফার্ম করেন', 'status' => 'sent']);
        $orderRes = app(CreateOrderDraftTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->dressA->id,
            'quantity' => 1,
            'customer_name' => 'রিনা বেগম',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $orderRes['status']);
        $this->assertSame(AiFollowUp::STATUS_CANCELLED, $fu->fresh()->status);
        $this->assertSame('order_completed', $fu->fresh()->cancellation_reason);

        // Even if a pre-purchase follow-up remained pending when an order already exists, execution suppresses it!
        $fu2 = AiFollowUp::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'customer_id' => $cust->id,
            'product_id' => $this->dressA->id,
            'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_ABANDONED_DRAFT,
            'idempotency_key' => 'manual-abandoned-after-buy-'.uniqid(),
            'scheduled_at' => now()->subMinute(),
            'status' => AiFollowUp::STATUS_PENDING,
        ]);
        $this->runFollowUpJob($fu2);
        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $fu2->fresh()->status);
        $this->assertSame('already_purchased', $fu2->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 10. Cancelled or outdated order context is handled correctly.
    public function test_10_cancelled_order_context_suppresses_inappropriate_followup(): void
    {
        Http::fake();
        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'সালমা খাতুন', 'phone' => '01733445566']);
        $ord = Order::create([
            'business_id' => $this->sellerA->id, 'customer_id' => $cust->id, 'invoice_no' => 'ORD-P7-CAN',
            'customer_name' => 'সালমা খাতুন', 'customer_phone' => '01733445566', 'customer_address' => 'ঢাকা',
            'subtotal' => 1800, 'delivery_charge' => 60, 'discount' => 0, 'grand_total' => 1860, 'status' => 'Cancelled',
        ]);
        $conv = $this->makeConv($this->sellerA, 'পরে জানাব', 'facebook', $this->dressA->id, $cust, [], now(), $this->fbConnA);

        $fu = AiFollowUp::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'customer_id' => $cust->id,
            'product_id' => $this->dressA->id,
            'order_id' => $ord->id,
            'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_POST_PURCHASE,
            'idempotency_key' => 'cancelled-post-purchase-'.uniqid(),
            'scheduled_at' => now()->subMinute(),
            'status' => AiFollowUp::STATUS_PENDING,
        ]);

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $fu->fresh()->status);
        $this->assertSame('order_cancelled_or_returned', $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 11. Duplicate trigger does not create duplicate follow-ups.
    public function test_11_duplicate_trigger_does_not_create_duplicate_followups(): void
    {
        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসের দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $scheduler = app(FollowUpSchedulerService::class);

        $r1 = $scheduler->scheduleForConversation($conv, 1, now());
        $r2 = $scheduler->scheduleForConversation($conv, 1, now());

        $this->assertTrue($r1['scheduled']);
        $this->assertFalse($r2['scheduled']);
        $this->assertTrue($r2['duplicate']);
        $this->assertSame($r1['follow_up']->id, $r2['follow_up']->id);
        $this->assertSame(1, AiFollowUp::forBusiness($this->sellerA->id)->where('conversation_id', $conv->id)->count());
    }

    // 12. Duplicate job execution does not send duplicate messages.
    public function test_12_duplicate_job_execution_never_sends_duplicate_messages(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['message_id' => 'mid.p7.dup.1'], 200),
        ]);

        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসটা কি আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        $this->runFollowUpJob($fu);
        $this->runFollowUpJob($fu); // Second replay must be atomic no-op!

        $fresh = $fu->fresh();
        $this->assertSame(AiFollowUp::STATUS_SENT, $fresh->status);
        $this->assertSame(AiFollowUp::DELIVERY_PROVIDER_ACCEPTED, $fresh->delivery_status);
        $this->assertSame('mid.p7.dup.1', $fresh->provider_message_id);
        $this->assertSame(1, (int) $fresh->attempt_count);
        Http::assertSentCount(1);
    }

    // 13. Quiet hours are respected (both at scheduling and execution deferral).
    public function test_13_quiet_hours_defer_scheduling_and_execution_in_seller_timezone(): void
    {
        Http::fake();
        // Set time to 23:30 Asia/Dhaka (= 17:30 UTC), inside 22:00-09:00 quiet hours
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 17, 30, 0, 'UTC'));

        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসের দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $res = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now());
        $this->assertTrue($res['scheduled']);

        // Scheduled timestamp MUST be pushed to 09:00 next morning in Asia/Dhaka!
        $localSched = $res['follow_up']->scheduled_at->copy()->setTimezone('Asia/Dhaka');
        $this->assertSame('09:00', $localSched->format('H:i'));

        // Even if a job fires manually during quiet hours, it defers back to pending without sending!
        $this->runFollowUpJob($res['follow_up']);
        $this->assertSame(AiFollowUp::STATUS_PENDING, $res['follow_up']->fresh()->status);
        $this->assertSame('deferred_quiet_hours', $res['follow_up']->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 14. Channel messaging window restrictions are respected.
    public function test_14_expired_channel_messaging_window_blocks_followup(): void
    {
        Http::fake();
        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেস আছে?', 'facebook', $this->dressA->id, null, [], now()->subHours(26), $this->fbConnA);

        $fu = AiFollowUp::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'product_id' => $this->dressA->id,
            'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE,
            'idempotency_key' => 'expired-window-'.uniqid(),
            'scheduled_at' => now()->subMinute(),
            'status' => AiFollowUp::STATUS_PENDING,
        ]);

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_BLOCKED, $fu->fresh()->status);
        $this->assertStringContainsString('channel_window_closed', (string) $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 15. Missing channel connection prevents delivery.
    public function test_15_missing_channel_connection_blocks_delivery_without_fake_sent(): void
    {
        Http::fake();
        // WhatsApp has NO WhatsAppAccount and NO ChannelConnection for Seller A
        $convWa = $this->makeConv($this->sellerA, 'কালো ড্রেস কত?', 'whatsapp', $this->dressA->id, null, [], now());
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($convWa, 1, now())['follow_up'];

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_BLOCKED, $fu->fresh()->status);
        $this->assertSame('channel_not_connected', $fu->fresh()->suppression_reason);
        $this->assertNull($fu->fresh()->sent_at);
        Http::assertNothingSent();
    }

    // 16. Unsupported channel delivery (Instagram with no connection workflow) is blocked safely.
    public function test_16_unsupported_instagram_channel_without_connection_is_blocked_safely(): void
    {
        Http::fake();
        $convIg = $this->makeConv($this->sellerA, 'ড্রেসটার দাম কত?', 'instagram', $this->dressA->id, null, [], now());
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($convIg, 1, now())['follow_up'];

        $this->runFollowUpJob($fu);
        $this->assertSame(AiFollowUp::STATUS_BLOCKED, $fu->fresh()->status);
        $this->assertSame('channel_unsupported_or_not_connected', $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 17. Temporary provider failure retries correctly with exponential backoff.
    public function test_17_temporary_provider_failure_schedules_exponential_backoff_retry_and_recovers(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'HTTP 503 Service temporarily unavailable', 'code' => 2]], 503)
                ->push(['message_id' => 'mid.p7.recovered.2'], 200),
        ]);

        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসটা আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        // Attempt 1 hits 503 -> status=failed, next_retry_at set (+60s)
        $this->runFollowUpJob($fu);
        $after1 = $fu->fresh();
        $this->assertSame(AiFollowUp::STATUS_FAILED, $after1->status);
        $this->assertSame(1, (int) $after1->attempt_count);
        $this->assertNotNull($after1->next_retry_at);

        // Travel past backoff & retry -> succeeds on attempt 2!
        Carbon::setTestNow(now()->addSeconds(70));
        $this->runFollowUpJob($after1);
        $after2 = $fu->fresh();
        $this->assertSame(AiFollowUp::STATUS_SENT, $after2->status);
        $this->assertSame(2, (int) $after2->attempt_count);
        $this->assertSame('mid.p7.recovered.2', $after2->provider_message_id);
        $this->assertNull($after2->next_retry_at);
    }

    // 18. Permanent provider failure is handled cleanly without infinite retries.
    public function test_18_permanent_provider_failure_halts_without_retry(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token (190)', 'code' => 190]], 401),
        ]);

        $conv = $this->makeConv($this->sellerA, 'ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        $this->runFollowUpJob($fu);
        $fresh = $fu->fresh();
        $this->assertSame(AiFollowUp::STATUS_BLOCKED, $fresh->status);
        $this->assertNull($fresh->next_retry_at);
        $this->assertStringContainsString('190', (string) $fresh->last_error);
    }

    // 19. Queue restart does not lose scheduled follow-ups (persistent DB sweep recovers due rows).
    public function test_19_queue_restart_does_not_lose_persistent_scheduled_followups(): void
    {
        Queue::fake();
        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসের সাইজ আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        // Simulate worker restart & time advancing past scheduled_at -> sweepDue dispatches real queued job!
        Carbon::setTestNow($fu->scheduled_at->copy()->addMinutes(2));
        $swept = app(FollowUpSchedulerService::class)->sweepDue();

        $this->assertSame(1, $swept['dispatched']);
        Queue::assertPushed(ProcessAiFollowUpJob::class, fn (ProcessAiFollowUpJob $j) => $j->followUpId === $fu->id && $j->businessId === $this->sellerA->id);
    }

    // 20. Follow-up cancellation works (explicit by ID & bulk on customer reply).
    public function test_20_followup_cancellation_prevents_execution(): void
    {
        Http::fake();
        $conv = $this->makeConv($this->sellerA, 'পরে জানাব', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        $ok = app(FollowUpSchedulerService::class)->cancelById($this->sellerA->id, $fu->id, 'seller_cancelled');
        $this->assertTrue($ok);
        $this->assertSame(AiFollowUp::STATUS_CANCELLED, $fu->fresh()->status);
        $this->assertSame('seller_cancelled', $fu->fresh()->cancellation_reason);

        // Even if an old queued job runs after cancellation, atomic claim rejects it and sends ZERO messages!
        $this->runFollowUpJob($fu);
        Http::assertNothingSent();
    }

    // 21. Customer request for later contact is respected (exact 10h & tomorrow timing).
    public function test_21_customer_requested_later_timing_is_respected(): void
    {
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'quiet_hours' => ['enabled' => false],
        ]);

        // Case A: "দশ ঘণ্টা পরে যোগাযোগ করবেন" -> ~10 hours (600 minutes)
        $conv10h = $this->makeConv($this->sellerA, 'দশ ঘণ্টা পরে যোগাযোগ করবেন', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $res10h = app(FollowUpSchedulerService::class)->scheduleForConversation($conv10h, 1, now());
        $this->assertTrue($res10h['scheduled']);
        $this->assertSame(AiFollowUp::TRIGGER_CALLBACK_REQUESTED, $res10h['follow_up']->trigger_type);
        $this->assertSame(600, (int) now()->diffInMinutes($res10h['follow_up']->scheduled_at));

        // Case B: "কালকে জানাব" -> tomorrow 10:00 Asia/Dhaka
        $convTom = $this->makeConv($this->sellerA, 'ঠিক আছে, কালকে জানাব', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $resTom = app(FollowUpSchedulerService::class)->scheduleForConversation($convTom, 1, now());
        $this->assertTrue($resTom['scheduled']);
        $this->assertSame(AiFollowUp::TRIGGER_CUSTOMER_REQUESTED_LATER, $resTom['follow_up']->trigger_type);
        $localTom = $resTom['follow_up']->scheduled_at->copy()->setTimezone('Asia/Dhaka');
        $this->assertSame('2027-01-03 10:00', $localTom->format('Y-m-d H:i'));
    }

    // 22. Stale conversation context is not used (live DB stock/price changes are reflected at send time).
    public function test_22_stale_snapshot_is_ignored_and_live_oos_triggers_honest_alternative(): void
    {
        // Force deterministic grounded fallback (LLM empty) so live DB facts directly control message
        $this->bindFakeLlm('', false);

        $conv = $this->makeConv($this->sellerA, 'কালো জর্জেট ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        // Product goes OUT OF STOCK before the scheduled follow-up executes!
        $this->dressA->update(['stock_qty' => 0]);

        $gen = app(FollowUpMessageGenerator::class)->generate($fu, $conv->fresh(), app(FollowUpSettingsService::class)->forBusiness($this->sellerA->id));
        $this->assertTrue($gen['ok']);
        $this->assertStringContainsString('স্টকে নেই', (string) $gen['text']);
        $this->assertStringContainsString('কটন ডেইলি ড্রেস', (string) $gen['text']);
        $this->assertStringContainsString('১২৫০', (string) $gen['text']);
    }

    // 23. Follow-up does not overwrite conversation journey (`commerce_state` & `sales_stage`).
    public function test_23_followup_does_not_overwrite_conversation_journey_stage(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'mid.p7.journey'], 200)]);

        $conv = $this->makeConv($this->sellerA, 'ড্রেসটা ভালো লাগছে, পরে জানাব', 'facebook', $this->dressA->id, null, [
            'commerce_state' => ConversationStateMachine::PRODUCT_CONFIRMED,
            'sales_memory' => ['sales_stage' => ConversationStateMachine::SALES_STAGE_OBJECTION, 'objections' => ['price_high']],
        ], now(), $this->fbConnA);
        app(ConversationStateMachine::class)->transition($conv, ConversationStateMachine::PRODUCT_CONFIRMED, true);

        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv->fresh(), 1, now())['follow_up'];
        $this->runFollowUpJob($fu);

        $freshConv = $conv->fresh();
        $this->assertSame(ConversationStateMachine::PRODUCT_CONFIRMED, app(ConversationStateMachine::class)->current($freshConv));
        $this->assertSame(ConversationStateMachine::SALES_STAGE_OBJECTION, app(ConversationStateMachine::class)->getSalesMemory($freshConv)['sales_stage']);
    }

    // 24. Seller daily limits are enforced.
    public function test_24_seller_daily_followup_limit_is_enforced(): void
    {
        Http::fake();
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'daily_seller_limit' => 1,
            'quiet_hours' => ['enabled' => false],
        ]);

        $conv1 = $this->makeConv($this->sellerA, 'দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        AiFollowUp::create([
            'business_id' => $this->sellerA->id, 'conversation_id' => $conv1->id, 'channel' => 'facebook',
            'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE, 'idempotency_key' => 'daily-used-1',
            'scheduled_at' => now()->subMinutes(10), 'sent_at' => now()->subMinutes(5), 'status' => AiFollowUp::STATUS_SENT,
        ]);

        $conv2 = $this->makeConv($this->sellerA, 'সাইজ আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $res2 = app(FollowUpSchedulerService::class)->scheduleForConversation($conv2, 1, now());

        $this->assertFalse($res2['scheduled']);
        $this->assertSame('daily_seller_limit_reached', $res2['reason']);
    }

    // 25. Per-customer limits are enforced across multiple conversations of the same customer.
    public function test_25_per_customer_followup_limit_is_enforced_across_conversations(): void
    {
        app(FollowUpSettingsService::class)->updateForBusiness($this->sellerA->id, [
            'enabled' => true,
            'max_per_customer_7d' => 1,
            'max_per_conversation' => 5,
            'daily_seller_limit' => 50,
            'quiet_hours' => ['enabled' => false],
        ]);

        $cust = Customer::create(['business_id' => $this->sellerA->id, 'name' => 'রহিম', 'phone' => '01755667788']);
        $conv1 = $this->makeConv($this->sellerA, 'দাম কত?', 'facebook', $this->dressA->id, $cust, [], now(), $this->fbConnA);
        AiFollowUp::create([
            'business_id' => $this->sellerA->id, 'conversation_id' => $conv1->id, 'customer_id' => $cust->id,
            'channel' => 'facebook', 'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE,
            'idempotency_key' => 'cust-cap-1', 'scheduled_at' => now()->subDays(1),
            'sent_at' => now()->subDays(1), 'status' => AiFollowUp::STATUS_SENT,
        ]);

        // Second conversation for the SAME customer under Seller A -> suppressed!
        $conv2 = $this->makeConv($this->sellerA, 'অন্য ড্রেসের দাম কত?', 'facebook', $this->altA->id, $cust, [], now(), $this->fbConnA);
        $res = app(FollowUpSchedulerService::class)->scheduleForConversation($conv2, 1, now());

        $this->assertFalse($res['scheduled']);
        $this->assertSame('max_per_customer_limit_reached', $res['reason']);
    }

    // 26. Identical message suppression works.
    public function test_26_identical_message_body_is_suppressed(): void
    {
        Http::fake();
        $body = 'আসসালামু আলাইকুম। আগে যে কালো জর্জেট ড্রেস (১৮০০ টাকা) দেখেছিলেন, সেটি নিয়ে আরও কোনো তথ্য বা সাইজ জানতে চাইলে বলবেন।';
        $this->bindFakeLlm($body);

        $conv = $this->makeConv($this->sellerA, 'ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        // Existing AI message with identical body already sent in this conversation
        ChatMessage::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => $body,
            'status' => 'sent',
            'created_at' => now()->subMinutes(10),
        ]);

        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];
        $this->runFollowUpJob($fu);

        $this->assertSame(AiFollowUp::STATUS_SUPPRESSED, $fu->fresh()->status);
        $this->assertSame('identical_message_suppressed', $fu->fresh()->suppression_reason);
        Http::assertNothingSent();
    }

    // 27. Product and policy information is grounded in live seller DB data.
    public function test_27_product_and_policy_information_is_grounded(): void
    {
        $this->bindFakeLlm('', false); // verify deterministic grounded generator directly
        $conv = $this->makeConv($this->sellerA, 'ডেলিভারি চার্জ আর কালো জর্জেট ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];

        $gen = app(FollowUpMessageGenerator::class)->generate($fu, $conv, app(FollowUpSettingsService::class)->forBusiness($this->sellerA->id));
        $this->assertTrue($gen['ok']);
        $this->assertStringContainsString('কালো জর্জেট ড্রেস', (string) $gen['text']);
        $this->assertStringContainsString('১৮০০', (string) $gen['text']);
        $this->assertStringContainsString('৬০', (string) $gen['text']);
    }

    // 28. Fake scarcity, fake discounts, and invented claims are blocked.
    public function test_28_fake_scarcity_fake_discounts_and_invented_reviews_are_blocked(): void
    {
        $gen = app(FollowUpMessageGenerator::class);
        $liveFacts = [
            'product' => ['id' => $this->dressA->id, 'name' => $this->dressA->name, 'effective_price' => 1800, 'offer_active' => false, 'in_stock' => true, 'available_stock' => 10],
        ];
        $traces = [
            ['tool' => 'GetProductDetailsTool', 'ok' => true, 'result' => ['found' => true, 'id' => $this->dressA->id, 'effective_price' => 1800, 'available_stock' => 10]],
        ];

        $scarcity = $gen->validateCandidate($this->sellerA->id, 'মাত্র ১ পিস বাকি আছে, তাড়াতাড়ি নিন!', $liveFacts, $traces);
        $fakeDiscount = $gen->validateCandidate($this->sellerA->id, 'শুধু আজকের জন্য কালো জর্জেট ড্রেসে বিশেষ ছাড় দিচ্ছি!', $liveFacts, $traces);
        $fakeReview = $gen->validateCandidate($this->sellerA->id, 'সব কাস্টমার ৫ স্টার রিভিউ দিয়েছে, কালো জর্জেট ড্রেস ১৮০০ টাকা।', $liveFacts, $traces);
        $genericSpam = $gen->validateCandidate($this->sellerA->id, 'Are you still interested?', $liveFacts, $traces);

        $this->assertFalse($scarcity['passed']);
        $this->assertFalse($fakeDiscount['passed']);
        $this->assertFalse($fakeReview['passed']);
        $this->assertFalse($genericSpam['passed']);

        // When LLM outputs fake scarcity, generator rejects it and substitutes grounded safe continuation!
        $this->bindFakeLlm('মাত্র ১ পিস বাকি আছে, তাড়াতাড়ি অর্ডার করুন!');
        $conv = $this->makeConv($this->sellerA, 'কালো জর্জেট ড্রেস কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];
        $out = app(FollowUpMessageGenerator::class)->generate($fu, $conv, app(FollowUpSettingsService::class)->forBusiness($this->sellerA->id));

        $this->assertTrue($out['ok']);
        $this->assertSame('deterministic_grounded', $out['source']);
        $this->assertStringNotContainsString('মাত্র ১ পিস', (string) $out['text']);
    }

    // 29. Human handoff pauses/cancels pending follow-ups immediately.
    public function test_29_human_handoff_cancels_pending_followups_immediately(): void
    {
        $conv = $this->makeConv($this->sellerA, 'কালো ড্রেসের সাইজ আছে?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($conv, 1, now())['follow_up'];
        $this->assertSame(AiFollowUp::STATUS_PENDING, $fu->status);

        // Human handoff opened -> pending AI follow-up MUST be cancelled!
        app(HandoffService::class)->openOrTouch($conv, 'customer_requested', 'high', null, 'Customer requested human agent');

        $fresh = $fu->fresh();
        $this->assertSame(AiFollowUp::STATUS_CANCELLED, $fresh->status);
        $this->assertStringStartsWith('human_handoff_active', (string) $fresh->cancellation_reason);
    }

    // 30. Audit logs record scheduling, suppression, cancellation, and delivery outcomes.
    public function test_30_audit_logs_record_suppression_scheduling_and_cancellation_reasons(): void
    {
        // Trigger suppression on disabled Seller B
        $convB = $this->makeConv($this->sellerB, 'ঘড়ি কত?', 'facebook', $this->prodB->id, null, [], now());
        app(FollowUpSchedulerService::class)->scheduleForConversation($convB, 1, now());

        $suppLog = AiAuditLog::where('business_id', $this->sellerB->id)
            ->where('action', 'followup_suppressed')
            ->latest('id')
            ->first();
        $this->assertNotNull($suppLog);
        $this->assertSame('seller_followup_disabled', $suppLog->to_value);

        // Schedule & cancel on Seller A -> both audited!
        $convA = $this->makeConv($this->sellerA, 'ড্রেসটার দাম কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fu = app(FollowUpSchedulerService::class)->scheduleForConversation($convA, 1, now())['follow_up'];
        app(FollowUpSchedulerService::class)->cancelById($this->sellerA->id, $fu->id, 'audit_check_cancel');

        $this->assertTrue(AiAuditLog::where('business_id', $this->sellerA->id)->where('action', 'followup_scheduled')->where('target_id', $fu->id)->exists());
        $this->assertTrue(AiAuditLog::where('business_id', $this->sellerA->id)->where('action', 'followup_cancelled')->where('target_id', $fu->id)->exists());
    }

    // 31. Delivery receipt sync (`delivered` / `read`), draft-mode honesty, & Artisan command wiring.
    public function test_31_delivery_receipt_sync_draft_honesty_and_artisan_scheduler_command(): void
    {
        // Draft mode MUST record status=generated / delivery_status=draft_only and NEVER status=sent!
        SellerSetting::where('business_id', $this->sellerA->id)->update([
            'ai_mode' => 'draft',
            'channel_modes_json' => ['facebook' => 'draft'],
        ]);
        Http::fake();
        $convDraft = $this->makeConv($this->sellerA, 'কালো ড্রেস কত?', 'facebook', $this->dressA->id, null, [], now(), $this->fbConnA);
        $fuDraft = app(FollowUpSchedulerService::class)->scheduleForConversation($convDraft, 1, now())['follow_up'];
        $this->runFollowUpJob($fuDraft);

        $this->assertSame(AiFollowUp::STATUS_GENERATED, $fuDraft->fresh()->status);
        $this->assertSame(AiFollowUp::DELIVERY_DRAFT_ONLY, $fuDraft->fresh()->delivery_status);
        $this->assertNull($fuDraft->fresh()->sent_at);
        Http::assertNothingSent();

        // Provider delivery receipt upgrades status to `delivered` & delivery_status to `read` monotonically
        $fuDraft->update(['status' => AiFollowUp::STATUS_SENT, 'delivery_status' => AiFollowUp::DELIVERY_PROVIDER_ACCEPTED]);
        AiFollowUp::syncDeliveryReceipt($this->sellerA->id, (int) $fuDraft->fresh()->chat_message_id, AiFollowUp::DELIVERY_DELIVERED);
        $this->assertSame(AiFollowUp::STATUS_DELIVERED, $fuDraft->fresh()->status);
        $this->assertSame(AiFollowUp::DELIVERY_DELIVERED, $fuDraft->fresh()->delivery_status);

        AiFollowUp::syncDeliveryReceipt($this->sellerA->id, (int) $fuDraft->fresh()->chat_message_id, AiFollowUp::DELIVERY_READ);
        $this->assertSame(AiFollowUp::DELIVERY_READ, $fuDraft->fresh()->delivery_status);

        // Artisan command runs cleanly without error
        Queue::fake();
        $exitCode = Artisan::call('ai:process-followups');
        $this->assertSame(0, $exitCode);
    }
}
