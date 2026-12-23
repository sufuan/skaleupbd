<?php

namespace Tests\Feature;

use App\Jobs\WhatsApp\ProcessWhatsAppWebhookJob;
use App\Models\Business;
use App\Models\WebhookEvent;
use App\Models\WhatsAppAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class WhatsAppStep2WebhookTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(int $businessId, array $overrides = []): WhatsAppAccount
    {
        return WhatsAppAccount::factory()->create(array_merge([
            'business_id' => $businessId,
            'waba_id' => '100000000001',
            'phone_number_id' => '200000000001',
            'app_secret_enc' => 'fake_secret_shop_a_9999',
            'verify_token_enc' => 'fake_verify_shop_a_8888',
            'webhook_key' => 'whk_'.str_repeat('a', 44),
        ], $overrides));
    }

    private function sampleMessagePayload(string $wabaId, string $phoneNumberId, string $wamid = 'wamid.TEST1'): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $wabaId,
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => [
                            'display_phone_number' => '8801581523795',
                            'phone_number_id' => $phoneNumberId,
                        ],
                        'contacts' => [['profile' => ['name' => 'Test User'], 'wa_id' => '8801315775550']],
                        'messages' => [[
                            'from' => '8801315775550',
                            'id' => $wamid,
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Dam koto?'],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    public function test_get_verify_handshake_succeeds_and_rejects_wrong_token_or_unknown_key(): void
    {
        $biz = Business::create(['name' => 'WA Verify Shop', 'public_id' => 'wa-ver-'.uniqid()]);
        $acc = $this->makeAccount($biz->id);

        // Valid handshake
        $ok = $this->get("/api/webhooks/whatsapp/{$acc->webhook_key}?hub.mode=subscribe&hub.verify_token=fake_verify_shop_a_8888&hub.challenge=CHALLENGE_999");
        $ok->assertOk();
        $this->assertSame('CHALLENGE_999', $ok->getContent());
        $this->assertStringContainsString('text/plain', (string) $ok->headers->get('Content-Type'));

        // Wrong verify token -> 403
        $this->get("/api/webhooks/whatsapp/{$acc->webhook_key}?hub.mode=subscribe&hub.verify_token=WRONG&hub.challenge=CHALLENGE_999")
            ->assertStatus(403);

        // Unknown webhook key -> 404 without leaking
        $this->get('/api/webhooks/whatsapp/unknown_key_'.str_repeat('z', 32).'?hub.mode=subscribe&hub.verify_token=x&hub.challenge=y')
            ->assertStatus(404);
    }

    public function test_post_valid_signature_persists_dedupes_and_dispatches_job(): void
    {
        Queue::fake();
        $biz = Business::create(['name' => 'WA Post Shop', 'public_id' => 'wa-post-'.uniqid()]);
        $acc = $this->makeAccount($biz->id);

        $raw = json_encode($this->sampleMessagePayload($acc->waba_id, $acc->phone_number_id, 'wamid.DUP_1'));
        $sig = 'sha256='.hash_hmac('sha256', $raw, 'fake_secret_shop_a_9999');

        $res1 = $this->call('POST', "/api/webhooks/whatsapp/{$acc->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $raw);

        $res1->assertOk()->assertJson(['ok' => true, 'duplicate' => false]);
        $this->assertDatabaseHas('webhook_events', [
            'provider' => 'whatsapp',
            'event_id' => 'wamid.DUP_1',
            'business_id' => $biz->id,
        ]);
        $acc->refresh();
        $this->assertNotNull($acc->last_webhook_at);
        Queue::assertPushed(ProcessWhatsAppWebhookJob::class, 1);

        // Replay / duplicate wamid -> 200 duplicate=true, no second job
        $res2 = $this->call('POST', "/api/webhooks/whatsapp/{$acc->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $raw);

        $res2->assertOk()->assertJson(['ok' => true, 'duplicate' => true]);
        Queue::assertPushed(ProcessWhatsAppWebhookJob::class, 1);
        $this->assertSame(1, WebhookEvent::where('provider', 'whatsapp')->where('event_id', 'wamid.DUP_1')->count());
    }

    public function test_invalid_signature_missing_signature_and_cross_tenant_spoof_are_rejected(): void
    {
        $bizA = Business::create(['name' => 'Shop A', 'public_id' => 'wa-a-'.uniqid()]);
        $bizB = Business::create(['name' => 'Shop B', 'public_id' => 'wa-b-'.uniqid()]);
        $accA = $this->makeAccount($bizA->id, ['phone_number_id' => '200000000010', 'webhook_key' => 'whk_'.str_repeat('a', 44)]);
        $accB = $this->makeAccount($bizB->id, [
            'waba_id' => '100000000002',
            'phone_number_id' => '200000000020',
            'app_secret_enc' => 'fake_secret_shop_b_7777',
            'webhook_key' => 'whk_'.str_repeat('b', 44),
        ]);

        $rawB = json_encode($this->sampleMessagePayload($accB->waba_id, $accB->phone_number_id, 'wamid.SPOOF1'));

        // Missing signature -> 403
        $this->call('POST', "/api/webhooks/whatsapp/{$accB->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $rawB)->assertStatus(403);

        // Shop A's secret signing Shop B's webhook -> 403 (cross-tenant spoof blocked)
        $sigA = 'sha256='.hash_hmac('sha256', $rawB, 'fake_secret_shop_a_9999');
        $this->call('POST', "/api/webhooks/whatsapp/{$accB->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sigA,
        ], $rawB)->assertStatus(403);

        $this->assertSame(0, WebhookEvent::where('provider', 'whatsapp')->count());
    }

    public function test_wrong_waba_id_or_phone_number_id_is_ignored_and_not_persisted(): void
    {
        Queue::fake();
        $biz = Business::create(['name' => 'WA Mismatch Shop', 'public_id' => 'wa-mis-'.uniqid()]);
        $acc = $this->makeAccount($biz->id);

        // Wrong waba_id
        $rawWaba = json_encode($this->sampleMessagePayload('999999999999', $acc->phone_number_id, 'wamid.WABA_WRONG'));
        $sigWaba = 'sha256='.hash_hmac('sha256', $rawWaba, 'fake_secret_shop_a_9999');
        $this->call('POST', "/api/webhooks/whatsapp/{$acc->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sigWaba,
        ], $rawWaba)->assertOk()->assertJson(['ok' => true, 'ignored' => 'waba_mismatch']);

        // Wrong phone_number_id
        $rawPhone = json_encode($this->sampleMessagePayload($acc->waba_id, '888888888888', 'wamid.PHONE_WRONG'));
        $sigPhone = 'sha256='.hash_hmac('sha256', $rawPhone, 'fake_secret_shop_a_9999');
        $this->call('POST', "/api/webhooks/whatsapp/{$acc->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sigPhone,
        ], $rawPhone)->assertOk()->assertJson(['ok' => true, 'ignored' => 'phone_number_id_mismatch']);

        $this->assertSame(0, WebhookEvent::where('provider', 'whatsapp')->count());
        Queue::assertNothingPushed();
    }

    public function test_oversized_body_rejected_with_413_and_route_has_throttle(): void
    {
        $biz = Business::create(['name' => 'WA Size Shop', 'public_id' => 'wa-size-'.uniqid()]);
        $acc = $this->makeAccount($biz->id);

        $huge = str_repeat('x', 1048577);
        $this->call('POST', "/api/webhooks/whatsapp/{$acc->webhook_key}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $huge)->assertStatus(413);

        $route = Route::getRoutes()->getByName('api.webhooks.whatsapp');
        $this->assertNotNull($route);
        $this->assertTrue(
            collect($route->gatherMiddleware())->contains(fn ($m) => str_starts_with((string) $m, 'throttle:')),
            'WhatsApp webhook route must carry throttle middleware'
        );
    }

    public function test_simulate_webhook_command_works_for_ai_test_shop_and_refuses_normal_shop(): void
    {
        $normalBiz = Business::create(['name' => 'Real Customer Shop', 'public_id' => 'real-'.uniqid()]);
        $this->makeAccount($normalBiz->id, ['phone_number_id' => '200000000088', 'webhook_key' => 'whk_'.str_repeat('r', 44)]);
        // Ensure normalBiz is not id=1 by creating a second shop if needed
        if ($normalBiz->id === 1) {
            $normalBiz = Business::create(['name' => 'Second Real Shop', 'public_id' => 'real2-'.uniqid()]);
            $this->makeAccount($normalBiz->id, ['phone_number_id' => '200000000089', 'webhook_key' => 'whk_'.str_repeat('s', 44)]);
        }

        $codeRefused = Artisan::call('whatsapp:simulate-webhook', ['--business' => $normalBiz->id, '--type' => 'text']);
        $this->assertSame(1, $codeRefused);

        $testBiz = Business::create(['name' => '[AI-TEST] WA Sim Shop', 'public_id' => 'wa-sim-'.uniqid()]);
        $this->makeAccount($testBiz->id, ['phone_number_id' => '200000000099', 'webhook_key' => 'whk_'.str_repeat('t', 44)]);

        $codeOk = Artisan::call('whatsapp:simulate-webhook', [
            '--business' => $testBiz->id,
            '--type' => 'text',
            '--text' => 'Cotton Panjabi dam koto?',
        ]);
        $this->assertSame(0, $codeOk);
        $this->assertSame(1, WebhookEvent::where('provider', 'whatsapp')->where('business_id', $testBiz->id)->count());
    }
}
