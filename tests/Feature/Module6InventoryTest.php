<?php

namespace Tests\Feature;

use App\Http\Controllers\InventoryController;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Module 6 (Inventory) end-to-end CRUD, strict money/stock/WAC reconciliation
 * across Inventory + Supplier Purchase + Online Order + POS, SSRF guard (Q4-001),
 * cross-tenant isolation, and 3-context (Seller, Admin, View-as-Seller) verification.
 */
class Module6InventoryTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, string $email): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'INV' . str()->upper(str()->random(7)),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'email' => $email,
            'is_platform_admin' => false,
        ]);
        $cashAccount = FinanceAccount::create([
            'business_id' => $biz->id,
            'name' => 'Main Cash',
            'type' => 'cash',
            'opening_balance' => 50000,
        ]);
        // Starter product so StoreSetupGate treats this as an onboarded shop
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Starter Item',
            'sku' => 'START-' . $biz->id,
            'price' => 100,
            'cost' => 50,
            'stock_qty' => 5,
            'is_active' => true,
            'manage_stock' => true,
        ]);

        return [$biz, $user, $cashAccount];
    }

    public function test_inventory_crud_and_strict_money_stock_wac_reconciliation_across_purchase_order_and_pos(): void
    {
        [$bizA, $sellerA, $cashAcc] = $this->seedShop('Inventory Money Shop A', 'inv-a@test.local');
        [$bizB, $sellerB] = $this->seedShop('Inventory Money Shop B', 'inv-b@test.local');

        $this->actingAs($sellerA);

        // 1. Inventory Pages & Create Product (qty=10, cost=500, price=1000 => initial value 5,000)
        $this->get('/inventory/dashboard')->assertOk();
        $this->get('/inventory/products')->assertOk();
        $this->get('/inventory/products/create')->assertOk();

        $this->post('/inventory/products', [
            'name' => 'Premium Cotton Shirt',
            'sku' => 'INV-SHIRT-01',
            'price' => 1000,
            'cost' => 500,
            'stock_qty' => 10,
            'manage_stock' => true,
            'is_active' => true,
        ])->assertRedirect();

        $product = Product::where('business_id', $bizA->id)->where('sku', 'INV-SHIRT-01')->firstOrFail();
        $this->assertSame(10, (int) $product->stock_qty);
        $this->assertSame(500.0, (float) $product->cost);
        $this->assertSame(1000.0, (float) $product->price);

        // Update product metadata
        $this->patch("/inventory/products/{$product->id}", [
            'name' => 'Premium Cotton Shirt Updated',
            'sku' => 'INV-SHIRT-01',
            'price' => 1000,
            'cost' => 500,
        ])->assertRedirect();
        $product->refresh();
        $this->assertSame('Premium Cotton Shirt Updated', $product->name);

        // 2. Supplier Purchase + Receive -> Exact Weighted Average Cost (WAC) & Supplier Due Math
        // Buy 10 more @ 700 = 7,000.00 -> Expected WAC = (10*500 + 10*700) / 20 = 600.00; Value = 12,000.00
        $this->post('/suppliers', [
            'name' => 'Dhaka Textile Wholesale',
            'phone' => '01811223344',
            'address' => 'Islampur, Dhaka',
        ])->assertRedirect();
        $supplier = Supplier::where('business_id', $bizA->id)->latest('id')->firstOrFail();

        $this->post('/purchases', [
            'supplier_id' => $supplier->id,
            'date' => now()->toDateString(),
            'note' => 'Batch 2 restock',
            'items' => [
                ['product_id' => $product->id, 'qty' => 10, 'unit_cost' => 700],
            ],
        ])->assertRedirect();

        $purchase = Purchase::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertSame(7000.0, (float) $purchase->total);
        $this->assertSame(0.0, (float) $purchase->paidAmount());
        $this->assertSame(7000.0, (float) $purchase->due());

        // Receive all 10 units
        $pItem = $purchase->items()->firstOrFail();
        $this->post("/purchases/{$purchase->id}/receive", [
            'lines' => [
                $pItem->id => ['received' => 10, 'damaged' => 0],
            ],
        ])->assertRedirect();

        $product->refresh();
        $this->assertSame(20, (int) $product->stock_qty);
        $this->assertEqualsWithDelta(600.0, (float) $product->cost, 0.01, 'WAC must equal (10*500 + 10*700)/20 = 600');
        $this->assertEqualsWithDelta(12000.0, (float) $product->stock_qty * (float) $product->cost, 0.01);

        // Pay Supplier 3,000 from Main Cash -> Remaining Supplier Due must be exactly 4,000
        $this->post("/purchases/{$purchase->id}/pay", [
            'amount' => 3000,
            'account_id' => $cashAcc->id,
            'date' => now()->toDateString(),
            'note' => 'Partial supplier payment',
        ])->assertRedirect();
        $purchase->refresh();
        $this->assertEqualsWithDelta(3000.0, (float) $purchase->paidAmount(), 0.01);
        $this->assertEqualsWithDelta(4000.0, (float) $purchase->due(), 0.01);

        // 3. Online Order Create -> Approve -> Exact Stock Reservation & Bill Math
        // 2 units @ 1000 + 60 delivery = 2,060.00; reserved=2, available=18
        $this->post('/orders', [
            'customer_name' => 'Online Buyer',
            'customer_phone' => '01755667788',
            'customer_address' => 'Mirpur 10, Dhaka',
            'delivery_zone' => 'inside',
            'delivery_charge' => 60,
            'source' => 'Manual',
            'payment_method' => 'COD',
            'items' => [
                ['product_id' => $product->id, 'name' => $product->name, 'qty' => 2, 'price' => 1000],
            ],
        ])->assertRedirect();
        $onlineOrder = Order::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(2060.0, (float) $onlineOrder->grand_total, 0.01);

        $this->post("/orders/{$onlineOrder->id}/approve")->assertRedirect();
        $product->refresh();
        $this->assertSame(20, (int) $product->stock_qty);
        $this->assertSame(2, (int) $product->reserved_qty);
        $this->assertSame(18, $product->available());

        // 4. POS Counter Sales (Full Paid 1000, Partially Paid 400/600, Unpaid 0/1000)
        // Total POS bill = 3,000 | Collected = 1,400 | Due = 1,600 | Stock 20->17 | Available 18->15
        $rFull = $this->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 1000]],
            'customer_name' => 'POS Full Buyer',
        ])->assertCreated();
        $rPart = $this->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'Cash',
            'payments' => [['method' => 'Cash', 'amount' => 400]],
            'customer_name' => 'POS Partial Buyer',
            'customer_phone' => '01711000999',
        ])->assertCreated();
        $rUnp = $this->postJson('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'discount' => 0,
            'payment_method' => 'Due',
            'payments' => [],
            'customer_name' => 'POS Unpaid Buyer',
            'customer_phone' => '01722000999',
        ])->assertCreated();

        $posOrders = Order::where('business_id', $bizA->id)->where('source', 'POS')->get();
        $this->assertEqualsWithDelta(3000.0, (float) $posOrders->sum('grand_total'), 0.01);
        $this->assertEqualsWithDelta(1400.0, (float) $posOrders->sum('advance'), 0.01);
        $this->assertEqualsWithDelta(1600.0, (float) $posOrders->sum(fn ($o) => PosService::due($o)), 0.01);

        $product->refresh();
        $this->assertSame(17, (int) $product->stock_qty);
        $this->assertSame(15, $product->available());

        // 5. Inventory Ledger, Branches, Warranty & CSV Export
        $this->get('/inventory/ledger')->assertOk();
        $this->get('/inventory/branches')->assertOk();
        $this->post('/inventory/branches', ['name' => 'Uttara Branch', 'address' => 'Sector 7'])->assertRedirect();
        $this->get('/inventory/warranty')->assertOk();
        $this->get('/inventory/products/export?format=csv')->assertOk();

        // 6. Cross-tenant isolation: Shop B MUST be blocked (403/404) on Shop A's product
        $this->flushSession();
        $this->actingAs($sellerB);
        $this->assertTrue(in_array($this->patch("/inventory/products/{$product->id}", ['name' => 'Hacked', 'price' => 1])->getStatusCode(), [403, 404], true));
        $this->assertTrue(in_array($this->delete("/inventory/products/{$product->id}")->getStatusCode(), [403, 404], true));
    }

    public function test_q4_001_ssrf_guard_blocks_internal_and_non_http_urls_and_view_as_seller_accesses_inventory(): void
    {
        // Q4-001 SSRF Guard strict assertions
        $blockedUrls = [
            'http://127.0.0.1/secret.png',
            'http://localhost/admin.png',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.1/internal.jpg',
            'http://192.168.1.10/router.png',
            'http://172.16.0.5/private.webp',
            'http://[::1]/loopback.png',
            'file:///etc/passwd',
            'ftp://example.com/image.png',
            'javascript:alert(1)',
            '',
        ];
        foreach ($blockedUrls as $bad) {
            $this->assertFalse(
                InventoryController::isSafeRemoteImageUrl($bad),
                "SSRF guard MUST block unsafe URL: {$bad}"
            );
        }

        // Platform Admin in View-as-Seller accesses all Inventory pages cleanly
        [$bizA] = $this->seedShop('ViewAs Inventory Shop', 'va-inv@test.local');
        $admin = User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'email' => 'platform-inv@test.local',
            'is_platform_admin' => true,
        ]);

        $this->actingAs($admin);
        $this->post("/admin/sellers/{$bizA->id}/view")->assertRedirect();

        foreach (['/inventory/dashboard', '/inventory/products', '/inventory/ledger', '/inventory/branches', '/inventory/warranty'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_purchase_three_payment_modes_full_partial_unpaid_and_voucher(): void
    {
        [$bizA, $sellerA, $cashAcc] = $this->seedShop('Purchase 3Mode Shop', 'pur3@test.local');
        $product = Product::where('business_id', $bizA->id)->firstOrFail();
        $this->actingAs($sellerA);

        $this->post('/suppliers', [
            'name' => 'Bengal Fabrics Wholesale',
            'phone' => '01819223344',
            'address' => 'Islampur, Dhaka',
        ])->assertRedirect();
        $supplier = Supplier::where('business_id', $bizA->id)->latest('id')->firstOrFail();

        // 1. Full Paid Purchase (2 x 500 = 1000 -> paid 1000, due 0)
        $this->post('/purchases', [
            'supplier_id' => $supplier->id,
            'date' => now()->toDateString(),
            'payment_mode' => 'full_paid',
            'account_id' => $cashAcc->id,
            'items' => [['product_id' => $product->id, 'qty' => 2, 'unit_cost' => 500]],
        ])->assertRedirect();
        $fullPur = Purchase::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(1000.0, (float) $fullPur->total, 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $fullPur->paidAmount(), 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $fullPur->due(), 0.01);
        $this->get("/purchases/{$fullPur->id}/voucher")->assertOk()->assertSee('full_paid');

        // 2. Partially Paid Purchase (4 x 500 = 2000 -> paid 750, due 1250)
        $this->post('/purchases', [
            'supplier_id' => $supplier->id,
            'date' => now()->toDateString(),
            'payment_mode' => 'partially_paid',
            'paid_amount' => 750,
            'account_id' => $cashAcc->id,
            'items' => [['product_id' => $product->id, 'qty' => 4, 'unit_cost' => 500]],
        ])->assertRedirect();
        $partPur = Purchase::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(2000.0, (float) $partPur->total, 0.01);
        $this->assertEqualsWithDelta(750.0, (float) $partPur->paidAmount(), 0.01);
        $this->assertEqualsWithDelta(1250.0, (float) $partPur->due(), 0.01);
        $this->get("/purchases/{$partPur->id}/voucher")->assertOk()->assertSee('partially_paid');

        // 3. Unpaid Purchase (3 x 500 = 1500 -> paid 0, due 1500)
        $this->post('/purchases', [
            'supplier_id' => $supplier->id,
            'date' => now()->toDateString(),
            'payment_mode' => 'unpaid',
            'items' => [['product_id' => $product->id, 'qty' => 3, 'unit_cost' => 500]],
        ])->assertRedirect();
        $unpPur = Purchase::where('business_id', $bizA->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(1500.0, (float) $unpPur->total, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $unpPur->paidAmount(), 0.01);
        $this->assertEqualsWithDelta(1500.0, (float) $unpPur->due(), 0.01);
        $this->get("/purchases/{$unpPur->id}/voucher")->assertOk()->assertSee('unpaid');
    }
}
