<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceSyncFailure;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Role;
use App\Models\Storefront;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceStep1LedgerEngineTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private User $entryStaff;

    private Business $otherBiz;

    private User $otherOwner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC')); // 12:00 Asia/Dhaka

        $this->biz = Business::create(['name' => 'Demo Shop', 'public_id' => 'demo-shop', 'status' => 'approved']);
        $this->otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-shop', 'status' => 'approved']);
        foreach ([$this->biz, $this->otherBiz] as $b) {
            BusinessWallet::create(['business_id' => $b->id, 'balance' => 500, 'first_purchase_at' => now()]);
            Storefront::create(['business_id' => $b->id, 'subdomain' => $b->public_id.'-'.uniqid(), 'status' => 'published']);
        }
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => true, 'role' => 'admin',
            'finance_access' => 'full', 'email_verified_at' => now(),
        ]);
        $role = Role::create([
            'business_id' => $this->biz->id, 'name' => 'Cashier Entry', 'slug' => 'cashier-entry',
            'permissions' => ['finance' => ['view' => true, 'edit' => true, 'delete' => true, 'export' => true]],
        ]);
        $this->entryStaff = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => false, 'role' => 'staff',
            'role_id' => $role->id, 'finance_access' => 'entry', 'email_verified_at' => now(),
        ]);
        $this->otherOwner = User::factory()->create([
            'business_id' => $this->otherBiz->id, 'is_owner' => true, 'role' => 'admin',
            'finance_access' => 'full', 'email_verified_at' => now(),
        ]);
        $this->admin = User::factory()->platformAdmin()->create(['email_verified_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedAccounts(): array
    {
        $fin = app(FinanceService::class);
        $fin->ensureCategories($this->biz->id);
        $cash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Shop Cash Drawer', 'type' => 'cash', 'opening_balance' => 10000, 'active' => true, 'sort' => 0]);
        $bank = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Business Bank', 'type' => 'bank', 'opening_balance' => 20000, 'active' => true, 'sort' => 1]);

        return [$cash, $bank];
    }

    public function test_p0_1_and_p0_2_account_balance_and_cashflow_running_balance_with_voids_and_transfers(): void
    {
        [$cash, $bank] = $this->seedAccounts();
        $fin = app(FinanceService::class);

        $t1 = $fin->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'in', 'type' => 'income', 'amount' => 5000, 'txn_date' => '2026-12-01'], $this->owner);
        $t2 = $fin->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 2000, 'txn_date' => '2026-12-02'], $this->owner);
        $t3 = $fin->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'in', 'type' => 'income', 'amount' => 3000, 'txn_date' => '2026-12-03'], $this->owner);

        // Void row in the middle (t2)
        $fin->void($t2, $this->owner);

        // P0-1: FinanceAccount::balance() must match FinanceService::accountBalance() exactly (10000 + 5000 - 2000 + 3000 + 2000 = 18000)
        $this->assertEquals(18000.00, $fin->accountBalance($cash->fresh()));
        $this->assertEquals(18000.00, $cash->fresh()->balance());

        // P0-2: Running balance on cashflow must NOT corrupt earlier rows after voiding t2
        $props = $this->actingAs($this->owner)->get('/finance/cash-flow?account='.$cash->id)->assertOk()->viewData('page')['props'];
        $byId = collect($props['list'])->keyBy('id');

        $rev = FinanceTransaction::where('reversal_of', $t2->id)->firstOrFail();
        $this->assertEquals(15000.00, $byId[$t1->id]['running'], 'Row 1 running balance must stay 15000');
        $this->assertEquals(13000.00, $byId[$t2->id]['running'], 'Row 2 running balance at time of posting was 13000');
        $this->assertEquals(16000.00, $byId[$t3->id]['running'], 'Row 3 running balance at time of posting was 16000');
        $this->assertEquals(18000.00, $byId[$rev->id]['running'], 'Reversal row restores running balance to 18000');

        // Voiding a transfer pair nets to zero on both accounts
        $fin->transfer($this->biz->id, $cash->id, $bank->id, 4000, 'Bank move', $this->owner, '2026-12-05', 'transfer');
        $this->assertEquals(14000.00, $cash->fresh()->balance());
        $this->assertEquals(24000.00, $bank->fresh()->balance());

        $trOut = FinanceTransaction::where('business_id', $this->biz->id)->where('type', 'transfer')->where('direction', 'out')->firstOrFail();
        $fin->void($trOut, $this->owner);
        $this->assertEquals(18000.00, $cash->fresh()->balance());
        $this->assertEquals(20000.00, $bank->fresh()->balance());
    }

    public function test_p0_3_two_sided_movements_never_create_or_destroy_money_and_validation_is_strict(): void
    {
        [$cash, $bank] = $this->seedAccounts();
        $bank->update(['active' => false]);

        // Deposit with same account or omitted to_account_id MUST be refused (no free money!)
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'deposit', 'amount' => 5000, 'account_id' => $cash->id, 'to_account_id' => $cash->id, 'txn_date' => '2026-12-20',
        ])->assertSessionHas('error');
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'deposit', 'amount' => 5000, 'account_id' => $cash->id, 'txn_date' => '2026-12-20',
        ])->assertSessionHas('error');

        // Withdrawal with same account or omitted to_account_id MUST be refused (no money destroyed!)
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'withdrawal', 'amount' => 5000, 'account_id' => $cash->id, 'to_account_id' => $cash->id, 'txn_date' => '2026-12-20',
        ])->assertSessionHas('error');
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'withdrawal', 'amount' => 5000, 'account_id' => $cash->id, 'txn_date' => '2026-12-20',
        ])->assertSessionHas('error');

        // Transfer to inactive account MUST be refused
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'transfer', 'amount' => 500, 'account_id' => $cash->id, 'to_account_id' => $bank->id, 'txn_date' => '2026-12-20',
        ])->assertSessionHas('error');

        $this->assertSame(0, FinanceTransaction::count());
        $this->assertEquals(10000.00, $cash->fresh()->balance());

        // Decimal manual entry + idempotency key deduplication
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'expense', 'amount' => '125.75', 'account_id' => $cash->id, 'txn_date' => '2026-12-20', 'idempotency_key' => 'manual-dedup-1',
        ])->assertSessionHas('success');
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'expense', 'amount' => '125.75', 'account_id' => $cash->id, 'txn_date' => '2026-12-20', 'idempotency_key' => 'manual-dedup-1',
        ])->assertSessionHas('success');

        $this->assertSame(1, FinanceTransaction::count());
        $this->assertEquals(9874.25, $cash->fresh()->balance());
    }

    public function test_p0_4_and_1_4_void_locks_row_enforces_month_lock_and_protects_system_sources(): void
    {
        [$cash] = $this->seedAccounts();
        $fin = app(FinanceService::class);

        $manual = $fin->post($this->biz->id, [
            'account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 500, 'txn_date' => '2026-12-10',
        ], $this->owner);

        // Stale copy simulating concurrent second void request
        $staleCopy = FinanceTransaction::findOrFail($manual->id);
        $fin->void($manual, $this->owner);
        $fin->void($staleCopy, $this->owner); // MUST NOT create a second reversal!

        $this->assertSame(1, FinanceTransaction::where('reversal_of', $manual->id)->count());
        $this->assertEquals(10000.00, $cash->fresh()->balance());

        // Month lock MUST be enforced inside FinanceService::void() directly
        $novEntry = $fin->post($this->biz->id, [
            'account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 300, 'txn_date' => '2026-11-15',
        ], $this->owner);
        app(SettingsService::class)->set('finance.'.$this->biz->id.'.closed_through', '2026-11', $this->owner->id);

        $thrown = false;
        try {
            $fin->void($novEntry, $this->owner);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'FinanceService::void() must enforce monthLocked()');
        $this->assertNull($novEntry->fresh()->voided_at);

        // System sources cannot be manually voided or edited
        foreach (['order', 'payroll', 'purchase', 'courier', 'pos', 'ads', 'sms', 'warranty', 'damage'] as $src) {
            $sysTxn = $fin->post($this->biz->id, [
                'account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense',
                'amount' => 100, 'source' => $src, 'ref_type' => $src, 'ref_id' => 99, 'txn_date' => '2026-12-15',
            ], $this->owner);

            $this->actingAs($this->owner)->post("/finance/transactions/{$sysTxn->id}/void")->assertSessionHas('error');
            $this->actingAs($this->owner)->patch("/finance/transactions/{$sysTxn->id}", [
                'amount' => 200, 'txn_date' => '2026-12-15',
            ])->assertSessionHas('error');
            $this->assertNull($sysTxn->fresh()->voided_at);
            $this->assertEquals(100.00, (float) $sysTxn->fresh()->amount);
        }
    }

    public function test_1_6_account_deletion_bank_details_and_opening_balance_month_lock(): void
    {
        [$cash, $bank] = $this->seedAccounts();
        $fin = app(FinanceService::class);

        // Create account with bank details and decimal opening balance
        $this->actingAs($this->owner)->post('/finance/accounts', [
            'name' => 'DBBL Current', 'type' => 'bank', 'opening_balance' => '1250.50',
            'bank_name' => 'Dutch-Bangla Bank', 'account_number' => '101-222-333',
            'branch_name' => 'Mirpur 10', 'routing_number' => '090261234', 'note' => 'Main settlement bank',
        ])->assertSessionHas('success');

        $dbbl = FinanceAccount::where('business_id', $this->biz->id)->where('name', 'DBBL Current')->firstOrFail();
        $this->assertSame('Dutch-Bangla Bank', $dbbl->bank_name);
        $this->assertSame('101-222-333', $dbbl->account_number);
        $this->assertEquals(1250.50, (float) $dbbl->opening_balance);

        // Opening balance editable when no month is closed
        $this->actingAs($this->owner)->patch("/finance/accounts/{$dbbl->id}", [
            'name' => 'DBBL Current', 'type' => 'bank', 'opening_balance' => '2000.25',
        ])->assertSessionHas('success');
        $this->assertEquals(2000.25, (float) $dbbl->fresh()->opening_balance);

        // Unused account CAN be deleted
        $this->actingAs($this->owner)->delete("/finance/accounts/{$dbbl->id}")->assertSessionHas('success');
        $this->assertNull(FinanceAccount::find($dbbl->id));

        // Account with ANY transaction (even voided) CANNOT be deleted
        $txn = $fin->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 100, 'txn_date' => '2026-12-10'], $this->owner);
        $fin->void($txn, $this->owner);
        $this->actingAs($this->owner)->delete("/finance/accounts/{$cash->id}")->assertSessionHas('error');
        $this->assertNotNull(FinanceAccount::find($cash->id));

        // Cross-tenant delete refused 404
        $this->actingAs($this->otherOwner)->delete("/finance/accounts/{$bank->id}")->assertNotFound();

        // Once a month is closed, opening_balance cannot be changed
        app(SettingsService::class)->set('finance.'.$this->biz->id.'.closed_through', '2026-11', $this->owner->id);
        $this->actingAs($this->owner)->patch("/finance/accounts/{$bank->id}", [
            'name' => 'Business Bank', 'type' => 'bank', 'opening_balance' => '99999',
        ])->assertSessionHas('error');
        $this->assertEquals(20000.00, (float) $bank->fresh()->opening_balance);
    }

    public function test_1_7_entry_only_staff_cannot_see_balances_totals_or_manage_accounts_and_closings(): void
    {
        [$cash, $bank] = $this->seedAccounts();
        $fin = app(FinanceService::class);
        $fin->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 1500, 'txn_date' => '2026-12-20'], $this->owner);

        // Dashboard props leak zero balances/figures
        $dash = $this->actingAs($this->entryStaff)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertFalse($dash['canSee']);
        $this->assertArrayNotHasKey('totalCash', $dash);
        $this->assertArrayNotHasKey('figures', $dash);
        $this->assertNull($dash['accounts'][0]['balance']);

        // Income & Expense props hide totals & category breakdown
        $ie = $this->actingAs($this->entryStaff)->get('/finance/income-expense')->assertOk()->viewData('page')['props'];
        $this->assertFalse($ie['canSee']);
        $this->assertNull($ie['totalIncome']);
        $this->assertNull($ie['totalExpense']);
        $this->assertNull($ie['listTotal']);
        $this->assertSame([], $ie['byCategory']);

        // Cash Flow props hide 7-day totals & running balance
        $cf = $this->actingAs($this->entryStaff)->get('/finance/cash-flow?account='.$cash->id)->assertOk()->viewData('page')['props'];
        $this->assertFalse($cf['canSee']);
        $this->assertSame([], $cf['days']);
        $this->assertArrayNotHasKey('running', $cf['list'][0] ?? []);

        // Management/closing/export actions return 403 for entry-only staff
        $this->actingAs($this->entryStaff)->post('/finance/accounts', ['name' => 'Rogue', 'type' => 'cash', 'opening_balance' => 0])->assertForbidden();
        $this->actingAs($this->entryStaff)->patch("/finance/accounts/{$cash->id}", ['name' => 'Hack', 'type' => 'cash'])->assertForbidden();
        $this->actingAs($this->entryStaff)->delete("/finance/accounts/{$bank->id}")->assertForbidden();
        $this->actingAs($this->entryStaff)->post('/finance/close-month')->assertForbidden();
        $this->actingAs($this->entryStaff)->post('/finance/daily-close', ['account_id' => $cash->id, 'counted' => 0])->assertForbidden();
        $this->actingAs($this->entryStaff)->get('/finance/income-expense/export')->assertForbidden();

        // Entry-only staff CAN still record a manual expense
        $this->actingAs($this->entryStaff)->post('/finance/transactions', [
            'kind' => 'expense', 'amount' => 250, 'account_id' => $cash->id, 'txn_date' => '2026-12-20', 'note' => 'Tea & snacks',
        ])->assertSessionHas('success');
        $this->assertSame(2, FinanceTransaction::count());
    }

    public function test_1_8_csv_export_formula_safety_bom_and_precision_preference(): void
    {
        [$cash] = $this->seedAccounts();
        $fin = app(FinanceService::class);
        $fin->post($this->biz->id, [
            'account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => '1250.50', 'note' => '=SUM(A1:A10)', 'txn_date' => '2026-12-20',
        ], $this->owner);

        // Save user precision preference
        $this->actingAs($this->owner)->postJson('/finance/preferences/precision', ['mode' => 'exact'])
            ->assertOk()->assertJson(['mode' => 'exact']);

        $resExact = $this->actingAs($this->owner)->get('/finance/income-expense/export?mode=exact')->assertOk();
        $this->assertStringContainsString('income-expense_exact.csv', (string) $resExact->headers->get('Content-Disposition'));
        $body = $resExact->getContent();
        $this->assertTrue(str_starts_with($body, "\xEF\xBB\xBF"), 'CSV must include UTF-8 BOM');
        $this->assertStringContainsString("'=SUM(A1:A10)", $body);
        $this->assertStringContainsString('-1250.50', $body);

        $resWhole = $this->actingAs($this->owner)->get('/finance/income-expense/export?mode=whole')->assertOk();
        $this->assertStringContainsString('income-expense_whole.csv', (string) $resWhole->headers->get('Content-Disposition'));
        $this->assertStringContainsString('-1251', $resWhole->getContent());
    }

    public function test_p0_9_sync_failure_logged_exposed_and_retried_idempotently(): void
    {
        [$cash] = $this->seedAccounts();
        $fin = app(FinanceService::class);

        // Lock current month 2026-12 so syncOrderAdvance fails with month_locked
        app(SettingsService::class)->set('finance.'.$this->biz->id.'.closed_through', '2026-12', $this->owner->id);

        $order = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'SYNC-1001',
            'customer_name' => 'Amina', 'customer_phone' => '01712345678',
            'customer_address' => 'Mirpur', 'district' => 'Dhaka',
            'status' => 'Processing', 'source' => 'FB',
            'subtotal' => 1500, 'discount' => 0, 'delivery_charge' => 60, 'advance' => 500, 'grand_total' => 1560,
        ]);

        // Must NOT throw (never blocks order save), MUST record a finance_sync_failures row
        $fin->syncOrderAdvance($order, $this->owner);

        $fail = FinanceSyncFailure::where('business_id', $this->biz->id)->unresolved()->first();
        $this->assertNotNull($fail);
        $this->assertSame('order_advance', $fail->event_type);
        $this->assertSame('month_locked', $fail->reason);
        $this->assertStringNotContainsString('01712345678', (string) $fail->error_excerpt);

        // Dashboard exposes syncFailuresCount
        $props = $this->actingAs($this->owner)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $props['syncFailuresCount']);

        // Dry run makes zero writes
        $this->artisan('finance:retry-sync', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(1, FinanceSyncFailure::where('business_id', $this->biz->id)->unresolved()->count());

        // Unlock month and retry -> posts ONCE and resolves failure
        app(SettingsService::class)->set('finance.'.$this->biz->id.'.closed_through', '2026-11', $this->owner->id);
        $this->artisan('finance:retry-sync', ['--business' => $this->biz->id])->assertExitCode(0);

        $this->assertSame(0, FinanceSyncFailure::where('business_id', $this->biz->id)->unresolved()->count());
        $this->assertSame(1, FinanceTransaction::where('business_id', $this->biz->id)->where('type', 'advance')->count());

        // Re-running retry creates zero duplicates
        $this->artisan('finance:retry-sync', ['--business' => $this->biz->id])->assertExitCode(0);
        $this->assertSame(1, FinanceTransaction::where('business_id', $this->biz->id)->where('type', 'advance')->count());
    }

    public function test_1_10_reset_demo_command_refuses_production_and_other_shops_and_resets_demo_only(): void
    {
        [$cash] = $this->seedAccounts();
        $otherCash = FinanceAccount::create(['business_id' => $this->otherBiz->id, 'name' => 'Other Cash', 'type' => 'cash', 'opening_balance' => 7777]);
        app(FinanceService::class)->post($this->biz->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 300, 'txn_date' => '2026-12-20'], $this->owner);

        // 1. Refuses non-Demo Shop business
        $this->artisan('finance:reset-demo', ['--business' => $this->otherBiz->id])->assertExitCode(1);
        $this->assertNotNull(FinanceAccount::find($otherCash->id));

        // 2. Refuses production environment
        config(['app.env' => 'production']);
        $this->artisan('finance:reset-demo', ['--business' => $this->biz->id])->assertExitCode(1);
        $this->assertSame(1, FinanceTransaction::where('business_id', $this->biz->id)->count());
        config(['app.env' => 'testing']);

        // 3. Succeeds for Demo Shop only, leaves Other Shop untouched
        $this->artisan('finance:reset-demo', ['--business' => $this->biz->id])->assertExitCode(0);
        $this->assertSame(0, FinanceTransaction::where('business_id', $this->biz->id)->count());
        $this->assertSame(3, FinanceAccount::where('business_id', $this->biz->id)->count());
        $this->assertEquals(7777.00, (float) $otherCash->fresh()->opening_balance);
    }

    public function test_1_7_three_contexts_platform_admin_and_view_as_seller_and_other_shop_isolation(): void
    {
        [$cash] = $this->seedAccounts();

        // Platform admin without view-as can still load /finance without 500/404
        $this->actingAs($this->admin)->get('/finance')->assertOk();

        // Platform admin in view-as-seller sees full Demo Shop balances and can manage accounts
        $this->actingAs($this->admin)->post("/admin/sellers/{$this->biz->id}/view")->assertRedirect();
        $dash = $this->actingAs($this->admin)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertTrue($dash['canSee']);
        $this->assertEquals(30000.00, (float) $dash['totalCash']);

        // Other shop owner sees zero Demo Shop accounts/transactions
        $otherDash = $this->actingAs($this->otherOwner)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertSame([], $otherDash['accounts']);
        $this->actingAs($this->otherOwner)->post("/finance/transactions", [
            'kind' => 'expense', 'amount' => 50, 'account_id' => $cash->id, 'txn_date' => '2026-12-20',
        ])->assertNotFound();
    }
}
