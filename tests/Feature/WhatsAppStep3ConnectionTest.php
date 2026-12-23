<?php

namespace Tests\Feature;

use App\Models\AiAuditLog;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Services\Ai\SellerAiSettingsService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppStep3ConnectionTest extends TestCase
{
    use RefreshDatabase;

    private function makeShopAndSeller(string $name): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'wa-s3-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'wa-s3-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'is_platform_admin' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        return [$biz, $seller];
    }

    public function test_connect_test_five_checks_pass_and_fail_honestly_with_http_fake(): void
    {
        [$biz, $seller] = $this->makeShopAndSeller('WA Connect Shop');
        app(SellerAiSettingsService::class)->setWhatsappDirectEnabled($biz->id, true);

        // Save credentials (with consent)
        $res = $this->actingAs($seller)->post('/settings/whatsapp/connect', [
            'app_id' => '1868393160858315',
            'waba_id' => '102290129340398',
            'phone_number_id' => '106540352242922',
            'access_token' => 'FAKE_SYS_TOKEN_SECRET_9988',
            'app_secret' => 'FAKE_APP_SECRET_7766',
            'consent' => true,
        ]);
        $res->assertRedirect()->assertSessionHas('success')->assertSessionHasNoErrors();

        $acc = WhatsAppAccount::forBusiness($biz->id)->firstOrFail();
        $this->assertNotEmpty($acc->webhook_key);
        $this->assertNotEmpty($acc->verify_token_enc);

        // 1. All core checks pass
        Http::fake([
            'https://graph.facebook.com/v27.0/debug_token*' => Http::response([
                'data' => [
                    'is_valid' => true,
                    'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management'],
                ],
            ], 200),
            'https://graph.facebook.com/v27.0/106540352242922*' => Http::response([
                'display_phone_number' => '+880 1581-523795',
                'verified_name' => 'Scalenow Test',
                'quality_rating' => 'GREEN',
                'messaging_limit_tier' => 'TIER_250',
                'status' => 'CONNECTED',
            ], 200),
            'https://graph.facebook.com/v27.0/102290129340398/subscribed_apps*' => Http::response([
                'data' => [['whatsapp_business_api_data' => ['id' => '1868393160858315']]],
            ], 200),
        ]);

        $testOk = $this->actingAs($seller)->postJson('/settings/whatsapp/test', []);
        $testOk->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('report.checks.token.status', 'pass')
            ->assertJsonPath('report.checks.phone.status', 'pass')
            ->assertJsonPath('report.checks.subscribed.status', 'pass')
            ->assertJsonPath('report.checks.webhook.status', 'pending')
            ->assertJsonPath('report.checks.test_message.status', 'skipped')
            ->assertJsonPath('account.token_last4', '9988')
            ->assertJsonPath('account.secret_last4', '7766');

        // Plaintext token/secret must NEVER appear in response JSON
        $this->assertStringNotContainsString('FAKE_SYS_TOKEN_SECRET_9988', $testOk->getContent());
        $this->assertStringNotContainsString('FAKE_APP_SECRET_7766', $testOk->getContent());

        // 2. Error 190 (invalid token) + missing subscription -> fails honestly
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            'https://graph.facebook.com/v27.0/debug_token*' => Http::response([
                'error' => ['code' => 190, 'message' => 'Error validating access token'],
            ], 401),
            'https://graph.facebook.com/v27.0/106540352242922*' => Http::response([
                'error' => ['code' => 100, 'message' => 'Unsupported get request'],
            ], 400),
            'https://graph.facebook.com/v27.0/102290129340398/subscribed_apps*' => Http::response([
                'data' => [],
            ], 200),
        ]);

        $testFail = $this->actingAs($seller)->postJson('/settings/whatsapp/test', []);
        $testFail->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('report.checks.token.status', 'fail')
            ->assertJsonPath('report.checks.phone.status', 'fail')
            ->assertJsonPath('report.checks.subscribed.status', 'fail')
            ->assertJsonPath('report.account_status', 'needs_attention');
    }

    public function test_waba_unreadable_but_phone_webhook_matches_gives_warn_not_fail_and_outbound_not_ready(): void
    {
        [$biz, $seller] = $this->makeShopAndSeller('WA Warn Shop');
        app(SellerAiSettingsService::class)->setWhatsappDirectEnabled($biz->id, true);
        $acc = WhatsAppAccount::factory()->create([
            'business_id' => $biz->id,
            'waba_id' => '2724898441313799',
            'phone_number_id' => '1588133927707190',
            'app_id' => '1465826095531705',
            'webhook_key' => 'whk_'.str_repeat('w', 44),
        ]);
        $callback = rtrim((string) config('app.url'), '/').'/api/webhooks/whatsapp/'.$acc->webhook_key;

        Http::fake([
            'https://graph.facebook.com/v27.0/debug_token*' => Http::response(['data' => ['is_valid' => true, 'scopes' => ['whatsapp_business_messaging', 'whatsapp_business_management']]], 200),
            'https://graph.facebook.com/v27.0/1588133927707190*' => Http::response([
                'display_phone_number' => '+880 1581-523795',
                'verified_name' => 'Scalenow Bd',
                'webhook_configuration' => ['application' => $callback],
            ], 200),
            'https://graph.facebook.com/v27.0/2724898441313799/subscribed_apps*' => Http::response([
                'error' => ['code' => 100, 'message' => "Unsupported get request. Object with ID '2724898441313799' does not exist"],
            ], 400),
        ]);

        $res = $this->actingAs($seller)->postJson('/settings/whatsapp/test', []);
        $res->assertOk()
            ->assertJsonPath('report.checks.subscribed.status', 'warn')
            ->assertJsonPath('report.outbound_ready', false)
            ->assertJsonPath('report.account_status', 'connected');
        $this->assertStringContainsString('#10', (string) $res->json('report.checks.subscribed.detail'));
    }

    public function test_tenant_isolation_and_admin_view_as_and_disconnect_preserves_account(): void
    {
        [$bizA, $sellerA] = $this->makeShopAndSeller('Shop A');
        [$bizB, $sellerB] = $this->makeShopAndSeller('Shop B');
        $admin = User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        // Admin enables WhatsApp Direct for Shop A via admin route (with audit log)
        $this->actingAs($admin)
            ->post("/admin/sellers/{$bizA->id}/whatsapp-direct", ['enabled' => true])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('ai_audit_logs', [
            'action' => 'whatsapp_direct_enabled_changed',
            'business_id' => $bizA->id,
        ]);

        // Shop B is still disabled -> 403 on connect
        $this->actingAs($sellerB)->post('/settings/whatsapp/connect', [
            'waba_id' => '102290129340999',
            'phone_number_id' => '106540352242999',
            'access_token' => 'FAKE_TOKEN_B_1234',
            'app_secret' => 'FAKE_SECRET_B_5678',
            'consent' => true,
        ])->assertStatus(403);

        // Admin in View-As Shop A can save & disconnect
        $this->actingAs($admin)
            ->withSession([
                ShopContext::SESSION_BUSINESS => $bizA->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ])
            ->post('/settings/whatsapp/connect', [
                'waba_id' => '102290129340398',
                'phone_number_id' => '106540352242922',
                'access_token' => 'FAKE_TOKEN_A_1111',
                'app_secret' => 'FAKE_SECRET_A_2222',
                'consent' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Seller B viewing Settings sees whatsappDirect.enabled = false and NO Shop A account
        $this->actingAs($sellerB)->get('/settings?group=api')
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('whatsappDirect.enabled', false)
                ->where('whatsappDirect.account', null)
            );

        // Disconnect marks disconnected but NEVER deletes row
        $this->actingAs($sellerA)->delete('/settings/whatsapp')->assertRedirect();
        $acc = WhatsAppAccount::forBusiness($bizA->id)->first();
        $this->assertNotNull($acc);
        $this->assertSame(WhatsAppAccount::STATUS_DISCONNECTED, $acc->status);
    }

    public function test_health_command_marks_needs_attention_and_notifies_once_per_day(): void
    {
        [$biz] = $this->makeShopAndSeller('WA Health Shop');
        $acc = WhatsAppAccount::factory()->create([
            'business_id' => $biz->id,
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        Http::fake([
            'https://graph.facebook.com/v27.0/*' => Http::response([
                'error' => ['code' => 190, 'message' => 'Token revoked'],
            ], 401),
        ]);

        Artisan::call('whatsapp:health', ['--business' => $biz->id]);
        $acc->refresh();
        $this->assertSame(WhatsAppAccount::STATUS_NEEDS_ATTENTION, $acc->status);
        $this->assertSame(1, AppNotification::where('business_id', $biz->id)->where('kind', 'whatsapp_token_health')->count());

        // Second run same day must NOT duplicate notification
        Artisan::call('whatsapp:health', ['--business' => $biz->id]);
        $this->assertSame(1, AppNotification::where('business_id', $biz->id)->where('kind', 'whatsapp_token_health')->count());
    }
}
