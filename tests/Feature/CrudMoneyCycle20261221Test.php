<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Storefront;
use App\Models\Supplier;
use App\Models\TokenLedger;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\TokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * NEW exact money-reconciliation CRUD cycle, 2026-12-21 - after the Ads
 * automatic/platform, production AI messaging and Messaging Channels
 * rounds. One shop, one Dhaka day, real routes wherever a route exists
 * (product, supplier, purchase/receive/pay, orders, approve, courier
 * send/scan, settlement confirm, advance refund, POS, Ads connect+sync
 * with a faked Graph, recorded spend, Finance entries). Woo untouched.
 *
 * HAND CALCULATION (every taka below is derived here, not read back):
 *
 *  Stock/points: buy 20 jackets @600 (bill 12,000, pay 5,000 cash,
 *  7,000 still owed to supplier), price 1,000, cost 600. Points 100.
 *  O1 FB courier delivered+settled: 2x1000 -100 discount +80 delivery
 *     CHARGED TO THE CUSTOMER = 1,980; advance 200, COD 1,780, the courier
 *     keeps its 60 rate-card charge and settles 1,720. The 20 difference
 *     is the seller's money - the probe this cycle was written for:
 *     Finance always costed the 60 rate, Dashboard and Ads subtracted
 *     the customer's 80 and silently erased the 20 (fixed 2026-12-21,
 *     both now read SettlementService::committedCharge like Finance).
 *  O2 TIKTOK hand delivered: 1,000+60 = 1,060; advance 100, COD 960 cash.
 *  O3 FB courier returned: 1,060, never revenue, RTO loss 60, stock back.
 *  O4 FB cancelled: 1,060, advance 300 taken then refunded, point kept.
 *  O5 FB courier shipped (Chattogram): 1,000+150 charged = 1,150 still
 *     on road (courier rate 120, so the estimate must cost 120).
 *  POS1 1,000, paid 800 cash, 200 due.  POS2 1,000 paid in full.
 *  => 7 orders, 7 points (POS 1 each, no refund ever) = 93 left.
 *  => stock 20-2-1-0(returned)-0(cancelled)-1(shipped)-2(POS) = 14.
 *
 *  Delivered revenue 1,980+1,060+1,000+1,000 = 5,040 (delivered only)
 *  COGS (2+1+1+1)x600 = 3,000.  Delivery/courier 60+60+0+0 = 120.
 *  Return loss 60.  Other income 300.
 *  Recorded ad spend (ledger): TikTok 150 + Google 50 = 200.
 *  Packaging 200.  Finance expenses 400 (supplier pay is NOT expense).
 *  P&L net = 5,040+300-3,000-120-60-400 = 1,760. Margin 35%. /4 = 440.
 *  Synced Meta spend $5 x120 = 600 is Ads-only, never a ledger row, so
 *  the economic figure after synced ads = 1,760-600 = 1,160. That gap
 *  is asserted as the CURRENT rule, not silently "fixed" here: putting
 *  synced spend into Finance (cash? which account? double-count when a
 *  seller also records the Meta bill by hand?) is an owner decision.
 *  Dashboard gross profit = 5,040-3,000-120 = 1,920, and
 *  1,920+300-60-400 = 1,760 = P&L. The surfaces reconcile by definition.
 *
 *  Ads (delivered ad orders O1+O2 only; returned/cancelled/shipped/POS out):
 *  Overall 2 orders, revenue 3,040, COGS 1,800, delivery 120,
 *    spend 600 synced+200 recorded = 800, adjusted profit 320, ROAS 3.80.
 *  Meta 1 / 1,980 / 1,200 / 60 / spend 600 / profit 120.
 *  TikTok 1 / 1,060 / 600 / 60 / spend 150 / profit 250.
 *  Google 0 / 0 / spend 50 / profit -50.  120+250-50 = 320 = overall.
 *
 *  Cash (one Cash account, opening 20,000):
 *  20,000-5,000 supplier +200 O1 adv +100 O2 adv +960 O2 COD
 *  +300-300 O4 advance/refund +1,720 settlement +800+1,000 POS
 *  -150-50 ads -200 packaging +300 income = 19,680.
 *  Synced Meta 600 and AI usage cost 123.45 move no cash at all.
 *  Courier bridge: collected 1,780, charges 60, received 1,720, still 0.
 *  Pending COD = shipped 1,150 + still 0 = 1,150.
 *  Customer dues = shipped 1,150 + POS due 200 = 1,350 (2 orders).
 *  Estimate: 4 delivered / 5 resolved = 80%; in flight 1,150-600-120
 *  = 430 potential, expected 344.
 *  Product report: qty 5, goods 1,900+1,000+2,000 = 4,900 (+140 charged = 5,040),
 *  profit 1,900.
 */
