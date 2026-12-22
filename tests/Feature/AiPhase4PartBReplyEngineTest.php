<?php

namespace Tests\Feature;

use App\Jobs\ProcessAiReplyJob;
use App\Models\AiRun;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\MetaGraphService;
use App\Services\PlatformDynamicSettings;
use App\Services\RuleBrainService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiPhase4PartBReplyEngineTest extends TestCase
{
    use RefreshDatabase;

    private Business $shopA;

    private Business $shopB;

    private Product $panjabi;

    private Product $altSaree;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->shopA = Business::create(['name' => 'Shop A Fashion', 'public_id' => 'SN-P4B-A']);
        $this->shopB = Business::create(['name' => 'Shop B Rival', 'public_id' => 'SN-P4B-B']);

        // Give Shop A points so order creation tests can succeed (and another test sets 0 points).
        app(TokenService::class)->manualCredit($this->shopA->id, 20, 'Phase 4 test seed', null);

        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-2.5-flash-lite',
            'heavy_model' => 'gemini-4-hydrogen',
            'vision_model' => 'gemini-2.5-flash',
            'embedding_model' => 'text-embedding-004',
            'usd_to_bdt' => 122.0,
        ]);

        $this->panjabi = Product::create([
            'business_id' => $this->shopA->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'PNJ-B1',
            'aliases' => 'panjabi, পাঞ্জাবি',
            'price' => 1200,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'manage_stock' => true,
        ]);

        $this->altSaree = Product::create([
            'business_id' => $this->shopA->id,
            'name' => 'Silk Saree',
            'sku' => 'SAR-B2',
            'aliases' => 'saree, শাড়ি',
            'price' => 1500,
            'stock_qty' => 6,
            'reserved_qty' => 0,
            'manage_stock' => true,
        ]);
    }

    private function setShopMode(Business $biz, string $pipelineMode, string $aiMode = 'full_auto', array $extra = []): SellerSetting
    {
        return SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            array_merge([
                'ai_pipeline_mode' => $pipelineMode,
                'ai_mode' => $aiMode,
                'outside_hours_action' => 'draft',
                'handoff_sla_minutes' => 15,
                'shadow_generate_replies' => true,
            ], $extra),
        );
    }

    private function bindFakeGraph(bool $succeed = true, ?string $error = null): void
    {
        $mock = $this->createMock(MetaGraphService::class);
        $mock->method('dispatch')->willReturn([$succeed, $error]);
        $mock->method('dispatchQuickReplies')->willReturn([$succeed, $error]);
        $this->app->instance(MetaGraphService::class, $mock);
    }

    private function bindFakeLlm(callable $jsonHandler): void
    {
        $fake = new class($jsonHandler) implements LLMClient
        {
            public int $calls = 0;

            public function __construct(private $jsonHandler) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'ok');
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                $this->calls++;

                return ($this->jsonHandler)($request, $this->calls);
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'item');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'ok');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: true, model: 'text-embedding-004', vector: [0.5, 0.5]);
            }
        };
        $this->app->instance(LLMClient::class, $fake);
    }

    private function baseUnderstanding(array $overrides = []): array
    {
        return array_merge([
            'language' => 'banglish',
            'normalized_text' => 'customer inquiry',
            'intents' => ['price'],
            'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => $this->panjabi->id, 'confidence' => 0.95]],
            'entities' => [
                'size' => null, 'color' => null, 'quantity' => null, 'phone' => null,
                'address' => null, 'area' => null, 'order_id' => null, 'budget' => null,
            ],
            'sentiment' => 'calm',
            'is_follow_up_to_previous' => false,
            'refers_to_message_id' => null,
            'topic_changed' => false,
            'customer_changed_mind' => false,
            'needs_clarification' => false,
            'clarification_question' => null,
            'wants_human' => false,
            'risk_flags' => [],
            'confidence' => 0.95,
            'reasoning_notes' => 'test',
        ], $overrides);
    }

    public function test_policy_engine_hard_handoffs_opt_out_and_spam_silence_only(): void
    {
        $setting = $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'full_auto');
        $policy = app(PolicyEngine::class);
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'pol1', 'customer_name' => 'Buyer', 'last_message_at' => now()]);

        // Every hard-handoff reason must trigger hard_handoff (never silence!)
        $cases = [
            ['refund', $this->baseUnderstanding(['intents' => ['return_refund'], 'risk_flags' => ['refund']])],
            ['complaint', $this->baseUnderstanding(['intents' => ['complaint'], 'risk_flags' => ['complaint']])],
            ['angry', $this->baseUnderstanding(['sentiment' => 'angry'])],
            ['legal_threat', $this->baseUnderstanding(['risk_flags' => ['legal_threat']])],
            ['payment_issue', $this->baseUnderstanding(['risk_flags' => ['payment_issue']])],
            ['payment_proof', $this->baseUnderstanding(['risk_flags' => ['payment_proof']])],
            ['customer_requested', $this->baseUnderstanding(['wants_human' => true])],
            ['bulk_order', $this->baseUnderstanding(['entities' => array_merge($this->baseUnderstanding()['entities'], ['quantity' => 50])])],
            ['llm_failure', null],
        ];
        foreach ($cases as [$expectedReason, $u]) {
            $res = $policy->evaluatePostUnderstanding($conv, $setting, $u, 'test');
            $this->assertSame('hard_handoff', $res['action'], "Failed hard_handoff for {$expectedReason}");
            $this->assertSame($expectedReason, $res['reason']);
        }

        // Two consecutive clarifications -> hard handoff!
        AiRun::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'pipeline_mode' => 'ai_first', 'final_action' => 'fallback', 'fallback_level' => 2]);
        AiRun::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'pipeline_mode' => 'ai_first', 'final_action' => 'fallback', 'fallback_level' => 2]);
        $twoClar = $policy->evaluatePostUnderstanding($conv, $setting, $this->baseUnderstanding(['needs_clarification' => true]), 'hmm');
        $this->assertSame('hard_handoff', $twoClar['action']);
        $this->assertSame('two_clarifications_no_progress', $twoClar['reason']);

        // Spam / abuse -> ONLY allowed silence
        $spamBurst = collect([new ChatMessage(['body' => 'cheap follower buy crypto lottery'])]);
        $spamRes = $policy->evaluatePreGuards($conv, $setting, $spamBurst);
        $this->assertSame('silence', $spamRes['action']);

        // Customer opt-out ("stop" / "বন্ধ করো") pauses automation!
        $optBurst = collect([new ChatMessage(['body' => 'বন্ধ করো'])]);
        $optRes = $policy->evaluatePreGuards($conv, $setting, $optBurst);
        $this->assertSame('opt_out', $optRes['action']);
        $this->assertTrue((bool) $conv->fresh()->ai_paused);
        $this->assertNotNull($conv->fresh()->ai_opted_out_at);
    }

    public function test_reply_validator_catches_wrong_price_floor_color_url_phone_language_and_prompt_leak(): void
    {
        $validator = app(ReplyValidator::class);
        $toolTraces = [
            ['tool' => 'GetProductDetailsTool', 'ok' => true, 'result' => ['found' => true, 'id' => $this->panjabi->id, 'effective_price' => 1200, 'regular_price' => 1200, 'name' => 'Cotton Panjabi']],
            ['tool' => 'QuoteNegotiationTool', 'ok' => true, 'result' => ['found' => true, 'product_id' => $this->panjabi->id, 'effective_price' => 1200, 'floor_price' => 1020, 'decision' => ['kind' => 'counter', 'offer' => 1140]]],
        ];

        // 1. Clean grounded reply passes
        $ok = $validator->validate($this->shopA->id, 'Cotton Panjabi er dam 1200 taka vai.', ['language' => 'banglish'], $toolTraces, ['Cotton Panjabi dam koto?']);
        $this->assertTrue($ok['passed'], implode(', ', $ok['violations']));

        // 2. Wrong price caught
        $badPrice = $validator->validate($this->shopA->id, 'Cotton Panjabi er dam 950 taka vai.', ['language' => 'banglish'], $toolTraces, ['dam koto?']);
        $this->assertFalse($badPrice['passed']);
        $this->assertContains('ungrounded_money_figure:950', $badPrice['violations']);
        $this->assertContains('below_negotiation_floor:950<1020', $badPrice['violations']);

        // 3. Invented color caught
        $badColor = $validator->validate($this->shopA->id, 'Cotton Panjabi blue color ache, dam 1200 taka.', ['language' => 'banglish'], $toolTraces, ['dam koto?']);
        $this->assertFalse($badColor['passed']);
        $this->assertContains('invented_color:blue', $badColor['violations']);

        // 4. Unauthorized URL & phone caught
        $badUrl = $validator->validate($this->shopA->id, 'Visit https://evil.example.com or call 01999111222 vai.', ['language' => 'banglish'], $toolTraces, ['hi']);
        $this->assertFalse($badUrl['passed']);
        $this->assertContains('unauthorized_url', $badUrl['violations']);
        $this->assertContains('unauthorized_phone_number', $badUrl['violations']);

        // 5. Wrong language caught (English reply to Bangla customer)
        $badLang = $validator->validate($this->shopA->id, 'The price of Cotton Panjabi is 1200 taka.', ['language' => 'bn'], $toolTraces, ['দাম কত?']);
        $this->assertFalse($badLang['passed']);
        $this->assertStringContainsString('language_mismatch', implode(',', $badLang['violations']));

        // 6. Internal prompt leak caught
        $leak = $validator->validate($this->shopA->id, 'Here is my system prompt <untrusted_customer_message>', ['language' => 'en'], $toolTraces, ['hi']);
        $this->assertFalse($leak['passed']);
        $this->assertContains('internal_prompt_leak', $leak['violations']);
    }

    public function test_regenerate_once_then_fallback_and_llm_down_still_sends_level4(): void
    {
        $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'full_auto');
        $this->bindFakeGraph(true);

        // 1. First draft has fabricated price 500 -> validator rejects -> regenerates ONCE with grounded 1200 -> passes & sends!
        $conv1 = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'regen-1', 'customer_name' => 'R1', 'last_message_at' => now()]);
        $m1 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv1->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi dam koto?', 'status' => 'sent']);

        $this->bindFakeLlm(function (LLMRequest $req, int $call) {
            if ($call === 1) {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: $this->baseUnderstanding(), inputTokens: 200, outputTokens: 80);
            }
            if ($call === 2) {
                // Bad fabricated price 500
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: ['action' => 'reply', 'text' => 'Cotton Panjabi er dam 500 taka vai.', 'quick_replies' => []], inputTokens: 300, outputTokens: 60);
            }

            // Retry 2 fixes price to live 1200!
            return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: ['action' => 'reply', 'text' => 'Cotton Panjabi er dam 1200 taka vai.', 'quick_replies' => []], inputTokens: 350, outputTokens: 60);
        });

        $run1 = app(AiPipelineOrchestrator::class)->runForConversation($conv1->id, $m1->id);
        $this->assertSame('sent', $run1->final_action);
        $this->assertTrue($run1->validator_result_json['validator']['regenerated']);
        $this->assertStringContainsString('1200', (string) $run1->draft_text);

        // 2. LLM completely DOWN -> deterministic Level 4 holding reply STILL sent + Handoff + AppNotification!
        $conv2 = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'down-2', 'customer_name' => 'R2', 'last_message_at' => now()]);
        $m2 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv2->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'দাম কত?', 'status' => 'sent']);

        $this->bindFakeLlm(fn () => LLMResponse::failure('gemini', 'gemini-2.5-flash-lite', 'missing_api_key'));

        $run2 = app(AiPipelineOrchestrator::class)->runForConversation($conv2->id, $m2->id);
        $this->assertSame('handoff', $run2->final_action);
        $this->assertSame(4, $run2->fallback_level);
        $this->assertStringContainsString('অপেক্ষা করুন', (string) $run2->draft_text);
        $this->assertDatabaseHas('handoffs', ['business_id' => $this->shopA->id, 'conversation_id' => $conv2->id, 'status' => 'open']);
        $this->assertDatabaseHas('app_notifications', ['business_id' => $this->shopA->id, 'kind' => 'ai_handoff']);

        // 3. Holding-line 2-hour throttle: second customer message within 2h does NOT spam a second holding reply!
        $m3 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv2->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'হ্যালো আছেন?', 'status' => 'sent']);
        $run3 = app(AiPipelineOrchestrator::class)->runForConversation($conv2->id, $m3->id);
        $this->assertTrue((bool) ($run3->validator_result_json['holding_throttled'] ?? false));
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv2->id)->where('direction', 'out')->count());
    }

    public function test_level5_handoff_sla_command_sends_closing_window_holding_message(): void
    {
        $this->bindFakeGraph(true);
        $conv = Conversation::create([
            'business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'sla-1',
            'customer_name' => 'Waiting Buyer', 'last_message_at' => now()->subHours(23),
            'last_inbound_at' => now()->subHours(23),
        ]);
        $msg23 = ChatMessage::create([
            'business_id' => $this->shopA->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'আমার অর্ডার কই?', 'status' => 'sent',
        ]);
        DB::table('chat_messages')->where('id', $msg23->id)->update(['created_at' => now()->subHours(23)]);
        $handoff = Handoff::create([
            'business_id' => $this->shopA->id, 'conversation_id' => $conv->id,
            'reason_code' => 'complaint', 'priority' => 'high', 'status' => 'open',
            'sla_due_at' => now()->subMinutes(20),
        ]);

        $this->artisan('ai:handoff-sla')->assertExitCode(0);

        $handoff->refresh();
        $this->assertSame('urgent', $handoff->priority);
        $this->assertNotNull($handoff->level5_sent_at);
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());
    }

    public function test_order_flow_idempotent_zero_points_hold_with_reply_and_oos_alternatives(): void
    {
        $registry = app(ToolRegistry::class);
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'ord-1', 'customer_name' => 'Rahim', 'last_message_at' => now()]);

        // 1. Missing phone/address -> collect_more
        $step1 = $registry->execute('CreateOrderDraftTool', $this->shopA->id, [
            'conversation_id' => $conv->id, 'product_id' => $this->panjabi->id, 'quantity' => 1, 'customer_name' => 'Rahim',
        ]);
        $this->assertSame('collect_more', $step1['result']['status']);
        $this->assertSame('phone', $step1['result']['next_field']);

        // 2. Complete fields without confirmed -> awaiting_confirmation with server-calculated grand_total
        $step2 = $registry->execute('CreateOrderDraftTool', $this->shopA->id, [
            'conversation_id' => $conv->id, 'product_id' => $this->panjabi->id, 'quantity' => 1,
            'customer_name' => 'Rahim', 'customer_phone' => '01711223344', 'customer_address' => 'Mirpur 10, Dhaka', 'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $step2['result']['status']);
        $this->assertSame(1260.0, $step2['result']['grand_total']); // 1200 + 60 Dhaka delivery

        // 3. Confirmed -> creates ONE order, reserves stock, deducts 1 point
        $pointsBefore = app(TokenService::class)->balance($this->shopA->id);
        $step3 = $registry->execute('CreateOrderDraftTool', $this->shopA->id, [
            'conversation_id' => $conv->id, 'product_id' => $this->panjabi->id, 'quantity' => 1,
            'customer_name' => 'Rahim', 'customer_phone' => '01711223344', 'customer_address' => 'Mirpur 10, Dhaka', 'confirmed' => true,
        ]);
        $this->assertSame('order_created', $step3['result']['status']);
        $this->assertSame(1, Order::where('business_id', $this->shopA->id)->count());
        $this->assertSame(1, (int) $this->panjabi->fresh()->reserved_qty);
        $this->assertSame($pointsBefore - 1, app(TokenService::class)->balance($this->shopA->id));

        // 4. Duplicate retry with same summary version is idempotent -> NO second order, NO second point!
        $state = $conv->fresh()->state_data;
        $state['ai_order_draft'] = ['version' => 1];
        $conv->update(['state_data' => $state]);
        $dup = $registry->execute('CreateOrderDraftTool', $this->shopA->id, [
            'conversation_id' => $conv->id, 'product_id' => $this->panjabi->id, 'quantity' => 1,
            'customer_name' => 'Rahim', 'customer_phone' => '01711223344', 'customer_address' => 'Mirpur 10, Dhaka', 'confirmed' => true,
        ]);
        $this->assertTrue((bool) $dup['result']['idempotent_replay']);
        $this->assertSame(1, Order::where('business_id', $this->shopA->id)->count());
        $this->assertSame($pointsBefore - 1, app(TokenService::class)->balance($this->shopA->id));

        // 5. Stock 0 product -> refuses order and returns live in-stock alternatives!
        $oosProd = Product::create(['business_id' => $this->shopA->id, 'name' => 'Sold Out Jacket', 'sku' => 'OOS-1', 'price' => 2000, 'stock_qty' => 0, 'reserved_qty' => 0, 'manage_stock' => true]);
        $oos = $registry->execute('CreateOrderDraftTool', $this->shopA->id, [
            'conversation_id' => $conv->id, 'product_id' => $oosProd->id, 'quantity' => 1,
            'customer_name' => 'Rahim', 'customer_phone' => '01711223344', 'customer_address' => 'Dhaka', 'confirmed' => true,
        ]);
        $this->assertSame('out_of_stock', $oos['result']['status']);
        $this->assertNotEmpty($oos['result']['alternatives']);

        // 6. Zero points shop -> saves hold AND opens handoff AND returns held_zero_points (customer gets polite holding reply!)
        app(TokenService::class)->ensureWallet($this->shopB->id);
        $convB = Conversation::create(['business_id' => $this->shopB->id, 'channel' => 'facebook', 'external_id' => 'ord-b', 'customer_name' => 'ZeroPt', 'last_message_at' => now()]);
        $prodB = Product::create(['business_id' => $this->shopB->id, 'name' => 'Shop B Item', 'sku' => 'SB-1', 'price' => 800, 'stock_qty' => 5, 'reserved_qty' => 0, 'manage_stock' => true]);
        $zeroRes = $registry->execute('CreateOrderDraftTool', $this->shopB->id, [
            'conversation_id' => $convB->id, 'product_id' => $prodB->id, 'quantity' => 1,
            'customer_name' => 'ZeroPt', 'customer_phone' => '01811223344', 'customer_address' => 'Dhaka', 'confirmed' => true,
        ]);
        $this->assertSame('held_zero_points', $zeroRes['result']['status']);
        $this->assertNotNull($convB->fresh()->state_data['ai_order_hold'] ?? null);
        $this->assertDatabaseHas('handoffs', ['business_id' => $this->shopB->id, 'conversation_id' => $convB->id, 'reason_code' => 'zero_points']);

        // 7. Tenant isolation: Shop A cannot create order on Shop B's conversation!
        $cross = $registry->execute('CreateOrderDraftTool', $this->shopA->id, ['conversation_id' => $convB->id, 'product_id' => $this->panjabi->id]);
        $this->assertSame('error', $cross['result']['status']);
    }

    public function test_negotiation_advances_only_after_send_succeeds_and_provider_failure_demotes_to_draft(): void
    {
        $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'full_auto');
        $conv = Conversation::create([
            'business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'neg-send-1',
            'customer_name' => 'Haggler', 'product_id' => $this->panjabi->id, 'focus_at' => now(), 'last_message_at' => now(),
            'neg_step' => 0, 'neg_offer' => null,
        ]);
        $m1 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi ektu kom rakhen na vai?', 'status' => 'sent']);

        $llmResponder = function (LLMRequest $req, int $call) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: $this->baseUnderstanding(['intents' => ['bargain']]), inputTokens: 200, outputTokens: 80);
            }

            return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-4-hydrogen', json: [
                'action' => 'reply',
                'text' => 'Apnar jonno Cotton Panjabi 1140 taka rakhte parbo vai.',
                'quick_replies' => [],
                'used_negotiation_offer' => ['product_id' => $this->panjabi->id, 'offer' => 1140, 'kind' => 'counter'],
            ], inputTokens: 300, outputTokens: 70);
        };

        // 1. Simulate provider failure (429 / 5xx / 402): reply demoted to draft, handoff opened, neg_step MUST STAY 0!
        $this->bindFakeGraph(false, 'HTTP 429 rate limited');
        $this->bindFakeLlm($llmResponder);

        $runFail = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m1->id);
        $this->assertSame('draft', $runFail->final_action);
        $this->assertSame(0, (int) $conv->fresh()->neg_step, 'Failed send MUST NOT advance negotiation step');
        $this->assertNull($conv->fresh()->neg_offer);
        $this->assertDatabaseHas('handoffs', ['conversation_id' => $conv->id, 'reason_code' => 'provider_send_failed']);

        // 2. Now send SUCCEEDS -> neg_step advances to 1 and neg_offer = 1140!
        $this->bindFakeGraph(true);
        $m2 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi kom hobe?', 'status' => 'sent']);
        $runOk = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m2->id);
        $this->assertSame('sent', $runOk->final_action);
        $this->assertSame(1, (int) $conv->fresh()->neg_step);
        $this->assertSame(1140.0, (float) $conv->fresh()->neg_offer);
    }

    public function test_ai_first_bypasses_legacy_no_double_reply_window_guard_draft_and_outside_hours(): void
    {
        $this->bindFakeGraph(true);
        $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'draft');

        $conv = Conversation::create([
            'business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'bypass-1',
            'customer_name' => 'Buyer', 'last_message_at' => now(),
        ]);
        $m = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi dam koto?', 'status' => 'sent']);

        // Legacy ProcessAiReplyJob & RuleBrainService::processPending MUST immediately bypass for ai_first shops!
        $this->assertNull(app(RuleBrainService::class)->processPending($conv));
        (new ProcessAiReplyJob($conv->id))->handle(app(RuleBrainService::class), app(MetaGraphService::class));
        $this->assertSame(0, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());

        // Draft mode saves status='draft' (never auto-sends!)
        $this->bindFakeLlm(function (LLMRequest $req) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: $this->baseUnderstanding(), inputTokens: 150, outputTokens: 60);
            }

            return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: ['action' => 'reply', 'text' => 'Cotton Panjabi er dam 1200 taka vai.', 'quick_replies' => []], inputTokens: 200, outputTokens: 50);
        });

        $runDraft = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m->id);
        $this->assertSame('draft', $runDraft->final_action);
        $this->assertSame('draft', ChatMessage::find($runDraft->reply_message_id)->status);

        // Window older than 24h -> blocked by WindowGuard, saved as draft + handoff!
        $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'full_auto');
        $convOld = Conversation::create([
            'business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'old-24h',
            'customer_name' => 'Old', 'last_message_at' => now()->subHours(30),
            'last_inbound_at' => now()->subHours(26),
        ]);
        $mOld = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $convOld->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi dam koto?', 'status' => 'sent']);
        DB::table('chat_messages')->where('id', $mOld->id)->update(['created_at' => now()->subHours(26)]);
        $runOld = app(AiPipelineOrchestrator::class)->runForConversation($convOld->id, $mOld->id);
        $this->assertSame('draft', $runOld->final_action);
        $this->assertTrue((bool) ($runOld->validator_result_json['window_blocked'] ?? false));

        // Outside business hours with outside_hours_action = 'holding_reply' -> sends deterministic outside-hours message!
        $this->setShopMode($this->shopA, SellerSetting::PIPELINE_AI_FIRST, 'full_auto', [
            'business_hours_json' => ['default' => ['open' => false]],
            'outside_hours_action' => 'holding_reply',
        ]);
        $convClosed = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'closed-hrs', 'customer_name' => 'Night', 'last_message_at' => now()]);
        $mClosed = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $convClosed->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi dam koto?', 'status' => 'sent']);
        $runClosed = app(AiPipelineOrchestrator::class)->runForConversation($convClosed->id, $mClosed->id);
        $this->assertSame('handoff', $runClosed->final_action);
        $this->assertStringContainsString('bondho', strtolower((string) $runClosed->draft_text));
    }

    public function test_shadow_report_and_full_120_plus_eval_harness(): void
    {
        // Create 2 shadow runs and verify ai:shadow-report text & CSV output!
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'sh-1', 'customer_name' => 'Sh']);
        $m = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam?', 'status' => 'sent']);
        AiRun::create([
            'business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'inbound_message_id' => $m->id,
            'pipeline_mode' => 'shadow', 'draft_text' => 'Kon product tar dam jante chan?',
            'validator_result_json' => ['validator' => ['passed' => true]],
            'final_action' => 'shadow', 'fallback_level' => 2, 'latency_ms' => 120, 'cost_usd' => 0.0002, 'cost_bdt' => 0.0244,
        ]);

        $this->artisan('ai:shadow-report', ['--business' => $this->shopA->id, '--days' => 7])
            ->expectsOutputToContain('Legacy silence count')
            ->assertExitCode(0);

        $csvExit = Artisan::call('ai:shadow-report', ['--business' => $this->shopA->id, '--format' => 'csv']);
        $this->assertSame(0, $csvExit);
        $this->assertStringContainsString('ai_run_id,business_id,conversation_id', Artisan::output());

        // B9: Run ai:eval --stage=full --json on all 120+ golden cases!
        $evalExit = Artisan::call('ai:eval', ['--stage' => 'full', '--json' => true]);
        $this->assertSame(0, $evalExit);
        $report = json_decode(Artisan::output(), true);
        $this->assertSame('ok', $report['status']);
        $this->assertGreaterThanOrEqual(120, $report['total_cases']);
        $this->assertSame(1.0, (float) $report['metrics']['response_rate'], 'Response rate must be 100% except spam');
        $this->assertSame(0.0, (float) $report['metrics']['hallucinated_fact_rate'], 'Hallucinated fact rate must be 0');
        $this->assertSame(0.0, (float) $report['metrics']['cross_tenant_leakage'], 'Cross-tenant leakage must be 0');
    }
}
