<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Storefront;
use App\Models\FinanceAccount;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Supplier history: product history, supplier detail, ledger supplier, invoice totals. */
class SupplierHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): array
    {
        $b = Business::create(['name' => 'Hist '.uniqid(), 'public_id' => 'hist-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'hist-'.uniqid(), 'status' => 'published']);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);

        return [$b, $u];
    }

    private function props($u, string $url): array
    {
        return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_supplier_history_four_places_reconcile(): void
    {
        [$b, $u] = $this->shop();
        $s = Supplier::create(['business_id' => $b->id, 'name' => 'Baburhat Textile', 'phone' => '01711111111', 'terms_days' => 30]);
        $p = Product::create(['business_id' => $b->id, 'name' => 'Cotton Panjabi', 'sku' => 'CP-1', 'price' => 1250, 'cost' => 800, 'stock_qty' => 10, 'reserved_qty' => 0, 'alert_qty' => 2, 'is_active' => true, 'type' => 'single']);
        $account = FinanceAccount::create(['business_id' => $b->id, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 100000, 'active' => true]);

        // Two purchases of the same product at two prices.
        foreach ([[10, 700, '2026-12-01'], [10, 900, '2026-12-10']] as [$qty, $cost, $date]) {
            $this->actingAs($u)->post('/purchases', [
                'supplier_id' => $s->id, 'date' => $date,
                'items' => [['product_id' => $p->id, 'qty' => $qty, 'unit_cost' => $cost]],
            ])->assertSessionHas('success');
            $pur = Purchase::latest('id')->first();
            $item = $pur->items->first();
            $this->actingAs($u)->post("/purchases/{$pur->id}/receive", [
                'lines' => [$item->id => ['received' => $qty, 'damaged' => 0]],
            ])->assertSessionHas('success');
        }
        // Pay 6000 against the supplier (FIFO: first bill 7000 not fully covered).
        $this->actingAs($u)->post("/suppliers/{$s->id}/pay", [
            'amount' => 6000, 'account_id' => $account->id, 'date' => '2026-12-15',
        ])->assertSessionHas('success');

        // 1. Product history
        $hist = $this->props($u, "/inventory/products/{$p->id}/purchase-history");
        $this->assertSame(2, $hist['stats']['purchases']);
        $this->assertSame(20, $hist['stats']['qty_received']);
        $this->assertEquals(16000, $hist['stats']['total_cost']);
        $this->assertEquals(900, $hist['stats']['last_unit_cost']);
        $this->assertEquals(700, $hist['stats']['min_unit_cost']);
        $this->assertEquals(900, $hist['stats']['max_unit_cost']);
        $this->assertSame('Baburhat Textile', $hist['stats']['last_supplier']);
        $this->assertCount(2, $hist['rows']);
        // WAC: (10*800 + 10*700)/20 = 750, then (20*750 + 10*900)/30 = 800
        $this->assertEquals(800, (float) $p->fresh()->cost);
        $this->assertSame(30, $p->fresh()->stock_qty);

        // 2. Supplier detail
        $detail = $this->props($u, "/suppliers/{$s->id}");
        $this->assertEquals(16000, $detail['stats']['total_purchased']);
        $this->assertEquals(6000, $detail['stats']['paid']);
        $this->assertEquals(10000, $detail['stats']['due']);
        $this->assertSame('2026-12-10', $detail['stats']['last_purchase']);
        $this->assertCount(1, $detail['products']);
        $this->assertEquals(16000, $detail['products'][0]['total_cost']);
        $this->assertSame(20, $detail['products'][0]['qty_received']);
        $this->assertCount(2, $detail['purchases']);

        // 3. Stock ledger carries the supplier, filter works
        $ledger = $this->props($u, "/inventory/ledger?supplier={$s->id}");
        $rows = $ledger['rows']['data'];
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('Baburhat Textile', $row['supplier']['name']);
            $this->assertNotNull($row['purchase_id']);
        }
        $this->assertEqualsCanonicalizing([700.0, 900.0], array_map(fn ($r) => (float) $r['unit_cost'], $rows));
        $other = Supplier::create(['business_id' => $b->id, 'name' => 'Other', 'phone' => '018']);
        $this->assertCount(0, $this->props($u, "/inventory/ledger?supplier={$other->id}")['rows']['data']);
        // Purchase receipts are stock IN (regression: UI showed Out/-10)
        foreach ($rows as $row) { $this->assertSame('In', $row['direction']); }
        $this->assertNotEmpty($this->props($u, '/inventory/ledger?direction=in')['rows']['data']);

        // 4. Purchase invoice reconciles
        $first = Purchase::orderBy('id')->first();
        $show = $this->props($u, "/purchases/{$first->id}")['purchase'];
        $this->assertEquals(7000, $show['subtotal']);
        $this->assertEquals(0, $show['discount']);
        $this->assertEquals(7000, $show['total']);
        $this->assertEquals(6000, $show['paid']);
        $this->assertEquals(1000, $show['due']);
        $this->assertSame('01711111111', $show['supplier']['phone']);
    }

    public function test_tenant_isolation(): void
    {
        [$b, $u] = $this->shop();
        [$b2, $u2] = $this->shop();
        $s2 = Supplier::create(['business_id' => $b2->id, 'name' => 'Secret Supplier', 'phone' => '019']);
        $p2 = Product::create(['business_id' => $b2->id, 'name' => 'Secret Product', 'sku' => 'SP-1', 'price' => 100, 'cost' => 50, 'stock_qty' => 1, 'reserved_qty' => 0, 'alert_qty' => 1, 'is_active' => true, 'type' => 'single']);
        $this->actingAs($u)->get("/suppliers/{$s2->id}")->assertNotFound();
        $this->actingAs($u)->get("/inventory/products/{$p2->id}/purchase-history")->assertNotFound();
        $this->actingAs($u2)->get("/suppliers/{$s2->id}")->assertOk();
        $this->actingAs($u2)->get("/inventory/products/{$p2->id}/purchase-history")->assertOk();
    }
}
