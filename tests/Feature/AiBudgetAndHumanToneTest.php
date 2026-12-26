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
        app()->detectEnvironment(fn () => 'local');
        config(['app.dev_login_enabled' => true]);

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

    public function test_wallet_er_dam_koto_resolves_leather_wallet_and_followup_never_jumps_to_stale_summary(): void
    {
        $biz = Business::create(['name' => 'Focus Shop', 'public_id' => 'foc-'.uniqid()]);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack (3 pcs)', 'sku' => 'TS-301', 'price' => 899, 'stock_qty' => 20]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-401', 'price' => 650, 'stock_qty' => 5]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_wallet_1',
            'customer_name' => 'Abu Sufian',
        ]);

        // Stale summary has T-Shirt Pack
        \App\Models\ConversationSummary::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'version' => 1,
            'summary_json_enc' => [
                'products_discussed' => [['id' => $tshirt->id, 'name' => $tshirt->name]],
                'open_order_state' => ['items' => [['product_id' => $tshirt->id, 'name' => $tshirt->name]]],
            ],
            'covers_up_to_message_id' => 1,
            'turn_count' => 1,
        ]);

        $resolver = app(\App\Services\Ai\Pipeline\ProductResolver::class);

        // 1. "wallet er dam koto?" MUST deterministically resolve Leather Wallet (not missed by "er")
        $res1 = $resolver->resolve($biz->id, 'wallet er dam koto?', $conv, ['intents' => ['price']]);
        $this->assertSame($wallet->id, $res1['resolved_product_id']);
        $this->assertSame('explicit_text', $res1['source']);
        $this->assertFalse($res1['needs_clarification']);

        // 2. Even if conv->product_id was still null, recent message mentioning Leather Wallet MUST win over stale T-Shirt summary!
        \App\Models\ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'wallet er dam koto?',
            'status' => 'sent',
        ]);
        \App\Models\ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Ji vaiya, Leather Wallet er dam 650 taka, stock e ache.',
            'status' => 'sent',
        ]);

        $res2 = $resolver->resolve($biz->id, '100 tk dimu', $conv, ['intents' => ['bargain']]);
        $this->assertSame($wallet->id, $res2['resolved_product_id']);
        $this->assertSame('recent_message_focus', $res2['source']);
    }

    public function test_create_order_draft_tool_accepts_phone_address_aliases_and_creates_real_order_with_server_pricing(): void
    {
        $biz = Business::create([
            'name' => 'Order Shop',
            'public_id' => 'ord-'.uniqid(),
        ]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Test order credit', null);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-ORD', 'price' => 650, 'stock_qty' => 5, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_ord_1',
            'customer_name' => 'Abu Sufian',
            'product_id' => $wallet->id,
            'neg_offer' => 618,
            'neg_step' => 1,
        ]);

        $tool = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class);

        // Pass LLM-style aliases ("phone", "address", "name", arbitrary fake "unit_price": 854) with confirmed=false
        $preview = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'qty' => 1,
            'unit_price' => 854, // MUST be ignored — server computes 650 - 32 discount = 618!
            'name' => 'Abu Sufian',
            'phone' => '01774251164',
            'address' => 'Barishal',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $preview['status']);
        $this->assertSame('01774251164', $preview['customer_phone']);
        $this->assertSame('Barishal', $preview['customer_address']);
        $this->assertSame(650.0, (float) $preview['subtotal']);
        $this->assertSame(32.0, (float) $preview['discount']);
        $this->assertSame(120.0, (float) $preview['delivery_charge']);
        $this->assertSame(738.0, (float) $preview['grand_total']);

        // Confirm with alias "confirm" => true -> REAL order row created in orders table!
        $created = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'phone' => '01774251164',
            'address' => 'Barishal',
            'confirm' => true,
        ]);
        $this->assertSame('order_created', $created['status']);
        $this->assertNotEmpty($created['order_id']);
        $this->assertNotEmpty($created['invoice_no']);
        $this->assertSame('Leather Wallet', $created['product_name']);
        $this->assertSame(738.0, (float) $created['grand_total']);

        $dbOrder = \App\Models\Order::find($created['order_id']);
        $this->assertNotNull($dbOrder);
        $this->assertSame('01774251164', $dbOrder->customer_phone);
        $this->assertSame('Barishal', $dbOrder->customer_address);
        $this->assertSame(738.0, (float) $dbOrder->grand_total);
    }

    public function test_validator_blocks_fake_order_confirmation_when_no_real_order_created(): void
    {
        $biz = Business::create(['name' => 'Val Order Shop', 'public_id' => 'vo-'.uniqid()]);
        $validator = app(ReplyValidator::class);

        // No CreateOrderDraftTool order_created trace -> MUST FAIL with fake_order_confirmation!
        $fakeEn = $validator->validate(
            $biz->id,
            'Thank you Abu Sufian. Your order for Leather Wallet has been placed with 120 taka delivery charge for Barishal.',
            ['language' => 'en', 'intents' => ['place_order'], 'entities' => []],
            [
                ['tool' => 'GetDeliveryInfoTool', 'result' => ['outside_dhaka_charge' => 120.0, 'applicable_charge' => 120.0]],
                ['tool' => 'CreateOrderDraftTool', 'result' => ['status' => 'collect_more', 'missing_fields' => ['phone']]],
            ],
            ['Abu Sufian 01774251164 Barishal'],
        );
        $this->assertFalse($fakeEn['passed']);
        $this->assertContains('fake_order_confirmation', $fakeEn['violations']);

        $fakeBn = $validator->validate(
            $biz->id,
            'ধন্যবাদ ভাইয়া, আপনার অর্ডারটি কনফার্ম হয়েছে।',
            ['language' => 'bn', 'intents' => ['place_order'], 'entities' => []],
            [],
            ['অর্ডার দেন'],
        );
        $this->assertFalse($fakeBn['passed']);
        $this->assertContains('fake_order_confirmation', $fakeBn['violations']);

        // Asking the customer to confirm MUST NOT be falsely flagged
        $askConfirm = $validator->validate(
            $biz->id,
            'Leather Wallet 618 taka ar delivery 120 taka, mot 738 taka. Order confirm korbo?',
            ['language' => 'banglish', 'intents' => ['place_order'], 'entities' => []],
            [['tool' => 'CreateOrderDraftTool', 'result' => ['status' => 'awaiting_confirmation', 'unit_price' => 618.0, 'delivery_charge' => 120.0, 'grand_total' => 738.0]]],
            ['Abu Sufian 01774251164 Barishal'],
        );
        $this->assertTrue($askConfirm['passed'], 'Asking confirmation should pass: '.implode(', ', $askConfirm['violations']));

        // Real order_created trace -> PASSES!
        $realOrder = $validator->validate(
            $biz->id,
            'Thank you Abu Sufian. Your order for Leather Wallet has been placed, total 738 taka including 120 taka delivery.',
            ['language' => 'en', 'intents' => ['place_order'], 'entities' => []],
            [['tool' => 'CreateOrderDraftTool', 'result' => ['status' => 'order_created', 'order_id' => 99, 'invoice_no' => 'OB999', 'delivery_charge' => 120.0, 'grand_total' => 738.0]]],
            ['Confirm'],
        );
        $this->assertTrue($realOrder['passed'], 'Real order_created should pass: '.implode(', ', $realOrder['violations']));
    }

    public function test_outbound_reply_sender_suppresses_identical_duplicate_within_30_seconds(): void
    {
        $biz = Business::create(['name' => 'Dup Shop', 'public_id' => 'dup-'.uniqid()]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_dup_1',
            'customer_name' => 'Dup Customer',
            'last_message_at' => now(),
        ]);
        \App\Models\ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Order den',
            'status' => 'sent',
        ]);
        $existingOut = \App\Models\ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Ji vaiya, order confirm korar jonno nam, phone ar address den.',
            'status' => 'sent',
        ]);

        $res = app(\App\Services\Ai\Pipeline\OutboundReplySender::class)->deliver(
            conversation: $conv,
            text: 'Ji vaiya, order confirm korar jonno nam, phone ar address den.',
            aiMode: 'full_auto',
            withinBusinessHours: true,
            outsideHoursAction: 'draft',
        );

        $this->assertFalse($res['sent']);
        $this->assertSame('ignored', $res['final_action']);
        $this->assertSame('duplicate_reply_suppressed', $res['error']);
        $this->assertSame($existingOut->id, $res['message_id']);
    }

    public function test_multi_product_order_charges_delivery_once_and_creates_one_order_with_all_items(): void
    {
        $biz = Business::create(['name' => 'Multi Shop', 'public_id' => 'multi-'.uniqid()]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Multi test', null);

        $panjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-M1', 'price' => 1250, 'stock_qty' => 10, 'manage_stock' => true]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-M1', 'price' => 650, 'stock_qty' => 10, 'manage_stock' => true]);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack', 'sku' => 'TS-M1', 'price' => 899, 'stock_qty' => 10, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_multi_1',
            'customer_name' => 'Abu Sufian',
        ]);

        $tool = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class);

        // Step 1: Customer starts with 2 products together (Panjabi + Wallet)
        $step1 = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'items' => [
                ['product_id' => $panjabi->id, 'quantity' => 1],
                ['product_id' => $wallet->id, 'quantity' => 1],
            ],
            'customer_name' => 'Abu Sufian',
            'phone' => '01774251164',
            'address' => 'Barishal',
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $step1['status']);
        $this->assertSame(2, $step1['item_count']);
        $this->assertSame(1900.0, (float) $step1['subtotal']); // 1250 + 650
        $this->assertSame(120.0, (float) $step1['delivery_charge']); // ONCE, not 240!
        $this->assertSame(2020.0, (float) $step1['grand_total']);

        // Step 2: Before confirming, customer adds a 3rd product (T-Shirt Pack) in a separate message
        $step2 = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'add_items' => [['product_id' => $tshirt->id, 'quantity' => 1]],
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $step2['status']);
        $this->assertSame(3, $step2['item_count']);
        $this->assertSame(2799.0, (float) $step2['subtotal']); // 1250 + 650 + 899
        $this->assertSame(120.0, (float) $step2['delivery_charge']); // STILL ONCE (NOT 360)!
        $this->assertSame(2919.0, (float) $step2['grand_total']);

        // Verify ONE single order row, 3 order_items, and ONLY 1 point deducted (10 -> 9)!
        $this->assertSame(1, \App\Models\Order::where('business_id', $biz->id)->count());
        $dbOrder = \App\Models\Order::with('items')->find($step2['order_id']);
        $this->assertCount(3, $dbOrder->items);
        $this->assertSame(120.0, (float) $dbOrder->delivery_charge);
        $this->assertSame(2919.0, (float) $dbOrder->grand_total);
        $this->assertSame(9, app(\App\Services\TokenService::class)->balance($biz->id));
    }

    public function test_followup_item_merges_into_unshipped_processing_order_with_zero_extra_delivery_and_charges_new_delivery_if_already_shipped(): void
    {
        $biz = Business::create(['name' => 'Merge Shop', 'public_id' => 'mrg-'.uniqid()]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Merge test', null);

        $panjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-MG', 'price' => 1250, 'stock_qty' => 10, 'manage_stock' => true]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-MG', 'price' => 650, 'stock_qty' => 10, 'manage_stock' => true]);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack', 'sku' => 'TS-MG', 'price' => 899, 'stock_qty' => 10, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_merge_1',
            'customer_name' => 'Abu Sufian',
        ]);

        $tool = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class);

        // 1. Night order: Panjabi placed (status=Processing, NOT shipped to courier yet) -> 1250 + 120 = 1370
        $night = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $panjabi->id,
            'quantity' => 1,
            'customer_name' => 'Abu Sufian',
            'phone' => '01774251164',
            'address' => 'Barishal',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $night['status']);
        $this->assertFalse($night['merged_into_existing_order']);
        $this->assertSame(1370.0, (float) $night['grand_total']);
        $this->assertSame(9, app(\App\Services\TokenService::class)->balance($biz->id));

        // 2. Next morning (STILL in Processing, not handed to courier): customer adds Leather Wallet!
        //    Preview must show will_merge_into_open_order=true and additional_delivery_charge=0.0!
        $morningPreview = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'quantity' => 1,
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $morningPreview['status']);
        $this->assertTrue($morningPreview['will_merge_into_open_order']);
        $this->assertSame(0.0, (float) $morningPreview['additional_delivery_charge']);
        $this->assertSame(120.0, (float) $morningPreview['delivery_charge']);
        $this->assertSame(2020.0, (float) $morningPreview['grand_total']); // 1250 + 650 + 120 (ONCE!)

        // Confirm morning add-on -> MERGED into the SAME order, ZERO extra delivery, ZERO extra point!
        $morningMerged = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'quantity' => 1,
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $morningMerged['status']);
        $this->assertTrue($morningMerged['merged_into_existing_order']);
        $this->assertSame($night['order_id'], $morningMerged['order_id']);
        $this->assertSame($night['invoice_no'], $morningMerged['invoice_no']);
        $this->assertSame(0.0, (float) $morningMerged['additional_delivery_charge']);
        $this->assertSame(120.0, (float) $morningMerged['delivery_charge']);
        $this->assertSame(2020.0, (float) $morningMerged['grand_total']);
        $this->assertSame(1, \App\Models\Order::where('business_id', $biz->id)->count());
        $this->assertSame(9, app(\App\Services\TokenService::class)->balance($biz->id)); // Still 9 points!
        $wallet->refresh();
        $this->assertSame(1, (int) $wallet->reserved_qty); // Added item stock properly reserved!

        // 3. Now simulate handing that order to courier (status = Shipped + consignment_id)!
        \App\Models\Order::whereKey($night['order_id'])->update([
            'status' => 'Shipped',
            'consignment_id' => 'CN-999888',
            'shipped_at' => now(),
        ]);

        // 4. Customer now asks for T-Shirt Pack AFTER parcel already went to courier!
        //    MUST create a NEW order with a NEW 120 tk delivery charge!
        $afterShip = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $tshirt->id,
            'quantity' => 1,
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $afterShip['status']);
        $this->assertFalse($afterShip['merged_into_existing_order']);
        $this->assertTrue($afterShip['previous_order_already_shipped']);
        $this->assertSame($night['invoice_no'], $afterShip['previous_invoice_no']);
        $this->assertNotSame($night['order_id'], $afterShip['order_id']);
        $this->assertSame(120.0, (float) $afterShip['delivery_charge']);
        $this->assertSame(1019.0, (float) $afterShip['grand_total']); // 899 + 120 NEW delivery!
        $this->assertSame(2, \App\Models\Order::where('business_id', $biz->id)->count());
        $this->assertSame(8, app(\App\Services\TokenService::class)->balance($biz->id)); // 2nd order -> 8 points!
    }

    public function test_product_resolver_matches_customer_photo_via_vision_description_and_handles_ambiguous_or_unknown_images(): void
    {
        $biz = Business::create(['name' => 'Vision Shop', 'public_id' => 'vis-'.uniqid()]);
        $whitePanjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - White', 'sku' => 'CP-W', 'price' => 1250, 'stock_qty' => 10]);
        $bluePanjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - Blue', 'sku' => 'CP-B', 'price' => 1250, 'stock_qty' => 10]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-V', 'price' => 650, 'stock_qty' => 5]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_vis_1',
            'customer_name' => 'Test Buyer',
        ]);

        $resolver = app(\App\Services\Ai\Pipeline\ProductResolver::class);

        // 1. Customer sends photo of a White Cotton Panjabi + types "price"
        $resWhite = $resolver->resolve($biz->id, 'price', $conv, [
            'image_unmatched' => true,
            'image_description' => 'This image shows a traditional white cotton panjabi on a hanger.',
            'intents' => ['price'],
        ]);
        $this->assertSame($whitePanjabi->id, $resWhite['resolved_product_id']);
        $this->assertSame('vision_image_match', $resWhite['source']);
        $this->assertFalse($resWhite['needs_clarification']);

        // 2. Customer sends photo of a Cotton Panjabi (no color match) + types "eta ache?" -> ambiguous candidates [white, blue]
        $resAmb = $resolver->resolve($biz->id, 'eta ache?', $conv, [
            'image_unmatched' => true,
            'image_description' => 'Cotton Panjabi',
            'intents' => ['stock'],
        ]);
        $this->assertNull($resAmb['resolved_product_id']);
        $this->assertSame('vision_image_ambiguous', $resAmb['source']);
        $this->assertTrue($resAmb['needs_clarification']);
        $this->assertEqualsCanonicalizing([$whitePanjabi->id, $bluePanjabi->id], $resAmb['candidate_product_ids']);

        // 3. Customer sends photo of a brown leather wallet with NO caption
        $resWallet = $resolver->resolve($biz->id, '', $conv, [
            'image_unmatched' => true,
            'image_description' => 'Brown Leather Wallet',
            'intents' => ['price'],
        ]);
        $this->assertSame($wallet->id, $resWallet['resolved_product_id']);
        $this->assertSame('vision_image_match', $resWallet['source']);

        // 4. Customer sends photo of an unrelated item (not in catalog) -> stays image_unmatched
        $resUnknown = $resolver->resolve($biz->id, 'price', $conv, [
            'image_unmatched' => true,
            'image_description' => 'Red sports bicycle',
            'intents' => ['price'],
        ]);
        $this->assertNull($resUnknown['resolved_product_id']);
        $this->assertSame('image_unmatched', $resUnknown['source']);
        $this->assertTrue($resUnknown['needs_clarification']);
    }

    public function test_ai_outbound_reply_never_swallows_inbound_messages_that_arrived_mid_generation(): void
    {
        $biz = Business::create(['name' => 'Burst Shop', 'public_id' => 'brst-'.uniqid()]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_burst_1',
            'customer_name' => 'Test Customer',
        ]);

        // 1. First inbound message processed by Run #1
        $in1 = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'size L, 1 ta', 'status' => 'sent',
        ]);
        // 2. Newer inbound messages arrive WHILE Run #1 is still generating its reply
        $in2 = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'thikana: House 1, Dhaka', 'status' => 'sent',
        ]);
        $in3 = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'delivery charge koto?', 'status' => 'sent',
        ]);
        // 3. Run #1 finishes and inserts an AI outbound message with ID > $in3->id!
        $aiOut = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'out', 'sender' => 'ai', 'body' => 'phone ar address din', 'status' => 'sent',
        ]);
        \App\Models\AiRun::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'inbound_message_id' => $in1->id,
            'reply_message_id' => $aiOut->id,
            'pipeline_mode' => 'ai_first',
            'final_action' => 'sent',
        ]);

        // collectUnprocessedBurst MUST still return [$in2, $in3] instead of dropping them!
        $orch = app(\App\Services\Ai\Pipeline\AiPipelineOrchestrator::class);
        $ref = new \ReflectionMethod($orch, 'collectUnprocessedBurst');
        $ref->setAccessible(true);
        $burst = $ref->invoke($orch, $conv, $in3->id);

        $this->assertSame([$in2->id, $in3->id], $burst->pluck('id')->all());
    }

    public function test_create_order_draft_tool_flags_invalid_bd_phone_prefix_explicitly(): void
    {
        $biz = Business::create(['name' => 'Phone Shop', 'public_id' => 'phn-'.uniqid()]);
        $panjabi = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-PH', 'price' => 1250, 'stock_qty' => 10]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_phn_1', 'customer_name' => 'Test',
        ]);

        $res = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class)->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $panjabi->id,
            'customer_name' => 'Test Customer',
            'phone' => '01000000000', // Invalid BD prefix (valid: 013-019)
            'address' => 'House 1, Road 1, Dhaka',
            'confirmed' => false,
        ]);

        $this->assertSame('collect_more', $res['status']);
        $this->assertSame(['phone'], $res['missing_fields']);
        $this->assertSame('01000000000', $res['invalid_phone_provided']);
        $this->assertNotEmpty($res['phone_error']);
    }

    public function test_old_orphaned_messages_from_prior_session_are_excluded_from_fresh_burst_and_job_is_unique_until_processing(): void
    {
        $this->assertInstanceOf(
            \Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing::class,
            new \App\Jobs\Ai\RunAiPipelineJob(1, 1)
        );

        $biz = Business::create(['name' => 'Span Shop', 'public_id' => 'spn-'.uniqid()]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_span_1', 'customer_name' => 'Test Customer',
        ]);

        // Old unprocessed message with bad phone from 10 minutes ago
        $oldBadPhone = new \App\Models\ChatMessage([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'phone: 01000000000', 'status' => 'sent',
        ]);
        $oldBadPhone->created_at = now()->subMinutes(10);
        $oldBadPhone->updated_at = now()->subMinutes(10);
        $oldBadPhone->save();

        // Fresh turn sent right now (within 2 seconds of each other)
        $fresh1 = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'accha 1125 takay order confirm koren', 'status' => 'sent',
        ]);
        $fresh2 = \App\Models\ChatMessage::create([
            'business_id' => $biz->id, 'conversation_id' => $conv->id,
            'direction' => 'in', 'sender' => 'customer', 'body' => 'phone: 01712345678', 'status' => 'sent',
        ]);

        $orch = app(\App\Services\Ai\Pipeline\AiPipelineOrchestrator::class);
        $ref = new \ReflectionMethod($orch, 'collectUnprocessedBurst');
        $ref->setAccessible(true);
        $burst = $ref->invoke($orch, $conv, $fresh2->id);

        // Old 10-min bad phone MUST be excluded; both fresh messages included together!
        $this->assertSame([$fresh1->id, $fresh2->id], $burst->pluck('id')->all());
    }

    public function test_separate_new_order_never_merges_into_open_order_and_policy_does_not_handoff_cart_edits(): void
    {
        $biz = Business::create(['name' => 'Sep Shop', 'public_id' => 'sep-'.uniqid()]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Sep test', null);

        $panjabiWhite = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - White', 'sku' => 'CP-W1', 'price' => 1250, 'stock_qty' => 20, 'manage_stock' => true]);
        $panjabiBlue = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - Blue', 'sku' => 'CP-B1', 'price' => 1250, 'stock_qty' => 20, 'manage_stock' => true]);
        $saree = Product::create(['business_id' => $biz->id, 'name' => 'Silk Saree - Red', 'sku' => 'SS-R1', 'price' => 3400, 'stock_qty' => 5, 'manage_stock' => true]);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack (3 pcs)', 'sku' => 'TS-P1', 'price' => 899, 'stock_qty' => 20, 'manage_stock' => true]);
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-S1', 'price' => 650, 'stock_qty' => 5, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_sep_1',
            'customer_name' => 'Test Customer', 'customer_phone' => '01712345678',
            'customer_address' => 'House 1, Road 1, Dhanmondi, Dhaka',
        ]);
        $setting = \App\Models\SellerSetting::create([
            'business_id' => $biz->id, 'ai_pipeline_mode' => 'ai_first', 'ai_mode' => 'full_auto',
        ]);

        // 1. Existing open Processing order (OB-like, 1x Blue Panjabi = 1250 + 60 = 1310)
        $tool = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class);
        $firstOrder = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $panjabiBlue->id,
            'quantity' => 1,
            'customer_name' => 'Test Customer',
            'phone' => '01712345678',
            'address' => 'House 1, Road 1, Dhanmondi, Dhaka',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $firstOrder['status']);
        $this->assertSame(1310.0, (float) $firstOrder['grand_total']);

        // 2. PolicyEngine MUST NOT handoff when customer edits multi-item cart / asks "notun order, ager ta na / sob miliye dam koto?"
        $policy = app(\App\Services\Ai\Pipeline\PolicyEngine::class);
        $cartEval = $policy->evaluatePostUnderstanding($conv, $setting, [
            'intents' => ['modify_order', 'place_order', 'price'],
            'risk_flags' => [],
            'sentiment' => 'calm',
            'entities' => [],
        ], 'notun order, ager ta na. wallet ta bad. sob miliye dam koto?');
        $this->assertSame('generate', $cartEval['action']);

        // Pure past-order modification (no cart/new order) MUST still handoff
        $pastEditEval = $policy->evaluatePostUnderstanding($conv, $setting, [
            'intents' => ['modify_order'],
            'risk_flags' => [],
            'sentiment' => 'calm',
            'entities' => [],
        ], 'Please change delivery address on my old order OB324');
        $this->assertSame('hard_handoff', $pastEditEval['action']);
        $this->assertSame('modify_order', $pastEditEval['reason']);

        // 3. Multi-item separate_new_order preview & confirm (Saree 3400 + T-Shirt 899 + White Panjabi M 1250 = 5549 + 60 Dhaka = 5609)
        //    First include wallet then remove wallet, adjust T-Shirt 2->1 -> exact 3 items!
        $preview = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'separate_new_order' => true,
            'items' => [
                ['product_id' => $saree->id, 'quantity' => 1],
                ['product_id' => $tshirt->id, 'quantity' => 1],
                ['product_id' => $panjabiWhite->id, 'variant' => 'M', 'quantity' => 1],
            ],
            'confirmed' => false,
        ]);
        $this->assertSame('awaiting_confirmation', $preview['status']);
        $this->assertFalse($preview['will_merge_into_open_order']);
        $this->assertTrue($preview['separate_new_order']);
        $this->assertSame(3, $preview['item_count']);
        $this->assertSame(5549.0, (float) $preview['subtotal']);
        $this->assertSame(60.0, (float) $preview['delivery_charge']);
        $this->assertSame(5609.0, (float) $preview['grand_total']);

        // Confirm separate_new_order (flag persisted in draft!) -> BRAND NEW order, first order untouched!
        $secondOrder = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $secondOrder['status']);
        $this->assertFalse($secondOrder['merged_into_existing_order']);
        $this->assertNotSame($firstOrder['order_id'], $secondOrder['order_id']);
        $this->assertSame(5549.0, (float) $secondOrder['subtotal']);
        $this->assertSame(60.0, (float) $secondOrder['delivery_charge']);
        $this->assertSame(5609.0, (float) $secondOrder['grand_total']);
        $this->assertSame(2, \App\Models\Order::where('business_id', $biz->id)->count());

        // First order still has ONLY 1 item (1310.00), completely untouched!
        $firstReload = \App\Models\Order::with('items')->find($firstOrder['order_id']);
        $this->assertCount(1, $firstReload->items);
        $this->assertSame(1310.0, (float) $firstReload->grand_total);
        // Second order has 3 items with size M preserved on White Panjabi!
        $secondReload = \App\Models\Order::with('items')->find($secondOrder['order_id']);
        $this->assertCount(3, $secondReload->items);
        $this->assertSame('M', $secondReload->items->firstWhere('product_id', $panjabiWhite->id)->variant_name);
    }

    public function test_update_order_details_tool_updates_unshipped_order_in_place_and_validator_blocks_fake_update_claims(): void
    {
        $biz = Business::create(['name' => 'Upd Shop', 'public_id' => 'upd-'.uniqid()]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Upd test', null);
        $saree = Product::create(['business_id' => $biz->id, 'name' => 'Silk Saree - Red', 'sku' => 'SS-UP', 'price' => 3400, 'stock_qty' => 5, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_upd_1',
            'customer_name' => 'Test Customer', 'customer_phone' => '01712345678',
            'customer_address' => 'House 1, Road 1, Dhanmondi, Dhaka',
        ]);

        // Create 1 unshipped Processing order (3400 + 60 Dhaka = 3460)
        $created = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class)->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $saree->id,
            'quantity' => 1,
            'customer_name' => 'Test Customer',
            'phone' => '01712345678',
            'address' => 'House 1, Road 1, Dhanmondi, Dhaka',
            'confirmed' => true,
        ]);
        $invoice = $created['invoice_no'];
        $this->assertSame(1, \App\Models\Order::where('business_id', $biz->id)->count());

        // 1. Update address (Mirpur, Dhaka — same zone 60 tk), phone (01712345679), delivery note -> updates IN PLACE, NO 2nd order!
        $updTool = app(\App\Services\Ai\Tools\UpdateOrderDetailsTool::class);
        $upd1 = $updTool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'invoice_no' => $invoice,
            'customer_address' => 'House 2, Road 5, Mirpur, Dhaka',
            'customer_phone' => '01712345679',
            'delivery_note' => 'Deliver tomorrow after 5 PM',
        ]);
        $this->assertSame('order_updated', $upd1['status']);
        $this->assertSame($created['order_id'], $upd1['order_id']);
        $this->assertSame('House 2, Road 5, Mirpur, Dhaka', $upd1['customer_address']);
        $this->assertSame('01712345679', $upd1['customer_phone']);
        $this->assertSame('Deliver tomorrow after 5 PM', $upd1['delivery_note']);
        $this->assertSame(60.0, (float) $upd1['delivery_charge']);
        $this->assertFalse($upd1['delivery_charge_changed']);
        $this->assertSame(3460.0, (float) $upd1['grand_total']);
        $this->assertSame(1, \App\Models\Order::where('business_id', $biz->id)->count());

        // Verify persisted in DB!
        $dbOrd = \App\Models\Order::find($created['order_id']);
        $this->assertSame('House 2, Road 5, Mirpur, Dhaka', $dbOrd->customer_address);
        $this->assertSame('01712345679', $dbOrd->customer_phone);
        $this->assertSame('Deliver tomorrow after 5 PM', $dbOrd->delivery_note);

        // 2. Change address to outside Dhaka (Barishal) -> delivery charge updates 60 -> 120, grand_total 3460 -> 3520!
        $upd2 = $updTool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'invoice_no' => $invoice,
            'customer_address' => 'Sadar Road, Barishal',
        ]);
        $this->assertSame('order_updated', $upd2['status']);
        $this->assertTrue($upd2['delivery_charge_changed']);
        $this->assertSame(120.0, (float) $upd2['delivery_charge']);
        $this->assertSame(3520.0, (float) $upd2['grand_total']);

        // 3. Shipped order -> refuses update!
        \App\Models\Order::whereKey($created['order_id'])->update(['status' => 'Shipped', 'consignment_id' => 'CN-777']);
        $upd3 = $updTool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'invoice_no' => $invoice,
            'customer_address' => 'Uttara, Dhaka',
        ]);
        $this->assertSame('already_shipped', $upd3['status']);

        // 4. ReplyValidator blocks fake_order_update when UpdateOrderDetailsTool did NOT return order_updated
        $validator = app(ReplyValidator::class);
        $fake = $validator->validate(
            $biz->id,
            'Ji vaiya, apnar OB325 order er thikana, phone number o delivery time update kore dewa hoyeche.',
            ['language' => 'banglish', 'intents' => ['modify_order'], 'entities' => []],
            [],
            ['House 2, Road 5, Mirpur, Dhaka'],
        );
        $this->assertFalse($fake['passed']);
        $this->assertContains('fake_order_update', $fake['violations']);

        // Passes when UpdateOrderDetailsTool DID return order_updated
        $real = $validator->validate(
            $biz->id,
            'Ji vaiya, apnar '.$invoice.' order er thikana, phone number o delivery time update kore dewa hoyeche. Total 3460 taka thakbe.',
            ['language' => 'banglish', 'intents' => ['modify_order'], 'entities' => []],
            [['tool' => 'UpdateOrderDetailsTool', 'result' => ['status' => 'order_updated', 'order_id' => $created['order_id'], 'delivery_charge' => 60.0, 'grand_total' => 3460.0]]],
            ['House 2, Road 5, Mirpur, Dhaka'],
        );
        $this->assertTrue($real['passed'], 'Real order_updated should pass: '.implode(', ', $real['violations']));
    }

    public function test_overlapping_confirmation_after_last_stock_reserved_returns_already_confirmed_not_out_of_stock_and_lookup_returns_full_readback(): void
    {
        $biz = Business::create(['name' => 'LastStock Shop', 'public_id' => 'lst-'.uniqid()]);
        app(\App\Services\TokenService::class)->manualCredit($biz->id, 10, 'Last stock test', null);
        // Exactly 2 Leather Wallets in stock!
        $wallet = Product::create(['business_id' => $biz->id, 'name' => 'Leather Wallet', 'sku' => 'LW-LAST', 'price' => 650, 'stock_qty' => 2, 'reserved_qty' => 0, 'manage_stock' => true]);

        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_last_1',
            'customer_name' => 'Test Customer', 'customer_phone' => '01712345678',
            'customer_address' => 'House 1, Road 1, Dhanmondi, Dhaka',
            'product_id' => $wallet->id, 'neg_offer' => 618, 'neg_step' => 1,
        ]);

        $tool = app(\App\Services\Ai\Tools\CreateOrderDraftTool::class);

        // 1. Order 2x Leather Wallet -> consumes ALL 2 units in stock (available is now 0!), total = 618*2 + 60 = 1296
        $ord = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'quantity' => 2,
            'customer_name' => 'Test Customer',
            'phone' => '01712345678',
            'address' => 'House 1, Road 1, Dhanmondi, Dhaka',
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $ord['status']);
        $this->assertSame(1296.0, (float) $ord['grand_total']);
        $this->assertSame(0, $wallet->fresh()->available());

        // 2. Seconds later, overlapping message "final: Leather Wallet 2 ta, order confirm koren" arrives!
        //    MUST NOT say `out_of_stock`! Must return the already-confirmed order (`already_confirmed_recently: true`)!
        $overlap = $tool->execute($biz->id, [
            'conversation_id' => $conv->id,
            'product_id' => $wallet->id,
            'quantity' => 2,
            'confirmed' => true,
        ]);
        $this->assertSame('order_created', $overlap['status']);
        $this->assertTrue((bool) ($overlap['idempotent_replay'] ?? false));
        $this->assertTrue((bool) ($overlap['already_confirmed_recently'] ?? false));
        $this->assertSame($ord['invoice_no'], $overlap['invoice_no']);
        $this->assertSame(1, \App\Models\Order::where('business_id', $biz->id)->count());

        // 3. LookupOrderStatusTool returns ALL readback fields (including effective_unit_price 618, net_items_total 1236, phone, address, status)
        $lookup = app(\App\Services\Ai\Tools\LookupOrderStatusTool::class)->execute($biz->id, [
            'conversation_id' => $conv->id,
            'invoice_nos' => [$ord['invoice_no']],
        ]);
        $this->assertTrue($lookup['allowed']);
        $this->assertSame(1, $lookup['count']);
        $o = $lookup['orders'][0];
        $this->assertSame('01712345678', $o['customer_phone']);
        $this->assertSame('House 1, Road 1, Dhanmondi, Dhaka', $o['customer_address']);
        $this->assertSame('Processing', $o['status']);
        $this->assertSame(1236.0, (float) $o['net_items_total']);
        $this->assertSame(618.0, (float) $o['items'][0]['effective_unit_price']);
        $this->assertSame(60.0, (float) $o['delivery_charge']);
        $this->assertSame(1296.0, (float) $o['grand_total']);

        // 4. Validator passes full readback quoting 618, 1236, 60, 1296, address, phone, status!
        $val = app(ReplyValidator::class)->validate(
            $biz->id,
            "Ji vaiya, apnar {$ord['invoice_no']} order e 2 ta Leather Wallet (618 taka kore, 1236 taka) + delivery 60 taka = mot 1296 taka. Thikana: House 1, Road 1, Dhanmondi, Dhaka, phone: 01712345678, status: Processing.",
            ['language' => 'banglish', 'intents' => ['order_status'], 'entities' => []],
            [['tool' => 'LookupOrderStatusTool', 'result' => $lookup]],
            ['item, quantity, unit price, delivery charge, total, thikana, phone, status sob miliye bolen'],
        );
        $this->assertTrue($val['passed'], 'Full order readback should pass validator: '.implode(', ', $val['violations']));
    }

    public function test_validator_blocks_missing_item_breakdown_and_unprompted_bot_offer_and_understanding_strips_false_bot_question(): void
    {
        $biz = Business::create(['name' => 'Brk Shop', 'public_id' => 'brk-'.uniqid()]);
        $validator = app(ReplyValidator::class);

        // 1. UnderstandingService MUST strip false-positive bot_question when customer did NOT ask "are you a bot?"
        $uSvc = app(\App\Services\Ai\Pipeline\UnderstandingService::class);
        $norm = $uSvc->validateAndNormalize([
            'language' => 'banglish',
            'normalized_text' => 'Verify if previous bugs are fixed',
            'intents' => ['bot_question', 'other'],
            'product_refs' => [],
            'entities' => [],
            'sentiment' => 'calm',
            'is_follow_up_to_previous' => false,
            'needs_clarification' => false,
            'wants_human' => false,
            'risk_flags' => ['bot_question'],
            'confidence' => 0.9,
        ], ['raw_customer_text' => 'ager bug gula fix hoise kina verify korbo']);
        $this->assertTrue($norm['valid']);
        $this->assertNotContains('bot_question', $norm['data']['intents']);
        $this->assertNotContains('bot_question', $norm['data']['risk_flags']);

        // 2. Validator MUST block unprompted "automated assistant / human representative" on normal turns
        $unprompted = $validator->validate(
            $biz->id,
            'Ji vaiya, ami ei shop er automated assistant. Apni ki kono human representative er sathe kotha bolte chan?',
            ['language' => 'banglish', 'intents' => ['other'], 'risk_flags' => [], 'wants_human' => false, 'entities' => []],
            [],
            ['ager bug gula fix hoise kina verify korbo'],
        );
        $this->assertFalse($unprompted['passed']);
        $this->assertContains('unprompted_bot_or_human_offer', $unprompted['violations']);

        // 3. Validator MUST block missing item breakdown when customer asked "OB325 item onujayi dam alada alada bolen"
        $lookupTrace = [[
            'tool' => 'LookupOrderStatusTool',
            'result' => [
                'allowed' => true,
                'count' => 1,
                'orders' => [[
                    'invoice_no' => 'OB325',
                    'status' => 'Processing',
                    'subtotal' => 5900.0,
                    'discount' => 0.0,
                    'net_items_total' => 5900.0,
                    'delivery_charge' => 60.0,
                    'grand_total' => 5960.0,
                    'items' => [
                        ['name' => 'Cotton Panjabi - Blue', 'qty' => 1, 'unit_price' => 1250.0, 'effective_unit_price' => 1250.0, 'line_subtotal' => 1250.0],
                        ['name' => 'Silk Saree - Red', 'qty' => 1, 'unit_price' => 3400.0, 'effective_unit_price' => 3400.0, 'line_subtotal' => 3400.0],
                        ['name' => 'Cotton Panjabi - White', 'variant' => 'M', 'qty' => 1, 'unit_price' => 1250.0, 'effective_unit_price' => 1250.0, 'line_subtotal' => 1250.0],
                    ],
                ]],
            ],
        ]];

        $badSummary = $validator->validate(
            $biz->id,
            'Ji vaiya, OB325 er grand total 5960 taka, processing status e ache.',
            ['language' => 'banglish', 'intents' => ['order_status'], 'entities' => []],
            $lookupTrace,
            ['OB325 item onujayi dam alada alada bolen'],
        );
        $this->assertFalse($badSummary['passed']);
        $this->assertContains('missing_order_item_breakdown', $badSummary['violations']);

        $goodBreakdown = $validator->validate(
            $biz->id,
            'OB325: Cotton Panjabi - Blue 1 ta 1250 taka, Silk Saree - Red 1 ta 3400 taka, Cotton Panjabi - White (M) 1 ta 1250 taka, delivery 60 taka, mot 5960 taka (Processing).',
            ['language' => 'banglish', 'intents' => ['order_status'], 'entities' => []],
            $lookupTrace,
            ['OB325 item onujayi dam alada alada bolen'],
        );
        $this->assertTrue($goodBreakdown['passed'], 'Itemized breakdown should pass: '.implode(', ', $goodBreakdown['violations']));
    }

    public function test_policy_does_not_handoff_factual_order_discrepancy_question_but_still_hands_off_real_defect_complaint(): void
    {
        $biz = Business::create(['name' => 'Verify Shop', 'public_id' => 'vfy-'.uniqid()]);
        $conv = \App\Models\Conversation::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'external_id' => 'psid_vfy_1', 'customer_name' => 'Test',
        ]);
        $setting = \App\Models\SellerSetting::create([
            'business_id' => $biz->id, 'ai_pipeline_mode' => 'ai_first', 'ai_mode' => 'full_auto',
        ]);
        $policy = app(\App\Services\Ai\Pipeline\PolicyEngine::class);

        // 1. Customer calmly/confusedly questions DB items on OB325 -> MUST generate direct DB answer, NOT handoff!
        $verifyRes = $policy->evaluatePostUnderstanding($conv, $setting, [
            'intents' => ['order_status', 'modify_order', 'complaint'],
            'risk_flags' => ['complaint'],
            'sentiment' => 'confused',
            'entities' => ['order_id' => 'OB325'],
        ], 'kintu OB325 e Cotton Panjabi - Blue chilo na, T-Shirt Pack (3 pcs) chilo. Database e ki Blue save hoyeche naki T-Shirt Pack?');
        $this->assertSame('generate', $verifyRes['action']);

        // 2. Real product defect/anger complaint -> STILL hands off!
        $realComplaint = $policy->evaluatePostUnderstanding($conv, $setting, [
            'intents' => ['complaint'],
            'risk_flags' => ['complaint'],
            'sentiment' => 'angry',
            'entities' => [],
        ], 'product ta chera chilo, baje product pathiyechen!');
        $this->assertSame('hard_handoff', $realComplaint['action']);
        $this->assertSame('complaint', $realComplaint['reason']);
    }
}
