<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\CourierPayment;
use App\Models\CourierSettlement;
use App\Models\DeletionLog;
use App\Models\FinanceAccount;
use App\Models\FinanceAdSpendSnapshot;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderFinanceSnapshot;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\SmsWalletLedger;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Services\FinanceService;
use App\Services\InventoryValuationService;
use App\Services\MetaAdsService;
use App\Services\OrderService;
use App\Services\PayrollService;
use App\Services\PosService;
use App\Services\PurchaseService;
use App\Services\SettingsService;
use App\Services\SettlementService;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceStep2MoneyFlowTest extends TestCase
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
        Carbon::setTestNow(Carbon::parse('2026-12-10 06:00:00', 'UTC')); // 12:00 Asia/Dhaka

        $this->biz = Business::create(['name' => 'Flow Shop', 'public_id' => 'flow-shop', 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 500, 'status' => 'active', 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $this->biz->id, 'subdomain' => 'flow-shop-'.uniqid(), 'status' => 'published']);
        foreach ([['FB', 'Facebook'], ['WEB', 'Website'], ['POS', 'POS (Counter Sale)']] as $i => [$c, $l]) {
            OrderSource::create(['business_id' => $this->biz->id, 'code' => $c, 'label' => $l, 'is_visible' => true, 'sort' => $i]);
        }
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => true, 'role' => 'admin',
            'finance_access' => 'full', 'monthly_salary' => 15000, 'email_verified_at' => now(),
        ]);

        app(FinanceService::class)->ensureCategories($this->biz->id);
        $this->cash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Shop Cash', 'type' => 'cash', 'opening_balance' => 0, 'active' => true, 'sort' => 0]);
        $this->bkash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'bKash Merchant', 'type' => 'mobile', 'opening_balance' => 0, 'active' => true, 'sort' => 1]);
        $this->bank = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Business Bank', 'type' => 'bank', 'opening_balance' => 0, 'active' => true, 'sort' => 2]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_2_1_pos_split_accounts_incremental_due_collection_closed_month_return_and_courier_exclusion(): void
    {
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Jacket', 'sku' => 'JKT-1', 'price' => 500, 'cost' => 300, 'stock_qty' => 20, 'is_active' => true]);
        $pos = app(PosService::class);
        $fin = app(FinanceService::class);

        // Dec 10: Split sale (2 * 500 = 1000): Cash 400 + bKash 300, Due 300
        $order = $pos->createSale($this->biz->id, [
            ['product_id' => $prod->id, 'qty' => 2],
        ], 0, [
            ['method' => 'Cash', 'amount' => 400],
            ['method' => 'bKash', 'amount' => 300, 'reference' => 'BK-1'],
        ], 0, 'Tarek', '01712345678', $this->owner);

        // Cash gets 400, bKash gets 300, Bank gets 0 (NOT all 700 in bKash!)
        $this->assertEquals(400.00, $this->cash->fresh()->balance());
        $this->assertEquals(300.00, $this->bkash->fresh()->balance());
        $this->assertEquals(0.00, $this->bank->fresh()->balance());

        // POS orders must NEVER enter Courier Ledger manual group
        $ledger = app(SettlementService::class)->ledger($this->biz->id);
        $this->assertEquals(0.00, $ledger['total']['collected']);

        // Dec 15: Collect remaining 300 due via Bank
        Carbon::setTestNow(Carbon::parse('2026-12-15 06:00:00', 'UTC'));
        $pos->collectDue($order->fresh(), [['method' => 'Bank', 'amount' => 300]], $this->owner);

        $this->assertEquals(400.00, $this->cash->fresh()->balance());
        $this->assertEquals(300.00, $this->bkash->fresh()->balance());
        $this->assertEquals(300.00, $this->bank->fresh()->balance());

        // Original Dec 10 entries MUST stay unvoided and dated 2026-12-10; new Bank entry dated 2026-12-15
        $this->assertSame(0, FinanceTransaction::where('business_id', $this->biz->id)->whereNotNull('voided_at')->count());
        $bankTxn = FinanceTransaction::where('account_id', $this->bank->id)->where('direction', 'in')->firstOrFail();
        $this->assertSame('2026-12-15', $bankTxn->txn_date->toDateString());

        // Close December 2026, then return 1 defective unit (restock = false) in January 2027
        app(SettingsService::class)->set('finance.'.$this->biz->id.'.closed_through', '2026-12', $this->owner->id);
        Carbon::setTestNow(Carbon::parse('2027-01-05 06:00:00', 'UTC'));

        $decOrderItem = $order->fresh()->items->first();
        $pos->returnOrExchange($order->fresh(), [
            ['order_item_id' => $decOrderItem->id, 'qty' => 1, 'restock' => false],
        ], 'Defective zip', 'Cash', [], 0, [], $this->owner);

        // Closed-month order totals MUST NOT be retroactively mutated!
        $this->assertEquals(1000.00, (float) $order->fresh()->grand_total);
        // Refund posted in open Jan period (Cash 400 - 500 = -100)
        $this->assertEquals(-100.00, $this->cash->fresh()->balance());
        // Open Jan P&L accounts for the return refund and non-restocked defective unit loss (300)
        $janFigures = $fin->figures($this->biz->id, Carbon::parse('2027-01-01', 'Asia/Dhaka'), Carbon::parse('2027-01-31', 'Asia/Dhaka'));
        $this->assertEquals(300.00, (float) ($janFigures['damageLoss'] ?? 0));
    }

    public function test_2_2_courier_upload_no_double_post_snapshot_and_hand_delivery_zero_cost(): void
    {
        $fin = app(FinanceService::class);
        $settle = app(SettlementService::class);

        $cm = CourierMethod::create([
            'business_id' => $this->biz->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
        ]);

        // Courier order delivered when rate is 60
        $cOrder = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'CUR-1001',
            'customer_name' => 'Hasan', 'customer_phone' => '01711111111',
            'customer_address' => 'Mirpur', 'district' => 'Dhaka',
            'status' => 'Processing', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 1000, 'discount' => 0, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1060,
        ]);
        $cOrder->items()->create(['name' => 'Shirt', 'sku' => 'S1', 'qty' => 1, 'price' => 1000, 'cost' => 500]);
        app(OrderService::class)->changeStatus($cOrder, 'Delivered', $this->owner);

        // Snapshot persisted with 60.00
        $snap = OrderFinanceSnapshot::where('order_id', $cOrder->id)->first();
        $this->assertNotNull($snap);
        $this->assertEquals(60.00, (float) $snap->committed_courier_charge);

        // Hand-delivered order with customer delivery_charge = 80 (must have 0 courier expense!)
        $hOrder = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'HAND-1002',
            'customer_name' => 'Mina', 'customer_phone' => '01811111111',
            'customer_address' => 'Uttara', 'district' => 'Dhaka',
            'status' => 'Delivered', 'source' => 'FB', 'courier_method_id' => null,
            'subtotal' => 500, 'discount' => 0, 'delivery_charge' => 80, 'advance' => 0, 'grand_total' => 580,
            'delivered_at' => now(),
        ]);
        $hOrder->items()->create(['name' => 'Cap', 'sku' => 'C1', 'qty' => 1, 'price' => 500, 'cost' => 200]);

        // Change courier rate from 60 -> 130 AFTER delivery!
        $cm->update(['charge_inside_dhaka' => 130]);

        // P&L MUST still read 60 from snapshot (NOT 130) and 0 for hand delivery (NOT 80)!
        $figs = $fin->figures($this->biz->id, Carbon::parse('2026-12-01', 'Asia/Dhaka'), Carbon::parse('2026-12-31', 'Asia/Dhaka'));
        $this->assertEquals(60.00, (float) $figs['courierCharges']);

        // Upload statement twice for same parcel -> second upload allocates 0 and MUST NOT double-post to Finance!
        $settle->matchUpload($this->biz->id, [['invoice' => 'CUR-1001', 'paid_amount' => 1000]], true, $this->owner, 'upload', 'Deposit: Business Bank');
        $this->assertEquals(1000.00, $this->bank->fresh()->balance());

        $settle->matchUpload($this->biz->id, [['invoice' => 'CUR-1001', 'paid_amount' => 1000]], true, $this->owner, 'upload', 'Deposit: Business Bank');
        $this->assertEquals(1000.00, $this->bank->fresh()->balance(), 'Duplicate statement upload must never double-post to Finance');
    }

    public function test_2_3_purchase_credit_first_active_account_voucher_and_damaged_goods(): void
    {
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Fabric Roll', 'sku' => 'FAB-1', 'price' => 500, 'cost' => 200, 'stock_qty' => 0, 'is_active' => true]);
        $sup = Supplier::create(['business_id' => $this->biz->id, 'name' => 'Dhaka Textile', 'phone' => '01755555555']);
        $this->bank->update(['opening_balance' => 10000]);

        // Give supplier 500 existing unallocated credit
        PurchasePayment::create([
            'business_id' => $this->biz->id, 'supplier_id' => $sup->id, 'purchase_id' => null,
            'amount' => 500, 'date' => '2026-12-01',
        ]);

        // Create 1200 bill with full_paid from Business Bank -> credit 500 applies first, ONLY 700 charged to Bank!
        $this->actingAs($this->owner)->post('/purchases', [
            'supplier_id' => $sup->id, 'date' => '2026-12-10',
            'payment_mode' => 'full_paid', 'account_id' => $this->bank->id,
            'items' => [['product_id' => $prod->id, 'qty' => 6, 'unit_cost' => 200]],
        ])->assertRedirect();

        $purchase = Purchase::where('business_id', $this->biz->id)->latest('id')->firstOrFail();
        $this->assertEquals(9300.00, $this->bank->fresh()->balance(), 'Only 700 after 500 credit should be deducted from Bank');
        $this->assertEquals(0.00, $purchase->due());

        // Voucher shows real account name 'Business Bank', not 'Cash'
        $voucherProps = $this->actingAs($this->owner)->get("/purchases/{$purchase->id}/voucher")->assertOk()->viewData('page')['props'];
        $bankPayment = collect($voucherProps['purchase']['payments'])->first(fn ($p) => $p['account'] === 'Business Bank');
        $this->assertNotNull($bankPayment, 'Voucher must print actual payment account Business Bank');

        // Receive 4 good + 2 damaged on a new unpaid bill -> supplier payable reduces by 2 * 200 = 400
        $bill2 = app(PurchaseService::class)->createBill($this->biz->id, [
            'supplier_id' => $sup->id, 'date' => '2026-12-10',
        ], [['product_id' => $prod->id, 'qty' => 6, 'unit_cost' => 200]], $this->owner);
        $item2 = $bill2->items()->firstOrFail();
        app(PurchaseService::class)->receive($bill2, [$item2->id => ['received' => 4, 'damaged' => 2]], $this->owner);
        $this->assertEquals(800.00, (float) $bill2->fresh()->total);
        $this->assertEquals(800.00, $bill2->fresh()->due());

        // Inactive account refused on payPurchase
        $this->bkash->update(['active' => false]);
        $this->expectException(\RuntimeException::class);
        app(PurchaseService::class)->payPurchase($this->biz->id, $bill2->fresh(), 200, $this->bkash->id, '2026-12-10', 'Test', $this->owner);
    }

    public function test_2_4_inventory_valuation_variants_combos_and_item_unit_cost(): void
    {
        // Simple product: 5 * 100 = 500
        Product::create(['business_id' => $this->biz->id, 'name' => 'Simple Cap', 'sku' => 'CAP-1', 'price' => 250, 'cost' => 100, 'stock_qty' => 5, 'is_active' => true]);

        // Variant product: parent stock_qty = 0; V1 4*250=1000 + V2 2*200(fallback)=400 -> 1400
        $vProd = Product::create(['business_id' => $this->biz->id, 'name' => 'Polo', 'sku' => 'POL-1', 'price' => 600, 'cost' => 200, 'stock_qty' => 0, 'is_active' => true]);
        $v1 = ProductVariant::create(['business_id' => $this->biz->id, 'product_id' => $vProd->id, 'name' => 'L / Blue', 'sku' => 'POL-1-L', 'price' => 600, 'cost' => 250, 'stock_qty' => 4]);
        ProductVariant::create(['business_id' => $this->biz->id, 'product_id' => $vProd->id, 'name' => 'M / Red', 'sku' => 'POL-1-M', 'price' => 600, 'cost' => 0, 'stock_qty' => 2]);

        // Combo product (excluded from physical valuation)
        Product::create(['business_id' => $this->biz->id, 'name' => 'Combo Pack', 'sku' => 'CMB-1', 'price' => 1200, 'cost' => 999, 'stock_qty' => 10, 'type' => 'combo', 'is_active' => true]);

        // Zero-cost stocked product (counted in warning)
        Product::create(['business_id' => $this->biz->id, 'name' => 'No Cost Item', 'sku' => 'NC-1', 'price' => 300, 'cost' => 0, 'stock_qty' => 3, 'is_active' => true]);

        $val = app(InventoryValuationService::class)->valuation($this->biz->id);
        $this->assertSame('1900.00', $val['total_value']);
        $this->assertSame(1, $val['zero_cost_count']);

        // Dashboard uses InventoryValuationService (NOT ৳0 for variants!)
        $props = $this->actingAs($this->owner)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertEquals(1900.00, (float) $props['inventoryValue']);

        // itemUnitCost honors variant cost when order_items.cost is 0
        $o = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'VAR-1', 'customer_name' => 'X', 'customer_phone' => '01700000001',
            'status' => 'Delivered', 'source' => 'FB', 'subtotal' => 600, 'grand_total' => 600,
        ]);
        $oi = OrderItem::create(['order_id' => $o->id, 'product_id' => $vProd->id, 'variant_id' => $v1->id, 'name' => 'Polo', 'qty' => 1, 'price' => 600, 'cost' => 0]);
        $this->assertEquals(250.00, app(FinanceService::class)->itemUnitCost($oi->fresh(['product', 'variant'])));
    }

    public function test_2_5_order_lifecycle_direct_delivered_reopen_after_refund_and_restore_deletion(): void
    {
        $fin = app(FinanceService::class);
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Belt', 'sku' => 'BLT-1', 'price' => 800, 'cost' => 400, 'stock_qty' => 10, 'is_active' => true]);

        // 1. Direct Delivered create posts cod_received automatically
        $direct = app(OrderService::class)->create($this->biz->id, [
            'customer_name' => 'Direct Buyer', 'customer_phone' => '01722222222', 'customer_address' => 'Dhaka',
            'district' => 'Dhaka', 'source' => 'FB', 'status' => 'Delivered', 'delivery_charge' => 0, 'advance' => 0,
            'items' => [['product_id' => $prod->id, 'name' => 'Belt', 'sku' => 'BLT-1', 'qty' => 1, 'price' => 800]],
        ], $this->owner);
        $this->assertEquals(800.00, $this->cash->fresh()->balance());

        // 2. Order with advance 300 -> refund advance -> reopen & check codAmount() does NOT subtract refunded 300
        $o2 = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'REOP-1', 'customer_name' => 'Reopen', 'customer_phone' => '01733333333',
            'status' => 'Cancelled', 'source' => 'FB', 'subtotal' => 1000, 'delivery_charge' => 0, 'advance' => 300, 'grand_total' => 1000,
        ]);
        $fin->syncOrderAdvance($o2, $this->owner);
        $fin->refundOrderAdvance($o2, $this->owner);
        $this->assertEquals(1000.00, $o2->fresh()->codAmount(), 'Refunded advance must not reduce COD on reopened order');

        // 3. Restore deleted order re-posts advance
        $log = DeletionLog::create([
            'business_id' => $this->biz->id, 'order_ref' => 'REST-1',
            'deleted_by' => $this->owner->name, 'reason' => 'Test delete',
            'snapshot' => [
                'order' => [
                    'invoice_no' => 'REST-1', 'customer_name' => 'Restored', 'customer_phone' => '01744444444',
                    'status' => 'Pending', 'source' => 'FB', 'subtotal' => 1000, 'discount' => 0,
                    'delivery_charge' => 0, 'advance' => 400, 'grand_total' => 1000,
                ],
                'items' => [],
            ],
        ]);
        $beforeBkash = $this->bkash->fresh()->balance();
        $this->actingAs($this->owner)->post("/settings/deletion-logs/{$log->id}/restore")->assertRedirect();
        $this->assertEquals($beforeBkash + 400.00, $this->bkash->fresh()->balance());
    }

    public function test_2_6_and_2_7_meta_ads_locked_fx_sms_damage_and_opt_in_platform_bills(): void
    {
        $settings = app(SettingsService::class);
        $fin = app(FinanceService::class);

        // 2.6: Meta synced daily snapshot locked at fx = 120 (10 USD = 1200 BDT)
        $settings->set('meta_ads.'.$this->biz->id.'.finance_sync', true, $this->owner->id);
        $settings->set('meta_ads.'.$this->biz->id.'.usd_rate', 120, $this->owner->id);
        FinanceAdSpendSnapshot::create([
            'business_id' => $this->biz->id, 'platform' => 'meta', 'spend_date' => '2026-12-08',
            'usd_amount' => 10, 'fx_rate_bdt' => 120, 'bdt_amount' => 1200.00,
        ]);
        // Change USD rate to 135 later -> snapshot stays locked at 1200!
        $settings->set('meta_ads.'.$this->biz->id.'.usd_rate', 135, $this->owner->id);

        // 2.7: Activation dates = 2026-12-05
        $settings->set('finance.'.$this->biz->id.'.sms_pnl_from', '2026-12-05', $this->owner->id);
        $settings->set('finance.'.$this->biz->id.'.damage_pnl_from', '2026-12-05', $this->owner->id);

        // SMS capture before activation (Dec 02) MUST NOT count; capture (500) - refund (100) on Dec 09 = 400 counts!
        SmsWalletLedger::create(['business_id' => $this->biz->id, 'type' => 'capture', 'amount_paisa' => 99900, 'balance_after_paisa' => 0, 'reference_type' => 'sms', 'reference_id' => '1', 'idempotency_key' => 'old-cap', 'created_at' => Carbon::parse('2026-12-02 06:00:00', 'UTC')]);
        SmsWalletLedger::create(['business_id' => $this->biz->id, 'type' => 'capture', 'amount_paisa' => 50000, 'balance_after_paisa' => 0, 'reference_type' => 'sms', 'reference_id' => '2', 'idempotency_key' => 'new-cap', 'created_at' => Carbon::parse('2026-12-09 06:00:00', 'UTC')]);
        SmsWalletLedger::create(['business_id' => $this->biz->id, 'type' => 'refund', 'amount_paisa' => 10000, 'balance_after_paisa' => 0, 'reference_type' => 'sms', 'reference_id' => '2', 'idempotency_key' => 'new-ref', 'created_at' => Carbon::parse('2026-12-09 07:00:00', 'UTC')]);

        // Stock damage on Dec 09 (2 * 150 = 300)
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Glass Mug', 'sku' => 'MUG-1', 'price' => 300, 'cost' => 150, 'stock_qty' => 10, 'is_active' => true]);
        app(StockService::class)->damage($prod, 2, 'Broken box', $this->owner);

        $figs = $fin->figures($this->biz->id, Carbon::parse('2026-12-01', 'Asia/Dhaka'), Carbon::parse('2026-12-31', 'Asia/Dhaka'));
        $this->assertEquals(1200.00, (float) $figs['metaAdSpend']);
        $this->assertEquals(400.00, (float) ($figs['smsCost'] ?? 0));
        $this->assertEquals(300.00, (float) ($figs['damageLoss'] ?? 0));
        $this->assertEquals(0.00, (float) ($figs['platformBills'] ?? 0));

        // Manual Finance "Ad" entry 1200 must NOT double-count synced Meta 1200!
        $adCat = FinanceCategory::where('business_id', $this->biz->id)->where('system_key', 'ads')->firstOrFail();
        $fin->post($this->biz->id, ['account_id' => $this->cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 1200, 'category_id' => $adCat->id, 'note' => 'Meta bill', 'txn_date' => '2026-12-09'], $this->owner);
        $figs2 = $fin->figures($this->biz->id, Carbon::parse('2026-12-01', 'Asia/Dhaka'), Carbon::parse('2026-12-31', 'Asia/Dhaka'));
        $this->assertEquals(0.00, (float) $figs2['metaAdSpend']);
    }

    public function test_2_8_and_2_9_warranty_discount_reopen_and_payroll_stable_key_plus_void(): void
    {
        $fin = app(FinanceService::class);
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Watch', 'sku' => 'WTC-1', 'price' => 1000, 'cost' => 500, 'stock_qty' => 5, 'is_active' => true]);

        // Order with 20% discount: subtotal 1000, discount 200, grand_total 800
        $order = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'WRN-1', 'customer_name' => 'Rana', 'customer_phone' => '01766666666',
            'status' => 'Delivered', 'source' => 'FB', 'subtotal' => 1000, 'discount' => 200, 'delivery_charge' => 0, 'grand_total' => 800,
        ]);
        $order->items()->create(['product_id' => $prod->id, 'name' => 'Watch', 'sku' => 'WTC-1', 'qty' => 1, 'price' => 1000, 'cost' => 500]);

        $claim = WarrantyClaim::create([
            'business_id' => $this->biz->id, 'claim_no' => 'CLM-1', 'order_id' => $order->id, 'product_id' => $prod->id,
            'customer_name' => 'Rana', 'customer_phone' => '01766666666', 'issue' => 'Stopped', 'status' => 'received',
        ]);

        // Close as Refunded -> must refund discounted net 800 (not 1000!)
        $this->actingAs($this->owner)->patch("/inventory/warranty/{$claim->id}", ['status' => 'closed', 'resolution' => 'Refunded'])->assertRedirect();
        $refundTxn = FinanceTransaction::where('business_id', $this->biz->id)->where('source', 'warranty')->whereNull('voided_at')->firstOrFail();
        $this->assertEquals(800.00, (float) $refundTxn->amount);

        // Reopen claim -> voids the warranty refund automatically!
        $this->actingAs($this->owner)->patch("/inventory/warranty/{$claim->id}", ['status' => 'in_repair', 'resolution' => null])->assertRedirect();
        $this->assertNotNull($refundTxn->fresh()->voided_at);

        // 2.9: Rename 'বেতন' to 'Staff Salary' -> payroll STILL resolves category by system_key='salary', and voidPaidRun reverses it!
        $salaryCat = FinanceCategory::where('business_id', $this->biz->id)->where('system_key', 'salary')->firstOrFail();
        $salaryCat->update(['name' => 'Staff Salary']);
        $this->bank->update(['opening_balance' => 50000]);

        User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => false, 'role' => 'staff',
            'staff_active' => true, 'monthly_salary' => 15000, 'email_verified_at' => now(),
        ]);

        $payroll = app(PayrollService::class);
        $run = $payroll->buildRun($this->biz->id, '2026-11');
        $item = $run->items()->firstOrFail();
        $item->update(['absent_days' => 0, 'absent_cut' => 0, 'net' => 15000]);
        $payroll->refreshTotal($run);
        $paidRun = $payroll->markPaid($run->fresh(), $this->bank->id, $this->owner);

        $payTxn = FinanceTransaction::findOrFail($paidRun->finance_transaction_id);
        $this->assertSame($salaryCat->id, (int) $payTxn->category_id);

        // Void paid payroll run via HTTP route -> voids linked Finance entry and reverts run status to 'draft'
        app(SettingsService::class)->set('hr.'.$this->biz->id.'.payroll_enabled', true, $this->owner->id);
        $this->actingAs($this->owner)->post("/hrm/payroll/{$paidRun->id}/void")->assertRedirect()->assertSessionHas('success');
        $this->assertNotNull($payTxn->fresh()->voided_at);
        $this->assertSame('draft', $paidRun->fresh()->status);
        $this->assertEquals(50000.00, $this->bank->fresh()->balance());
    }

    public function test_2_2_manual_courier_payout_guard_and_2_3_quick_stock_money_trail(): void
    {
        $cm = CourierMethod::create([
            'business_id' => $this->biz->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
        ]);

        // Unlinked manual courier_payout must be refused when active courier methods exist
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'courier_payout', 'amount' => 500, 'account_id' => $this->bank->id, 'note' => 'Manual payout',
        ])->assertRedirect()->assertSessionHas('error');
        $this->assertEquals(0.00, $this->bank->fresh()->balance());

        // Linked manual courier_payout with courier_method_id routes through SettlementService (1:1 CourierPayment + Finance entry)
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'courier_payout', 'amount' => 500, 'account_id' => $this->bank->id,
            'courier_method_id' => $cm->id, 'note' => 'REF-SF-1',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertSame(1, CourierPayment::where('business_id', $this->biz->id)->count());
        $this->assertEquals(500.00, $this->bank->fresh()->balance());

        // Quick Stock without account records explicit adjustment trail; with account_id posts to Finance
        $prod = Product::create(['business_id' => $this->biz->id, 'name' => 'Bag', 'sku' => 'BAG-1', 'price' => 900, 'cost' => 400, 'stock_qty' => 0, 'is_active' => true]);
        $qs1 = app(PurchaseService::class)->createQuickStock($this->biz->id, ['date' => '2026-12-10', 'note' => 'Opening stock'], [
            ['product_id' => $prod->id, 'qty' => 2, 'unit_cost' => 400],
        ], $this->owner);
        $this->assertStringContainsString('[Stock Adjustment', (string) $qs1->note);

        $this->cash->update(['opening_balance' => 2000]);
        $qs2 = app(PurchaseService::class)->createQuickStock($this->biz->id, [
            'date' => '2026-12-10', 'note' => 'Cash market buy', 'account_id' => $this->cash->id,
        ], [['product_id' => $prod->id, 'qty' => 2, 'unit_cost' => 400]], $this->owner);
        $this->assertStringContainsString('[Paid via Shop Cash]', (string) $qs2->note);
        $this->assertEquals(1200.00, $this->cash->fresh()->balance());
    }

    public function test_2_2_pull_settlements_steadfast_unpaid_then_paid_and_idempotent(): void
    {
        $cm = CourierMethod::create([
            'business_id' => $this->biz->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['api_key' => 'k', 'secret_key' => 's'],
        ]);
        $order = Order::create([
            'business_id' => $this->biz->id, 'invoice_no' => 'SF-901',
            'customer_name' => 'Kamal', 'customer_phone' => '01799999999',
            'customer_address' => 'Dhaka', 'district' => 'Dhaka',
            'status' => 'Delivered', 'source' => 'FB', 'courier_method_id' => $cm->id,
            'subtotal' => 1000, 'delivery_charge' => 60, 'advance' => 0, 'grand_total' => 1060,
            'delivered_at' => now(),
        ]);

        // Mock Steadfast API via Laravel Http::fake:
        // Call 1 returns Unpaid, Call 2 returns Paid, Call 3 returns Paid again (must not double-post!)
        \Illuminate\Support\Facades\Http::fake([
            '*/payments/PAY-1*' => \Illuminate\Support\Facades\Http::response([
                'consignments' => [['invoice' => 'SF-901', 'paid_amount' => 1000]],
            ]),
            '*/payments*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['data' => [['payment_id' => 'PAY-1', 'status_label' => 'Unpaid', 'amount' => 1000, 'method' => 'Bank', 'paid_at' => null]]])
                ->push(['data' => [['payment_id' => 'PAY-1', 'status_label' => 'Paid', 'amount' => 1000, 'method' => 'Bank', 'paid_at' => '2026-12-10 10:00:00']]])
                ->push(['data' => [['payment_id' => 'PAY-1', 'status_label' => 'Paid', 'amount' => 1000, 'method' => 'Bank', 'paid_at' => '2026-12-10 10:00:00']]]),
        ]);

        $settle = app(SettlementService::class);
        // Pull 1: Unpaid -> settlement recorded as Unpaid, NO CourierPayment yet, NO Finance entry yet
        $settle->pullSettlements($cm, $this->owner);
        $this->assertSame(1, CourierSettlement::where('business_id', $this->biz->id)->count());
        $this->assertSame(0, CourierPayment::where('business_id', $this->biz->id)->count());

        // Pull 2: Paid -> transitions existing settlement to Paid, creates 1 CourierPayment, posts 1000 to Finance!
        $settle->pullSettlements($cm, $this->owner);
        $this->assertSame(1, CourierSettlement::where('business_id', $this->biz->id)->count());
        $this->assertSame(1, CourierPayment::where('business_id', $this->biz->id)->count());
        $this->assertEquals(1000.00, $this->bank->fresh()->balance());

        // Pull 3: Paid again -> idempotent, zero duplicate payments or Finance entries!
        $settle->pullSettlements($cm, $this->owner);
        $this->assertSame(1, CourierPayment::where('business_id', $this->biz->id)->count());
        $this->assertEquals(1000.00, $this->bank->fresh()->balance());
    }
}
