<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\FinanceAdSpendSnapshot;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SmsWalletLedger;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FinanceReportingService;
use App\Services\FinanceService;
use App\Services\InventoryValuationService;
use App\Services\OrderService;
use App\Services\PayrollService;
use App\Services\PosService;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\SettlementService;
use App\Services\StockService;
use App\Support\DecimalMoney;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Step 4.3: Full-Month End-to-End Reconciliation Proof + Property & Precision Invariants.
 * Runs an entire month of real shop operations and proves every balance, cash flow equation,
 * P&L line, inventory valuation, receivable, payable, and UI surface agrees to the exact paisa.
 */
class FinanceStep4ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private FinanceAccount $cash;

    private FinanceAccount $bkash;

    private FinanceAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-05 06:00:00', 'UTC')); // 12:00 Asia/Dhaka

        $this->biz = Business::create(['name' => 'Reconcile Shop', 'public_id' => 'rec-shop', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 500, 'status' => 'active', 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'rec-shop-'.uniqid(), 'status' => 'published']);
        foreach ([['FB', 'Facebook'], ['WEB', 'Website'], ['POS', 'POS']] as $i => [$c, $l]) {
            OrderSource::create(['business_id' => $this->biz->id, 'code' => $c, 'label' => $l, 'is_visible' => true, 'sort' => $i]);
        }
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => true, 'role' => 'admin',
            'finance_access' => 'full', 'email_verified_at' => now(),
        ]);

        app(FinanceService::class)->ensureCategories($this->biz->id);
        $this->cash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 10000, 'active' => true, 'sort' => 0]);
        $this->bkash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'bKash', 'type' => 'mobile', 'opening_balance' => 5000, 'active' => true, 'sort' => 1]);
        $this->bank = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Bank', 'type' => 'bank', 'opening_balance' => 50000, 'active' => true, 'sort' => 2]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_full_month_end_to_end_reconciliation_across_all_modules_and_surfaces(): void
    {
        $fin = app(FinanceService::class);
        $reporting = app(FinanceReportingService::class);
        $orders = app(OrderService::class);
        $pos = app(PosService::class);
        $purchases = app(PurchaseService::class);
        $settle = app(SettlementService::class);
        $settings = app(SettingsService::class);

        $settings->set('finance.'.$this->biz->id.'.sms_pnl_from', '2026-12-01', $this->owner->id);
        $settings->set('finance.'.$this->biz->id.'.damage_pnl_from', '2026-12-01', $this->owner->id);
        $settings->set('meta_ads.'.$this->biz->id.'.finance_sync', true, $this->owner->id);
        $settings->set('meta_ads.'.$this->biz->id.'.usd_rate', 120, $this->owner->id);

        // Products: Simple Panjabi (10 @ 400) + Variant Polo (L: 5 @ 300, M: 5 @ 250) + Combo (excluded)
        $panjabi = Product::create(['business_id' => $this->biz->id, 'name' => 'Panjabi', 'sku' => 'PNJ-1', 'price' => 1000, 'cost' => 400, 'stock_qty' => 10, 'is_active' => true]);
        $polo = Product::create(['business_id' => $this->biz->id, 'name' => 'Polo', 'sku' => 'POL-1', 'price' => 600, 'cost' => 250, 'stock_qty' => 0, 'is_active' => true]);
        $vL = ProductVariant::create(['business_id' => $this->biz->id, 'product_id' => $polo->id, 'name' => 'L', 'sku' => 'POL-L', 'price' => 600, 'cost' => 300, 'stock_qty' => 5]);
        ProductVariant::create(['business_id' => $this->biz->id, 'product_id' => $polo->id, 'name' => 'M', 'sku' => 'POL-M', 'price' => 600, 'cost' => 250, 'stock_qty' => 5]);
        Product::create(['business_id' => $this->biz->id, 'name' => 'Bundle', 'sku' => 'CMB-1', 'price' => 1500, 'cost' => 999, 'stock_qty' => 4, 'type' => 'combo', 'is_active' => true]);

        $cm = CourierMethod::create([
            'business_id' => $this->biz->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['api_key' => 'k', 'secret_key' => 's'],
        ]);

        // 1. Courier order #1 with 200 advance (bKash), Delivered -> COD 860, courier charge 60, expected net 800 (settled via upload to Bank)
        $o1 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'REC-O1', 'customer_name' => 'A', 'customer_phone' => '01711111111',
            'district' => 'Dhaka', 'status' => 'Processing', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 1000, 'delivery_charge' => 60, 'advance' => 200, 'grand_total' => 1060,
        ]);
        $o1->items()->create(['product_id' => $panjabi->id, 'name' => 'Panjabi', 'sku' => 'PNJ-1', 'qty' => 1, 'price' => 1000, 'cost' => 400]);
        $fin->syncOrderAdvance($o1, $this->owner); // bKash +200
        $orders->changeStatus($o1, 'Delivered', $this->owner);
        $settle->matchUpload($this->biz->id, [['invoice' => 'REC-O1', 'paid_amount' => 800]], true, $this->owner, 'upload', 'Deposit: Bank'); // Bank +800

        // 2. Courier order #2 Delivered -> COD 1060, charge 60, expected 1000 -> Steadfast API Unpaid then Paid to Bank!
        $o2 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'REC-O2', 'customer_name' => 'B', 'customer_phone' => '01722222222',
            'district' => 'Dhaka', 'status' => 'Processing', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 1000, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1060,
        ]);
        $o2->items()->create(['product_id' => $panjabi->id, 'name' => 'Panjabi', 'sku' => 'PNJ-1', 'qty' => 1, 'price' => 1000, 'cost' => 400]);
        $orders->changeStatus($o2, 'Delivered', $this->owner);
        $sfPulls = 0;
        Http::fake([
            '*/payments/SF-P1*' => fn () => Http::response(['consignments' => [['invoice' => 'REC-O2', 'paid_amount' => 1000]]]),
            '*/payments*' => function () use (&$sfPulls) {
                $sfPulls++;
                if ($sfPulls === 1) {
                    return Http::response(['data' => [['payment_id' => 'SF-P1', 'status_label' => 'Unpaid', 'amount' => 1000, 'method' => 'Bank', 'paid_at' => null]]]);
                }

                return Http::response(['data' => [['payment_id' => 'SF-P1', 'status_label' => 'Paid', 'amount' => 1000, 'method' => 'Bank', 'paid_at' => '2026-12-08 10:00:00']]]);
            },
        ]);
        $settle->pullSettlements($cm, $this->owner); // Unpaid -> 0
        $settle->pullSettlements($cm, $this->owner); // Paid -> Bank +1000

        // 3. Courier order #3 Delivered (unsettled, older than 7d -> tests staleUnsettledPayouts SQL & courier receivable = 540!)
        $o3 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'REC-O3', 'customer_name' => 'C', 'customer_phone' => '01733333333',
            'district' => 'Dhaka', 'status' => 'Processing', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 600, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 660,
        ]);
        $o3->items()->create(['product_id' => $polo->id, 'variant_id' => $vL->id, 'name' => 'Polo', 'sku' => 'POL-L', 'qty' => 1, 'price' => 600, 'cost' => 0]); // Variant cost = 300!
        $orders->changeStatus($o3, 'Delivered', $this->owner); // Delivered Dec 5 -> expected net 600

        // 4. RTO Returned courier order (RTO loss = 60)
        $oRto = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'REC-RTO', 'customer_name' => 'R', 'customer_phone' => '01744444444',
            'district' => 'Dhaka', 'status' => 'Shipped', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 1000, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1060,
        ]);
        $orders->changeStatus($oRto, 'Returned', $this->owner);

        // 5. POS Split + Due + Later Due Collection + Return (1 restocked, 1 defective non-restocked)
        // Dec 10: Buy 3 Panjabi (3000): Cash 1000 + bKash 1000, Due 1000
        Carbon::setTestNow(Carbon::parse('2026-12-10 06:00:00', 'UTC'));
        $posOrder = $pos->createSale($this->biz->id, [['product_id' => $panjabi->id, 'qty' => 3]], 0, [
            ['method' => 'Cash', 'amount' => 1000],
            ['method' => 'bKash', 'amount' => 1000],
        ], 0, 'POS Buyer', '01755555555', $this->owner);
        // Dec 14: Collect 600 of 1000 due via Bank (leaves 400 POS due)
        Carbon::setTestNow(Carbon::parse('2026-12-14 06:00:00', 'UTC'));
        $pos->collectDue($posOrder->fresh(), [['method' => 'Bank', 'amount' => 600]], $this->owner);
        // Dec 15: Return 1 defective unit (non-restocked -> loss = 400 cost; reduces due 400 + refunds 600 Cash!)
        Carbon::setTestNow(Carbon::parse('2026-12-15 06:00:00', 'UTC'));
        $posItem = $posOrder->fresh()->items->first();
        $pos->returnOrExchange($posOrder->fresh(), [
            ['order_item_id' => $posItem->id, 'qty' => 1, 'restock' => false],
        ], 'Torn', 'Cash', [], 0, [], $this->owner);

        // 6. Purchase bill (5 * 400 = 2000), receive 4 good + 1 damaged (payable -> 1600), pay 1000 from Bank -> supplier due 600
        $sup = Supplier::create(['business_id' => $this->biz->id, 'name' => 'Tex Co', 'phone' => '01766666666']);
        $bill = $purchases->createBill($this->biz->id, ['supplier_id' => $sup->id, 'date' => '2026-12-15'], [
            ['product_id' => $panjabi->id, 'qty' => 5, 'unit_cost' => 400],
        ], $this->owner);
        $purchases->receive($bill, [$bill->items->first()->id => ['received' => 4, 'damaged' => 1]], $this->owner);
        $purchases->payPurchase($this->biz->id, $bill->fresh(), 1000, $this->bank->id, '2026-12-15', 'Partial', $this->owner);

        // 7. Stock damage (1 Panjabi @ 400 = 400)
        app(StockService::class)->damage($panjabi->fresh(), 1, 'Water damage', $this->owner);

        // 8. Ads: Meta synced snapshot 1200 BDT + manual Meta 500 Cash -> total Ads = 1200 (never 1700!)
        FinanceAdSpendSnapshot::create([
            'business_id' => $this->biz->id, 'platform' => 'meta', 'spend_date' => '2026-12-12',
            'usd_amount' => 10, 'fx_rate_bdt' => 120, 'bdt_amount' => 1200.00,
        ]);
        $adCat = FinanceCategory::where('business_id', $this->biz->id)->where('system_key', 'ads')->firstOrFail();
        $fin->post($this->biz->id, ['account_id' => $this->cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 500, 'category_id' => $adCat->id, 'note' => 'Meta card', 'txn_date' => '2026-12-12'], $this->owner);

        // 9. SMS cost: 250 capture - 50 refund = 200
        SmsWalletLedger::create(['business_id' => $this->biz->id, 'type' => 'capture', 'amount_paisa' => 25000, 'balance_after_paisa' => 0, 'reference_type' => 'sms', 'reference_id' => '1', 'idempotency_key' => 'rec-sms-1', 'created_at' => Carbon::parse('2026-12-13 06:00:00', 'UTC')]);
        SmsWalletLedger::create(['business_id' => $this->biz->id, 'type' => 'refund', 'amount_paisa' => 5000, 'balance_after_paisa' => 0, 'reference_type' => 'sms', 'reference_id' => '1', 'idempotency_key' => 'rec-sms-2', 'created_at' => Carbon::parse('2026-12-13 07:00:00', 'UTC')]);

        // 10. Payroll paid 12,000 from Bank (for completed Nov 2026)
        User::factory()->create(['business_id' => $this->biz->id, 'is_owner' => false, 'role' => 'staff', 'staff_active' => true, 'monthly_salary' => 12000, 'email_verified_at' => now()]);
        $pr = app(PayrollService::class);
        $run = $pr->buildRun($this->biz->id, '2026-11');
        $run->items()->first()->update(['absent_days' => 0, 'absent_cut' => 0, 'net' => 12000]);
        $pr->refreshTotal($run);
        $pr->markPaid($run->fresh(), $this->bank->id, $this->owner);

        // 11. Internal transfer Cash -> Bank 2000 + Manual expense 300 voided in the middle
        $fin->transfer($this->biz->id, $this->cash->id, $this->bank->id, 2000, 'Deposit', $this->owner, '2026-12-16');
        $pkgCat = FinanceCategory::where('business_id', $this->biz->id)->where('system_key', 'packaging')->firstOrFail();
        $voidMe = $fin->post($this->biz->id, ['account_id' => $this->cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 300, 'category_id' => $pkgCat->id, 'note' => 'Mistake', 'txn_date' => '2026-12-16'], $this->owner);
        $fin->void($voidMe, $this->owner);

        // 12. Close Nov 2026 & Daily Closing on Cash
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC'));
        $this->actingAs($this->owner)->post('/finance/close-month')->assertRedirect();

        // ================= EXACT RECONCILIATION ASSERTIONS =================
        // Expected account balances:
        // Cash:  10000 + 1000(POS) - 600(POS refund) - 500(Ad) - 2000(xfer) - 300 + 300(void) = 7900.00
        // bKash:  5000 + 200(O1 adv) + 1000(POS) = 6200.00
        // Bank:  50000 + 800(O1 upload) + 1000(O2 API) + 600(POS due) - 1000(Purchase) - 12000(Payroll) + 2000(xfer) = 41400.00
        $this->assertSame('7900.00', $this->cash->fresh()->balanceExact());
        $this->assertSame('6200.00', $this->bkash->fresh()->balanceExact());
        $this->assertSame('41400.00', $this->bank->fresh()->balanceExact());

        $cashPos = $reporting->cashPosition($this->biz->id);
        $this->assertSame('55500.00', $cashPos['total_active']);

        // Every account satisfies Opening + TotalIn - TotalOut === Closing
        foreach ([$this->cash, $this->bkash, $this->bank] as $acc) {
            $cf = $reporting->cashFlowSummary($this->biz->id, $acc->id);
            $recomputed = DecimalMoney::sub(DecimalMoney::add($cf['opening'], $cf['total_in'], 2), $cf['total_out'], 2);
            $this->assertSame($cf['closing'], $recomputed);
            $this->assertSame($acc->fresh()->balanceExact(), $cf['closing']);
        }

        // P&L exact numbers for Dec 2026:
        // Revenue: O1(1060) + O2(1060) + O3(660) + POS(2000 after 1 returned) = 4780.00
        // COGS: O1(400) + O2(400) + O3(300 variant!) + POS(2*400=800) = 1900.00
        // Gross profit: 4780 - 1900 = 2880.00
        // Courier charges: O1(60) + O2(60) + O3(60) = 180.00; RTO loss: oRto(60) = 60.00
        // Contribution margin: 2880 - 180 - 60 = 2640.00
        // OpEx: Ads(1200) + Salary(12000) + SMS(200) + Damage(400 stock + 400 POS non-restock = 800) = 14200.00
        // Net Profit: 2640 - 14200 = -11560.00
        $pnl = $reporting->profitAndLoss($this->biz->id, Carbon::parse('2026-12-01', 'Asia/Dhaka'), Carbon::parse('2026-12-31', 'Asia/Dhaka'));
        $this->assertSame('4780.00', $pnl['revenue']);
        $this->assertSame('1900.00', $pnl['cogs']);
        $this->assertSame('2880.00', $pnl['gross_profit']);
        $this->assertSame('180.00', $pnl['courier_charges']);
        $this->assertSame('60.00', $pnl['rto_loss']);
        $this->assertSame('2640.00', $pnl['contribution_margin']);
        $this->assertSame('1200.00', $pnl['operating_expenses_by_category']['ads']);
        $this->assertSame('12000.00', $pnl['operating_expenses_by_category']['salary']);
        $this->assertSame('200.00', $pnl['operating_expenses_by_category']['sms']);
        $this->assertSame('800.00', $pnl['operating_expenses_by_category']['damage']);
        $this->assertSame('14200.00', $pnl['total_operating_expenses']);
        $this->assertSame('-11560.00', $pnl['net_profit']);

        // Balance sheet snapshot:
        // Inventory: Panjabi (10 - 2 courier - 3 POS + 4 purch - 1 dmg = 8 @ 400 = 3200)
        //          + Polo variants (L: 4*300 = 1200, M: 5*250 = 1250 -> 2450) = 5650.00 (combo excluded!)
        // Courier receivable: O3 expected net = 600.00 (stale > 7d on Dec 20!)
        // Supplier payable: 600.00; POS dues: 0.00 (400 due offset by 1000 return)
        $snap = $reporting->balanceSheetSnap($this->biz->id);
        $this->assertSame('5650.00', $snap['inventory_valuation']);
        $this->assertSame('600.00', $snap['courier_receivable']);
        $this->assertSame('600.00', $snap['supplier_payables']);
        $this->assertSame('0.00', $snap['pos_dues']);

        // Q3-003 SQL stale payouts matches O3 (delivered Dec 5, today Dec 20 -> 15d > 7d, 600.00 owed)
        $stale = $reporting->staleUnsettledPayouts($this->biz->id, 7);
        $this->assertSame(1, $stale['count']);
        $this->assertSame('600.00', $stale['amount']);

        // Dashboard props agree 100% with FinanceReportingService!
        $dash = $this->actingAs($this->owner)->get('/finance?period=month')->assertOk()->viewData('page')['props'];
        $this->assertEquals(55500.0, (float) $dash['totalCash']);
        $this->assertEquals(4780.0, (float) $dash['figures']['sales']);
        $this->assertEquals(-11560.0, (float) $dash['figures']['profit']);
        $this->assertEquals(5650.0, (float) $dash['inventoryValue']);
        $this->assertEquals(600.0, (float) $dash['supplierDue']);
        $this->assertSame(1, $dash['stalePayouts']);
        $this->assertEquals(600.0, (float) $dash['stalePayoutAmount']);

        // Daily closing matches exact expected cash (7900.00)
        $this->actingAs($this->owner)->post('/finance/daily-close', [
            'account_id' => $this->cash->id, 'counted' => 7900,
        ])->assertRedirect()->assertSessionHas('success');

        // ================= PROPERTY-STYLE INVARIANTS =================
        // 1. Global balance invariant: sum(balances) === sum(opening) + sum(all in) - sum(all out)
        $sumOpen = DecimalMoney::sum(FinanceAccount::where('business_id', $this->biz->id)->pluck('opening_balance'), 2);
        $sumIn = DecimalMoney::normalize(FinanceTransaction::where('business_id', $this->biz->id)->where('direction', 'in')->sum('amount'), 2);
        $sumOut = DecimalMoney::normalize(FinanceTransaction::where('business_id', $this->biz->id)->where('direction', 'out')->sum('amount'), 2);
        $this->assertSame($cashPos['total_active'], DecimalMoney::sub(DecimalMoney::add($sumOpen, $sumIn, 2), $sumOut, 2));

        // 2. No duplicate idempotency_key per business
        $dups = DB::table('finance_transactions')
            ->where('business_id', $this->biz->id)
            ->whereNotNull('idempotency_key')
            ->selectRaw('idempotency_key, COUNT(*) as c')
            ->groupBy('idempotency_key')
            ->havingRaw('COUNT(*) > 1')
            ->count();
        $this->assertSame(0, $dups, 'No posting key may ever appear twice');

        // 3. Every voided original + its reversal nets to exactly 0.00
        $voidedOriginals = FinanceTransaction::where('business_id', $this->biz->id)->whereNotNull('voided_at')->get();
        foreach ($voidedOriginals as $orig) {
            $rev = FinanceTransaction::where('reversal_of', $orig->id)->first();
            $this->assertNotNull($rev);
            $origSigned = $orig->direction === 'in' ? (string) $orig->amount : '-'.(string) $orig->amount;
            $revSigned = $rev->direction === 'in' ? (string) $rev->amount : '-'.(string) $rev->amount;
            $this->assertSame('0.00', DecimalMoney::add($origSigned, $revSigned, 2));
        }

        // 4. Precision display invariants (Decision 9)
        $this->assertSame('৳1,001', MoneyFormatter::format('1000.50', ['mode' => MoneyFormatter::MODE_WHOLE, 'locale' => 'en']));
        $this->assertSame('৳1,000.50', MoneyFormatter::format('1000.50', ['mode' => MoneyFormatter::MODE_EXACT, 'locale' => 'en']));
        $this->assertTrue(MoneyFormatter::hasRoundingDifference('1.20', ['0.40', '0.40', '0.40'], MoneyFormatter::MODE_WHOLE));
    }
}
