<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ComboComponent;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockLedger;
use App\Models\StockTransfer;
use App\Models\Storefront;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Services\StockService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * INVENTORY module full pass (products CRUD itself is ProductsCrudTest):
 * dashboard counts, stock adjust in/out/damage, variant pools, ledger,
 * reconcile, branches, transfers, warranty, external stock/check.
 * Payloads are exactly what resources/js/Pages/Inventory/*.jsx sends
 * (strings and empty strings included). Admin own shop + view-as,
 * seller own shop, tenant isolation.
 */
class InventoryCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', '2026-12-21 10:00', 'Asia/Dhaka'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Business, User} */
    private function shop(): array
    {
        $biz = Business::create(['name' => 'Inv Shop '.uniqid(), 'public_id' => 'inv-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $biz->id, 'subdomain' => 'inv-'.uniqid(), 'status' => 'published']);
        $owner = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true, 'role' => 'admin', 'name' => 'Owner']);

        return [$biz, $owner];
    }

    private function product(int $biz, array $o = []): Product
    {
        return Product::create(array_merge([
            'business_id' => $biz, 'name' => 'Shirt '.uniqid(), 'sku' => 'SKU-'.uniqid(),
            'price' => 500, 'cost' => 300, 'stock_qty' => 10, 'reserved_qty' => 0,
            'alert_qty' => 5, 'is_active' => true, 'type' => 'single',
        ], $o));
    }

    private function props($user, string $url, array $session = []): array
    {
        return $this->actingAs($user)->withSession($session)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function ledgerRow(int $biz, Product $p, string $type, int $qty, array $o = []): StockLedger
    {
        return StockLedger::create(array_merge([
            'business_id' => $biz, 'product_id' => $p->id, 'type' => $type, 'qty' => $qty,
            'prev_stock' => 0, 'new_stock' => 0, 'unit_cost' => 300, 'value_impact' => 0,
            'reference' => 'T', 'created_at' => now(),
        ], $o));
    }

    // ---------------------------------------------------------- pages, empty

    public function test_seller_pages_open_empty_with_the_props_the_design_reads(): void
    {
        [, $owner] = $this->shop();

        $d = $this->props($owner, '/inventory/dashboard');
        $this->assertSame(['total' => 0, 'healthy' => 0, 'low' => 0, 'out' => 0, 'negative' => 0], $d['health']);
        $this->assertSame([], $d['lowStock']);
        $this->assertSame([], $d['attention']);
        $this->assertSame(0, $d['movement']['net']);

        $l = $this->props($owner, '/inventory/ledger');
        $this->assertSame(0, $l['rows']['total']);
        $this->assertSame(0, $l['cards']['closing']);
        $this->assertSame([], $l['findings']);
        $this->assertSame(100, $l['rail']['accuracy']);

        $b = $this->props($owner, '/inventory/branches');
        $this->assertSame([], $b['branches']);
        $this->assertFalse($b['branchStockEnabled']);
        $this->assertSame([], $b['transfers']);

        $w = $this->props($owner, '/inventory/warranty');
        $this->assertSame(['total' => 0, 'open' => 0, 'overdue' => 0, 'closed' => 0], $w['counts']);
        $this->assertNotEmpty($w['vocab']['resolutions']);
        $this->assertSame(7, $w['vocab']['turnaround_days']);

        $this->actingAs($owner)->get('/inventory/products')->assertOk();
        $this->actingAs($owner)->get('/inventory')->assertRedirect('/inventory/dashboard');
    }

    // ---------------------------------------------------------- admin

    public function test_platform_admin_own_shop_full_power_no_403(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        foreach (['/inventory/dashboard', '/inventory/products', '/inventory/ledger', '/inventory/branches', '/inventory/warranty'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
        $biz = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();
        $p = $this->product($biz->id, ['stock_qty' => 10]);
        $balanceBefore = BusinessWallet::where('business_id', $biz->id)->value('balance');

        $this->actingAs($admin)->post("/inventory/products/{$p->id}/adjust", ['delta' => 5, 'reason' => 'Manual Adjustment', 'note' => ''])
            ->assertSessionHas('success');
        $this->assertSame(15, (int) $p->fresh()->stock_qty);
        $this->actingAs($admin)->post('/inventory/branches', ['name' => 'HQ', 'type' => 'central', 'address' => '', 'phone' => '', 'is_active' => true])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post('/inventory/reconcile', ['counts' => [$p->id => '14']])->assertSessionHas('success');
        $this->assertSame(14, (int) $p->fresh()->stock_qty);
        $this->actingAs($admin)->post('/inventory/warranty', [
            'product_id' => (string) $p->id, 'customer_name' => 'Karim', 'customer_phone' => '0171',
            'serial_no' => '', 'invoice_no' => '', 'issue' => 'Dead', 'type' => 'Brand Warranty', 'received_date' => '',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('branches', ['business_id' => $biz->id, 'name' => 'HQ']);
        $this->assertDatabaseHas('warranty_claims', ['business_id' => $biz->id, 'customer_name' => 'Karim']);
        // Admin points are never deducted by inventory work.
        $this->assertSame($balanceBefore, BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    public function test_platform_admin_view_as_full_power_and_seller_points_untouched(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 10]);
        $admin = User::factory()->platformAdmin()->create();
        $session = [
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ];

        foreach (['/inventory/dashboard', '/inventory/ledger', '/inventory/branches', '/inventory/warranty'] as $url) {
            $this->actingAs($admin)->withSession($session)->get($url)->assertOk();
        }
        $this->actingAs($admin)->withSession($session)
            ->post("/inventory/products/{$p->id}/adjust", ['delta' => -3, 'reason' => 'Manual Adjustment', 'note' => 'count'])
            ->assertSessionHas('success');
        $this->actingAs($admin)->withSession($session)
            ->post('/inventory/branches', ['name' => 'Uttara', 'type' => 'store', 'address' => 'Dhaka', 'phone' => '017', 'is_active' => true])
            ->assertSessionHas('success');
        $this->actingAs($admin)->withSession($session)
            ->post('/inventory/warranty-settings', ['turnaround_days' => 3])->assertSessionHas('success');

        $this->assertSame(7, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('branches', ['business_id' => $biz->id, 'name' => 'Uttara']);
        $this->assertSame(3, $this->props($owner, '/inventory/warranty')['vocab']['turnaround_days']);
        $this->assertSame(500, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    // ---------------------------------------------------------- counts agree

    public function test_counts_agree_across_dashboard_products_and_ledger(): void
    {
        [$biz, $owner] = $this->shop();
        $a = $this->product($biz->id, ['name' => 'A Healthy', 'stock_qty' => 20, 'reserved_qty' => 2, 'price' => 500, 'cost' => 300]);
        $this->product($biz->id, ['name' => 'B Low', 'stock_qty' => 4, 'price' => 100, 'cost' => 60]);
        $this->product($biz->id, ['name' => 'C Out', 'stock_qty' => 0]);
        $d = $this->product($biz->id, ['name' => 'D Variants', 'stock_qty' => 0, 'price' => 800, 'cost' => 400]);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $d->id, 'name' => 'M', 'sku' => 'D-M', 'price' => 900, 'cost' => 500, 'stock_qty' => 6, 'reserved_qty' => 1]);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $d->id, 'name' => 'L', 'sku' => 'D-L', 'price' => null, 'cost' => null, 'stock_qty' => 4, 'reserved_qty' => 0]);
        $e = $this->product($biz->id, ['name' => 'E Combo', 'stock_qty' => 0, 'type' => 'combo', 'price' => 1200, 'cost' => 700]);
        ComboComponent::create(['business_id' => $biz->id, 'combo_product_id' => $e->id, 'component_product_id' => $a->id, 'qty' => 2]);
        $this->product($biz->id, ['name' => 'F Inactive', 'stock_qty' => 99, 'is_active' => false]);
        $this->product($biz->id, ['name' => 'G Negative', 'stock_qty' => 2, 'reserved_qty' => 5, 'price' => 100, 'cost' => 50]);
        [$other] = $this->shop();
        $this->product($other->id, ['name' => 'Foreign', 'stock_qty' => 777]);

        $dash = $this->props($owner, '/inventory/dashboard');
        // Active catalogue only, variant pools counted, combo = what it
        // can make (18/2=9). Inactive and foreign never inflate a card.
        $this->assertSame(['total' => 6, 'healthy' => 3, 'low' => 1, 'out' => 1, 'negative' => 1], $dash['health']);
        $this->assertCount(1, $dash['lowStock']);
        $this->assertSame('B Low', $dash['lowStock'][0]['name']);
        $this->assertCount(1, $dash['outStock']);

        $prods = $this->props($owner, '/inventory/products');
        $this->assertSame($dash['health']['total'], $prods['summary']['products']);
        // 20+4+0+(6+4)+0+2: variant units are real units on hand.
        $this->assertSame(36, $prods['summary']['total_stock']);
        // Server-side valuation: variant own cost/price, else the product's.
        $this->assertEqualsWithDelta(10940.0, (float) $prods['summary']['cost_value'], 0.01);
        $this->assertEqualsWithDelta(10940.0, (float) $prods['summary']['est_value'], 0.01);
        $this->assertEqualsWithDelta(19200.0, (float) $prods['summary']['sell_value'], 0.01);
        $this->assertSame($dash['health']['out'] + $dash['health']['negative'], $prods['summary']['out_of_stock']);

        $ledger = $this->props($owner, '/inventory/ledger');
        $this->assertSame(36, $ledger['cards']['closing'], 'ledger closing = products total stock');
        $this->assertSame(1, $ledger['insights']['low_stock']);
        $this->assertSame(2, $ledger['insights']['stockout_risk']);
    }

    public function test_dashboard_movement_purchased_is_purchases_only_and_net_is_real(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 50]);
        $this->ledgerRow($biz->id, $p, 'ship_out', 10);
        $this->ledgerRow($biz->id, $p, 'return_in', 3);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 20, ['reason' => 'Purchase Receive', 'reference' => 'PUR-1']);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 5, ['reason' => 'Quick Stock', 'reference' => 'PUR-2']);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 7, ['reason' => 'Manual Adjustment']);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 40, ['reason' => 'Initial Stock']);
        $this->ledgerRow($biz->id, $p, 'adjust_out', 2);
        $this->ledgerRow($biz->id, $p, 'damage', 1);
        $this->ledgerRow($biz->id, $p, 'transfer_in', 5);
        $this->ledgerRow($biz->id, $p, 'transfer_out', 5);
        $this->ledgerRow($biz->id, $p, 'ship_out', 99, ['created_at' => now()->subDays(9)]);

        $m = $this->props($owner, '/inventory/dashboard')['movement'];
        $this->assertSame(10, $m['sold']);
        $this->assertSame(25, $m['purchased'], 'manual/initial adjustments are not purchases');
        $this->assertSame(3, $m['returns']);
        // Real signed change in 7 days: +25+7+40+3-10-2-1, transfers net 0.
        $this->assertSame(62, $m['net']);
    }

    public function test_ledger_cards_exclude_transfers_and_include_variant_movements(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 50]);
        $v = $this->product($biz->id, ['stock_qty' => 0]);
        $var = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $v->id, 'name' => 'M', 'stock_qty' => 6]);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 30);
        $this->ledgerRow($biz->id, $p, 'ship_out', 10);
        $this->ledgerRow($biz->id, $p, 'damage', 1);
        $this->ledgerRow($biz->id, $p, 'transfer_in', 5);
        $this->ledgerRow($biz->id, $p, 'transfer_out', 5);
        $this->ledgerRow($biz->id, $v, 'adjust_in', 6, ['variant_id' => $var->id]);

        $c = $this->props($owner, '/inventory/ledger')['cards'];
        $this->assertSame(36, $c['stock_in'], 'a transfer between own branches is not stock in');
        $this->assertSame(10, $c['stock_out']);
        $this->assertSame(1, $c['damage']);
        $this->assertSame(56, $c['closing']);
        $this->assertSame($c['closing'] - 25, $c['opening']); // net +36-11
    }

    // ---------------------------------------------------------- adjust

    public function test_adjust_in_out_ledger_readback_floor_and_validation(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 10, 'reserved_qty' => 4, 'cost' => 300]);

        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => 15, 'reason' => 'Found in store', 'note' => 'shelf 2'])
            ->assertSessionHas('success');
        $this->assertSame(25, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', [
            'business_id' => $biz->id, 'product_id' => $p->id, 'type' => 'adjust_in', 'qty' => 15,
            'prev_stock' => 10, 'new_stock' => 25, 'reason' => 'Found in store', 'note' => 'shelf 2',
            'user_id' => $owner->id, 'unit_cost' => 300, 'value_impact' => 4500,
        ]);

        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => -5, 'reason' => 'Manual Adjustment', 'note' => ''])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('stock_ledger', ['product_id' => $p->id, 'type' => 'adjust_out', 'qty' => 5, 'prev_stock' => 25, 'new_stock' => 20, 'value_impact' => -1500]);

        // Floor: below zero, and into reserved - refused, nothing written.
        $rows = StockLedger::count();
        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => -21, 'reason' => 'x'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => -17, 'reason' => 'x'])->assertSessionHas('error');
        $this->assertSame(20, (int) $p->fresh()->stock_qty);
        $this->assertSame($rows, StockLedger::count());

        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => 0])->assertSessionHasErrors('delta');
        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", [])->assertSessionHasErrors('delta');
        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => 'abc'])->assertSessionHasErrors('delta');

        [$other] = $this->shop();
        $foreign = $this->product($other->id);
        $this->actingAs($owner)->post("/inventory/products/{$foreign->id}/adjust", ['delta' => 1])->assertForbidden();
    }

    public function test_adjust_refuses_variant_and_combo_parents_and_variant_pool_moves(): void
    {
        [$biz, $owner] = $this->shop();
        $base = $this->product($biz->id, ['stock_qty' => 20]);
        $v = $this->product($biz->id, ['stock_qty' => 0]);
        $var = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $v->id, 'name' => 'M', 'sku' => 'V-M', 'price' => 900, 'cost' => 500, 'stock_qty' => 6, 'reserved_qty' => 1]);
        $combo = $this->product($biz->id, ['stock_qty' => 0, 'type' => 'combo']);
        ComboComponent::create(['business_id' => $biz->id, 'combo_product_id' => $combo->id, 'component_product_id' => $base->id, 'qty' => 1]);

        // The Ledger dropdown offers every product; the parent pools of a
        // variant product / recipe combo are not sellable stock.
        $this->actingAs($owner)->post("/inventory/products/{$v->id}/adjust", ['delta' => 10, 'reason' => 'Manual Adjustment'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/inventory/products/{$combo->id}/adjust", ['delta' => 10, 'reason' => 'Manual Adjustment'])->assertSessionHas('error');
        $this->assertSame(0, (int) $v->fresh()->stock_qty);
        $this->assertSame(0, (int) $combo->fresh()->stock_qty);

        // Variant stock itself moves through the variant edit, ledgered.
        $this->actingAs($owner)->patch("/inventory/variants/{$var->id}", [
            'name' => 'M', 'sku' => 'V-M', 'price' => 900, 'cost' => 500, 'stock_delta' => 4, 'reason' => 'Manual Adjustment',
        ])->assertSessionHas('success');
        $this->assertSame(10, (int) $var->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', ['variant_id' => $var->id, 'type' => 'adjust_in', 'qty' => 4, 'prev_stock' => 6, 'new_stock' => 10, 'value_impact' => 2000]);
        $this->actingAs($owner)->patch("/inventory/variants/{$var->id}", ['name' => 'M', 'stock_delta' => -10])->assertSessionHas('error');
        $this->assertSame(10, (int) $var->fresh()->stock_qty);
    }

    public function test_damage_books_damage_type_and_never_below_floor(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 10, 'reserved_qty' => 3, 'cost' => 300]);
        $stock = app(StockService::class);

        $stock->damage($p, 2, 'water', $owner);
        $this->assertSame(8, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', ['product_id' => $p->id, 'type' => 'damage', 'qty' => 2, 'prev_stock' => 10, 'new_stock' => 8, 'value_impact' => -600]);

        foreach ([9, 6, 0, -1] as $bad) { // below zero / into reserved / nonsense
            try {
                $stock->damage($p->fresh(), $bad, null, $owner);
                $this->fail("damage({$bad}) should be refused");
            } catch (\RuntimeException) {
            }
        }
        $this->assertSame(8, (int) $p->fresh()->stock_qty);
        $this->assertSame(2, $this->props($owner, '/inventory/ledger')['cards']['damage']);
        $this->assertSame(1, $this->props($owner, '/inventory/ledger?type=damage')['rows']['total']);
    }

    // ---------------------------------------------------------- ledger filters

    public function test_ledger_search_type_direction_and_variant_sku(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['name' => 'Blue Shirt', 'sku' => 'BLU-1']);
        $q = $this->product($biz->id, ['name' => 'Red Pant', 'sku' => 'RED-1']);
        $var = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $q->id, 'name' => 'XL', 'sku' => 'RED-XL', 'stock_qty' => 3]);
        $this->ledgerRow($biz->id, $p, 'adjust_in', 5, ['user_id' => $owner->id, 'reason' => 'Manual Adjustment']);
        $this->ledgerRow($biz->id, $p, 'ship_out', 2);
        $this->ledgerRow($biz->id, $q, 'adjust_in', 3, ['variant_id' => $var->id]);
        $this->ledgerRow($biz->id, $q, 'reserve', 1);
        [$other] = $this->shop();
        $this->ledgerRow($other->id, $this->product($other->id, ['name' => 'Blue Foreign']), 'adjust_in', 9);

        $this->assertSame(4, $this->props($owner, '/inventory/ledger')['rows']['total']);
        $this->assertSame(2, $this->props($owner, '/inventory/ledger?search=Blue')['rows']['total']);
        $this->assertSame(2, $this->props($owner, '/inventory/ledger?search=BLU-1')['rows']['total']);
        // Placeholder says SKU / Variant / Product: variant SKU must find it.
        $this->assertSame(1, $this->props($owner, '/inventory/ledger?search=RED-XL')['rows']['total']);
        $this->assertSame(1, $this->props($owner, '/inventory/ledger?type=ship_out')['rows']['total']);
        $this->assertSame(2, $this->props($owner, '/inventory/ledger?direction=in')['rows']['total']);
        $this->assertSame(1, $this->props($owner, '/inventory/ledger?direction=out')['rows']['total']);
        $this->assertSame(0, $this->props($owner, '/inventory/ledger?type=bogus')['rows']['total']);
        $row = $this->props($owner, '/inventory/ledger?type=reserve')['rows']['data'][0];
        $this->assertSame('Hold', $row['direction']);
    }

    public function test_products_search_finds_barcode_too(): void
    {
        [$biz, $owner] = $this->shop();
        $this->product($biz->id, ['name' => 'Shirt', 'sku' => 'S1', 'barcode' => '8901234']);
        $this->product($biz->id, ['name' => 'Pant', 'sku' => 'P1']);
        $this->assertSame(1, $this->props($owner, '/inventory/products?search=8901234')['products']['total']);
        $this->assertSame(1, $this->props($owner, '/inventory/products?search=S1')['products']['total']);
    }

    // ---------------------------------------------------------- reconcile

    public function test_reconcile_blanks_empty_reserved_and_derived_pools(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 10]);
        $q = $this->product($biz->id, ['stock_qty' => 8, 'reserved_qty' => 5]);
        $v = $this->product($biz->id, ['stock_qty' => 0]);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $v->id, 'name' => 'M', 'stock_qty' => 6]);
        [$other] = $this->shop();
        $foreign = $this->product($other->id, ['stock_qty' => 10]);

        // Nothing typed, and a typed-then-cleared box (''), must not 422
        // the whole save away invisibly.
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => []])->assertSessionHas('error');
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$p->id => '13', $q->id => '']])
            ->assertSessionHas('success');
        $this->assertSame(13, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', ['product_id' => $p->id, 'type' => 'adjust_in', 'qty' => 3, 'reason' => 'Stock Reconciliation']);

        // Count below reserved refused; other rows still save.
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$p->id => '12', $q->id => '2']])
            ->assertSessionHas('error');
        $this->assertSame(12, (int) $p->fresh()->stock_qty);
        $this->assertSame(8, (int) $q->fresh()->stock_qty);

        // Variant parent is not a physical pool; foreign id changes nothing.
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$v->id => '10']])->assertSessionHas('error');
        $this->assertSame(0, (int) $v->fresh()->stock_qty);
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$foreign->id => '1']]);
        $this->assertSame(10, (int) $foreign->fresh()->stock_qty);
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$p->id => '-1']])->assertSessionHasErrors();
        // Same count = no ledger noise.
        $rows = StockLedger::count();
        $this->actingAs($owner)->post('/inventory/reconcile', ['counts' => [$p->id => '12']])->assertSessionHas('success');
        $this->assertSame($rows, StockLedger::count());
    }

    // ---------------------------------------------------------- branches

    public function test_branches_crud_toggle_and_off_derivation(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 30]);

        // Exact BranchForm payload, empty strings included.
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'Main Warehouse', 'type' => 'warehouse', 'address' => 'Tejgaon', 'phone' => '0171', 'is_active' => true])
            ->assertSessionHas('success');
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'Uttara Store', 'type' => 'store', 'address' => '', 'phone' => '', 'is_active' => true])
            ->assertSessionHas('success');
        $this->actingAs($owner)->post('/inventory/branches', ['name' => '', 'type' => 'store'])->assertSessionHasErrors('name');
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'X', 'type' => 'garage'])->assertSessionHasErrors('type');
        [$wh, $store] = Branch::where('business_id', $biz->id)->orderBy('id')->get()->all();

        // Stale branch_stock while OFF must not be presented as fact -
        // neither on Branches nor on the Dashboard warehouse lookup.
        BranchStock::create(['business_id' => $biz->id, 'branch_id' => $store->id, 'product_id' => $p->id, 'qty' => 999]);
        $b = $this->props($owner, '/inventory/branches');
        $this->assertSame(['branches' => 2, 'stores' => 1, 'warehouses' => 1, 'central' => 0], $b['stats']);
        $this->assertSame(30, collect($b['branches'])->firstWhere('id', $wh->id)['total_qty']);
        $this->assertSame(0, collect($b['branches'])->firstWhere('id', $store->id)['total_qty']);
        $dashStock = $this->props($owner, '/inventory/dashboard')['branchStock'];
        $this->assertSame(30, collect($dashStock[$wh->id] ?? [])->firstWhere('product_id', $p->id)['qty'] ?? null);
        $this->assertEmpty($dashStock[$store->id] ?? []);

        // Edit, deactivate, set central (the page's own buttons).
        $this->actingAs($owner)->patch("/inventory/branches/{$store->id}", ['name' => 'Uttara Outlet', 'type' => 'store', 'address' => 'Sector 7', 'phone' => '018', 'is_active' => true])
            ->assertSessionHas('success');
        $this->actingAs($owner)->patch("/inventory/branches/{$wh->id}", ['name' => 'Main Warehouse', 'type' => 'central', 'address' => 'Tejgaon', 'phone' => '0171', 'is_active' => true])
            ->assertSessionHas('success');
        $this->assertSame('central', $wh->fresh()->type);
        $this->assertSame('Sector 7', $store->fresh()->address);

        // Toggle ON re-derives from products; the 999 is gone.
        $this->actingAs($owner)->post('/inventory/branches/toggle-stock', [])->assertSessionHas('success');
        $b = $this->props($owner, '/inventory/branches');
        $this->assertTrue($b['branchStockEnabled']);
        $this->assertSame(30, (int) BranchStock::where('business_id', $biz->id)->sum('qty'));

        // Stock-holding branch cannot be deleted; empty one can.
        $this->actingAs($owner)->delete("/inventory/branches/{$wh->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('branches', ['id' => $wh->id]);
        $this->actingAs($owner)->delete("/inventory/branches/{$store->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('branches', ['id' => $store->id]);

        [$other] = $this->shop();
        $foreign = Branch::create(['business_id' => $other->id, 'name' => 'F', 'type' => 'store']);
        $this->actingAs($owner)->patch("/inventory/branches/{$foreign->id}", ['name' => 'Hacked', 'type' => 'store'])->assertForbidden();
        $this->actingAs($owner)->delete("/inventory/branches/{$foreign->id}")->assertForbidden();

        // Toggle back OFF.
        $this->actingAs($owner)->post('/inventory/branches/toggle-stock', [])->assertSessionHas('success');
        $this->assertFalse($this->props($owner, '/inventory/branches')['branchStockEnabled']);
    }

    // ---------------------------------------------------------- transfers

    /** @return array{Branch, Branch} */
    private function twoBranchesOn($owner, int $biz): array
    {
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'Central', 'type' => 'central', 'address' => '', 'phone' => '', 'is_active' => true]);
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'Store', 'type' => 'store', 'address' => '', 'phone' => '', 'is_active' => true]);
        $this->actingAs($owner)->post('/inventory/branches/toggle-stock', []);

        return Branch::where('business_id', $biz)->orderBy('id')->get()->all();
    }

    public function test_transfer_lifecycle_availability_and_terminal_states(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 30, 'reserved_qty' => 5]);

        // While branch stock is OFF a transfer moves nothing the seller
        // can see (and toggle-ON would wipe it): refuse honestly.
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'A', 'type' => 'central', 'address' => '', 'phone' => '', 'is_active' => true]);
        $this->actingAs($owner)->post('/inventory/branches', ['name' => 'B', 'type' => 'store', 'address' => '', 'phone' => '', 'is_active' => true]);
        [$a, $b] = Branch::where('business_id', $biz->id)->orderBy('id')->get()->all();
        $form = fn ($qty) => ['from_branch_id' => (string) $a->id, 'to_branch_id' => (string) $b->id, 'product_id' => (string) $p->id, 'qty' => (string) $qty, 'cartons' => '', 'note' => ''];
        $this->actingAs($owner)->post('/inventory/transfers', $form(5))->assertSessionHas('error');
        $this->assertSame(0, StockTransfer::count());

        $this->actingAs($owner)->post('/inventory/branches/toggle-stock', []);
        // Default branch owes 5 reserved: only 25 transferable.
        $this->actingAs($owner)->post('/inventory/transfers', $form(26))->assertSessionHas('error');
        $this->actingAs($owner)->post('/inventory/transfers', array_merge($form(10), ['cartons' => '2', 'note' => 'weekly']))
            ->assertSessionHas('success');
        $t = StockTransfer::firstOrFail();
        $this->assertSame(['sent', 10, 2, 'weekly'], [$t->status, (int) $t->qty, (int) $t->cartons, $t->note]);
        $this->assertSame(20, (int) BranchStock::where('branch_id', $a->id)->where('product_id', $p->id)->value('qty'));
        $this->assertSame(10, (int) BranchStock::where('branch_id', $b->id)->where('product_id', $p->id)->value('qty'));
        $this->assertSame(30, (int) $p->fresh()->stock_qty, 'pool total never changes on a transfer');
        $this->assertDatabaseHas('stock_ledger', ['type' => 'transfer_out', 'branch_id' => $a->id, 'qty' => 10, 'reference' => 'TRF-'.$t->id]);
        $this->assertDatabaseHas('stock_ledger', ['type' => 'transfer_in', 'branch_id' => $b->id, 'qty' => 10]);

        // A branch with a sent transfer cannot vanish from under it.
        $this->actingAs($owner)->delete("/inventory/branches/{$b->id}")->assertSessionHas('error');

        // Received is terminal: cancelling after receipt must not just
        // relabel it while the units stay at the receiver.
        $this->actingAs($owner)->patch("/inventory/transfers/{$t->id}", ['status' => 'received'])->assertSessionHas('success');
        $this->actingAs($owner)->patch("/inventory/transfers/{$t->id}", ['status' => 'cancelled'])->assertSessionHas('error');
        $this->assertSame('received', $t->fresh()->status);
        $this->assertSame(10, (int) BranchStock::where('branch_id', $b->id)->value('qty'));

        // Cancel a sent one: units come back, second cancel refused.
        $this->actingAs($owner)->post('/inventory/transfers', $form(4))->assertSessionHas('success');
        $t2 = StockTransfer::orderByDesc('id')->firstOrFail();
        $this->actingAs($owner)->patch("/inventory/transfers/{$t2->id}", ['status' => 'cancelled'])->assertSessionHas('success');
        $this->assertSame(20, (int) BranchStock::where('branch_id', $a->id)->value('qty'));
        $this->assertSame(10, (int) BranchStock::where('branch_id', $b->id)->value('qty'));
        $this->actingAs($owner)->patch("/inventory/transfers/{$t2->id}", ['status' => 'cancelled'])->assertSessionHas('error');
        $this->actingAs($owner)->patch("/inventory/transfers/{$t2->id}", ['status' => 'received'])->assertSessionHas('error');

        // Cancel refused when the receiver no longer holds the units.
        $this->actingAs($owner)->post('/inventory/transfers', $form(6))->assertSessionHas('success');
        $t3 = StockTransfer::orderByDesc('id')->firstOrFail();
        BranchStock::where('branch_id', $b->id)->update(['qty' => 2]); // sold / moved on
        $this->actingAs($owner)->patch("/inventory/transfers/{$t3->id}", ['status' => 'cancelled'])->assertSessionHas('error');
        $this->assertSame('sent', $t3->fresh()->status);

        // Validation + isolation.
        $this->actingAs($owner)->post('/inventory/transfers', array_merge($form(1), ['to_branch_id' => (string) $a->id]))->assertSessionHasErrors('to_branch_id');
        $this->actingAs($owner)->post('/inventory/transfers', $form(0))->assertSessionHasErrors('qty');
        [$other] = $this->shop();
        $fb = Branch::create(['business_id' => $other->id, 'name' => 'F', 'type' => 'store']);
        $fp = $this->product($other->id, ['stock_qty' => 50]);
        $this->actingAs($owner)->post('/inventory/transfers', array_merge($form(1), ['to_branch_id' => (string) $fb->id]))->assertSessionHasErrors('to_branch_id');
        $this->actingAs($owner)->post('/inventory/transfers', array_merge($form(1), ['product_id' => (string) $fp->id]))->assertNotFound();
        $ft = StockTransfer::create(['business_id' => $other->id, 'from_branch_id' => $fb->id, 'to_branch_id' => $fb->id, 'product_id' => $fp->id, 'qty' => 1, 'status' => 'sent']);
        $this->actingAs($owner)->patch("/inventory/transfers/{$ft->id}", ['status' => 'received'])->assertForbidden();
    }

    public function test_branch_stock_stays_in_sync_with_adjustments(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 30]);
        [$a, $b] = $this->twoBranchesOn($owner, $biz->id);
        $this->actingAs($owner)->post('/inventory/transfers', [
            'from_branch_id' => (string) $a->id, 'to_branch_id' => (string) $b->id,
            'product_id' => (string) $p->id, 'qty' => '25', 'cartons' => '', 'note' => '',
        ])->assertSessionHas('success');
        // Consume more than the default branch holds: no branch goes
        // negative and the sum still equals the pool.
        $this->actingAs($owner)->post("/inventory/products/{$p->id}/adjust", ['delta' => -12, 'reason' => 'Manual Adjustment'])->assertSessionHas('success');
        $this->assertSame(18, (int) $p->fresh()->stock_qty);
        $this->assertSame(18, (int) BranchStock::where('product_id', $p->id)->sum('qty'));
        $this->assertSame(0, BranchStock::where('product_id', $p->id)->where('qty', '<', 0)->count());
    }

    // ---------------------------------------------------------- warranty

    public function test_warranty_claim_lifecycle_search_and_counts(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 10, 'price' => 5000]);

        $this->actingAs($owner)->post('/inventory/warranty', [
            'product_id' => (string) $p->id, 'customer_name' => 'Rahim Uddin', 'customer_phone' => '01711111111',
            'serial_no' => 'SN-9', 'invoice_no' => 'INV-1', 'issue' => 'No power', 'type' => 'Brand Warranty', 'received_date' => '2026-12-10',
        ])->assertSessionHas('success');
        $c = WarrantyClaim::firstOrFail();
        $this->assertSame('WC-0001', $c->claim_no);
        $this->assertSame('2026-12-17', (string) $c->due_date, 'received + 7 turnaround days');
        $this->assertSame('received', $c->status);

        $this->actingAs($owner)->post('/inventory/warranty', ['customer_name' => '', 'issue' => ''])->assertSessionHasErrors(['customer_name', 'issue']);
        [$other] = $this->shop();
        $fp = $this->product($other->id);
        $this->actingAs($owner)->post('/inventory/warranty', ['product_id' => $fp->id, 'customer_name' => 'X', 'issue' => 'Y'])->assertSessionHasErrors('product_id');

        $w = $this->props($owner, '/inventory/warranty');
        $this->assertSame(['total' => 1, 'open' => 1, 'overdue' => 1, 'closed' => 0], $w['counts']); // today 21 Dec
        $this->assertTrue($w['claims']['data'][0]['overdue']);
        $this->assertSame(1, $this->props($owner, '/inventory/warranty?search=SN-9')['claims']['total']);
        $this->assertSame(1, $this->props($owner, '/inventory/warranty?search=Rahim')['claims']['total']);
        $this->assertSame(1, $this->props($owner, '/inventory/warranty?status=overdue')['claims']['total']);
        $this->assertSame(0, $this->props($owner, '/inventory/warranty?status=closed')['claims']['total']);

        $act = fn ($o) => array_merge(['status' => 'in_repair', 'resolution' => '', 'reject_reason' => '', 'cancel_reason' => '', 'note' => ''], $o);
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act([]))->assertSessionHas('success');
        // Closing needs a real vocabulary resolution.
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act(['status' => 'closed']))->assertSessionHasErrors('resolution');
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act(['status' => 'closed', 'resolution' => 'Banana']))->assertSessionHasErrors('resolution');
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act(['status' => 'bogus']))->assertSessionHasErrors('status');
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act(['status' => 'closed', 'resolution' => 'Repaired', 'note' => 'board fixed']))
            ->assertSessionHas('success');
        $this->assertSame('2026-12-21', (string) $c->fresh()->closed_date);
        $this->assertSame(10, (int) $p->fresh()->stock_qty, 'a repair consumes no unit');

        // Reopen clears the closed date.
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", $act(['status' => 'in_repair', 'resolution' => 'Repaired']))->assertSessionHas('success');
        $this->assertNull($c->fresh()->closed_date);

        $fc = WarrantyClaim::create(['business_id' => $other->id, 'claim_no' => 'WC-0001', 'customer_name' => 'F', 'issue' => 'x', 'status' => 'received']);
        $this->actingAs($owner)->patch("/inventory/warranty/{$fc->id}", $act([]))->assertForbidden();
        $this->assertSame(1, $this->props($owner, '/inventory/warranty')['counts']['total']);
    }

    public function test_warranty_replaced_and_refunded_have_real_effects_once(): void
    {
        [$biz, $owner] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 3, 'price' => 5000]);
        $mk = function ($name, $pid) use ($owner) {
            $this->actingAs($owner)->post('/inventory/warranty', [
                'product_id' => $pid ? (string) $pid : '', 'customer_name' => $name, 'customer_phone' => '',
                'serial_no' => '', 'invoice_no' => '', 'issue' => 'Dead', 'type' => 'Brand Warranty', 'received_date' => '',
            ])->assertSessionHas('success');

            return WarrantyClaim::orderByDesc('id')->firstOrFail();
        };
        $close = fn ($c, $r) => $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", [
            'status' => 'closed', 'resolution' => $r, 'reject_reason' => '', 'cancel_reason' => '', 'note' => '',
        ]);

        $c = $mk('Replaced Guy', $p->id);
        $close($c, 'Replaced')->assertSessionHas('success');
        $this->assertSame(2, (int) $p->fresh()->stock_qty);
        $this->assertDatabaseHas('stock_ledger', ['product_id' => $p->id, 'type' => 'adjust_out', 'qty' => 1, 'reference' => 'WARRANTY-'.$c->claim_no]);
        // Reopen + re-close never consumes a second unit.
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", ['status' => 'in_repair', 'resolution' => 'Replaced', 'reject_reason' => '', 'cancel_reason' => '', 'note' => '']);
        $close($c, 'Replaced')->assertSessionHas('success');
        $this->assertSame(2, (int) $p->fresh()->stock_qty);

        // No product / no unit: refused, claim untouched.
        $c2 = $mk('No Product', null);
        $close($c2, 'Replaced')->assertSessionHas('error');
        $this->assertSame('received', $c2->fresh()->status);
        $empty = $this->product($biz->id, ['stock_qty' => 0]);
        $c3 = $mk('Empty Shelf', $empty->id);
        $close($c3, 'Replaced')->assertSessionHas('error');
        $this->assertSame('received', $c3->fresh()->status);

        // Refund needs a finance account, then posts the money out once.
        $c4 = $mk('Refund Guy', $p->id);
        $close($c4, 'Refunded')->assertSessionHas('error');
        $this->assertSame('received', $c4->fresh()->status);
        FinanceAccount::create(['business_id' => $biz->id, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        $close($c4, 'Refunded')->assertSessionHas('success');
        $txn = FinanceTransaction::where('business_id', $biz->id)->where('source', 'warranty')->get();
        $this->assertCount(1, $txn);
        $this->assertEqualsWithDelta(5000.0, (float) $txn[0]->amount, 0.01);
        $this->assertSame('out', $txn[0]->direction);
    }

    public function test_warranty_settings_save_readback_and_clearing_terms(): void
    {
        [$biz, $owner] = $this->shop();
        $payload = [
            'default_period' => '1 Year', 'default_type' => 'Repair', 'terms' => 'No water damage.',
            'types' => ['Brand Warranty', 'Shop Warranty'],
            'resolutions' => ['Repaired', 'Replaced', 'Refunded', 'No Fault Found', 'Exchanged'],
            'reject_reasons' => ['Physical Damage'], 'cancel_reasons' => ['Duplicate Claim'],
            'turnaround_days' => 5,
        ];
        $this->actingAs($owner)->post('/inventory/warranty-settings', $payload)->assertSessionHas('success');
        $v = $this->props($owner, '/inventory/warranty')['vocab'];
        $this->assertSame('No water damage.', $v['terms']);
        $this->assertSame(5, $v['turnaround_days']);
        $this->assertContains('Exchanged', $v['resolutions']);
        $this->assertSame('1 Year', $v['default_period']);

        // Turnaround drives the next claim's due date; new resolution works.
        $this->actingAs($owner)->post('/inventory/warranty', ['customer_name' => 'A', 'issue' => 'x', 'received_date' => '2026-12-21'])->assertSessionHas('success');
        $c = WarrantyClaim::firstOrFail();
        $this->assertSame('2026-12-26', (string) $c->due_date);
        $this->actingAs($owner)->patch("/inventory/warranty/{$c->id}", ['status' => 'closed', 'resolution' => 'Exchanged'])->assertSessionHas('success');

        // Clearing the terms box must actually clear it.
        $this->actingAs($owner)->post('/inventory/warranty-settings', array_merge($payload, ['terms' => '']))->assertSessionHas('success');
        $this->assertSame('', $this->props($owner, '/inventory/warranty')['vocab']['terms'] ?? '');

        $this->actingAs($owner)->post('/inventory/warranty-settings', ['turnaround_days' => 0])->assertSessionHasErrors('turnaround_days');
        $this->actingAs($owner)->post('/inventory/warranty-settings', ['resolutions' => []])->assertSessionHasErrors('resolutions');
        $this->actingAs($owner)->post('/inventory/warranty-settings', ['types' => [['nested']]])->assertSessionHasErrors();

        // Settings are per shop.
        [, $otherOwner] = $this->shop();
        $this->assertSame(7, $this->props($otherOwner, '/inventory/warranty')['vocab']['turnaround_days']);
    }

    // ---------------------------------------------------------- external stock/check

    public function test_external_stock_check_variant_combo_and_isolation(): void
    {
        [$biz] = $this->shop();
        $p = $this->product($biz->id, ['stock_qty' => 20, 'reserved_qty' => 2]);
        $v = $this->product($biz->id, ['stock_qty' => 0]);
        $var = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $v->id, 'name' => 'M', 'stock_qty' => 6, 'reserved_qty' => 1]);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $v->id, 'name' => 'L', 'stock_qty' => 4]);
        $combo = $this->product($biz->id, ['stock_qty' => 0, 'type' => 'combo']);
        ComboComponent::create(['business_id' => $biz->id, 'combo_product_id' => $combo->id, 'component_product_id' => $p->id, 'qty' => 2]);
        [$other] = $this->shop();
        $foreign = $this->product($other->id, ['stock_qty' => 777]);

        $conn = DB::table('integration_connections')->insertGetId([
            'business_id' => $biz->id, 'platform' => 'custom', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([
            ['P1', '', $p->id, null], ['V1', '', $v->id, null], ['V1', 'm', $v->id, $var->id],
            ['C1', '', $combo->id, null], ['F1', '', $foreign->id, null],
        ] as [$eid, $vid, $pid, $variantId]) {
            DB::table('external_products')->insert([
                'connection_id' => $conn, 'external_id' => $eid, 'external_variation_id' => $vid,
                'product_id' => $pid, 'variant_id' => $variantId, 'state' => 'matched',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $raw = 'sk_'.str_repeat('b', 48);
        ApiKey::create(['business_id' => $biz->id, 'key_hash' => hash('sha256', $raw), 'last4' => substr($raw, -4), 'scopes' => ['stock.read']]);

        $res = $this->withHeaders(['x-api-key' => $raw])->postJson('/api/external/v1/stock/check', ['items' => [
            ['externalId' => 'P1'], ['externalId' => 'V1'], ['externalId' => 'V1', 'variationId' => 'm'],
            ['externalId' => 'C1'], ['externalId' => 'F1'], ['externalId' => 'GHOST'],
        ]])->assertSuccessful();
        $items = collect($res->json('data.items'));
        $get = fn ($e, $vid = '') => $items->first(fn ($i) => $i['externalId'] === $e && $i['variationId'] === $vid);
        $this->assertSame(18, $get('P1')['available']);
        $this->assertSame(9, $get('V1')['available'], 'variant parent = sum of variant pools, not its 0 row');
        $this->assertSame(5, $get('V1', 'm')['available']);
        $this->assertSame(9, $get('C1')['available']);
        $this->assertNull($get('F1')['available'], 'a mapping can never read another shop');
        $this->assertFalse($get('GHOST')['matched']);

        $this->withHeaders(['x-api-key' => $raw])->postJson('/api/external/v1/stock/check', ['items' => []])->assertStatus(422);
        $this->withHeaders(['x-api-key' => 'sk_'.str_repeat('z', 48)])->postJson('/api/external/v1/stock/check', ['items' => [['externalId' => 'P1']]])->assertStatus(401);
    }

    public function test_inventory_settings_cartons_and_branch_stock_rederive(): void
    {
        [$biz, $owner] = $this->shop();
        $prod = $this->product($biz->id, ['stock_qty' => 30]);
        $branch = Branch::create(['business_id' => $biz->id, 'name' => 'Main', 'type' => 'central', 'is_active' => true]);
        BranchStock::create(['business_id' => $biz->id, 'branch_id' => $branch->id, 'product_id' => $prod->id, 'qty' => 999]);

        $this->actingAs($owner)->post('/settings/inventory', [
            'branch_stock_enabled' => true, 'warehouse_cartons' => true,
            'stock_management_disabled' => false, 'valuation' => 'average_cost',
        ])->assertSessionHas('success');
        $b = $this->props($owner, '/inventory/branches');
        $this->assertTrue($b['branchStockEnabled']);
        $this->assertTrue($b['cartonsEnabled']);
        $this->assertSame(30, (int) BranchStock::where('business_id', $biz->id)->sum('qty'), 'settings switch re-derives like the Branches toggle');
        $this->actingAs($owner)->post('/settings/inventory', [
            'branch_stock_enabled' => true, 'warehouse_cartons' => true,
            'stock_management_disabled' => false, 'valuation' => 'fifo',
        ])->assertSessionHasErrors('valuation');
    }
}
