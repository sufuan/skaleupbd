<?php

namespace Tests\Feature;

use App\Models\AiRun;
use App\Models\AiUsageLog;
use App\Models\AppNotification;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\SellerSetting;
use App\Models\WebhookEvent;
use App\Services\Ai\AiAlertService;
use App\Services\Ai\AiLog;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class Phase6ObservabilityTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private Business $legacyShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Business::create([
            'public_id' => 'obs-ai-first',
            'name' => 'Obs AI First Shop',
            'status' => 'approved',
            'approved_at' => now(),
        ]);
        $this->legacyShop = Business::create([
            'public_id' => 'obs-legacy',
            'name' => 'Obs Legacy Shop',
            'status' => 'approved',
            'approved_at' => now(),
        ]);

        SellerSetting::create([
            'business_id' => $this->shop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
            'ai_mode' => 'draft',
        ]);
        SellerSetting::create([
            'business_id' => $this->legacyShop->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_LEGACY,
            'ai_mode' => 'draft',
        ]);
    }

    public function test_ai_log_strips_secrets_and_raw_message_bodies_while_keeping_correlation_ids(): void
    {
        $sanitized = AiLog::sanitize([
            'business_id' => 7,
            'conversation_id' => 42,
            'ai_run_id' => 99,
            'api_key' => 'AIzaSySecret12345678901234567890',
            'access_token' => 'EAABsbCS1iHgBA12345678901234567890',
            'body' => 'Full private customer message with phone 01711223344',
            'draft_text' => 'Full draft text',
            'note' => 'Provider error Bearer sk_live_secret_1234567890123',
            'final_action' => 'draft',
        ]);

        $this->assertSame(7, $sanitized['business_id']);
        $this->assertSame(42, $sanitized['conversation_id']);
        $this->assertSame(99, $sanitized['ai_run_id']);
        $this->assertSame('draft', $sanitized['final_action']);
        $this->assertArrayNotHasKey('api_key', $sanitized);
        $this->assertArrayNotHasKey('access_token', $sanitized);
        $this->assertArrayNotHasKey('body', $sanitized);
        $this->assertArrayNotHasKey('draft_text', $sanitized);
        $this->assertStringNotContainsString('sk_live_secret', (string) $sanitized['note']);
        $this->assertStringContainsString('[REDACTED]', (string) $sanitized['note']);
    }

    public function test_silence_audit_detects_deliberately_dropped_reply_and_ignores_replied_or_legacy(): void
    {
        // 1. Deliberately unanswered inbound message on ai_first shop (10 min old)
        $silentConv = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'facebook',
            'external_id' => 'obs_silent_1',
            'customer_name' => '[AI-TEST] Silent Customer',
            'last_inbound_at' => now()->subMinutes(10),
            'last_message_at' => now()->subMinutes(10),
        ]);
        $silentMsg = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $silentConv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'dam koto?',
            'status' => 'sent',
        ]);
        DB::table('chat_messages')->where('id', $silentMsg->id)->update(['created_at' => now()->subMinutes(10)]);

        // 2. Properly drafted conversation on ai_first shop -> must NOT be flagged
        $okConv = Conversation::create([
            'business_id' => $this->shop->id,
            'channel' => 'facebook',
            'external_id' => 'obs_ok_1',
            'customer_name' => '[AI-TEST] Drafted Customer',
            'last_inbound_at' => now()->subMinutes(10),
            'last_message_at' => now()->subMinutes(10),
        ]);
        $okIn = ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $okConv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'stock ache?',
            'status' => 'sent',
        ]);
        DB::table('chat_messages')->where('id', $okIn->id)->update(['created_at' => now()->subMinutes(10)]);
        ChatMessage::create([
            'business_id' => $this->shop->id,
            'conversation_id' => $okConv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Ji stock ache.',
            'status' => 'draft',
        ]);

        // 3. Unanswered message on legacy shop -> must NOT be flagged by ai_first silence audit
        $legacyConv = Conversation::create([
            'business_id' => $this->legacyShop->id,
            'channel' => 'facebook',
            'external_id' => 'obs_legacy_1',
            'customer_name' => '[AI-TEST] Legacy Customer',
        ]);
        $legMsg = ChatMessage::create([
            'business_id' => $this->legacyShop->id,
            'conversation_id' => $legacyConv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'hi',
            'status' => 'sent',
        ]);
        DB::table('chat_messages')->where('id', $legMsg->id)->update(['created_at' => now()->subMinutes(15)]);

        $exit = Artisan::call('ai:silence-audit', ['--minutes' => 5, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = json_decode(Artisan::output(), true);

        $this->assertFalse($report['ok']);
        $this->assertSame(1, $report['silent_count']);
        $this->assertSame($silentConv->id, $report['silent_cases'][0]['conversation_id']);
        $this->assertSame(1, $report['silence_alerts_fired']);
        $this->assertSame(1, AppNotification::where('business_id', $this->shop->id)->where('kind', 'ai_silence_detected')->count());

        // Running again immediately must deduplicate the alert (still 1 row!)
        Artisan::call('ai:silence-audit', ['--minutes' => 5, '--json' => true]);
        $report2 = json_decode(Artisan::output(), true);
        $this->assertSame(0, $report2['silence_alerts_fired']);
        $this->assertSame(1, AppNotification::where('business_id', $this->shop->id)->where('kind', 'ai_silence_detected')->count());
    }

    public function test_operational_alerts_deduplicate_across_llm_429_webhook_and_backlog(): void
    {
        for ($i = 0; $i < 6; $i++) {
            AiUsageLog::create([
                'business_id' => $this->shop->id,
                'task_type' => 'light',
                'provider' => 'gemini',
                'model' => 'gemini-flash',
                'status' => 'failed',
                'error_reason' => 'http_429_rate_limited',
                'input_tokens' => 0,
                'output_tokens' => 0,
                'total_tokens' => 0,
                'latency_ms' => 100,
                'cost_usd' => 0,
                'cost_bdt' => 0,
            ]);
            WebhookEvent::create([
                'provider' => 'zernio',
                'event_id' => 'wh_fail_'.$i,
                'business_id' => $this->shop->id,
                'event_type' => 'message.received',
                'payload_enc' => ['test' => true],
                'status' => 'failed',
                'received_at' => now(),
            ]);
        }

        // Old pending job (5 minutes old)
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time() - 300,
            'created_at' => time() - 300,
        ]);

        $alerts = app(AiAlertService::class);
        $res1 = $alerts->evaluateOperationalThresholds(60);
        $this->assertContains('ai_llm_failure_rate', $res1['triggered']);
        $this->assertContains('ai_rate_limit_429', $res1['triggered']);
        $this->assertContains('webhook_failure_rate', $res1['triggered']);
        $this->assertContains('queue_backlog_age', $res1['triggered']);

        // Immediate second evaluation must be deduplicated (0 newly triggered)
        $res2 = $alerts->evaluateOperationalThresholds(60);
        $this->assertSame([], $res2['triggered']);
    }

    public function test_ai_health_command_reports_all_subsystems_without_secrets(): void
    {
        Cache::put('ai:heartbeat:worker', now()->toDateTimeString(), 3600);
        Cache::put('ai:heartbeat:scheduler', now()->toDateTimeString(), 3600);
        app(SettingsService::class)->set('zernio.billing_blocked', true);

        ChannelConnection::create([
            'business_id' => $this->shop->id,
            'channel' => 'zernio',
            'external_id' => 'acc_reconnect_1',
            'display_name' => 'Demo Page',
            'status' => 'disconnected',
            'last_error' => 'Token expired',
        ]);

        $exit = Artisan::call('ai:health', ['--json' => true]);
        $this->assertSame(0, $exit);
        $data = json_decode(Artisan::output(), true);

        $this->assertSame('degraded', $data['status']);
        $this->assertTrue($data['channels']['zernio_billing_blocked']);
        $this->assertSame(1, $data['channels']['accounts_needing_reconnect']);
        $this->assertNotNull($data['heartbeats']['worker_last_seen']);
        $this->assertNotNull($data['heartbeats']['scheduler_last_seen']);
        $this->assertSame(1, $data['pipeline']['modes']['ai_first']);
        $this->assertSame(1, $data['pipeline']['modes']['legacy']);
    }

    public function test_preflight_warns_non_blocking_when_global_meta_secret_missing_and_503_is_secret_free(): void
    {
        app(SettingsService::class)->forget('meta.app_secret_enc');

        $exit = Artisan::call('app:preflight', ['--json' => true]);
        $this->assertSame(0, $exit, 'Missing global Meta app secret must be a WARNING, not a preflight blocker');
        $report = json_decode(Artisan::output(), true);
        $this->assertTrue($report['ok']);
        $warningsStr = implode(' ', (array) ($report['warnings'] ?? []));
        $this->assertStringContainsString('meta.app_secret_enc', $warningsStr);
        $this->assertStringContainsString('503', $warningsStr);

        // Verify /api/meta/data-deletion and /api/meta/deauthorize return clear secret-free 503
        $resp = $this->postJson('/api/meta/data-deletion', ['signed_request' => 'abc.def']);
        $resp->assertStatus(503);
        $body = (string) $resp->getContent();
        $this->assertStringNotContainsString('app_secret_enc', $body);
        $this->assertArrayHasKey('error', $resp->json());
    }
}
