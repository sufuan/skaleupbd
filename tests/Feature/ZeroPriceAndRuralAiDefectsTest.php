<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\Policy;
use App\Models\User;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\RuleBrainService;
use App\Services\RuralAddressParser;
use App\Services\RuralAiReplyBrain;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZeroPriceAndRuralAiDefectsTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private User $seller;

    private Product $mainProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Business::create([
            'name' => 'Synthetic Rural Fashion',
            'public_id' => 'synth-rural-'.uniqid(),
            'status' => 'approved',
            'approved_at' => now(),
            'address' => 'মিরপুর ১০, ঢাকা',
        ]);

        $this->seller = User::create([
            'name' => 'Synthetic Owner',
            'email' => 'owner@synth-zero-price.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'business_id' => $this->shop->id,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        $this->mainProduct = Product::create([
            'business_id' => $this->shop->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'SYNTH-3P-1200',
            'price' => 1200,
            'cost' => 700,
            'stock_qty' => 500,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
            'sale_type' => 'combo',
            'unit_label' => 'পিস',
            'units_per_pack' => 3,
            'stock_unit_mode' => 'pack',
            'ai_pack_meta' => ['confirmed' => true, 'suggested_units_per_pack' => 3],
            'max_discount_pct' => 0,
            'ai_specs' => [
                'colors' => 'লাল, নীল, কালো, গোলাপি',
                'fabric' => '১০০% সুতি কটন',
            ],
        ]);

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->shop->id}.default_delivery_cost", 100);
        $settings->set("business.{$this->shop->id}.default_delivery_cost_outside", 150);
        $settings->set("ai.{$this->shop->id}.autonomy", [
            'facebook' => 'full_auto',
            'tiktok' => 'full_auto',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'panic' => false,
        ]);

        // Enable v2 commerce just like production Sitara Fashion!
        app(SellerAiSettingsService::class)->setV2CommerceEnabled($this->shop->id, true);
    }

    private function makeConv(string $handle, ?int $productId = null): Conversation
    {
        return Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'tiktok',
            'external_id' => 'synth-tt-'.uniqid(),
            'customer_name' => $handle,
            'product_id' => $productId,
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

    /**
     * Critical Defect 1a: Single-product shop with v2 enabled auto-detects the sole active product
     * on fresh TikTok conversations ("পণ্যের দাম কত?") and NEVER replies "0 টাকা".
     */
    public function test_critical_defect1_single_product_shop_detects_product_and_never_quotes_zero_price(): void
    {
        $conv = $this->makeConv('synth_buyer_price1', null);
        $reply = $this->sendCustomer($conv, 'পণ্যের দাম কত?');

        $this->assertNotNull($reply);
        $this->assertSame('sent', $reply->status);
        $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($reply->body));
        $this->assertStringContainsString('1,200', $reply->body);
        $this->assertStringContainsString('1,300', $reply->body);
        $this->assertStringContainsString('1,350', $reply->body);

        $conv->refresh();
        $this->assertSame($this->mainProduct->id, (int) $conv->product_id);
    }

    /**
     * Critical Defect 1b: When no product is detected (multi-product shop or default_product_mode=none),
     * AI NEVER quotes 0 BDT — asks which product or lists real products with real prices, and respects
     * Seller Settings default_product_mode/default_product_id.
     */
    public function test_critical_defect1_undetected_product_never_says_zero_taka_and_seller_setting_works(): void
    {
        $second = Product::create([
            'business_id' => $this->shop->id,
            'name' => 'প্রিমিয়াম জর্জেট শাড়ি',
            'sku' => 'SYNTH-SAREE-2000',
            'price' => 2000,
            'cost' => 1200,
            'stock_qty' => 20,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
        ]);

        // Multi-product shop in v2 mode -> product_id stays null until identified
        foreach (['পণ্যের দাম কত?', 'হাই', 'অর্ডার করতে চাই', 'দাম কত অর্ডার করব'] as $msg) {
            $conv = $this->makeConv('synth_multi_'.uniqid(), null);
            $reply = $this->sendCustomer($conv, $msg);
            $this->assertNotNull($reply);
            $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($reply->body), "Zero price leaked on '{$msg}': {$reply->body}");
        }

        // Seller changes setting via /settings/ai-reply to pick $second as specific default product
        $res = $this->actingAs($this->seller)->post('/settings/ai-reply', [
            'facebook' => 'full_auto',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'tiktok' => 'full_auto',
            'comment' => 'draft',
            'default_product_mode' => 'specific',
            'default_product_id' => $second->id,
        ]);
        $res->assertRedirect();

        $convSpec = $this->makeConv('synth_spec_default', null);
        $replySpec = $this->sendCustomer($convSpec, 'পণ্যের দাম কত?');
        $this->assertNotNull($replySpec);
        $this->assertStringContainsString('2,000', $replySpec->body);
        $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($replySpec->body));
        $convSpec->refresh();
        $this->assertSame($second->id, (int) $convSpec->product_id);
    }

    /**
     * Critical Defect 1c: Final zero-price kill switch in persistOutgoing blocks ANY reply
     * mentioning 0 BDT (even in full_auto), downgrading to draft and setting needs_human = true.
     */
    public function test_critical_defect1_zero_price_kill_switch_blocks_auto_send_and_flags_human(): void
    {
        $rural = app(RuralAiReplyBrain::class);
        $this->assertTrue($rural->containsZeroPrice('আমাদের পণ্য — পণ্যের দাম 0 টাকা + ডেলিভারি চার্জ 100 টাকা'));
        $this->assertTrue($rural->containsZeroPrice('পণ্যের দাম ০ টাকা'));
        $this->assertTrue($rural->containsZeroPrice('মোট ৳0'));
        $this->assertFalse($rural->containsZeroPrice('পণ্যের দাম 1,200 টাকা + ডেলিভারি চার্জ 100 টাকা = মোট 1,300 টাকা'));

        $conv = $this->makeConv('synth_killswitch', null);
        $ref = new \ReflectionMethod($rural, 'persistOutgoing');
        $ref->setAccessible(true);
        $msg = $ref->invoke(
            $rural,
            $conv,
            'আমাদের পণ্য — পণ্যের দাম 0 টাকা + ডেলিভারি চার্জ 100 টাকা = মোট 100 টাকা।',
            'full_auto',
            false,
            ['kind' => 'synthetic_bad_zero'],
            microtime(true),
            null
        );

        $this->assertSame('draft', $msg->status);
        $this->assertTrue((bool) ($msg->meta['zero_price_blocked'] ?? false));
        $conv->refresh();
        $this->assertTrue((bool) $conv->needs_human);
    }

    /**
     * Defect 2a: "৩ টা এক কালার লাগবে" quotes REAL price (never 0), asks which color,
     * and requests all details together in ONE format.
     */
    public function test_defect2_same_color_request_quotes_real_price_asks_color_and_one_shot_details(): void
    {
        $conv = $this->makeConv('synth_samecolor', null);
        $reply = $this->sendCustomer($conv, '৩ টা এক কালার লাগবে');

        $this->assertNotNull($reply);
        $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($reply->body));
        $this->assertStringContainsString('1,200', $reply->body);
        $this->assertStringContainsString('কালার', $reply->body);
        $this->assertStringContainsString('নাম', $reply->body);
        $this->assertStringContainsString('মোবাইল', $reply->body);
        $this->assertStringContainsString('গ্রাম', $reply->body);
        $this->assertStringContainsString('থানা', $reply->body);
        $this->assertStringContainsString('জেলা', $reply->body);
    }

    /**
     * Defect 2b: "১২০০ টাকায় তিনটা থ্রিপিস নি" is recognized as explicit price+order intent,
     * asks details in one shot, and NEVER asks "দাম জানতে চাচ্ছেন, নাকি অর্ডার করতে চাচ্ছেন?".
     */
    public function test_defect2_price_with_buy_intent_never_resets_to_price_or_order_question(): void
    {
        $conv = $this->makeConv('synth_buy_1200', null);
        $reply = $this->sendCustomer($conv, '১২০০ টাকায় তিনটা থ্রিপিস নি');

        $this->assertNotNull($reply);
        $this->assertStringNotContainsString('দাম জানতে চাচ্ছেন', $reply->body);
        $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($reply->body));
        $this->assertStringContainsString('1,200', $reply->body);
        $this->assertStringContainsString('নাম', $reply->body);
        $this->assertStringContainsString('থানা', $reply->body);
        $this->assertStringContainsString('জেলা', $reply->body);
    }

    /**
     * Defect 2c: "কোন জাগা কই পিস তিন পিস ঠিকানা কোথায়" answers BOTH piece count and shop address.
     */
    public function test_defect2_shop_address_and_piece_count_both_answered(): void
    {
        $conv = $this->makeConv('synth_addr_pieces', null);
        $reply = $this->sendCustomer($conv, 'কোন জাগা কই পিস তিন পিস ঠিকানা কোথায়');

        $this->assertNotNull($reply);
        $this->assertStringNotContainsString('দাম জানতে চাচ্ছেন', $reply->body);
        $this->assertFalse(app(RuralAiReplyBrain::class)->containsZeroPrice($reply->body));
        $this->assertStringContainsString('3 পিস', $reply->body);
        $this->assertStringContainsString('মিরপুর ১০, ঢাকা', $reply->body);
    }

    /**
     * Defect 2d: "আমি দোকান থেকে টাকা দিবো তাহলে স্ক্রিনশট দিবো কি ভাবে" answers payment/COD directly
     * without re-asking product or order details (and supports advance-required shop policies too).
     */
    public function test_defect2_payment_and_screenshot_question_answered_without_reasking_details(): void
    {
        $conv = $this->makeConv('synth_payment_q', $this->mainProduct->id);
        $reply = $this->sendCustomer($conv, 'আমি দোকান থেকে টাকা দিবো তাহলে স্ক্রিনশট দিবো কি ভাবে');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('ক্যাশ অন ডেলিভারি', $reply->body);
        $this->assertStringContainsString('অগ্রিম', $reply->body);
        $this->assertStringNotContainsString('কোন পণ্যটি নিতে চাচ্ছেন', $reply->body);
        $this->assertStringNotContainsString('আপনার নাম', $reply->body);

        // When seller policy explicitly requires advance payment -> instructs TrxID instead of screenshot
        Policy::create([
            'business_id' => $this->shop->id,
            'type' => 'payment',
            'title' => 'Advance Policy',
            'content' => 'অর্ডার কনফার্ম করতে ১০০ টাকা অগ্রিম দিতে হবে।',
            'is_active' => true,
        ]);
        $conv2 = $this->makeConv('synth_payment_adv', $this->mainProduct->id);
        $reply2 = $this->sendCustomer($conv2, 'দোকান থেকে টাকা পাঠাবো, স্ক্রিনশট কিভাবে দিবো');
        $this->assertNotNull($reply2);
        $this->assertStringContainsString('TrxID', $reply2->body);
    }

    /**
     * Defect 2e: "পিক দাও তো" / "কাপর দেকি" sends product photos or hands off to human,
     * NEVER says "সব তথ্য পেয়েছি, কোন পণ্য অর্ডার করবেন" even when all 5 fields are already filled!
     */
    public function test_defect2_photo_request_sends_photo_or_hands_off_even_when_all_5_fields_collected(): void
    {
        // Case A: No gallery photos on product -> honest human handoff, NEVER order reply
        $convNoPhoto = $this->makeConv('synth_photo_none', $this->mainProduct->id);
        $convNoPhoto->customer_name = 'রফিক';
        $convNoPhoto->customer_phone = '01722334455';
        $convNoPhoto->state_data = [
            'real_customer_name' => 'রফিক',
            'rural_collected' => [
                'name' => 'রফিক', 'phone' => '01722334455',
                'village' => 'বথুয়াদি', 'thana' => 'মাধবদী', 'district' => 'নরসিংদী',
            ],
            'rural_addr' => ['village' => 'বথুয়াদি', 'thana' => 'মাধবদী', 'district' => 'নরসিংদী'],
        ];
        $convNoPhoto->save();

        $r1 = $this->sendCustomer($convNoPhoto, 'পিক দাও তো');
        $this->assertNotNull($r1);
        $this->assertSame('photo_request_handoff', $r1->meta['kind'] ?? null);
        $this->assertStringContainsString('ছবি', $r1->body);
        $this->assertStringNotContainsString('সব তথ্য পেয়েছি', $r1->body);
        $convNoPhoto->refresh();
        $this->assertTrue((bool) $convNoPhoto->needs_human);

        // Case B: Product HAS gallery photo -> attaches real product photo!
        $this->mainProduct->image = 'products/sample-3p.jpg';
        $this->mainProduct->save();

        $convWithPhoto = $this->makeConv('synth_photo_yes', $this->mainProduct->id);
        $r2 = $this->sendCustomer($convWithPhoto, 'কাপর দেকি');
        $this->assertNotNull($r2);
        $this->assertSame('image', $r2->attachment_type);
        $this->assertStringContainsString('ছবি পাঠিয়ে দিলাম', $r2->body);
        $this->assertStringNotContainsString('সব তথ্য পেয়েছি', $r2->body);
    }

    /**
     * Defect 3: After customer gives phone number, AI asks ALL remaining missing fields
     * together in ONE message (name, village, thana, district + example + voice note) — never dribbled!
     */
    public function test_defect3_after_phone_asks_all_remaining_details_together_in_one_shot(): void
    {
        $conv = $this->makeConv('synth_oneshot', null);
        $reply = $this->sendCustomer($conv, '01799112233');

        $this->assertNotNull($reply);
        $this->assertStringContainsString('নম্বর পেয়েছি', $reply->body);
        $this->assertStringContainsString('আপনার নাম', $reply->body);
        $this->assertStringContainsString('গ্রামের নাম/এলাকা', $reply->body);
        $this->assertStringContainsString('থানা', $reply->body);
        $this->assertStringContainsString('জেলা', $reply->body);
        $this->assertStringContainsString('ভয়েস মেসেজ', $reply->body);
        // Must NOT re-ask phone!
        $this->assertStringNotContainsString('মোবাইল নম্বর', $reply->body);
    }

    /**
     * Defect 4: Chat fragments like "দেকি কাপর ঘুলা আবিদ" NEVER become customer_name;
     * corrupted DB name is purged, while explicit "আমার নাম আবিদ" saves cleanly as "আবিদ".
     */
    public function test_defect4_chat_fragment_never_becomes_customer_name_and_real_name_saves_cleanly(): void
    {
        $parser = app(RuralAddressParser::class);
        $this->assertTrue($parser->isSyntheticName('দেকি কাপর ঘুলা আবিদ'));
        $this->assertNull($parser->extractRealName('দেকি কাপর ঘুলা আবিদ'));

        $conv = $this->makeConv('abid_user_77', null);
        // Simulate AI previously asking for name and customer sending chat fragment instead
        $conv->state_data = ['rural_last_asked' => 'name'];
        $conv->save();

        $this->sendCustomer($conv, 'দেকি কাপর ঘুলা আবিদ');
        $conv->refresh();
        $this->assertSame('abid_user_77', $conv->customer_name);
        $this->assertSame('', (string) ($conv->state_data['rural_collected']['name'] ?? ''));

        // Explicit real name saves cleanly!
        $this->sendCustomer($conv, 'আমার নাম আবিদ');
        $conv->refresh();
        $this->assertSame('আবিদ', $conv->customer_name);
        $this->assertSame('আবিদ', $conv->state_data['real_customer_name'] ?? null);
    }
}
