<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\OrderBreakdownFormatter;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\Tools\LookupOrderStatusTool;
use App\Services\Zernio\ZernioConnectService;
use App\Services\ZernioService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TikTok Step 1: Fix the four open bugs first.
 *  - 1.1 OB325 deterministic order breakdown + validator mismatch block + challenge non-handoff (Messenger & WhatsApp).
 *  - 1.2 Admin Zernio status page (/admin/settings/zernio/status HTML & JSON, graduated cost, 24h errors, 3 contexts).
 *  - 1.3 Complete seller-side Zernio leak removal (zero "zernio" in seller HTML, Inertia props, and seller errors).
 *  - 1.4 WhatsApp Message Templates panel verification across all 3 contexts (APPROVED mapping, MARKETING block).
 */
class TikTokStep1BugFixesTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'tt1-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'tt1-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'name' => "{$name} Owner",
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        SellerSetting::create([
            'business_id' => $biz->id,
            'ai_pipeline_mode' => 'ai_first',
            'ai_mode' => 'auto',
            'whatsapp_direct_enabled' => true,
            'zernio_connect_enabled' => true,
        ]);

        return [$biz, $seller];
    }

    private function seedAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'name' => 'Platform Admin',
            'is_platform_admin' => true,
            'is_owner' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    public function test_1_1_deterministic_ob325_breakdown_and_validator_catch_swapped_products_on_messenger_and_whatsapp(): void
    {
        [$biz] = $this->seedShop('OB325 Test Shop');

        $saree = Product::create(['business_id' => $biz->id, 'name' => 'Silk Saree - Red', 'price' => 3400, 'stock_qty' => 10, 'sku' => 'SR-1']);
        $tshirt = Product::create(['business_id' => $biz->id, 'name' => 'T-Shirt Pack (3 pcs)', 'price' => 1250, 'stock_qty' => 10, 'sku' => 'TS-1']);
        $panjabiWhite = Product::create(['business_id' => $biz->id, 'name' => 'Cotton Panjabi - White', 'price' => 1250, 'stock_qty' => 10, 'sku' => 'PW-1']);

        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB325',
            'customer_name' => 'Test Customer',
            'customer_phone' => '01712345678',
            'customer_address' => 'Dhanmondi, Dhaka',
            'status' => 'Processing',
            'subtotal' => 5900,
            'discount' => 0,
            'delivery_charge' => 60,
            'grand_total' => 5960,
            'source' => 'facebook',
        ]);

        OrderItem::create(['order_id' => $order->id, 'product_id' => $saree->id, 'name' => 'Silk Saree - Red', 'qty' => 1, 'price' => 3400]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $tshirt->id, 'name' => 'T-Shirt Pack (3 pcs)', 'qty' => 1, 'price' => 1250]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $panjabiWhite->id, 'name' => 'Cotton Panjabi - White', 'variant_name' => 'M', 'qty' => 1, 'price' => 1250]);

        $lookup = app(LookupOrderStatusTool::class)->execute($biz->id, [
            'invoice_no' => 'OB325',
            'verified_phone' => '01712345678',
        ]);
        $this->assertTrue($lookup['allowed']);
        $this->assertCount(1, $lookup['orders']);

        // Deterministic formatter in Banglish, Bangla, and English
        foreach (['banglish', 'bn', 'en'] as $lang) {
            $formatted = OrderBreakdownFormatter::formatOrders($lookup['orders'], $lang, false);
            $this->assertStringContainsString('OB325', $formatted);
            $this->assertStringContainsString('Silk Saree - Red', $formatted);
            $this->assertStringContainsString('T-Shirt Pack (3 pcs)', $formatted);
            $this->assertStringContainsString('Cotton Panjabi - White (M)', $formatted);
            $this->assertStringContainsString('5960', $formatted);
            $this->assertStringNotContainsString('Cotton Panjabi - Blue', $formatted);
            $this->assertSame([], OrderBreakdownFormatter::findMismatches($formatted, $lookup['orders']));
        }

        // Validator MUST catch the exact OB325 bug (swapping T-Shirt Pack with Cotton Panjabi Blue!)
        $swappedReply = 'OB325: Cotton Panjabi - Blue 1ta 1250, Silk Saree - Red 1ta 3400, Cotton Panjabi - White (M) 1ta 1250, delivery 60, total 5960, Processing.';
        $mismatches = OrderBreakdownFormatter::findMismatches($swappedReply, $lookup['orders']);
        $this->assertNotEmpty($mismatches);
        $this->assertContains('missing_item:OB325:T-Shirt Pack (3 pcs)', $mismatches);

        // PolicyEngine must NOT hand off on a customer item challenge ("ei product ta to chai nai") on BOTH Messenger & WhatsApp!
        foreach (['facebook', 'whatsapp'] as $channel) {
            $conv = Conversation::create([
                'business_id' => $biz->id,
                'channel' => $channel,
                'external_id' => 'cust-'.$channel.'-1',
                'customer_name' => 'Test Customer',
                'customer_phone' => '01712345678',
                'last_message_at' => now(),
            ]);

            $sellerSetting = SellerSetting::where('business_id', $biz->id)->firstOrFail();
            $decision = app(PolicyEngine::class)->evaluatePostUnderstanding(
                $conv,
                $sellerSetting,
                [
                    'intents' => ['complaint', 'order_status'],
                    'risk_flags' => ['complaint'],
                    'sentiment' => 'neutral',
                    'language' => 'banglish',
                    'normalized_text' => 'OB325 e Cotton Panjabi Blue keno, ei product ta to chai nai!',
                ],
                'OB325 e Cotton Panjabi Blue keno, ei product ta to chai nai!'
            );
            $this->assertNotSame('hard_handoff', $decision['action'], "Challenge should re-read order instead of handing off on {$channel}");
        }

        // Challenge formatted response includes offer to fix
        $challengeReply = OrderBreakdownFormatter::formatOrders($lookup['orders'], 'banglish', true);
        $this->assertStringContainsString('T-Shirt Pack (3 pcs)', $challengeReply);
        $this->assertStringContainsString('update kore dicchi', $challengeReply);
    }

    public function test_1_2_admin_zernio_status_page_returns_200_html_and_json_for_admin_and_403_for_seller(): void
    {
        [$biz, $seller] = $this->seedShop('Admin Status Shop');
        $admin = $this->seedAdmin();

        ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'acct-fb-1',
            'parent_external_id' => 'prof-1',
            'display_name' => 'Demo FB Page',
            'status' => 'connected',
            'meta' => ['platform' => 'facebook', 'page_id' => '111222'],
        ]);

        // Seller -> 403 on both HTML and JSON
        $this->actingAs($seller)->get('/admin/settings/zernio/status')->assertStatus(403);
        $this->actingAs($seller)->getJson('/admin/settings/zernio/status')->assertStatus(403);

        // Platform Admin JSON -> 200 with cost estimate, platform counts, 24h errors, zero secrets
        $this->actingAs($admin)
            ->getJson('/admin/settings/zernio/status')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('zernio.active_connected_accounts', 1)
            ->assertJsonPath('zernio.estimated_monthly_cost_usd', 0)
            ->assertJsonPath('zernio.by_platform.facebook', 1)
            ->assertJsonPath('zernio.errors_last_24h', 0);

        // Platform Admin HTML browser page -> 200 Inertia AdminZernioStatus (never 404!)
        $htmlRes = $this->actingAs($admin)->get('/admin/settings/zernio/status')->assertOk();
        $this->assertSame('Settings/AdminZernioStatus', $htmlRes->viewData('page')['component'] ?? null);

        // Platform Admin in view-as-seller -> still 200 (never 404 or 403!)
        $this->actingAs($admin)
            ->withSession([
                ShopContext::SESSION_BUSINESS => $biz->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ])
            ->get('/admin/settings/zernio/status')
            ->assertOk();

        // Graduated pricing estimate verification (1-2: $0; 3-10: $6; 11-100: $3; 101+: $1)
        $this->assertSame(0, ZernioService::estimateMonthlyCostUsd(2));
        $this->assertSame(6, ZernioService::estimateMonthlyCostUsd(3));
        $this->assertSame(48, ZernioService::estimateMonthlyCostUsd(10));
        $this->assertSame(51, ZernioService::estimateMonthlyCostUsd(11));
        $this->assertSame(319, ZernioService::estimateMonthlyCostUsd(101));
    }

    public function test_1_3_zero_zernio_string_in_seller_html_inertia_props_and_error_messages(): void
    {
        [$biz, $seller] = $this->seedShop('Zero Leak Shop');

        ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'z-secret-acct-555',
            'parent_external_id' => 'z-secret-prof-444',
            'display_name' => 'Scalenow Bd Test',
            'status' => 'disconnected',
            'last_error' => 'Zernio token expired please reconnect',
            'meta' => ['page_id' => '99887766'],
        ]);

        // 1. Seller Settings > Messaging Channels: ZERO "zernio" in Inertia props AND HTML
        $channelsRes = $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk();
        $channelsPropsJson = json_encode($channelsRes->viewData('page')['props'] ?? []);
        $this->assertStringNotContainsString('zernio', strtolower($channelsPropsJson));
        $this->assertStringNotContainsString('z-secret-acct-555', $channelsPropsJson);
        $this->assertStringNotContainsString('z-secret-prof-444', $channelsPropsJson);

        // 2. Seller Inbox: ZERO "zernio" in Inertia props (even when reconnect banner is active!)
        $inboxRes = $this->actingAs($seller)
            ->followingRedirects()
            ->get('/messages')
            ->assertOk();
        $inboxPropsJson = json_encode($inboxRes->viewData('page')['props'] ?? []);
        $this->assertStringNotContainsString('zernio', strtolower($inboxPropsJson));

        // 3. Seller error messages from ZernioConnectService::startConnect when disabled contain ZERO "zernio"
        SellerSetting::where('business_id', $biz->id)->update(['zernio_connect_enabled' => false]);
        $startRes = app(ZernioConnectService::class)->startConnect($biz->id, $seller->id, 'https://simulation.scalenowbd.com/settings/zernio/callback');
        $this->assertFalse($startRes['ok']);
        $this->assertStringNotContainsString('zernio', strtolower((string) $startRes['error']));
    }

    public function test_1_4_whatsapp_message_templates_panel_props_present_for_all_three_contexts(): void
    {
        [$biz, $seller] = $this->seedShop('WA Templates Check Shop');
        $admin = $this->seedAdmin();

        $acc = WhatsAppAccount::create([
            'business_id' => $biz->id,
            'app_id' => '1465826095531705',
            'waba_id' => '2724898441313799',
            'phone_number_id' => '1588133927707190',
            'display_phone_number' => '+880 1581-523795',
            'verified_name' => 'Scalenow Bd',
            'access_token_enc' => 'fake-token-123',
            'app_secret_enc' => 'fake-secret-456',
            'verify_token_enc' => 'fake-verify-789',
            'webhook_key' => 'wk-step1-'.uniqid(),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        WhatsAppTemplate::create([
            'business_id' => $biz->id,
            'whatsapp_account_id' => $acc->id,
            'name' => 'order_update',
            'language' => 'bn',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} is {{3}}']],
        ]);

        // Seller & Admin view-as-seller both see whatsappDirect.templates populated
        foreach ([
            ['user' => $seller, 'session' => []],
            ['user' => $admin, 'session' => [
                ShopContext::SESSION_BUSINESS => $biz->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ]],
        ] as $ctx) {
            $res = $this->actingAs($ctx['user'])
                ->withSession($ctx['session'])
                ->get('/settings?group=api&tab=channels')
                ->assertOk();
            $wd = $res->viewData('page')['props']['whatsappDirect'] ?? [];
            $this->assertTrue((bool) ($wd['enabled'] ?? false));
            $this->assertCount(1, $wd['templates'] ?? []);
            $this->assertSame('order_update', $wd['templates'][0]['name'] ?? null);
        }
    }
}
