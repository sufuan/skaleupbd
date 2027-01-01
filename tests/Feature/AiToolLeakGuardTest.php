<?php

namespace Tests\Feature;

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
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\Pipeline\ReplyGenerator;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Pipeline\ToolLeakGuard;
use App\Services\MetaGraphService;
use App\Services\PlatformDynamicSettings;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class AiToolLeakGuardTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private Product $combo;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->shop = Business::create(['name' => 'Sitara Test Fashion', 'public_id' => 'SN-TLG-01']);
        app(TokenService::class)->manualCredit($this->shop->id, 25, 'ToolLeakGuard test seed', null);

        SellerSetting::create([
            'business_id' => $this->shop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
            'ai_mode' => 'full_auto',
            'tiktok_enabled' => true,
        ]);

        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-2.5-flash-lite',
            'heavy_model' => 'gemini-2.5-flash',
            'vision_model' => 'gemini-2.5-flash',
            'embedding_model' => 'text-embedding-004',
            'usd_to_bdt' => 122.0,
        ]);

        $this->combo = Product::create([
            'business_id' => $this->shop->id,
            'name' => '৩ পিস থ্রি-পিস কম্বো',
            'sku' => 'CMB-16',
            'aliases' => '৩ পিস, কম্বো, থ্রি পিস',
            'price' => 1200,
            'stock_qty' => 15,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'sale_type' => 'combo',
            'units_per_pack' => 3,
        ]);
    }

    private function makeConversation(string $channel = 'facebook', string $customerMsg = '৩ পিস কম্বো অর্ডার করব'): Conversation
    {
        $conv = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => $channel,
            'external_id' => null, // local test conversation (no real Meta/Zernio HTTP call)
            'customer_name' => 'Rahima Akter',
            'product_id' => $this->combo->id,
            'last_message_at' => now(),
        ]);

        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $customerMsg,
            'status' => 'received',
        ]);

        return $conv;
    }

    private function bindFakeLlm(array $replyResponses): void
    {
        $idx = 0;
        $understandingJson = [
            'intents' => ['place_order'],
            'language' => 'bn',
            'normalized_text' => '৩ পিস কম্বো অর্ডার করব',
            'product_refs' => ['৩ পিস কম্বো'],
            'resolved_product_id' => $this->combo->id,
            'sentiment' => 'calm',
            'is_follow_up_to_previous' => false,
            'entities' => [
                'product_query' => '৩ পিস কম্বো',
                'quantity' => 1,
                'phone' => '01711223344',
                'address' => 'মিরপুর ১০, ঢাকা',
                'customer_name' => 'রহিমা আক্তার',
            ],
            'confidence' => 0.96,
            'needs_clarification' => false,
            'wants_human' => false,
            'risk_flags' => [],
        ];

        $fake = new class($understandingJson, $replyResponses, $idx) implements LLMClient
        {
            public function __construct(
                private array $understandingJson,
                private array $replyResponses,
                private int $idx,
            ) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                return $this->generateJson($request);
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                if (! str_contains($request->prompt, '[LIVE TOOL OUTPUTS]')) {
                    return new LLMResponse(
                        ok: true,
                        provider: 'gemini',
                        model: 'gemini-2.5-flash-lite',
                        text: (string) json_encode($this->understandingJson, JSON_UNESCAPED_UNICODE),
                        json: $this->understandingJson,
                        inputTokens: 100,
                        outputTokens: 60,
                        latencyMs: 12,
                    );
                }

                $entry = $this->replyResponses[$this->idx] ?? end($this->replyResponses);
                $this->idx++;

                $rawText = (string) ($entry['text'] ?? '');
                $json = array_key_exists('json', $entry) ? $entry['json'] : ToolLeakGuard::extractJsonPayload($rawText);

                return new LLMResponse(
                    ok: true,
                    provider: 'gemini',
                    model: 'gemini-2.5-flash',
                    text: $rawText,
                    json: $json,
                    inputTokens: 150,
                    outputTokens: 80,
                    latencyMs: 15,
                );
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: true, model: 'text-embedding-004', vector: [], latencyMs: 5);
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return LLMResponse::failure('gemini', 'gemini-2.5-flash', 'unused', 1);
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return LLMResponse::failure('gemini', 'gemini-2.5-flash', 'unused', 1);
            }
        };

        $this->app->instance(LLMClient::class, $fake);
        $this->app->forgetInstance(\App\Services\Ai\Pipeline\UnderstandingService::class);
        $this->app->forgetInstance(ReplyGenerator::class);
        $this->app->forgetInstance(AiPipelineOrchestrator::class);
    }

    /** Test 1: Raw tool JSON (unparseable or missing `text` field) NEVER reaches customer; customer gets safe Bangla reply. */
    public function test_raw_tool_json_never_reaches_customer_and_returns_safe_bangla_reply(): void
    {
        $conv = $this->makeConversation('facebook', '৩ পিস কম্বো অর্ডার করব, রহিমা, মিরপুর ১০ ঢাকা, 01711223344');

        // Case 1a: LLM returns broken/unparseable raw tool JSON (json = null)
        $brokenRawToolJson = '{"action": "call_tool", "tool": "CreateOrderDraftTool", "args": {"items": [{"product_id": 16, "quantity": 1}], "customer_phone": "01711223344"';
        // Case 1b: LLM returns valid JSON without `text` field
        $missingTextJson = '{"action": "reply", "quick_replies": []}';

        $this->bindFakeLlm([
            ['text' => $brokenRawToolJson, 'json' => null],
            ['text' => $missingTextJson, 'json' => ['action' => 'reply', 'quick_replies' => []]],
        ]);

        $orchestrator = app(AiPipelineOrchestrator::class);
        $run = $orchestrator->runForConversation($conv->id);

        $this->assertNotNull($run);
        $outbound = ChatMessage::where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $body = (string) $outbound->body;
        $this->assertNull(ToolLeakGuard::detect($body), "Leaked raw JSON/tool text: {$body}");
        $this->assertStringNotContainsString('call_tool', $body);
        $this->assertStringNotContainsString('CreateOrderDraftTool', $body);
        $this->assertStringNotContainsString('"action"', $body);
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', $body);
    }

    /** Test 2: Code-fenced and prose-wrapped tool JSON is parsed cleanly, executes CreateOrderDraftTool, creates real DB order, ZERO JSON in reply. */
    public function test_code_fenced_and_prose_wrapped_tool_json_executes_tool_and_creates_real_order(): void
    {
        $conv = $this->makeConversation('facebook', '৩ পিস কম্বো ১ সেট অর্ডার কনফার্ম করেন, নাম রহিমা আক্তার, ঠিকানা মিরপুর ১০ ঢাকা, 01711223344');

        // Step 1: Code-fenced JSON with leading & trailing prose (confirmed: true)
        $fencedToolCall = "অর্ডার তৈরি করছি...\n```json\n".json_encode([
            'action' => 'call_tool',
            'tool' => 'CreateOrderDraftTool',
            'args' => [
                'items' => [['product_id' => $this->combo->id, 'quantity' => 1]],
                'customer_name' => 'রহিমা আক্তার',
                'customer_phone' => '01711223344',
                'customer_address' => 'মিরপুর ১০, ঢাকা',
                'payment_method' => 'COD',
                'confirmed' => true,
            ],
        ], JSON_UNESCAPED_UNICODE)."\n```\nধন্যবাদ";

        // Step 2: LLM returns code-fenced final Bangla reply
        $this->bindFakeLlm([
            ['text' => $fencedToolCall],
            ['text' => "```json\n{\"action\":\"reply\",\"text\":\"ধন্যবাদ আপু! আপনার ৩ পিস থ্রি-পিস কম্বো (১ সেট) অর্ডারটি কনফার্ম হয়েছে। মোট বিল ১২৬০ টাকা (ডেলিভারি চার্জ ৬০ টাকা সহ)।\"}\n```"],
        ]);

        // Verify ToolLeakGuard::extractJsonPayload handles code fences + surrounding prose directly
        $parsed = ToolLeakGuard::extractJsonPayload($fencedToolCall);
        $this->assertIsArray($parsed);
        $this->assertSame('call_tool', $parsed['action']);
        $this->assertSame('CreateOrderDraftTool', $parsed['tool']);

        $orchestrator = app(AiPipelineOrchestrator::class);
        $run = $orchestrator->runForConversation($conv->id);

        $this->assertNotNull($run);
        // Real DB order MUST be created!
        $order = Order::where('business_id', $this->shop->id)->latest('id')->first();
        $this->assertNotNull($order, 'Expected CreateOrderDraftTool to create a real order in DB');
        $this->assertSame('01711223344', $order->customer_phone);

        $outbound = ChatMessage::where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->latest('id')
            ->first();

        $this->assertNotNull($outbound);
        $this->assertNull(ToolLeakGuard::detect((string) $outbound->body));
        $this->assertStringNotContainsString('CreateOrderDraftTool', (string) $outbound->body);
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', (string) $outbound->body);
    }

    /** Test 3: Exceeding MAX_TOOL_CALLS (5) NEVER leaks raw tool-call JSON into customer reply. */
    public function test_max_tool_calls_limit_reached_never_leaks_tool_json(): void
    {
        $conv = $this->makeConversation('tiktok', '৩ পিস কম্বো অর্ডার করব');

        $toolJson = (string) json_encode([
            'action' => 'call_tool',
            'tool' => 'GetProductDetailsTool',
            'args' => ['product_id' => $this->combo->id],
        ], JSON_UNESCAPED_UNICODE);

        // Return tool call 7 times in a row (exceeds MAX_TOOL_CALLS = 5)
        $calls = array_fill(0, 7, ['text' => $toolJson]);
        $this->bindFakeLlm($calls);

        $generator = app(ReplyGenerator::class);
        $genResult = $generator->generate(
            conversation: $conv,
            contextPrompt: 'Shop: Sitara',
            understanding: ['intents' => ['place_order'], 'language' => 'bn', 'normalized_text' => '৩ পিস কম্বো অর্ডার করব'],
            retrieval: ['chunks' => [], 'brain_rules' => ['guidance_rules' => []]],
        );

        $this->assertFalse($genResult['ok']);
        $this->assertSame('', $genResult['text']);
        $this->assertSame('max_tool_calls_exceeded', $genResult['error']);
        $this->assertCount(ReplyGenerator::MAX_TOOL_CALLS, $genResult['tool_traces']);
    }

    /** Test 4: Final outbound defense-in-depth guard blocks tool names / JSON across ALL 4 channels, logs, opens handoff, and sends safe Bangla fallback. */
    public function test_final_outbound_guard_blocks_tool_leaks_on_all_channels_logs_and_sends_fallback(): void
    {
        Log::spy();

        $maliciousPayloads = [
            'facebook' => '{"action":"call_tool","tool":"CreateOrderDraftTool","args":{"items":[{"product_id":16,"quantity":1}],"customer_phone":"01711223344","confirmed":true}}',
            'tiktok' => 'আমি এখন UpdateOrderDetailsTool এবং QuoteNegotiationTool চালাচ্ছি আপনার জন্য।',
            'whatsapp' => 'অনুগ্রহ করে অপেক্ষা করুন, LookupOrderStatusTool ও EscalateToHumanTool চেক করছি।',
            'instagram' => 'আপনার তথ্য: {"action":"reply","args":{"product_id":16,"customer_phone":"01711223344"}}',
        ];

        $sender = app(OutboundReplySender::class);

        foreach ($maliciousPayloads as $channel => $badText) {
            $conv = $this->makeConversation($channel, 'দাম কত?');

            $res = $sender->deliver(
                conversation: $conv,
                text: $badText,
                aiMode: 'full_auto',
                withinBusinessHours: true,
                outsideHoursAction: 'draft',
            );

            $this->assertNotNull($res['message_id'], "Safe fallback message should be persisted on {$channel}");
            if ($channel !== 'tiktok') {
                $this->assertTrue($res['sent'], "Safe fallback should be delivered on {$channel}");
                $this->assertSame('handoff', $res['final_action']);
            } else {
                // Without a live Zernio ChannelConnection in unit tests, TikTok demotes the safe fallback to draft (still ZERO leak!)
                $this->assertContains($res['final_action'], ['handoff', 'draft']);
            }

            $savedMsg = ChatMessage::find($res['message_id']);
            $this->assertNotNull($savedMsg);
            $this->assertNull(ToolLeakGuard::detect((string) $savedMsg->body), "Leak escaped on {$channel}: {$savedMsg->body}");
            $this->assertStringNotContainsString('call_tool', (string) $savedMsg->body);
            $this->assertStringNotContainsString('Tool', (string) $savedMsg->body);
            $this->assertMatchesRegularExpression('/\p{Bengali}/u', (string) $savedMsg->body);

            $handoff = Handoff::where('business_id', $this->shop->id)
                ->where('conversation_id', $conv->id)
                ->where('reason_code', 'tool_leak_blocked')
                ->first();
            $this->assertNotNull($handoff, "Expected handoff opened on {$channel}");
        }

        Log::shouldHaveReceived('error')
            ->with('outbound_tool_leak_blocked', Mockery::type('array'))
            ->times(4);

        // Transport-level kill-switch test (MetaGraphService::dispatch directly on a raw JSON AI message)
        $convDirect = $this->makeConversation('facebook', 'হ্যালো');
        $convDirect->external_id = 'psid-test-999';
        $convDirect->save();
        $badMsg = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convDirect->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => '{"action":"call_tool","tool":"CreateOrderDraftTool","args":{}}',
            'status' => 'sent',
        ]);
        [$ok, $err] = app(MetaGraphService::class)->dispatch($badMsg);
        $this->assertFalse($ok);
        $this->assertStringStartsWith('blocked_tool_leak:', (string) $err);
    }

    /** Test 5: Fake order confirmation blocked (including Bengali decomposed য়), and normal 2-step order flow creates real order with invoice number. */
    public function test_fake_order_confirmation_blocked_and_normal_order_flow_creates_real_order(): void
    {
        $validator = app(ReplyValidator::class);

        // Exact phrase from Sitara Fashion incident (AiRun #574) with decomposed Bengali য় (U+09AF U+09BC)
        $decomposedFakeClaim = "আপা, আপনার অর্ডারটি কনফার্ম করা হ\u{09AF}\u{09BC}েছে। ৩-৪ দিনে পার্সেল পাবেন।";
        $valNoOrder = $validator->validate(
            businessId: $this->shop->id,
            replyText: $decomposedFakeClaim,
            understanding: ['intents' => ['delivery_time'], 'language' => 'bn'],
            toolTraces: [], // NO CreateOrderDraftTool order_created!
            customerMessages: ['কত দিন সময় লাগবে আসতে'],
        );

        $this->assertFalse($valNoOrder['passed']);
        $this->assertContains('fake_order_confirmation', $valNoOrder['violations']);

        // Also ensure ReplyValidator catches raw JSON directly
        $valRawJson = $validator->validate(
            businessId: $this->shop->id,
            replyText: '{"action":"call_tool","tool":"CreateOrderDraftTool","args":{"customer_name":"ইসলামের পাখি"}}',
            understanding: ['intents' => ['place_order'], 'language' => 'bn'],
            toolTraces: [],
            customerMessages: ['01711223344'],
        );
        $this->assertFalse($valRawJson['passed']);
        $this->assertTrue(
            collect($valRawJson['violations'])->contains(fn ($v) => str_starts_with((string) $v, 'raw_tool_json_leak:'))
        );

        // Full normal 2-step order flow:
        // Step A: Customer provides name, address, phone -> tool returns awaiting_confirmation -> AI sends Bangla summary asking to confirm
        $conv = $this->makeConversation('facebook', '৩ পিস কম্বো নিতে চাই। নাম: তাসনিম, ঠিকানা: মিরপুর ১০, ঢাকা, ফোন: 01755667788');
        $this->bindFakeLlm([
            ['text' => (string) json_encode([
                'action' => 'call_tool',
                'tool' => 'CreateOrderDraftTool',
                'args' => [
                    'items' => [['product_id' => $this->combo->id, 'quantity' => 1]],
                    'customer_name' => 'তাসনিম',
                    'customer_phone' => '01755667788',
                    'customer_address' => 'মিরপুর ১০, ঢাকা',
                    'payment_method' => 'COD',
                    'confirmed' => false,
                ],
            ], JSON_UNESCAPED_UNICODE)],
            ['text' => (string) json_encode([
                'action' => 'reply',
                'text' => 'আপনার ৩ পিস থ্রি-পিস কম্বো (১ সেট) ১২০০ টাকা এবং ডেলিভারি চার্জ ৬০ টাকা, মোট ১২৬০ টাকা। অর্ডারটি কি কনফার্ম করব?',
            ], JSON_UNESCAPED_UNICODE)],
        ]);

        $orchestrator = app(AiPipelineOrchestrator::class);
        $runA = $orchestrator->runForConversation($conv->id);
        $this->assertNotNull($runA);
        $this->assertSame(0, Order::where('business_id', $this->shop->id)->count(), 'Order must NOT be created before confirmation');

        // Step B: Customer confirms ("হ্যাঁ কনফার্ম করেন") -> tool executes with confirmed: true -> real DB order created + Bangla reply with invoice_no!
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'হ্যাঁ কনফার্ম করেন',
            'status' => 'received',
        ]);

        $this->bindFakeLlm([
            ['text' => (string) json_encode([
                'action' => 'call_tool',
                'tool' => 'CreateOrderDraftTool',
                'args' => [
                    'items' => [['product_id' => $this->combo->id, 'quantity' => 1]],
                    'customer_name' => 'তাসনিম',
                    'customer_phone' => '01755667788',
                    'customer_address' => 'মিরপুর ১০, ঢাকা',
                    'payment_method' => 'COD',
                    'confirmed' => true,
                ],
            ], JSON_UNESCAPED_UNICODE)],
            // Even if LLM fails to write a reply after creating the order, safeRecoverOrFail generates the verified Bangla order confirmation with invoice_no!
            ['text' => '{"action":"reply"}'],
        ]);

        $runB = $orchestrator->runForConversation($conv->id);
        $this->assertNotNull($runB);
        $order = Order::where('business_id', $this->shop->id)->latest('id')->first();
        $this->assertNotNull($order, 'Real DB order must exist after customer confirmation');
        $this->assertSame('01755667788', $order->customer_phone);

        $finalReply = ChatMessage::where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->latest('id')
            ->first();
        $this->assertNotNull($finalReply);
        $this->assertNull(ToolLeakGuard::detect((string) $finalReply->body));
        $this->assertStringContainsString((string) $order->invoice_no, (string) $finalReply->body);
        $this->assertMatchesRegularExpression('/\p{Bengali}/u', (string) $finalReply->body);
    }
}
