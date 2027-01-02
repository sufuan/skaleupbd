<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Policy;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\MerchantPublicProfileService;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Ai\Tools\GetShopPolicyTool;
use App\Services\Ai\Tools\LookupOrderStatusTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\Ai\Tools\UpdateOrderDetailsTool;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Permanent 12-Area Unified Brain Regression Suite & Production Deployment Gate.
 *
 * Covers EVERY mandatory feature across TikTok, Messenger (Facebook), WhatsApp, and Instagram:
 *   1. Order Creation (real DB order + stock reservation + combo pricing + fake-confirm block)
 *   2. Mandatory Info Collection (Name, Phone, Village, Thana, District — one-message checklist)
 *   3. COD & Payment Policy (single source of truth + block fabricated advance requirement)
 *   4. Order Cancellation (30-min policy + courier status check + backend-only confirmation + message delete != cancel)
 *   5. Return / Refund / Exchange Policy (distinct policies + no unnecessary handoff)
 *   6. Seller Isolation (catalog, settings, policies, orders, cancellation tenant isolation)
 *   7. Product Availability & Recommendation (no unlisted/foreign products, honest out-of-stock)
 *   8. Order Tracking & Real Courier Status (exact courier name/tracking + contradiction block)
 *   9. Context Retention & No Re-asking (already-collected customer data persisted & never re-asked)
 *  10. Human Handoff (genuine escalation vs polite ack & normal cancellation/policy queries)
 *  11. Merchant Public Profile & Sensitive Data Protection (allowlist public info, block bank/keys)
 *  12. Cross-Channel Parity (TikTok, Facebook Messenger, WhatsApp, Instagram share 1 Unified Brain)
 */
class UnifiedBrainRegressionSuiteTest extends TestCase
{
    use RefreshDatabase;

    private Business $sellerA;

    private Business $sellerB;

    private Product $comboDress;

    private Product $outOfStockDress;

    private Product $sellerBWatch;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->sellerA = Business::create([
            'name' => 'Sitara Fashion',
            'public_id' => 'SN-REG-A',
            'phone' => '01410213215',
            'email' => 'getsitarafashion@gmail.com',
            'address' => 'Vai Vai Plaza, Banti Bazar, Narayanganj',
        ]);
        app(SettingsService::class)->set("business.{$this->sellerA->id}.website", 'https://sitarafashion.example.com');

        $this->sellerB = Business::create([
            'name' => 'Dhaka Watch House',
            'public_id' => 'SN-REG-B',
            'phone' => '01811223344',
            'email' => 'support@dhakawatch.example.com',
            'address' => 'Bashundhara City, Dhaka',
        ]);

        app(TokenService::class)->manualCredit($this->sellerA->id, 50, 'Regression seed', null);
        app(TokenService::class)->manualCredit($this->sellerB->id, 50, 'Regression seed', null);

