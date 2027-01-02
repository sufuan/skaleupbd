<?php

namespace Tests\Feature;

use App\Models\AiRule;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\BrainRuleEngine;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Pipeline\SummaryUpdater;
use App\Services\Ai\Pipeline\UnderstandingService;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 4 — Unified Brain Sales Agent Intelligence test suite.
 *
 * Verifies:
 *   1. Proactive greeting grounded in THIS seller's real in-stock catalog (zero cross-seller leak)
 *   2. Multi-turn need discovery & structured sales_memory retention (color, category, budget, size, use, rejected IDs)
 *   3. Automatic in-stock alternative search when focused product is out of stock
 *   4. Browsing design/color dislike objections do NOT trigger false return/exchange human handoff
 *   5. Objection detection & lower-priced catalog alternative grounding
 *   6. ReplyValidator fake-scarcity & invented-review guard (while allowing honest low-stock truth)
 *   7. SearchProductsTool in_stock_only, exclude_product_ids, variant enrichment & tenant isolation
 *   8. SummaryUpdater extended sales-memory persistence
 *   9. Purchase conversion & sales_stage transition preserving existing COD / mandatory-info / order rules
 *  10. Cross-channel parity across TikTok, Facebook Messenger, WhatsApp, and Instagram
 */
class Phase4SalesAgentIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    private Business $sellerA;

    private Business $sellerB;

    private Product $blackDressPremium;

    private Product $blackDressBudget;

    private Product $oosRedDress;

    private Product $sellerBBlackDress;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->sellerA = Business::create([
            'name' => 'Sitara Fashion',
            'public_id' => 'p4-a-'.uniqid(),
            'phone' => '01410213215',
            'address' => 'Narayanganj',
        ]);
        $this->sellerB = Business::create([
            'name' => 'Other Seller Boutique',
            'public_id' => 'p4-b-'.uniqid(),
            'phone' => '01999111222',
            'address' => 'Sylhet',
        ]);

        foreach ([$this->sellerA, $this->sellerB] as $biz) {
            app(TokenService::class)->manualCredit($biz->id, 50, 'p4 seed', null);
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'draft', // draft avoids live external HTTP dispatch while running full Unified Brain!
                'tiktok_enabled' => true,
            ]);
        }

        app(SettingsService::class)->set("ai.{$this->sellerA->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '',
            'delivery_inside' => 80,
            'delivery_outside' => 130,
        ]);

        $this->blackDressPremium = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কালো প্রিমিয়াম জর্জেট ড্রেস',
            'sku' => 'SF-BLK-01',
            'aliases' => 'black dress, kalo dress, কালো ড্রেস',
            'short_description' => 'নরম প্রিমিয়াম জর্জেট কাপড়, পার্টি ও উপহারের জন্য উপযোগী।',
            'price' => 2200,
            'stock_qty' => 12,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        ProductVariant::create([
            'business_id' => $this->sellerA->id,
            'product_id' => $this->blackDressPremium->id,
            'name' => 'কালো - M',
            'sku' => 'SF-BLK-01-M',
            'price' => 2200,
            'stock_qty' => 6,
        ]);
        ProductVariant::create([
            'business_id' => $this->sellerA->id,
            'product_id' => $this->blackDressPremium->id,
            'name' => 'কালো - L',
            'sku' => 'SF-BLK-01-L',
            'price' => 2200,
            'stock_qty' => 6,
        ]);

        $this->blackDressBudget = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কালো কটন ডেইলি ড্রেস',
            'sku' => 'SF-BLK-02',
            'aliases' => 'black cotton dress, kalo dress, কালো ড্রেস',
            'short_description' => 'হালকা আরামদায়ক কটন কাপড়।',
            'price' => 1250,
            'stock_qty' => 8,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->oosRedDress = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'লাল সিল্ক গাউন ড্রেস',
            'sku' => 'SF-RED-OOS',
            'aliases' => 'red dress, lal dress',
            'price' => 2600,
            'stock_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->sellerBBlackDress = Product::create([
            'business_id' => $this->sellerB->id,
            'name' => 'B_SECRET কালো লাক্সারি ড্রেস',
            'sku' => 'SB-BLK-99',
            'aliases' => 'black dress, kalo dress, কালো ড্রেস',
            'price' => 999,
            'stock_qty' => 25,
            'manage_stock' => true,
            'is_active' => true,
        ]);
    }

    private function bindFakeLlm(callable $jsonHandler): void
    {
        $this->app->instance(LLMClient::class, new class($jsonHandler) implements LLMClient
        {
            public function __construct(private $jsonHandler) {}

            public function generateText(LLMRequest $request): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake', text: 'ok');
            }

            public function generateJson(LLMRequest $request): LLMResponse
            {
                return ($this->jsonHandler)($request);
            }

            public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
            {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
            {
                return new EmbeddingResponse(ok: false, model: 'fake', vector: []);
            }
        });
    }

    private function createInbound(int $bizId, string $channel, string $body, ?Conversation $conv = null): array
    {
        $conv ??= Conversation::create([
            'business_id' => $bizId,
            'channel' => $channel,
            'external_id' => 'p4-ext-'.uniqid(),
            'customer_name' => 'Test Buyer',
            'status' => 'open',
            'last_inbound_at' => now(),
        ]);

        $msg = ChatMessage::create([
            'business_id' => $bizId,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $body,
            'status' => 'sent',
        ]);

        return [$conv, $msg];
    }

    // ------------------------------------------------------------------ 1. Proactive greeting

    public function test_proactive_greeting_pre_fetches_sellers_in_stock_catalog_and_guides_discovery_without_cross_seller_leak(): void
    {
        $capturedReplyPrompt = '';
        $this->bindFakeLlm(function (LLMRequest $req) use (&$capturedReplyPrompt) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'হাই',
                    'intents' => ['greeting'],
                    'product_refs' => [],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => false,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.96,
                ]);
            }

            $capturedReplyPrompt = $req->prompt;

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                'action' => 'reply',
                'text' => 'হ্যালো! সিতারা ফ্যাশনে স্বাগতম। আমাদের নতুন কালেকশনে সুন্দর ড্রেস এসেছে—আপনি কি নিজের জন্য খুঁজছেন, নাকি উপহারের জন্য?',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        [$conv, $msg] = $this->createInbound($this->sellerA->id, 'facebook', 'হাই');
        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);

        $this->assertNotNull($run);
        $this->assertStringContainsString('PROACTIVE GREETING:', $capturedReplyPrompt);
        $this->assertStringContainsString('কালো প্রিমিয়াম জর্জেট ড্রেস', $capturedReplyPrompt);
        $this->assertStringNotContainsString('লাল সিল্ক গাউন ড্রেস', $capturedReplyPrompt, 'OOS item should not be pushed on greeting');
        $this->assertStringNotContainsString('B_SECRET', $capturedReplyPrompt, 'Seller B product must never enter Seller A greeting');
        $this->assertStringContainsString('স্বাগতম', (string) $run->draft_text);

        $mem = app(ConversationStateMachine::class)->getSalesMemory($conv->fresh());
        $this->assertSame(ConversationStateMachine::SALES_STAGE_RECOMMENDATION, $mem['sales_stage']);
        $this->assertContains($this->blackDressPremium->id, $mem['recommended_product_ids']);
        $this->assertNotContains($this->sellerBBlackDress->id, $mem['recommended_product_ids']);
    }

    // ------------------------------------------------------------------ 2. Structured sales memory + multi-turn continuity

    public function test_sales_memory_retains_color_category_budget_size_intended_use_across_turns_without_reasking(): void
    {
        $sm = app(ConversationStateMachine::class);
        [$conv] = $this->createInbound($this->sellerA->id, 'tiktok', 'কালো রঙের ড্রেস দেখান, সাইজ M, বাজেট ১৫০০ টাকা, উপহার দেব');

        // Turn 1: Customer specifies color, category, size, budget, intended use.
        $mem1 = $sm->updateSalesMemory(
            $conv,
            ['intents' => ['browse', 'product_recommendation'], 'entities' => ['color' => 'কালো', 'size' => 'M', 'budget' => '1500']],
            'কালো রঙের ড্রেস দেখান, সাইজ M, বাজেট ১৫০০ টাকা, উপহার দেব',
            [['tool' => 'SearchProductsTool', 'result' => ['products' => [['id' => $this->blackDressPremium->id], ['id' => $this->sellerBBlackDress->id]]]]],
            $this->blackDressPremium->id,
            true
        );

        $this->assertSame('কালো', $mem1['color']);
        $this->assertSame('ড্রেস', $mem1['product_preference']);
        $this->assertSame('M', $mem1['size']);
        $this->assertSame(1500.0, $mem1['budget']);
        $this->assertSame('উপহার', $mem1['intended_use']);
        $this->assertContains($this->blackDressPremium->id, $mem1['recommended_product_ids']);
        $this->assertNotContains($this->sellerBBlackDress->id, $mem1['recommended_product_ids'], 'Foreign product ID must be rejected from sales_memory');

        // Focus is set on blackDressPremium; Turn 2 customer says "অন্য ডিজাইন দেখান" WITHOUT repeating color/category/budget!
        $conv->product_id = $this->blackDressPremium->id;
        $conv->save();

        $mem2 = $sm->updateSalesMemory(
            $conv,
            ['intents' => ['alternative'], 'entities' => []],
            'অন্য ডিজাইন দেখান',
            [],
            null,
            true
        );

        // Previous preferences MUST stay intact, and disliked product MUST be in rejected_product_ids!
        $this->assertSame('কালো', $mem2['color']);
        $this->assertSame('ড্রেস', $mem2['product_preference']);
        $this->assertSame('M', $mem2['size']);
        $this->assertSame(1500.0, $mem2['budget']);
        $this->assertSame('উপহার', $mem2['intended_use']);
        $this->assertContains($this->blackDressPremium->id, $mem2['rejected_product_ids']);
        $this->assertContains('design_dislike', $mem2['objections']);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_OBJECTION, $mem2['sales_stage']);

        // ContextBuilder MUST surface sales_memory inside protected [OPEN ORDER DRAFT] section!
        $built = app(ContextBuilder::class)->build($conv->fresh());
        $this->assertArrayHasKey('OPEN ORDER DRAFT', $built['sections']);
        $this->assertStringContainsString('"sales_memory"', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('কালো', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('ড্রেস', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('"rejected_product_ids":['.$this->blackDressPremium->id.']', $built['sections']['OPEN ORDER DRAFT']);
    }

    // ------------------------------------------------------------------ 3. Automatic OOS alternative grounding

    public function test_out_of_stock_product_automatically_fetches_verified_in_stock_alternatives_from_same_seller(): void
    {
        $capturedReplyPrompt = '';
        $this->bindFakeLlm(function (LLMRequest $req) use (&$capturedReplyPrompt) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'লাল সিল্ক গাউন ড্রেস আছে?',
                    'intents' => ['stock'],
                    'product_refs' => [['text' => 'লাল সিল্ক গাউন ড্রেস', 'product_id' => $this->oosRedDress->id, 'confidence' => 0.95]],
                    'entities' => ['size' => null, 'color' => 'লাল', 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => false,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.95,
                ]);
            }

            $capturedReplyPrompt = $req->prompt;

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                'action' => 'reply',
                'text' => 'লাল সিল্ক গাউন ড্রেসটি এখন স্টকে নেই। তবে আমাদের কালো প্রিমিয়াম জর্জেট ড্রেস (২২০০ টাকা) ও কালো কটন ডেইলি ড্রেস (১২৫০ টাকা) স্টকে আছে—কোনটি দেখবেন?',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        [$conv, $msg] = $this->createInbound($this->sellerA->id, 'instagram', 'লাল সিল্ক গাউন ড্রেস আছে?');
        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);

        $this->assertNotNull($run);
        $this->assertStringContainsString('কালো প্রিমিয়াম জর্জেট ড্রেস', $capturedReplyPrompt);
        $this->assertStringContainsString('কালো কটন ডেইলি ড্রেস', $capturedReplyPrompt);
        $this->assertStringNotContainsString('B_SECRET', $capturedReplyPrompt);
        $this->assertStringContainsString('স্টকে নেই', (string) $run->draft_text);
        $this->assertStringContainsString('১২৫০', (string) $run->draft_text);
    }

    // ------------------------------------------------------------------ 4. Browsing dislike vs real post-order return

    public function test_browsing_design_and_color_dislikes_do_not_trigger_return_handoff_while_real_return_still_does(): void
    {
        AiRule::ensureDefaults($this->sellerA->id);
        $engine = app(BrainRuleEngine::class);

        // Browsing conversation with NO order: "ডিজাইন পছন্দ হয়নি, অন্য ডিজাইন দেখান"
        [$browseConv] = $this->createInbound($this->sellerA->id, 'facebook', 'ডিজাইন পছন্দ হয়নি, অন্য ডিজাইন দেখান');
        $browseEval = $engine->evaluate($this->sellerA->id, 'ডিজাইন পছন্দ হয়নি, অন্য ডিজাইন দেখান', $browseConv, $this->blackDressPremium, ['intents' => ['objection', 'alternative']]);
        $this->assertFalse($browseEval['enforced'] && $browseEval['action'] === 'handover', 'Browsing design dislike must NOT trigger human handover');

        // Genuine post-order return request MUST STILL trigger handover!
        [$returnConv] = $this->createInbound($this->sellerA->id, 'facebook', 'পার্সেল হাতে পেয়েছি, পছন্দ হয়নি, রিটার্ন করব');
        $returnEval = $engine->evaluate($this->sellerA->id, 'পার্সেল হাতে পেয়েছি, পছন্দ হয়নি, রিটার্ন করব', $returnConv, $this->blackDressPremium, ['intents' => ['return_refund']]);
        $this->assertTrue($returnEval['enforced']);
        $this->assertSame('handover', $returnEval['action']);
    }

    // ------------------------------------------------------------------ 5. Objection detection & lower-priced alternative grounding

    public function test_objection_detection_and_lower_price_alternative_grounding(): void
    {
        $sm = app(ConversationStateMachine::class);

        $this->assertContains('price_high', $sm->detectObjections('দাম অনেক বেশি হয়ে যাচ্ছে'));
        $this->assertContains('budget_limit', $sm->detectObjections('বাজেটের বাইরে ভাই'));
        $this->assertContains('design_dislike', $sm->detectObjections('ডিজাইনটা পছন্দ হয়নি'));
        $this->assertContains('color_dislike', $sm->detectObjections('কালার ভালো লাগেনি'));
        $this->assertContains('quality_concern', $sm->detectObjections('কাপড় কেমন হবে?'));
        $this->assertContains('competitor_cheaper', $sm->detectObjections('অন্য দোকানে কম দামে পাওয়া যায়'));
        $this->assertContains('delivery_charge', $sm->detectObjections('ডেলিভারি চার্জ বেশি'));
        $this->assertContains('decide_later', $sm->detectObjections('পরে নেব, কালকে জানাব'));

        // Live orchestrator test: customer objects "দাম বেশি" on 2200 BDT dress -> automatically searches lower-priced in-stock alternative (1250 BDT)!
        $capturedPrompt = '';
        $this->bindFakeLlm(function (LLMRequest $req) use (&$capturedPrompt) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'দাম বেশি',
                    'intents' => ['objection', 'alternative'],
                    'product_refs' => [],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => true,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.92,
                ]);
            }

            $capturedPrompt = $req->prompt;

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-heavy', json: [
                'action' => 'reply',
                'text' => 'বুঝতে পেরেছি। কম বাজেটের মধ্যে আমাদের কালো কটন ডেইলি ড্রেসটি ১২৫০ টাকায় স্টকে আছে—এটি দেখতে চান?',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        [$conv, $msg] = $this->createInbound($this->sellerA->id, 'whatsapp', 'দাম বেশি, কম দামে কিছু আছে?');
        $conv->product_id = $this->blackDressPremium->id;
        $conv->focus_at = now();
        $conv->save();

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $this->assertNotNull($run);
        $this->assertStringContainsString('কালো কটন ডেইলি ড্রেস', $capturedPrompt);
        $this->assertStringContainsString('1250', $capturedPrompt);
        $this->assertStringNotContainsString('B_SECRET', $capturedPrompt);
        $this->assertStringContainsString('১২৫০', (string) $run->draft_text);
    }

    // ------------------------------------------------------------------ 6. Fake scarcity & fake review validator guard

    public function test_reply_validator_blocks_fake_scarcity_and_invented_reviews_while_allowing_honest_low_stock(): void
    {
        $validator = app(ReplyValidator::class);

        $highStockTraces = [[
            'tool' => 'GetProductDetailsTool',
            'ok' => true,
            'result' => [
                'found' => true,
                'id' => $this->blackDressPremium->id,
                'name' => $this->blackDressPremium->name,
                'effective_price' => 2200,
                'available_stock' => 12,
            ],
        ]];

        // Fake scarcity ("মাত্র ১ পিস বাকি" when real stock is 12) MUST be blocked!
        $fakeScarcity = $validator->validate(
            $this->sellerA->id,
            'কালো প্রিমিয়াম জর্জেট ড্রেসটির দাম ২২০০ টাকা। মাত্র ১ পিস বাকি আছে, তাড়াতাড়ি অর্ডার করুন!',
            ['language' => 'bn', 'intents' => ['price']],
            $highStockTraces,
            ['দাম কত?']
        );
        $this->assertFalse($fakeScarcity['passed']);
        $this->assertContains('fake_scarcity_or_review', $fakeScarcity['violations']);

        // Invented customer reviews MUST be blocked!
        $fakeReview = $validator->validate(
            $this->sellerA->id,
            'কালো প্রিমিয়াম জর্জেট ড্রেসটির দাম ২২০০ টাকা, হাজার হাজার ৫ স্টার রিভিউ আছে!',
            ['language' => 'bn', 'intents' => ['authenticity']],
            $highStockTraces,
            ['কাপড় কেমন?']
        );
        $this->assertFalse($fakeReview['passed']);
        $this->assertContains('fake_scarcity_or_review', $fakeReview['violations']);

        // Honest low stock (stock actually = 1) MUST PASS!
        $realLowStockTraces = [[
            'tool' => 'GetProductDetailsTool',
            'ok' => true,
            'result' => [
                'found' => true,
                'id' => $this->blackDressPremium->id,
                'name' => $this->blackDressPremium->name,
                'effective_price' => 2200,
                'available_stock' => 1,
            ],
        ]];
        $honestLow = $validator->validate(
            $this->sellerA->id,
            'কালো প্রিমিয়াম জর্জেট ড্রেসটির দাম ২২০০ টাকা, এখন মাত্র ১ পিস স্টকে আছে।',
            ['language' => 'bn', 'intents' => ['stock']],
            $realLowStockTraces,
            ['স্টক আছে?']
        );
        $this->assertTrue($honestLow['passed'], 'Honest low-stock statement must pass: '.implode(', ', $honestLow['violations']));

        // Live-discovered regression guard: recommending a verified cheaper alternative product (1250 BDT)
        // during a QuoteNegotiationTool turn on a 2200 BDT item (floor 1980) MUST NOT trip below_negotiation_floor!
        $negPlusAltTraces = [
            ['tool' => 'QuoteNegotiationTool', 'ok' => true, 'args' => ['product_id' => $this->blackDressPremium->id], 'result' => ['found' => true, 'product_id' => $this->blackDressPremium->id, 'effective_price' => 2200, 'floor_price' => 1980, 'decision' => ['kind' => 'counter', 'offer' => 2050]]],
            ['tool' => 'SearchProductsTool', 'ok' => true, 'result' => ['count' => 1, 'products' => [['id' => $this->blackDressBudget->id, 'name' => $this->blackDressBudget->name, 'price' => 1250, 'effective_price' => 1250, 'available_stock' => 8]]]],
        ];
        $altPass = $validator->validate(
            $this->sellerA->id,
            'কম বাজেটের মধ্যে আমাদের কালো কটন ডেইলি ড্রেসটি ১২৫০ টাকায় স্টকে আছে—দেখতে চান?',
            ['language' => 'bn', 'intents' => ['bargain', 'alternative']],
            $negPlusAltTraces,
            ['দাম বেশি, কম দামে কিছু আছে?']
        );
        $this->assertTrue($altPass['passed'], 'Verified cheaper alternative must not trip below_negotiation_floor: '.implode(', ', $altPass['violations']));
    }

    // ------------------------------------------------------------------ 7. SearchProductsTool filters + variants + tenant isolation

    public function test_search_products_tool_filters_in_stock_excludes_rejected_and_isolates_sellers(): void
    {
        $search = app(SearchProductsTool::class);

        $res = $search->execute($this->sellerA->id, [
            'query' => 'কালো ড্রেস',
            'in_stock_only' => true,
            'exclude_product_ids' => [$this->blackDressPremium->id],
        ]);

        $ids = array_column($res['products'], 'id');
        $this->assertContains($this->blackDressBudget->id, $ids);
        $this->assertNotContains($this->blackDressPremium->id, $ids, 'Excluded rejected product must not be returned');
        $this->assertNotContains($this->oosRedDress->id, $ids, 'OOS product must be filtered out when in_stock_only=true');
        $this->assertNotContains($this->sellerBBlackDress->id, $ids, 'Seller B product must never appear');

        // Verify variant names and short_description are surfaced on enriched catalog results
        $withVariants = $search->execute($this->sellerA->id, ['query' => 'জর্জেট']);
        $this->assertSame(1, $withVariants['count']);
        $this->assertContains('কালো - M', $withVariants['products'][0]['available_variants']);
        $this->assertContains('কালো - L', $withVariants['products'][0]['available_variants']);
        $this->assertStringContainsString('জর্জেট', (string) $withVariants['products'][0]['short_description']);
    }

    // ------------------------------------------------------------------ 8. UnderstandingService new sales intents + SummaryUpdater schema

    public function test_understanding_accepts_sales_intents_and_summary_updater_preserves_sales_memory_fields(): void
    {
        $uSvc = app(UnderstandingService::class);
        $norm = $uSvc->validateAndNormalize([
            'language' => 'bn',
            'normalized_text' => 'অন্য ডিজাইন দেখান',
            'intents' => ['browse', 'product_recommendation', 'alternative', 'objection'],
            'product_refs' => [],
            'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
            'sentiment' => 'calm',
            'is_follow_up_to_previous' => true,
            'needs_clarification' => false,
            'wants_human' => false,
            'risk_flags' => [],
            'confidence' => 0.91,
        ]);
        $this->assertTrue($norm['valid']);
        $this->assertSame(['browse', 'product_recommendation', 'alternative', 'objection'], $norm['data']['intents']);

        $this->bindFakeLlm(fn () => new LLMResponse(
            ok: true,
            provider: 'fake',
            model: 'fake-light',
            json: [
                'customer_language_style' => 'bn',
                'products_discussed' => [['product_id' => $this->blackDressBudget->id, 'name' => $this->blackDressBudget->name]],
                'customer_preferences' => ['size' => 'M', 'color' => 'কালো', 'budget' => 1500, 'category' => 'ড্রেস', 'style' => 'কটন', 'intended_use' => 'উপহার'],
                'recommended_products' => [['product_id' => $this->blackDressBudget->id, 'name' => $this->blackDressBudget->name]],
                'rejected_products' => [['product_id' => $this->blackDressPremium->id, 'name' => $this->blackDressPremium->name, 'reason' => 'দাম বেশি']],
                'customer_objections' => ['price_high'],
                'purchase_intent' => 'considering',
                'sales_stage' => 'objection_handling',
                'last_topic' => 'ড্রেস পছন্দ',
            ]
        ));

        [$conv] = $this->createInbound($this->sellerA->id, 'facebook', '১২৫০ টাকার ড্রেসটা সুন্দর');
        $res = app(SummaryUpdater::class)->updateForConversation($conv, true);
        $this->assertTrue($res['ok']);
        $json = $res['summary']->summary_json_enc;
        $this->assertTrue($json['facts_may_be_stale']);
        $this->assertSame('ড্রেস', $json['customer_preferences']['category']);
        $this->assertSame('উপহার', $json['customer_preferences']['intended_use']);
        $this->assertSame(['price_high'], $json['customer_objections']);
        $this->assertSame('considering', $json['purchase_intent']);
        $this->assertSame('objection_handling', $json['sales_stage']);
        $this->assertCount(1, $json['rejected_products']);
    }

    // ------------------------------------------------------------------ 9. Closing conversion preserves existing order creation rules

    public function test_sales_memory_transitions_to_closing_and_post_order_while_preserving_order_rules(): void
    {
        [$conv] = $this->createInbound($this->sellerA->id, 'facebook', 'কালো কটন ডেইলি ড্রেস অর্ডার করব, নাম রিনা বেগম, ফোন 01755667788, গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী');
        $sm = app(ConversationStateMachine::class);

        $orderTool = app(CreateOrderDraftTool::class);
        $preview = $orderTool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->blackDressBudget->id,
            'quantity' => 1,
            'customer_name' => 'রিনা বেগম',
            'customer_phone' => '01755667788',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $preview['status']);

        $closingMem = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['place_order']], 'অর্ডার করব', [['tool' => 'CreateOrderDraftTool', 'result' => $preview]], $this->blackDressBudget->id, true);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_CLOSING, $closingMem['sales_stage']);
        $this->assertSame(ConversationStateMachine::PURCHASE_INTENT_READY, $closingMem['purchase_intent']);

        // Confirm order -> real DB order created, sales_stage becomes post_order!
        ChatMessage::create(['business_id' => $this->sellerA->id, 'conversation_id' => $conv->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'হ্যাঁ কনফার্ম করেন', 'status' => 'sent']);
        $created = $orderTool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->blackDressBudget->id,
            'quantity' => 1,
            'customer_name' => 'রিনা বেগম',
            'customer_phone' => '01755667788',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $created['status']);
        $this->assertSame(1, Order::where('business_id', $this->sellerA->id)->count());

        $postMem = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['place_order']], 'হ্যাঁ কনফার্ম করেন', [['tool' => 'CreateOrderDraftTool', 'result' => $created]], $this->blackDressBudget->id, true);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_POST_ORDER, $postMem['sales_stage']);
        $this->assertSame(ConversationStateMachine::PURCHASE_INTENT_ORDERED, $postMem['purchase_intent']);
    }

    // ------------------------------------------------------------------ 10. Cross-channel parity across all 4 channels

    public function test_sales_intelligence_works_consistently_across_tiktok_messenger_whatsapp_and_instagram(): void
    {
        $this->bindFakeLlm(function (LLMRequest $req) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'আসসালামু আলাইকুম',
                    'intents' => ['greeting'],
                    'product_refs' => [],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => false,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.95,
                ]);
            }

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                'action' => 'reply',
                'text' => 'ওয়ালাইকুম আসসালাম! আমাদের নতুন ড্রেস কালেকশনে স্বাগতম। আপনি নিজের জন্য দেখছেন নাকি উপহারের জন্য?',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        $orchestrator = app(AiPipelineOrchestrator::class);
        $sm = app(ConversationStateMachine::class);

        foreach (['tiktok', 'facebook', 'whatsapp', 'instagram'] as $channel) {
            [$conv, $msg] = $this->createInbound($this->sellerA->id, $channel, 'আসসালামু আলাইকুম');
            $run = $orchestrator->runForConversation($conv->id, $msg->id);

            $this->assertNotNull($run, "Channel {$channel} must produce an AiRun");
            $this->assertStringContainsString('স্বাগতম', (string) $run->draft_text, "Channel {$channel} must return proactive greeting");
            $mem = $sm->getSalesMemory($conv->fresh());
            $this->assertContains($this->blackDressPremium->id, $mem['recommended_product_ids'], "Channel {$channel} must ground in Seller A's catalog");
            $this->assertNotContains($this->sellerBBlackDress->id, $mem['recommended_product_ids'], "Channel {$channel} must isolate Seller B");
        }
    }
}
