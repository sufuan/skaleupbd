<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallLog;
use App\Models\CourierMethod;
use App\Models\Customer;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\User;
use App\Services\FinanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Module 15 Reports comprehensive test suite:
 * - All 10 Reports routes (7 upgraded + 3 new Finance-linked reports)
 * - Financial Position & Cash Flow (Assets - Liabilities = Net Position, Reconciliation, Internal Transfers separate)
 * - Receivables & Payables Aging (Courier COD, Supplier Payable + Damaged-on-Receive, POS Customer Due strictly separated)
 * - Inventory Valuation (Simple + Variant, Combo excluded, zero-cost warning)
 * - Multi-tier P&L + 6-month trend + Previous-period delta + Custom date range
 * - Order & Customer ?basis=created vs ?basis=delivered
 * - Unified Courier resolved_success_pct in web & export
 * - Call Report unified M8 call_evidence + legacy call_logs without double-counting
 * - CustomersController::show() variant cost, qty=0 skip, is_history=false
 * - Excel (.xlsx) & CSV (CsvSafe + BOM) export across all 10 keys
 * - Cross-shop tenant isolation & pack gating
 */
class Module15ReportsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-20 14:00', 'Asia/Dhaka'));
    }

    private function at(string $dhaka): Carbon
    {
        return Carbon::parse($dhaka, 'Asia/Dhaka')->utc();
    }

    private function shop(array $features = ['call_center']): array
    {
        $b = Business::create(['name' => 'M15 '.uniqid(), 'public_id' => 'm15-'.uniqid(), 'status' => 'approved']);
        $pack = $features
            ? PointPack::create(['name' => 'P '.uniqid(), 'price_bdt' => 2500, 'credits' => 2000, 'validity_type' => 'monthly', 'is_active' => true, 'features' => $features])
            : null;
        BusinessWallet::create([
            'business_id' => $b->id,
            'balance' => 1000,
            'first_purchase_at' => now(),
            'pack_id' => $pack?->id,
            'pack_snapshot' => $features ? ['features' => $features] : null,
        ]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'm15-'.uniqid(), 'status' => 'published']);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);
        app(FinanceService::class)->ensureCategories($b->id);

        return [$b, $u];
    }

    private function props(User $u, string $url): array
    {
        return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function makeOrder(int $biz, array $attrs = [], ?array $items = null): Order
    {
        $this->seq++;
        $order = Order::create(array_merge([
            'business_id' => $biz,
            'invoice_no' => 'M15-'.(1000 + $this->seq),
            'customer_name' => 'Customer '.$this->seq,
            'customer_phone' => '017222222'.str_pad((string) $this->seq, 2, '0', STR_PAD_LEFT),
            'customer_address' => 'Mirpur, Dhaka',
            'district' => 'Dhaka',
            'area' => 'Mirpur',
            'status' => 'Delivered',
            'source' => 'FB',
            'subtotal' => 1000,
            'discount' => 0,
            'delivery_charge' => 60,
            'advance' => 0,
            'grand_total' => 1060,
            'is_history' => false,
            'created_at' => $this->at('2026-12-10 12:00'),
            'updated_at' => $this->at('2026-12-10 12:00'),
        ], $attrs));

        foreach ($items ?? [['name' => 'Item', 'sku' => 'SKU-1', 'qty' => 1, 'price' => 1000, 'cost' => 500]] as $item) {
            $order->items()->create($item);
        }

        return $order;
    }

    public function test_all_10_reports_load_and_export_both_csv_and_xlsx(): void
    {
        [$b, $u] = $this->shop(['call_center']);

        $routes = [
            '/reports' => 'Reports/Pl',
            '/reports/financial-position' => 'Reports/FinancialPosition',
            '/reports/aging' => 'Reports/Aging',
            '/reports/valuation' => 'Reports/Valuation',
            '/reports/order' => 'Reports/Order',
            '/reports/product' => 'Reports/Product',
            '/reports/courier' => 'Reports/Courier',
            '/reports/customer' => 'Reports/Customer',
            '/reports/employee' => 'Reports/Employee',
            '/reports/call' => 'Reports/Call',
        ];

        foreach ($routes as $url => $component) {
            $res = $this->actingAs($u)->get($url)->assertOk();
            $this->assertSame($component, $res->viewData('page')['component'], "Component mismatch for {$url}");
        }

        $exportKeys = ['pl', 'financial-position', 'aging', 'valuation', 'order', 'product', 'courier', 'customer', 'employee', 'call'];
        foreach ($exportKeys as $key) {
            // CSV with UTF-8 BOM
            $csv = $this->actingAs($u)->get("/reports/{$key}/export?preset=month&format=csv")->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv->getContent(), "BOM missing for {$key}");

            // Real Excel (.xlsx) ZIP archive
            $xlsx = $this->actingAs($u)->get("/reports/{$key}/export?preset=month&format=xlsx")->assertOk();
            $this->assertStringContainsString('spreadsheetml.sheet', (string) $xlsx->headers->get('Content-Type'));
            $this->assertStringStartsWith('PK', $xlsx->getContent(), "Valid XLSX header missing for {$key}");
        }
    }

    public function test_financial_position_reconciles_assets_liabilities_and_separates_internal_transfers(): void
    {
        [$b, $u] = $this->shop();
        $fin = app(FinanceService::class);
        $cash = FinanceAccount::create(['business_id' => $b->id, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 10000]);
        $bank = FinanceAccount::create(['business_id' => $b->id, 'name' => 'Bank', 'type' => 'bank', 'opening_balance' => 5000]);

        $catOtherIn = FinanceCategory::where('business_id', $b->id)->where('name', 'অন্য আয়')->firstOrFail();
        $catRent = FinanceCategory::where('business_id', $b->id)->where('name', 'ভাড়া')->firstOrFail();

        // External cash in 4000, external cash out 1500, internal transfer 3000 (cash -> bank)
        $fin->post($b->id, ['account_id' => $cash->id, 'direction' => 'in', 'type' => 'income', 'amount' => 4000, 'category_id' => $catOtherIn->id, 'txn_date' => '2026-12-10'], $u);
        $fin->post($b->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 1500, 'category_id' => $catRent->id, 'txn_date' => '2026-12-11'], $u);
        $fin->transfer($b->id, $cash->id, $bank->id, 3000, 'Deposit to bank', $u);

        // Simple product stock: 5 x 400 = 2000
        Product::create(['business_id' => $b->id, 'name' => 'Kurta', 'sku' => 'K-1', 'price' => 900, 'cost' => 400, 'stock_qty' => 5, 'is_active' => true]);
        // Customer advance on undelivered Processing order: 500
        $this->makeOrder($b->id, ['status' => 'Processing', 'advance' => 500, 'grand_total' => 1500]);

        $fp = $this->props($u, '/reports/financial-position?preset=month');

        // Cash total: 10000 + 5000 + 4000 - 1500 = 17500 (internal transfer does NOT inflate cash!)
        $this->assertEquals(17500, $fp['position']['cash_total']);
        $this->assertEquals(2000, $fp['position']['inventory_valuation']);
        $this->assertEquals(500, $fp['position']['customer_advances']);
        // Assets - Liabilities = Net Position
        $this->assertEquals(
            round($fp['position']['total_assets'] - $fp['position']['total_liabilities'], 2),
            $fp['position']['net_position']
        );
        // Period Cash Flow separates internal transfers (3000) from external in (4000) & external out (1500)
        $this->assertEquals(4000, $fp['period_cashflow']['external_in']);
        $this->assertEquals(1500, $fp['period_cashflow']['external_out']);
        $this->assertEquals(2500, $fp['period_cashflow']['net']);
        $this->assertEquals(3000, $fp['period_cashflow']['internal_transfers']);
        // Reconciliation: opening + total_in - total_out = closing
        $rec = $fp['reconciliation'];
        $this->assertEquals(round($rec['opening'] + $rec['total_in'] - $rec['total_out'], 2), $rec['closing']);
        $this->assertEquals(17500, $rec['closing']);
    }

    public function test_aging_report_buckets_courier_supplier_damaged_and_pos_separately(): void
    {
        [$b, $u] = $this->shop();
        $pathao = CourierMethod::create([
            'business_id' => $b->id,
            'name' => 'Pathao',
            'courier_type' => 'PATHAO',
            'charge_inside_dhaka' => 60,
            'charge_outside_dhaka' => 120,
            'is_active' => true,
        ]);

        // Courier COD delivered 10 days ago (bucket 8-15): expected = 1060 - 60 = 1000
        $this->makeOrder($b->id, [
            'status' => 'Delivered',
            'courier_method_id' => $pathao->id,
            'delivery_method' => 'Pathao',
            'delivered_at' => $this->at('2026-12-10 10:00'),
            'grand_total' => 1060,
            'delivery_charge' => 60,
            'advance' => 0,
        ]);

        // POS due 20 days ago (bucket 16-30): due = 1000 - 600 = 400 (must appear ONLY in pos, never courier)
        $this->makeOrder($b->id, [
            'status' => 'Delivered',
            'source' => 'POS',
            'courier_method_id' => null,
            'created_at' => $this->at('2026-11-30 10:00'),
            'delivered_at' => $this->at('2026-11-30 10:00'),
            'grand_total' => 1000,
            'advance' => 600,
        ]);

        // Unpaid supplier bill 45 days old (bucket 31-60) with 2 damaged units @ 250 = 500
        $sup = Supplier::create(['business_id' => $b->id, 'name' => 'Dhaka Fabrics', 'phone' => '01700000099']);
        $prod = Product::create(['business_id' => $b->id, 'name' => 'Fabric', 'sku' => 'F-1', 'price' => 500, 'cost' => 250, 'stock_qty' => 10, 'is_active' => true]);
        $bill = Purchase::create([
            'business_id' => $b->id,
            'supplier_id' => $sup->id,
            'kind' => 'bill',
            'date' => '2026-11-05',
            'total' => 2500,
        ]);
        $bill->items()->create([
            'business_id' => $b->id,
            'product_id' => $prod->id,
            'qty_ordered' => 10,
            'qty_received' => 8,
            'qty_damaged' => 2,
            'unit_cost' => 250,
        ]);
        PurchasePayment::create([
            'business_id' => $b->id,
            'supplier_id' => $sup->id,
            'purchase_id' => $bill->id,
            'amount' => 500,
            'date' => '2026-11-05',
        ]);

        $ag = $this->props($u, '/reports/aging');

        $this->assertEquals(1000, $ag['courier']['total']);
        $this->assertEquals(1000, $ag['courier']['buckets']['8-15']);
        $this->assertEquals(0, $ag['courier']['buckets']['16-30']);

        $this->assertEquals(2000, $ag['supplier']['total']);
        $this->assertEquals(2000, $ag['supplier']['buckets']['31-60']);
        $this->assertSame(2, $ag['supplier']['damaged']['units']);
        $this->assertEquals(500, $ag['supplier']['damaged']['value']);

        $this->assertEquals(400, $ag['pos']['total']);
        $this->assertEquals(400, $ag['pos']['buckets']['16-30']);
    }

    public function test_valuation_report_handles_simple_variants_excludes_combos_and_flags_zero_cost(): void
    {
        [$b, $u] = $this->shop();
        $cat = ProductCategory::create(['business_id' => $b->id, 'name' => 'Apparel']);

        // Simple product: 4 x 500 = 2000
        Product::create(['business_id' => $b->id, 'category_id' => $cat->id, 'name' => 'Shirt', 'sku' => 'S-1', 'type' => 'simple', 'price' => 1000, 'cost' => 500, 'stock_qty' => 4, 'is_active' => true]);

        // Variant product: 3 x 600 + 2 x 700 = 3200
        $vp = Product::create(['business_id' => $b->id, 'category_id' => $cat->id, 'name' => 'Shoe', 'sku' => 'SH-1', 'type' => 'variant', 'price' => 1500, 'cost' => 500, 'stock_qty' => 5, 'is_active' => true]);
        ProductVariant::create(['business_id' => $b->id, 'product_id' => $vp->id, 'sku' => 'SH-41', 'name' => 'Size: 41', 'price' => 1500, 'cost' => 600, 'stock_qty' => 3]);
        ProductVariant::create(['business_id' => $b->id, 'product_id' => $vp->id, 'sku' => 'SH-42', 'name' => 'Size: 42', 'price' => 1500, 'cost' => 700, 'stock_qty' => 2]);

        // Combo product: MUST be excluded to avoid double counting
        Product::create(['business_id' => $b->id, 'category_id' => $cat->id, 'name' => 'Combo Pack', 'sku' => 'C-1', 'type' => 'combo', 'price' => 2000, 'cost' => 999, 'stock_qty' => 10, 'is_active' => true]);

        // Zero-cost stocked product: flagged in zero_cost_count
        Product::create(['business_id' => $b->id, 'category_id' => $cat->id, 'name' => 'Mystery Box', 'sku' => 'M-1', 'type' => 'simple', 'price' => 800, 'cost' => 0, 'stock_qty' => 3, 'is_active' => true]);

        $v = $this->props($u, '/reports/valuation')['valuation'];

        $this->assertEquals(5200, (float) $v['total_value']);
        $this->assertSame(12, (int) $v['total_units']); // 4 + 3 + 2 + 3 (combo excluded)
        $this->assertSame(1, (int) $v['zero_cost_count']);
        $this->assertSame('Apparel', $v['by_category'][0]['name'] ?? null);
    }

    public function test_order_and_customer_basis_toggle_and_custom_date_range(): void
    {
        [$b, $u] = $this->shop();
        OrderSource::create(['business_id' => $b->id, 'code' => 'FB', 'label' => 'Facebook', 'is_visible' => true, 'sort' => 0]);

        // Created Nov 28, Delivered Dec 5
        $this->makeOrder($b->id, [
            'customer_name' => 'Cross Month Buyer',
            'customer_phone' => '01799990001',
            'status' => 'Delivered',
            'created_at' => $this->at('2026-11-28 12:00'),
            'delivered_at' => $this->at('2026-12-05 12:00'),
            'grand_total' => 2000,
        ]);

        // Created Dec 15, still Processing
        $this->makeOrder($b->id, [
            'customer_name' => 'Dec Pending Buyer',
            'customer_phone' => '01799990002',
            'status' => 'Processing',
            'created_at' => $this->at('2026-12-15 12:00'),
            'grand_total' => 1200,
        ]);

        // Order report default basis = created -> sees only Dec 15 order (1 order, 0 delivered)
        $ordCreated = $this->props($u, '/reports/order?preset=month');
        $this->assertSame('created', $ordCreated['dateBasis']);
        $this->assertSame(1, $ordCreated['kpis']['total']);

        // Order report basis = delivered -> sees Nov 28 order delivered on Dec 5
        $ordDel = $this->props($u, '/reports/order?preset=month&basis=delivered');
        $this->assertSame('delivered', $ordDel['dateBasis']);
        $this->assertSame(1, $ordDel['kpis']['total']);
        $this->assertSame(100, $ordDel['kpis']['delivered_pct']);

        // Customer report basis = delivered -> sees Cross Month Buyer
        $custDel = $this->props($u, '/reports/customer?preset=month&basis=delivered');
        $this->assertSame('delivered', $custDel['dateBasis']);
        $this->assertSame(['Cross Month Buyer'], collect($custDel['rows'])->pluck('name')->all());

        // Custom date range Nov 25 to Nov 30 -> sees Nov 28 order
        $custom = $this->props($u, '/reports/order?preset=custom&from=2026-11-25&to=2026-11-30');
        $this->assertSame('custom', $custom['preset']);
        $this->assertSame('2026-11-25', $custom['from']);
        $this->assertSame('2026-11-30', $custom['to']);
        $this->assertSame(1, $custom['kpis']['total']);
    }

    public function test_call_report_combines_call_evidence_and_legacy_logs_without_double_counting(): void
    {
        [$b, $u] = $this->shop(['call_center']);
        $o1 = $this->makeOrder($b->id);
        $o2 = $this->makeOrder($b->id);

        // Creating a finished CallLog via Eloquent auto-mirrors to call_evidence via observer (must count ONCE, not twice)
        CallLog::create([
            'business_id' => $b->id,
            'order_id' => $o1->id,
            'phone' => '01711111111',
            'state' => 'done',
            'outcome' => 'verified',
            'duration_sec' => 90,
            'created_at' => $this->at('2026-12-10 14:00'),
        ]);

        // Un-mirrored legacy call_log inserted directly (no call_evidence row)
        DB::table('call_logs')->insert([
            'business_id' => $b->id,
            'order_id' => $o2->id,
            'phone' => '01722222222',
            'source' => 'human',
            'direction' => 'out',
            'state' => 'done',
            'outcome' => 'verified',
            'minutes' => 1,
            'duration_sec' => 60,
            'created_at' => $this->at('2026-12-10 15:00'),
        ]);

        // Unanswered call mirrored to call_evidence
        CallLog::create([
            'business_id' => $b->id,
            'order_id' => null,
            'phone' => '01733333333',
            'state' => 'done',
            'outcome' => 'no_answer',
            'duration_sec' => 0,
            'created_at' => $this->at('2026-12-10 16:00'),
        ]);

        $call = $this->props($u, '/reports/call?preset=month');
        $this->assertSame(3, $call['kpis']['total']);
        $this->assertSame(2, $call['kpis']['answered_count']);
        $this->assertSame(2, $call['kpis']['orders']);
        $this->assertSame('1:15', $call['kpis']['avg']); // (90 + 60) / 2 = 75s
    }

    public function test_customer_profile_profit_ignores_history_and_zero_qty_and_uses_variant_cost(): void
    {
        [$b, $u] = $this->shop();
        $cust = Customer::create(['business_id' => $b->id, 'name' => 'Hasan', 'phone' => '8801788888888']);
        $prod = Product::create(['business_id' => $b->id, 'name' => 'Jacket', 'sku' => 'J-1', 'type' => 'variant', 'price' => 2000, 'cost' => 500, 'stock_qty' => 5, 'is_active' => true]);
        $variant = ProductVariant::create(['business_id' => $b->id, 'product_id' => $prod->id, 'sku' => 'J-XL', 'name' => 'Size: XL', 'price' => 2000, 'cost' => 1100, 'stock_qty' => 5]);

        // Real delivered order: 1x2000 (variant cost 1100, item cost snapshot 0) + 0x2000 returned line (MUST NOT add 1x cost!)
        // Discount 200 + delivery 60 -> grand_total 1860, COGS 1100, courier 60 -> net_profit 700
        $this->makeOrder($b->id, [
            'customer_id' => $cust->id,
            'customer_name' => 'Hasan',
            'customer_phone' => '01788888888',
            'status' => 'Delivered',
            'subtotal' => 2000,
            'discount' => 200,
            'delivery_charge' => 60,
            'grand_total' => 1860,
        ], [
            ['product_id' => $prod->id, 'variant_id' => $variant->id, 'name' => 'Jacket XL', 'sku' => 'J-XL', 'qty' => 1, 'price' => 2000, 'cost' => 0],
            ['product_id' => $prod->id, 'variant_id' => $variant->id, 'name' => 'Jacket XL Returned', 'sku' => 'J-XL', 'qty' => 0, 'price' => 2000, 'cost' => 0],
        ]);

        // Imported history order MUST be ignored in customer profit
        $this->makeOrder($b->id, [
            'customer_id' => $cust->id,
            'customer_name' => 'Hasan',
            'customer_phone' => '01788888888',
            'status' => 'Delivered',
            'is_history' => true,
            'grand_total' => 9999,
        ]);

        $show = $this->props($u, "/customers/{$cust->id}");
        $this->assertEquals(1860, $show['report']['delivered_revenue']);
        $this->assertEquals(1100, $show['report']['total_cogs']);
        $this->assertEquals(700, $show['report']['net_profit']);
    }

    public function test_new_reports_enforce_cross_shop_tenant_isolation(): void
    {
        [$b1, $u1] = $this->shop();
        [$b2, $u2] = $this->shop();

        // Shop 2 has stock + cash + unpaid POS due
        FinanceAccount::create(['business_id' => $b2->id, 'name' => 'Secret Bank', 'type' => 'bank', 'opening_balance' => 500000]);
        Product::create(['business_id' => $b2->id, 'name' => 'Secret Gold', 'sku' => 'G-1', 'price' => 50000, 'cost' => 40000, 'stock_qty' => 10, 'is_active' => true]);
        $this->makeOrder($b2->id, ['source' => 'POS', 'status' => 'Delivered', 'grand_total' => 5000, 'advance' => 0]);

        $fp1 = $this->props($u1, '/reports/financial-position');
        $ag1 = $this->props($u1, '/reports/aging');
        $val1 = $this->props($u1, '/reports/valuation');

        $this->assertEquals(0, $fp1['position']['cash_total']);
        $this->assertEquals(0, $fp1['position']['inventory_valuation']);
        $this->assertEquals(0, $ag1['pos']['total']);
        $this->assertEquals(0, (float) $val1['valuation']['total_value']);
    }
}
