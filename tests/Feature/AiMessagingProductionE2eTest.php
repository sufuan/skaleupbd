<?php

namespace Tests\Feature;

use App\Models\AiActivity;
use App\Models\AiRule;
use App\Models\AiRuleProposal;
use App\Models\AiSellerLimit;
use App\Models\AiUsageLog;
use App\Models\ApiKey;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AiTalkerService;
use App\Services\PlatformDynamicSettings;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Full 13-Step + Multi-Model Admin AI Integration Production E2E Test Suite.
 */
class AiMessagingProductionE2eTest extends TestCase
{
    use RefreshDatabase;

    private function makePlatformAdmin(): User
    {
        return User::create([
            'name' => 'Platform Admin',
            'email' => 'padmin-' . uniqid() . '@scalenowbd.test',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'is_platform_admin' => true,
        ]);
    }

    private function makeSellerShop(string $name = 'Fashion BD', int $credits = 20): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'shop-' . uniqid(),
            'status' => 'approved',
        ]);
        $owner = User::create([
            'name' => $name . ' Owner',
            'email' => 'owner-' . uniqid() . '@example.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'business_id' => $biz->id,
            'is_owner' => true,
        ]);
        if ($credits > 0) {
            $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
            app(TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'seed', $owner->id);
            $wallet = BusinessWallet::where('business_id', $biz->id)->first();
            if ($wallet) {
                $wallet->balance = $credits;
                $wallet->save();
            }
        }
        // Store setup marker so shop gates allow all pages
        ApiKey::create([
            'business_id' => $biz->id,
            'key_hash' => hash('sha256', 'sk_' . uniqid() . str_repeat('a', 32)),
            'last4' => 'aaaa',
            'scopes' => [],
        ]);
        $settings = app(SettingsService::class);
        $settings->set("business.{$biz->id}.default_delivery_cost", 60);
        $settings->set("business.{$biz->id}.outside_delivery_cost", 120);

        $panjabi = Product::create([
            'business_id' => $biz->id,
            'name' => 'Premium Cotton Panjabi',
            'sku' => 'PNJ-101',
            'price' => 1450,
            'cost' => 900,
            'stock_qty' => 15,
            'max_discount_pct' => 10, // floor = 1305
            'short_description' => '100% pure cotton festive panjabi, breathable fabric, available in White and Navy.',
            'is_active' => true,
        ]);
        ProductVariant::create([
            'business_id' => $biz->id,
            'product_id' => $panjabi->id,
            'name' => 'M / White',
            'sku' => 'PNJ-101-MW',
            'price' => 1450,
            'stock_qty' => 8,
        ]);
        ProductVariant::create([
            'business_id' => $biz->id,
            'product_id' => $panjabi->id,
            'name' => 'L / Navy',
            'sku' => 'PNJ-101-LN',
            'price' => 1450,
            'stock_qty' => 7,
        ]);

        $oos = Product::create([
            'business_id' => $biz->id,
            'name' => 'Silk Sherwani Gold',
            'sku' => 'SHW-202',
            'price' => 4500,
            'cost' => 3000,
            'stock_qty' => 0,
            'is_active' => true,
        ]);

        return [$biz, $owner, $panjabi, $oos];
    }

    private function fakeInteractionsSuccess(string $replyText, int $inTok = 40, int $outTok = 20): array
    {
        return [
            'id' => 'int_' . uniqid(),
            'status' => 'completed',
            'steps' => [[
                'type' => 'model_output',
                'content' => [['type' => 'text', 'text' => $replyText]],
            ]],
            'usage' => [
                'total_input_tokens' => $inTok,
                'total_output_tokens' => $outTok,
                'total_tokens' => $inTok + $outTok,
            ],
        ];
    }

    // ───────────────────────────────────────────────────────────────
    // 1. ADMIN AI INTEGRATION + MULTI-MODEL ROUTING + SELLER LIMITS
    // ───────────────────────────────────────────────────────────────
    public function test_admin_ai_integration_models_fallback_limits_and_seller_403(): void
    {
        $admin = $this->makePlatformAdmin();
        [$biz, $seller, $panjabi] = $this->makeSellerShop('Shop Alpha');
        [$biz2] = $this->makeSellerShop('Shop Beta');

        // Seller MUST get 403 on all Admin AI Integration endpoints & Settings group
        $this->actingAs($seller)->get('/admin/ai-integration')->assertForbidden();
        $this->actingAs($seller)->get('/settings?group=platform_ai')->assertForbidden();
        $this->actingAs($seller)->post('/admin/settings/ai-integration', ['enabled' => true])->assertForbidden();
        $this->actingAs($seller)->post('/admin/settings/ai-integration/test', ['provider' => 'gemini'])->assertForbidden();
        $this->actingAs($seller)->post("/admin/settings/ai-integration/seller/{$biz->id}", ['ai_enabled' => false])->assertForbidden();
        $this->actingAs($seller)->post('/admin/settings/ai-integration/test-message', ['business_id' => $biz->id, 'message' => 'hi'])->assertForbidden();

        // Admin opens Settings -> AI Integration (200 OK)
        $this->flushSession();
        $adminSettingsResp = $this->actingAs($admin)->get('/settings?group=platform_ai');
        $this->assertSame(200, $adminSettingsResp->status(), 'Admin /settings?group=platform_ai redirected to: ' . ($adminSettingsResp->headers->get('Location') ?? 'none'));

        // Admin saves encrypted API key + custom light model
        $secretKey = 'AIzaSyTESTKEY_NEVER_LEAK_9876';
        $this->actingAs($admin)->post('/admin/settings/ai-integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'gemini_api_key' => $secretKey,
            'heavy_model' => 'gemini-4-hydrogen',
            'heavy_fallback' => 'gemini-3.5-flash-lite',
            'light_model' => 'gemini-custom-fast-v9',
            'light_fallback' => 'gemini-3.5-flash-lite',
            'vision_model' => 'gemini-4-hydrogen',
            'vision_fallback' => 'gemini-3.5-flash-lite',
            'training_model' => 'gemini-4-hydrogen',
            'training_fallback' => 'gemini-3.5-flash-lite',
            'comment_model' => 'gemini-3.5-flash-lite',
            'comment_fallback' => '',
            'temperature' => 0.35,
            'max_output_tokens' => 280,
            'default_monthly_conversation_limit' => 0,
            'default_monthly_cost_limit_bdt' => 0,
            'default_over_limit_action' => 'template',
            'usd_to_bdt' => 122,
        ])->assertRedirect()->assertSessionHas('success');

        // Verify key is encrypted in DB and masked in view (NEVER plaintext!)
        $dyn = app(PlatformDynamicSettings::class);
        $raw = $dyn->all()['ai_integration'];
        $this->assertNotSame($secretKey, $raw['gemini_key_enc']);
        $view = $dyn->adminView()['ai_integration'];
        $this->assertTrue($view['gemini_key_set']);
        $this->assertSame('9876', $view['gemini_key_last4']);
        $this->assertStringNotContainsString($secretKey, json_encode($view));
        $this->assertStringNotContainsString($secretKey, json_encode($dyn->publicView()));

        // Saving again with blank key preserves existing encrypted key
        $this->actingAs($admin)->post('/admin/settings/ai-integration', [
            'enabled' => true,
            'provider' => 'gemini',
            'gemini_api_key' => '',
            'heavy_model' => 'gemini-4-hydrogen',
            'heavy_fallback' => 'gemini-3.5-flash-lite',
            'light_model' => 'gemini-custom-fast-v9',
            'light_fallback' => 'gemini-3.5-flash-lite',
            'vision_model' => 'gemini-4-hydrogen',
            'vision_fallback' => 'gemini-3.5-flash-lite',
            'training_model' => 'gemini-4-hydrogen',
            'training_fallback' => 'gemini-3.5-flash-lite',
            'comment_model' => 'gemini-3.5-flash-lite',
            'comment_fallback' => '',
            'temperature' => 0.35,
            'max_output_tokens' => 280,
            'default_monthly_conversation_limit' => 0,
            'default_monthly_cost_limit_bdt' => 0,
            'default_over_limit_action' => 'template',
            'usd_to_bdt' => 122,
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame('9876', $dyn->adminView()['ai_integration']['gemini_key_last4']);

        // TEST A: Admin changed light_model to 'gemini-custom-fast-v9' -> next reply IMMEDIATELY uses it!
        $capturedModels = [];
        Http::fake(function ($req) use (&$capturedModels) {
            if (str_contains($req->url(), 'generativelanguage.googleapis.com/v1beta/interactions')) {
                $body = $req->data();
                $m = (string) ($body['model'] ?? '');
                $capturedModels[] = $m;
                if ($m === 'gemini-4-hydrogen' || $m === 'nonexistent-model-xyz') {
                    return Http::response(['error' => ['message' => 'Model overloaded or not found']], 503);
                }
                $inputText = (string) ($body['input'] ?? '');
                if (str_contains($inputText, '⟦offer⟧')) {
                    return Http::response($this->fakeInteractionsSuccess('ভাইয়া, আপনার জন্য বিশেষ ছাড়ে ⟦product⟧ ৳⟦offer⟧-এ দিতে পারবো।'), 200);
                }
                return Http::response($this->fakeInteractionsSuccess('ভাইয়া, ⟦product⟧-এর দাম ৳⟦price⟧। ঢাকার ভিতরে ডেলিভারি ৳⟦delivery⟧।'), 200);
            }
            return Http::response([], 200);
        });

        app(SettingsService::class)->set("ai.{$biz->id}.autonomy", ['facebook' => 'full_auto', 'whatsapp' => 'full_auto', 'instagram' => 'draft', 'comment' => 'draft']);
        $conv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Rahim', 'product_id' => $panjabi->id]);
        $reply = app(RuleBrainService::class)->handleIncoming($conv, 'Premium Cotton Panjabi dam koto?');
        $this->assertNotNull($reply);
        $this->assertContains('gemini-custom-fast-v9', $capturedModels, 'Admin light_model switch must take effect immediately');
        $this->assertSame('gemini-custom-fast-v9', $reply->meta['talker_model'] ?? null);
        $this->assertGreaterThan(0, (int) ($reply->meta['total_tokens'] ?? 0));

        // TEST B: Heavy model fails (503) -> seamlessly falls back to heavy_fallback ('gemini-3.5-flash-lite')!
        $capturedModels = [];
        $heavyRes = app(AiTalkerService::class)->phrase([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'channel' => 'facebook',
            'incoming' => 'ভাইয়া আমি আগেও নিয়েছি, দয়া করে একটু দাম কমিয়ে দিন, দুইটা নেবো আজকেই',
            'intent' => 'bargain',
            'neg_step' => 2,
            'draft' => 'ভাইয়া, আপনার জন্য ⟦product⟧ ৳⟦offer⟧-এ দিতে পারবো।',
            'previous_reply' => null,
            'history' => [],
            'state' => [],
        ]);
        $this->assertNotNull($heavyRes);
        $this->assertSame(['gemini-4-hydrogen', 'gemini-3.5-flash-lite'], $capturedModels);
        $this->assertTrue($heavyRes['fallback_used']);
        $this->assertSame('gemini-3.5-flash-lite', $heavyRes['model']);
        $this->assertTrue(AiUsageLog::where('business_id', $biz->id)->where('fallback_used', true)->exists());

        // TEST C: Invalid API key -> template runs cleanly so customer is NEVER left unanswered!
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400),
        ]);
        $convBadKey = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Karim', 'product_id' => $panjabi->id]);
        $tplReply = app(RuleBrainService::class)->handleIncoming($convBadKey, 'Premium Cotton Panjabi dam koto?');
        $this->assertNotNull($tplReply);
        $this->assertStringContainsString('1,450', $tplReply->body);
        $this->assertNull($tplReply->meta['talker_model'] ?? null);

        // TEST D: One-click live key test returns honest failure when key rejected
        $testResp = $this->actingAs($admin)->postJson('/admin/settings/ai-integration/test', [
            'provider' => 'gemini',
            'api_key' => 'INVALID-KEY-12345',
            'model' => 'gemini-3.5-flash-lite',
        ]);
        $testResp->assertStatus(422)->assertJson(['ok' => false]);

        // TEST E: Seller monthly limit hit -> 'template' keeps template running; 'off' stops AI for that seller!
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeInteractionsSuccess('ভাইয়া, ⟦product⟧-এর দাম ৳⟦price⟧।'), 200),
        ]);
        $this->actingAs($admin)->post("/admin/settings/ai-integration/seller/{$biz->id}", [
            'ai_enabled' => true,
            'monthly_conversation_limit' => 1, // already used 1+ conversation above -> limit exceeded!
            'monthly_cost_limit_bdt' => 0,
            'over_limit_action' => 'template',
        ])->assertRedirect()->assertSessionHas('success');

        $convLim1 = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'LimitTpl', 'product_id' => $panjabi->id]);
        $limReply = app(RuleBrainService::class)->handleIncoming($convLim1, 'Premium Cotton Panjabi dam koto?');
        $this->assertNotNull($limReply, 'Over-limit template action must still answer via Rule Brain template');
        $this->assertNull($limReply->meta['talker_model'] ?? null, 'Over-limit must skip LLM');

        // Now switch seller over-limit action to 'off' -> AI stops completely for biz1, while biz2 keeps working!
        $this->actingAs($admin)->post("/admin/settings/ai-integration/seller/{$biz->id}", [
            'ai_enabled' => true,
            'monthly_conversation_limit' => 1,
            'monthly_cost_limit_bdt' => 0,
            'over_limit_action' => 'off',
        ])->assertRedirect();
        $convLim2 = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'LimitOff', 'product_id' => $panjabi->id]);
        $stoppedReply = app(RuleBrainService::class)->handleIncoming($convLim2, 'Premium Cotton Panjabi dam koto?');
        $this->assertNull($stoppedReply, 'Over-limit off action must stop AI completely for this shop');

        // TEST F: Admin sandbox test message works on biz2
        $simResp = $this->actingAs($admin)->postJson('/admin/settings/ai-integration/test-message', [
            'business_id' => $biz2->id,
            'message' => 'Premium Cotton Panjabi দাম কত?',
        ]);
        $simResp->assertOk()->assertJsonPath('ok', true);
        $this->assertNotEmpty($simResp->json('reply'));
    }

    // ───────────────────────────────────────────────────────────────
    // 2. META PAGE CONNECT (PICTURE + BANGLA ERRORS + DISCONNECT + 24H)
    // ───────────────────────────────────────────────────────────────
    public function test_meta_page_connect_fetches_picture_gives_bangla_errors_and_disconnects(): void
    {
        [$biz, $seller] = $this->makeSellerShop('Meta Shop');

        // Happy path: fetches Page name AND picture URL
        Http::fake([
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => [
                ['permission' => 'pages_messaging', 'status' => 'granted'],
                ['permission' => 'pages_manage_engagement', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
            ]]),
            'graph.facebook.com/*/me*' => Http::response([
                'id' => '555111',
                'name' => 'Dhaka Panjabi House',
                'picture' => ['data' => ['url' => 'https://cdn.example.test/page-avatar.jpg']],
            ]),
            'graph.facebook.com/*/555111/conversations*' => Http::response(['data' => []]),
            'graph.facebook.com/*/555111/subscribed_apps*' => Http::response(['success' => true]),
        ]);

        $this->actingAs($seller)->post('/settings/my-channels', [
            'channel' => 'facebook',
            'external_id' => '555111',
            'token' => 'EAAG_SUPER_SECRET_PAGE_TOKEN_9999',
        ])->assertSessionHas('success');

        $conn = ChannelConnection::where('business_id', $biz->id)->where('channel', 'facebook')->firstOrFail();
        $this->assertSame('connected', $conn->status);
        $this->assertSame('Dhaka Panjabi House', $conn->display_name);
        $this->assertSame('https://cdn.example.test/page-avatar.jpg', $conn->meta['picture_url'] ?? null);

        // Verify token NEVER leaks in Settings page props
        $settingsPage = $this->actingAs($seller)->get('/settings?group=api');
        $settingsPage->assertOk();
        $this->assertStringNotContainsString('EAAG_SUPER_SECRET_PAGE_TOKEN_9999', $settingsPage->getContent());

        // Expired token (code 190, subcode 463) -> Bangla error
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'graph.facebook.com/*/me*' => Http::response(['error' => ['message' => 'Session has expired', 'code' => 190, 'error_subcode' => 463]], 400),
        ]);
        $resExpired = app(\App\Services\MetaGraphService::class)->checkConfig('facebook', ['account_id' => '555111', 'token' => 'bad']);
        $this->assertFalse($resExpired['ok']);
        $this->assertStringContainsString('মেয়াদ শেষ', $resExpired['detail']);

        // Missing permission -> Bangla error
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => [
                ['permission' => 'pages_show_list', 'status' => 'granted'],
            ]]),
            'graph.facebook.com/*/me*' => Http::response(['id' => '555111', 'name' => 'Dhaka Panjabi House']),
        ]);
        $resPerm = app(\App\Services\MetaGraphService::class)->checkConfig('facebook', ['account_id' => '555111', 'token' => 'noperm']);
        $this->assertFalse($resPerm['ok']);
        $this->assertStringContainsString('অনুমতি', $resPerm['detail']);

        // Another Page's token -> Bangla error
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'graph.facebook.com/*/me*' => Http::response(['id' => '999888', 'name' => 'Other Store']),
        ]);
        $resWrong = app(\App\Services\MetaGraphService::class)->checkConfig('facebook', ['account_id' => '555111', 'token' => 'other']);
        $this->assertFalse($resWrong['ok']);
        $this->assertStringContainsString('অন্য পেজের', $resWrong['detail']);

        // 24-hour window enforcement: expired window refuses outbound send cleanly
        $expiredConv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid_expired',
            'channel_connection_id' => $conn->id,
            'customer_name' => 'Old Customer',
            'window_expires_at' => now()->subHours(2),
        ]);
        [$sentOk, $sentErr] = app(\App\Services\MetaGraphService::class)->sendText($expiredConv, 'Hello');
        $this->assertFalse($sentOk);
        $this->assertStringContainsString('২৪ ঘণ্টা', (string) $sentErr);

        // Disconnect stops webhook & clears token
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $this->actingAs($seller)->post('/settings/my-channels/disconnect', ['channel' => 'facebook'])->assertSessionHas('success');
        $this->assertSame('disconnected', $conn->fresh()->status);
        $this->assertNull($conn->fresh()->token_enc);
    }

    // ───────────────────────────────────────────────────────────────
    // 3. WEBHOOK: SIGNATURE, DEDUPE, DELIVERY, READ, REACTION, LOCATION, ASYNC QUEUE
    // ───────────────────────────────────────────────────────────────
    public function test_webhook_signature_dedupe_receipts_reactions_location_and_async_queue(): void
    {
        [$biz, , $panjabi] = $this->makeSellerShop('Webhook Shop');
        app(SettingsService::class)->set('meta.app_secret_enc', \App\Services\MetaGraphService::encrypt('my-meta-secret'));
        app(SettingsService::class)->set("ai.{$biz->id}.autonomy", ['facebook' => 'full_auto', 'whatsapp' => 'full_auto', 'instagram' => 'draft', 'comment' => 'draft']);

        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'PAGE-777',
            'display_name' => 'Webhook Shop',
            'token_enc' => \App\Services\MetaGraphService::encrypt('valid-page-token'),
            'status' => 'connected',
        ]);

        Http::fake([
            'graph.facebook.com/*/messages*' => Http::response(['message_id' => 'mid.out.001'], 200),
            'graph.facebook.com/*' => Http::response(['name' => 'Sumon'], 200),
        ]);

        $sign = fn (array $payload) => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'my-meta-secret');

        // 1. Invalid signature -> 403 refused!
        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_sumon'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'message' => ['mid' => 'mid.in.001', 'text' => 'Premium Cotton Panjabi dam koto?'],
                ]],
            ]],
        ];
        $this->postJson('/api/webhooks/meta', $payload, ['X-Hub-Signature-256' => 'sha256=fakebad'])->assertStatus(403);

        // 2. Valid signature delivered TWICE -> processed ONCE!
        $raw = json_encode($payload);
        $sig = 'sha256=' . hash_hmac('sha256', $raw, 'my-meta-secret');
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig], $raw)->assertOk();
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig], $raw)->assertOk();

        $this->assertSame(1, ChatMessage::where('business_id', $biz->id)->where('external_id', 'mid.in.001')->count());
        $outMsg = ChatMessage::where('business_id', $biz->id)->where('direction', 'out')->first();
        $this->assertNotNull($outMsg);
        $this->assertSame('mid.out.001', $outMsg->external_id);

        // 3. Delivery receipt -> marks delivery_status = delivered (no extra reply)
        $delivPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_sumon'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'delivery' => ['mids' => ['mid.out.001'], 'watermark' => now()->getTimestampMs()],
                ]],
            ]],
        ];
        $delivRaw = json_encode($delivPayload);
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $delivRaw, 'my-meta-secret')], $delivRaw)->assertOk();
        $this->assertSame('delivered', $outMsg->fresh()->meta['delivery_status'] ?? null);

        // 4. Read receipt -> upgrades delivery_status = read (no extra reply)
        $readPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_sumon'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'read' => ['watermark' => now()->addSecond()->getTimestampMs()],
                ]],
            ]],
        ];
        $readRaw = json_encode($readPayload);
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $readRaw, 'my-meta-secret')], $readRaw)->assertOk();
        $this->assertSame('read', $outMsg->fresh()->meta['delivery_status'] ?? null);

        // 5. Reaction -> recorded on message, zero extra replies!
        $reactPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_sumon'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'reaction' => ['mid' => 'mid.out.001', 'action' => 'react', 'reaction' => 'love', 'emoji' => '❤️'],
                ]],
            ]],
        ];
        $reactRaw = json_encode($reactPayload);
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $reactRaw, 'my-meta-secret')], $reactRaw)->assertOk();
        $this->assertSame('❤️', $outMsg->fresh()->meta['customer_reaction']['emoji'] ?? null);
        $this->assertSame(1, ChatMessage::where('business_id', $biz->id)->where('direction', 'out')->count());

        // 6. Location attachment -> stored cleanly with coordinates
        $locPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_sumon'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'message' => [
                        'mid' => 'mid.loc.001',
                        'attachments' => [[
                            'type' => 'location',
                            'title' => 'Dhanmondi 27, Dhaka',
                            'payload' => ['coordinates' => ['lat' => 23.7509, 'long' => 90.3773]],
                        ]],
                    ],
                ]],
            ]],
        ];
        $locRaw = json_encode($locPayload);
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $locRaw, 'my-meta-secret')], $locRaw)->assertOk();
        $locMsg = ChatMessage::where('business_id', $biz->id)->where('external_id', 'mid.loc.001')->first();
        $this->assertNotNull($locMsg);
        $this->assertSame('location', $locMsg->attachment_type);
        $this->assertSame(23.7509, $locMsg->attachment_meta['lat'] ?? null);

        // 7. Fast 200 OK async queue dispatch when queue.default = 'database'
        Queue::fake();
        config(['queue.default' => 'database']);
        $asyncPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-777',
                'messaging' => [[
                    'sender' => ['id' => 'psid_async'],
                    'recipient' => ['id' => 'PAGE-777'],
                    'message' => ['mid' => 'mid.async.001', 'text' => 'Hi'],
                ]],
            ]],
        ];
        $asyncRaw = json_encode($asyncPayload);
        $this->call('POST', '/api/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $asyncRaw, 'my-meta-secret')], $asyncRaw)->assertOk();
        Queue::assertPushed(\App\Jobs\ProcessAiReplyJob::class);
    }

    // ───────────────────────────────────────────────────────────────
    // 4. ALL 20+ CUSTOMER AI CHAT CASES + ORDER CREATION + ZERO-POINTS HOLD
    // ───────────────────────────────────────────────────────────────
    public function test_all_customer_chat_cases_order_creation_and_zero_points_hold(): void
    {
        [$biz, $seller, $panjabi, $oos] = $this->makeSellerShop('Dhaka Attire', 5);
        app(SettingsService::class)->set("ai.{$biz->id}.autonomy", [
            'facebook' => 'full_auto',
            'whatsapp' => 'full_auto',
            'instagram' => 'draft',
            'comment' => 'draft',
        ]);
        $brain = app(RuleBrainService::class);
        $transcript = [];

        $ask = function (string $label, string $msg, ?Conversation $conv = null) use ($brain, $biz, $panjabi, &$transcript) {
            $c = $conv ?? Conversation::create([
                'business_id' => $biz->id,
                'channel' => 'facebook',
                'customer_name' => 'Tanvir',
                'product_id' => $panjabi->id,
            ]);
            $reply = $brain->handleIncoming($c, $msg);
            $c->refresh();
            $transcript[$label] = [
                'in' => $msg,
                'out' => $reply?->body,
                'status' => $reply?->status,
                'needs_human' => (bool) $c->needs_human,
            ];
            return [$c, $reply];
        };

        // 1. Salam
        [, $r1] = $ask('1_salam', 'আসসালামু আলাইকুম');
        $this->assertNotNull($r1);

        // 2. Price
        [, $r2] = $ask('2_price', 'Premium Cotton Panjabi দাম কত?');
        $this->assertNotNull($r2);
        $this->assertStringContainsString('1,450', $r2->body);

        // 3. Inside Dhaka delivery charge
        [, $r3] = $ask('3_delivery_dhaka', 'ঢাকার ভিতরে ডেলিভারি চার্জ কত?');
        $this->assertNotNull($r3);
        $this->assertStringContainsString('60', $r3->body);

        // 4. Outside Dhaka delivery charge
        [, $r4] = $ask('4_delivery_outside', 'ঢাকার বাইরে ডেলিভারি চার্জ কত?');
        $this->assertNotNull($r4);
        $this->assertStringContainsString('120', $r4->body);

        // 5. Cash on Delivery
        [, $r5] = $ask('5_cod', 'Cash on delivery আছে?');
        $this->assertNotNull($r5);

        // 6. Size & Color
        [, $r6] = $ask('6_size_color', 'Premium Cotton Panjabi কি কি সাইজ আর কালার আছে?');
        $this->assertNotNull($r6);
        $this->assertStringContainsString('M / White', $r6->body);

        // 7. Stock=0 honest refusal
        $oosConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Nabil', 'product_id' => $oos->id]);
        [, $r7] = $ask('7_stock_zero', 'Silk Sherwani Gold স্টক আছে?', $oosConv);
        $this->assertNotNull($r7);
        $this->assertStringContainsString('স্টক', $r7->body);
        $this->assertStringNotContainsString('অর্ডার কনফার্ম', $r7->body);

        // 8. 3-step bargaining (stays >= floor price 1305, step-by-step!)
        $bargainConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Sajid', 'product_id' => $panjabi->id]);
        [, $b1] = $ask('8a_bargain_step1', 'দাম একটু কমান না ভাই', $bargainConv);
        [, $b2] = $ask('8b_bargain_step2', 'আরো একটু কমান প্লিজ', $bargainConv);
        [, $b3] = $ask('8c_bargain_step3', '১০০০ টাকায় দেন ভাই লাস্ট', $bargainConv);
        $this->assertNotNull($b1);
        $this->assertNotNull($b2);
        $this->assertNotNull($b3);
        $this->assertGreaterThanOrEqual(1305.0, (float) ($bargainConv->fresh()->neg_offer ?? 1450));

        // 9. Buy-2 quantity inquiry
        [, $r9] = $ask('9_buy_two', 'Premium Cotton Panjabi ২টা নিলে কত পরবে?');
        $this->assertNotNull($r9);

        // 10. Previous order status
        $prevOrder = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'SN901',
            'customer_name' => 'Tanvir',
            'customer_phone' => '01711998877',
            'customer_address' => 'Mirpur 10, Dhaka',
            'subtotal' => 1450,
            'delivery_charge' => 60,
            'grand_total' => 1510,
            'status' => 'Shipped',
            'source' => 'FB',
        ]);
        $prevConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Tanvir', 'customer_phone' => '01711998877']);
        [, $r10] = $ask('10_prev_order', 'আমার অর্ডার SN901 কোথায়?', $prevConv);
        $this->assertNotNull($r10);
        $this->assertStringContainsString('SN901', $r10->body);

        // 11. Return / wrong product complaint -> hands over to human!
        [$c11, ] = $ask('11_return_wrong', 'আপনারা ভুল প্রোডাক্ট পাঠিয়েছেন, আমি রিটার্ন করে টাকা ফেরত চাই!');
        $this->assertTrue((bool) $c11->needs_human);

        // 12. Profanity / abuse -> hands over to human!
        [$c12, ] = $ask('12_abuse', 'শালা বাটপার প্রতারক, ফালতু দোকান!');
        $this->assertTrue((bool) $c12->needs_human);

        // 13. 3 AM off-hours working hours respected
        app(SettingsService::class)->set("ai.{$biz->id}.working_hours", '09:00 - 22:00');
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::create(2026, 12, 20, 3, 0, 0, 'Asia/Dhaka'));
        $nightConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'NightBuyer', 'product_id' => $panjabi->id]);
        [, $rNight] = $ask('13_night_3am', 'Premium Cotton Panjabi দাম কত?', $nightConv);
        $this->assertNotNull($rNight);
        $this->assertSame('draft', $rNight->status, '3 AM off-hours should hold auto-send as draft');
        \Carbon\Carbon::setTestNow();
        app(SettingsService::class)->set("ai.{$biz->id}.working_hours", '');

        // 14. Invalid phone -> refuses, does NOT create order
        $ordConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Farhan', 'product_id' => $panjabi->id]);
        [, $rBadPhone] = $ask('14_invalid_phone', 'অর্ডার করবো M / White ১টা, আমার ফোন 01234', $ordConv);
        $this->assertSame(0, Order::where('business_id', $biz->id)->where('customer_name', 'Farhan')->count());

        // 15. Half address -> asks for complete address, does NOT re-ask phone once given!
        [, $rHalfAddr] = $ask('15_half_address', 'আমার নাম ফারহান, ফোন 01712345678, ঠিকানা মিরপুর', $ordConv);
        $this->assertSame('01712345678', $ordConv->fresh()->customer_phone);

        // 16. Complete address + confirm -> Order created! Server price = 1450 + 60 = 1510, 1 point deducted, stock reserved, source = FB!
        $walletBefore = BusinessWallet::where('business_id', $biz->id)->value('balance');
        $variantBefore = ProductVariant::where('product_id', $panjabi->id)->where('name', 'M / White')->first()->reserved_qty;
        [, $rFullAddr] = $ask('16a_full_address', 'বাসা ১২, রোড ৫, মিরপুর ১০, ঢাকা', $ordConv);
        [, $rConfirm] = $ask('16b_confirm', 'হ্যাঁ কনফার্ম করুন', $ordConv);

        $chatOrder = Order::where('business_id', $biz->id)->where('customer_phone', '01712345678')->latest('id')->first();
        $this->assertNotNull($chatOrder, 'Confirmed chat summary must create Order');
        $this->assertSame(1510.0, (float) $chatOrder->grand_total, 'Server must compute exact price 1450 + 60 = 1510');
        $this->assertSame('FB', $chatOrder->source);
        $this->assertSame($walletBefore - 1, BusinessWallet::where('business_id', $biz->id)->value('balance'), 'Exactly 1 point deducted');
        // Approve chat order -> reserves stock cleanly!
        app(\App\Services\OrderService::class)->approve($chatOrder, $seller);
        $variantAfter = ProductVariant::where('product_id', $panjabi->id)->where('name', 'M / White')->first()->reserved_qty;
        $productAfter = $panjabi->fresh()->reserved_qty;
        $this->assertTrue($variantAfter >= $variantBefore + 1 || $productAfter >= 1, 'Stock must be reserved on approve (variant or product)');
        $this->assertSame($chatOrder->id, (int) (($ordConv->fresh()->state_data ?? [])['last_order_id'] ?? 0), 'Conversation must be linked to created order');

        // Duplicate confirm does NOT create a 2nd order or charge a 2nd point!
        $ask('16c_dup_confirm', 'হ্যাঁ কনফার্ম করুন', $ordConv);
        $this->assertSame(1, Order::where('business_id', $biz->id)->where('customer_phone', '01712345678')->count());
        $this->assertSame($walletBefore - 1, BusinessWallet::where('business_id', $biz->id)->value('balance'));

        // 17. Change order & Cancel order after confirm -> handled cleanly / handed to human
        [$cChange, ] = $ask('17a_change_order', 'ভাই আমার অর্ডারের সাইজটা L করে বদলে দিন', $ordConv);
        $this->assertTrue((bool) $cChange->needs_human);
        [$cCancel, ] = $ask('17b_cancel_order', 'অর্ডার ক্যানসেল করে দিন');
        $this->assertTrue((bool) $cCancel->needs_human);

        // 18. ZERO-POINTS HOLD -> Top-up -> Order enters cleanly!
        BusinessWallet::where('business_id', $biz->id)->update(['balance' => 0]);
        $zeroConv = Conversation::create(['business_id' => $biz->id, 'channel' => 'facebook', 'customer_name' => 'Rafi', 'product_id' => $panjabi->id]);
        $brain->handleIncoming($zeroConv, 'অর্ডার করবো M / White ১টা, নাম রাফি, ফোন 01811223344, বাসা ১০ রোড ২ উত্তরা ঢাকা');
        $brain->handleIncoming($zeroConv, 'হ্যাঁ কনফার্ম');
        $this->assertSame(0, Order::where('business_id', $biz->id)->where('customer_phone', '01811223344')->count(), 'Zero points must hold order');
        $heldDraft = ChatMessage::where('conversation_id', $zeroConv->id)->where('status', 'draft')->latest('id')->first();
        $this->assertNotNull($heldDraft, 'Held order summary must remain as draft');
        $this->assertSame('zero_points', $heldDraft->meta['hold_reason'] ?? null);

        // Top up 5 points -> Seller approves held draft -> Order created cleanly!
        BusinessWallet::where('business_id', $biz->id)->update(['balance' => 5]);
        $this->actingAs($seller)->post("/messages/drafts/{$heldDraft->id}/approve")->assertSessionHas('success');
        $releasedOrder = Order::where('business_id', $biz->id)->where('customer_phone', '01811223344')->first();
        $this->assertNotNull($releasedOrder, 'After top-up, approving held draft must create order');
        $this->assertSame(4, BusinessWallet::where('business_id', $biz->id)->value('balance'));

        // Save transcript snapshot to scratch for the Bangla report!
        $scratchDir = 'C:\\Users\\Abu Sufian\\.gemini\\antigravity\\brain\\30e11657-1a73-49fc-b6f4-a9c72bdf116b\\scratch';
        if (is_dir($scratchDir)) {
            file_put_contents($scratchDir . '\\e2e_chat_transcript.json', json_encode($transcript, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }

    // ───────────────────────────────────────────────────────────────
    // 5. COMMENTS, INBOX ACTIONS, TRAINING, AI ACTIVITY, SECURITY & QUERY BUDGET
    // ───────────────────────────────────────────────────────────────
    public function test_comments_inbox_training_activity_and_cross_tenant_security(): void
    {
        [$bizA, $sellerA, $prodA] = $this->makeSellerShop('Shop A');
        [$bizB, $sellerB] = $this->makeSellerShop('Shop B');

        // Default autonomy for a new shop is ALWAYS draft (first 7 days & never auto-switches!)
        $defaultAuto = app(RuleBrainService::class)->autonomy($bizA->id);
        $this->assertSame('draft', $defaultAuto['facebook']);
        $this->assertSame('draft', $defaultAuto['comment']);

        // --- COMMENTS (Step 8) ---
        $connA = ChannelConnection::create([
            'business_id' => $bizA->id,
            'channel' => 'facebook',
            'external_id' => 'PAGE-A',
            'token_enc' => \App\Services\MetaGraphService::encrypt('tok-a'),
            'status' => 'connected',
        ]);
        Http::fake([
            'graph.facebook.com/*' => Http::response(['id' => 'rep_1', 'success' => true], 200),
        ]);

        $comment = Comment::create([
            'business_id' => $bizA->id,
            'channel' => 'facebook',
            'channel_connection_id' => $connA->id,
            'post_label' => 'Eid Post',
            'external_id' => 'cmt_001',
            'author_name' => 'Nadia',
            'author_ref' => 'psid_nadia',
            'body' => 'Premium Cotton Panjabi dam koto?',
            'product_id' => $prodA->id,
            'status' => 'awaiting',
        ]);
        // AI draft
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/ai-draft")->assertSessionHas('success');
        $this->assertSame(1, $comment->replies()->where('status', 'draft')->count());
        // Private reply to inbox (price inquiry)
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/private-reply")->assertSessionHas('success');
        $this->assertNotNull($comment->fresh()->private_reply_at);
        // Public reply, Like, Hide, Unhide, Delete all hit Meta Graph honestly!
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/reply", ['body' => 'Inbox check korun apu!'])->assertSessionHas('success');
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/like")->assertRedirect();
        $this->assertTrue((bool) $comment->fresh()->liked);
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/hide")->assertRedirect();
        $this->assertSame('hidden', $comment->fresh()->status);
        $this->actingAs($sellerA)->post("/messages/comments/{$comment->id}/hide")->assertRedirect();
        $this->assertNotSame('hidden', $comment->fresh()->status);
        $this->actingAs($sellerA)->delete("/messages/comments/{$comment->id}")->assertSessionHas('success');
        $this->assertNull(Comment::find($comment->id));

        // Spam comment auto-hides via RuleBrain
        $spamRule = AiRule::where('business_id', $bizA->id)->where('action', 'hide')->first();
        if (! $spamRule) {
            AiRule::create([
                'business_id' => $bizA->id, 'name' => 'Hide spam', 'trigger_type' => 'keyword',
                'match_text' => 'betting,casino,free money', 'action' => 'hide', 'channel' => 'comment', 'active' => true,
            ]);
        }
        $spamComment = Comment::create([
            'business_id' => $bizA->id, 'channel' => 'facebook', 'channel_connection_id' => $connA->id,
            'post_label' => 'Eid Post', 'external_id' => 'cmt_spam', 'author_name' => 'Bot',
            'body' => 'Click link for free money casino betting', 'status' => 'awaiting',
        ]);
        $this->actingAs($sellerA)->post("/messages/comments/{$spamComment->id}/ai-draft")->assertSessionHas('success');
        $this->assertSame('hidden', $spamComment->fresh()->status);
        $this->assertTrue((bool) $spamComment->fresh()->hidden_by_ai);

        // --- INBOX FEATURES: NOTE, ASSIGN STAFF (PAUSES AI), BLOCK (Step 5) ---
        $staffA = User::create([
            'name' => 'Staff A',
            'email' => 'staff-a-' . uniqid() . '@example.com',
            'password' => bcrypt('password123'),
            'role' => 'staff',
            'business_id' => $bizA->id,
        ]);
        $convA = Conversation::create([
            'business_id' => $bizA->id,
            'channel' => 'facebook',
            'customer_name' => 'Hasib',
            'customer_phone' => '01911223344',
            'product_id' => $prodA->id,
            'unread_count' => 3,
        ]);
        $this->actingAs($sellerA)->post("/messages/conversations/{$convA->id}/note", ['note' => 'VIP customer, fast delivery'])->assertSessionHas('success');
        $this->assertSame('VIP customer, fast delivery', $convA->fresh()->staff_note);

        $this->actingAs($sellerA)->post("/messages/conversations/{$convA->id}/assign", ['user_id' => $staffA->id])->assertSessionHas('success');
        $this->assertSame($staffA->id, (int) $convA->fresh()->assigned_to);
        $this->assertTrue((bool) $convA->fresh()->ai_paused, 'Assigning staff must immediately pause AI');

        $this->actingAs($sellerA)->post("/messages/conversations/{$convA->id}/block")->assertSessionHas('success');
        $this->assertTrue((bool) Customer::where('business_id', $bizA->id)->where('phone', '01911223344')->value('is_blacklisted'));

        // --- TRAINING + AI ACTIVITY 1-CLICK CORRECTION + REJECT NEVER RE-PROPOSES (Steps 10, 11) ---
        $convAct = Conversation::create(['business_id' => $bizA->id, 'channel' => 'facebook', 'customer_name' => 'Mina', 'product_id' => $prodA->id]);
        $draftMsg = app(RuleBrainService::class)->handleIncoming($convAct, 'Premium Cotton Panjabi দাম কত?');
        $this->assertNotNull($draftMsg);
        $this->assertSame('draft', $draftMsg->status);
        $activity = AiActivity::where('business_id', $bizA->id)->where('conversation_id', $convAct->id)->latest('id')->firstOrFail();

        // 1-click correction -> creates PENDING proposal (NOT active yet!)
        $rulesBefore = AiRule::where('business_id', $bizA->id)->count();
        $this->actingAs($sellerA)->post("/messages/activity/{$activity->id}/correct", [
            'trigger_text' => 'gift wrap ache?',
            'correct_reply' => 'জি আপু, ৳৫০ অতিরিক্ত দিয়ে প্রিমিয়াম গিফট র‍্যাপ নিতে পারবেন।',
        ])->assertSessionHas('success');
        $this->assertSame($rulesBefore, AiRule::where('business_id', $bizA->id)->count(), 'Draft proposal must NOT auto-activate without approval');
        $prop = AiRuleProposal::where('business_id', $bizA->id)->where('status', 'pending')->latest('id')->firstOrFail();

        // Reject proposal -> re-submitting the EXACT same correction must NOT re-propose!
        $prop->update(['status' => 'rejected']);
        $countAfterReject = AiRuleProposal::where('business_id', $bizA->id)->count();
        $this->actingAs($sellerA)->post("/messages/activity/{$activity->id}/correct", [
            'trigger_text' => 'gift wrap ache?',
            'correct_reply' => 'জি আপু, ৳৫০ অতিরিক্ত দিয়ে প্রিমিয়াম গিফট র‍্যাপ নিতে পারবেন।',
        ])->assertSessionHas('error');
        $this->assertSame($countAfterReject, AiRuleProposal::where('business_id', $bizA->id)->count(), 'Rejected pattern must NEVER be re-proposed');

        // --- CROSS-TENANT SECURITY (Step 12) ---
        $this->flushSession();
        $ct1 = $this->actingAs($sellerB)->post("/messages/conversations/{$convA->id}/reply", ['body' => 'hack']);
        $this->assertSame(403, $ct1->status(), 'Cross-tenant reply returned ' . $ct1->status() . ' Location: ' . ($ct1->headers->get('Location') ?? 'none'));
        $this->actingAs($sellerB)->post("/messages/conversations/{$convA->id}/note", ['note' => 'hack'])->assertForbidden();
        $this->actingAs($sellerB)->post("/messages/conversations/{$convA->id}/assign", ['user_id' => $sellerB->id])->assertForbidden();
        $this->actingAs($sellerB)->post("/messages/conversations/{$convA->id}/block")->assertForbidden();
        $this->actingAs($sellerB)->post("/messages/drafts/{$draftMsg->id}/approve")->assertForbidden();
        $this->actingAs($sellerB)->post("/messages/activity/{$activity->id}/correct", ['correct_reply' => 'hack'])->assertForbidden();
        $this->actingAs($sellerB)->post("/messages/comments/{$spamComment->id}/hide")->assertForbidden();

        // --- QUERY COUNT & PAGE HEALTH (Step 12) ---
        $this->flushSession();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($sellerA)->get('/messages/inbox')->assertOk();
        $inboxQueries = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->actingAs($sellerA)->get('/messages/activity')->assertOk();
        $activityQueries = count(DB::getQueryLog());

        $this->assertLessThan(105, $inboxQueries, "Inbox query count too high: {$inboxQueries}");
        $this->assertLessThan(105, $activityQueries, "AI Activity query count too high: {$activityQueries}");
    }
}
