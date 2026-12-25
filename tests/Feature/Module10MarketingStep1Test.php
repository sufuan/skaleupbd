<?php

namespace Tests\Feature;

use App\Jobs\OrderCreatedAutomationJob;
use App\Models\AiAuditLog;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\SmsDoNotSend;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Models\SmsSetting;
use App\Models\SmsWalletLedger;
use App\Models\Storefront;
use App\Models\User;
use App\Services\AutomationService;
use App\Services\PhoneNormalizer;
use App\Services\PlatformDynamicSettings;
use App\Services\Sms\SmsOutboxEngine;
use App\Services\Sms\SmsPartCalculator;
use App\Services\Sms\SmsWalletService;
use App\Services\SmsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class Module10MarketingStep1Test extends TestCase
{
    use RefreshDatabase;

    private Business $bizA;
    private Business $bizB;
    private User $sellerA;
    private User $sellerB;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bizA = Business::create(['name' => 'Shop A', 'public_id' => 'shop-a', 'status' => 'approved']);
        $this->bizB = Business::create(['name' => 'Shop B', 'public_id' => 'shop-b', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->bizA->id, 'balance' => 500, 'first_purchase_at' => now()]);
        BusinessWallet::create(['business_id' => $this->bizB->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->bizA->id, 'subdomain' => 'step1-shop-a', 'status' => 'published']);
        Storefront::create(['business_id' => $this->bizB->id, 'subdomain' => 'step1-shop-b', 'status' => 'published']);

        $this->sellerA = User::factory()->create([
            'business_id' => $this->bizA->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        $this->sellerB = User::factory()->create([
            'business_id' => $this->bizB->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        $this->admin = User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'is_platform_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    public function test_sms_part_calculator_exact_gsm7_and_unicode_boundaries(): void
    {
        // GSM-7: 145 per part
        $this->assertSame(['encoding' => 'gsm7', 'units' => 145, 'parts' => 1], $this->pick(SmsPartCalculator::analyze(str_repeat('A', 145))));
        $this->assertSame(['encoding' => 'gsm7', 'units' => 146, 'parts' => 2], $this->pick(SmsPartCalculator::analyze(str_repeat('A', 146))));
        $this->assertSame(['encoding' => 'gsm7', 'units' => 290, 'parts' => 2], $this->pick(SmsPartCalculator::analyze(str_repeat('A', 290))));
        $this->assertSame(['encoding' => 'gsm7', 'units' => 291, 'parts' => 3], $this->pick(SmsPartCalculator::analyze(str_repeat('A', 291))));

        // GSM-7 extended char counts as 2 units (144 + € = 146 -> 2 parts)
        $ext = SmsPartCalculator::analyze(str_repeat('A', 144).'€');
        $this->assertSame('gsm7', $ext['encoding']);
        $this->assertSame(146, $ext['units']);
        $this->assertSame(2, $ext['parts']);

        // Unicode (Bangla, ৳, emoji): 70 single, 67 multi (UTF-16 units)
        $this->assertSame(['encoding' => 'unicode', 'units' => 70, 'parts' => 1], $this->pick(SmsPartCalculator::analyze(str_repeat('ক', 70))));
        $this->assertSame(['encoding' => 'unicode', 'units' => 71, 'parts' => 2], $this->pick(SmsPartCalculator::analyze(str_repeat('ক', 71))));
        $this->assertSame(['encoding' => 'unicode', 'units' => 134, 'parts' => 2], $this->pick(SmsPartCalculator::analyze(str_repeat('ক', 134))));
        $this->assertSame(['encoding' => 'unicode', 'units' => 135, 'parts' => 3], $this->pick(SmsPartCalculator::analyze(str_repeat('ক', 135))));

        // ৳ forces Unicode
        $taka = SmsPartCalculator::analyze('Price ৳500');
        $this->assertSame('unicode', $taka['encoding']);
        $this->assertSame(1, $taka['parts']);

        // Emoji outside BMP = 2 UTF-16 code units (69 ASCII + 🔥 = 71 units -> 2 parts)
        $emoji = SmsPartCalculator::analyze(str_repeat('A', 69).'🔥');
        $this->assertSame('unicode', $emoji['encoding']);
        $this->assertSame(71, $emoji['units']);
        $this->assertSame(2, $emoji['parts']);
    }

    /** @return array{encoding: string, units: int, parts: int} */
    private function pick(array $analysis): array
    {
        return [
            'encoding' => $analysis['encoding'],
            'units' => $analysis['units'],
            'parts' => $analysis['parts'],
        ];
    }

    public function test_platform_rate_defaults_to_zero_and_blocks_scalenow_sms_until_admin_sets_it(): void
    {
        $wallet = app(SmsWalletService::class);
        $this->assertSame(0, $wallet->platformRatePaisa());
        $this->assertFalse($wallet->isPlatformRateConfigured());
        $this->assertSame(0.0, app(SmsService::class)->rate($this->bizA->id));

        // Seller cannot switch to Scalenow SMS when Admin rate is unset
        $this->actingAs($this->sellerA)->post('/settings/marketing-sms', [
            'channel_mode' => 'platform',
            'cap_day' => 1,
            'cap_week' => 3,
            'rate' => 9.99,
        ])->assertSessionHas('error');

        $this->assertSame('own', app(SmsService::class)->channelMode($this->bizA->id));

        // Admin sets rate to 0.50 BDT (50 paisa)
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit',
            'mode' => 'demo',
            'rate_bdt' => 0.50,
        ])->assertRedirect();

        $this->assertSame(50, $wallet->platformRatePaisa());

        // Seller posted rate is ignored
        $this->actingAs($this->sellerA)->post('/settings/marketing-sms', [
            'channel_mode' => 'platform',
            'cap_day' => 2,
            'cap_week' => 5,
            'rate' => 0.01,
        ])->assertSessionHas('success');

        $this->assertSame('platform', app(SmsService::class)->channelMode($this->bizA->id));
        $this->assertSame(0.50, app(SmsService::class)->rate($this->bizA->id));
    }

    public function test_admin_credits_wallet_with_audit_log_and_settings_hides_provider_in_platform_mode(): void
    {
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit',
            'mode' => 'demo',
            'rate_bdt' => 0.50,
        ]);

        // Seller cannot credit own wallet
        $this->actingAs($this->sellerA)->post("/admin/sellers/{$this->bizA->id}/sms-credit", [
            'amount_bdt' => 100,
            'note' => 'hack',
        ])->assertForbidden();

        // Admin credits ৳10.00 (1000 paisa)
        $this->actingAs($this->admin)->post("/admin/sellers/{$this->bizA->id}/sms-credit", [
            'amount_bdt' => 10,
            'note' => 'Manual bKash deposit',
        ])->assertSessionHas('success');

        $summary = app(SmsWalletService::class)->summary($this->bizA->id);
        $this->assertSame(1000, $summary['credit_paisa']);
        $this->assertSame(1000, $summary['available_paisa']);
        $this->assertTrue(AiAuditLog::where('business_id', $this->bizA->id)->where('action', 'sms_wallet_credit')->exists());

        // Switch Shop A to platform mode; Settings hides provider name/status/key
        SmsSetting::updateOrCreate(['business_id' => $this->bizA->id], ['mode' => 'platform']);
        $sms = app(SmsService::class);
        $sms->setSetting($this->bizA->id, 'sms_provider', 'nishchit');
        $sms->setSetting($this->bizA->id, 'sms_api_key_enc', Crypt::encryptString('secret-1234'));
        $sms->setSetting($this->bizA->id, 'sms_sender_id', 'MYMASK');

        $resp = $this->actingAs($this->sellerA)->get('/settings?group=api&tab=sms');
        $resp->assertOk();
        $ms = $resp->viewData('page')['props']['m2']['marketing_sms'] ?? [];
        $this->assertSame('platform', $ms['channel_mode']);
        $this->assertSame('', $ms['provider']);
        $this->assertSame('', $ms['sender_id']);
        $this->assertFalse($ms['has_key']);
        $this->assertNull($ms['api_key_last4']);

        // checkSmsConnection does not expose provider in platform mode
        $this->actingAs($this->sellerA)->postJson('/settings/sms-check', [])
            ->assertOk()
            ->assertJson(['ok' => false]);
    }

    public function test_own_provider_never_deducts_wallet_and_stores_canonical_880_phone(): void
    {
        $wallet = app(SmsWalletService::class);
        $wallet->credit($this->bizA->id, 5000, 'Opening', $this->admin);
        SmsSetting::updateOrCreate(['business_id' => $this->bizA->id], ['mode' => 'own']);

        $sms = app(SmsService::class);
        $sms->setSetting($this->bizA->id, 'sms_mode', 'demo');

        $res = app(SmsOutboxEngine::class)->sendImmediate(
            $this->bizA->id,
            '01712345678',
            'Hello own mode',
            ['type' => 'manual', 'key' => 'order_manual', 'label' => 'Manual SMS'],
        );

        $this->assertSame('sent', $res['outbox']->status);
        $this->assertSame('8801712345678', $res['outbox']->phone);
        $this->assertSame(0, $res['outbox']->cost_paisa);
        $this->assertSame(5000, $wallet->availablePaisa($this->bizA->id));
    }

    public function test_idempotency_timeout_holds_reserve_and_failure_refunds(): void
    {
        $wallet = app(SmsWalletService::class);
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit',
            'mode' => 'live',
            'api_key' => 'platform-key-xyz',
            'sender_id' => 'SCALENOW',
            'rate_bdt' => 1.00,
        ]);
        SmsSetting::updateOrCreate(['business_id' => $this->bizA->id], ['mode' => 'platform']);
        $wallet->credit($this->bizA->id, 500, 'Test credit', $this->admin);

        // 1) Timeout -> status 'unknown', reserve HELD (no refund, no blind retry)
        Http::fake([
            '*' => fn () => throw new ConnectionException('cURL timeout'),
        ]);

        $engine = app(SmsOutboxEngine::class);
        $first = $engine->sendImmediate(
            $this->bizA->id,
            '+8801711000001',
            'Timeout test message',
            ['type' => 'automation', 'key' => 'thankyou', 'label' => 'Thank you', 'ref' => 'INV-1'],
            idempotencyKey: 'auto:1:thankyou:INV-1',
        );
        $this->assertSame('unknown', $first['outbox']->status);
        $this->assertSame(400, $wallet->availablePaisa($this->bizA->id));
        $this->assertSame(100, $wallet->summary($this->bizA->id)['active_reserve_paisa']);

        // Duplicate idempotency key does NOT re-send or re-reserve
        $dup = $engine->sendImmediate(
            $this->bizA->id,
            '01711000001',
            'Timeout test message',
            ['type' => 'automation', 'key' => 'thankyou', 'label' => 'Thank you', 'ref' => 'INV-1'],
            idempotencyKey: 'auto:1:thankyou:INV-1',
        );
        $this->assertSame($first['outbox']->id, $dup['outbox']->id);
        $this->assertSame(400, $wallet->availablePaisa($this->bizA->id));

        // 2) Confirmed failure -> status 'failed', reserve RELEASED (refunded back to 400)
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            '*' => Http::response(['error' => 'Invalid destination'], 400),
        ]);
        $fail = $engine->sendImmediate(
            $this->bizA->id,
            '01711000002',
            'Failure test',
            ['type' => 'automation', 'key' => 'thankyou', 'label' => 'Thank you', 'ref' => 'INV-2'],
            idempotencyKey: 'auto:1:thankyou:INV-2',
        );
        $this->assertSame('failed', $fail['outbox']->status);
        $this->assertSame(400, $wallet->availablePaisa($this->bizA->id));
    }

    public function test_campaign_cancel_refunds_unsent_rows_and_isolates_shops(): void
    {
        $wallet = app(SmsWalletService::class);
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit',
            'mode' => 'demo',
            'rate_bdt' => 0.50,
        ]);
        SmsSetting::updateOrCreate(['business_id' => $this->bizA->id], ['mode' => 'platform']);
        $wallet->credit($this->bizA->id, 500, 'Credit', $this->admin);

        $campaign = SmsCampaign::create([
            'business_id' => $this->bizA->id,
            'name' => 'Pause Cancel Test',
            'audience_key' => 'all',
            'audience_label' => 'All',
            'message' => 'Hi {name}',
            'parts' => 1,
            'status' => 'queued',
        ]);

        // Pre-queue 2 rows and reserve 100 paisa (2 x 50)
        $wallet->reserve($this->bizA->id, 100, 'campaign', $campaign->id, "reserve:campaign:{$campaign->id}", $this->sellerA);
        SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'campaign_id' => $campaign->id,
            'source_type' => 'campaign',
            'phone' => '8801712000001',
            'final_text' => 'Hi A',
            'encoding' => 'gsm7',
            'units' => 4,
            'parts' => 1,
            'mode' => 'platform',
            'rate_paisa' => 50,
            'cost_paisa' => 50,
            'status' => 'queued',
            'idempotency_key' => "camp:{$this->bizA->id}:{$campaign->id}:8801712000001",
        ]);
        SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'campaign_id' => $campaign->id,
            'source_type' => 'campaign',
            'phone' => '8801712000002',
            'final_text' => 'Hi B',
            'encoding' => 'gsm7',
            'units' => 4,
            'parts' => 1,
            'mode' => 'platform',
            'rate_paisa' => 50,
            'cost_paisa' => 50,
            'status' => 'queued',
            'idempotency_key' => "camp:{$this->bizA->id}:{$campaign->id}:8801712000002",
        ]);

        // Shop B cannot cancel or pause Shop A's campaign
        $this->actingAs($this->sellerB)->post("/marketing/campaigns/{$campaign->id}/pause")->assertForbidden();
        $this->actingAs($this->sellerB)->post("/marketing/campaigns/{$campaign->id}/cancel")->assertForbidden();

        // Shop A pauses then cancels -> full 100 paisa refunded
        $this->actingAs($this->sellerA)->post("/marketing/campaigns/{$campaign->id}/pause")->assertSessionHas('success');
        $this->assertSame('paused', $campaign->fresh()->status);

        $this->actingAs($this->sellerA)->post("/marketing/campaigns/{$campaign->id}/cancel")->assertSessionHas('success');
        $this->assertSame('cancelled', $campaign->fresh()->status);
        $this->assertSame(500, $wallet->availablePaisa($this->bizA->id));
    }

    public function test_estimate_uses_per_recipient_name_substitution_and_dual_phone_dnd(): void
    {
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'nishchit',
            'mode' => 'demo',
            'rate_bdt' => 0.50,
        ]);
        SmsSetting::updateOrCreate(['business_id' => $this->bizA->id], ['mode' => 'platform']);

        Customer::create(['business_id' => $this->bizA->id, 'name' => 'Rahim', 'phone' => '01713000001']);
        Customer::create(['business_id' => $this->bizA->id, 'name' => str_repeat('X', 150), 'phone' => '8801713000002']);
        Customer::create(['business_id' => $this->bizA->id, 'name' => 'Blocked', 'phone' => '01713000003']);
        SmsDoNotSend::create(['business_id' => $this->bizA->id, 'phone' => '8801713000003']);

        $resp = $this->actingAs($this->sellerA)->postJson('/marketing/sms/estimate', [
            'audience_key' => 'all',
            'message' => 'Hi {name}',
        ]);

        $resp->assertOk()
            ->assertJson([
                'mode' => 'platform',
                'rate_paisa' => 50,
                'sendable' => 2,
                'skipped_optout' => 1,
                'total_parts' => 3, // Rahim = 1 part (8 units), X*150 = 2 parts (153 units)
                'total_cost_paisa' => 150,
            ]);
    }

    public function test_automation_shipped_body_cancelled_order_job_and_scheduler_locks(): void
    {
        $auto = app(AutomationService::class);
        $this->assertNotEmpty($auto->body($this->bizA->id, 'shipped'));
        $this->assertStringContainsString('{courier}', $auto->body($this->bizA->id, 'shipped'));

        // OrderCreatedAutomationJob config & Cancelled guard
        $job = new OrderCreatedAutomationJob(9999);
        $this->assertSame(3, $job->tries);
        $this->assertSame([15, 60], $job->backoff);

        $cancelled = Order::create([
            'business_id' => $this->bizA->id,
            'invoice_no' => 'OB-CANCEL-1',
            'customer_name' => 'Test',
            'customer_phone' => '01714000001',
            'status' => 'Cancelled',
            'subtotal' => 500,
            'delivery_charge' => 60,
            'grand_total' => 560,
        ]);
        (new OrderCreatedAutomationJob($cancelled->id))->handle($auto);
        $this->assertSame(0, SmsOutbox::where('business_id', $this->bizA->id)->count());

        // Scheduler includes marketing:run and withoutOverlapping on growth:*
        $events = collect(app(Schedule::class)->events());
        $find = fn (string $needle) => $events->first(fn ($e) => str_contains((string) $e->command, $needle));
        foreach (['marketing:run', 'growth:rollup', 'growth:tasks', 'growth:reconcile'] as $cmd) {
            $ev = $find($cmd);
            $this->assertNotNull($ev, "Missing scheduled command: {$cmd}");
            $this->assertTrue((bool) $ev->withoutOverlapping, "Missing withoutOverlapping on: {$cmd}");
        }
    }

    public function test_nishchit_webhook_throttle_replay_guard_and_dlr_failure_refund(): void
    {
        $route = Route::getRoutes()->getByName('api.webhooks.sms.nishchit');
        $this->assertNotNull($route);
        $this->assertContains('throttle:60,1', $route->gatherMiddleware());

        $wallet = app(SmsWalletService::class);
        $wallet->credit($this->bizA->id, 1000, 'Credit', $this->admin);
        $wallet->reserve($this->bizA->id, 50, 'outbox', '1', 'reserve:outbox:test1', $this->admin);
        $wallet->capture($this->bizA->id, 50, 'outbox', '1', 'capture:outbox:test1');

        $sms = app(SmsService::class);
        $secret = 'whsec_test_12345';
        $sms->setSetting($this->bizA->id, 'sms_webhook_secret_enc', Crypt::encryptString($secret));

        $outbox = SmsOutbox::create([
            'business_id' => $this->bizA->id,
            'source_type' => 'automation',
            'flow_key' => 'thankyou',
            'phone' => PhoneNormalizer::to880('01715000001'),
            'final_text' => 'Hello',
            'encoding' => 'gsm7',
            'units' => 5,
            'parts' => 1,
            'mode' => 'platform',
            'rate_paisa' => 50,
            'cost_paisa' => 50,
            'status' => 'sent',
            'provider' => 'platform',
            'provider_message_id' => 'msg_dlr_1',
        ]);
        SmsWalletLedger::where('idempotency_key', 'reserve:outbox:test1')->update(['reference_id' => (string) $outbox->id]);
        SmsWalletLedger::where('idempotency_key', 'capture:outbox:test1')->update(['reference_id' => (string) $outbox->id]);
        SmsLog::create([
            'business_id' => $this->bizA->id,
            'phone' => '01715000001',
            'source_type' => 'automation',
            'source_key' => 'thankyou',
            'source_label' => 'Thank you',
            'body' => 'Hello',
            'parts' => 1,
            'cost' => 0.50,
            'status' => 'sent',
            'provider' => 'nishchit',
            'provider_message_id' => 'msg_dlr_1',
        ]);

        $raw = json_encode(['data' => ['message_id' => 'msg_dlr_1', 'delivery_status' => 'undelivered']]);
        $t = (string) time();
        $sig = hash_hmac('sha256', $t.'.'.$raw, $secret);
        $headers = ['Nishchit-Signature' => "t={$t},v1={$sig}", 'Content-Type' => 'application/json'];

        $this->call('POST', '/api/webhooks/sms/nishchit', [], [], [], $this->transformHeadersToServerVars($headers), $raw)
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertSame('failed', $outbox->fresh()->status);
        $this->assertSame(1000, $wallet->availablePaisa($this->bizA->id));

        // Exact replay returns duplicate:true and does NOT double-refund
        $this->call('POST', '/api/webhooks/sms/nishchit', [], [], [], $this->transformHeadersToServerVars($headers), $raw)
            ->assertOk()
            ->assertJson(['duplicate' => true]);
        $this->assertSame(1000, $wallet->availablePaisa($this->bizA->id));
    }
}