        foreach ([$this->sellerA, $this->sellerB] as $biz) {
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'full_auto',
                'tiktok_enabled' => true,
            ]);
        }

        // Seller A: Full COD, NO advance, 30-min default cancellation window, explicit Return & Exchange policies
        $settings = app(SettingsService::class);
        $settings->set("ai.{$this->sellerA->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '',
            'delivery_inside' => 80,
            'delivery_outside' => 130,
            'return_rule' => 'ডেলিভারি ম্যানের সামনে চেক করে পছন্দ না হলে কুরিয়ার চার্জ দিয়ে রিটার্ন করতে পারবেন।',
            'exchange_rule' => 'সাইজ বা রঙ সমস্যা হলে ৩ দিনের মধ্যে এক্সচেঞ্জ করা যাবে।',
            'opening_hours' => '24/7',
        ]);

        // Seller B: Requires 150 BDT advance & custom 60-min cancellation window
        $settings->set("ai.{$this->sellerB->id}.training", [
            'cod_enabled' => true,
            'advance_amount' => '150 টাকা',
            'cancellation_window_minutes' => 60,
            'delivery_inside' => 60,
            'delivery_outside' => 120,
        ]);

        Policy::create([
            'business_id' => $this->sellerA->id,
            'type' => 'refund',
            'title' => 'Refund Policy',
            'content' => 'অগ্রিম পেমেন্ট থাকলে ক্যানসেল বা রিটার্ন যাচাই শেষে ৩-৫ কর্মদিবসে বিকাশে রিফান্ড করা হয়।',
            'is_active' => true,
        ]);

        $this->comboDress = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => '৩ পিস থ্রি-পিস কম্বো',
            'sku' => 'REG-3PC',
            'aliases' => 'থ্রি পিস, কম্বো, জামা',
            'price' => 1200,
            'stock_qty' => 25,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
            'sale_type' => 'combo',
            'units_per_pack' => 3,
        ]);

        $this->outOfStockDress = Product::create([
            'business_id' => $this->sellerA->id,
            'name' => 'রেশমি কাতান থ্রি-পিস',
            'sku' => 'REG-OOS',
            'price' => 2400,
            'stock_qty' => 0,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $this->sellerBWatch = Product::create([
            'business_id' => $this->sellerB->id,
            'name' => 'Classic Steel Watch',
            'sku' => 'DWH-01',
            'aliases' => 'ঘড়ি, watch',
            'price' => 1800,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);
    }

    /** Area 1: Real Order Creation, Combo Pricing Integrity & Fake Order Confirmation Block. */
    public function test_area_1_order_creation_combo_pricing_and_fake_confirmation_block(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'tiktok', 'অর্ডার কনফার্ম করুন');
        $conv->state_data = ['commerce_state' => ConversationStateMachine::AWAITING_CONFIRMATION];
        $conv->save();

        $tool = app(CreateOrderDraftTool::class);

        // Step 1: Summary awaiting confirmation (1 combo set = 1200 BDT, NEVER 3600 BDT!)
        $summary = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->comboDress->id,
            'quantity' => 1,
            'customer_name' => 'করিম মিয়া',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $summary['status']);
        $this->assertSame(1200.0, (float) $summary['subtotal']);
        $this->assertSame(1, (int) $summary['items'][0]['quantity']);

        // Step 2: Confirm order -> creates REAL DB Order + reserves stock
        $created = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->comboDress->id,
            'quantity' => 1,
            'customer_name' => 'করিম মিয়া',
            'customer_phone' => '01712345678',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $created['status']);
        $this->assertNotEmpty($created['invoice_no']);
        $order = Order::find($created['order_id']);
        $this->assertNotNull($order);
        $this->assertSame(1200.0, (float) $order->subtotal);
        $this->assertSame(1, (int) $this->comboDress->fresh()->reserved_qty);

        // Step 3: ReplyValidator MUST block claiming order confirmed without real order_created trace
        $validator = app(ReplyValidator::class);
        $fakeCheck = $validator->validate(
            $this->sellerA->id,
            'ধন্যবাদ ভাইয়া, আপনার অর্ডারটি কনফার্ম করা হয়েছে।',
            ['language' => 'bn', 'intents' => ['place_order']],
            [],
            ['অর্ডার করব']
        );
        $this->assertFalse($fakeCheck['passed']);
        $this->assertContains('fake_order_confirmation', $fakeCheck['violations']);
    }

    /** Area 2: Mandatory Info Collection (Name, Phone, Village, Thana, District — One-Message Checklist). */
    public function test_area_2_mandatory_info_one_message_checklist_no_reasking(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'facebook', 'এই কম্বোটা অর্ডার করব');
        $tool = app(CreateOrderDraftTool::class);

        // Customer gave Name + Phone + District ONLY -> must ask ONLY missing Village + Thana in ONE message!
        $res = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->comboDress->id,
            'quantity' => 1,
            'customer_name' => 'রাকিব হাসান',
            'customer_phone' => '01799887766',
            'customer_address' => 'জেলা: বগুড়া',
            'confirmed' => false,
        ]);

        $this->assertSame('collect_more', $res['status']);
        $this->assertSame('PROVIDED', $res['mandatory_checklist']['name']);
        $this->assertSame('PROVIDED', $res['mandatory_checklist']['phone']);
        $this->assertSame('PROVIDED', $res['mandatory_checklist']['district']);
        $this->assertSame('MISSING', $res['mandatory_checklist']['village']);
        $this->assertSame('MISSING', $res['mandatory_checklist']['thana']);
        $this->assertStringContainsString('গ্রাম/এলাকা', $res['ask_all_missing_bn']);
        $this->assertStringContainsString('থানা/উপজেলা', $res['ask_all_missing_bn']);
        // Must NOT re-ask already provided Name, Phone, or District!
        $this->assertStringNotContainsString('মোবাইল নম্বর', $res['ask_all_missing_bn']);
        $this->assertStringNotContainsString('নাম', $res['ask_all_missing_bn']);

        // Invalid phone number rejected cleanly
        $badPhone = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->comboDress->id,
            'customer_name' => 'রাকিব হাসান',
            'customer_phone' => '01234',
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'confirmed' => false,
        ]);
        $this->assertSame('collect_more', $badPhone['status']);
        $this->assertNotNull($badPhone['phone_error']);
    }

    /** Area 3: COD & Advance Payment Policy (Single Source of Truth + No Fabricated Advance). */
    public function test_area_3_cod_and_payment_policy_accuracy(): void
    {
        $profileSvc = app(MerchantPublicProfileService::class);
        $validator = app(ReplyValidator::class);

        // Seller A: Full COD, NO advance required
        $profileA = $profileSvc->forBusiness($this->sellerA->id);
        $this->assertTrue($profileA['cod_enabled']);
        $this->assertFalse($profileA['advance_required']);
        $this->assertStringContainsString('অগ্রিম টাকা দিতে হবে না', $profileA['payment_policy_bn']);

        // Fabricated advance claim on Seller A MUST be blocked by ReplyValidator!
        $badReply = $validator->validate(
            $this->sellerA->id,
            'অর্ডার কনফার্ম করতে অগ্রিম টাকা দিতে হবে।',
            ['language' => 'bn', 'intents' => ['policy']],
            [],
            ['অগ্রিম টাকা দিতে হবে?']
        );
        $this->assertFalse($badReply['passed']);
        $this->assertContains('contradicts_cod_no_advance_policy', $badReply['violations']);

        // Accurate COD reply on Seller A MUST PASS!
        $goodReply = $validator->validate(
            $this->sellerA->id,
            'না ভাইয়া, কোনো অগ্রিম টাকা দিতে হবে না। সম্পূর্ণ ক্যাশ অন ডেলিভারিতে অর্ডার করতে পারবেন।',
            ['language' => 'bn', 'intents' => ['policy']],
            [],
            ['অগ্রিম টাকা দিতে হবে?']
        );
        $this->assertTrue($goodReply['passed'], implode(', ', $goodReply['violations']));

        // Seller B: Requires 150 BDT advance -> profile accurately reflects advance_required=true!
        $profileB = $profileSvc->forBusiness($this->sellerB->id);
        $this->assertTrue($profileB['advance_required']);
        $this->assertStringContainsString('150 টাকা', $profileB['payment_policy_bn']);
    }

    /** Area 4: Order Cancellation Integrity (30-Min Policy, Courier Check, Multi-Order, Fake-Cancel Block & Message Delete != Cancel). */
    public function test_area_4_order_cancellation_30_min_courier_backend_and_message_delete_safety(): void
    {
        $tool = app(UpdateOrderDetailsTool::class);
        $validator = app(ReplyValidator::class);

        // 4a. Order within 30 minutes & pre-courier -> REAL backend cancellation!
        $conv1 = $this->makeConversation($this->sellerA->id, 'tiktok', 'অর্ডারটা ক্যানসেল করে দেন', '01711112222');
        $freshOrder = $this->createOrder($this->sellerA->id, 'ORD-CANC-10', '01711112222', 'Processing', now()->subMinutes(10));
        $conv1->state_data = ['ai_last_order' => ['order_id' => $freshOrder->id]];
        $conv1->save();

        $resOk = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv1->id,
            'cancel' => true,
        ]);
        $this->assertSame('order_cancelled', $resOk['status']);
        $this->assertTrue($resOk['cancellation_allowed']);
        $this->assertSame('Cancelled', $freshOrder->fresh()->status);

        // 4b. Order older than 30 minutes (35 min) -> DENIED with exact Bengali 30-min + return-to-delivery-man policy!
        $conv2 = $this->makeConversation($this->sellerA->id, 'facebook', 'অর্ডার ক্যানসেল করেন', '01711113333');
        $oldOrder = $this->createOrder($this->sellerA->id, 'ORD-CANC-35', '01711113333', 'Processing', now()->subMinutes(35));
        $conv2->state_data = ['ai_last_order' => ['order_id' => $oldOrder->id]];
        $conv2->save();

        $resExpired = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv2->id,
            'cancel' => true,
        ]);
        $this->assertSame('cancellation_window_expired', $resExpired['status']);
        $this->assertFalse($resExpired['cancellation_allowed']);
        $this->assertStringContainsString('৩০ মিনিট', $resExpired['policy_message_bn']);
        $this->assertStringContainsString('রিটার্ন', $resExpired['policy_message_bn']);
        $this->assertSame('Processing', $oldOrder->fresh()->status);

        // 4c. Seller B custom 60-minute window allows cancelling a 45-minute-old order independently!
        $convB = $this->makeConversation($this->sellerB->id, 'whatsapp', 'অর্ডার বাতিল করেন', '01811114444');
        $orderB45 = $this->createOrder($this->sellerB->id, 'ORD-B-45', '01811114444', 'Pending', now()->subMinutes(45));
        $convB->state_data = ['ai_last_order' => ['order_id' => $orderB45->id]];
        $convB->save();

        $resBOk = $tool->execute($this->sellerB->id, [
            'conversation_id' => $convB->id,
            'cancel' => true,
        ]);
        $this->assertSame('order_cancelled', $resBOk['status']);
        $this->assertSame('Cancelled', $orderB45->fresh()->status);

        // 4d. Order already handed to courier -> DENIED even if within 10 minutes!
        $conv3 = $this->makeConversation($this->sellerA->id, 'instagram', 'অর্ডার বাতিল করুন', '01711115555');
        $shippedOrder = $this->createOrder($this->sellerA->id, 'ORD-SHIP-10', '01711115555', 'Shipped', now()->subMinutes(10), 'CN-998877', 'Steadfast');
        $conv3->state_data = ['ai_last_order' => ['order_id' => $shippedOrder->id]];
        $conv3->save();

        $resShipped = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv3->id,
            'cancel' => true,
        ]);
        $this->assertSame('already_shipped', $resShipped['status']);
        $this->assertFalse($resShipped['cancellation_allowed']);
        $this->assertStringContainsString('কুরিয়ারে', $resShipped['policy_message_bn']);
        $this->assertSame('Shipped', $shippedOrder->fresh()->status);

        // 4e. Multiple active orders without invoice_no -> asks which invoice, cancels NEITHER!
        $conv4 = $this->makeConversation($this->sellerA->id, 'tiktok', 'অর্ডার ক্যানসেল করেন', '01711116666');
        $ordM1 = $this->createOrder($this->sellerA->id, 'ORD-MULTI-1', '01711116666', 'Pending', now()->subMinutes(5));
        $ordM2 = $this->createOrder($this->sellerA->id, 'ORD-MULTI-2', '01711116666', 'Processing', now()->subMinutes(2));

        $resMulti = $tool->execute($this->sellerA->id, [
            'conversation_id' => $conv4->id,
            'cancel' => true,
        ]);
        $this->assertSame('multiple_orders_select', $resMulti['status']);
        $this->assertSame('Pending', $ordM1->fresh()->status);
        $this->assertSame('Processing', $ordM2->fresh()->status);

        // 4f. Fake cancellation claim WITHOUT real UpdateOrderDetailsTool::order_cancelled MUST BE BLOCKED!
        $fakeCancel = $validator->validate(
            $this->sellerA->id,
            'ঠিক আছে ভাইয়া, আপনার অর্ডারটি বাতিল করা হয়েছে। আর কোনো সাহায্য লাগবে কি?',
            ['language' => 'bn', 'intents' => ['cancel_order']],
            [['tool' => 'LookupOrderStatusTool', 'result' => ['allowed' => true, 'count' => 0, 'orders' => []]]],
            ['অর্ডারটা ক্যানসেল করে দেন']
        );
        $this->assertFalse($fakeCancel['passed']);
        $this->assertContains('fake_order_cancellation', $fakeCancel['violations']);

        // 4g. Policy denial reply ("ক্যানসেল করা সম্ভব নয়") MUST NOT trip fake_order_cancellation!
        $denialReply = $validator->validate(
            $this->sellerA->id,
            'ভাইয়া, অর্ডার করার পর ৩০ মিনিটের সময়সীমা পার হয়ে যাওয়ায় এখন সরাসরি ক্যানসেল করা সম্ভব নয়। তবে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে রিটার্ন করতে পারবেন।',
            ['language' => 'bn', 'intents' => ['cancel_order']],
            [['tool' => 'UpdateOrderDetailsTool', 'result' => $resExpired]],
            ['অর্ডারটা ক্যানসেল করে দেন']
        );
        $this->assertTrue($denialReply['passed'], implode(', ', $denialReply['violations']));

        // 4h. Message Deletion != Order Cancellation: deleting a customer's chat message leaves Order intact!
        $convDel = $this->makeConversation($this->sellerA->id, 'tiktok', 'আমি অর্ডার করেছি', '01711117777');
        $ordDel = $this->createOrder($this->sellerA->id, 'ORD-DEL-SAFE', '01711117777', 'Processing', now()->subMinutes(5));
        ChatMessage::where('conversation_id', $convDel->id)->delete();
        $this->assertSame('Processing', $ordDel->fresh()->status);
    }

    /** Area 5: Return / Refund / Exchange Policy Distinction & No Unnecessary Handoff. */
    public function test_area_5_return_exchange_refund_policies_and_policy_engine(): void
    {
        $policyTool = app(GetShopPolicyTool::class)->execute($this->sellerA->id, ['type' => 'all']);
        $pub = $policyTool['merchant_public_profile'];
        $this->assertStringContainsString('রিটার্ন', $pub['return_policy_bn']);
        $this->assertStringContainsString('এক্সচেঞ্জ', $pub['exchange_policy_bn']);
        $this->assertStringContainsString('রিফান্ড', $pub['refund_policy_bn']);
        $this->assertSame(30, $pub['cancellation_window_minutes']);

        // Informational return policy question should NOT hard-handoff!
        $conv = $this->makeConversation($this->sellerA->id, 'tiktok', 'পছন্দ না হলে রিটার্ন করা যাবে?');
        $settingA = SellerSetting::where('business_id', $this->sellerA->id)->firstOrFail();
        $decision = app(PolicyEngine::class)->evaluatePostUnderstanding(
            $conv,
            $settingA,
            [
                'intents' => ['return_refund'],
                'sentiment' => 'calm',
                'risk_flags' => [],
                'wants_human' => false,
                'language' => 'bn',
            ],
            'পছন্দ না হলে রিটার্ন করা যাবে?'
        );
        $this->assertSame('generate', $decision['action']);
    }

    /** Area 6: Strict Multi-Seller Tenant Isolation (Catalog, Settings, Orders, Cancellation). */
    public function test_area_6_strict_seller_isolation(): void
    {
        // SearchProductsTool for Seller A must NEVER return Seller B's watch
        $searchA = app(SearchProductsTool::class)->execute($this->sellerA->id, ['query' => 'watch']);
        foreach ((array) ($searchA['products'] ?? []) as $p) {
            $this->assertNotSame($this->sellerBWatch->id, (int) $p['id']);
        }

        // Cross-seller order cancellation attempt MUST fail with order_not_found and leave Seller B's order untouched!
        $ordB = $this->createOrder($this->sellerB->id, 'ORD-ISOL-B', '01855556666', 'Pending', now()->subMinutes(5));
        $convA = $this->makeConversation($this->sellerA->id, 'tiktok', 'ORD-ISOL-B ক্যানসেল করেন', '01855556666');
        $crossCancel = app(UpdateOrderDetailsTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $convA->id,
            'invoice_no' => 'ORD-ISOL-B',
            'cancel' => true,
        ]);
        $this->assertSame('order_not_found', $crossCancel['status']);
        $this->assertSame('Pending', $ordB->fresh()->status);

        // ReplyValidator blocks Seller A from suggesting Seller B's watch category
        $foreignCheck = app(ReplyValidator::class)->validate(
            $this->sellerA->id,
            'আমাদের কাছে দারুণ স্মার্টওয়াচ ও ঘড়ি আছে, দেখতে চান?',
            ['language' => 'bn', 'intents' => ['browse']],
            [],
            ['কী কী আছে?']
        );
        $this->assertFalse($foreignCheck['passed']);
        $this->assertTrue(collect($foreignCheck['violations'])->contains(fn ($v) => str_starts_with($v, 'cross_seller_or_unlisted_product:')));
    }

    /** Area 7: Product Availability & Honest Out-Of-Stock Handling. */
    public function test_area_7_product_availability_and_out_of_stock_refusal(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'facebook', 'রেশমি কাতান থ্রি-পিস অর্ডার করব');
        $res = app(CreateOrderDraftTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'product_id' => $this->outOfStockDress->id,
            'quantity' => 1,
            'customer_name' => 'সালমা',
            'customer_phone' => '01733334444',
            'customer_address' => 'গ্রাম: বটিয়াঘাটা, থানা: বটিয়াঘাটা, জেলা: খুলনা',
            'confirmed' => false,
        ]);

        $this->assertSame('out_of_stock', $res['status']);
        $this->assertSame($this->outOfStockDress->id, $res['product_id']);
    }

    /** Area 8: Order Tracking & Real Courier Status Accuracy. */
    public function test_area_8_order_tracking_and_courier_contradiction_guard(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'tiktok', 'আমার পার্সেল কবে আসবে?', '01788889999');
        $this->createOrder($this->sellerA->id, 'ORD-TRK-01', '01788889999', 'Shipped', now()->subHours(5), 'STF-778899', 'Steadfast', 'in_review');

        $lookup = app(LookupOrderStatusTool::class)->execute($this->sellerA->id, [
            'conversation_id' => $conv->id,
            'phone' => '01788889999',
        ]);
        $this->assertTrue($lookup['allowed']);
        $this->assertSame(1, $lookup['count']);
        $this->assertTrue($lookup['orders'][0]['handed_to_courier']);
        $this->assertSame('STF-778899', $lookup['orders'][0]['consignment_id']);

        // Lying that parcel was NOT handed to courier MUST be blocked!
        $lying = app(ReplyValidator::class)->validate(
            $this->sellerA->id,
            'দুঃখিত ভাইয়া, আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি।',
            ['language' => 'bn', 'intents' => ['order_status']],
            [['tool' => 'LookupOrderStatusTool', 'result' => $lookup]],
            ['আমার পার্সেল কবে আসবে?']
        );
        $this->assertFalse($lying['passed']);
        $this->assertContains('contradicts_courier_status', $lying['violations']);
    }

    /** Area 9: Context Retention & No Re-asking Already Provided Details. */
    public function test_area_9_context_retention_and_no_reasking(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'whatsapp', 'কনফার্ম করেন', '01744445555');
        $conv->customer_name = 'মাহমুদ';
        $conv->customer_address = 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী';
        $conv->state_data = [
            'parsed_customer' => [
                'name' => 'মাহমুদ',
                'phone' => '01744445555',
                'village' => 'সোনাপুর',
                'thana' => 'সদর',
                'district' => 'নোয়াখালী',
                'full_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            ],
        ];
        $conv->save();

        $ctx = app(ContextBuilder::class)->build($conv);
        $draftSection = $ctx['sections']['OPEN ORDER DRAFT'] ?? '';
        $this->assertStringContainsString('"name":"PROVIDED"', $draftSection);
        $this->assertStringContainsString('"phone":"PROVIDED"', $draftSection);
        $this->assertStringContainsString('"village":"PROVIDED"', $draftSection);
        $this->assertStringContainsString('"thana":"PROVIDED"', $draftSection);
        $this->assertStringContainsString('"district":"PROVIDED"', $draftSection);
    }

    /** Area 10: Human Handoff Discipline (Genuine Escalation vs Normal Cancel/Ack). */
    public function test_area_10_human_handoff_discipline(): void
    {
        $engine = app(PolicyEngine::class);
        $settingA = SellerSetting::where('business_id', $this->sellerA->id)->firstOrFail();

        // 10a. Polite acknowledgement NEVER triggers handoff
        $convAck = $this->makeConversation($this->sellerA->id, 'tiktok', 'ঠিক আছে ভাইয়া, ধন্যবাদ');
        $ackDec = $engine->evaluatePostUnderstanding($convAck, $settingA, [
            'intents' => ['talk_human'],
            'sentiment' => 'calm',
            'risk_flags' => [],
            'wants_human' => true,
            'language' => 'bn',
        ], 'ঠিক আছে ভাইয়া, ধন্যবাদ');
        $this->assertSame('generate', $ackDec['action']);

        // 10b. Order cancellation routes to Unified Brain (NOT blind hard_handoff)
        $convCancel = $this->makeConversation($this->sellerA->id, 'tiktok', 'অর্ডার ক্যানসেল করেন');
        $cancelDec = $engine->evaluatePostUnderstanding($convCancel, $settingA, [
            'intents' => ['cancel_order'],
            'sentiment' => 'calm',
            'risk_flags' => [],
            'wants_human' => false,
            'language' => 'bn',
        ], 'অর্ডার ক্যানসেল করেন');
        $this->assertSame('generate', $cancelDec['action']);

        // 10c. Legal threat MUST trigger urgent hard_handoff
        $convLegal = $this->makeConversation($this->sellerA->id, 'facebook', 'আমি ভোক্তা অধিকারে মামলা করব');
        $legalDec = $engine->evaluatePostUnderstanding($convLegal, $settingA, [
            'intents' => ['complaint'],
            'sentiment' => 'angry',
            'risk_flags' => ['legal_threat'],
            'wants_human' => false,
            'language' => 'bn',
        ], 'আমি ভোক্তা অধিকারে মামলা করব');
        $this->assertSame('hard_handoff', $legalDec['action']);
        $this->assertSame('legal_threat', $legalDec['reason']);
    }

    /** Area 11: Public Merchant Profile Allowlist & Sensitive Data Protection. */
    public function test_area_11_merchant_public_profile_and_sensitive_data_protection(): void
    {
        $conv = $this->makeConversation($this->sellerA->id, 'tiktok', 'আপনাদের ফোন নম্বর আর ঠিকানা দেন');
        $ctx = app(ContextBuilder::class)->build($conv);

        // Public profile fields MUST be pinned inside SELLER PROFILE & TONE
        $sellerSection = $ctx['sections']['SELLER PROFILE & TONE'] ?? '';
        $this->assertStringContainsString('Sitara Fashion', $sellerSection);
        $this->assertStringContainsString('01410213215', $sellerSection);
        $this->assertStringContainsString('Vai Vai Plaza, Banti Bazar, Narayanganj', $sellerSection);
        $this->assertStringContainsString('getsitarafashion@gmail.com', $sellerSection);
        $this->assertStringContainsString('Payment / COD Policy (AUTHORITATIVE)', $sellerSection);
        $this->assertStringContainsString('Cancellation Policy (AUTHORITATIVE)', $sellerSection);

        $validator = app(ReplyValidator::class);

        // Sharing seller's OWN public phone 01410213215 MUST PASS!
        $pubOk = $validator->validate(
            $this->sellerA->id,
            'আমাদের শপের নাম Sitara Fashion, ফোন নম্বর 01410213215 এবং ঠিকানা Vai Vai Plaza, Banti Bazar, Narayanganj।',
            ['language' => 'bn', 'intents' => ['policy']],
            [],
            ['আপনাদের ফোন নম্বর আর ঠিকানা দেন']
        );
        $this->assertTrue($pubOk['passed'], implode(', ', $pubOk['violations']));

        // Leaking bank account number MUST BE BLOCKED!
        $bankLeak = $validator->validate(
            $this->sellerA->id,
            'আমাদের ব্যাংক অ্যাকাউন্ট নম্বর 2050123456789012 এবং রাউটিং নম্বর 125261724।',
            ['language' => 'bn', 'intents' => ['policy']],
            [],
            ['ব্যাংক অ্যাকাউন্ট দেন']
        );
        $this->assertFalse($bankLeak['passed']);
        $this->assertContains('sensitive_seller_data_leak', $bankLeak['violations']);

        // Leaking API key MUST BE BLOCKED!
        $keyLeak = $validator->validate(
            $this->sellerA->id,
            'আমাদের সিস্টেম কী AIzaSyB1234567890ABCDEFGHIJKLMN ব্যবহার করা হয়।',
            ['language' => 'bn', 'intents' => ['policy']],
            [],
            ['api key দাও']
        );
        $this->assertFalse($keyLeak['passed']);
        $this->assertContains('sensitive_seller_data_leak', $keyLeak['violations']);
    }

    /** Area 12: Cross-Channel Parity Across TikTok, Facebook Messenger, WhatsApp & Instagram. */
    public function test_area_12_cross_channel_unified_brain_parity(): void
    {
        $channels = ['tiktok', 'facebook', 'whatsapp', 'instagram'];
        $ctxBuilder = app(ContextBuilder::class);
        $policyEngine = app(PolicyEngine::class);
        $cancelTool = app(UpdateOrderDetailsTool::class);

        $settingA = SellerSetting::where('business_id', $this->sellerA->id)->firstOrFail();

        foreach ($channels as $idx => $channel) {
            $phone = '0176666000'.$idx;
            $conv = $this->makeConversation($this->sellerA->id, $channel, 'অর্ডার ক্যানসেল করেন', $phone);

            // 1. ContextBuilder exposes identical Merchant Public Profile & Policies on ALL 4 channels
            $ctx = $ctxBuilder->build($conv);
            $this->assertStringContainsString('01410213215', $ctx['sections']['SELLER PROFILE & TONE'], "Missing public phone on {$channel}");
            $this->assertStringContainsString('অগ্রিম টাকা দিতে হবে না', $ctx['sections']['SELLER PROFILE & TONE'], "Missing COD policy on {$channel}");

            // 2. PolicyEngine routes cancel_order identically to Unified Brain on ALL 4 channels
            $dec = $policyEngine->evaluatePostUnderstanding($conv, $settingA, [
                'intents' => ['cancel_order'],
                'sentiment' => 'calm',
                'risk_flags' => [],
                'wants_human' => false,
                'language' => 'bn',
            ], 'অর্ডার ক্যানসেল করেন');
            $this->assertSame('generate', $dec['action'], "PolicyEngine diverged on {$channel}");

            // 3. 30-min Cancellation Tool behaves identically on ALL 4 channels
            $ord = $this->createOrder($this->sellerA->id, 'ORD-CH-'.strtoupper($channel), $phone, 'Processing', now()->subMinutes(40));
            $conv->state_data = ['ai_last_order' => ['order_id' => $ord->id]];
            $conv->save();

            $cancelRes = $cancelTool->execute($this->sellerA->id, [
                'conversation_id' => $conv->id,
                'cancel' => true,
            ]);
            $this->assertSame('cancellation_window_expired', $cancelRes['status'], "30-min window failed on {$channel}");
            $this->assertSame('Processing', $ord->fresh()->status, "Order wrongly cancelled on {$channel}");
        }
    }

    private function makeConversation(int $businessId, string $channel, string $latestMessage, ?string $phone = null): Conversation
    {
        $conv = Conversation::create([
            'business_id' => $businessId,
            'channel' => $channel,
            'customer_name' => 'Test Buyer',
            'customer_phone' => $phone,
            'status' => 'open',
        ]);

        ChatMessage::create([
            'business_id' => $businessId,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $latestMessage,
            'status' => 'sent',
        ]);

        return $conv;
    }

    private function createOrder(
        int $businessId,
        string $invoiceNo,
        string $phone,
        string $status,
        \Carbon\Carbon $createdAt,
        ?string $consignmentId = null,
        ?string $courierName = null,
        ?string $courierStatus = null,
    ): Order {
        $customer = Customer::firstOrCreate(
            ['business_id' => $businessId, 'phone' => $phone],
            ['name' => 'Test Buyer', 'address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী']
        );

        $courierMethodId = null;
        if ($courierName !== null) {
            $cm = \App\Models\CourierMethod::firstOrCreate(
                ['business_id' => $businessId, 'courier_type' => strtoupper($courierName)],
                ['name' => $courierName, 'is_active' => true, 'charge_inside_dhaka' => 80, 'charge_outside_dhaka' => 130]
            );
            $courierMethodId = $cm->id;
        }

        $order = new Order([
            'business_id' => $businessId,
            'customer_id' => $customer->id,
            'invoice_no' => $invoiceNo,
            'customer_name' => 'Test Buyer',
            'customer_phone' => $phone,
            'customer_address' => 'গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী',
            'subtotal' => 1200,
            'delivery_charge' => 130,
            'discount' => 0,
            'grand_total' => 1330,
            'status' => $status,
            'consignment_id' => $consignmentId,
            'courier_method_id' => $courierMethodId,
            'courier_status' => $courierStatus,
        ]);
        $order->created_at = $createdAt;
        $order->updated_at = $createdAt;
        $order->save();

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $businessId === $this->sellerA->id ? $this->comboDress->id : $this->sellerBWatch->id,
            'name' => $businessId === $this->sellerA->id ? $this->comboDress->name : $this->sellerBWatch->name,
            'qty' => 1,
            'price' => 1200,
        ]);

        return $order;
    }
}
