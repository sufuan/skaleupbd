<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\EntityEvidenceVerifier;
use App\Services\Ai\Pipeline\KnowledgeIndexer;
use App\Services\Ai\Pipeline\LanguageDetector;
use App\Services\Ai\Pipeline\ProductResolver;
use App\Services\PlatformDynamicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 4 Part A — Exact 8 Shadow-Test Regression Suite.
 *
 * Reproduces the Demo Shop catalog (Cotton Panjabi ids 1 & 2, Silk id 3) and
 * asserts every Part A correction: deterministic ProductResolver (typo/Bangla/
 * ambiguity/focus override), LanguageDetector, EntityEvidenceVerifier, voice
 * failure honesty, image hashing + no-guess clarification, and post-DM mapping.
 */
class AiPhase4PartARegressionTest extends TestCase
{
    use RefreshDatabase;

    private Business $demoShop;

    private Product $panjabi1;

    private Product $panjabi2;

    private Product $silk3;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->demoShop = Business::create(['name' => 'Demo Shop', 'public_id' => 'SN-DEMO-P4']);
        SellerSetting::updateOrCreate(
            ['business_id' => $this->demoShop->id],
            ['ai_pipeline_mode' => SellerSetting::PIPELINE_SHADOW, 'ai_mode' => 'draft'],
        );

