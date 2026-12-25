<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\User;
use App\Services\FinanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 0.6 Characterization Tests:
 * Protects existing correct behavior across Steps 1-5:
 * 1. Order creation entry points (Web /orders and POS /pos/sales) keep server-side
 *    price/total recomputation, stock reservation/deduction, and 1-point wallet deduction.
 * 2. Seeded Finance Dashboard baseline numbers remain deterministic and unbroken.
 */
class FinanceStep0CharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC')); // 12:00 Asia/Dhaka

        $this->biz = Business::create([
            'name' => 'Char Shop',
            'public_id' => 'char-shop',
            'status' => 'approved',
        ]);
        Storefront::create([
            'business_id' => $this->biz->id,
            'subdomain' => 'char-shop-'.uniqid(),
            'status' => 'published',
        ]);
        BusinessWallet::create([
            'business_id' => $this->biz->id,
            'balance' => 100,
            'status' => 'active',
            'first_purchase_at' => now(),
        ]);
        foreach ([['FB', 'Facebook'], ['WEB', 'Website'], ['POS', 'POS (Counter Sale)']] as $i => [$c, $l]) {
            OrderSource::create([
                'business_id' => $this->biz->id,
                'code' => $c,
                'label' => $l,
                'is_visible' => true,
                'sort' => $i,
            ]);
        }
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
        $this->product = Product::create([
            'business_id' => $this->biz->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CHAR-PNJ-1',
            'price' => 1250,
            'cost' => 700,
            'stock_qty' => 20,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_order_creation_recomputes_totals_reserves_stock_and_deducts_point(): void
    {
        FinanceAccount::create([
            'business_id' => $this->biz->id,
            'name' => 'Shop Cash Drawer',
            'type' => 'cash',
            'opening_balance' => 5000,
            'sort' => 0,
        ]);

        $res = $this->actingAs($this->owner)->post('/orders', [
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01712345678',
            'customer_email' => 'rahim@example.com',
            'customer_address' => 'House 10, Road 4, Mirpur',
            'district' => 'Dhaka',
            'area' => 'Mirpur',
            'source' => 'Facebook',
            'delivery_method' => 'Pathao',
            'shipping_note' => '',
            'delivery_note' => '',
            'preorder_reason' => '',
            'notify_date' => '',
            'discount' => 100,
            'delivery_charge' => 60,
            'advance' => 200,
            'txn_id' => 'TXN-CHAR-1',
            'tags' => [],
            'payment_method' => 'bKash',
            'reference_link' => '',
            'invoice_prefix' => 'OB',
            'items' => [[
                'product_id' => $this->product->id,
                'variant_id' => null,
                'name' => 'Cotton Panjabi',
                'sku' => 'CHAR-PNJ-1',
                'qty' => 2,
                'price' => 1250,
            ]],
            'attachment' => null,
        ]);

        $res->assertRedirect();

        $order = Order::where('business_id', $this->biz->id)->latest('id')->firstOrFail();
        // Server-side recomputation: 2 * 1250 = 2500 subtotal, -100 discount + 60 delivery = 2460 grand_total
        $this->assertEquals(2500.0, (float) $order->subtotal);
        $this->assertEquals(2460.0, (float) $order->grand_total);
        $this->assertEquals(200.0, (float) $order->advance);

        // Pending order does not reserve stock yet; approving into Processing reserves 2 units
        $this->assertSame(0, (int) $this->product->fresh()->reserved_qty);
        $this->actingAs($this->owner)->post("/orders/{$order->id}/approve")->assertRedirect();
        $this->assertSame(2, (int) $this->product->fresh()->reserved_qty);

        // 1 point deducted from business wallet (100 -> 99)
        $this->assertSame(99, (int) BusinessWallet::where('business_id', $this->biz->id)->value('balance'));
    }

    public function test_pos_sale_recomputes_totals_deducts_stock_and_wallet_point(): void
    {
        FinanceAccount::create([
            'business_id' => $this->biz->id,
            'name' => 'Shop Cash Drawer',
            'type' => 'cash',
            'opening_balance' => 5000,
            'sort' => 0,
        ]);

        $res = $this->actingAs($this->owner)->postJson('/pos', [
            'customer_name' => 'Walk-in Buyer',
            'customer_phone' => '01812345678',
            'payment_method' => 'Cash',
            'payment_status' => 'paid',
            'discount' => 50,
            'items' => [[
                'product_id' => $this->product->id,
                'variant_id' => null,
                'qty' => 3,
                // Attempt tampered lower price; server must use catalog price (1250)
                'price' => 1,
            ]],
        ]);

        $res->assertCreated();

        $order = Order::where('business_id', $this->biz->id)->where('source', 'POS')->latest('id')->firstOrFail();
        $this->assertEquals(3750.0, (float) $order->subtotal);
        $this->assertEquals(3700.0, (float) $order->grand_total);
        $this->assertSame('Delivered', $order->status);

        // Stock decremented by 3 (20 -> 17)
        $this->assertSame(17, (int) $this->product->fresh()->stock_qty);

        // 1 point deducted (100 -> 99)
        $this->assertSame(99, (int) BusinessWallet::where('business_id', $this->biz->id)->value('balance'));
    }

    public function test_finance_dashboard_seeded_scenario_numbers_characterization(): void
    {
        // Trigger default category seeding
        $this->actingAs($this->owner)->get('/finance')->assertOk();

        $cash = FinanceAccount::create([
            'business_id' => $this->biz->id,
            'name' => 'Shop Cash Drawer',
            'type' => 'cash',
            'opening_balance' => 10000,
            'sort' => 0,
        ]);
        $bank = FinanceAccount::create([
            'business_id' => $this->biz->id,
            'name' => 'Business Bank',
            'type' => 'bank',
            'opening_balance' => 25000,
            'sort' => 1,
        ]);

        $rentCat = FinanceCategory::where('business_id', $this->biz->id)->where('name', 'ভাড়া')->firstOrFail();
        $otherIncCat = FinanceCategory::where('business_id', $this->biz->id)->where('name', 'অন্য আয়')->firstOrFail();

        // Manual expense: ৳2,000 from Cash
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'expense',
            'amount' => 2000,
            'account_id' => $cash->id,
            'category_id' => $rentCat->id,
            'note' => 'Shop rent',
            'txn_date' => '2026-12-20',
        ])->assertSessionHas('success');

        // Manual other income: ৳500 into Bank
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'income',
            'amount' => 500,
            'account_id' => $bank->id,
            'category_id' => $otherIncCat->id,
            'note' => 'Scrap box sale',
            'txn_date' => '2026-12-20',
        ])->assertSessionHas('success');

        // Transfer ৳3,000 from Cash -> Bank (net cash change = 0)
        $this->actingAs($this->owner)->post('/finance/transactions', [
            'kind' => 'transfer',
            'amount' => 3000,
            'account_id' => $cash->id,
            'to_account_id' => $bank->id,
            'note' => 'Bank deposit',
            'txn_date' => '2026-12-20',
        ])->assertSessionHas('success');

        // Delivered order (no courier): subtotal 2500, delivery 0, grand_total 2500, COGS 1400
        $order = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'CHAR-9001',
            'customer_name' => 'Salma',
            'customer_phone' => '01912345678',
            'customer_address' => 'Dhanmondi',
            'district' => 'Dhaka',
            'status' => 'Delivered',
            'source' => 'FB',
            'subtotal' => 2500,
            'discount' => 0,
            'delivery_charge' => 0,
            'advance' => 0,
            'grand_total' => 2500,
            'approved_at' => now(),
            'delivered_at' => now(),
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CHAR-PNJ-1',
            'qty' => 2,
            'price' => 1250,
            'cost' => 700,
        ]);

        $props = $this->actingAs($this->owner)->get('/finance')->assertOk()->viewData('page')['props'];

        // Account balances: Cash = 10000 - 2000 - 3000 = 5000; Bank = 25000 + 500 + 3000 = 28500; Total = 33500
        $fin = app(FinanceService::class);
        $this->assertEquals(5000.0, $fin->accountBalance($cash->fresh()));
        $this->assertEquals(28500.0, $fin->accountBalance($bank->fresh()));
        $this->assertEquals(33500.0, (float) $props['totalCash']);

        // P&L: Sales 2500, COGS 1400, Other Income 500, Expenses 2000 -> Net Profit = 2500 + 500 - 1400 - 2000 = -400
        $this->assertEquals(2500.0, (float) $props['figures']['sales']);
        $this->assertEquals(1400.0, (float) $props['figures']['productCost']);
        $this->assertEquals(500.0, (float) $props['figures']['otherIncome']);
        $this->assertEquals(2000.0, (float) $props['figures']['expenses']);
        $this->assertEquals(-400.0, (float) $props['figures']['profit']);

        // Simple product inventory valuation: 20 * 700 = 14000
        $this->assertEquals(14000.0, (float) $props['inventoryValue']);
    }
}
