<?php

namespace Tests\Feature;

use App\Jobs\Integrations\ImportWooHistoryJob;
use App\Models\BusinessWallet;
use App\Models\CallBalanceHold;
use App\Models\CallLog;
use App\Models\CallMinutePack;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\SellerPayment;
use App\Models\SellerPaymentClaim;
use App\Models\Supplier;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\CallCenter\CallBalanceService;
use App\Services\CallCenter\CallConfigService;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\PaymentClaimService;
use App\Services\PayrollService;
use App\Services\Pbx\PbxSettings;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** Money audit Area C regressions (items 1,2,3,4,7,8,10,11,12,14,19,20). */
class MoneyAuditCTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_c_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_c_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function connection(): IntegrationConnection
    {
        return IntegrationConnection::create([
            'business_id' => 1, 'platform' => 'woo',
            'site_url' => 'https://testshop.example', 'status' => 'active',
            'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('c', 44), 'failure_count' => 0,
        ]);
    }

    // 1 ----------------------------------------------------------------
    public function test_history_import_answer_is_one_time_only(): void
    {
        Queue::fake();
        $conn = $this->connection();
        $seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);

        $this->actingAs($seller)
            ->postJson('/storefront/integrations/woo/import-history', ['days' => 7])
            ->assertOk();
        // Second answer (a re-run with a wider window) is refused and
        // changes nothing.
        $this->actingAs($seller)
            ->postJson('/storefront/integrations/woo/import-history', ['days' => 30])
            ->assertStatus(422);
        $fresh = $conn->fresh();
        $this->assertSame('queued', $fresh->woo_history_status);
        $this->assertSame(7, $fresh->woo_history_days);
        Queue::assertPushed(ImportWooHistoryJob::class, 1);
    }

    public function test_history_job_imports_only_pre_connection_orders_and_never_reruns(): void
    {
        $conn = $this->connection();
        $conn->forceFill(['created_at' => now()->subDays(2)])->save();

        $pre = ['id' => 101, 'status' => 'completed', 'date_created_gmt' => now()->subDays(3)->format('Y-m-d\TH:i:s')];
        $post = ['id' => 102, 'status' => 'completed', 'date_created_gmt' => now()->subDay()->format('Y-m-d\TH:i:s')];
        $undated = ['id' => 103, 'status' => 'completed'];

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('getOrdersCreatedAfter')->andReturn([$pre, $post, $undated], []);
        $importer = Mockery::mock(WooCommerceOrderImporter::class);
        $importer->shouldReceive('importHistoricalOrder')
            ->once()
            ->with(Mockery::type(IntegrationConnection::class), Mockery::on(fn ($o) => $o['id'] === 101))
            ->andReturn(true);

        (new ImportWooHistoryJob($conn->id, 30))->handle($importer, $client);
        $this->assertSame('done', $conn->fresh()->woo_history_status);
        $this->assertSame(1, $conn->fresh()->woo_history_count);

        // Re-run: the job must not even ask the store for orders.
        $clientAgain = Mockery::mock(WooCommerceClient::class);
        $clientAgain->shouldNotReceive('getOrdersCreatedAfter');
        $importerAgain = Mockery::mock(WooCommerceOrderImporter::class);
        $importerAgain->shouldNotReceive('importHistoricalOrder');
        (new ImportWooHistoryJob($conn->id, 30))->handle($importerAgain, $clientAgain);
        $this->assertSame(1, $conn->fresh()->woo_history_count);
    }

    // 2 ----------------------------------------------------------------
    public function test_trxid_unique_across_claims_and_in_the_database(): void
    {
        $svc = app(PaymentClaimService::class);
        $make = fn () => SellerPaymentClaim::create([
            'business_id' => 1, 'kind' => SellerPaymentClaim::KIND_PACK, 'pack_id' => null,
            'pack_name' => 'Test', 'pack_credits' => 10, 'amount_bdt' => 100,
            'total_bdt' => 100, 'status' => SellerPaymentClaim::PENDING_PAYMENT,
        ]);
        $a = $make();
        $b = $make();

        $svc->submitPayment($a, 'bkash', '01700000000', 'abc-123');
        $this->assertSame('bKash', $a->fresh()->method);
        $this->assertSame('ABC123', $a->fresh()->trx_id);

        // Same TrxID, different method spelling / punctuation: refused.
        try {
            $svc->submitPayment($b, 'BKASH', '01700000001', 'ABC 123');
            $this->fail('duplicate TrxID was accepted');
        } catch (\DomainException) {
            $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $b->fresh()->status);
        }

        // The unique index itself refuses a direct duplicate insert.
        $this->expectException(QueryException::class);
        DB::table('seller_payment_claims')->insert([
            'business_id' => 2, 'kind' => 'pack', 'pack_name' => 'X', 'pack_credits' => 1,
            'amount_bdt' => 1, 'total_bdt' => 1, 'method' => 'bKash', 'trx_id' => 'ABC123',
            'status' => 'pending_review', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // 3 ----------------------------------------------------------------
    public function test_balance_settings_are_never_served_stale_from_cache(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('autocall.1.balance', 100.0);
        // Poison the cache the way a pre-commit reader used to.
        Cache::forever('settings.autocall.1.balance', ['found' => true, 'value' => 999.0]);
        $this->assertSame(100.0, (float) $settings->get('autocall.1.balance'));
        $this->assertSame(100.0, app(PbxSettings::class)->balance(1));
    }

    public function test_settings_cache_is_forgotten_after_commit(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('audit.key', 'one');
        $this->assertSame('one', $settings->get('audit.key'));

        DB::transaction(function () use ($settings) {
            $settings->set('audit.key', 'two');
            // A concurrent reader re-caches the pre-commit value.
            Cache::forever('settings.audit.key', ['found' => true, 'value' => 'one']);
        });

        $this->assertSame('two', $settings->get('audit.key'));
    }

    // 4 ----------------------------------------------------------------
    public function test_claim_approval_credits_the_snapshot_not_the_live_pack(): void
    {
        $pack = PointPack::create([
            'name' => 'Snapshot Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center'],
        ]);
        $svc = app(PaymentClaimService::class);
        $claim = $svc->createClaim(1, $pack);
        $feeAtClaim = (float) $claim->onboarding_fee_bdt;
        $svc->submitPayment($claim, 'bKash', '01700000000', 'SNAP1234');

        // The live pack and fee change completely before approval.
        $pack->update([
            'name' => 'Changed Pack', 'price_bdt' => 9999, 'credits' => 5,
            'validity_type' => 'yearly_wallet', 'is_active' => false, 'features' => [],
        ]);
        app(SettingsService::class)->set('pricing.onboarding_fee_bdt', 7777);

        $svc->approve($claim, null);

        $wallet = BusinessWallet::where('business_id', 1)->firstOrFail();
        $this->assertSame(100, (int) $wallet->balance);
        $this->assertSame('Snapshot Pack', $wallet->pack_snapshot['name']);
        $this->assertSame(100, $wallet->pack_snapshot['credits']);
        $this->assertSame(['call_center'], $wallet->pack_snapshot['features']);
        $this->assertNotNull($wallet->cycle_end);
        $this->assertNull($wallet->wallet_expires_at);
        $amounts = SellerPayment::where('business_id', 1)->orderBy('id')->pluck('amount')
            ->map(fn ($a) => (float) $a)->all();
        $this->assertSame($feeAtClaim > 0 ? [500.0, $feeAtClaim] : [500.0], $amounts);
    }

    // 7 + 8 -------------------------------------------------------------
    public function test_payroll_future_and_current_month_guards(): void
    {
        $payroll = app(PayrollService::class);
        $actor = User::factory()->create(['business_id' => 1]);
        $account = FinanceAccount::create(['business_id' => 1, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);

        try {
            $payroll->buildRun(1, now('Asia/Dhaka')->addMonth()->format('Y-m'), $actor);
            $this->fail('future payroll was built');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        $run = PayrollRun::create([
            'business_id' => 1, 'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'draft', 'total' => 1000,
        ]);
        try {
            $payroll->markPaid($run, $account->id, $actor);
            $this->fail('current-month payroll was paid');
        } catch (\RuntimeException) {
            $this->assertSame('draft', $run->fresh()->status);
            $this->assertSame(0, FinanceTransaction::count());
        }
    }

    public function test_mark_paid_recomputes_from_items_in_one_transaction(): void
    {
        $actor = User::factory()->create(['business_id' => 1]);
        $staff = User::factory()->create(['business_id' => 1]);
        $account = FinanceAccount::create(['business_id' => 1, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        // Stored total and item net are both stale/wrong on purpose.
        $run = PayrollRun::create([
            'business_id' => 1, 'month' => now('Asia/Dhaka')->subMonth()->format('Y-m'),
            'status' => 'draft', 'total' => 1,
        ]);
        PayrollItem::create([
            'run_id' => $run->id, 'user_id' => $staff->id, 'basic' => 10000,
            'working_days' => 26, 'absent_days' => 2, 'absent_cut' => 1000,
            'advance_cut' => 500, 'other_adjust' => 200, 'net' => 0,
        ]);

        $paid = app(PayrollService::class)->markPaid($run, $account->id, $actor);

        $this->assertSame('paid', $paid->status);
        $this->assertSame(8700.0, (float) $paid->total);
        $this->assertSame(8700.0, (float) $run->items()->first()->net);
        $txn = FinanceTransaction::sole();
        $this->assertSame(8700.0, (float) $txn->amount);
        $this->assertSame($txn->id, (int) $paid->finance_transaction_id);

        // Second pay: refused, no second expense.
        try {
            app(PayrollService::class)->markPaid($run, $account->id, $actor);
            $this->fail('payroll was paid twice');
        } catch (\RuntimeException) {
            $this->assertSame(1, FinanceTransaction::count());
        }
    }

    // 10 + 12 -----------------------------------------------------------
    public function test_debit_respects_holds_and_credit_never_forgives_negative(): void
    {
        $settings = app(SettingsService::class);
        $settings->set('autocall.rate', 1.0);
        $pbx = app(PbxSettings::class);
        $balance = app(CallBalanceService::class);

        // Legacy global balance must not leak into any shop (12).
        $settings->set('autocall.balance', 999.0);
        $this->assertSame(0.0, $pbx->balance(2));

        $pbx->setBalance(1, 100.0);
        $log = CallLog::create([
            'business_id' => 1, 'phone' => '01712345678', 'direction' => 'out',
            'source' => 'manual', 'state' => 'calling', 'outcome' => 'pending',
        ]);
        CallBalanceHold::create([
            'business_id' => 1, 'call_log_id' => $log->id, 'amount' => 80,
            'seconds' => 4800, 'state' => 'held', 'held_at' => now(),
        ]);

        // Only the un-held 20 taka may be debited (10).
        $this->assertSame(20, $balance->debitMinutes(1, 50));
        $this->assertSame(80.0, $pbx->balance(1));
        $this->assertSame(0, $balance->debitMinutes(1, 10));
        $this->assertSame(80.0, $pbx->balance(1));

        // Credit stacks on the raw (negative) balance (10).
        $pbx->setBalance(1, -50.0);
        $balance->creditMinutes(1, 100);
        $this->assertSame(50.0, $pbx->balance(1));
        $pbx->setBalance(1, -20.0);
        $this->assertSame(15.0, $balance->creditAmount(1, 35.0));
        $this->assertSame(15.0, $pbx->balance(1));
    }

    // 11 ----------------------------------------------------------------
    public function test_minute_packs_floor_and_credit_is_amount_paid(): void
    {
        app(SettingsService::class)->set('autocall.rate', 6.0);
        CallMinutePack::create(['name' => 'Test pack', 'amount' => 100, 'is_active' => true, 'sort' => 1]);

        $packs = app(CallConfigService::class)->minutePacks();
        $this->assertSame(16, $packs[0]['minutes']); // floor(100/6), not round = 17

        app(PbxSettings::class)->setBalance(1, 0.0);
        app(CallBalanceService::class)->creditAmount(1, 100.0);
        $this->assertSame(100.0, app(PbxSettings::class)->balance(1));
    }

    // 14 ----------------------------------------------------------------
    public function test_purchase_receive_uses_weighted_average_cost(): void
    {
        $product = Product::create([
            'business_id' => 1, 'name' => 'Widget', 'sku' => 'W-1',
            'price' => 300, 'cost' => 100, 'stock_qty' => 10, 'reserved_qty' => 0, 'is_active' => true,
        ]);
        $supplier = Supplier::create(['business_id' => 1, 'name' => 'Supplier']);
        $svc = app(PurchaseService::class);
        $purchase = $svc->createBill(1, ['supplier_id' => $supplier->id, 'date' => now()->toDateString()], [
            ['product_id' => $product->id, 'qty' => 10, 'unit_cost' => 200],
        ], null);
        $item = $purchase->items()->firstOrFail();
        $svc->receive($purchase, [$item->id => ['received' => 10, 'damaged' => 0]], null);

        $fresh = $product->fresh();
        $this->assertSame(20, (int) $fresh->stock_qty);
        $this->assertSame(150.0, (float) $fresh->cost); // (10x100 + 10x200) / 20

        // Quick stock onto an empty product takes the purchase cost.
        $empty = Product::create([
            'business_id' => 1, 'name' => 'Gadget', 'sku' => 'G-1',
            'price' => 200, 'cost' => 999, 'stock_qty' => 0, 'reserved_qty' => 0, 'is_active' => true,
        ]);
        $svc->createQuickStock(1, ['date' => now()->toDateString()], [
            ['product_id' => $empty->id, 'qty' => 5, 'unit_cost' => 80],
        ], null);
        $this->assertSame(5, (int) $empty->fresh()->stock_qty);
        $this->assertSame(80.0, (float) $empty->fresh()->cost);
    }

    // 19 + 20 -----------------------------------------------------------
    public function test_expired_wallet_cannot_afford_or_be_deducted(): void
    {
        BusinessWallet::create([
            'business_id' => 1, 'balance' => 50, 'status' => 'active',
            'cycle_start' => now()->subDays(40), 'cycle_end' => now()->subDay(),
            'pack_snapshot' => ['validity_type' => 'monthly'],
        ]);
        $tokens = app(TokenService::class);
        $this->assertFalse($tokens->canAfford(1));
        $this->assertTrue($tokens->blocked(1));

        $order = Order::create([
            'business_id' => 1, 'invoice_no' => 'C-EXP-1',
            'customer_name' => 'Buyer', 'customer_phone' => '01700000000',
        ]);
        try {
            $tokens->deductForOrder($order);
            $this->fail('expired points were deducted');
        } catch (\App\Exceptions\InsufficientTokensException) {
            $this->assertSame(50, $tokens->balance(1));
            $this->assertSame(0, TokenLedger::where('kind', 'deduct')->count());
        }
    }

    public function test_deduct_for_order_is_idempotent(): void
    {
        BusinessWallet::create(['business_id' => 1, 'balance' => 10, 'status' => 'active']);
        $order = Order::create([
            'business_id' => 1, 'invoice_no' => 'C-IDEM-1',
            'customer_name' => 'Buyer', 'customer_phone' => '01700000000',
        ]);
        $tokens = app(TokenService::class);
        $tokens->deductForOrder($order);
        $tokens->deductForOrder($order);
        $tokens->deductForOrder($order->fresh());

        $this->assertSame(9, $tokens->balance(1));
        $this->assertSame(1, TokenLedger::where('idempotency_key', 'deduct:order:'.$order->id)->count());
    }
}
