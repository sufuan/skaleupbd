<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\Pipeline\AiPipelineOrchestrator;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 5 — Conversation Memory & Sales Journey regression suite.
 *
 * Covers all 10 required Phase 5 areas:
 *   1. Multi-turn memory persistence (budget, category, color, size, design_style, intended_use, objections, stage)
 *   2. Returning customer recognition (normalized phone variants, prior order count, verify_before_reusing)
 *   3. Seller-scoped customer memory isolation (same phone on Seller B never leaks into Seller A)
 *   4. Stale price/stock protection (summary hydration restores preferences ONLY; live prices override old summary)
 *   5. Product switching, budget/color/size updates & reconsidering a previously rejected product
 *   6. Conversation resume from ConversationSummary (tenant-scoped)
 *   7. Sales journey state integrity (stray "অর্ডার" question never jumps to closing; closing->browsing backtrack works)
 *   8. Customer information reuse & one-message missing checklist
 *   9. Multiple product comparison (compared_product_ids + live GetProductDetailsTool pre-fetch)
 *  10. Old memory vs new customer correction (shorter corrected address, new phone, explicit name update sync draft & Customer)
 */
class Phase5ConversationMemoryAndJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const SHARED_PHONE = '01755009988';

    private Business $sellerA;

    private Business $sellerB;

    private Product $dressA1;

    private Product $dressA2;

    private Product $panjabiA;

    private Product $sellerBProduct;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->sellerA = Business::create(['name' => 'Sitara Fashion', 'public_id' => 'p5-a-'.uniqid()]);
        $this->sellerB = Business::create(['name' => 'B Secret Store', 'public_id' => 'p5-b-'.uniqid()]);

        foreach ([$this->sellerA, $this->sellerB] as $biz) {
            app(TokenService::class)->manualCredit($biz->id, 50, 'p5 seed', null);
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'draft',
                'tiktok_enabled' => true,
            ]);
        }

        $this->dressA1 = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কালো জর্জেট ড্রেস',
            'sku' => 'P5-D1',
            'aliases' => 'black dress, kalo dress, কালো ড্রেস',
            'short_description' => 'প্রিমিয়াম জর্জেট কাপড়',
            'price' => 2100,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $this->dressA2 = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'কালো কটন ড্রেস',
            'sku' => 'P5-D2',
            'aliases' => 'cotton dress, kalo cotton dress',
            'short_description' => 'আরামদায়ক সুতি কাপড়',
            'price' => 1350,
            'stock_qty' => 14,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $this->panjabiA = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'নীল সিল্ক পাঞ্জাবি',
            'sku' => 'P5-P1',
            'aliases' => 'blue panjabi, পাঞ্জাবি',
            'short_description' => 'ঈদ কালেকশন সিল্ক পাঞ্জাবি',
            'price' => 1850,
            'stock_qty' => 7,
            'manage_stock' => true,
            'is_active' => true,
        ]);
        $this->sellerBProduct = Product::create([
            'business_id' => $this->sellerB->id,
            'name' => 'B_SECRET ড্রেস',
            'sku' => 'P5-B1',
            'price' => 777,
            'stock_qty' => 20,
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

    private function makeConv(Business $biz, array $extra = []): Conversation
    {
        return Conversation::create(array_merge([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'p5-ext-'.uniqid(),
            'customer_name' => 'Test Buyer',
            'status' => 'open',
            'last_inbound_at' => now(),
        ], $extra));
    }

    // ------------------------------------------------------------------ 1. Multi-turn memory persistence

    public function test_multi_turn_memory_persists_all_preferences_including_design_style_and_stage(): void
    {
        $sm = app(ConversationStateMachine::class);
        $conv = $this->makeConv($this->sellerA);

        $mem1 = $sm->updateSalesMemory(
            $conv,
            ['intents' => ['browse'], 'entities' => ['color' => 'কালো', 'size' => 'L', 'budget' => '2500']],
            'কালো রঙের জর্জেট ড্রেস খুঁজছি, সাইজ L, বাজেট ২৫০০ টাকা, উপহারের জন্য',
            [],
            null,
            true
        );

        $this->assertSame('কালো', $mem1['color']);
        $this->assertSame('ড্রেস', $mem1['product_preference']);
        $this->assertSame('জর্জেট', $mem1['design_style']);
        $this->assertSame('L', $mem1['size']);
        $this->assertSame(2500.0, $mem1['budget']);
        $this->assertSame('উপহার', $mem1['intended_use']);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_DISCOVERY, $mem1['sales_stage']);

        // Next turn mentions only a general question — ALL earlier preferences remain intact!
        $mem2 = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['price']], 'দাম কত?', [], $this->dressA1->id, true);
        $this->assertSame('কালো', $mem2['color']);
        $this->assertSame('ড্রেস', $mem2['product_preference']);
        $this->assertSame('জর্জেট', $mem2['design_style']);
        $this->assertSame('L', $mem2['size']);
        $this->assertSame(2500.0, $mem2['budget']);
        $this->assertSame('উপহার', $mem2['intended_use']);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_RECOMMENDATION, $mem2['sales_stage']);
    }

    // ------------------------------------------------------------------ 2. Returning customer recognition (same seller)

    public function test_returning_customer_is_recognized_via_normalized_phone_and_marked_for_confirmation(): void
    {
        $cust = Customer::create([
            'business_id' => $this->sellerA->id,
            'name' => 'সালমা খাতুন',
            'phone' => self::SHARED_PHONE,
            'address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
        ]);
        Order::create([
            'business_id' => $this->sellerA->id,
            'customer_id' => $cust->id,
            'invoice_no' => 'ORD-RET-A1',
            'customer_name' => $cust->name,
            'customer_phone' => self::SHARED_PHONE,
            'customer_address' => $cust->address,
            'subtotal' => 1350,
            'delivery_charge' => 130,
            'discount' => 0,
            'grand_total' => 1480,
            'status' => 'Delivered',
        ]);

        // New WhatsApp conversation uses "+8801755009988" format (different string, same BD number!)
        $conv = $this->makeConv($this->sellerA, [
            'channel' => 'whatsapp',
            'customer_name' => 'WhatsApp user',
            'customer_phone' => '+88'.self::SHARED_PHONE,
        ]);

        $built = app(ContextBuilder::class)->build($conv);
        $this->assertStringContainsString('Returning Customer (same seller): Yes (1 prior order(s)', $built['sections']['CONTACT PROFILE']);
        $this->assertStringContainsString('"returning_customer_on_file"', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('"verify_before_reusing":true', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('সোনাপুর', $built['sections']['OPEN ORDER DRAFT']);
    }

    // ------------------------------------------------------------------ 3. Seller-scoped customer memory isolation

    public function test_same_phone_under_seller_b_never_marks_seller_a_customer_as_returning_or_leaks_address(): void
    {
        $custB = Customer::create([
            'business_id' => $this->sellerB->id,
            'name' => 'B_SECRET_BUYER',
            'phone' => self::SHARED_PHONE,
            'address' => 'B_SECRET_HOUSE, গুলশান, ঢাকা',
        ]);
        Order::create([
            'business_id' => $this->sellerB->id,
            'customer_id' => $custB->id,
            'invoice_no' => 'ORD-B-SECRET-1',
            'customer_name' => $custB->name,
            'customer_phone' => self::SHARED_PHONE,
            'customer_address' => $custB->address,
            'subtotal' => 777,
            'delivery_charge' => 80,
            'discount' => 0,
            'grand_total' => 857,
            'status' => 'Delivered',
        ]);

        // Seller A receives a message from the EXACT SAME phone number!
        $convA = $this->makeConv($this->sellerA, [
            'customer_name' => 'New Buyer',
            'customer_phone' => self::SHARED_PHONE,
        ]);

        $built = app(ContextBuilder::class)->build($convA);
        $this->assertStringNotContainsString('Returning Customer', $built['sections']['CONTACT PROFILE']);
        $this->assertStringNotContainsString('returning_customer_on_file', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringNotContainsString('B_SECRET', $built['prompt_text']);
        $this->assertStringNotContainsString('গুলশান', $built['prompt_text']);
    }

    // ------------------------------------------------------------------ 4. Stale price/stock protection

    public function test_summary_hydration_restores_preferences_only_and_never_trusts_stale_price_or_stock(): void
    {
        $conv = $this->makeConv($this->sellerA);
        // Old summary recorded an outdated price (999 BDT) while real DB price is now 2100 BDT!
        ConversationSummary::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => [
                'facts_may_be_stale' => true,
                'products_discussed' => [['product_id' => $this->dressA1->id, 'name' => $this->dressA1->name, 'last_quoted_price_stale' => 999]],
                'customer_preferences' => ['size' => 'M', 'color' => 'কালো', 'budget' => 2500, 'category' => 'ড্রেস', 'style' => 'জর্জেট', 'intended_use' => 'ঈদ'],
                'customer_objections' => ['delivery_charge'],
            ],
            'turn_count' => 10,
        ]);

        $built = app(ContextBuilder::class)->build($conv);
        $draftJson = json_decode($built['sections']['OPEN ORDER DRAFT'], true);
        $this->assertSame('কালো', $draftJson['sales_memory']['color']);
        $this->assertSame('জর্জেট', $draftJson['sales_memory']['design_style']);
        $this->assertSame(2500, $draftJson['sales_memory']['budget']);
        $this->assertTrue($draftJson['sales_memory']['facts_may_be_stale']);
        $this->assertArrayNotHasKey('price', $draftJson['sales_memory']);
        $this->assertArrayNotHasKey('stock', $draftJson['sales_memory']);

        // ReplyValidator MUST reject the stale 999 price when live GetProductDetailsTool says 2100!
        $val = app(ReplyValidator::class)->validate(
            $this->sellerA->id,
            'কালো জর্জেট ড্রেসটির দাম ৯৯৯ টাকা।',
            ['language' => 'bn', 'intents' => ['price']],
            [['tool' => 'GetProductDetailsTool', 'ok' => true, 'result' => ['found' => true, 'id' => $this->dressA1->id, 'name' => $this->dressA1->name, 'effective_price' => 2100, 'available_stock' => 10]]],
            ['দাম কত?']
        );
        $this->assertFalse($val['passed'], 'Stale summary price (999) must NEVER pass when live DB price is 2100');
    }

    // ------------------------------------------------------------------ 5. Product switching, pref changes & un-rejecting

    public function test_product_switching_preference_updates_and_unrejecting_reconsidered_product(): void
    {
        $sm = app(ConversationStateMachine::class);
        $conv = $this->makeConv($this->sellerA, ['product_id' => $this->dressA1->id]);

        // Turn 1: Customer dislikes dressA1 -> dressA1 is rejected & design_dislike recorded
        $mem1 = $sm->updateSalesMemory($conv, ['intents' => ['objection', 'alternative']], 'ডিজাইন পছন্দ হয়নি, বাজেট ১৫০০ টাকা', [], null, true);
        $this->assertContains($this->dressA1->id, $mem1['rejected_product_ids']);
        $this->assertSame(1500.0, $mem1['budget']);

        // Turn 2: Customer switches product category to পাঞ্জাবি, changes color to নীল, size XL, budget ৩০০০!
        $mem2 = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['browse']], 'আচ্ছা নীল রঙের সিল্ক পাঞ্জাবি দেখান, সাইজ XL, বাজেট ৩০০০ টাকা', [], $this->panjabiA->id, true);
        $this->assertSame('পাঞ্জাবি', $mem2['product_preference']);
        $this->assertSame('সিল্ক', $mem2['design_style']);
        $this->assertSame('নীল', $mem2['color']);
        $this->assertSame('XL', $mem2['size']);
        $this->assertSame(3000.0, $mem2['budget']);
        $this->assertNotContains('design_dislike', $mem2['objections'], 'Stale objection from prior product should clear on switch');

        // Turn 3: Customer changes their mind and explicitly asks to see the previously rejected dressA1 again!
        $mem3 = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['price']], 'আগের কালো জর্জেট ড্রেসটাই আবার দেখান', [], $this->dressA1->id, true);
        $this->assertNotContains($this->dressA1->id, $mem3['rejected_product_ids'], 'Explicitly reconsidered product must be removed from rejected_product_ids');
    }

    // ------------------------------------------------------------------ 6. Conversation resume from summary (tenant-scoped)

    public function test_conversation_resume_hydrates_sales_memory_from_tenant_scoped_summary_without_leaking_other_seller(): void
    {
        $convA = $this->makeConv($this->sellerA);
        $convB = $this->makeConv($this->sellerB);

        ConversationSummary::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $convA->id,
            'version' => 2,
            'summary_json_enc' => [
                'facts_may_be_stale' => true,
                'customer_preferences' => ['color' => 'মেরুন', 'size' => 'XL', 'budget' => 2200, 'category' => 'ড্রেস', 'style' => 'এমব্রয়ডারি', 'intended_use' => 'পার্টি'],
            ],
            'turn_count' => 12,
        ]);
        ConversationSummary::create([
            'business_id' => $this->sellerB->id,
            'conversation_id' => $convB->id,
            'version' => 1,
            'summary_json_enc' => [
                'facts_may_be_stale' => true,
                'customer_preferences' => ['color' => 'B_SECRET_COLOR', 'category' => 'B_SECRET_CAT'],
            ],
            'turn_count' => 5,
        ]);

        // Even with empty state_data (resumed thread), ContextBuilder restores Seller A's summary preferences ONLY
        $built = app(ContextBuilder::class)->build($convA);
        $this->assertStringContainsString('মেরুন', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('এমব্রয়ডারি', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringContainsString('পার্টি', $built['sections']['OPEN ORDER DRAFT']);
        $this->assertStringNotContainsString('B_SECRET', $built['prompt_text']);
    }

    // ------------------------------------------------------------------ 7. Sales stage integrity (no stray keyword jump + closing->browsing backtrack)

    public function test_sales_stage_ignores_stray_order_keyword_and_cleanly_backtracks_from_closing_to_browsing(): void
    {
        $sm = app(ConversationStateMachine::class);
        $conv = $this->makeConv($this->sellerA);

        // 1. Stray "অর্ডার" question ("অর্ডার করলে কতদিনে পাব?") MUST NOT jump to closing even if LLM guessed place_order!
        $memQuestion = $sm->updateSalesMemory(
            $conv,
            ['intents' => ['place_order', 'delivery']],
            'অর্ডার করলে কতদিনে ডেলিভারি পাব?',
            [],
            null,
            true
        );
        $this->assertNotSame(ConversationStateMachine::SALES_STAGE_CLOSING, $memQuestion['sales_stage']);
        $this->assertNotSame(ConversationStateMachine::PURCHASE_INTENT_READY, $memQuestion['purchase_intent']);

        // 2. Customer starts ordering (COLLECTING_INFO -> closing), then backs out to browse more designs!
        $sm->transition($conv, ConversationStateMachine::PRODUCT_CONFIRMED, false);
        $sm->transition($conv, ConversationStateMachine::COLLECTING_INFO, true);
        $conv->refresh();
        $memClosing = $sm->updateSalesMemory($conv, ['intents' => ['place_order']], 'কালো জর্জেট ড্রেস অর্ডার করব', [], $this->dressA1->id, true);
        $this->assertSame(ConversationStateMachine::SALES_STAGE_CLOSING, $memClosing['sales_stage']);

        // Customer pauses ordering and asks to browse more designs first -> commerce_state returns to BROWSING, sales_stage leaves closing!
        $memBack = $sm->updateSalesMemory($conv->fresh(), ['intents' => ['browse']], 'এখন অর্ডার না, আগে আরও ডিজাইন দেখি', [], null, true);
        $this->assertSame(ConversationStateMachine::BROWSING, $sm->current($conv->fresh()));
        $this->assertNotSame(ConversationStateMachine::SALES_STAGE_CLOSING, $memBack['sales_stage']);
        $this->assertNotSame(ConversationStateMachine::PURCHASE_INTENT_READY, $memBack['purchase_intent']);
    }

    // ------------------------------------------------------------------ 8. Customer information reuse & one-message checklist

    public function test_customer_information_reuse_marks_provided_fields_and_asks_only_missing_together(): void
    {
        $conv = $this->makeConv($this->sellerA, [
            'customer_name' => 'রহিম উদ্দিন',
            'customer_phone' => '01722334455',
            'customer_address' => '',
            'state_data' => [
                'parsed_customer' => [
                    'name' => 'রহিম উদ্দিন',
                    'phone' => '01722334455',
                    'district' => 'ঢাকা',
                ],
            ],
        ]);

        $built = app(ContextBuilder::class)->build($conv);
        $draft = json_decode($built['sections']['OPEN ORDER DRAFT'], true);

        $this->assertSame('PROVIDED', $draft['mandatory_order_checklist']['name']);
        $this->assertSame('PROVIDED', $draft['mandatory_order_checklist']['phone']);
        $this->assertSame('PROVIDED', $draft['mandatory_order_checklist']['district']);
        $this->assertSame('MISSING', $draft['mandatory_order_checklist']['village']);
        $this->assertSame('MISSING', $draft['mandatory_order_checklist']['thana']);

        // One-message prompt MUST ask ONLY missing fields (গ্রাম/এলাকা, থানা/উপজেলা) — NEVER re-ask name/phone/district!
        $ask = (string) $draft['ask_only_missing_together_in_one_message_bn'];
        $this->assertSame(
            'অর্ডারটি কনফার্ম করার জন্য অনুগ্রহ করে আপনার গ্রাম/এলাকা, থানা/উপজেলা একসাথে জানাবেন।',
            $ask
        );
    }

    // ------------------------------------------------------------------ 9. Multiple product comparison (live backend details)

    public function test_multiple_product_comparison_tracks_compared_ids_and_prefetches_live_backend_details(): void
    {
        $capturedPrompt = '';
        $this->bindFakeLlm(function (LLMRequest $req) use (&$capturedPrompt) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'দুইটার মধ্যে কোনটা ভালো?',
                    'intents' => ['browse', 'authenticity'],
                    'product_refs' => [],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => null, 'address' => null, 'area' => null, 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => true,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.93,
                ]);
            }
            $capturedPrompt = $req->prompt;

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-heavy', json: [
                'action' => 'reply',
                'text' => 'কালো জর্জেট ড্রেসটি (২১০০ টাকা) প্রিমিয়াম জর্জেট কাপড়ের, আর কালো কটন ড্রেসটি (১৩৫০ টাকা) আরামদায়ক সুতি কাপড়ের। দুটোই স্টকে আছে—আপনার কোনটি পছন্দ?',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        $conv = $this->makeConv($this->sellerA, [
            'product_id' => $this->dressA1->id,
            'state_data' => [
                'sales_memory' => [
                    'compared_product_ids' => [$this->dressA1->id, $this->dressA2->id],
                    'sales_stage' => ConversationStateMachine::SALES_STAGE_RECOMMENDATION,
                ],
            ],
        ]);
        $msg = ChatMessage::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'দুইটার মধ্যে কোনটা ভালো?',
            'status' => 'sent',
        ]);

        $run = app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);
        $this->assertNotNull($run);
        $this->assertStringContainsString('PRODUCTS BEING COMPARED', $capturedPrompt);
        $this->assertStringContainsString('2100', $capturedPrompt);
        $this->assertStringContainsString('1350', $capturedPrompt);
        $this->assertStringNotContainsString('B_SECRET', $capturedPrompt);
        $this->assertStringContainsString('২১০০', (string) $run->draft_text);
        $this->assertStringContainsString('১৩৫০', (string) $run->draft_text);
    }

    // ------------------------------------------------------------------ 10. Old memory vs new customer correction

    public function test_new_shorter_address_phone_and_explicit_name_correction_overwrite_stale_draft_and_customer_record(): void
    {
        $cust = Customer::create([
            'business_id' => $this->sellerA->id,
            'name' => 'পুরোনো নাম',
            'phone' => '01711112222',
            'address' => 'গ্রাম: বসুন্ধরা আবাসিক এলাকা ব্লক সি, থানা: ভাটারা, জেলা: ঢাকা',
        ]);
        $conv = $this->makeConv($this->sellerA, [
            'customer_id' => $cust->id,
            'customer_name' => 'পুরোনো নাম',
            'customer_phone' => '01711112222',
            'customer_address' => 'গ্রাম: বসুন্ধরা আবাসিক এলাকা ব্লক সি, থানা: ভাটারা, জেলা: ঢাকা',
            'state_data' => [
                'customer_history_hydrated' => true,
                'parsed_customer' => [
                    'name' => 'পুরোনো নাম',
                    'phone' => '01711112222',
                    'village' => 'বসুন্ধরা আবাসিক এলাকা ব্লক সি',
                    'thana' => 'ভাটারা',
                    'district' => 'ঢাকা',
                    'full_address' => 'গ্রাম: বসুন্ধরা আবাসিক এলাকা ব্লক সি, থানা: ভাটারা, জেলা: ঢাকা',
                ],
                'ai_order_draft' => [
                    'customer_name' => 'পুরোনো নাম',
                    'customer_phone' => '01711112222',
                    'customer_address' => 'গ্রাম: বসুন্ধরা আবাসিক এলাকা ব্লক সি, থানা: ভাটারা, জেলা: ঢাকা',
                ],
            ],
        ]);

        // Customer sends a SHORTER corrected address, NEW phone, and EXPLICIT corrected name!
        $msg = ChatMessage::create([
            'business_id' => $this->sellerA->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'আমার নাম তানিয়া আক্তার, নতুন নম্বর 01899887766, গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা',
            'status' => 'sent',
        ]);

        $this->bindFakeLlm(function (LLMRequest $req) {
            if (str_contains((string) $req->systemPrompt, 'Turn Understanding Prompt')) {
                return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                    'language' => 'bn',
                    'normalized_text' => 'নতুন তথ্য আপডেট',
                    'intents' => ['collect_info'],
                    'product_refs' => [],
                    'entities' => ['size' => null, 'color' => null, 'quantity' => null, 'phone' => '01899887766', 'address' => 'গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা', 'area' => 'মিরপুর', 'order_id' => null, 'budget' => null],
                    'sentiment' => 'calm',
                    'is_follow_up_to_previous' => true,
                    'needs_clarification' => false,
                    'wants_human' => false,
                    'risk_flags' => [],
                    'confidence' => 0.95,
                ]);
            }

            return new LLMResponse(ok: true, provider: 'fake', model: 'fake-light', json: [
                'action' => 'reply',
                'text' => 'ধন্যবাদ তানিয়া আক্তার, আপনার নতুন ঠিকানা ও মোবাইল নম্বর আপডেট করে নিয়েছি।',
                'quick_replies' => [],
                'used_negotiation_offer' => null,
            ]);
        });

        app(AiPipelineOrchestrator::class)->runForConversation($conv->id, $msg->id);

        $freshConv = $conv->fresh();
        $freshCust = $cust->fresh();
        $draft = (array) (($freshConv->state_data ?? [])['ai_order_draft'] ?? []);

        // Authoritative Conversation, open draft, AND seller-owned Customer MUST all reflect the new corrections!
        $this->assertSame('01899887766', $freshConv->customer_phone);
        $this->assertSame('01899887766', $draft['customer_phone']);
        $this->assertSame('01899887766', $freshCust->phone);
        $this->assertSame('01711112222', $freshConv->state_data['parsed_customer']['alt_phone']);

        $this->assertStringContainsString('মিরপুর', (string) $freshConv->customer_address);
        $this->assertStringNotContainsString('বসুন্ধরা', (string) $freshConv->customer_address);
        $this->assertStringContainsString('মিরপুর', (string) $draft['customer_address']);
        $this->assertStringContainsString('মিরপুর', (string) $freshCust->address);

        $this->assertSame('তানিয়া আক্তার', $freshConv->customer_name);
        $this->assertSame('তানিয়া আক্তার', $draft['customer_name']);
        $this->assertSame('তানিয়া আক্তার', $freshCust->name);
    }
}
