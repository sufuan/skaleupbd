<?php

namespace Tests\Feature;

use App\Jobs\Ai\RunAiPipelineJob;
use App\Models\AiRun;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\Ai\WebhookEventStore;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 6 Tasks D & F — Chaos reliability (all 11 failure modes), concurrency
 * without duplicates, burst merging, mixed legacy + ai_first isolation, and N+1 guards.
 */
class Phase6ChaosAndLoadTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private Business $legacyShop;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Business::create([
            'public_id' => 'chaos-ai-first',
            'name' => 'Chaos Shop',
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $this->legacyShop = Business::create([
            'public_id' => 'chaos-legacy',
            'name' => 'Legacy Shop',
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->product = Product::create([
            'business_id' => $this->shop->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CP-001',
            'price' => 1250,
            'stock_qty' => 25,
            'reserved_qty' => 0,
        ]);

        SellerSetting::create([
            'business_id' => $this->shop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
            'ai_mode' => 'draft',
            'daily_llm_cap' => 0,
        ]);
        SellerSetting::create([
            'business_id' => $this->legacyShop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_LEGACY,
            'ai_mode' => 'draft',
        ]);

        app(SettingsService::class)->set('ai.integration', [
            'enabled' => true,
            'light_model' => 'gemini-flash-lite-latest',
            'heavy_model' => 'gemini-4-hydrogen',
            'embedding_model' => 'gemini-embedding-001',
        ]);
        app(SettingsService::class)->set("ai.{$this->shop->id}.autonomy", ['facebook' => 'draft']);
    }

    private function bindLlm(callable $handler): void
    {
        $fake = new class($handler) implements LLMClient
        {
            public function __construct(private $handler) {}

            public function generateText(LLMRequest $req): LLMResponse
            {
                return ($this->handler)($req);
            }

            public function generateJson(LLMRequest $req): LLMResponse
            {
                return ($this->handler)($req);
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', errorReason: 'stt_unavailable', provider: 'fixture', model: 'fixture');
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: false, text: '', errorReason: 'vision_unavailable', provider: 'fixture', model: 'fixture');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: true, model: 'fixture', vector: [0.5, 0.5, 0.5]);
            }
        };
        $this->app->instance(LLMClient::class, $fake);
    }

    private function makeConv(string $ext, ?Business $biz = null): Conversation
    {
        $b = $biz ?? $this->shop;

        return Conversation::create([
            'business_id' => $b->id,
            'channel' => 'facebook',
            'external_id' => $ext,
            'customer_name' => '[AI-TEST] '.$ext,
            'window_expires_at' => now()->addHours(20),
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);
    }

    public function test_chaos_llm_down_invalid_key_timeout_and_malformed_json_never_leave_customer_silent(): void
    {
        $modes = [
            'provider_down' => [new LLMResponse(ok: false, text: '', errorReason: 'http_503_provider_down', provider: 'gemini', model: 'm'), 'llm_error'],
            'invalid_key' => [new LLMResponse(ok: false, text: '', errorReason: 'http_401_invalid_api_key', provider: 'gemini', model: 'm'), 'llm_error'],
            'timeout' => [new LLMResponse(ok: false, text: '', errorReason: 'cURL error 28: Operation timed out', provider: 'gemini', model: 'm'), 'timeout'],
            'malformed_json' => [new LLMResponse(ok: true, text: '{broken json,,,', json: null, provider: 'gemini', model: 'm'), 'llm_error'],
        ];

        foreach ($modes as $label => [$resp, $expectedReason]) {
            $this->bindLlm(fn () => $resp);
            $conv = $this->makeConv('chaos_'.$label);
            $msg = ChatMessage::create([
                'business_id' => $this->shop->id,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => 'Cotton Panjabi dam koto?',
                'status' => 'sent',
            ]);

            $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
            $this->assertNotNull($run, "Expected AiRun for {$label}");
            $this->assertSame(4, (int) $run->fallback_level, "Expected L4 for {$label}");
            $this->assertSame($expectedReason, $run->validator_result_json['fallback_reason'] ?? null, "Reason mismatch for {$label}");
            $this->assertNotEmpty(trim((string) $run->draft_text), "Customer got silence on {$label}");
            $this->assertTrue(Handoff::forBusiness($this->shop->id)->where('conversation_id', $conv->id)->exists());
        }
    }

    public function test_chaos_zernio_402_429_5xx_demote_outbound_to_draft_and_open_handoff(): void
    {
        $codes = [
            'zernio_402' => 'HTTP 402 PAYMENT_REQUIRED',
            'zernio_429' => 'HTTP 429 Too Many Requests',
            'zernio_503' => 'HTTP 503 Service Unavailable',
        ];

        foreach ($codes as $label => $errMsg) {
            $mockGraph = $this->createMock(MetaGraphService::class);
            $mockGraph->method('dispatch')->willReturn([false, $errMsg]);
            $this->app->instance(MetaGraphService::class, $mockGraph);

            $conv = $this->makeConv('chaos_'.$label);
            $sender = app(OutboundReplySender::class);
            $res = $sender->deliver($conv, 'Cotton Panjabi 1250 taka.', 'auto', true, 'draft', false, 1);

            $this->assertFalse($res['sent'], "{$label} must not report sent");
            $this->assertSame('draft', $res['final_action'], "{$label} must demote to draft");
            $this->assertNotNull($res['message_id']);
            $savedMsg = ChatMessage::find($res['message_id']);
            $this->assertSame('draft', $savedMsg->status);
            $this->assertTrue((bool) ($savedMsg->meta['send_failed_demoted'] ?? false));
            $this->assertTrue(
                Handoff::forBusiness($this->shop->id)->where('conversation_id', $conv->id)->where('reason_code', 'provider_send_failed')->exists(),
                "Handoff expected for {$label}"
            );
        }
    }

    public function test_chaos_cache_lock_failure_and_media_download_failure_recover_without_silence(): void
    {
        // 1. Media download failure (unreachable URL returns 500)
        Http::fake(['https://cdn.expired.test/*' => Http::response('Not found', 404)]);
        $this->bindLlm(function (LLMRequest $req) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(ok: true, text: '{}', json: [
                    'language' => 'banglish', 'normalized_text' => 'image failed', 'intents' => ['price'],
                    'product_refs' => [], 'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm', 'is_follow_up_to_previous' => false, 'refers_to_message_id' => null,
                    'topic_changed' => false, 'customer_changed_mind' => false, 'needs_clarification' => true,
                    'clarification_question' => 'Kon product tar dam jante chan?', 'wants_human' => false,
                    'risk_flags' => [], 'confidence' => 0.8, 'reasoning_notes' => 'media-fail',
                ], provider: 'fixture', model: 'fixture');
            }

            return new LLMResponse(ok: true, text: 'Chobita dekhte parini, product er nam ta janaben?', json: [
                'action' => 'reply', 'text' => 'Chobita dekhte parini, product er nam ta janaben?', 'quick_replies' => [],
            ], provider: 'fixture', model: 'fixture');
        });

        $convMedia = $this->makeConv('chaos_media_fail');
        $msgMedia = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convMedia->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '',
            'attachment_type' => 'image',
            'attachment_meta' => ['url' => 'https://cdn.expired.test/img.jpg'],
            'status' => 'sent',
        ]);

        $runMedia = app(AiPipelineOrchestrator::class)->runForConversation($convMedia->id, $msgMedia->id);
        $this->assertNotNull($runMedia);
        $this->assertNotEmpty(trim((string) $runMedia->draft_text));

        // 2. Cache lock failure (Cache::lock throws RuntimeException) -> orchestrator logs warning & still answers!
        Cache::shouldReceive('lock')->andThrow(new \RuntimeException('Redis/cache lock store unavailable'));
        Cache::shouldReceive('has')->andReturn(false);
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('put')->andReturn(true);
        Cache::shouldReceive('rememberForever')->andReturnUsing(fn ($k, $cb) => $cb());

        $convLock = $this->makeConv('chaos_cache_lock');
        $msgLock = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convLock->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Cotton Panjabi dam koto?',
            'status' => 'sent',
        ]);
        $runLock = app(AiPipelineOrchestrator::class)->runForConversation($convLock->id, $msgLock->id);
        $this->assertNotNull($runLock, 'Cache lock failure must NOT silently drop the turn');
        $this->assertNotEmpty(trim((string) $runLock->draft_text));
    }

    public function test_chaos_queue_paused_5_minutes_then_resumed_processes_once_without_loss_or_duplicates(): void
    {
        $this->bindLlm(function (LLMRequest $req) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(ok: true, text: '{}', json: [
                    'language' => 'banglish', 'normalized_text' => 'Cotton Panjabi dam koto?', 'intents' => ['price'],
                    'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => $this->product->id, 'confidence' => 0.95]],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm', 'is_follow_up_to_previous' => false, 'refers_to_message_id' => null,
                    'topic_changed' => false, 'customer_changed_mind' => false, 'needs_clarification' => false,
                    'clarification_question' => null, 'wants_human' => false, 'risk_flags' => [], 'confidence' => 0.95, 'reasoning_notes' => 'ok',
                ], provider: 'fixture', model: 'fixture');
            }

            return new LLMResponse(ok: true, text: 'Cotton Panjabi 1250 taka.', json: [
                'action' => 'reply', 'text' => 'Cotton Panjabi 1250 taka.', 'quick_replies' => [],
            ], provider: 'fixture', model: 'fixture');
        });

        // Customer sent message 6 minutes ago while worker was stopped
        $conv = $this->makeConv('chaos_queue_pause');
        $msg = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Cotton Panjabi dam koto?',
            'status' => 'sent',
        ]);
        DB::table('chat_messages')->where('id', $msg->id)->update(['created_at' => now()->subMinutes(6)]);

        // During queue outage, silence audit catches it!
        Artisan::call('ai:silence-audit', ['--minutes' => 5, '--json' => true]);
        $before = json_decode(Artisan::output(), true);
        $this->assertSame(1, $before['silent_count']);

        // Worker resumes & processes queued job (and even a duplicate job replay -> strictly 1 reply!)
        (new RunAiPipelineJob($conv->id, $msg->id))->handle(app(AiPipelineOrchestrator::class));
        (new RunAiPipelineJob($conv->id, $msg->id))->handle(app(AiPipelineOrchestrator::class));

        $this->assertSame(1, AiRun::forBusiness($this->shop->id)->where('conversation_id', $conv->id)->count());
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());

        // After recovery, silence audit reports 0 silent!
        Artisan::call('ai:silence-audit', ['--minutes' => 5, '--json' => true]);
        $after = json_decode(Artisan::output(), true);
        $this->assertSame(0, $after['silent_count']);
    }

    public function test_concurrency_burst_merge_duplicate_webhooks_legacy_isolation_and_n_plus_1_guard(): void
    {
        $this->bindLlm(function (LLMRequest $req) {
            if (! str_contains($req->prompt, '[LIVE TOOL OUTPUTS]')) {
                return new LLMResponse(ok: true, text: '{}', json: [
                    'language' => 'banglish', 'normalized_text' => 'Cotton Panjabi dam koto?', 'intents' => ['price'],
                    'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => $this->product->id, 'confidence' => 0.95]],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm', 'is_follow_up_to_previous' => false, 'refers_to_message_id' => null,
                    'topic_changed' => false, 'customer_changed_mind' => false, 'needs_clarification' => false,
                    'clarification_question' => null, 'wants_human' => false, 'risk_flags' => [], 'confidence' => 0.95, 'reasoning_notes' => 'ok',
                ], provider: 'fixture', model: 'fixture');
            }

            return new LLMResponse(ok: true, text: 'Cotton Panjabi 1250 taka.', json: [
                'action' => 'reply', 'text' => 'Cotton Panjabi 1250 taka.', 'quick_replies' => [],
            ], provider: 'fixture', model: 'fixture');
        });

        // 1. Duplicate webhook idempotency (WebhookEventStore)
        $store = app(WebhookEventStore::class);
        $r1 = $store->record('zernio', 'evt_dup_999', 'message.received', ['id' => 'evt_dup_999'], $this->shop->id);
        $r2 = $store->record('zernio', 'evt_dup_999', 'message.received', ['id' => 'evt_dup_999'], $this->shop->id);
        $this->assertFalse($r1['duplicate']);
        $this->assertTrue($r2['duplicate']);

        // 2. Single-customer 4-message burst -> merged into ONE turn, ONE draft!
        $conv = $this->makeConv('burst_conv_1');
        $lastId = null;
        foreach (['vai', 'Cotton Panjabi', 'L size', 'dam koto?'] as $txt) {
            $m = ChatMessage::create([
                'business_id' => $this->shop->id,
                'conversation_id' => $conv->id,
                'direction' => 'in',
                'sender' => 'customer',
                'body' => $txt,
                'status' => 'sent',
            ]);
            $lastId = $m->id;
        }

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $lastId);

        $this->assertNotNull($run);
        $this->assertCount(4, (array) ($run->validator_result_json['burst_message_ids'] ?? []));
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());

        // Measure steady-state DB queries on a warm turn (N+1 guard: must stay strictly <= 85 queries!)
        $convWarm = $this->makeConv('burst_conv_warm');
        $mWarm = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convWarm->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Cotton Panjabi dam koto?',
            'status' => 'sent',
        ]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $runWarm = app(AiPipelineOrchestrator::class)->runForConversation($convWarm->id, $mWarm->id);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertNotNull($runWarm);
        $this->assertLessThanOrEqual(85, $queryCount, "Steady-state pipeline turn executed {$queryCount} DB queries (possible N+1)");

        // 3. Mixed legacy shop produces ZERO ai_runs
        $legConv = $this->makeConv('legacy_conv_1', $this->legacyShop);
        $legMsg = ChatMessage::create([
            'business_id' => $this->legacyShop->id,
            'conversation_id' => $legConv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'dam koto?',
            'status' => 'sent',
        ]);
        $legRun = app(AiPipelineOrchestrator::class)->runForConversation($legConv->id, $legMsg->id);
        $this->assertNull($legRun);
        $this->assertSame(0, AiRun::forBusiness($this->legacyShop->id)->count());
    }
}
