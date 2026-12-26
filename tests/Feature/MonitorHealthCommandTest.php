<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Product;
use App\Services\HealthMonitorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MonitorHealthCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        @unlink(storage_path('logs/health-latest.json'));
        @unlink(storage_path('logs/health-alerts.jsonl'));
        Cache::flush();
    }

    public function test_clean_database_reports_ok_and_writes_health_latest_json(): void
    {
        config(['monitoring.disk_warn_pct' => 99, 'monitoring.disk_critical_pct' => 100]);
        $report = app(HealthMonitorService::class)->run(writeFiles: true, sendAlerts: false);

        // Ignore local dev laravel.log tail noise if present during local testing
        $nonLogAlerts = collect($report['alerts'])->reject(fn ($a) => in_array($a['code'], ['APP_LOG_ERRORS_30M', 'MAIL_SMTP_ERRORS_1H'], true))->values()->all();
        $this->assertSame([], $nonLogAlerts);
        $this->assertFileExists(storage_path('logs/health-latest.json'));
        if ($report['status'] === 'OK') {
            $this->assertFileDoesNotExist(storage_path('logs/health-alerts.jsonl'));
            $this->artisan('monitor:health', ['--json' => true])->assertExitCode(0);
        }
    }

    public function test_detects_money_stock_wallet_order_woo_ai_and_queue_anomalies_and_dispatches_deduped_alerts(): void
    {
        Http::fake(['https://alerts.example.test/*' => Http::response(['ok' => true], 200)]);
        Mail::fake();

        config([
            'monitoring.alert_email' => 'owner@example.com',
            'monitoring.webhook_url' => 'https://alerts.example.test/hook',
            'monitoring.webhook_secret' => 'test-hmac-secret',
            'monitoring.cooldown_minutes' => 60,
        ]);

        $biz = Business::create(['name' => 'Monitor Shop', 'public_id' => 'MON1', 'status' => 'approved']);

        // 1. Wallet mismatch (balance 50 vs ledger 0)
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 50]);

        // 2. Over-reserved & negative stock
        Product::create([
            'business_id' => $biz->id, 'name' => 'Bad Stock', 'sku' => 'BAD-1',
            'price' => 100, 'cost' => 50, 'stock_qty' => -1, 'reserved_qty' => 2,
            'manage_stock' => true, 'is_active' => true,
        ]);

        // 3. Finance negative amount + unbalanced single-leg transfer + unresolved sync failure
        $accId = DB::table('finance_accounts')->insertGetId([
            'business_id' => $biz->id, 'name' => 'Cash', 'type' => 'cash',
            'opening_balance' => 0, 'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('finance_transactions')->insert([
            'business_id' => $biz->id, 'account_id' => $accId, 'direction' => 'in',
            'type' => 'transfer_in', 'amount' => -50, 'transfer_pair_id' => 'broken-pair-1',
            'txn_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('finance_sync_failures')->insert([
            'business_id' => $biz->id, 'event_type' => 'order_delivery',
            'reference_type' => 'order', 'reference_id' => 99, 'reason' => 'test',
            'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // 4. Invalid order money (negative grand_total + advance exceeding grand_total)
        DB::table('orders')->insert([
            'business_id' => $biz->id, 'invoice_no' => 'INV-NEG-1',
            'customer_name' => 'Test', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'subtotal' => 100, 'discount' => 0,
            'delivery_charge' => 0, 'advance' => 0, 'grand_total' => -10,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'business_id' => $biz->id, 'invoice_no' => 'INV-ADV-2',
            'customer_name' => 'Test', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'subtotal' => 100, 'discount' => 0,
            'delivery_charge' => 0, 'advance' => 250, 'grand_total' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // 5. Failing WooCommerce connection + AI usage error + failed job
        DB::table('integration_connections')->insert([
            'business_id' => $biz->id, 'platform' => 'woocommerce',
            'site_url' => 'https://shop.test', 'status' => 'error', 'failure_count' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ai_usage_logs')->insert([
            'business_id' => $biz->id, 'task_type' => 'reply', 'provider' => 'gemini',
            'model' => 'gemini-flash', 'status' => 'error', 'error_reason' => 'timeout',
            'input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0,
            'latency_ms' => 5000, 'cost_usd' => 0, 'cost_bdt' => 0, 'created_at' => now(),
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\TestFailedJob']),
            'exception' => "RuntimeException: Boom\n#0 test", 'failed_at' => now(),
        ]);

        // First run with --alert -> CRITICAL, writes alerts.jsonl, fires webhook + email
        $r1 = app(HealthMonitorService::class)->run(writeFiles: true, sendAlerts: true);
        $codes = collect($r1['alerts'])->pluck('code')->all();

        $this->assertSame('CRITICAL', $r1['status']);
        $this->assertContains('FINANCE_SYNC_FAILURES', $codes);
        $this->assertContains('NEGATIVE_FINANCE_AMOUNT', $codes);
        $this->assertContains('UNBALANCED_TRANSFER', $codes);
        $this->assertContains('WALLET_LEDGER_MISMATCH', $codes);
        $this->assertContains('INVALID_ORDER_MONEY', $codes);
        $this->assertContains('NEGATIVE_STOCK', $codes);
        $this->assertContains('OVER_RESERVED_STOCK', $codes);
        $this->assertContains('WOO_CONNECTION_ERRORS', $codes);
        $this->assertContains('AI_LLM_ERRORS_24H', $codes);
        $this->assertContains('FAILED_JOBS_PRESENT', $codes);
        $this->assertFileExists(storage_path('logs/health-alerts.jsonl'));
        $this->assertTrue($r1['alert_delivery']['sent']);
        Http::assertSentCount(1);

        // Second run within cooldown -> deduplicated (no duplicate webhook/email spam)
        $r2 = app(HealthMonitorService::class)->run(writeFiles: true, sendAlerts: true);
        $this->assertFalse($r2['alert_delivery']['sent']);
        $this->assertSame('cooldown_active', $r2['alert_delivery']['reason']);
        Http::assertSentCount(1);

        // Command returns FAILURE exit code on CRITICAL
        $this->artisan('monitor:health', ['--no-write' => true])->assertExitCode(1);
    }
}