        app(PlatformDynamicSettings::class)->save('ai_integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'light_model' => 'gemini-2.5-flash-lite',
            'heavy_model' => 'gemini-4-hydrogen',
            'vision_model' => 'gemini-2.5-flash',
            'embedding_model' => 'text-embedding-004',
            'usd_to_bdt' => 122.0,
        ]);

        // Seed exact Demo-Shop-like catalog: two Cotton Panjabis (1 & 2) + Silk (3).
        $this->panjabi1 = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Cotton Panjabi Classic White',
            'sku' => 'PNJ-001',
            'aliases' => 'cotton panjabi, কটন পাঞ্জাবি, পাঞ্জাবি',
            'price' => 1250,
            'stock_qty' => 15,
            'reserved_qty' => 2,
            'short_description' => 'Premium white combed cotton panjabi.',
        ]);

        $this->panjabi2 = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Cotton Panjabi Premium Navy',
            'sku' => 'PNJ-002',
            'aliases' => 'cotton panjabi, কটন পাঞ্জাবি, পাঞ্জাবি',
            'price' => 1450,
            'stock_qty' => 10,
            'reserved_qty' => 1,
            'short_description' => 'Premium navy combed cotton panjabi.',
        ]);

        $this->silk3 = Product::create([
            'business_id' => $this->demoShop->id,
            'name' => 'Rajshahi Silk Saree',
            'sku' => 'SLK-003',
            'aliases' => 'silk, silk saree, সিল্ক শাড়ি',
            'price' => 2600,
            'stock_qty' => 8,
            'reserved_qty' => 0,
            'short_description' => 'Pure Rajshahi silk saree.',
        ]);

        app(KnowledgeIndexer::class)->reindexBusiness($this->demoShop->id, false);
    }

    /**
     * Build a conversation pre-poisoned with stale Silk (id 3) focus and summary —
     * the exact state from the Demo Shop shadow test.
     */
    private function conversationStuckOnSilk(string $extId): Conversation
    {
        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => $extId,
            'customer_name' => 'Shadow Tester',
            'product_id' => $this->silk3->id,
            'focus_at' => now()->subMinutes(15),
            'last_message_at' => now(),
        ]);

        ConversationSummary::create([
            'business_id' => $this->demoShop->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => [
                'facts_may_be_stale' => true,
                'products_discussed' => [['id' => $this->silk3->id, 'name' => $this->silk3->name]],
                'last_topic' => 'price',
            ],
            'turn_count' => 2,
        ]);

        return $conv;
    }

    private function bindMisbehavingShadowLlm(array $understandingOverride, ?callable $audioHandler = null, ?callable $visionHandler = null): void
    {
        $fake = new class($understandingOverride, $audioHandler, $visionHandler) implements LLMClient
        {
            public function __construct(
                private array $override,
                private $audioHandler,
                private $visionHandler,
            ) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'ok');
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                $payload = array_merge([
                    'language' => 'banglish',
                    'normalized_text' => 'customer inquiry',
                    'intents' => ['price'],
                    'product_refs' => [['text' => 'Cotton Panjabi', 'product_id' => null, 'confidence' => 0.99]],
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
                    'confidence' => 0.98,
                    'reasoning_notes' => 'simulated shadow model',
                ], $this->override);

                return new LLMResponse(
                    ok: true,
                    provider: 'gemini',
                    model: 'gemini-2.5-flash-lite',
                    json: $payload,
                    inputTokens: 450,
                    outputTokens: 140,
                    latencyMs: 20,
                    costUsd: 0.0001,
                    costBdt: 0.0122,
                );
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                if ($this->visionHandler) {
                    return ($this->visionHandler)($request, $mimeType, $base64Data);
                }

                return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'Unidentified folded garment');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                if ($this->audioHandler) {
                    return ($this->audioHandler)($request, $mimeType, $base64Data);
                }

                return LLMResponse::failure('gemini', 'gemini-2.5-flash-lite', 'http_400');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: true, model: 'text-embedding-004', vector: [0.5, 0.5]);
            }
        };

        $this->app->instance(LLMClient::class, $fake);
    }

    public function test_case1_bangla_cotton_panjabi_language_bn_overrides_silk_and_asks_which_one(): void
    {
        $conv = $this->conversationStuckOnSilk('case-1');
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'কটন পাঞ্জাবির দাম কত?', 'status' => 'sent',
        ]);

        // Simulate the exact LLM bug: LLM wrongly outputs language=banglish and product_id=null (or wrong Silk id 3!).
        $this->bindMisbehavingShadowLlm([
            'language' => 'banglish',
            'intents' => ['price'],
            'product_refs' => [['text' => 'কটন পাঞ্জাবি', 'product_id' => $this->silk3->id, 'confidence' => 0.99]],
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);

        $this->assertNotNull($run);
        $u = $run->understanding_json;
        $this->assertSame('bn', $u['language'], 'Bangla script must be deterministically classified as bn');
        $this->assertTrue($u['needs_clarification'], 'Two Cotton Panjabi products must trigger clarification');
        $this->assertEqualsCanonicalizing(
            [$this->panjabi1->id, $this->panjabi2->id],
            $u['candidate_product_ids'] ?? [],
        );
        // Must NEVER resolve or fetch Silk (id 3)!
        $this->assertNotContains($this->silk3->id, $u['candidate_product_ids'] ?? []);
        foreach ((array) $run->tool_calls_json as $tc) {
            if ($tc['tool'] === 'GetProductDetailsTool') {
                $this->assertNotSame($this->silk3->id, $tc['args']['product_id'] ?? null, 'Must never fetch Silk price for Cotton Panjabi query');
            }
        }
    }

    public function test_case2_banglish_panjabi_available_overrides_silk_and_resolves_candidates(): void
    {
        $conv = $this->conversationStuckOnSilk('case-2');
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'vai panjabi ta ki available ache?', 'status' => 'sent',
        ]);

        $this->bindMisbehavingShadowLlm([
            'language' => 'en',
            'intents' => ['stock'],
            'product_refs' => [['text' => 'panjabi', 'product_id' => null, 'confidence' => 0.96]],
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $u = $run->understanding_json;

        $this->assertSame('banglish', $u['language']);
        $this->assertTrue($u['needs_clarification']);
        $this->assertEqualsCanonicalizing([$this->panjabi1->id, $this->panjabi2->id], $u['candidate_product_ids'] ?? []);
        $this->assertNotContains($this->silk3->id, $run->validator_result_json['discussed_product_ids'] ?? []);
    }

    public function test_case3_english_cotton_panjabi_price_overrides_silk(): void
    {
        $conv = $this->conversationStuckOnSilk('case-3');
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'What is the price of cotton panjabi?', 'status' => 'sent',
        ]);

        $this->bindMisbehavingShadowLlm([
            'language' => 'en',
            'intents' => ['price'],
            'product_refs' => [['text' => 'cotton panjabi', 'product_id' => null, 'confidence' => 0.98]],
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $u = $run->understanding_json;

        $this->assertSame('en', $u['language']);
        $this->assertTrue($u['needs_clarification']);
        $this->assertEqualsCanonicalizing([$this->panjabi1->id, $this->panjabi2->id], $u['candidate_product_ids'] ?? []);
    }

    public function test_case4_typo_cotton_panjbi_matches_and_drops_invented_color_blue(): void
    {
        $conv = $this->conversationStuckOnSilk('case-4');
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'cotton panjbi dam kto', 'status' => 'sent',
        ]);

        // LLM hallucinates color = "blue" even though customer never wrote "blue"!
        $this->bindMisbehavingShadowLlm([
            'language' => 'banglish',
            'intents' => ['price'],
            'product_refs' => [['text' => 'cotton panjbi', 'product_id' => null, 'confidence' => 0.95]],
            'entities' => [
                'size' => null, 'color' => 'blue', 'quantity' => null, 'phone' => null,
                'address' => null, 'area' => null, 'order_id' => null, 'budget' => null,
            ],
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $u = $run->understanding_json;

        $this->assertSame('banglish', $u['language']);
        $this->assertNull($u['entities']['color'], 'Invented color "blue" without customer quote MUST be dropped');
        $this->assertEqualsCanonicalizing([$this->panjabi1->id, $this->panjabi2->id], $u['candidate_product_ids'] ?? []);
    }

    public function test_case5_lone_dam_is_banglish_and_uses_recent_focus_only_when_no_product_named(): void
    {
        // Case 5a: Recent focus on panjabi1 -> lone "dam?" resolves cleanly to panjabi1 & language=banglish!
        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'case-5a',
            'customer_name' => 'Buyer 5',
            'product_id' => $this->panjabi1->id,
            'focus_at' => now()->subMinutes(5),
            'last_message_at' => now(),
        ]);
        $msg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'dam?', 'status' => 'sent',
        ]);

        // LLM wrongly calls "dam?" English!
        $this->bindMisbehavingShadowLlm([
            'language' => 'en',
            'intents' => ['price'],
            'product_refs' => [],
            'is_follow_up_to_previous' => true,
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $u = $run->understanding_json;

        $this->assertSame('banglish', $u['language'], '"dam?" MUST be classified as banglish, never en');
        $this->assertSame($this->panjabi1->id, $u['resolved_product_id'] ?? null);
        $this->assertFalse($u['needs_clarification']);

        // Case 5b: No focus (fresh greeting) -> lone "dam?" sets product_id=null & needs_clarification=true!
        $convNoFocus = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'case-5b',
            'customer_name' => 'New Buyer',
            'last_message_at' => now(),
        ]);
        $msg2 = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $convNoFocus->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'dam?', 'status' => 'sent',
        ]);
        $run2 = app(AiPipelineOrchestrator::class)->runForConversation($convNoFocus->id, $msg2->id);
        $this->assertSame('banglish', $run2->understanding_json['language']);
        $this->assertNull($run2->understanding_json['resolved_product_id'] ?? null);
        $this->assertTrue($run2->understanding_json['needs_clarification']);
    }

    public function test_case6_voice_transcription_success_and_honest_failure_metadata(): void
    {
        Storage::fake('public');
        $rel = 'ai-media/'.$this->demoShop->id.'/voice-test.mp4';
        Storage::disk('public')->put($rel, 'fake-mp4-audio-bytes');

        $conv = Conversation::create([
            'business_id' => $this->demoShop->id,
            'channel' => 'facebook',
            'external_id' => 'case-6',
            'customer_name' => 'Voice Buyer',
            'last_message_at' => now(),
        ]);

        // 6a. Failure stores transcript_status=failed, reason, clear placeholder, and risk flag!
        $voiceFail = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => '', 'status' => 'sent',
            'attachment_type' => 'audio', 'attachment_path' => $rel,
            'attachment_meta' => ['mime' => 'video/mp4'],
        ]);

        $this->bindMisbehavingShadowLlm(
            ['intents' => ['other'], 'product_refs' => []],
            fn () => LLMResponse::failure('gemini', 'gemini-2.5-flash-lite', 'http_400'),
        );

        $runFail = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $voiceFail->id);
        $voiceFail->refresh();
        $this->assertSame('failed', $voiceFail->meta['transcript_status'] ?? null);
        $this->assertNotEmpty($voiceFail->meta['transcript_error'] ?? null);
        $this->assertStringContainsString('[voice_message_untranscribed]', (string) $voiceFail->normalized_text);
        $this->assertContains('voice_transcription_failed', $runFail->understanding_json['risk_flags'] ?? []);

        // 6b. Successful transcription feeds transcript text & marks transcript_status=ok.
        $voiceOk = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => '', 'status' => 'sent',
            'attachment_type' => 'audio', 'attachment_path' => $rel,
            'attachment_meta' => ['mime' => 'audio/mp4'],
        ]);
        $this->bindMisbehavingShadowLlm(
            ['language' => 'bn', 'intents' => ['price'], 'product_refs' => [['text' => 'কটন পাঞ্জাবি', 'product_id' => null, 'confidence' => 0.9]]],
            fn () => new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash-lite', text: 'কটন পাঞ্জাবির দাম কত?', inputTokens: 80, outputTokens: 20),
        );

        $runOk = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $voiceOk->id);
        $voiceOk->refresh();
        $this->assertSame('ok', $voiceOk->meta['transcript_status'] ?? null);
        $this->assertSame('কটন পাঞ্জাবির দাম কত?', $voiceOk->meta['transcript'] ?? null);
        $this->assertNotContains('voice_transcription_failed', $runOk->understanding_json['risk_flags'] ?? []);
    }

    public function test_case7_product_photo_no_match_triggers_clarification_never_guesses_silk(): void
    {
        Storage::fake('public');
        $rel = 'ai-media/'.$this->demoShop->id.'/unknown-photo.jpg';
        Storage::disk('public')->put($rel, 'not-a-valid-hash-image');

        $conv = $this->conversationStuckOnSilk('case-7');
        $imgMsg = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => '', 'status' => 'sent',
            'attachment_type' => 'image', 'attachment_path' => $rel,
        ]);

        $this->bindMisbehavingShadowLlm(
            ['intents' => ['price'], 'product_refs' => []],
            null,
            fn () => new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'A folded garment photo'),
        );

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $imgMsg->id);
        $u = $run->understanding_json;

        $this->assertNull($u['resolved_product_id'] ?? null, 'Unmatched product photo must NEVER fall back to stale Silk focus');
        $this->assertTrue($u['needs_clarification'], 'Unmatched product photo must emit needs_clarification');

        // Also test image-hash backfill dry-run command works cleanly.
        $this->artisan('ai:backfill-image-hashes', ['--dry-run' => true, '--business' => $this->demoShop->id])
            ->expectsOutputToContain('DRY-RUN')
            ->assertExitCode(0);
    }

    public function test_case8_post_dm_resolves_mapped_post_and_flags_unmapped_post(): void
    {
        // 8a. Mapped post via products.post_ids overrides stale Silk focus!
        $this->panjabi1->update(['post_ids' => ['fb_post_998877']]);
        $convMapped = $this->conversationStuckOnSilk('case-8a');
        $msgMapped = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $convMapped->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'eta ache?', 'status' => 'sent',
            'meta' => [
                'referral' => [
                    'source' => 'ADS',
                    'ad_id' => 'ad_12345',
                    'ads_context_data' => ['post_id' => 'fb_post_998877'],
                ],
            ],
        ]);

        $this->bindMisbehavingShadowLlm([
            'language' => 'banglish',
            'intents' => ['stock'],
            'product_refs' => [],
        ]);

        $runMapped = app(AiPipelineOrchestrator::class)->runForConversation($convMapped->id, $msgMapped->id);
        $this->assertSame($this->panjabi1->id, $runMapped->understanding_json['resolved_product_id'] ?? null);
        $this->assertFalse($runMapped->understanding_json['needs_clarification']);

        // 8b. Unmapped post records post_unmapped signal containing the post_id and asks customer!
        $convUnmapped = $this->conversationStuckOnSilk('case-8b');
        $msgUnmapped = ChatMessage::create([
            'business_id' => $this->demoShop->id, 'conversation_id' => $convUnmapped->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'eta ache?', 'status' => 'sent',
            'attachment_type' => 'share',
            'attachment_meta' => ['url' => 'https://www.facebook.com/permalink.php?story_fbid=5544332211&id=10001'],
        ]);

        $runUnmapped = app(AiPipelineOrchestrator::class)->runForConversation($convUnmapped->id, $msgUnmapped->id);
        $this->assertNull($runUnmapped->understanding_json['resolved_product_id'] ?? null);
        $this->assertTrue($runUnmapped->understanding_json['needs_clarification']);
        $this->assertSame('5544332211', $runUnmapped->validator_result_json['post_unmapped']['post_id'] ?? null);
        $this->assertDatabaseHas('context_sources', [
            'business_id' => $this->demoShop->id,
            'conversation_id' => $convUnmapped->id,
            'external_ref' => '5544332211',
            'product_id' => null,
        ]);
    }

    public function test_deterministic_language_detector_and_entity_evidence_verifier_units(): void
    {
        $lang = app(LanguageDetector::class);
        $this->assertSame('bn', $lang->detect('কটন পাঞ্জাবির দাম কত?'));
        $this->assertSame('banglish', $lang->detect('dam?'));
        $this->assertSame('banglish', $lang->detect('cotton panjbi dam kto'));
        $this->assertSame('banglish', $lang->detect('vai panjabi ta ki available ache?'));
        $this->assertSame('en', $lang->detect('What is the price of cotton panjabi?'));
        $this->assertSame('mixed', $lang->detect('Cotton Panjabi এর price কত?'));

        $verifier = app(EntityEvidenceVerifier::class);
        $filtered = $verifier->verify(
            ['color' => 'blue', 'size' => 'XL', 'quantity' => 2, 'phone' => '01711223344', 'address' => null, 'area' => 'Mirpur', 'order_id' => null, 'budget' => null],
            ['cotton panjbi XL 2 piece lagbe Mirpur 10'],
        );
        $this->assertNull($filtered['entities']['color'], 'Unmentioned color dropped');
        $this->assertSame('XL', $filtered['entities']['size']);
        $this->assertSame(2, $filtered['entities']['quantity']);
        $this->assertNull($filtered['entities']['phone'], 'Unmentioned phone dropped');
        $this->assertSame('Mirpur', $filtered['entities']['area']);
        $this->assertContains('color', $filtered['dropped']);
        $this->assertContains('phone', $filtered['dropped']);
    }
}