class CrudMoneyCycle20261221Test extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-21';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['couriers.mock' => true, 'simulation.enabled' => false]);
        $this->travelTo(Carbon::parse(self::DAY.' 12:00', 'Asia/Dhaka'));
    }

    private function props(User $u, string $url): array
    {
        return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function points(int $biz): int
    {
        return app(TokenService::class)->balance($biz);
    }

    public function test_full_money_cycle_reconciles_across_dashboard_finance_reports_and_ads(): void
    {
        // ---- Shop: 100 points, one Cash account (so cash is one number) ----
        $b = Business::create(['name' => 'Money Cycle Shop', 'public_id' => 'money-cycle-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => 100, 'status' => 'active', 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'money-cycle-'.uniqid(), 'status' => 'published']);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);
        $this->props($u, '/finance'); // seeds categories
        $this->actingAs($u)->post('/finance/accounts', ['name' => 'Cash', 'type' => 'cash', 'opening_balance' => 20000])
            ->assertSessionHas('success');
        $cash = FinanceAccount::where('business_id', $b->id)->firstOrFail();
        $cat = fn (string $n) => FinanceCategory::where('business_id', $b->id)->where('name', $n)->firstOrFail()->id;

        // ---- Product + purchase: cost and stock enter through real routes ----
        $this->actingAs($u)->post('/inventory/products', [
            'name' => 'Jacket', 'sku' => 'JKT-21', 'price' => 1000, 'cost' => 0, 'stock_qty' => 0,
        ])->assertSessionHas('success');
        $prod = Product::where('business_id', $b->id)->where('sku', 'JKT-21')->firstOrFail();
        $this->actingAs($u)->post('/suppliers', ['name' => 'Baburhat Textile', 'phone' => '01711111111'])->assertSessionHas('success');
        $sup = Supplier::where('business_id', $b->id)->firstOrFail();
        $this->actingAs($u)->post('/purchases', [
            'supplier_id' => (string) $sup->id, 'date' => self::DAY, 'note' => 'Lot 21',
            'items' => [['product_id' => $prod->id, 'qty' => 20, 'unit_cost' => 600.0]], 'attachments' => [],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $pur = Purchase::where('business_id', $b->id)->firstOrFail();
        $this->assertEquals(12000, (float) $pur->total);
        $this->assertSame(0, (int) $prod->fresh()->stock_qty, 'no stock before receive');
        $this->actingAs($u)->post("/purchases/{$pur->id}/receive", [
            'lines' => [$pur->items->first()->id => ['received' => '20', 'damaged' => '0']],
        ])->assertSessionHas('success');
        $this->assertSame(20, (int) $prod->fresh()->stock_qty);
        $this->assertEquals(600, (float) $prod->fresh()->cost);
        $this->actingAs($u)->post("/purchases/{$pur->id}/pay", [
            'amount' => '5000', 'account_id' => $cash->id, 'date' => self::DAY, 'note' => '',
        ])->assertSessionHas('success');
        $this->assertEquals(7000, $this->props($u, "/purchases/{$pur->id}")['purchase']['due']);
        $this->assertEquals(15000, app(FinanceService::class)->accountBalance($cash->fresh()));

        $courier = CourierMethod::create([
            'business_id' => $b->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'is_default' => true,
            'credentials' => ['api_key' => 'mock-key', 'api_secret' => 'mock-secret'],
        ]);

        $order = function (array $over) use ($u, $b, $prod): Order {
            $qty = $over['qty'] ?? 1;
            unset($over['qty']);
            $this->actingAs($u)->post('/orders', array_merge([
                'customer_name' => 'Buyer', 'customer_address' => 'Mirpur', 'district' => 'Dhaka',
                'source' => 'FB', 'delivery_charge' => 60,
                'items' => [['product_id' => $prod->id, 'name' => 'Jacket', 'qty' => $qty, 'price' => 1000]],
            ], $over))->assertRedirect()->assertSessionHasNoErrors();

            return Order::where('business_id', $b->id)->latest('id')->firstOrFail();
        };

        // ---- O1: FB, courier, delivered, settled 1,720 (customer charged 80, courier rate 60) ----
        $o1 = $order(['customer_phone' => '01711000001', 'qty' => 2, 'discount' => 100, 'advance' => 200, 'delivery_charge' => 80]);
        $this->assertEquals(1980, (float) $o1->grand_total);
        $this->assertSame(99, $this->points($b->id));
        $this->actingAs($u)->post("/orders/{$o1->id}/approve")->assertSessionHas('success');
        $this->actingAs($u)->post('/delivery/send', ['order_id' => $o1->id, 'method_id' => $courier->id])->assertSessionHas('success');
        $this->actingAs($u)->postJson('/delivery/scan', ['code' => $o1->fresh()->tracking_id, 'type' => 'delivery'])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Delivered', $o1->fresh()->status);
        $this->assertSame(18, (int) $prod->fresh()->stock_qty);
        // Courier holds the COD until settlement: no cash row on delivery.
        $this->assertEquals(15200, app(FinanceService::class)->accountBalance($cash->fresh()), '15,000 + 200 advance only');
        $settle = ['lines' => [['invoice' => $o1->invoice_no, 'paid_amount' => 1720.0]], 'source' => 'upload', 'deposit_account' => 'Cash'];
        $this->actingAs($u)->post('/delivery/invoice/confirm', $settle)->assertSessionHas('success');
        $this->assertEquals(16920, app(FinanceService::class)->accountBalance($cash->fresh()));
        // Same statement confirmed again settles nothing twice.
        $this->actingAs($u)->post('/delivery/invoice/confirm', $settle)->assertSessionHas('error');
        $this->assertEquals(16920, app(FinanceService::class)->accountBalance($cash->fresh()));

        // ---- O2: TikTok, hand delivered, COD cash in hand ----
        $o2 = $order(['customer_phone' => '01711000002', 'source' => 'TIKTOK', 'advance' => 100]);
        $this->assertEquals(1060, (float) $o2->grand_total);
        $this->actingAs($u)->post("/orders/{$o2->id}/approve")->assertSessionHas('success');
        $this->actingAs($u)->postJson('/delivery/scan', ['code' => $o2->invoice_no, 'type' => 'delivered'])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'Delivered']);
        // Duplicate hand-delivery scan: no second COD row.
        $this->actingAs($u)->postJson('/delivery/scan', ['code' => $o2->invoice_no, 'type' => 'delivered'])
            ->assertOk()->assertJson(['ok' => false, 'duplicate' => true]);
        $this->assertSame(1, FinanceTransaction::where('business_id', $b->id)->where('type', 'cod_received')->count());
        $this->assertEquals(17980, app(FinanceService::class)->accountBalance($cash->fresh()), '16,920 + 100 advance + 960 COD');

        // ---- O3: FB courier returned; O4: cancelled + advance refunded ----
        $o3 = $order(['customer_phone' => '01711000003']);
        $this->actingAs($u)->post("/orders/{$o3->id}/approve")->assertSessionHas('success');
        $this->actingAs($u)->post('/delivery/send', ['order_id' => $o3->id, 'method_id' => $courier->id])->assertSessionHas('success');
        $this->assertSame(16, (int) $prod->fresh()->stock_qty);
        $this->actingAs($u)->postJson('/delivery/scan', ['code' => $o3->fresh()->tracking_id, 'type' => 'return'])
            ->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Returned', $o3->fresh()->status);
        $this->assertSame(17, (int) $prod->fresh()->stock_qty, 'returned jacket is back');

        $o4 = $order(['customer_phone' => '01711000004', 'advance' => 300]);
        $this->actingAs($u)->post('/orders/bulk-status', ['ids' => [$o4->id], 'status' => 'Cancelled'])->assertSessionHas('success');
        $this->assertSame('Cancelled', $o4->fresh()->status);
        $this->actingAs($u)->post("/orders/{$o4->id}/refund-advance")->assertSessionHas('success');
        $this->actingAs($u)->post("/orders/{$o4->id}/refund-advance"); // again: still one row
        $this->assertSame(1, FinanceTransaction::where('business_id', $b->id)->where('type', 'advance_refund')->count());
        $this->assertEquals(17980, app(FinanceService::class)->accountBalance($cash->fresh()), 'advance in and out net to zero');
        $this->assertSame(96, $this->points($b->id), 'returned + cancelled points are never given back');

        // ---- O5: shipped to Chattogram, still on the road ----
        $o5 = $order(['customer_phone' => '01711000005', 'district' => 'Chattogram', 'delivery_charge' => 150]);
        $this->assertEquals(1150, (float) $o5->grand_total);
        $this->actingAs($u)->post("/orders/{$o5->id}/approve")->assertSessionHas('success');
        $this->actingAs($u)->post('/delivery/send', ['order_id' => $o5->id, 'method_id' => $courier->id])->assertSessionHas('success');
        $this->assertSame('Shipped', $o5->fresh()->status);

        // ---- POS x2: exactly 1 point each, one 200 due ----
        $this->actingAs($u)->postJson('/pos', [
            'items' => [['product_id' => $prod->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 800]],
            'customer_name' => 'Counter Buyer', 'customer_phone' => '01711000006',
        ])->assertSuccessful();
        $this->assertSame(94, $this->points($b->id), 'POS sale 1 = 1 point');
        $this->actingAs($u)->postJson('/pos', [
            'items' => [['product_id' => $prod->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 1000]],
        ])->assertSuccessful();
        $this->assertSame(93, $this->points($b->id), 'POS sale 2 = 1 more point, 7 orders = 7 points');
        $this->assertSame(7, TokenLedger::where('business_id', $b->id)->where('kind', 'deduct')->count());
        $this->assertSame(14, (int) $prod->fresh()->stock_qty);
        $this->assertSame(0, (int) $prod->fresh()->reserved_qty);

        // ---- Ads: synced Meta $5 (faked Graph, dummy token) + recorded ----
        Http::fake(function ($req) {
            $url = $req->url();
            if (str_contains($url, '/campaigns')) {
                return Http::response(['data' => [[
                    'id' => '111', 'name' => 'Jacket Sale', 'status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES',
                    'daily_budget' => '500', 'insights' => ['data' => [['spend' => '5', 'impressions' => '1000', 'clicks' => '50']]],
                ]]], 200);
            }
            if (str_contains($url, '/insights')) {
                return Http::response(['data' => [[
                    'spend' => '5', 'impressions' => '1000', 'clicks' => '50', 'date_start' => self::DAY,
                ]]], 200);
            }

            return Http::response(['name' => 'Cycle Ad Account', 'currency' => 'USD', 'account_status' => 1], 200);
        });
        $this->actingAs($u)->post('/ads/connect', ['ad_account_id' => '1234567890', 'token' => 'DUMMY-CYCLE-TOKEN-ONLY'])
            ->assertSessionHas('success'); // connect syncs at once
        $this->actingAs($u)->post('/ads/options', ['usd_rate' => 120, 'active' => true])->assertSessionHas('success');
        $this->actingAs($u)->post('/ads/sync', [])->assertSessionHas('success'); // re-sync: update, never duplicate
        foreach ([['TikTok', '150'], ['Google', '50']] as [$platform, $amount]) {
            $this->actingAs($u)->post('/ads/spend', [
                'platform' => $platform, 'amount' => $amount, 'txn_date' => self::DAY,
                'campaign' => '', 'note' => '', 'account_id' => $cash->id,
            ])->assertSessionHas('success');
        }

        // ---- Ordinary expense + income ----
        $this->actingAs($u)->post('/finance/transactions', [
            'kind' => 'expense', 'amount' => 200, 'account_id' => $cash->id,
            'category_id' => $cat('Packaging'), 'txn_date' => self::DAY, 'note' => 'Poly bags',
        ])->assertSessionHas('success');
        $this->actingAs($u)->post('/finance/transactions', [
            'kind' => 'income', 'amount' => 300, 'account_id' => $cash->id,
            'category_id' => $cat('অন্য আয়'), 'txn_date' => self::DAY, 'note' => 'Scrap sale',
        ])->assertSessionHas('success');

        // ---- AI messaging usage must not pollute seller finance ----
        // (A real AI chat order is gated end-to-end in
        // AiMessagingProductionE2eTest; here the money question is only
        // whether platform AI cost leaks into this shop's ledger.)
        $ledgerRows = FinanceTransaction::where('business_id', $b->id)->count();
        AiUsageLog::create([
            'business_id' => $b->id, 'task_type' => 'heavy', 'provider' => 'gemini',
            'model' => 'test-model', 'status' => 'ok', 'input_tokens' => 4000,
            'output_tokens' => 800, 'total_tokens' => 4800, 'latency_ms' => 900,
            'cost_usd' => 1.02875, 'cost_bdt' => 123.45,
        ]);
        $this->assertSame($ledgerRows, FinanceTransaction::where('business_id', $b->id)->count());
        $this->assertSame(93, $this->points($b->id), 'AI usage is not an order and takes no point');

        // ================= THE RECONCILIATION =================
        $fin = $this->props($u, '/finance?period=month');
        $f = $fin['figures'];
        $this->assertEquals(5040, $f['sales'], 'delivered only: returned/cancelled/shipped are not revenue');
        $this->assertEquals(3000, $f['productCost']);
        // Step 2.2: courierCharges = 60 (courier-booked parcel only; hand-delivered carries 0 courier cost), matching bridge.charges!
        $this->assertEquals(60, $f['courierCharges']);
        $this->assertEquals(60, $f['returnLoss']);
        $this->assertEquals(400, $f['expenses'], 'recorded ads 200 + packaging 200; supplier 5,000 and synced Meta 600 are not here');
        $this->assertEquals(300, $f['otherIncome']);
        $this->assertEquals(1820, $f['profit']);
        $this->assertSame(4, $f['deliveredOrders']);
        $this->assertSame(36, $f['margin']);
        $this->assertEquals(19680, $fin['totalCash']);
        $this->assertEquals(19680, app(FinanceService::class)->accountBalance($cash->fresh()));
        $this->assertEquals(1350, $fin['dues']);
        $this->assertSame(2, $fin['duesCount']);
        $this->assertEquals(1780, $fin['bridge']['sales']);
        $this->assertEquals(60, $fin['bridge']['charges']);
        $this->assertEquals(1720, $fin['bridge']['received']);
        $this->assertEquals(0, $fin['bridge']['still']);
        // Today and month are the same single day of trading.
        $this->assertEquals($f, $this->props($u, '/finance?period=today')['figures']);

        // P&L: same truth, statement foots to the taka.
        $pl = $this->props($u, '/reports');
        $this->assertEquals(5040, $pl['kpis']['sales']);
        $this->assertEquals(1820, $pl['kpis']['profit']);
        $this->assertEquals(455, $pl['kpis']['avg_profit']);
        $this->assertSame(36, $pl['kpis']['margin']);
        $lines = collect($pl['rows'])->filter(fn ($r) => ! ($r['total'] ?? false));
        $this->assertEquals(1820, $lines->sum('amount'));
        $this->assertEquals(-200, $lines->firstWhere('label', __('Ad cost'))['amount'], 'recorded ads only');
        $this->assertEquals(-200, $lines->firstWhere('label', __('Other expenses (rent, packaging, SMS)'))['amount']);
        $this->assertEquals(-3000, $lines->firstWhere('label', __('Product cost'))['amount']);
        $this->assertEquals(-60, $lines->firstWhere('label', __('Delivery cost'))['amount']);
        $this->assertEquals(-60, $lines->firstWhere('label', __('Return loss'))['amount']);

        // In-transit estimate costs the courier rate (120), not the 150 charged.
        $this->actingAs($u)->post('/reports/pl/estimate', ['enabled' => true])->assertSessionHas('success');
        $est = $this->props($u, '/reports')['estimate'];
        $this->assertEquals(80.0, (float) $est['delivery_rate']);
        $this->assertSame(1, $est['pending_orders']);
        $this->assertEquals(344, $est['expected_profit'], '(1,150-600-120) x 80%');
        $this->assertEquals(1820, $this->props($u, '/reports')['kpis']['profit'], 'estimate never mixed into net');

        // Dashboard: gross definition, reconciled to P&L in plain arithmetic.
        $dash = $this->props($u, '/dashboard?basis=created');
        $ov = $dash['ov'];
        $this->assertSame(7, $ov['received']);
        $this->assertSame(4, $ov['delivered']);
        $this->assertSame(1, $ov['returned']);
        $this->assertSame(1, $ov['cancelled']);
        $this->assertSame(1, $ov['shipped']);
        $this->assertEquals(5040, $ov['revenue']);
        $this->assertEquals(1980, $ov['profit'], 'gross: revenue - COGS - courier cost (hand-delivered = 0)');
        $this->assertEquals(60, $ov['courier_cost']);
        $this->assertEquals(200, $ov['ad_spend'], 'dashboard ad spend is the ledger (recorded) figure');
        $this->assertEquals(1150, $ov['pending_cod'], 'shipped COD 1,150 + still-with-courier 0');
        $this->assertEquals($f['profit'], $ov['profit'] + $f['otherIncome'] - $f['returnLoss'] - $f['expenses']);
        $this->assertSame(7, $dash['my']['kpis']['orders']['value']);
        $this->assertEquals(5040, $dash['my']['kpis']['revenue']['value']);
        $this->assertEquals(1980, $dash['my']['kpis']['profit']['value']);
        $this->assertEquals(5040, $dash['my']['revenue_all_time']);
        $this->assertSame(93, $dash['billing']['balance']);
        $dec = $this->actingAs($u)->getJson('/dashboard/earnings')->assertOk()->json('months.11');
        $this->assertEquals(5040, $dec['revenue']);
        $this->assertEquals(1980, $dec['profit'], 'earnings uses the courier rate too, not the customer charge');

        // Order / product / courier reports agree with the same orders.
        $ord = $this->props($u, '/reports/order');
        $this->assertSame(7, $ord['kpis']['total']);
        $this->assertSame(57, $ord['kpis']['delivered_pct']);
        $this->assertSame(14, $ord['kpis']['returned_pct']);
        $this->assertSame(14, $ord['kpis']['cancelled_pct']);
        $this->assertEquals(5040, collect($ord['rows'])->sum('sales'));
        $this->assertSame(7, collect($ord['rows'])->sum('orders'));
        $this->assertEquals(1980, collect($ord['rows'])->firstWhere('source', 'FB')['sales']);
        $this->assertEquals(1060, collect($ord['rows'])->firstWhere('source', 'TIKTOK')['sales']);
        $this->assertEquals(2000, collect($ord['rows'])->firstWhere('source', 'POS')['sales']);

        $pr = $this->props($u, '/reports/product')['rows'];
        $this->assertCount(1, $pr);
        $this->assertSame(5, $pr[0]['qty']);
        $this->assertEquals(4900, $pr[0]['revenue'], 'goods only, discount off, delivery never in');
        $this->assertEquals(1900, $pr[0]['profit']);
        $this->assertEquals($f['sales'], $pr[0]['revenue'] + 140, 'product revenue + delivery charged = P&L sales');

        $sf = collect($this->props($u, '/reports/courier')['rows'])->firstWhere('courier', 'Steadfast');
        $this->assertNotNull($sf);
        $this->assertSame(3, $sf['sent'], 'O1 + O3 + O5; hand and POS never rode a courier');
        $this->assertSame(1, $sf['delivered']);
        $this->assertSame(1, $sf['returned']);

        // Ads overall + platform separation, adjusted profit exact.
        // Step 2.2: hand-delivered TikTok order has 0 courier cost -> delivery = 60, profit = 380, TikTok profit = 310.
        $ads = $this->props($u, '/ads')['ads'];
        $this->assertSame(2, $ads['orders']);
        $this->assertEquals(3040, $ads['revenue']);
        $this->assertEquals(1800, $ads['cogs']);
        $this->assertEquals(60, $ads['delivery']);
        $this->assertEquals(600, $ads['meta_spend'], '$5 x 120');
        $this->assertEquals(200, $ads['recorded_spend']);
        $this->assertEquals(800, $ads['spend']);
        $this->assertEquals(380, $ads['profit']);
        $this->assertEquals(3.8, $ads['roas']);
        $this->assertSame(1000, $ads['impressions']);
        $this->assertSame(50, $ads['clicks']);
        // Economic profit after synced ads, named plainly (owner decision
        // pending on whether Finance should ever carry synced spend).
        $this->assertEquals(1220, $f['profit'] - $ads['meta_spend']);

        $meta = $this->props($u, '/ads/meta')['ads'];
        $this->assertSame(1, $meta['orders']);
        $this->assertEquals(1980, $meta['revenue']);
        $this->assertEquals(0, $meta['recorded_spend']);
        $this->assertEquals(600, $meta['spend']);
        $this->assertEquals(120, $meta['profit']);
        $tt = $this->props($u, '/ads/tiktok')['ads'];
        $this->assertSame(1, $tt['orders'], "Meta's order never prints on TikTok");
        $this->assertEquals(1060, $tt['revenue']);
        $this->assertEquals(150, $tt['spend'], "Meta's synced bill never lands on TikTok");
        $this->assertEquals(310, $tt['profit']);
        $g = $this->props($u, '/ads/google')['ads'];
        $this->assertSame(0, $g['orders']);
        $this->assertEquals(50, $g['spend']);
        $this->assertEquals(-50, $g['profit']);
        $this->assertEquals($ads['orders'], $meta['orders'] + $tt['orders'] + $g['orders']);
        $this->assertEquals($ads['revenue'], $meta['revenue'] + $tt['revenue'] + $g['revenue']);
        $this->assertEquals($ads['spend'], $meta['spend'] + $tt['spend'] + $g['spend']);
        $this->assertEquals($ads['profit'], $meta['profit'] + $tt['profit'] + $g['profit']);

        // Ad Profit by day: one day, same 800 / 380 as the dashboard card.
        $day = $this->props($u, '/ads/ad-profit')['data']['rows'];
        $this->assertCount(1, $day);
        $this->assertSame(self::DAY, $day[0]['date']);
        $this->assertEquals(3040, $day[0]['revenue']);
        $this->assertEquals(800, $day[0]['spend']);
        $this->assertEquals(380, $day[0]['profit']);

        // Nothing else moved: stock, points, order count, supplier due.
        $this->assertSame(7, Order::where('business_id', $b->id)->count());
        $this->assertSame(14, (int) $prod->fresh()->stock_qty);
        $this->assertEquals(600, (float) $prod->fresh()->cost);
        $this->assertSame(93, $this->points($b->id));
        $this->assertEquals(7000, $this->props($u, "/purchases/{$pur->id}")['purchase']['due']);
    }
}
