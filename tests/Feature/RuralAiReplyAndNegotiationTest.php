<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\User;
use App\Services\NegotiationService;
use App\Services\OrderService;
use App\Services\RuleBrainService;
use App\Services\RuralAddressParser;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RuralAiReplyAndNegotiationTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private Product $threePiece;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // STRICT: never allow outbound HTTP during tests

        $this->biz = Business::create([
            'name' => 'Sitara Fashion',
            'public_id' => 'sitara-test',
            'status' => 'approved',
        ]);
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id,
            'role' => 'admin',
        ]);
        BusinessWallet::create([
            'business_id' => $this->biz->id,
            'balance' => 100,
        ]);

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->biz->id}.default_delivery_cost", 100);
        $settings->set("business.{$this->biz->id}.default_delivery_cost_outside", 150);
        $settings->set("ai.{$this->biz->id}.autonomy", [
            'facebook' => 'full_auto',
            'whatsapp' => 'full_auto',
            'instagram' => 'full_auto',
            'tiktok' => 'full_auto',
            'comment' => 'draft',
        ]);
        $settings->set("ai.{$this->biz->id}.negotiation", [
            'max_discount' => 10,
            'step' => 5,
            'free_delivery_min' => 5000,
        ]);

        $this->threePiece = Product::create([
            'business_id' => $this->biz->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'TP-1200',
            'price' => 1200,
            'cost' => 800,
            'stock_qty' => 50,
            'is_active' => true,
            'manage_stock' => true,
        ]);
    }

    private function makeTikTokConv(string $name, string $extId = 'tt-1'): Conversation
    {
        return Conversation::create([
            'business_id' => $this->biz->id,
            'channel' => 'tiktok',
            'external_id' => $extId,
            'customer_name' => $name,
        ]);
    }

    public function test_color_and_wash_questions_without_specs_handoff_honestly_never_wrong_delivery(): void
    {
        $brain = app(RuleBrainService::class);
        $conv = $this->makeTikTokConv('mstriya.khatun38', 'tt-44');

        $reply1 = $brain->handleIncoming($conv, 'আচ্ছা রং উঠবেনাতো আর কালার কি গারো তো', ['disable_llm' => true]);
        $this->assertNotNull($reply1);
        $this->assertSame('sent', $reply1->status);
        $this->assertStringContainsString('জেনে', $reply1->body);
        $this->assertStringNotContainsString('ডেলিভারি চার্জ ঢাকার ভিতরে 1,200', $reply1->body);
        $this->assertTrue((bool) $conv->fresh()->needs_human);

        // Follow-up impatience: "কি হলো বলুন" -> brief apology + answers prior unanswered question
        $reply2 = $brain->handleIncoming($conv->fresh(), 'কি হলো বলুন', ['disable_llm' => true]);
        $this->assertNotNull($reply2);
        $this->assertStringContainsString('দুঃখিত', $reply2->body);
        $this->assertStringContainsString('জেনে', $reply2->body);
    }

    public function test_product_ai_specs_answer_fabric_yards_and_color_questions_directly(): void
    {
        $this->threePiece->ai_specs = [
            'fabric' => '১০০% সুতি লোন কটন',
            'width' => '৮০ ইঞ্চি',
            'yards' => '২ গজ',
            'color_fastness' => 'রং উঠবে না, কালার গাঢ় হবে।',
        ];
        $this->threePiece->save();

        $brain = app(RuleBrainService::class);
        $conv = $this->makeTikTokConv('.mohammad.rasool.a', 'tt-35');
        $reply = $brain->handleIncoming($conv, 'কাপর টা কিসের আর কয় গজ', ['disable_llm' => true]);

        $this->assertNotNull($reply);
        $this->assertStringContainsString('সুতি লোন কটন', $reply->body);
        $this->assertStringContainsString('৮০ ইঞ্চি', $reply->body);
        $this->assertStringContainsString('২ গজ', $reply->body);
        $this->assertFalse((bool) $conv->fresh()->needs_human);
    }

    public function test_suraf000_madhabdi_thana_preserved_and_saved_in_orders_area(): void
    {
        $brain = app(RuleBrainService::class);
        $conv = $this->makeTikTokConv('suraf000', 'tt-42');

        // Customer sends multi-line address with rural spelling মাথবদী (no "থানা" word) and synthetic handle
        $reply1 = $brain->handleIncoming($conv, "গ্রাম বথুয়াদি নারকিজ টেলিকম\nমাথবদী\nনরসিংদী\n01949-620922", ['disable_llm' => true]);
        $this->assertNotNull($reply1);
        $this->assertStringContainsString('ঠিকানা আর নম্বর পেয়েছি', $reply1->body);
        $this->assertStringContainsString('নাম', $reply1->body);
        $this->assertStringNotContainsString('থানা/উপজেলা দিন', $reply1->body);

        $fresh = $conv->fresh();
        $this->assertSame('মাধবদী', $fresh->state_data['rural_addr']['thana']);
        $this->assertSame('নরসিংদী', $fresh->state_data['rural_addr']['district']);

        // Customer supplies real name -> clean Order Summary
        $reply2 = $brain->handleIncoming($fresh, 'আমার নাম সুরাফ উদ্দিন', ['disable_llm' => true]);
        $this->assertNotNull($reply2);
        $this->assertSame('order_summary', $reply2->meta['kind'] ?? null);
        $this->assertStringContainsString('মাধবদী', $reply2->body);
        $this->assertStringContainsString('1,350', $reply2->body); // 1200 + 150 outside Dhaka

        // Customer confirms -> Order created with TIKTOK source, Narsingdi district, AND মাধবদী in orders.area!
        $reply3 = $brain->handleIncoming($conv->fresh(), 'হ্যাঁ', ['disable_llm' => true]);
        $this->assertNotNull($reply3);
        $this->assertSame('order_confirmed', $reply3->meta['kind'] ?? null);

        $order = Order::where('business_id', $this->biz->id)->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame('TIKTOK', $order->source);
        $this->assertSame('সুরাফ উদ্দিন', $order->customer_name);
        $this->assertSame('Narsingdi', $order->district);
        $this->assertSame('মাধবদী', $order->area);
        $this->assertStringContainsString('মাধবদী', (string) $order->customer_address);
        $this->assertEquals(150.0, (float) $order->delivery_charge);
    }

    public function test_rubel_pirojpur_spelling_and_chattogram_akbarshah_and_ambiguous_koyra(): void
    {
        $brain = app(RuleBrainService::class);

        // 1. রুবেল: "আমার নাম রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর" -> পিরোজপুর, asks ONLY village & phone
        $conv1 = $this->makeTikTokConv('রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর', 'tt-30');
        $r1 = $brain->handleIncoming($conv1, 'আমার নাম রুবেল থানা মঠবাড়িয়া জেলা পিরিজপুর', ['disable_llm' => true]);
        $this->assertNotNull($r1);
        $this->assertSame('রুবেল', $conv1->fresh()->state_data['rural_collected']['name']);
        $this->assertSame('মঠবাড়িয়া', $conv1->fresh()->state_data['rural_addr']['thana']);
        $this->assertSame('পিরোজপুর', $conv1->fresh()->state_data['rural_addr']['district']);
        $this->assertStringContainsString('পিরোজপুর', $r1->body);
        $this->assertStringContainsString('গ্রাম', $r1->body);
        $this->assertStringContainsString('মোবাইল', $r1->body);

        // 2. "চট্টগ্রাম / বিশ্ব কলোনি / থানা আকবরশা / 01723161900" -> asks ONLY name
        $conv2 = $this->makeTikTokConv('user5001510511926', 'tt-21');
        $r2 = $brain->handleIncoming($conv2, 'চট্টগ্রাম / বিশ্ব কলোনি / থানা আকবরশা / 01723161900', ['disable_llm' => true]);
        $this->assertNotNull($r2);
        $this->assertSame('আকবরশাহ', $conv2->fresh()->state_data['rural_addr']['thana']);
        $this->assertSame('চট্টগ্রাম', $conv2->fresh()->state_data['rural_addr']['district']);
        $this->assertStringContainsString('ঠিকানা আর নম্বর পেয়েছি', $r2->body);
        $this->assertStringContainsString('নাম', $r2->body);

        // 3. Messy/ambiguous address ("আলামিন গাজী খরা জেলা কয়রা থানা গ্রামের নাম বল ফোন নম্বর ০১৯ ০৪ ৯ ১১ ৪১০")
        // -> ZERO order summary, extracts spaced Bangla phone, asks to clarify separately!
        $conv3 = $this->makeTikTokConv('user2035281464', 'tt-33');
        $r3 = $brain->handleIncoming($conv3, 'আলামিন গাজী খরা জেলা কয়রা থানা গ্রামের নাম বল ফোন নম্বর ০১৯ ০৪ ৯ ১১ ৪১০', ['disable_llm' => true]);
        $this->assertNotNull($r3);
        $this->assertSame('address_clarify', $r3->meta['kind'] ?? null);
        $this->assertSame('01904911410', $conv3->fresh()->customer_phone);
        $this->assertStringContainsString('পরিষ্কার', $r3->body);
        $this->assertSame(0, Order::where('business_id', $this->biz->id)->count());
    }

    public function test_profanity_zero_pitch_emoji_pack_clarification_and_default_chips(): void
    {
        $brain = app(RuleBrainService::class);

        // Profanity -> null (silent), needs_human = true, ZERO price pitch
        $convAbuse = $this->makeTikTokConv('trdhjju5478', 'tt-29');
        $rAbuse = $brain->handleIncoming($convAbuse, 'থ্রি পিস দিবেন তোমার গুয়ার ভিতরে শালা', ['disable_llm' => true]);
        $this->assertNull($rAbuse);
        $this->assertTrue((bool) $convAbuse->fresh()->needs_human);

        // "১২০০ টাকা কি তিনটার?" -> confirms 3 pieces = 1200 + delivery total
        $conv3p = $this->makeTikTokConv('buyer1', 'tt-3p');
        $r3p = $brain->handleIncoming($conv3p, '১২০০ টাকা কি তিনটার?', ['disable_llm' => true]);
        $this->assertNotNull($r3p);
        $this->assertStringContainsString('হ্যাঁ', $r3p->body);
        $this->assertStringContainsString('1,200', $r3p->body);
        $this->assertStringContainsString('1,300', $r3p->body);

        // Emoji only -> friendly greeting + price + total
        $convEmoji = $this->makeTikTokConv('user4821338541282', 'tt-24');
        $rEmoji = $brain->handleIncoming($convEmoji, '🥰', ['disable_llm' => true]);
        $this->assertNotNull($rEmoji);
        $this->assertStringContainsString('1,200', $rEmoji->body);

        // Default TikTok chips (even with LLM off / heavy model down) -> instant reply!
        foreach (['আরও তথ্য কীভাবে জানতে পারি?', 'কিভাবে বুকিং করতে হয়?', 'কিভাবে সংশ্লিষ্ট তথ্য পাব?'] as $idx => $chip) {
            $c = $this->makeTikTokConv('chip_user_'.$idx, 'tt-chip-'.$idx);
            $r = $brain->handleIncoming($c, $chip, ['disable_llm' => true]);
            $this->assertNotNull($r);
            $this->assertSame('sent', $r->status);
            $this->assertStringContainsString('1,200', $r->body);
        }
    }

    public function test_tiktok_full_auto_reads_seller_settings_and_per_conversation_override(): void
    {
        $settings = app(SettingsService::class);
        $settings->set("ai.{$this->biz->id}.autonomy", [
            'facebook' => 'draft',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'comment' => 'draft',
        ]);
        SellerSetting::create([
            'business_id' => $this->biz->id,
            'channel_modes_json' => [
                'facebook' => 'draft',
                'whatsapp' => 'draft',
                'instagram' => 'draft',
                'tiktok' => 'full_auto',
                'comment' => 'draft',
            ],
        ]);

        $brain = app(RuleBrainService::class);
        $conv = $this->makeTikTokConv('auto_buyer', 'tt-auto');
        $resolved = $brain->autonomy($this->biz->id, $conv);
        $this->assertSame('full_auto', $resolved['tiktok']);

        // Per-conversation override to draft overrides channel setting
        $conv->ai_mode_override = 'draft';
        $conv->save();
        $resolvedOverride = $brain->autonomy($this->biz->id, $conv);
        $this->assertSame('draft', $resolvedOverride['tiktok']);
    }

    public function test_per_product_discounts_including_zero_fixed_price_and_settings_endpoint(): void
    {
        $fixedProd = Product::create([
            'business_id' => $this->biz->id,
            'name' => 'প্রিমিয়াম জামদানি',
            'sku' => 'JAM-2000',
            'price' => 2000,
            'cost' => 1500,
            'stock_qty' => 20,
            'max_discount_pct' => 0,
            'is_active' => true,
            'manage_stock' => true,
        ]);

        // Bulk update endpoint saves per-product overrides (0% fixed, 15% custom, null default)
        $res = $this->actingAs($this->owner)->post('/settings/ai-negotiation/products', [
            'items' => [
                ['product_id' => $this->threePiece->id, 'max_discount_pct' => 5],
                ['product_id' => $fixedProd->id, 'max_discount_pct' => 0],
            ],
        ]);
        $res->assertRedirect();
        $this->assertSame(5, (int) $this->threePiece->fresh()->max_discount_pct);
        $this->assertSame(0, (int) $fixedProd->fresh()->max_discount_pct);

        // NegotiationService strictly respects 0% Fixed Price vs custom 5%
        $neg = app(NegotiationService::class);
        $convFixed = $this->makeTikTokConv('bargain_fixed', 'tt-bf');
        $convFixed->product_id = $fixedProd->id;
        $convFixed->save();

        $quoteFixed = $neg->quote($convFixed, $fixedProd->fresh(), 1800);
        $this->assertSame('fixed_price', $quoteFixed['kind']);
        $this->assertEquals(2000.0, (float) $quoteFixed['offer']);

        $brain = app(RuleBrainService::class);
        $replyFixed = $brain->handleIncoming($convFixed, 'দাম কমান, ১৮০০ টাকা দিব', ['disable_llm' => true]);
        $this->assertNotNull($replyFixed);
        $this->assertSame('fixed_price_refusal', $replyFixed->meta['kind'] ?? null);
        $this->assertStringContainsString('ফিক্সড প্রাইস', $replyFixed->body);

        // OrderService::deriveArea preserves thana automatically on manual/direct orders too
        $manualOrder = app(OrderService::class)->create($this->biz->id, [
            'customer_name' => 'করিম',
            'customer_phone' => '01752-699777',
            'customer_address' => 'গ্রাম বথুয়াদি, মাথবদী, নরসিংদী',
            'source' => 'TIKTOK',
            'items' => [['product_id' => $this->threePiece->id, 'qty' => 1]],
        ]);
        $this->assertSame('01752699777', $manualOrder->customer_phone);
        $this->assertSame('Narsingdi', $manualOrder->district);
        $this->assertSame('মাধবদী', $manualOrder->area);
    }

    public function test_rural_stock_availability_slang_and_seller_scoped_pause_all_ai(): void
    {
        $brain = app(RuleBrainService::class);

        // Stock slang: "ভাইয়া মালটা কি আছে", "মাল আছে?", "এটা কি আছে?", "জিনিসটা কি পাওয়া যাবে?"
        foreach (['ভাইয়া মালটা কি আছে', 'মাল আছে?', 'এটা কি আছে?', 'জিনিসটা কি পাওয়া যাবে?'] as $idx => $q) {
            $conv = $this->makeTikTokConv('stock_buyer_'.$idx, 'tt-stk-'.$idx);
            $r = $brain->handleIncoming($conv, $q, ['disable_llm' => true]);
            $this->assertNotNull($r);
            $this->assertSame('stock_reply', $r->meta['kind'] ?? null);
            $this->assertStringContainsString('স্টকে আছে', $r->body);
            $this->assertStringContainsString('1,200', $r->body);
        }

        // Seller clicks red "Pause all AI" -> pauses ONLY their shop, NOT another seller's shop!
        $otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-shop', 'status' => 'approved']);
        $settings = app(SettingsService::class);
        $settings->set("ai.{$otherBiz->id}.autonomy", ['tiktok' => 'full_auto', 'facebook' => 'full_auto']);

        $res = $this->actingAs($this->owner)->post('/messages/panic');
        $res->assertRedirect();
        $this->assertTrue($brain->autonomy($this->biz->id)['panic']);
        $this->assertFalse($brain->autonomy($otherBiz->id)['panic']);

        // While paused for Sitara Fashion, AI stays silent
        $convPaused = $this->makeTikTokConv('paused_buyer', 'tt-paused');
        $this->assertNull($brain->handleIncoming($convPaused, 'দাম কত', ['disable_llm' => true]));

        // Clicking again resumes AI for Sitara Fashion
        $this->actingAs($this->owner)->post('/messages/panic')->assertRedirect();
        $this->assertFalse($brain->autonomy($this->biz->id)['panic']);

        // Also verify village prefers explicit গ্রাম over ইউনিয়ন (C#55 real chat)
        $parsed = app(RuralAddressParser::class)->parseAndMerge('মো: সিফাত চৌধুরী 01340649333 জেলা: জয়পুরহাট থানা: পাঁচবিবি ইউনিয়ন: কুসুম্বা গ্রাম: ঢাকার পাড়া');
        $this->assertSame('পাঁচবিবি', $parsed['thana']);
        $this->assertSame('জয়পুরহাট', $parsed['district']);
        $this->assertStringContainsString('ঢাকার পাড়া', (string) $parsed['village']);
    }
}
