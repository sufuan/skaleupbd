<?php

namespace Tests\Feature;

use App\Models\AiRule;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\CourierMethod;
use App\Models\Customer;
use App\Models\Handoff;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\Pipeline\BrainRuleEngine;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\PurchaseIntentClassifier;
use App\Services\Ai\Tools\GetDeliveryInfoTool;
use App\Services\Ai\Tools\LookupOrderStatusTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\RuralAddressParser;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 14 Comprehensive Multi-Seller AI Hardening Suite (Test Groups A–G).
 */
class MultiSellerAiHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $sitara;

    private Business $mensStore;

    private Product $sitaraThreePiece;

    private Product $mensPanjabi;

    private Product $mensWallet;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->sitara = Business::create(['name' => 'Sitara Fashion', 'public_id' => 'SN-ISO-A']);
        $this->mensStore = Business::create(['name' => 'Punjabi & Wallet Store', 'public_id' => 'SN-ISO-B']);

        app(TokenService::class)->manualCredit($this->sitara->id, 20, 'Test seed', null);
        app(TokenService::class)->manualCredit($this->mensStore->id, 20, 'Test seed', null);

        foreach ([$this->sitara, $this->mensStore] as $b) {
            SellerSetting::create([
                'business_id' => $b->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'full_auto',
                'tiktok_enabled' => true,
            ]);
        }

        $this->sitaraThreePiece = Product::create([
            'business_id' => $this->sitara->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'SIT-3P',
            'aliases' => 'থ্রি পিস, কম্বো',
            'price' => 1200,
            'stock_qty' => 20,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
            'sale_type' => 'combo',
            'units_per_pack' => 3,
        ]);

        // Inactive product on Sitara should never be returned by SearchProductsTool
        Product::create([
            'business_id' => $this->sitara->id,
            'name' => 'Archived Saree',
            'sku' => 'SIT-OLD',
            'price' => 2500,
            'stock_qty' => 5,
            'manage_stock' => true,
            'is_active' => false,
        ]);

        $this->mensPanjabi = Product::create([
            'business_id' => $this->mensStore->id,
            'name' => 'Premium Cotton Panjabi',
            'sku' => 'MEN-PNJ',
            'aliases' => 'পাঞ্জাবি, panjabi',
            'price' => 1500,
            'stock_qty' => 12,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->mensWallet = Product::create([
            'business_id' => $this->mensStore->id,
            'name' => 'Classic Leather Wallet',
            'sku' => 'MEN-WLT',
            'aliases' => 'ওয়ালেট, wallet',
            'price' => 650,
            'stock_qty' => 15,
            'manage_stock' => true,
            'is_active' => true,
        ]);
    }

    /** Test Group A: Strict Seller Isolation (Catalog, Search, Prompt Hygiene, Settings, Validator). */
    public function test_group_a_strict_seller_isolation(): void
    {
        // 1. Prompt hygiene: v3.md must contain ZERO hardcoded demo Panjabi/Wallet/Earbuds products
        $v3Prompt = (string) file_get_contents(base_path('prompts/reply_generator/v3.md'));
        $this->assertStringNotContainsString('Cotton Panjabi', $v3Prompt);
        $this->assertStringNotContainsString('Leather Wallet', $v3Prompt);
        $this->assertStringNotContainsString('Wireless Earbuds', $v3Prompt);

        // 2. SearchProductsTool strictly returns ONLY active products belonging to Sitara Fashion
        $search = app(SearchProductsTool::class);
        $sitaraResults = $search->execute($this->sitara->id, ['query' => '', 'limit' => 10]);
        $sitaraNames = array_column($sitaraResults['products'] ?? [], 'name');
        $this->assertContains('৩ পিস ১২০০ টাকা', $sitaraNames);
        $this->assertNotContains('Premium Cotton Panjabi', $sitaraNames);
        $this->assertNotContains('Classic Leather Wallet', $sitaraNames);
        $this->assertNotContains('Archived Saree', $sitaraNames);

        // 3. ReplyValidator REJECTS suggesting "পাঞ্জাবি বা ওয়ালেট" for Sitara Fashion!
        $validator = app(ReplyValidator::class);
        $leakCheck = $validator->validate(
            businessId: $this->sitara->id,
            replyText: 'দুঃখিত আপু, শাড়ি নেই। তবে অন্য কোনো পাঞ্জাবি বা ওয়ালেট দেখতে চাইলে বলতে পারেন।',
            understanding: ['intents' => ['stock'], 'language' => 'bn'],
            toolTraces: [],
            customerMessages: ['আপু শাড়ি আছে?'],
        );
        $this->assertFalse($leakCheck['passed']);
        $this->assertTrue(
            collect($leakCheck['violations'])->contains(fn ($v) => str_starts_with((string) $v, 'cross_seller_or_unlisted_product:'))
        );

        // 4. ReplyValidator ALLOWS politely saying "আমাদের কাছে শাড়ি নেই" + offering Sitara's OWN 3-piece!
        $cleanCheck = $validator->validate(
            businessId: $this->sitara->id,
            replyText: 'দুঃখিত আপু, আমাদের কাছে শাড়ি নেই। তবে আমাদের ৩ পিস কম্বো কালেকশন আছে, দেখতে চান?',
            understanding: ['intents' => ['stock'], 'language' => 'bn'],
            toolTraces: [],
            customerMessages: ['আপু শাড়ি আছে?'],
        );
        $this->assertTrue($cleanCheck['passed'], 'Unexpected violations: '.json_encode($cleanCheck['violations']));

        // 5. SettingsService::bizGet() NEVER leaks legacy global private settings across tenants
        $settings = app(SettingsService::class);
        $settings->set('channels.business_id', $this->mensStore->id);
        $settings->set('business.mobile', '01999999999');
        $settings->set('ai.training', ['shop_tone' => 'mens-only-legacy']);

        $this->assertSame('', $settings->shopContact($this->sitara->id, 'mobile'));
        $this->assertSame([], $settings->bizGet($this->sitara->id, "ai.{$this->sitara->id}.training", 'ai.training', []));
        $this->assertSame('01999999999', $settings->shopContact($this->mensStore->id, 'mobile'));
    }

    /** Test Group B: Conversation Context, Memory & Bangladeshi Name Parsing. */
    public function test_group_b_customer_memory_and_bangladeshi_name_parsing(): void
    {
        $parser = app(RuralAddressParser::class);

        // Valid Bangladeshi names must NOT be rejected as synthetic or location tokens!
        $this->assertFalse($parser->isSyntheticName('মোঃ সোহেল পাঠান'));
        $this->assertFalse($parser->isSyntheticName('আবু বকর সিদ্দিক খান'));
        $this->assertFalse($parser->isLocationToken('মোঃ পলাশ'));
        $this->assertFalse($parser->isLocationToken('পলাশ আহমেদ'));
        $this->assertFalse($parser->isLocationToken('বিশ্বনাথ রায়'));
        // Standalone district/thana still properly rejected as location token
        $this->assertTrue($parser->isLocationToken('ঢাকা'));

        // Unlabelled name paired with mobile number extracted cleanly
        $extracted = $parser->extractRealName('তানভীর আহমেদ, 01712345678, মিরপুর ১০, ঢাকা');
        $this->assertSame('তানভীর আহমেদ', $extracted);

        // ContextBuilder falls back to Customer profile phone/address and preserves recent messages
        $customer = Customer::create([
            'business_id' => $this->sitara->id,
            'name' => 'তানভীর আহমেদ',
            'phone' => '01712345678',
            'address' => 'মিরপুর ১০, ঢাকা',
        ]);
        $conv = Conversation::create([
            'business_id' => $this->sitara->id,
            'channel' => 'facebook',
            'customer_id' => $customer->id,
            'customer_name' => 'তানভীর আহমেদ',
            'last_message_at' => now(),
        ]);
        $ctx = app(ContextBuilder::class)->build($conv);
        $this->assertStringContainsString('01712345678', $ctx['prompt_text']);
        $this->assertStringContainsString('মিরপুর ১০, ঢাকা', $ctx['prompt_text']);
    }

    /** Test Group C: Prevent Unnecessary Human Handoffs & False Rule Triggers. */
    public function test_group_c_no_unnecessary_human_handoff_on_normal_messages(): void
    {
        $conv = Conversation::create([
            'business_id' => $this->sitara->id,
            'channel' => 'facebook',
            'customer_name' => 'রহিমা',
            'product_id' => $this->sitaraThreePiece->id,
            'last_message_at' => now(),
        ]);
        $sellerSetting = SellerSetting::where('business_id', $this->sitara->id)->firstOrFail();
        $policy = app(PolicyEngine::class);

        // 1. Polite acknowledgement ("ঠিক আছে ভাইয়া, সমস্যা নেই") must NEVER trigger customer_requested handoff!
        $resAck = $policy->evaluatePostUnderstanding(
            $conv,
            $sellerSetting,
            [
                'intents' => ['acknowledgement'],
                'language' => 'bn',
                'sentiment' => 'calm',
                'wants_human' => true, // even if LLM hallucinates wants_human=true!
                'needs_clarification' => false,
                'risk_flags' => [],
                'entities' => [],
            ],
            'ঠিক আছে ভাইয়া, সমস্যা নেই',
        );
        $this->assertSame('generate', $resAck['action']);

        // 2. Explicit human request ("মানুষের সঙ্গে কথা বলতে চাই") STILL triggers handoff cleanly!
        $resHuman = $policy->evaluatePostUnderstanding(
            $conv,
            $sellerSetting,
            [
                'intents' => ['talk_human'],
                'language' => 'bn',
                'sentiment' => 'calm',
                'wants_human' => true,
                'needs_clarification' => false,
                'risk_flags' => [],
                'entities' => [],
            ],
            'মানুষের সঙ্গে কথা বলতে চাই',
        );
        $this->assertSame('hard_handoff', $resHuman['action']);
        $this->assertSame('customer_requested', $resHuman['reason']);

        // 3. Default BrainRuleEngine keyword handover rules do NOT falsely intercept normal commerce queries
        AiRule::create([
            'business_id' => $this->sitara->id,
            'name' => 'Damaged or defective product',
            'trigger_type' => 'keyword',
            'match_text' => 'নষ্ট, ভাঙা',
            'action' => 'handover',
            'active' => true,
        ]);
        AiRule::create([
            'business_id' => $this->sitara->id,
            'name' => 'Reserve or hold request',
            'trigger_type' => 'keyword',
            'match_text' => 'রেখে দেন',
            'action' => 'handover',
            'active' => true,
        ]);

        $brain = app(BrainRuleEngine::class);
        $qQuality = $brain->evaluate($this->sitara->id, 'রং নষ্ট হবে না তো?', $conv, $this->sitaraThreePiece, ['intents' => ['authenticity']]);
        $this->assertFalse($qQuality['enforced'] && $qQuality['action'] === 'handover');

        $qBargain = $brain->evaluate($this->sitara->id, '১২০০ টাকায় রেখে দেন', $conv, $this->sitaraThreePiece, ['intents' => ['bargain']]);
        $this->assertFalse($qBargain['enforced'] && $qBargain['action'] === 'handover');
    }

    /** Test Group D: Purchase Intent & Order Creation Readiness vs Bare Address Block. */
    public function test_group_d_purchase_intent_complete_details_vs_bare_address(): void
    {
        $classifier = app(PurchaseIntentClassifier::class);
        $conv = Conversation::create([
            'business_id' => $this->sitara->id,
            'channel' => 'facebook',
            'customer_name' => 'রাকিব',
            'product_id' => $this->sitaraThreePiece->id,
            'last_message_at' => now(),
        ]);

        // 1. Bare area-only without phone & without purchase verb MUST be blocked
        $bareArea = $classifier->evaluate($conv, 'ঢাকা, মিরপুর ১০', null);
        $this->assertFalse($bareArea['has_valid_purchase_intent']);

        // 2. Complete checkout details (name + valid 11-digit phone + address) with product focus MUST pass!
        $completeDetails = $classifier->evaluate($conv, 'রাকিব হাসান, 01712345678, মিরপুর ১০, ঢাকা', null);
        $this->assertTrue($completeDetails['has_valid_purchase_intent']);
        $this->assertSame('complete_checkout_details_with_product', $completeDetails['reason']);

        // 3. Explicit Bangla purchase verbs ("নিব", "অর্ডার করলাম", "বুক করেন", "অর্ডার করব, ডেলিভারি কবে হবে জানতে চাচ্ছি")
        foreach (['নিব', 'একটা দেন', 'অর্ডার করলাম', 'বুক করেন', 'আমি অর্ডার করব, ডেলিভারি কবে হবে জানতে চাচ্ছি'] as $phrase) {
            $res = $classifier->evaluate($conv, $phrase, null);
            $this->assertTrue($res['has_valid_purchase_intent'], "Expected purchase intent for: {$phrase}");
        }
    }

    /** Test Group E: Order History, Real Courier Status Accuracy & Delivery Area Coverage. */
    public function test_group_e_order_history_and_real_courier_status_grounding(): void
    {
        $cm = CourierMethod::create([
            'business_id' => $this->sitara->id,
            'name' => 'Steadfast',
            'courier_type' => 'STEADFAST',
            'is_active' => true,
            'charge_inside_dhaka' => 80,
            'charge_outside_dhaka' => 150,
        ]);

        // Store order phone with +88 prefix to verify PhoneNormalizer::variants() matching!
        $order = Order::create([
            'business_id' => $this->sitara->id,
            'invoice_no' => 'ORD-2701-0099',
            'customer_name' => 'তাসনিম',
            'customer_phone' => '+8801712345678',
            'customer_address' => 'বাড্ডা, ঢাকা',
            'status' => 'Shipped',
            'courier_method_id' => $cm->id,
            'courier_status' => 'In Transit',
            'booking_status' => 'booked',
            'consignment_id' => 'SF-998877',
            'tracking_id' => 'TRK-998877',
            'subtotal' => 1200,
            'delivery_charge' => 80,
            'grand_total' => 1280,
            'shipped_at' => now()->subDay(),
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $this->sitaraThreePiece->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'qty' => 1,
            'price' => 1200,
        ]);

        $conv = Conversation::create([
            'business_id' => $this->sitara->id,
            'channel' => 'tiktok',
            'customer_name' => 'তাসনিম',
            'customer_phone' => '01712345678',
            'last_message_at' => now(),
        ]);

        // 1. LookupOrderStatusTool finds the order across phone format variants & exposes real courier status
        $lookup = app(LookupOrderStatusTool::class)->execute($this->sitara->id, ['conversation_id' => $conv->id]);
        $this->assertTrue($lookup['allowed']);
        $this->assertSame(1, $lookup['count']);
        $ord = $lookup['orders'][0];
        $this->assertSame('ORD-2701-0099', $ord['invoice_no']);
        $this->assertTrue($ord['handed_to_courier']);
        $this->assertSame('Steadfast', $ord['courier_name']);
        $this->assertSame('In Transit', $ord['courier_status']);
        $this->assertSame('TRK-998877', $ord['tracking_id']);
        $this->assertSame('৩–৫ দিন', $ord['estimated_delivery_window']);
        $this->assertStringContainsString('Steadfast', (string) $ord['status_summary_bn']);

        // 2. Cross-seller isolation: Mens Store CANNOT look up Sitara Fashion's order!
        $crossLookup = app(LookupOrderStatusTool::class)->execute($this->mensStore->id, ['invoice_no' => 'ORD-2701-0099']);
        $this->assertSame(0, $crossLookup['count']);

        // 3. ReplyValidator REJECTS lying "আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি" when handed_to_courier = true!
        $validator = app(ReplyValidator::class);
        $lieCheck = $validator->validate(
            businessId: $this->sitara->id,
            replyText: 'দুঃখিত ভাইয়া, আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি।',
            understanding: ['intents' => ['order_status'], 'language' => 'bn'],
            toolTraces: [['tool' => 'LookupOrderStatusTool', 'ok' => true, 'result' => $lookup]],
            customerMessages: ['ভাই আমার পার্সেল কবে আসবে?'],
        );
        $this->assertFalse($lieCheck['passed']);
        $this->assertContains('contradicts_courier_status', $lieCheck['violations']);

        // 4. GetDeliveryInfoTool recognizes extended Dhaka areas (বাড্ডা, রামপুরা, বসুন্ধরা) as inside_dhaka
        $del = app(GetDeliveryInfoTool::class)->execute($this->sitara->id, ['area' => 'বাড্ডা, ঢাকা']);
        $this->assertSame('inside_dhaka', $del['matched_zone']);
        $this->assertSame('৩–৫ দিন', $del['estimated_delivery_window']);
    }
}
