<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\Tools\SearchProductsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiBudgetAndHumanToneTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_products_tool_filters_by_max_price(): void
    {
        $biz = Business::create(['name' => 'Budget Test Shop', 'public_id' => 'budget-test-'.uniqid()]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Leather Wallet',
            'sku' => 'LW-001',
            'price' => 650,
            'stock_qty' => 10,
        ]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CP-001',
            'price' => 1250,
            'stock_qty' => 5,
        ]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Silk Saree',
            'sku' => 'SS-001',
            'price' => 3400,
            'stock_qty' => 4,
        ]);

        $tool = app(SearchProductsTool::class);
        $res = $tool->execute($biz->id, ['query' => '', 'max_price' => 2000, 'limit' => 5]);

        $this->assertSame(2000.0, $res['max_price']);
        $this->assertSame(2, $res['count']);
        $names = array_column($res['products'], 'name');
        $this->assertContains('Leather Wallet', $names);
        $this->assertContains('Cotton Panjabi', $names);
        $this->assertNotContains('Silk Saree', $names);
    }

    public function test_reply_validator_allows_customer_budget_from_search_tool_and_blocks_hallucinated_price(): void
    {
        $biz = Business::create(['name' => 'Budget Test Shop', 'public_id' => 'budget-test-'.uniqid()]);
        $validator = app(ReplyValidator::class);

        $toolTraces = [
            [
                'tool' => 'SearchProductsTool',
                'result' => [
                    'query' => '',
                    'max_price' => 2000.0,
                    'count' => 2,
                    'products' => [
                        ['id' => 1, 'name' => 'Cotton Panjabi', 'price' => 1250.0, 'effective_price' => 1250.0],
                        ['id' => 2, 'name' => 'Leather Wallet', 'price' => 650.0, 'effective_price' => 650.0],
                    ],
                ],
            ],
            [
                'tool' => 'GetDeliveryInfoTool',
                'result' => [
                    'inside_dhaka_charge' => 60.0,
                    'outside_dhaka_charge' => 120.0,
                ],
            ],
        ];

        $understanding = [
            'language' => 'banglish',
            'intents' => ['gift', 'delivery'],
            'entities' => ['budget' => 2000],
        ];

        $ok = $validator->validate(
            $biz->id,
            '2000 takar moddhe gift er jonno Cotton Panjabi (1250 taka) ba Leather Wallet (650 taka) dekhte paren. Dhaka r vitor delivery charge 60 taka ar baire 120 taka.',
            $understanding,
            $toolTraces,
            ['amar cousin er jonno gift, 2000 takar moddhe ki ache, delivery kalke pabo?'],
        );

        $this->assertTrue($ok['passed'], 'Expected budget reply to pass validation, got: '.implode(', ', $ok['violations']));

        $bad = $validator->validate(
            $biz->id,
            '2000 takar moddhe amader kache 999 takar ekta watch ache.',
            $understanding,
            $toolTraces,
            ['amar cousin er jonno gift, 2000 takar moddhe ki ache'],
        );

        $this->assertFalse($bad['passed']);
        $this->assertContains('ungrounded_money_figure:999', $bad['violations']);
    }

    public function test_reply_generator_v3_prompt_loads_with_hash(): void
    {
        $pv = app(PromptLoader::class)->load('reply_generator', 'v3');
        $this->assertSame('reply_generator', $pv->name);
        $this->assertSame('v3', $pv->version);
        $this->assertNotEmpty($pv->sha256);
        $this->assertStringContainsString('Human Bangladeshi Chat Style', $pv->body);
    }

    public function test_admin_and_seller_ai_reply_auto_mode_persists_across_reload(): void
    {
        $biz = Business::create(['name' => 'Demo Shop', 'public_id' => 'demo-auto-'.uniqid()]);
        \App\Models\Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'demo-auto-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $admin = \App\Models\User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
        ]);
        $seller = \App\Models\User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        // Seed stale outside_hours_action = 'auto' to ensure save does not silently fail validation
        \App\Models\SellerSetting::create([
            'business_id' => $biz->id,
            'ai_pipeline_mode' => 'ai_first',
            'ai_mode' => 'draft',
            'channel_modes_json' => ['facebook' => 'draft', 'whatsapp' => 'draft', 'instagram' => 'draft', 'comment' => 'draft'],
            'outside_hours_action' => 'auto',
        ]);

        // 1. Seller saves Messenger = auto
        $res = $this->actingAs($seller)->post('/settings/ai-reply', [
            'facebook' => 'auto',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'comment' => 'auto',
            'outside_hours_action' => 'draft',
            'tone' => 'friendly',
            'languages' => ['bn', 'banglish', 'en'],
            'handoff_sla_minutes' => 15,
            'ai_disclosure_enabled' => false,
        ]);

        $res->assertRedirect();
        $res->assertSessionHas('success');
        $res->assertSessionHasNoErrors();

        $ss = \App\Models\SellerSetting::where('business_id', $biz->id)->first();
        $this->assertSame('auto', $ss->ai_mode);
        $this->assertSame('auto', $ss->channel_modes_json['facebook']);

        $page = $this->actingAs($seller)->get('/settings?tab=ai');
        $page->assertOk();
        $page->assertInertia(fn ($p) => $p
            ->where('ai.autonomy.facebook', 'auto')
            ->where('ai.seller_settings.channel_modes.facebook', 'auto')
        );

        // 2. Platform admin (outside view-as) saves Messenger = auto -> persists across reload
        $resAdmin = $this->actingAs($admin)->post('/settings/ai-reply', [
            'facebook' => 'auto',
            'whatsapp' => 'draft',
            'instagram' => 'draft',
            'comment' => 'auto',
            'outside_hours_action' => 'draft',
            'tone' => 'friendly',
            'languages' => ['bn', 'banglish', 'en'],
            'handoff_sla_minutes' => 15,
            'ai_disclosure_enabled' => false,
        ]);
        $resAdmin->assertRedirect();
        $resAdmin->assertSessionHas('success');
        $resAdmin->assertSessionHasNoErrors();

        $pageAdmin = $this->actingAs($admin)->get('/settings?tab=ai');
        $pageAdmin->assertOk();
        $pageAdmin->assertInertia(fn ($p) => $p
            ->where('ai.autonomy.facebook', 'auto')
            ->where('ai.seller_settings.channel_modes.facebook', 'auto')
        );
    }

    public function test_zernio_webhook_updates_existing_messenger_user_name_and_avatar(): void
    {
        $biz = Business::create(['name' => 'Avatar Shop', 'public_id' => 'avatar-'.uniqid()]);
        $conn = \App\Models\ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'zernio',
            'external_id' => 'acc_123',
            'display_name' => 'Test Page',
            'status' => 'connected',
            'meta' => ['page_id' => 'page_123'],
        ]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_999',
            'customer_name' => 'Messenger user',
            'channel_connection_id' => $conn->id,
        ]);

        \Illuminate\Support\Facades\Http::fake([
            'https://example.com/*' => \Illuminate\Support\Facades\Http::response('', 404),
        ]);

        $ev = \App\Models\WebhookEvent::create([
            'provider' => 'zernio',
            'event_id' => 'ev_name_1',
            'event_type' => 'message.received',
            'status' => 'pending',
            'payload_enc' => [
                'id' => 'ev_name_1',
                'event' => 'message.received',
                'account' => ['id' => 'acc_123', 'platform' => 'facebook'],
                'conversation' => [
                    'id' => 'zconv_1',
                    'participantId' => 'psid_999',
                    'participantName' => 'K M Abu Sufian',
                    'participantPicture' => 'https://example.com/pic.jpg',
                ],
                'message' => [
                    'id' => 'm_name_1',
                    'direction' => 'incoming',
                    'text' => 'Hi',
                    'sender' => [
                        'id' => 'psid_999',
                        'name' => 'K M Abu Sufian',
                        'picture' => 'https://example.com/pic.jpg',
                    ],
                ],
            ],
            'received_at' => now(),
        ]);

        app(\App\Services\Zernio\ZernioWebhookProcessor::class)->process($ev);

        $conv->refresh();
        $this->assertSame('K M Abu Sufian', $conv->customer_name);
        $this->assertSame('https://example.com/pic.jpg', $conv->state_data['customer_avatar'] ?? null);
    }

    public function test_short_product_name_inherits_banglish_conversation_language(): void
    {
        $detector = app(\App\Services\Ai\Pipeline\LanguageDetector::class);
        $lang = $detector->resolveWithHistory('T shirt', 'en', ['T shirt', 'Apni ki ki product bikri koren?']);
        $this->assertSame('banglish', $lang);

        // Pure English sentence stays 'en'
        $this->assertSame('en', $detector->resolveWithHistory('What is the price of T shirt?', 'en', ['Apni ki ki product bikri koren?']));

        // Validator accepts natural Banglish reply when customer just typed "T shirt"
        $biz = Business::create(['name' => 'Lang Shop', 'public_id' => 'lang-'.uniqid()]);
        $val = app(ReplyValidator::class)->validate(
            $biz->id,
            'Ji vaiya, T-Shirt Pack (3 pcs) er dam 899 taka, stock e ache. Kon size lagbe?',
            ['language' => 'en', 'intents' => ['price', 'stock'], 'entities' => []],
            [[
                'tool' => 'GetProductDetailsTool',
                'result' => ['found' => true, 'id' => 1, 'name' => 'T-Shirt Pack (3 pcs)', 'effective_price' => 899.0],
            ]],
            ['T shirt', 'Apni ki ki product bikri koren?'],
        );
        // Note: product #1 doesn't exist in this empty DB, only assert no language_mismatch violation
        $this->assertNotContains('language_mismatch:expected_en_got_banglish', $val['violations']);
    }

    public function test_dev_login_does_not_rehash_password_and_invalidate_other_sessions(): void
    {
        $this->get('http://localhost/dev-login/seller')->assertRedirect();
        $firstHash = \App\Models\User::where('email', 'admin@skaleup.test')->value('password');
        $this->assertNotEmpty($firstHash);

        $this->get('http://localhost/dev-login/seller')->assertRedirect();
        $secondHash = \App\Models\User::where('email', 'admin@skaleup.test')->value('password');
        $this->assertSame($firstHash, $secondHash);
    }

    public function test_negotiation_refusal_echoing_low_offer_with_approved_counter_passes_validator(): void
    {
        $biz = Business::create(['name' => 'Neg Shop', 'public_id' => 'neg-'.uniqid()]);
        $prod = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - Blue', 'sku' => 'CPB-1', 'price' => 1250, 'stock_qty' => 10]);

        $toolTraces = [[
            'tool' => 'QuoteNegotiationTool',
            'result' => [
                'found' => true,
                'product_id' => $prod->id,
                'effective_price' => 1250.0,
                'floor_price' => 1063.0,
                'decision' => ['offer' => 1188.0],
            ],
        ]];
        $understanding = [
            'language' => 'banglish',
            'intents' => ['bargain'],
            'entities' => ['budget' => '850'],
        ];

        // Polite decline echoing 850 + quoting approved 1188 -> PASSES!
        $ok = app(ReplyValidator::class)->validate(
            $biz->id,
            'Na vaiya, 850 takay to shombhob na — apnar jonno 1188 taka rakhte parbo. Niben ki?',
            $understanding,
            $toolTraces,
            ['850 tk rakha jabe?'],
        );
        $this->assertTrue($ok['passed'], 'Decline+counter should pass: '.implode(', ', $ok['violations']));

        // Actually offering 850 (below floor, no approved counter) -> STILL BLOCKED!
        $bad = app(ReplyValidator::class)->validate(
            $biz->id,
            'Ji vaiya, 850 takay diye dibo.',
            $understanding,
            $toolTraces,
            ['850 tk rakha jabe?'],
        );
        $this->assertFalse($bad['passed']);
        $this->assertContains('below_negotiation_floor:850<1063', $bad['violations']);
    }

    public function test_check_stock_tool_matches_42_with_L_variant(): void
    {
        $biz = Business::create(['name' => 'Size Shop', 'public_id' => 'sz-'.uniqid()]);
        $prod = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-SZ', 'price' => 1250, 'stock_qty' => 10]);
        \App\Models\ProductVariant::create([
            'business_id' => $biz->id,
            'product_id' => $prod->id,
            'name' => 'L',
            'sku' => 'CP-SZ-L',
            'stock_qty' => 7,
            'reserved_qty' => 0,
        ]);

        $res = app(\App\Services\Ai\Tools\CheckStockTool::class)->execute($biz->id, [
            'product_id' => $prod->id,
            'variant' => '42',
            'quantity' => 1,
        ]);

        $this->assertTrue($res['found']);
        $this->assertNotNull($res['matched_variant']);
        $this->assertSame('L', $res['matched_variant']['name']);
        $this->assertSame(7, $res['matched_variant']['available']);
    }

    public function test_stale_negotiation_from_previous_product_never_bleeds_or_undercuts_customer_offer(): void
    {
        $biz = Business::create(['name' => 'No Bleed Shop', 'public_id' => 'nb-'.uniqid()]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-NB', 'price' => 650, 'stock_qty' => 5]);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack', 'sku' => 'TS-NB', 'price' => 899, 'stock_qty' => 20]);
        $panjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-NB', 'price' => 1250, 'stock_qty' => 20]);

        // Conversation previously bargained Leather Wallet down to 553 (step 4)
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_nb_1',
            'customer_name' => 'Test',
            'product_id' => $wallet->id,
            'neg_offer' => 553,
            'neg_step' => 4,
        ]);

        // Customer switches to T-Shirt Pack (899, floor 765) and offers 850:
        // Must NEVER offer 553 or 765 (must counter >= 850 or accept 850!)
        $qTshirt = app(\App\Services\Ai\Tools\QuoteNegotiationTool::class)->execute($biz->id, [
            'product_id' => $tshirt->id,
            'conversation_id' => $conv->id,
            'customer_offer' => 850,
        ]);
        $this->assertTrue($qTshirt['found']);
        $this->assertGreaterThanOrEqual(850.0, (float) $qTshirt['decision']['offer']);
        $this->assertGreaterThanOrEqual((float) $qTshirt['floor_price'], (float) $qTshirt['decision']['offer']);

        // Customer switches to Cotton Panjabi (1250, floor 1063) and offers 850:
        // Must counter at step 1 (1188), NEVER leak 553!
        $qPanjabi = app(\App\Services\Ai\Tools\QuoteNegotiationTool::class)->execute($biz->id, [
            'product_id' => $panjabi->id,
            'conversation_id' => $conv->id,
            'customer_offer' => 850,
        ]);
        $this->assertSame('counter', $qPanjabi['decision']['kind']);
        $this->assertSame(1188.0, (float) $qPanjabi['decision']['offer']);
    }
}
