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
}
