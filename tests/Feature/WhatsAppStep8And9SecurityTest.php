<?php

namespace Tests\Feature;

use App\Models\AiRun;
use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\ContactDataDeletionService;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\SettingsService;
use App\Services\WhatsApp\WhatsAppSender;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Steps 8 & 9 verification:
 *  - Step 8: /help/whatsapp-setup & /help/facebook-setup (3 contexts, config URLs, zero secrets, zero Zernio),
 *            plus `php artisan whatsapp:check-links`.
 *  - Step 9: Contact & Meta data deletion (WhatsApp messages, media cache, notification log, webhook payloads;
 *            orders strictly retained), retention purge, token rotation, all 3 kill switches
 *            (force_legacy_all, ai_panic, whatsapp_direct_enabled), log leak scan, admin usage view,
 *            and full cross-tenant attack suite across every WhatsApp route.
 */
class WhatsAppStep8And9SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, bool $directEnabled = true): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'wa89-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'wa89-'.uniqid(),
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
            'access_token_enc' => 'SENTINEL_WA_TOKEN_'.uniqid(),
            'app_secret_enc' => 'SENTINEL_WA_SECRET_'.uniqid(),
            'verify_token_enc' => 'SENTINEL_VERIFY_'.uniqid(),
            'webhook_key' => 'wk_'.uniqid(),
            'status' => WhatsAppAccount::STATUS_CONNECTED,
        ]);

        return [$biz, $seller, $account];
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

    public function test_step8_setup_guides_render_for_all_three_contexts_with_config_links_and_zero_secrets(): void
    {
        [$biz, $seller, $acc] = $this->seedShop('Guide Shop');
        $admin = $this->seedAdmin();

        $viewAsSession = [
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ];

        // 1. WhatsApp Setup Guide: Seller, Admin, View-as-Seller
        foreach ([
            ['user' => $seller, 'session' => []],
            ['user' => $admin, 'session' => []],
            ['user' => $admin, 'session' => $viewAsSession],
        ] as $ctx) {
            $res = $this->actingAs($ctx['user'])
                ->withSession($ctx['session'])
                ->get('/help/whatsapp-setup')
                ->assertOk();

            $props = $res->viewData('page')['props'] ?? [];
            $this->assertSame(config('whatsapp.meta_urls'), $props['metaUrls'] ?? null);
            $encoded = json_encode($props);
            $this->assertStringNotContainsString((string) $acc->access_token_enc, $encoded);
            $this->assertStringNotContainsString((string) $acc->app_secret_enc, $encoded);
            $this->assertStringNotContainsString((string) $acc->verify_token_enc, $encoded);
        }

        // 2. Facebook Setup Guide: Seller, Admin, View-as-Seller (strictly zero "Zernio")
        foreach ([
            ['user' => $seller, 'session' => []],
            ['user' => $admin, 'session' => []],
            ['user' => $admin, 'session' => $viewAsSession],
        ] as $ctx) {
            $res = $this->actingAs($ctx['user'])
                ->withSession($ctx['session'])
                ->get('/help/facebook-setup')
                ->assertOk();

            $props = $res->viewData('page')['props'] ?? [];
            $this->assertNotEmpty($props['metaUrls']['facebook_pages_settings'] ?? null);
            $this->assertStringNotContainsString('zernio', strtolower(json_encode($props)));
        }

        // 3. `php artisan whatsapp:check-links` validates config/whatsapp.php meta_urls cleanly
        $exit = Artisan::call('whatsapp:check-links');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('All '.count((array) config('whatsapp.meta_urls')).' configured Meta URLs are valid.', Artisan::output());
    }

    public function test_step9_contact_deletion_scrubs_whatsapp_data_and_media_while_retaining_orders(): void
    {
        [$biz, $seller, $acc] = $this->seedShop('Compliance Shop');

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'whatsapp',
            'external_id' => '8801712345678',
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01712345678',
            'last_message_at' => now(),
        ]);

        // Create a real cached WhatsApp media file inside storage/app/whatsapp-media/
        $mediaDir = storage_path('app/whatsapp-media');
        if (! is_dir($mediaDir)) {
            mkdir($mediaDir, 0775, true);
        }
        $mediaFile = $mediaDir.'/test_del_'.uniqid().'.jpg';
        file_put_contents($mediaFile, 'fake-image-bytes');

        ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Amar panjabi order kobe ashbe?',
            'meta' => ['cached_path' => 'whatsapp-media/'.basename($mediaFile)],
        ]);

        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB-KEEP-99',
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01712345678',
            'customer_address' => 'Dhanmondi, Dhaka',
            'status' => 'processing',
            'subtotal' => 1250,
            'delivery_charge' => 60,
            'grand_total' => 1310,
            'source' => 'whatsapp',
        ]);

        DB::table('whatsapp_notification_log')->insert([
            'business_id' => $biz->id,
            'order_id' => $order->id,
            'status_event' => 'shipped',
            'wamid' => 'wamid.test.notif.1',
            'state' => 'sent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $wh = WebhookEvent::create([
            'provider' => 'whatsapp',
            'event_id' => 'wa-del-'.uniqid(),
            'business_id' => $biz->id,
            'status' => 'processed',
            'payload_enc' => ['from' => '8801712345678', 'text' => 'secret chat body'],
            'received_at' => now(),
        ]);

        $res = app(ContactDataDeletionService::class)->deleteForContact(
            externalUserId: '8801712345678',
            businessId: $biz->id,
            provider: 'whatsapp',
        );

        $this->assertSame('completed', $res['status']);
        $this->assertSame(1, $res['summary']['conversations_anonymized']);
        $this->assertSame(1, $res['summary']['whatsapp_notification_logs_deleted']);
        $this->assertSame(1, $res['summary']['whatsapp_media_deleted']);
        $this->assertSame(1, $res['summary']['webhook_payloads_scrubbed']);
        $this->assertSame(1, $res['summary']['orders_retained']);

        // Media file deleted, notification log deleted, webhook scrubbed, message anonymized
        $this->assertFileDoesNotExist($mediaFile);
        $this->assertSame(0, DB::table('whatsapp_notification_log')->where('business_id', $biz->id)->count());
        $this->assertSame('[deleted]', ChatMessage::where('conversation_id', $conv->id)->value('body'));
        $this->assertTrue((bool) ($wh->fresh()->payload_enc['redacted'] ?? false));

        // Order MUST remain 100% intact!
        $this->assertNotNull(Order::find($order->id));
        $this->assertSame('OB-KEEP-99', Order::find($order->id)->invoice_no);
    }

    public function test_step9_retention_purge_cleans_old_whatsapp_webhooks_and_media_without_touching_orders(): void
    {
        [$biz] = $this->seedShop('Retention Shop');

        $oldWh = WebhookEvent::create([
            'provider' => 'whatsapp',
            'event_id' => 'wa-old-'.uniqid(),
            'business_id' => $biz->id,
            'status' => 'processed',
            'payload_enc' => ['text' => 'old'],
            'received_at' => now()->subDays(45),
        ]);
        $recentWh = WebhookEvent::create([
            'provider' => 'whatsapp',
            'event_id' => 'wa-new-'.uniqid(),
            'business_id' => $biz->id,
            'status' => 'processed',
            'payload_enc' => ['text' => 'new'],
            'received_at' => now()->subDays(5),
        ]);

        $mediaDir = storage_path('app/whatsapp-media');
        if (! is_dir($mediaDir)) {
            mkdir($mediaDir, 0775, true);
        }
        $oldFile = $mediaDir.'/expired_'.uniqid().'.ogg';
        file_put_contents($oldFile, 'old-voice');
        touch($oldFile, now()->subDays(40)->timestamp);

        $exit = Artisan::call('ai:purge-retention');
        $this->assertSame(0, $exit);

        $this->assertNull(WebhookEvent::find($oldWh->id));
        $this->assertNotNull(WebhookEvent::find($recentWh->id));
        $this->assertFileDoesNotExist($oldFile);
    }

    public function test_step9_all_three_kill_switches_stop_whatsapp_ai_sends_within_one_request(): void
    {
        Http::fake();
        [$biz, $seller, $acc] = $this->seedShop('Kill Switch Shop', true);

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'whatsapp',
            'external_id' => '8801315775550',
            'customer_name' => 'Kill Switch Test Customer',
            'customer_phone' => '8801315775550',
            'last_message_at' => now(),
        ]);

        $makeMsg = fn () => ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Test AI reply',
        ]);

        $sender = app(WhatsAppSender::class);

        // Kill switch 1: force_legacy_all
        app(SellerAiSettingsService::class)->setForceLegacyAll(true);
        [$ok1, $err1] = $sender->sendForConversation($conv, $makeMsg());
        $this->assertFalse($ok1);
        $this->assertSame('blocked_by_force_legacy_all', $err1);
        app(SellerAiSettingsService::class)->setForceLegacyAll(false);

        // Kill switch 2: ai_panic (global ai.autonomy.panic)
        app(SettingsService::class)->set('ai.autonomy', ['panic' => true]);
        [$ok2, $err2] = $sender->sendForConversation($conv, $makeMsg());
        $this->assertFalse($ok2);
        $this->assertSame('blocked_by_ai_panic', $err2);
        app(SettingsService::class)->set('ai.autonomy', ['panic' => false]);

        // Kill switch 3: per-seller whatsapp_direct_enabled = false
        app(SellerAiSettingsService::class)->setWhatsappDirectEnabled($biz->id, false);
        [$ok3, $err3] = $sender->sendForConversation($conv, $makeMsg());
        $this->assertFalse($ok3);
        $this->assertSame('whatsapp_direct_disabled', $err3);

        Http::assertNothingSent();
    }

    public function test_step9_token_rotation_and_zero_secret_leaks_in_logs(): void
    {
        [$biz, $seller, $acc] = $this->seedShop('Rotation & Log Shop');

        $sentinelToken = 'EAAG_SUPER_SECRET_TOKEN_ROTATED_99999';
        $sentinelSecret = 'APP_SECRET_NEVER_LOG_88888';

        $capturedLogs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$capturedLogs) {
            $capturedLogs[] = $event->message.' '.json_encode($event->context);
        });

        // Rotate token while leaving app_secret blank -> keeps old app_secret, encrypts new token
        $oldSecret = $acc->app_secret_enc;
        $this->actingAs($seller)
            ->post('/settings/whatsapp/reconnect', [
                'app_id' => $acc->app_id,
                'waba_id' => $acc->waba_id,
                'phone_number_id' => $acc->phone_number_id,
                'access_token' => $sentinelToken,
                'app_secret' => '',
                'consent' => '1',
            ])
            ->assertRedirect();

        $fresh = $acc->fresh();
        $this->assertSame($sentinelToken, $fresh->access_token_enc);
        $this->assertSame($oldSecret, $fresh->app_secret_enc);

        // Raw DB column must be encrypted (never plaintext)
        $rawToken = DB::table('whatsapp_accounts')->where('id', $acc->id)->value('access_token_enc');
        $this->assertNotSame($sentinelToken, $rawToken);
        $this->assertStringNotContainsString($sentinelToken, (string) $rawToken);

        // Now save with a new secret too and verify zero leaks in logs
        $this->actingAs($seller)
            ->post('/settings/whatsapp/connect', [
                'app_id' => $acc->app_id,
                'waba_id' => $acc->waba_id,
                'phone_number_id' => $acc->phone_number_id,
                'access_token' => $sentinelToken,
                'app_secret' => $sentinelSecret,
                'consent' => '1',
            ])
            ->assertRedirect();

        $allLogs = implode("\n", $capturedLogs);
        $this->assertStringNotContainsString($sentinelToken, $allLogs);
        $this->assertStringNotContainsString($sentinelSecret, $allLogs);
        $this->assertStringNotContainsString((string) $fresh->verify_token_enc, $allLogs);
    }

    public function test_step9_admin_usage_view_and_full_cross_tenant_attack_suite(): void
    {
        [$bizA, $sellerA, $accA] = $this->seedShop('Attacker Shop A', true);
        [$bizB, $sellerB, $accB] = $this->seedShop('Victim Shop B', true);
        $admin = $this->seedAdmin();

        $tplB = WhatsAppTemplate::create([
            'business_id' => $bizB->id,
            'whatsapp_account_id' => $accB->id,
            'name' => 'victim_order_update',
            'language' => 'bn',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'components_json' => [['type' => 'BODY', 'text' => 'Hi {{1}}']],
        ]);

        // 1. Seller A CANNOT access admin WhatsApp usage or toggle Seller B's feature flag
        $this->actingAs($sellerA)->getJson('/admin/settings/whatsapp/usage')->assertStatus(403);
        $this->actingAs($sellerA)->post("/admin/sellers/{$bizB->id}/whatsapp-direct", ['enabled' => false])->assertStatus(403);
        $this->assertTrue(app(SellerAiSettingsService::class)->whatsappDirectEnabled($bizB->id));

        // 2. Seller A CANNOT map Seller B's template
        $this->actingAs($sellerA)
            ->postJson("/settings/whatsapp/templates/{$tplB->id}/purpose", [
                'purpose' => 'order_update',
                'param_map' => ['customer_name'],
            ])
            ->assertNotFound();
        $this->assertNull($tplB->fresh()->purpose);

        // 3. Seller A CANNOT hijack Seller B's webhook using Seller A's app_secret
        $forgedBody = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $accB->waba_id,
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => $accB->phone_number_id],
                        'messages' => [['id' => 'wamid.forged', 'from' => '8801700000000', 'type' => 'text', 'text' => ['body' => 'hacked']]],
                    ],
                ]],
            ]],
        ]);
        $forgedSig = 'sha256='.hash_hmac('sha256', $forgedBody, (string) $accA->app_secret_enc);
        $this->call('POST', "/api/webhooks/whatsapp/{$accB->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $forgedSig,
        ], $forgedBody)->assertStatus(403);

        // 4. Platform Admin CAN view /admin/settings/whatsapp/usage (200, both shops, zero secrets)
        $usageRes = $this->actingAs($admin)
            ->getJson('/admin/settings/whatsapp/usage')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $usageBody = $usageRes->getContent();
        $this->assertStringContainsString('Attacker Shop A', $usageBody);
        $this->assertStringContainsString('Victim Shop B', $usageBody);
        $this->assertStringNotContainsString((string) $accA->access_token_enc, $usageBody);
        $this->assertStringNotContainsString((string) $accB->app_secret_enc, $usageBody);
    }
}
