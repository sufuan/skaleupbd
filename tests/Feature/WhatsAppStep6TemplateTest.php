<?php

namespace Tests\Feature;

use App\Models\AiAuditLog;
use App\Models\Business;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppStep6TemplateTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, bool $directEnabled = true): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'wa6-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'wa6-'.uniqid(),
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
            'whatsapp_direct_enabled' => $directEnabled,
        ]);
        $account = WhatsAppAccount::create([
            'business_id' => $biz->id,
            'app_id' => '1465826095531705',
            'waba_id' => '2724898441'.random_int(100000, 999999),
            'phone_number_id' => '1588133927'.random_int(100000, 999999),
            'display_phone_number' => '+880 1581-523795',
            'verified_name' => $name,
            'access_token_enc' => 'EAAG_TEST_TOKEN_'.uniqid(),
            'app_secret_enc' => 'app_secret_'.uniqid(),
            'verify_token_enc' => 'verify_'.uniqid(),
            'webhook_key' => 'wk_'.uniqid(),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        return [$biz, $seller, $account];
    }

    public function test_sync_stores_statuses_rejection_reasons_and_renders_safe_sample_preview(): void
    {
        [$biz, $seller, $account] = $this->seedShop('Shop Sync');

        Http::fake([
            'https://graph.facebook.com/*/message_templates*' => Http::response([
                'data' => [
                    [
                        'id' => 'tpl_1',
                        'name' => 'order_update',
                        'language' => 'bn',
                        'category' => 'UTILITY',
                        'status' => 'APPROVED',
                        'quality_score' => ['score' => 'GREEN'],
                        'components' => [[
                            'type' => 'BODY',
                            'text' => 'প্রিয় {{1}}, আপনার অর্ডার {{2}} এর বর্তমান অবস্থা: {{3}}।',
                        ]],
                    ],
                    [
                        'id' => 'tpl_2',
                        'name' => 'order_pending_tpl',
                        'language' => 'bn',
                        'category' => 'UTILITY',
                        'status' => 'PENDING',
                        'components' => [['type' => 'BODY', 'text' => 'অর্ডার {{1}} প্রসেসিং হচ্ছে।']],
                    ],
                    [
                        'id' => 'tpl_3',
                        'name' => 'order_rejected_tpl',
                        'language' => 'en',
                        'category' => 'UTILITY',
                        'status' => 'REJECTED',
                        'rejected_reason' => 'INVALID_FORMAT',
                        'components' => [['type' => 'BODY', 'text' => 'Bad {{1}}']],
                    ],
                    [
                        'id' => 'tpl_4',
                        'name' => 'eid_promo',
                        'language' => 'bn',
                        'category' => 'MARKETING',
                        'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'ঈদ অফার ২০% ছাড়!']],
                    ],
                ],
            ], 200),
        ]);

        $res = $this->actingAs($seller)->postJson('/settings/whatsapp/templates/sync');
        $res->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('synced', 4)
            ->assertJsonPath('approved', 2)
            ->assertJsonPath('pending', 1)
            ->assertJsonPath('rejected', 1);

        $orderTpl = WhatsAppTemplate::forBusiness($biz->id)->where('name', 'order_update')->first();
        $this->assertNotNull($orderTpl);
        $this->assertSame('APPROVED', $orderTpl->status);
        $this->assertSame('GREEN', $orderTpl->quality_score);

        $rejectedTpl = WhatsAppTemplate::forBusiness($biz->id)->where('name', 'order_rejected_tpl')->first();
        $this->assertSame('INVALID_FORMAT', $rejectedTpl->rejected_reason);

        $svc = app(WhatsAppTemplateService::class);
        $preview = $svc->renderPreview($orderTpl, ['customer_name', 'order_number', 'order_status']);
        $this->assertStringContainsString('রহিম উদ্দিন', $preview);
        $this->assertStringContainsString('OB324', $preview);
        $this->assertStringContainsString('Shipped', $preview);
    }

    public function test_only_approved_non_marketing_templates_can_be_mapped_and_webhook_transitions_work(): void
    {
        [$biz, $seller, $account] = $this->seedShop('Shop Map');

        $approved = WhatsAppTemplate::create([
            'business_id' => $biz->id,
            'whatsapp_account_id' => $account->id,
            'name' => 'order_update',
            'language' => 'bn',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} is {{3}}.']],
        ]);
        $pending = WhatsAppTemplate::create([
            'business_id' => $biz->id,
            'whatsapp_account_id' => $account->id,
            'name' => 'pending_tpl',
            'language' => 'bn',
            'category' => 'UTILITY',
            'status' => 'PENDING',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);
        $marketing = WhatsAppTemplate::create([
            'business_id' => $biz->id,
            'whatsapp_account_id' => $account->id,
            'name' => 'promo_tpl',
            'language' => 'bn',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'components_json' => [['type' => 'BODY', 'text' => 'Big sale!']],
        ]);

        // 1. MARKETING category MUST be blocked
        $this->actingAs($seller)
            ->postJson("/settings/whatsapp/templates/{$marketing->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purpose']);

        // 2. PENDING template MUST be blocked
        $this->actingAs($seller)
            ->postJson("/settings/whatsapp/templates/{$pending->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['customer_name'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purpose']);

        // 3. Wrong parameter count MUST be rejected
        $this->actingAs($seller)
            ->postJson("/settings/whatsapp/templates/{$approved->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['customer_name'], // needs 3!
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['param_map']);

        // 4. APPROVED UTILITY with exact 3 params succeeds & writes audit log
        $this->actingAs($seller)
            ->postJson("/settings/whatsapp/templates/{$approved->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['customer_name', 'order_number', 'order_status'],
            ])
            ->assertOk()
            ->assertJsonPath('template.purpose', 'order_update')
            ->assertJsonPath('template.param_map', ['customer_name', 'order_number', 'order_status']);

        $svc = app(WhatsAppTemplateService::class);
        $this->assertSame($approved->id, $svc->findUsableForPurpose($biz->id, 'order_update')?->id);
        $this->assertTrue(AiAuditLog::where('business_id', $biz->id)->where('action', 'whatsapp_template_mapped')->exists());

        // 5. Webhook transition: PENDING -> APPROVED makes pending usable; APPROVED -> REJECTED makes it unusable; MARKETING clears mapping!
        $svc->handleStatusWebhook($biz->id, $account, [
            'message_template_name' => 'pending_tpl',
            'message_template_language' => 'bn',
            'event' => 'APPROVED',
        ]);
        $this->assertSame('APPROVED', $pending->fresh()->status);

        $svc->handleStatusWebhook($biz->id, $account, [
            'message_template_name' => 'order_update',
            'message_template_language' => 'bn',
            'event' => 'REJECTED',
            'reason' => 'POLICY_VIOLATION',
        ]);
        $this->assertSame('REJECTED', $approved->fresh()->status);
        $this->assertSame('POLICY_VIOLATION', $approved->fresh()->rejected_reason);
        $this->assertNull($svc->findUsableForPurpose($biz->id, 'order_update'));

        // Category reclassified to MARKETING clears purpose automatically
        $approved->update(['status' => 'APPROVED', 'purpose' => 'order_update']);
        $svc->handleStatusWebhook($biz->id, $account, [
            'message_template_name' => 'order_update',
            'message_template_language' => 'bn',
            'message_template_category' => 'MARKETING',
            'event' => 'APPROVED',
        ]);
        $this->assertNull($approved->fresh()->purpose);
    }

    public function test_tenant_isolation_and_all_three_contexts_for_templates(): void
    {
        [$bizA, $sellerA, $accA] = $this->seedShop('Shop A');
        [$bizB, $sellerB, $accB] = $this->seedShop('Shop B');

        $admin = User::factory()->create([
            'business_id' => null,
            'name' => 'Platform Admin',
            'role' => 'admin',
            'is_owner' => true,
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);

        $tplB = WhatsAppTemplate::create([
            'business_id' => $bizB->id,
            'whatsapp_account_id' => $accB->id,
            'name' => 'shop_b_update',
            'language' => 'bn',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'components_json' => [['type' => 'BODY', 'text' => 'Order {{1}}']],
        ]);

        // Context 1 (Seller A) CANNOT see or map Shop B's template
        $this->actingAs($sellerA)
            ->getJson('/settings/whatsapp/templates')
            ->assertOk()
            ->assertJsonCount(0, 'templates');

        $this->actingAs($sellerA)
            ->postJson("/settings/whatsapp/templates/{$tplB->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['order_number'],
            ])
            ->assertNotFound();

        // Context 2 (Platform Admin in view-as Shop A) sees only Shop A's templates
        $this->actingAs($admin)
            ->withSession([
                ShopContext::SESSION_BUSINESS => $bizA->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ])
            ->getJson('/settings/whatsapp/templates')
            ->assertOk()
            ->assertJsonCount(0, 'templates');

        // Context 3 (Platform Admin in view-as-seller for Shop B) CAN view & map Shop B's template!
        $viewBSession = [
            ShopContext::SESSION_BUSINESS => $bizB->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ];
        $this->actingAs($admin)
            ->withSession($viewBSession)
            ->getJson('/settings/whatsapp/templates')
            ->assertOk()
            ->assertJsonCount(1, 'templates')
            ->assertJsonPath('templates.0.name', 'shop_b_update');

        $this->actingAs($admin)
            ->withSession($viewBSession)
            ->postJson("/settings/whatsapp/templates/{$tplB->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['order_number'],
            ])
            ->assertOk()
            ->assertJsonPath('template.purpose', 'order_update');
    }

    public function test_zernio_status_is_internal_admin_only_and_never_404_for_admin(): void
    {
        [$biz, $seller] = $this->seedShop('Seller Hide Zernio');
        $admin = User::factory()->create([
            'business_id' => null,
            'name' => 'Platform Admin',
            'is_platform_admin' => true,
            'is_owner' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        \App\Models\ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => \App\Services\ZernioService::CHANNEL,
            'external_id' => 'z-acct-secret-999',
            'parent_external_id' => 'z-prof-secret-888',
            'display_name' => 'Scalenow Test Page',
            'status' => 'connected',
            'meta' => ['page_id' => '100012345'],
        ]);

        // Seller is blocked from both /settings/zernio/status and /admin/settings/zernio/status.
        $this->actingAs($seller)
            ->getJson('/settings/zernio/status')
            ->assertStatus(403);
        $this->actingAs($seller)
            ->getJson('/admin/settings/zernio/status')
            ->assertStatus(403);

        // Seller settings payload never exposes Zernio account_id / profile_id or "Zernio" text.
        $sellerPage = $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk();
        $inertia = $sellerPage->viewData('page')['props'] ?? [];
        $this->assertArrayNotHasKey('zernio', $inertia);
        $connPayload = $inertia['myChannels']['messenger_oauth']['connection'] ?? [];
        $this->assertSame('Scalenow Test Page', $connPayload['display_name'] ?? null);
        $this->assertArrayNotHasKey('account_id', $connPayload);
        $this->assertArrayNotHasKey('profile_id', $connPayload);
        $this->assertStringNotContainsString('z-acct-secret-999', json_encode($connPayload));
        $this->assertStringNotContainsString('z-prof-secret-888', json_encode($connPayload));

        // Platform Admin opens /admin/settings/zernio/status -> 200 (never 404/403) with full internal status.
        $this->actingAs($admin)
            ->getJson('/admin/settings/zernio/status')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('zernio.active_connected_accounts', 1)
            ->assertJsonPath('zernio.mappings.0.account_id', 'z-acct-secret-999')
            ->assertJsonPath('zernio.mappings.0.profile_id', 'z-prof-secret-888');
    }

    public function test_connected_status_reflects_whatsapp_direct_and_zernio_messenger_truthfully(): void
    {
        [$biz, $seller] = $this->seedShop('Truthful Status Shop');
        \App\Models\ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => \App\Services\ZernioService::CHANNEL,
            'external_id' => 'z-acct-truth-1',
            'display_name' => 'Truthful Page',
            'status' => 'connected',
            'meta' => ['page_id' => '99887766'],
        ]);

        $res = $this->actingAs($seller)
            ->get('/settings?group=api&tab=channels')
            ->assertOk();

        $props = $res->viewData('page')['props'] ?? [];
        $this->assertTrue((bool) ($props['m2']['integrations']['whatsapp'] ?? false));
        $this->assertTrue((bool) ($props['m2']['integrations']['facebook'] ?? false));
        $this->assertTrue((bool) ($props['whatsappDirect']['enabled'] ?? false));

        $checks = collect($props['home']['checks'] ?? [])->keyBy('label');
        $this->assertTrue((bool) ($checks->get('WhatsApp connected')['done'] ?? false));
        $this->assertTrue((bool) ($checks->get('Facebook Page connected')['done'] ?? false));
    }
}
