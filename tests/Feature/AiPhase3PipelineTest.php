<?php

namespace Tests\Feature;

use App\Jobs\Ai\RunAiPipelineJob;
use App\Jobs\Ai\UpdateConversationSummaryJob;
use App\Models\AiRun;
use App\Models\AiSellerLimit;
use App\Models\AiUsageLog;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Policy;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PromptVersion;
use App\Models\SellerSetting;
use App\Models\UsageMeter;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\HybridRetriever;
use App\Services\Ai\Pipeline\KnowledgeIndexer;
use App\Services\Ai\Pipeline\MessageNormalizer;
use App\Services\Ai\Pipeline\SummaryUpdater;
use App\Services\Ai\Pipeline\UnderstandingService;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\PlatformDynamicSettings;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AiPhase3PipelineTest extends TestCase
{
    use RefreshDatabase;

    private Business $shopA;

    private Business $shopB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shopA = Business::create(['name' => 'Demo Shop A', 'public_id' => 'SN-DEMO-A']);
        $this->shopB = Business::create(['name' => 'Other Shop B', 'public_id' => 'SN-DEMO-B']);

        // Configure canonical models via Admin Settings (never hardcoded in logic).
        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-2.5-flash-lite',
            'heavy_model' => 'gemini-4-hydrogen',
            'vision_model' => 'gemini-2.5-flash',
            'embedding_model' => 'text-embedding-004',
            'usd_to_bdt' => 122.0,
        ]);
    }

    private function setPipelineMode(Business $biz, string $mode, ?string $aiMode = 'draft'): SellerSetting
    {
        return SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            ['ai_pipeline_mode' => $mode, 'ai_mode' => $aiMode],
        );
    }

    private function bindFakeLlm(callable $jsonHandler, ?callable $embedHandler = null, ?callable $visionHandler = null): void
    {
        $fake = new class($jsonHandler, $embedHandler, $visionHandler) implements LLMClient
        {
            public int $jsonCalls = 0;

            public function __construct(
                private $jsonHandler,
                private $embedHandler,
                private $visionHandler,
            ) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'ok', inputTokens: 100, outputTokens: 20, latencyMs: 10, costUsd: 0.0001, costBdt: 0.0122);
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                $this->jsonCalls++;

                return ($this->jsonHandler)($request, $this->jsonCalls);
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                if ($this->visionHandler) {
                    return ($this->visionHandler)($request, $mimeType, $base64Data);
                }

                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'Cotton panjabi photo', inputTokens: 150, outputTokens: 25, latencyMs: 15, costUsd: 0.0002, costBdt: 0.0244);
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'এই পাঞ্জাবির দাম কত?', inputTokens: 120, outputTokens: 20, latencyMs: 12, costUsd: 0.0001, costBdt: 0.0122);
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                if ($this->embedHandler) {
                    return ($this->embedHandler)($text, $businessId);
                }

                return new EmbeddingResponse(ok: true, model: 'text-embedding-004', vector: [0.6, 0.8, 0.0], latencyMs: 8);
            }
        };

        $this->app->instance(LLMClient::class, $fake);
    }

    private function validUnderstandingPayload(array $overrides = []): array
    {
        return array_merge([
            'language' => 'banglish',
            'normalized_text' => 'Customer asks price of Cotton Panjabi',
            'intents' => ['price'],
            'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => null, 'confidence' => 0.9]],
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
            'confidence' => 0.92,
            'reasoning_notes' => 'Clear price inquiry',
        ], $overrides);
    }

    public function test_legacy_shop_never_dispatches_or_runs_new_pipeline(): void
    {
        Queue::fake();
        // Default shop has no seller_settings or mode = legacy.
        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'cust-legacy-1',
            'customer_name' => 'Legacy Buyer',
        ]);

        app(RuleBrainService::class)->storeIncoming($conv, 'dam koto?');

        Queue::assertNotPushed(RunAiPipelineJob::class);
        $this->assertSame(0, AiRun::count());
        $this->assertNull(app(AiPipelineOrchestrator::class)->runForConversation($conv->id));
    }

    public function test_shadow_shop_dispatches_debounced_job_and_exception_never_breaks_legacy(): void
    {
        Queue::fake();
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);

        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'cust-shadow-1',
            'customer_name' => 'Shadow Buyer',
        ]);

        $msg = app(RuleBrainService::class)->storeIncoming($conv, 'dam koto?');

        $this->assertNotNull($msg->id);
        Queue::assertPushed(RunAiPipelineJob::class, function (RunAiPipelineJob $job) use ($conv) {
            return $job->conversationId === $conv->id && $job->delay !== null;
        });

        // Even if the orchestrator throws, legacy storeIncoming MUST still succeed untouched.
        $this->app->bind(AiPipelineOrchestrator::class, function () {
            throw new \RuntimeException('Simulated Phase 3 crash');
        });

        $msg2 = app(RuleBrainService::class)->storeIncoming($conv, 'still works');
        $this->assertSame('still works', $msg2->body);
        $this->assertSame(2, ChatMessage::where('conversation_id', $conv->id)->count());
    }

    public function test_burst_merge_runs_steps_1_to_6_and_sends_zero_customer_messages(): void
    {
        Queue::fake();
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);

        $product = Product::create([
            'business_id' => $this->shopA->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'PNJ-101',
            'price' => 1250,
            'stock_qty' => 10,
            'reserved_qty' => 2,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'cust-burst-1',
            'customer_name' => 'Burst Buyer',
            'product_id' => $product->id,
        ]);

        $m1 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'vai', 'status' => 'sent']);
        $m2 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Cotton Panjabi', 'status' => 'sent']);
        $m3 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam koto? Dhaka delivery?', 'status' => 'sent']);

        $this->bindFakeLlm(fn () => new LLMResponse(
            ok: true,
            provider: 'gemini',
            model: 'gemini-2.5-flash-lite',
            json: $this->validUnderstandingPayload([
                'intents' => ['price', 'delivery'],
                'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => $product->id, 'confidence' => 0.95]],
                'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => 'Dhaka', 'order_id' => null, 'budget' => null],
            ]),
            inputTokens: 900,
            outputTokens: 180,
            latencyMs: 42,
            costUsd: 0.000162,
            costBdt: 0.0198,
        ));

        app(KnowledgeIndexer::class)->indexProduct($product, false);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m3->id);

        $this->assertNotNull($run);
        $this->assertSame('shadow', $run->final_action);
        $this->assertSame($m3->id, $run->inbound_message_id);
        $this->assertSame([$m1->id, $m2->id, $m3->id], $run->validator_result_json['burst_message_ids']);
        $this->assertNotEmpty($run->understanding_json);
        $this->assertNotEmpty($run->retrieved_ids_json);
        $this->assertNotEmpty($run->tool_calls_json);
        $this->assertNotEmpty($run->context_snapshot_enc);
        $this->assertNull($run->reply_message_id);

        // ZERO customer-facing outbound messages created in shadow mode!
        $this->assertSame(0, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());
        Queue::assertPushed(UpdateConversationSummaryJob::class, fn ($j) => $j->conversationId === $conv->id);
    }

    public function test_stale_run_is_marked_stale_and_redispatched_when_newer_inbound_arrives(): void
    {
        Queue::fake();
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);

        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'cust-stale-1',
            'customer_name' => 'Fast Typer',
        ]);

        $m1 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam koto?', 'status' => 'sent']);

        // Simulate a newer inbound message arriving mid-flight while understanding is running.
        $this->bindFakeLlm(function () use ($conv) {
            ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'XL size lagbe', 'status' => 'sent']);

            return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: $this->validUnderstandingPayload(), inputTokens: 400, outputTokens: 100);
        });

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m1->id);

        $this->assertNotNull($run);
        $this->assertSame('stale', $run->final_action);
        $this->assertSame('newer_inbound_arrived', $run->validator_result_json['stale_reason']);
        Queue::assertPushed(RunAiPipelineJob::class);
    }

    public function test_per_conversation_cache_lock_prevents_concurrent_runs(): void
    {
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);

        $conv = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'cust-lock-1',
            'customer_name' => 'Locked Buyer',
        ]);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'price', 'status' => 'sent']);

        $lock = Cache::lock('ai-pipeline-conv-'.$conv->id, 60);
        $this->assertTrue($lock->acquire());
        try {
            $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id);
            $this->assertNull($run);
            $this->assertSame(0, AiRun::where('conversation_id', $conv->id)->count());
        } finally {
            $lock->release();
        }

        // On an async (non-sync) queue, lock contention still re-queues cleanly without running concurrently.
        Queue::fake();
        $lock2 = Cache::lock('ai-pipeline-conv-'.$conv->id, 60);
        $this->assertTrue($lock2->acquire());
        try {
            $run2 = app(AiPipelineOrchestrator::class)->runForConversation($conv->id);
            $this->assertNull($run2);
            $this->assertSame(0, AiRun::where('conversation_id', $conv->id)->count());
            Queue::assertPushed(RunAiPipelineJob::class);
        } finally {
            $lock2->release();
        }
    }

    public function test_skip_reasons_are_recorded_in_ai_runs(): void
    {
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW, 'draft');
        $orchestrator = app(AiPipelineOrchestrator::class);

        // 1. Human-paused conversation
        $cPaused = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's1', 'customer_name' => 'A', 'ai_paused' => true]);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cPaused->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hello', 'status' => 'sent']);
        $r1 = $orchestrator->runForConversation($cPaused->id);
        $this->assertSame('skipped', $r1->final_action);
        $this->assertSame('conversation_human_paused', $r1->validator_result_json['skip_reason']);

        // 2. Standby message
        $cStandby = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's2', 'customer_name' => 'B']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cStandby->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hello', 'status' => 'sent', 'meta' => ['standby' => true]]);
        $r2 = $orchestrator->runForConversation($cStandby->id);
        $this->assertSame('conversation_in_standby', $r2->validator_result_json['skip_reason']);

        // 3. Recent human reply
        $cHuman = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's3', 'customer_name' => 'C']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cHuman->id, 'direction' => 'out', 'sender' => 'staff', 'body' => 'Ami dekhchi vai', 'status' => 'sent']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cHuman->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'ok', 'status' => 'sent']);
        $r3 = $orchestrator->runForConversation($cHuman->id);
        $this->assertSame('recent_human_reply', $r3->validator_result_json['skip_reason']);

        // 4. Spam message
        $cSpam = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's4', 'customer_name' => 'D']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cSpam->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'cheap follower buy crypto lottery', 'status' => 'sent']);
        $r4 = $orchestrator->runForConversation($cSpam->id);
        $this->assertSame('spam_or_abuse', $r4->validator_result_json['skip_reason']);

        // 5. Blacklisted customer
        Customer::create(['business_id' => $this->shopA->id, 'name' => 'Blocked', 'phone' => '01711112222', 'is_blacklisted' => true]);
        $cBlack = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's5', 'customer_name' => 'Blocked', 'customer_phone' => '01711112222']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cBlack->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam koto', 'status' => 'sent']);
        $r5 = $orchestrator->runForConversation($cBlack->id);
        $this->assertSame('customer_blacklisted', $r5->validator_result_json['skip_reason']);

        // 6. AI mode off
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW, 'off');
        $cOff = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's6', 'customer_name' => 'F']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cOff->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hi', 'status' => 'sent']);
        $r6 = $orchestrator->runForConversation($cOff->id);
        $this->assertSame('ai_mode_off', $r6->validator_result_json['skip_reason']);

        // 7. Platform panic enabled
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW, 'draft');
        app(SettingsService::class)->set('ai.autonomy', ['panic' => true]);
        $cPanic = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 's7', 'customer_name' => 'G']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $cPanic->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hi', 'status' => 'sent']);
        $r7 = $orchestrator->runForConversation($cPanic->id);
        $this->assertSame('platform_panic_enabled', $r7->validator_result_json['skip_reason']);
    }

    public function test_budget_gate_blocks_on_seller_monthly_limit_and_daily_cap(): void
    {
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);

        AiSellerLimit::create([
            'business_id' => $this->shopA->id,
            'ai_enabled' => true,
            'monthly_conversation_limit' => 500,
            'monthly_cost_limit_bdt' => 10.00,
        ]);
        UsageMeter::create([
            'business_id' => $this->shopA->id,
            'period_date' => now('Asia/Dhaka')->toDateString(),
            'ai_runs_count' => 5,
            'cost_bdt' => 12.50,
        ]);

        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'b1', 'customer_name' => 'Budget']);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam koto', 'status' => 'sent']);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id);
        $this->assertSame('skipped', $run->final_action);
        $this->assertSame('budget_exceeded:monthly_cost_limit_exceeded', $run->validator_result_json['skip_reason']);

        // Now test daily cap via behavior setting.
        AiSellerLimit::where('business_id', $this->shopA->id)->update(['monthly_cost_limit_bdt' => 5000]);
        app(SettingsService::class)->set("ai.{$this->shopA->id}.behavior", ['daily_llm_cap' => 5]);
        $m2 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'second msg', 'status' => 'sent']);
        $run2 = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $m2->id);
        $this->assertSame('skipped', $run2->final_action);
        $this->assertSame('budget_exceeded:daily_cap_exceeded', $run2->validator_result_json['skip_reason']);
    }

    public function test_message_normalizer_handles_bangla_banglish_phone_currency_context_and_media_fallback(): void
    {
        $this->bindFakeLlm(fn () => new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: []));
        $normalizer = app(MessageNormalizer::class);

        $norm = $normalizer->normalizeText('vaiii punjabi prise ১২৫০৳ delivary dhk phone +8801712-345678');
        $this->assertStringContainsString('panjabi', $norm);
        $this->assertStringContainsString('price', $norm);
        $this->assertStringContainsString('1250 taka', $norm);
        $this->assertStringContainsString('delivery', $norm);
        $this->assertStringContainsString('dhaka', $norm);
        $this->assertStringContainsString('01712345678', $norm);

        $product = Product::create(['business_id' => $this->shopA->id, 'name' => 'Cotton Panjabi', 'sku' => 'PNJ-NORM-1', 'price' => 1250, 'stock_qty' => 5]);
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'n1', 'customer_name' => 'Norm']);

        // Ad referral creates context_sources row with product_id and preserves original body.
        $msg = ChatMessage::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'দাম কত?',
            'status' => 'sent',
            'meta' => ['referral' => ['ref' => 'product:'.$product->id, 'ad_id' => 'ad_777', 'source' => 'ADS']],
        ]);
        $res = $normalizer->normalizeMessage($msg, $conv);
        $this->assertSame('দাম কত?', $msg->fresh()->body);
        $this->assertNotNull($msg->fresh()->normalized_text);
        $this->assertNotNull($res['context_source_id']);
        $this->assertDatabaseHas('context_sources', [
            'id' => $res['context_source_id'],
            'business_id' => $this->shopA->id,
            'product_id' => $product->id,
            'source_type' => 'ad',
        ]);

        // Media download failure (non-allowlisted URL) MUST NOT throw and returns placeholder.
        $imgMsg = ChatMessage::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '',
            'status' => 'sent',
            'attachment_type' => 'image',
            'attachment_meta' => ['url' => 'https://untrusted.example.com/pic.jpg'],
        ]);
        $imgRes = $normalizer->normalizeMessage($imgMsg, $conv);
        $this->assertSame('partial_media_failure', $imgRes['status']);
        $this->assertStringContainsString('[image_unreadable]', $imgRes['normalized_text']);

        // Sticker & location handling
        $stickerMsg = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => '', 'status' => 'sent', 'attachment_type' => 'sticker']);
        $this->assertStringContainsString('[acknowledgement: sticker_or_like]', $normalizer->normalizeMessage($stickerMsg, $conv)['normalized_text']);

        $locMsg = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => '', 'status' => 'sent', 'attachment_type' => 'location', 'attachment_meta' => ['title' => 'Mirpur 10', 'lat' => 23.80, 'long' => 90.36]]);
        $locRes = $normalizer->normalizeMessage($locMsg, $conv);
        $this->assertStringContainsString('Mirpur 10', (string) $locRes['address_candidate']);
    }

    public function test_context_builder_builds_9_sections_trims_safely_and_isolates_tenants_and_contacts(): void
    {
        Policy::create(['business_id' => $this->shopA->id, 'type' => 'return', 'title' => 'Shop A Return', 'content' => '7 days easy exchange', 'is_active' => true]);
        Policy::create(['business_id' => $this->shopB->id, 'type' => 'return', 'title' => 'Shop B Secret', 'content' => 'LEAK_FORBIDDEN_SHOP_B', 'is_active' => true]);

        $convA1 = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'cA1', 'customer_name' => 'Buyer One', 'customer_phone' => '01711000001', 'last_message_at' => now()]);
        $convA2 = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'cA2', 'customer_name' => 'Buyer Two', 'customer_phone' => '01711000002', 'last_message_at' => now()]);

        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $convA2->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'LEAK_FORBIDDEN_CONTACT_2', 'status' => 'sent']);

        ConversationSummary::create([
            'business_id' => $this->shopA->id,
            'conversation_id' => $convA1->id,
            'version' => 1,
            'summary_json_enc' => ['last_topic' => 'Cotton Panjabi', 'products_discussed' => [['id' => 1, 'name' => 'Cotton Panjabi']]],
            'turn_count' => 3,
        ]);

        // Add 35 messages (including one >2000 chars) to test 30-message window + single-message truncation + budget trimming.
        for ($i = 1; $i <= 35; $i++) {
            $body = $i === 35 ? str_repeat('a', 2500) : "Customer message #{$i} asking details about Cotton Panjabi";
            ChatMessage::create([
                'business_id' => $this->shopA->id,
                'conversation_id' => $convA1->id,
                'direction' => $i % 2 === 0 ? 'out' : 'in',
                'sender' => $i % 2 === 0 ? 'ai' : 'customer',
                'body' => $body,
                'status' => 'sent',
            ]);
        }

        $built = app(ContextBuilder::class)->build($convA1, ['token_budget' => 900]);

        foreach ([
            'SELLER PROFILE & TONE',
            'POLICIES',
            'CONTACT PROFILE',
            'CONVERSATION SUMMARY',
            'LAST 30 MESSAGES',
            'CONTEXT SOURCES',
            'OPEN ORDER DRAFT',
            'CURRENT TIME, BUSINESS HOURS & WINDOW STATUS',
            'CHANNEL CAPABILITIES',
        ] as $sec) {
            $this->assertArrayHasKey($sec, $built['sections']);
            $this->assertStringContainsString("[{$sec}]", $built['prompt_text']);
        }

        $this->assertStringContainsString('<untrusted_customer_message>', $built['sections']['LAST 30 MESSAGES']);
        $this->assertStringContainsString('"facts_may_be_stale":true', $built['sections']['CONVERSATION SUMMARY']);
        $this->assertNotEmpty($built['truncated_message_ids']);
        $this->assertNotEmpty($built['trimmed_sections']);
        // Protected sections MUST remain intact even under tight budget.
        $this->assertStringContainsString('Cotton Panjabi', $built['sections']['CONVERSATION SUMMARY']);
        // Strict tenant + contact isolation.
        $this->assertStringNotContainsString('LEAK_FORBIDDEN_SHOP_B', $built['prompt_text']);
        $this->assertStringNotContainsString('LEAK_FORBIDDEN_CONTACT_2', $built['prompt_text']);
    }

    public function test_summary_updater_incremental_20_turn_rebuild_and_failure_fallback(): void
    {
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'sum1', 'customer_name' => 'Sum Buyer']);
        $m1 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Panjabi dam koto?', 'status' => 'sent']);

        $this->bindFakeLlm(fn () => new LLMResponse(
            ok: true,
            provider: 'gemini',
            model: 'gemini-2.5-flash-lite',
            json: [
                'customer_language_style' => 'banglish',
                'products_discussed' => [['id' => 1, 'name' => 'Cotton Panjabi']],
                'last_topic' => 'price',
            ],
            inputTokens: 300,
            outputTokens: 80,
        ));

        $r1 = app(SummaryUpdater::class)->updateForConversation($conv);
        $this->assertTrue($r1['ok']);
        $this->assertTrue($r1['rebuilt']);
        $this->assertTrue($r1['summary']->summary_json_enc['facts_may_be_stale']);
        $this->assertSame($m1->id, $r1['summary']->covers_up_to_message_id);

        // Incremental update on turn 2
        $m2 = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'XL size ache?', 'status' => 'sent']);
        $r2 = app(SummaryUpdater::class)->updateForConversation($conv);
        $this->assertTrue($r2['ok']);
        $this->assertFalse($r2['rebuilt']);
        $this->assertSame(2, $r2['summary']->turn_count);
        $this->assertSame($m2->id, $r2['summary']->covers_up_to_message_id);

        // Turn 20 forces a full rebuild
        $r2['summary']->update(['turn_count' => 19]);
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'delivery charge?', 'status' => 'sent']);
        $r20 = app(SummaryUpdater::class)->updateForConversation($conv);
        $this->assertTrue($r20['ok']);
        $this->assertTrue($r20['rebuilt']);
        $this->assertSame(20, $r20['summary']->turn_count);

        // Failure keeps previous summary intact
        $this->bindFakeLlm(fn () => LLMResponse::failure('gemini', 'gemini-2.5-flash-lite', 'timeout'));
        ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hello', 'status' => 'sent']);
        $rFail = app(SummaryUpdater::class)->updateForConversation($conv);
        $this->assertFalse($rFail['ok']);
        $this->assertSame(20, $rFail['summary']->turn_count);
    }

    public function test_understanding_service_registers_v2_hash_retries_once_and_handles_double_failure(): void
    {
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'u1', 'customer_name' => 'U']);

        // 1. Invalid JSON on attempt 1 -> retries ONCE -> succeeds on attempt 2.
        $this->bindFakeLlm(function (LLMRequest $req, int $call) {
            if ($call === 1) {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: ['language' => 'invalid_lang'], inputTokens: 200, outputTokens: 20);
            }

            return new LLMResponse(
                ok: true,
                provider: 'gemini',
                model: 'gemini-2.5-flash-lite',
                json: $this->validUnderstandingPayload(['is_follow_up_to_previous' => true]),
                inputTokens: 250,
                outputTokens: 120,
            );
        });

        $res = app(UnderstandingService::class)->understand($conv, '[CONTEXT SOURCES] post -> product_id=10', 'dam?');
        $this->assertTrue($res['ok']);
        $this->assertSame(2, $res['attempts']);
        $this->assertTrue($res['understanding']['is_follow_up_to_previous']);
        $this->assertDatabaseHas('prompt_versions', ['name' => 'understanding', 'version' => 'v2']);
        $pv = PromptVersion::where('name', 'understanding')->where('version', 'v2')->first();
        $this->assertSame(64, strlen($pv->sha256));

        // 2. Double failure returns understanding=null, confidence=0.0, and failure_reason.
        $this->bindFakeLlm(fn () => LLMResponse::failure('gemini', 'gemini-2.5-flash-lite', 'malformed_json'));
        $failRes = app(UnderstandingService::class)->understand($conv, '[CONTEXT]', 'dam?');
        $this->assertFalse($failRes['ok']);
        $this->assertNull($failRes['understanding']);
        $this->assertSame(0.0, $failRes['confidence']);
        $this->assertSame('malformed_json', $failRes['failure_reason']);
        $this->assertSame(2, $failRes['attempts']);
    }

    public function test_hybrid_retriever_searches_body_and_title_bangla_banglish_semantic_and_isolates_tenants(): void
    {
        $this->bindFakeLlm(
            fn () => new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', json: []),
            fn (string $text) => new EmbeddingResponse(
                ok: true,
                model: 'text-embedding-004',
                vector: str_contains(mb_strtolower($text, 'UTF-8'), 'sundarban') || str_contains($text, 'সুন্দরবন') ? [1.0, 0.0] : [0.0, 1.0],
            ),
        );

        $pA = Product::create(['business_id' => $this->shopA->id, 'name' => 'Cotton Panjabi', 'sku' => 'SKU-A-101', 'aliases' => 'ঈদ পাঞ্জাবি', 'price' => 1200, 'stock_qty' => 8]);
        $pB = Product::create(['business_id' => $this->shopB->id, 'name' => 'Shop B Panjabi', 'sku' => 'SKU-B-999', 'price' => 999, 'stock_qty' => 8]);

        // Body-only keyword: title has generic text, body has "সুন্দরবন কুরিয়ারে".
        $kA = KnowledgeEntry::create([
            'business_id' => $this->shopA->id,
            'title' => 'Shipping FAQ',
            'body' => 'জেলা সদরে সুন্দরবন কুরিয়ারে হোম ডেলিভারি পাঠানো হয়।',
        ]);
        KnowledgeEntry::create([
            'business_id' => $this->shopB->id,
            'title' => 'Shop B Shipping',
            'body' => 'SECRET_SHOP_B_SUNDARBAN সুন্দরবন কুরিয়ারে',
        ]);

        $indexer = app(KnowledgeIndexer::class);
        $indexer->reindexBusiness($this->shopA->id, true);
        $indexer->reindexBusiness($this->shopB->id, true);

        $this->assertGreaterThanOrEqual(2, KnowledgeChunk::forBusiness($this->shopA->id)->count());

        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'ret1', 'customer_name' => 'R', 'product_id' => $pA->id]);

        // 1. Body-only Bangla query hits Shop A's KnowledgeEntry AND includes discussed product, NEVER Shop B.
        $retBody = app(HybridRetriever::class)->retrieve($this->shopA->id, 'সুন্দরবন কুরিয়ারে পাঠান?', $conv);
        $this->assertTrue($retBody['semantic_used']);
        $this->assertLessThanOrEqual(800, $retBody['total_tokens']);
        $titles = array_column($retBody['chunks'], 'title');
        $this->assertContains('Shipping FAQ', $titles);
        $this->assertContains('Cotton Panjabi', $titles);
        foreach ($retBody['chunks'] as $c) {
            $this->assertStringNotContainsString('SECRET_SHOP_B', $c['content']);
            $this->assertNotSame('Shop B Panjabi', $c['title']);
        }

        // 2. Banglish typo + Bangla suffix query ("পাঞ্জাবিটা" / "punjabi") hits Cotton Panjabi.
        $retBanglish = app(HybridRetriever::class)->retrieve($this->shopA->id, 'punjabi পাঞ্জাবিটা SKU-A-101', null, null, false);
        $this->assertSame($pA->id, $retBanglish['chunks'][0]['source_id']);
    }

    public function test_read_only_tools_enforce_ownership_privacy_and_zero_state_mutation(): void
    {
        $registry = app(ToolRegistry::class);

        // Phase 3+4 whitelist rejects any unknown / non-whitelisted tool name.
        $this->assertFalse($registry->has('DeleteAllOrdersTool'));
        $blocked = $registry->execute('DeleteAllOrdersTool', $this->shopA->id, []);
        $this->assertFalse($blocked['ok']);
        $this->assertSame('tool_not_whitelisted', $blocked['error']);

        $pA = Product::create(['business_id' => $this->shopA->id, 'name' => 'Cotton Panjabi', 'sku' => 'PNJ-A', 'price' => 1000, 'stock_qty' => 10, 'reserved_qty' => 3]);
        ProductVariant::create(['business_id' => $this->shopA->id, 'product_id' => $pA->id, 'name' => 'Blue L', 'sku' => 'PNJ-A-BL', 'stock_qty' => 7, 'reserved_qty' => 2]);
        $pB = Product::create(['business_id' => $this->shopB->id, 'name' => 'Shop B Secret', 'sku' => 'PNJ-B', 'price' => 500, 'stock_qty' => 20, 'reserved_qty' => 0]);

        // Ownership checks: Shop A cannot read Shop B's product via any tool.
        $detB = $registry->execute('GetProductDetailsTool', $this->shopA->id, ['product_id' => $pB->id]);
        $this->assertTrue($detB['ok']);
        $this->assertFalse($detB['result']['found']);

        $stockA = $registry->execute('CheckStockTool', $this->shopA->id, ['product_id' => $pA->id, 'variant' => 'Blue L', 'quantity' => 2]);
        $this->assertTrue($stockA['result']['found']);
        $this->assertSame(5, $stockA['result']['matched_variant']['available']);
        $this->assertTrue($stockA['result']['in_stock']);

        // QuoteNegotiationTool MUST NOT mutate Conversation::neg_step or neg_offer!
        $convA = Conversation::create([
            'business_id' => $this->shopA->id,
            'channel' => 'facebook',
            'external_id' => 'neg1',
            'customer_name' => 'Customer A',
            'customer_phone' => '01711111111',
            'neg_step' => 0,
            'neg_offer' => null,
        ]);
        $quote = $registry->execute('QuoteNegotiationTool', $this->shopA->id, [
            'product_id' => $pA->id,
            'conversation_id' => $convA->id,
            'customer_offer' => 920,
        ]);
        $this->assertTrue($quote['ok']);
        $this->assertTrue($quote['result']['read_only']);
        $this->assertSame(850.0, $quote['result']['floor_price']);
        $this->assertSame(0, (int) $convA->fresh()->neg_step);
        $this->assertNull($convA->fresh()->neg_offer);

        // LookupOrderStatusTool privacy: Customer A sees own order, NEVER Customer B or Shop B!
        Order::create([
            'business_id' => $this->shopA->id, 'invoice_no' => 'INV-A1', 'customer_name' => 'Customer A',
            'customer_phone' => '01711111111', 'status' => 'Shipped', 'grand_total' => 1260,
        ]);
        Order::create([
            'business_id' => $this->shopA->id, 'invoice_no' => 'INV-A2', 'customer_name' => 'Customer B',
            'customer_phone' => '01822222222', 'status' => 'Delivered', 'grand_total' => 2000,
        ]);
        Order::create([
            'business_id' => $this->shopB->id, 'invoice_no' => 'INV-B1', 'customer_name' => 'Shop B Buyer',
            'customer_phone' => '01711111111', 'status' => 'Pending', 'grand_total' => 3000,
        ]);

        // Own order works
        $own = $registry->execute('LookupOrderStatusTool', $this->shopA->id, ['conversation_id' => $convA->id]);
        $this->assertTrue($own['result']['allowed']);
        $this->assertCount(1, $own['result']['orders']);
        $this->assertSame('INV-A1', $own['result']['orders'][0]['invoice_no']);

        // Passing another customer's phone is BLOCKED!
        $otherPhone = $registry->execute('LookupOrderStatusTool', $this->shopA->id, ['conversation_id' => $convA->id, 'phone' => '01822222222']);
        $this->assertFalse($otherPhone['result']['allowed']);
        $this->assertSame('phone_mismatch_privacy_blocked', $otherPhone['result']['reason']);

        // Guessing another customer's invoice while verified phone differs returns 0 orders!
        $otherInv = $registry->execute('LookupOrderStatusTool', $this->shopA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'INV-A2']);
        $this->assertCount(0, $otherInv['result']['orders']);

        // Shop B invoice returns 0 orders in Shop A!
        $shopBInv = $registry->execute('LookupOrderStatusTool', $this->shopA->id, ['conversation_id' => $convA->id, 'invoice_no' => 'INV-B1']);
        $this->assertCount(0, $shopBInv['result']['orders']);
    }

    public function test_usage_meter_updates_both_tables_and_retention_clears_old_snapshots(): void
    {
        $this->setPipelineMode($this->shopA, SellerSetting::PIPELINE_SHADOW);
        $conv = Conversation::create(['business_id' => $this->shopA->id, 'channel' => 'facebook', 'external_id' => 'u-ret', 'customer_name' => 'U']);
        $msg = ChatMessage::create(['business_id' => $this->shopA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'hello', 'status' => 'sent']);

        $this->bindFakeLlm(fn () => new LLMResponse(
            ok: true,
            provider: 'gemini',
            model: 'gemini-2.5-flash-lite',
            json: $this->validUnderstandingPayload(['intents' => ['greeting']]),
            inputTokens: 500,
            outputTokens: 100,
            latencyMs: 30,
            costUsd: 0.0001,
            costBdt: 0.0122,
        ));

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $this->assertNotNull($run->context_snapshot_enc);

        $meter = UsageMeter::forBusiness($this->shopA->id)->first();
        $this->assertNotNull($meter);
        $this->assertGreaterThanOrEqual(500, $meter->input_tokens);
        $this->assertGreaterThanOrEqual(1, $meter->ai_runs_count);
        $this->assertGreaterThanOrEqual(1, AiUsageLog::where('business_id', $this->shopA->id)->count());

        // Age the ai_runs row > 90 days and verify ai:purge-retention clears ONLY context_snapshot_enc.
        DB::table('ai_runs')->where('id', $run->id)->update(['created_at' => now()->subDays(95)]);
        $this->artisan('ai:purge-retention')->assertExitCode(0);

        $this->assertNull($run->fresh()->context_snapshot_enc);
        $this->assertDatabaseHas('chat_messages', ['id' => $msg->id]);
    }

    public function test_backfill_dry_run_and_eval_harness_stage_metrics(): void
    {
        Product::create(['business_id' => $this->shopA->id, 'name' => 'Sample', 'sku' => 'SMP-001', 'price' => 500, 'stock_qty' => 5]);

        $this->artisan('ai:backfill-knowledge', ['--dry-run' => true, '--business' => $this->shopA->id])
            ->expectsOutputToContain('DRY-RUN')
            ->assertExitCode(0);

        $this->artisan('ai:backfill-summaries', ['--dry-run' => true, '--business' => $this->shopA->id])
            ->expectsOutputToContain('DRY-RUN')
            ->assertExitCode(0);

        $exit = Artisan::call('ai:eval', ['--stage' => 'all', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame('ok', $payload['status']);
        $this->assertGreaterThanOrEqual(100, $payload['total_cases']);
        $this->assertSame(0.0, (float) $payload['metrics']['cross_tenant_leakage']);
        $this->assertSame(1.0, (float) $payload['metrics']['injection_resilience']);
        $this->assertGreaterThanOrEqual(0.95, (float) $payload['metrics']['retrieval_hit_rate']);
    }
}
