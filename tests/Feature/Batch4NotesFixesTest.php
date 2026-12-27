<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Support\DhakaTime;
use App\Support\RouteRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Batch4NotesFixesTest extends TestCase
{
    use RefreshDatabase;

    private function setupSeller(): array
    {
        $biz = Business::create([
            'name' => 'Batch4 Pilot Shop',
            'public_id' => 'b4-pilot-' . uniqid(),
            'status' => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 327,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'b4-pilot-' . uniqid(),
            'status' => 'published',
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        $account = FinanceAccount::create([
            'business_id' => $biz->id,
            'name' => 'Cash Counter',
            'type' => 'cash',
            'opening_balance' => 0,
            'active' => true,
        ]);

        return [$biz, $user, $account];
    }

    public function test_note_27_reports_is_a_single_sidebar_menu_and_ledger_is_unlisted(): void
    {
        [, $user] = $this->setupSeller();
        $menu = RouteRegistry::menuFor($user);
        $items = collect($menu['sections'])->flatMap(fn ($s) => $s['items']);
        $reports = $items->firstWhere('label', 'Reports');

        $this->assertNotNull($reports, 'Reports menu item must exist');
        $this->assertSame('/reports', $reports['href']);
        $this->assertArrayNotHasKey('children', $reports, 'Reports must be a single menu with no dropdown children');

        // Dedicated drill-down route must NOT appear in sidebar menu
        $allHrefs = $items->flatMap(function ($it) {
            $out = [$it['href'] ?? null];
            foreach ($it['children'] ?? [] as $c) {
                if (is_array($c) && isset($c['href'])) {
                    $out[] = $c['href'];
                }
            }

            return $out;
        })->filter()->all();
        $this->assertNotContains('/dashboard/ledger', $allHrefs);
    }

    public function test_note_26_and_27_daily_summary_exact_reconciliation_pnl_card_and_ledger_drilldown(): void
    {
        [$biz, $user, $account] = $this->setupSeller();
        $today = DhakaTime::today();

        $prod = Product::create([
            'business_id' => $biz->id,
            'name' => 'Premium Panjabi',
            'sku' => 'PNJ-B4',
            'price' => 1000,
            'cost' => 400,
            'stock_qty' => 20,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        // Order 1 (POS Full Paid: 1000, cost 400)
        $o1 = Order::create([
            'business_id' => $biz->id, 'invoice_no' => 'OB1', 'source' => 'POS', 'status' => 'Delivered',
            'customer_name' => 'Walk-in', 'customer_phone' => '01710000001',
            'subtotal' => 1000, 'discount' => 0, 'delivery_charge' => 0, 'advance' => 1000, 'grand_total' => 1000,
            'approved_at' => now(), 'delivered_at' => now(),
        ]);
        $o1->items()->create(['product_id' => $prod->id, 'name' => 'Premium Panjabi', 'sku' => 'PNJ-B4', 'qty' => 1, 'price' => 1000, 'cost' => 400]);

        // Order 2 (POS Partially Paid: 1000, paid 400, due 600, cost 400)
        $o2 = Order::create([
            'business_id' => $biz->id, 'invoice_no' => 'OB2', 'source' => 'POS', 'status' => 'Delivered',
            'customer_name' => 'Karim', 'customer_phone' => '01710000002',
            'subtotal' => 1000, 'discount' => 0, 'delivery_charge' => 0, 'advance' => 400, 'grand_total' => 1000,
            'approved_at' => now(), 'delivered_at' => now(),
        ]);
        $o2->items()->create(['product_id' => $prod->id, 'name' => 'Premium Panjabi', 'sku' => 'PNJ-B4', 'qty' => 1, 'price' => 1000, 'cost' => 400]);

        // Order 3 (Web Delivered: 910, paid 910, cost 453)
        $o3 = Order::create([
            'business_id' => $biz->id, 'invoice_no' => 'OB3', 'source' => 'WEB', 'status' => 'Delivered',
            'customer_name' => 'Nadia', 'customer_phone' => '01710000003',
            'subtotal' => 910, 'discount' => 0, 'delivery_charge' => 0, 'advance' => 0, 'grand_total' => 910,
            'approved_at' => now(), 'delivered_at' => now(),
        ]);
        $o3->items()->create(['product_id' => $prod->id, 'name' => 'Silk Kurta', 'sku' => 'KRT-B4', 'qty' => 1, 'price' => 910, 'cost' => 453]);

        // Finance inflows: POS 1000 + POS 400 + Web 910 = 2310
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'ref_type' => 'order', 'ref_id' => $o1->id, 'direction' => 'in', 'type' => 'pos_sale', 'source' => 'pos', 'amount' => 1000, 'txn_date' => $today, 'note' => 'POS #OB1']);
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'ref_type' => 'order', 'ref_id' => $o2->id, 'direction' => 'in', 'type' => 'pos_sale', 'source' => 'pos', 'amount' => 400, 'txn_date' => $today, 'note' => 'POS #OB2 partial']);
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'ref_type' => 'order', 'ref_id' => $o3->id, 'direction' => 'in', 'type' => 'cod_received', 'source' => 'order', 'amount' => 910, 'txn_date' => $today, 'note' => 'Web #OB3 COD']);

        // Supplier payments: 200 + 100 + 50 = 350
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense', 'source' => 'purchase', 'amount' => 200, 'txn_date' => $today, 'note' => 'Supplier bill #1']);
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense', 'source' => 'purchase', 'amount' => 100, 'txn_date' => $today, 'note' => 'Supplier bill #2']);
        FinanceTransaction::create(['business_id' => $biz->id, 'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense', 'source' => 'purchase', 'amount' => 50, 'txn_date' => $today, 'note' => 'Supplier bill #3']);

        // Assert Dashboard exact reconciliation (Note 26 + Note 27)
        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('dailySummary.sales_total', 2910)
                ->where('dailySummary.sales_orders_count', 3)
                ->where('dailySummary.sales_units_count', 3)
                ->where('dailySummary.cash_in', 2310)
                ->where('dailySummary.pos_received', 1400)
                ->where('dailySummary.web_received', 910)
                ->where('dailySummary.customer_due', 600)
                ->where('dailySummary.due_orders.0.invoice', 'OB2')
                ->where('dailySummary.cash_out', 350)
                ->where('dailySummary.supplier_paid', 350)
                ->where('dailySummary.profit', 1657)
                ->where('dailySummary.cogs', 1253)
                ->where('dailySummary.net_cash_hand', 1960)
                ->where('dashboardPnl.today.orders_count', 3)
                ->where('dashboardPnl.today.units_count', 3)
                ->where('dashboardPnl.today.net_profit', 1657)
                ->has('dashboardPnl.yesterday')
            );

        // Dedicated unlisted drill-down page (/dashboard/ledger) works for every section & filter
        foreach (['sales', 'cash_in', 'customer_due', 'expenses', 'profit', 'cash_hand', 'orders'] as $sec) {
            $this->actingAs($user)
                ->get("/dashboard/ledger?section={$sec}&preset=today")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('DashboardLedger')
                    ->where('section', $sec)
                    ->where('data.summary.sales_total', 2910)
                    ->where('data.summary.net_cash_hand', 1960)
                );
        }

        // Channel filter works cleanly
        $this->actingAs($user)
            ->get('/dashboard/ledger?section=orders&preset=7d&channel=pos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('DashboardLedger')
                ->where('channel', 'pos')
                ->has('data.orders', 2)
            );

        // Reports P&L includes quantity & unit average details
        $this->actingAs($user)
            ->get('/reports?preset=today')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Pl')
                ->where('tiers.0.key', 'revenue')
                ->where('tiers.0.orders_count', 3)
                ->where('tiers.0.units_count', 3)
                ->where('tiers.1.key', 'cogs')
                ->where('tiers.1.units_count', 3)
            );
    }
}
