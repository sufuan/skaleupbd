<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\DashboardSummaryService;
use App\Services\FinanceReportingService;
use App\Services\OrderService;
use App\Services\PosService;
use App\Services\StockService;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SellerDashboardRedesignAndPosPriceTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    private User $seller;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response([], 200)]);

        $this->shop = Business::create([
            'name' => 'Fashion Plus',
            'owner_name' => 'Kamrul Islam',
            'phone' => '01711000222',
            'public_id' => 'fashion-plus-test',
            'status' => 'approved',
        ]);
        DB::table('storefronts')->insert([
            'business_id' => $this->shop->id,
            'subdomain' => 'fashion-plus-test',
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        BusinessWallet::create([
            'business_id' => $this->shop->id,
            'balance' => 10000,
            'status' => 'active',
            'first_purchase_at' => now(),
        ]);
        FinanceAccount::create([
            'business_id' => $this->shop->id,
            'name' => 'Cash',
            'type' => 'cash',
            'opening_balance' => 0,
            'active' => true,
            'sort' => 0,
        ]);
        FinanceAccount::create([
            'business_id' => $this->shop->id,
            'name' => 'bKash',
            'type' => 'mobile',
            'opening_balance' => 0,
            'active' => true,
            'sort' => 1,
        ]);

        $this->seller = User::factory()->create([
            'business_id' => $this->shop->id,
            'is_owner' => true,
            'role' => 'admin',
            'name' => 'Seller Owner',
        ]);
        $this->admin = User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'is_owner' => false,
            'role' => 'admin',
            'name' => 'Platform Admin',
        ]);
    }

    private function makeProduct(string $name, string $sku, float $price, float $cost, int $stock, int $alert = 5): Product
    {
        return Product::create([
            'business_id' => $this->shop->id,
            'name' => $name,
            'sku' => $sku,
            'price' => $price,
            'cost' => $cost,
            'stock_qty' => $stock,
            'reserved_qty' => 0,
            'alert_qty' => $alert,
            'manage_stock' => true,
            'is_active' => true,
        ]);
    }

    public function test_dashboard_reconciles_pos_web_other_sales_due_stock_pnl_and_sparklines(): void
    {
        $pA = $this->makeProduct('Product A', 'PA-1', 1000, 400, 50, 5);
        $pB = $this->makeProduct('Product B', 'PB-1', 500, 200, 8, 5);
        $pOut = $this->makeProduct('Product Out', 'PO-1', 300, 100, 0, 5);

        $posSvc = app(PosService::class);
        $ordSvc = app(OrderService::class);

        // 1. POS full paid order: 2 x Product A = 2,000 (paid 2,000, due 0)
        $posSvc->createSale(
            $this->shop->id,
            [['product_id' => $pA->id, 'qty' => 2]],
            0,
            [['method' => 'Cash', 'amount' => 2000]],
            0,
            'Walk-in One',
            null,
            $this->seller
        );

        // 2. POS partial due order: 2 x Product B = 1,000 (paid 400 bKash, due 600)
        $posSvc->createSale(
            $this->shop->id,
            [['product_id' => $pB->id, 'qty' => 2]],
            0,
            [['method' => 'bKash', 'amount' => 400]],
            0,
            'Rahim Mia',
            '01712345678',
            $this->seller
        );

        // 3. WooCommerce Web order (source='WEB' + external_orders row) delivered: 1 x Product A = 1,000 + 60 delivery = 1,060
        $wooOrd = $ordSvc->create($this->shop->id, [
            'customer_name' => 'Web Buyer',
            'customer_phone' => '01811223344',
            'customer_address' => 'Mirpur, Dhaka',
            'source' => 'WEB',
            'status' => 'Processing',
            'delivery_charge' => 60,
            'items' => [['product_id' => $pA->id, 'qty' => 1, 'price' => 1000]],
        ], $this->seller, 'WooCommerce');
        DB::table('external_orders')->insert([
            'connection_id' => 1,
            'external_order_id' => '1099',
            'order_id' => $wooOrd->id,
            'last_seen_status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ordSvc->changeStatus($wooOrd, 'Delivered', $this->seller);

        // 4. Facebook (Other source) order delivered: 1 x Product B = 500
        $fbOrd = $ordSvc->create($this->shop->id, [
            'customer_name' => 'FB Buyer',
            'customer_phone' => '01911223344',
            'customer_address' => 'Uttara, Dhaka',
            'source' => 'FB',
            'status' => 'Processing',
            'delivery_charge' => 0,
            'items' => [['product_id' => $pB->id, 'qty' => 1, 'price' => 500]],
        ], $this->seller, 'Facebook');
        $ordSvc->changeStatus($fbOrd, 'Delivered', $this->seller);

        // 5. Cancelled Web order — MUST NOT count in delivered sales or sold stock!
        $cancelOrd = $ordSvc->create($this->shop->id, [
            'customer_name' => 'Cancel Buyer',
            'customer_phone' => '01611223344',
            'customer_address' => 'Banani, Dhaka',
            'source' => 'WEB',
            'status' => 'Pending',
            'items' => [['product_id' => $pA->id, 'qty' => 3, 'price' => 1000]],
        ], $this->seller, 'Web');
        $ordSvc->changeStatus($cancelOrd, 'Cancelled', $this->seller);

        $today = DhakaTime::today();
        $data = app(DashboardSummaryService::class)->build($this->shop->id, $today, $today);

        // Invariant 1: POS + Web + Other === Total Sales
        $s = $data['summary']['sales'];
        $this->assertEquals(3000.0, $s['pos_sales']);
        $this->assertEquals(1060.0, $s['web_sales']);
        $this->assertEquals(500.0, $s['other_sales']);
        $this->assertEquals(4560.0, $s['total']);
        $this->assertEquals($s['total'], round($s['pos_sales'] + $s['web_sales'] + $s['other_sales'], 2));

        // Invariant 2: Exact reconciliation with FinanceReportingService::profitAndLoss
        [$fromUtc, $toUtc] = DhakaTime::dayBoundsUtc($today);
        $pnlReport = app(FinanceReportingService::class)->profitAndLoss($this->shop->id, $fromUtc, $toUtc);
        $this->assertEquals((float) $pnlReport['revenue'], $data['pnl_cashflow']['statement']['sales']);
        $this->assertEquals((float) $pnlReport['cogs'], $data['pnl_cashflow']['statement']['cogs']);
        $this->assertEquals((float) $pnlReport['net_profit'], $data['summary']['net_profit']['total']);
        $this->assertEquals((float) $pnlReport['net_profit'], $data['pnl_cashflow']['statement']['net_profit']);

        // Invariant 3: Order Paid + Customer Due === Total Sales
        $paidOnOrders = $data['summary']['cash_received']['order_paid_total'];
        $custDue = $data['summary']['customer_due']['total'];
        $this->assertEquals($s['total'], round($paidOnOrders + $custDue, 2));

        // Invariant 4: Live Stock opening - sold === remaining
        $stockRows = collect($data['live_stock']['table']['rows'])->keyBy('id');
        $rowA = $stockRows->get($pA->id);
        $this->assertSame(2, $rowA['pos_sold']);
        $this->assertSame(1, $rowA['web_sold']);
        $this->assertSame(3, $rowA['total_sold']);
        $this->assertSame(47, $rowA['remaining']);
        $this->assertSame(50, $rowA['opening_stock']);
        $this->assertSame($rowA['remaining'], $rowA['opening_stock'] - $rowA['total_sold']);

        $rowB = $stockRows->get($pB->id);
        $this->assertSame(2, $rowB['pos_sold']);
        $this->assertSame(1, $rowB['web_sold']);
        $this->assertSame(5, $rowB['remaining']);
        $this->assertSame('low', $rowB['status']);

        $rowOut = $stockRows->get($pOut->id);
        $this->assertSame(0, $rowOut['remaining']);
        $this->assertSame('out', $rowOut['status']);

        // Invariant 5: Dynamic Sparklines have 24 hourly buckets for Today, 7 daily buckets for Last 7 days
        $this->assertCount(24, $s['sparkline']);
        $this->assertCount(24, $data['summary']['net_profit']['sparkline']);
        $this->assertGreaterThan(0, collect($s['sparkline'])->sum('value'));

        $from7 = Carbon::parse($today, 'Asia/Dhaka')->subDays(6)->toDateString();
        $data7 = app(DashboardSummaryService::class)->build($this->shop->id, $from7, $today);
        $this->assertCount(7, $data7['summary']['sales']['sparkline']);

        // Yesterday (no sales) returns flat 24-point 0-baseline sparkline (never empty)
        $yest = Carbon::parse($today, 'Asia/Dhaka')->subDay()->toDateString();
        $dataYest = app(DashboardSummaryService::class)->build($this->shop->id, $yest, $yest);
        $this->assertCount(24, $dataYest['summary']['sales']['sparkline']);
        $this->assertEquals(0.0, collect($dataYest['summary']['sales']['sparkline'])->sum('value'));

        // Stock adjustment immediately updates live stock remaining
        app(StockService::class)->adjust($pA, 5, 'Restock', 'Manual restock', $this->seller);
        $afterAdjust = app(DashboardSummaryService::class)->liveStockTable($this->shop->id, $today, $today, 'Product A', 'all', 1, 10);
        $this->assertSame(52, $afterAdjust['rows'][0]['remaining']);
    }

    public function test_server_side_stock_search_filters_and_pagination_work(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->makeProduct("Item {$i}", "SKU-{$i}", 500, 250, $i === 1 ? 0 : ($i <= 3 ? 3 : 30), 5);
        }

        // First page returns max 10 rows out of 14
        $p1 = $this->actingAs($this->seller)->getJson('/dashboard/stock?filter=all&page=1&per_page=10')->assertOk()->json();
        $this->assertSame(14, $p1['total_matching']);
        $this->assertCount(10, $p1['rows']);
        $this->assertSame(2, $p1['last_page']);

        // Second page returns remaining 4 rows
        $p2 = $this->actingAs($this->seller)->getJson('/dashboard/stock?filter=all&page=2&per_page=10')->assertOk()->json();
        $this->assertCount(4, $p2['rows']);

        // Search finds exact SKU
        $search = $this->actingAs($this->seller)->getJson('/dashboard/stock?search=SKU-12')->assertOk()->json();
        $this->assertSame(1, $search['total_matching']);
        $this->assertSame('Item 12', $search['rows'][0]['name']);

        // Filter out of stock & low stock
        $out = $this->actingAs($this->seller)->getJson('/dashboard/stock?filter=out')->assertOk()->json();
        $this->assertSame(1, $out['total_matching']);
        $low = $this->actingAs($this->seller)->getJson('/dashboard/stock?filter=low')->assertOk()->json();
        $this->assertSame(2, $low['total_matching']);
    }

    public function test_crore_scale_money_precision_has_zero_rounding_drift(): void
    {
        $p = $this->makeProduct('Bulk Gold Lot', 'GOLD-1', 12500000.50, 10000000.25, 10);
        app(PosService::class)->createSale(
            $this->shop->id,
            [['product_id' => $p->id, 'qty' => 1]],
            0,
            [['method' => 'Bank', 'amount' => 12500000.50]],
            0,
            'Enterprise Buyer',
            '01711111111',
            $this->seller
        );

        $today = DhakaTime::today();
        $data = app(DashboardSummaryService::class)->build($this->shop->id, $today, $today);
        $this->assertSame('12500000.50', $data['summary']['sales']['total_exact']);
        $this->assertSame('2500000.25', $data['summary']['net_profit']['total_exact']);
    }

    public function test_seller_and_admin_view_as_see_identical_dashboard_and_pos_orders_even_after_session_race(): void
    {
        $p = $this->makeProduct('Denim Jacket', 'DJ-1', 1500, 800, 20);
        app(PosService::class)->createSale(
            $this->shop->id,
            [['product_id' => $p->id, 'qty' => 2]],
            0,
            [['method' => 'Cash', 'amount' => 3000]],
            0,
            'Counter Buyer',
            null,
            $this->seller
        );

        // 1. Seller sees 3000 sales on Dashboard and 1 row on /orders/pos
        $sellerDash = $this->actingAs($this->seller)->get('/dashboard')->assertOk()->viewData('page')['props']['summary'];
        $sellerPos = $this->actingAs($this->seller)->get('/orders/pos')->assertOk()->viewData('page')['props'];
        $this->assertEquals(3000.0, $sellerDash['summary']['sales']['total']);
        $this->assertCount(1, $sellerPos['rows']);

        // 2. Admin enters view-as for this shop
        $this->actingAs($this->admin)
            ->post(route('platform.viewAs.enter', $this->shop))
            ->assertRedirect('/dashboard');

        $adminDash = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->viewData('page')['props']['summary'];
        $this->assertEquals($sellerDash['summary']['sales']['total'], $adminDash['summary']['sales']['total']);
        $this->assertEquals($sellerDash['summary']['net_profit']['total'], $adminDash['summary']['net_profit']['total']);

        // 3. Simulate DB session race (stale background poll wiping view_as.* keys from session)
        session()->forget([
            ShopContext::SESSION_BUSINESS,
            ShopContext::SESSION_ADMIN,
            ShopContext::SESSION_STARTED,
            ShopContext::SESSION_STARTED_PRECISE,
        ]);

        // Navigating to /orders/pos MUST recover view-as context via session-bound mirror and show 1 POS order (NOT 0!)
        $adminPos = $this->actingAs($this->admin)->get('/orders/pos')->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $adminPos['rows'], 'Admin view-as on /orders/pos must never lose context and show 0');
        $this->assertEquals(3000.0, (float) $adminPos['summary']['today_sales']);

        // 4. Exiting view-as cleanly clears both session and cache mirror
        $this->actingAs($this->admin)
            ->post(route('platform.viewAs.exit'))
            ->assertRedirect('/admin/sellers');
        $this->actingAs($this->admin)->get('/admin')->assertOk();
    }

    public function test_pos_direct_selling_price_and_inline_custom_price_work_alongside_discount(): void
    {
        $p = $this->makeProduct('Cotton Shirt', 'CS-500', 500, 250, 20);

        // 1. Direct selling_price = 450 on a 500 product -> grand_total 450, discount 50
        $r1 = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'selling_price' => 450,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 450]],
        ])->assertCreated()->json('sale');
        $this->assertEquals(450.0, (float) $r1['total']);
        $this->assertEquals(50.0, (float) Order::findOrFail($r1['id'])->discount);

        // 2. Direct selling_price = 550 (higher than catalog 500) -> grand_total 550, discount 0
        $r2 = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'selling_price' => 550,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 550]],
        ])->assertCreated()->json('sale');
        $this->assertEquals(550.0, (float) $r2['total']);
        $this->assertEquals(0.0, (float) Order::findOrFail($r2['id'])->discount);

        // 3. Inline per-item custom_price = 420 -> grand_total 420 while cost stays catalog 250
        $r3 = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1, 'custom_price' => 420]],
            'discount' => 0,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 420]],
        ])->assertCreated()->json('sale');
        $this->assertEquals(420.0, (float) $r3['total']);
        $ord3 = Order::with('items')->findOrFail($r3['id']);
        $this->assertEquals(250.0, (float) $ord3->items->first()->cost, 'real product cost must be preserved for exact P&L');

        // 4. Traditional discount = 75 still works identically -> grand_total 425
        $r4 = $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'discount' => 75,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 425]],
        ])->assertCreated()->json('sale');
        $this->assertEquals(425.0, (float) $r4['total']);
    }
}
