<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\User;
use App\Services\RuleBrainService;
use App\Services\RuralAiReplyBrain;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TikTokOrderDraftAndPrefillDefectsTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private User $seller;

    private User $admin;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Business::create([
            'name' => 'Synthetic Fashion Shop',
            'public_id' => 'synth-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->seller = User::create([
            'name' => 'Shop Owner',
            'email' => 'owner@synthetic-test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'business_id' => $this->shop->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->admin = User::create([
            'name' => 'Platform Admin',
            'email' => 'admin@synthetic-test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'business_id' => null,
            'is_active' => true,
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $this->product = Product::create([
            'business_id' => $this->shop->id,
            'name' => 'Cotton Three Piece',
            'sku' => 'CTP-001',
            'price' => 1200,
            'cost' => 700,
            'stock_qty' => 25,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
            'max_discount_pct' => 10,
            'ai_specs' => [
                'fabric' => '১০০% পিওর কটন',
                'color_fastness' => 'রং পাকা, উঠবে না',
                'colors' => 'লাল, নীল, সবুজ',
            ],
        ]);

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->shop->id}.default_delivery_cost", 100);
        $settings->set("business.{$this->shop->id}.default_delivery_cost_outside", 150);
        $settings->set("ai.{$this->shop->id}.autonomy", [
            'facebook' => 'draft',
            'tiktok' => 'draft',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'panic' => false,
        ]);
    }

    private function makeTikTokConversation(string $handle = 'user_synth_9988'): Conversation
    {
        return Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-ext-'.uniqid(),
            'customer_name' => $handle,
            'product_id' => $this->product->id,
        ]);
    }

    private function sendCustomer(Conversation $conv, string $text): ?ChatMessage
    {
        $in = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => $text,
            'status' => 'sent',
        ]);
        $conv->refresh();
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);

        return $rural->handle($conv, $text, $brain->autonomy($this->shop->id), $brain, [
            'disable_llm' => true,
            'incoming_id' => $in->id,
        ]);
    }

    public function test_fragmented_messages_produce_single_deduplicated_order_draft_and_default_burst_wait_is_enabled(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);

        // Default burst wait must be > 0 (4s) when unset
        $ref = new \ReflectionMethod($brain, 'debounceSeconds');
        $ref->setAccessible(true);
        $this->assertGreaterThan(0, $ref->invoke($brain, $this->shop->id));

        $conv = $this->makeTikTokConversation('synth_buyer_01');

        // Send fragmented messages: name, phone, village, thana+district
        $rural->handle($conv, 'নাম: করিম মিয়া', $auto, $brain, ['disable_llm' => true]);
        $conv->refresh();
        $rural->handle($conv, '01711223344', $auto, $brain, ['disable_llm' => true]);
        $conv->refresh();
        $rural->handle($conv, 'গ্রাম: বথুয়াদি', $auto, $brain, ['disable_llm' => true]);
        $conv->refresh();
        $msg1 = $rural->handle($conv, 'থানা: মাধবদী, জেলা: নরসিংদী', $auto, $brain, ['disable_llm' => true]);

        $this->assertNotNull($msg1);
        $this->assertSame('order_summary', $msg1->meta['kind'] ?? null);
        $this->assertSame('draft', $msg1->status);
        $this->assertSame(150.0, (float) ($msg1->meta['delivery'] ?? 0));
        $this->assertSame(1350.0, (float) ($msg1->meta['total'] ?? 0));

        // Sending another update/repeat must UPDATE the existing order draft card, NOT create a duplicate!
        $conv->refresh();
        $msg2 = $rural->handle($conv, 'গ্রাম: নতুনপাড়া, থানা: মাধবদী, জেলা: নরসিংদী', $auto, $brain, ['disable_llm' => true]);
        $this->assertSame($msg1->id, $msg2->id);
        $this->assertStringContainsString('নতুনপাড়া', $msg2->body);

        $orderDraftCount = ChatMessage::where('conversation_id', $conv->id)
            ->where('status', 'draft')
            ->get()
            ->filter(fn ($m) => (($m->meta ?? [])['kind'] ?? null) === 'order_summary')
            ->count();
        $this->assertSame(1, $orderDraftCount);
    }

    public function test_single_message_with_all_details_creates_order_draft_immediately(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_02');

        $msg = $rural->handle(
            $conv,
            'নাম: রফিকুল ইসলাম, মোবাইল: 01812345678, গ্রাম: বাবুরহাট, থানা: মাধবদী, জেলা: নরসিংদী',
            $auto,
            $brain,
            ['disable_llm' => true]
        );

        $this->assertNotNull($msg);
        $this->assertSame('order_summary', $msg->meta['kind'] ?? null);
        $this->assertStringContainsString('রফিকুল ইসলাম', $msg->body);
        $this->assertStringContainsString('01812345678', $msg->body);
        $this->assertStringContainsString('150', $msg->body);
        $this->assertStringContainsString('1,350', $msg->body);
    }

    public function test_only_phone_missing_asks_only_for_phone(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_03');

        $msg = $rural->handle(
            $conv,
            'নাম: সাদিয়া আক্তার, গ্রাম: উত্তরপাড়া, থানা: সাভার, জেলা: ঢাকা',
            $auto,
            $brain,
            ['disable_llm' => true]
        );

        $this->assertNotNull($msg);
        $this->assertStringContainsString('মোবাইল নম্বর', $msg->body);
        $this->assertStringNotContainsString('আপনার নাম', $msg->body);
        $this->assertStringNotContainsString('গ্রামের নাম', $msg->body);
    }

    public function test_real_name_and_thana_prefill_in_inbox_and_create_order_form_for_seller_and_admin_view_as(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('tiktok_handle_777');

        $rural->handle(
            $conv,
            'নাম: তানভীর আহমেদ, 01911223344, গ্রাম: চরমধুয়া, থানা: মাধবদী, জেলা: নরসিংদী',
            $auto,
            $brain,
            ['disable_llm' => true]
        );
        $conv->refresh();

        // Real name saved in state_data and conversation
        $this->assertSame('তানভীর আহমেদ', $conv->state_data['real_customer_name'] ?? null);

        // Seller Inbox shows real name, thana, district, and Outside Dhaka delivery charge (150)
        $res = $this->actingAs($this->seller)->get('/messages/inbox?c='.$conv->id);
        $res->assertOk();
        $selected = $res->viewData('page')['props']['selected'];
        $this->assertSame('তানভীর আহমেদ', $selected['customer_name']);
        $this->assertSame('মাধবদী', $selected['delivery_thana']);
        $this->assertSame('Narsingdi', $selected['delivery_district']);
        $this->assertEquals(150.0, (float) $selected['delivery_charge']);

        // Create Order form prefills real name, phone, address, district, area (thana), delivery_charge, product, source
        $createUrl = '/orders/create?'.http_build_query([
            'customer_name' => $selected['customer_name'],
            'customer_phone' => $selected['customer_phone'],
            'customer_address' => $selected['customer_address'],
            'district' => $selected['delivery_district'],
            'area' => $selected['delivery_thana'],
            'delivery_charge' => $selected['delivery_charge'],
            'product_id' => $this->product->id,
            'source' => 'TikTok',
            'channel' => 'tiktok',
        ]);

        $createRes = $this->actingAs($this->seller)->get($createUrl);
        $createRes->assertOk();
        $prefill = $createRes->viewData('page')['props']['prefill'];
        $this->assertSame('তানভীর আহমেদ', $prefill['customer_name']);
        $this->assertSame('01911223344', $prefill['customer_phone']);
        $this->assertSame('Narsingdi', $prefill['district']);
        $this->assertSame('মাধবদী', $prefill['area']);
        $this->assertEquals(150.0, (float) $prefill['delivery_charge']);

        // Admin View-As Seller sees identical prefill without losing context
        $this->actingAs($this->admin)->post(route('platform.viewAs.enter', $this->shop->id));
        $adminCreateRes = $this->actingAs($this->admin)->get($createUrl);
        $adminCreateRes->assertOk();
        $adminPrefill = $adminCreateRes->viewData('page')['props']['prefill'];
        $this->assertSame('তানভীর আহমেদ', $adminPrefill['customer_name']);
        $this->assertSame('মাধবদী', $adminPrefill['area']);
        $this->assertSame('Narsingdi', $adminPrefill['district']);
    }

    public function test_direct_delivery_charge_question_answered_first_without_false_name_ack_and_dhaka_vs_outside_rates(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_04');

        // Customer gives phone + asks delivery charge (address unknown -> must show BOTH 100 and 150 + totals!)
        $msg = $rural->handle($conv, '01755667788 ডেলিভারি চার্জ কত?', $auto, $brain, ['disable_llm' => true]);
        $this->assertNotNull($msg);
        $this->assertStringContainsString('100', $msg->body);
        $this->assertStringContainsString('150', $msg->body);
        $this->assertStringContainsString('1,300', $msg->body);
        $this->assertStringContainsString('1,350', $msg->body);
        $this->assertStringNotContainsString('নাম পেয়েছি', $msg->body);

        // Now customer gives Dhaka district and asks delivery charge -> ONLY Inside Dhaka (100, total 1,300)
        $conv->refresh();
        $msgDhaka = $rural->handle($conv, 'জেলা: ঢাকা। ডেলিভারি চার্জ কত?', $auto, $brain, ['disable_llm' => true]);
        $this->assertStringContainsString('100', $msgDhaka->body);
        $this->assertStringContainsString('1,300', $msgDhaka->body);
        $this->assertStringNotContainsString('150', $msgDhaka->body);
    }

    public function test_human_discount_refusal_is_respected_and_spam_creates_no_draft(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_05');

        // Customer already gave mobile number
        $rural->handle($conv, '01799887766', $auto, $brain, ['disable_llm' => true]);

        // Human seller refuses discount
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'জি না, আমাদের কাপড়ের কোয়ালিটি ভালো',
            'status' => 'sent',
        ]);

        // Customer asks for discount again -> AI must NOT lower price and must NOT re-ask phone!
        $conv->refresh();
        $reply = $rural->handle($conv, 'একটু কম হয় না?', $auto, $brain, ['disable_llm' => true]);
        $this->assertNotNull($reply);
        $this->assertSame('human_price_respected', $reply->meta['kind'] ?? null);
        $this->assertSame('draft', $reply->status);
        $this->assertStringNotContainsString('1,176', $reply->body);
        $this->assertStringNotContainsString('মোবাইল নম্বর', $reply->body);

        // Spam/abuse message creates NO order draft and flags human silently
        $spamConv = $this->makeTikTokConversation('synth_spam_06');
        $spamReply = $rural->handle($spamConv, 'শালা হারামজাদা', $auto, $brain, ['disable_llm' => true]);
        $this->assertNull($spamReply);
        $spamConv->refresh();
        $this->assertTrue((bool) $spamConv->needs_human);
        $this->assertSame(0, ChatMessage::where('conversation_id', $spamConv->id)->where('direction', 'out')->count());
    }

    public function test_partial_address_merges_thana_and_district_later_without_losing_village(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_07');

        $rural->handle($conv, 'নাম: জহিরুল হক, 01722334455, গ্রাম: চরমধুয়া', $auto, $brain, ['disable_llm' => true]);
        $conv->refresh();
        $this->assertStringContainsString('চরমধুয়া', (string) ($conv->state_data['rural_addr']['village'] ?? ''));

        // Follow-up message adds thana and district -> village stays, order draft created!
        $msg = $rural->handle($conv, 'থানা: মাধবদী, জেলা: নরসিংদী', $auto, $brain, ['disable_llm' => true]);
        $conv->refresh();
        $this->assertStringContainsString('চরমধুয়া', (string) ($conv->state_data['rural_addr']['village'] ?? ''));
        $this->assertSame('মাধবদী', $conv->state_data['rural_addr']['thana'] ?? null);
        $this->assertSame('নরসিংদী', $conv->state_data['rural_addr']['district'] ?? null);
        $this->assertSame('order_summary', $msg->meta['kind'] ?? null);
        $this->assertStringContainsString('চরমধুয়া', $conv->customer_address);
        $this->assertStringContainsString('মাধবদী', $conv->customer_address);
        $this->assertStringContainsString('নরসিংদী', $conv->customer_address);
    }

    public function test_direct_fabric_and_color_questions_answered_before_asking_order_details(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);
        $conv = $this->makeTikTokConversation('synth_buyer_08');

        $msg = $rural->handle($conv, 'কাপড় কিসের আর রং উঠবে?', $auto, $brain, ['disable_llm' => true]);
        $this->assertNotNull($msg);
        $this->assertStringContainsString('কটন', $msg->body);
        $this->assertStringContainsString('রং পাকা', $msg->body);
        $this->assertStringNotContainsString('মোবাইল নম্বরটা দিন', $msg->body);
    }

    public function test_defect9_customer_price_confirmation_never_reasks_and_moves_directly_to_next_step(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);

        // Case A: Customer has no details yet and says "১,৩০০ টাকা হলে দেন" (exact Inside Dhaka total 1200+100)
        // Must NOT ask "১,৩০০ টাকা হলে নিবেন? নিলে হ্যাঁ বলুন" -> directly asks missing details!
        $convA = $this->makeTikTokConversation('synth_buyer_09a');
        $msgA = $rural->handle($convA, '১,৩০০ টাকা হলে দেন', $auto, $brain, ['disable_llm' => true]);
        $this->assertNotNull($msgA);
        $this->assertSame('price_confirmed_next_step', $msgA->meta['kind'] ?? null);
        $this->assertStringNotContainsString('নিবেন?', $msgA->body);
        $this->assertStringNotContainsString('হ্যাঁ বলুন', $msgA->body);
        $this->assertStringContainsString('আপনার নাম', $msgA->body);

        // Case B: Customer already gave all 5 details (Outside Dhaka: Narsingdi, delivery 150, regular total 1350)
        // and says "১,৩০০ টাকা হলে দেন" -> implied product price 1150 >= floor 1080 (10% max) -> directly creates order summary at 1150 + 150 = 1300!
        $convB = $this->makeTikTokConversation('synth_buyer_09b');
        $rural->handle($convB, 'নাম: মিজানুর রহমান, 01766554433, গ্রাম: বাবুরহাট, থানা: মাধবদী, জেলা: নরসিংদী', $auto, $brain, ['disable_llm' => true]);
        $convB->refresh();
        $msgB = $rural->handle($convB, '১,৩০০ টাকা হলে দেন', $auto, $brain, ['disable_llm' => true]);
        $this->assertSame('order_summary', $msgB->meta['kind'] ?? null);
        $this->assertEquals(1150.0, (float) ($msgB->meta['unit_price'] ?? 0));
        $this->assertEquals(150.0, (float) ($msgB->meta['delivery'] ?? 0));
        $this->assertEquals(1300.0, (float) ($msgB->meta['total'] ?? 0));

        // Case C: Fixed price (0% max discount) -> never discounts below 1200 even if customer says "১,১০০ টাকা হলে দেন"
        $this->product->update(['max_discount_pct' => 0]);
        $convC = $this->makeTikTokConversation('synth_buyer_09c');
        $msgC = $rural->handle($convC, '১,১০০ টাকা হলে দেন', $auto, $brain, ['disable_llm' => true]);
        $this->assertSame('fixed_price_refusal', $msgC->meta['kind'] ?? null);
        $this->assertStringContainsString('1,200', $msgC->body);
        $this->assertStringNotContainsString('নিবেন?', $msgC->body);
    }

    public function test_full_auto_mode_sends_summary_and_human_refusal_works_even_with_all_5_fields(): void
    {
        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);

        // Human discount refusal respected even when all 5 fields are already collected!
        $autoDraft = $brain->autonomy($this->shop->id);
        $convH = $this->makeTikTokConversation('synth_buyer_10h');
        $rural->handle($convH, 'নাম: নাসির উদ্দিন, 01788776655, গ্রাম: বথুয়াদি, থানা: মাধবদী, জেলা: নরসিংদী', $autoDraft, $brain, ['disable_llm' => true]);
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $convH->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'জি না, আমাদের কাপড়ের কোয়ালিটি ভালো',
            'status' => 'sent',
        ]);
        $convH->refresh();
        $hReply = $rural->handle($convH, 'একটু কম হয় না?', $autoDraft, $brain, ['disable_llm' => true]);
        $this->assertSame('human_price_respected', $hReply->meta['kind'] ?? null);
        $this->assertSame('draft', $hReply->status);

        // Full Auto mode sends order_summary directly with status = 'sent'
        $autoFull = $autoDraft;
        $autoFull['tiktok'] = 'full_auto';
        $convAuto = $this->makeTikTokConversation('synth_buyer_10a');
        $autoMsg = $rural->handle(
            $convAuto,
            'নাম: ফারহানা ইয়াসমিন, 01733445566, গ্রাম: উত্তরা সেক্টর ৭, থানা: উত্তরা, জেলা: ঢাকা',
            $autoFull,
            $brain,
            ['disable_llm' => true]
        );
        $this->assertSame('order_summary', $autoMsg->meta['kind'] ?? null);
        $this->assertSame('sent', $autoMsg->status);
        $this->assertEquals(100.0, (float) ($autoMsg->meta['delivery'] ?? 0));
        $this->assertEquals(1300.0, (float) ($autoMsg->meta['total'] ?? 0));
    }

    public function test_dynamic_product_price_stays_separate_from_delivery_charge_on_order_creation_and_voice_note_creates_order_draft(): void
    {
        // Dynamic product priced at ৳2,450 (NOT 1,200) -> Outside Dhaka delivery ৳150 -> customer told ৳2,600,
        // created Order MUST have item.price = 2450, delivery_charge = 150, grand_total = 2600!
        $prod2 = Product::create([
            'business_id' => $this->shop->id,
            'name' => 'Premium Jamdani Saree',
            'sku' => 'PJS-2450',
            'price' => 2450,
            'cost' => 1500,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
            'max_discount_pct' => 0,
        ]);

        // Give shop token balance so OrderService::create() can deduct 1 point
        $pack = \App\Models\PointPack::first();
        if ($pack) {
            app(\App\Services\TokenService::class)->purchase($this->shop->id, $pack->id, null, 'test', 'test', $this->seller->id);
        } else {
            \App\Models\TokenWallet::updateOrCreate(['business_id' => $this->shop->id], ['balance' => 100]);
        }

        $brain = app(RuleBrainService::class);
        $rural = app(RuralAiReplyBrain::class);
        $auto = $brain->autonomy($this->shop->id);

        $conv = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-dyn-'.uniqid(),
            'customer_name' => 'tt_voice_user_99',
            'product_id' => $prod2->id,
        ]);

        // Simulate transcribed TikTok voice message arriving through RuleBrainService::handleIncoming
        $summaryMsg = $rural->handle(
            $conv,
            'নাম: কামরুল ইসলাম, 01744556677, গ্রাম: বথুয়াদি, থানা: মাধবদী, জেলা: নরসিংদী',
            $auto,
            $brain,
            ['disable_llm' => true]
        );

        $this->assertNotNull($summaryMsg);
        $this->assertSame('order_summary', $summaryMsg->meta['kind'] ?? null);
        $this->assertSame('draft', $summaryMsg->status);
        $this->assertEquals(2450.0, (float) ($summaryMsg->meta['unit_price'] ?? 0));
        $this->assertEquals(150.0, (float) ($summaryMsg->meta['delivery'] ?? 0));
        $this->assertEquals(2600.0, (float) ($summaryMsg->meta['total'] ?? 0));
        $this->assertStringContainsString('2,600', $summaryMsg->body);

        // Approve & Create Order -> Order item price MUST be 2450 (NEVER 2600), delivery = 150, grand_total = 2600
        $conv->refresh();
        $order = $brain->createOrderFromSummary($conv, $summaryMsg, $this->seller);
        $this->assertNotNull($order);
        $this->assertSame('কামরুল ইসলাম', $order->customer_name);
        $this->assertSame('মাধবদী', $order->area);
        $this->assertSame('Narsingdi', $order->district);
        $this->assertEquals(2450.0, (float) $order->items()->first()->price);
        $this->assertEquals(150.0, (float) $order->delivery_charge);
        $this->assertEquals(2600.0, (float) $order->grand_total);

        // Manual Create Order prefill never inflates product price to 2600 even if agreed_price=2600 is passed
        $prefillRes = $this->actingAs($this->seller)->get('/orders/create?'.http_build_query([
            'customer_name' => 'কামরুল ইসলাম',
            'customer_phone' => '01744556677',
            'customer_address' => 'গ্রাম: বথুয়াদি, থানা: মাধবদী, জেলা: নরসিংদী',
            'district' => 'Narsingdi',
            'area' => 'মাধবদী',
            'delivery_charge' => 150,
            'product_id' => $prod2->id,
            'agreed_price' => 2600,
            'source' => 'TikTok',
        ]));
        $prefillRes->assertOk();
        $pf = $prefillRes->viewData('page')['props']['prefill'];
        $this->assertEquals(2450.0, (float) $pf['agreed_price']);
        $this->assertEquals(150.0, (float) $pf['delivery_charge']);
    }

    /**
     * Defect 10: "গ্রামের নাম পরগনা ফলিত" must NEVER overwrite the customer's real name ("জাবেদ"),
     * and corrected address "জেলা সিলেট শাহপরান থানা বরগুনা ফলিক" must cleanly parse
     * district="সিলেট", thana="শাহপরান", village="বরগুনা ফলিক" (never swapped!).
     */
    public function test_defect10_village_label_never_overwrites_real_name_and_corrected_address_saves_cleanly(): void
    {
        $conv = $this->makeTikTokConversation('user_javed_tk99');

        // Turn 1: Name + Thana
        $r1 = $this->sendCustomer($conv, 'নাম জাবেদ থানা শাহপরান');
        $this->assertNotNull($r1);
        $conv->refresh();
        $this->assertSame('জাবেদ', $conv->customer_name);
        $this->assertSame('জাবেদ', $conv->state_data['real_customer_name'] ?? null);
        $this->assertSame('শাহপরান', $conv->state_data['rural_addr']['thana'] ?? null);
        $this->assertSame('সিলেট', $conv->state_data['rural_addr']['district'] ?? null);

        // Turn 2: Village with "গ্রামের নাম ..." MUST NOT overwrite customer_name with "পরগনা ফলিত"!
        $r2 = $this->sendCustomer($conv, 'গ্রামের নাম পরগনা ফলিত');
        $this->assertNotNull($r2);
        $conv->refresh();
        $this->assertSame('জাবেদ', $conv->customer_name);
        $this->assertSame('জাবেদ', $conv->state_data['real_customer_name'] ?? null);
        $this->assertSame('জাবেদ', $conv->state_data['rural_collected']['name'] ?? null);
        $this->assertStringContainsString('পরগনা ফলিত', (string) ($conv->state_data['rural_addr']['village'] ?? ''));
        $this->assertStringNotContainsString('আপনার নাম', $r2->body); // already has name; only phone missing

        // Turn 3: Phone -> completes 5 fields & generates single Order Summary card (Outside Dhaka = 150)
        $r3 = $this->sendCustomer($conv, '01788112233');
        $this->assertNotNull($r3);
        $this->assertSame('order_summary', $r3->meta['kind'] ?? null);
        $this->assertStringContainsString('নাম: জাবেদ', $r3->body);
        $this->assertStringContainsString('01788112233', $r3->body);
        $this->assertStringContainsString('শাহপরান', $r3->body);
        $this->assertStringContainsString('সিলেট', $r3->body);
        $this->assertEquals(150.0, (float) ($r3->meta['delivery'] ?? 0));
        $this->assertEquals(1350.0, (float) ($r3->meta['total'] ?? 0));

        // Turn 4: Corrected address "জেলা সিলেট শাহপরান থানা বরগুনা ফলিক"
        $r4 = $this->sendCustomer($conv, 'জেলা সিলেট শাহপরান থানা বরগুনা ফলিক');
        $this->assertNotNull($r4);
        $conv->refresh();
        $this->assertSame('জাবেদ', $conv->customer_name);
        $this->assertSame('জাবেদ', $conv->state_data['real_customer_name'] ?? null);
        $this->assertSame('সিলেট', $conv->state_data['rural_addr']['district'] ?? null);
        $this->assertSame('শাহপরান', $conv->state_data['rural_addr']['thana'] ?? null);
        $this->assertSame('বরগুনা ফলিক', $conv->state_data['rural_addr']['village'] ?? null);
        $this->assertStringContainsString('বরগুনা ফলিক', $r4->body);
        $this->assertStringContainsString('থানা: শাহপরান', $r4->body);
        $this->assertStringContainsString('জেলা: সিলেট', $r4->body);

        // Single active order summary draft (updated in-place, never duplicated)
        $draftSummaries = ChatMessage::where('conversation_id', $conv->id)
            ->where('status', 'draft')
            ->get()
            ->filter(fn (ChatMessage $m) => (($m->meta ?? [])['kind'] ?? null) === 'order_summary');
        $this->assertCount(1, $draftSummaries);

        // Inbox prop & Create Order prefill reflect real name "জাবেদ", Sylhet outside delivery = 150
        $inboxRes = $this->actingAs($this->seller)->get('/messages/inbox?c='.$conv->id);
        $inboxRes->assertOk();
        $sel = $inboxRes->viewData('page')['props']['selected'];
        $this->assertSame('জাবেদ', $sel['customer_name']);
        $this->assertSame('Sylhet', $sel['delivery_district']);
        $this->assertSame('শাহপরান', $sel['delivery_thana']);
        $this->assertEquals(150.0, (float) $sel['delivery_charge']);
    }

    /**
     * Defect 11: Selecting a conversation while on the "Order Taken" (or any other) tab
     * preserves initialFilter, activeChannel, and search query instead of resetting to "All".
     */
    public function test_defect11_order_taken_tab_persists_when_opening_conversation(): void
    {
        $convWithOrder = $this->makeTikTokConversation('tk_order_taken_user');
        $convWithOrder->customer_phone = '01755667788';
        $convWithOrder->customer_name = 'নাসরিন আক্তার';
        $convWithOrder->save();

        $convNoOrder = $this->makeTikTokConversation('tk_browsing_user');
        $convNoOrder->customer_phone = '01711009988';
        $convNoOrder->customer_name = 'মাহমুদ হাসান';
        $convNoOrder->save();

        $order = \App\Models\Order::create([
            'business_id' => $this->shop->id,
            'invoice_no' => 'INV-TK-DEFECT11',
            'customer_name' => 'নাসরিন আক্তার',
            'customer_phone' => '01755667788',
            'customer_address' => 'গ্রাম: বথুয়াদি, থানা: মাধবদী, জেলা: নরসিংদী',
            'source' => 'TikTok',
            'status' => 'Pending',
            'subtotal' => 1200,
            'delivery_charge' => 150,
            'grand_total' => 1350,
        ]);
        $convWithOrder->state_data = ['last_order_id' => $order->id, 'real_customer_name' => 'নাসরিন আক্তার'];
        $convWithOrder->save();

        $res = $this->actingAs($this->seller)->get('/messages/inbox?'.http_build_query([
            'c' => $convWithOrder->id,
            'filter' => 'order_taken',
            'channel' => 'tiktok',
        ]));
        $res->assertOk();
        $props = $res->viewData('page')['props'];
        $this->assertSame('order_taken', $props['initialFilter']);
        $this->assertSame('tiktok', $props['activeChannel']);
        $this->assertSame($convWithOrder->id, $props['selected']['id']);
        $this->assertGreaterThanOrEqual(1, (int) ($props['filterCounts']['order_taken'] ?? 0));

        $rowWithOrder = collect($props['conversations'])->firstWhere('id', $convWithOrder->id);
        $rowNoOrder = collect($props['conversations'])->firstWhere('id', $convNoOrder->id);
        $this->assertTrue((bool) ($rowWithOrder['order_taken'] ?? false));
        $this->assertFalse((bool) ($rowNoOrder['order_taken'] ?? true));
    }

    /**
     * Defect 12a: Full conversation context hydration — even if state_data was empty or had a
     * corrupted address-name, AI replays prior customer messages, recovers real name/phone/address,
     * and NEVER re-asks already-given fields or resets to "দাম জানতে চাচ্ছেন নাকি অর্ডার করতে চাচ্ছেন?".
     */
    public function test_defect12_ai_hydrates_full_history_and_never_reasks_already_given_fields(): void
    {
        $conv = $this->makeTikTokConversation('tk_context_mem_1');
        // Simulate corrupted/empty state_data while real history exists in chat_messages
        $conv->customer_name = 'পরগনা ফলিত';
        $conv->state_data = [
            'real_customer_name' => 'পরগনা ফলিত',
            'rural_collected' => ['name' => 'পরগনা ফলিত', 'phone' => '', 'village' => '', 'thana' => '', 'district' => ''],
        ];
        $conv->save();

        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'নাম জাবেদ থানা শাহপরান',
            'status' => 'sent',
        ]);
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'গ্রামের নাম পরগনা ফলিত',
            'status' => 'sent',
        ]);

        // Customer sends an ambiguous follow-up while only phone is missing
        $reply = $this->sendCustomer($conv, 'ভাইয়া দেখেন তো');
        $this->assertNotNull($reply);
        $conv->refresh();
        $this->assertSame('জাবেদ', $conv->customer_name);
        $this->assertSame('জাবেদ', $conv->state_data['rural_collected']['name'] ?? null);
        $this->assertSame('শাহপরান', $conv->state_data['rural_collected']['thana'] ?? null);
        $this->assertSame('সিলেট', $conv->state_data['rural_collected']['district'] ?? null);
        $this->assertStringNotContainsString('দাম জানতে চাচ্ছেন', $reply->body);
        $this->assertStringContainsString('মোবাইল নম্বর', $reply->body);
        $this->assertStringNotContainsString('আপনার নাম', $reply->body);
        $this->assertStringNotContainsString('থানা', $reply->body);
    }

    /**
     * Defect 12b: After human staff replies "অর্ডার কনফার্ম করা হয়েছে" (or an Order exists),
     * when customer later writes "অর্ডার তো কই করলাম ভাইয়া", AI remembers the confirmed order,
     * NEVER asks "দাম জানতে চাচ্ছেন নাকি অর্ডার করতে চাচ্ছেন?", and NEVER creates a duplicate draft!
     */
    public function test_defect12_post_human_confirmation_remembers_order_and_never_resets(): void
    {
        $conv = $this->makeTikTokConversation('tk_post_confirm_1');
        $this->sendCustomer($conv, 'নাম জাবেদ থানা শাহপরান');
        $this->sendCustomer($conv, 'জেলা সিলেট শাহপরান থানা বরগুনা ফলিক');
        $this->sendCustomer($conv, '01788112233');

        // Clear pending_summary as if seller handled confirmation manually
        $conv->refresh();
        $st = (array) ($conv->state_data ?? []);
        unset($st['pending_summary']);
        $conv->state_data = $st;
        $conv->save();

        // Human staff confirms order in chat (just like Sitara Fashion c=59!)
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'আপনার অর্ডার কনফার্ম করা হয়েছে। ধন্যবাদ।',
            'status' => 'sent',
        ]);

        // Customer later writes confused message
        $reply1 = $this->sendCustomer($conv, 'অর্ডার তো কই করলাম ভাইয়া');
        $this->assertNotNull($reply1);
        $this->assertSame('human_confirmed_order_memory', $reply1->meta['kind'] ?? null);
        $this->assertStringNotContainsString('দাম জানতে চাচ্ছেন', $reply1->body);
        $this->assertStringNotContainsString('মোবাইল নম্বর', $reply1->body);
        $this->assertStringContainsString('কনফার্ম', $reply1->body);

        // Now also link an actual DB Order and verify invoice-aware reassurance!
        $order = \App\Models\Order::create([
            'business_id' => $this->shop->id,
            'invoice_no' => 'INV-SYL-9001',
            'customer_name' => 'জাবেদ',
            'customer_phone' => '01788112233',
            'customer_address' => 'গ্রাম/এলাকা: বরগুনা ফলিক, থানা: শাহপরান, জেলা: সিলেট',
            'source' => 'TikTok',
            'status' => 'Pending',
            'subtotal' => 1200,
            'delivery_charge' => 150,
            'grand_total' => 1350,
        ]);

        $reply2 = $this->sendCustomer($conv, 'আমার অর্ডার কি কনফার্ম হইছে ভাইয়া?');
        $this->assertNotNull($reply2);
        $this->assertSame('post_order_reassurance', $reply2->meta['kind'] ?? null);
        $this->assertStringContainsString('INV-SYL-9001', $reply2->body);
        $this->assertStringContainsString('1,350', $reply2->body);
        $this->assertStringNotContainsString('দাম জানতে চাচ্ছেন', $reply2->body);
    }
}
