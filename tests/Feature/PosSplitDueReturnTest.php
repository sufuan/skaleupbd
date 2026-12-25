<?php

// POS split payment, partial due, old-due lookup, category props and
// counter return/exchange (owner order 2026-12-19). The order row is
// the money truth: grand_total, advance = collected, due = the rest.

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\PosPayment;
use App\Models\PosReturn;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosSplitDueReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([1, 2] as $biz) {
            IntegrationConnection::create([
                'business_id' => $biz, 'platform' => 'woo', 'site_url' => 'https://testshop.example',
                'status' => 'pending', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
                'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
                'public_token' => 'tok_'.str_repeat($biz === 1 ? 'a' : 'b', 44), 'failure_count' => 0,
            ]);
            $pack = PointPack::create([
                'name' => 'Fund '.$biz, 'price_bdt' => 500, 'credits' => 100,
                'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
            ]);
            app(TokenService::class)->purchase($biz, $pack->id, 500, 'test', null, null);
        }
        $this->seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function product(string $name = 'Shirt', float $price = 500, int $stock = 10, ?int $cat = null): Product
    {
        return Product::create([
            'business_id' => 1, 'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)).'-'.random_int(100, 999),
            'price' => $price, 'cost' => $price * 0.6, 'stock_qty' => $stock,
            'is_active' => true, 'category_id' => $cat,
        ]);
    }

    private function sale(array $payload): array
    {
        return $this->actingAs($this->seller)->postJson('/pos', $payload)
            ->assertCreated()->json('sale');
    }

    public function test_split_payment_records_lines_and_collected_total(): void
    {
        $p = $this->product(price: 500);
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 2]],
            'payments' => [
                ['method' => 'Cash', 'amount' => 400],
                ['method' => 'bKash', 'amount' => 600, 'reference' => 'TRX123'],
            ],
        ]);
        $this->assertSame(1000.0, (float) $sale['total']);
        $this->assertSame(1000.0, (float) $sale['paid']);
        $this->assertSame(0.0, (float) $sale['due']);
        $this->assertSame('Split', $sale['payment_method']);
        $this->assertSame(2, PosPayment::where('order_id', $sale['id'])->count());
        $this->assertSame('TRX123', PosPayment::where('method', 'bKash')->value('reference'));
    }

    public function test_overpayment_and_walkin_due_are_refused(): void
    {
        $p = $this->product();
        // Mobile money has no change to give back: still refused. Cash
        // above the bill is the note tendered (the redesign screen sends
        // it and shows the change) - covered in PosCrudTest.
        $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payments' => [['method' => 'bKash', 'amount' => 600]],
        ])->assertUnprocessable();
        $this->actingAs($this->seller)->postJson('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 200]],
        ])->assertUnprocessable();
        $this->assertSame(0, Order::count());
        $this->assertSame(10, (int) $p->fresh()->stock_qty);
    }

    public function test_partial_due_lookup_and_collection(): void
    {
        $p = $this->product();
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 2]],
            'payments' => [['method' => 'Cash', 'amount' => 300]],
            'customer_name' => 'Rahim', 'customer_phone' => '01712345678',
        ]);
        $this->assertSame(700.0, (float) $sale['due']);

        // An online COD order for the same number is NOT a POS due.
        Order::create([
            'business_id' => 1, 'invoice_no' => 'ON1', 'customer_name' => 'Rahim',
            'customer_phone' => '01712345678', 'source' => 'WEB', 'status' => 'Delivered',
            'subtotal' => 900, 'grand_total' => 900, 'advance' => 0,
        ]);

        $lookup = $this->actingAs($this->seller)
            ->getJson('/pos/customer?phone=%2B8801712345678')->assertOk()->json();
        $this->assertTrue($lookup['found']);
        $this->assertSame(700.0, (float) $lookup['due_total']);
        $this->assertCount(1, $lookup['orders']);

        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/payments", [
            'payments' => [['method' => 'Cash', 'amount' => 200], ['method' => 'Nagad', 'amount' => 500]],
        ])->assertOk()->assertJsonPath('sale.due', 0);

        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/payments", [
            'method' => 'Cash', 'amount' => 10,
        ])->assertUnprocessable();
    }

    public function test_category_props_ride_the_pos_page(): void
    {
        $cat = ProductCategory::create(['business_id' => 1, 'name' => 'Panjabi']);
        ProductCategory::create(['business_id' => 2, 'name' => 'Other shop']);
        $this->product(cat: $cat->id);

        $this->actingAs($this->seller)->get('/pos')->assertOk()->assertInertia(fn ($page) => $page
            ->where('categories.0.name', 'Panjabi')
            ->where('categories.0.product_count', 1)
            ->count('categories', 1)
            ->where('products.0.category_id', $cat->id)
            ->where('products.0.category', 'Panjabi'));
    }

    public function test_partial_return_restocks_refunds_and_keeps_revenue_true(): void
    {
        $p = $this->product(price: 500);
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 2]],
            'discount' => 100, // bill 900, each shirt worth 450
            'payments' => [['method' => 'Cash', 'amount' => 900]],
        ]);
        $line = $sale['items'][0];

        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $line['order_item_id'], 'qty' => 1]],
            'reason' => 'Size', 'refund_method' => 'Cash',
        ])->assertCreated()->json();

        $this->assertSame(450.0, (float) $res['return']['returned_value']);
        $this->assertSame(450.0, (float) $res['return']['refund_amount']);
        $this->assertSame(450.0, (float) $res['sale']['total']);
        $this->assertSame(450.0, (float) $res['sale']['paid']);
        $this->assertSame('Delivered', $res['sale']['status']);
        $this->assertSame(9, (int) $p->fresh()->stock_qty);
        $this->assertSame(1, PosPayment::where('kind', 'refund')->count());

        // The same unit cannot be returned twice beyond what stands.
        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $line['order_item_id'], 'qty' => 2]],
        ])->assertUnprocessable();
    }

    public function test_return_clears_due_before_any_refund_and_full_return_closes_sale(): void
    {
        $p = $this->product(price: 500);
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 2]],
            'payments' => [['method' => 'Cash', 'amount' => 300]],
            'customer_phone' => '01712345678',
        ]);
        $line = $sale['items'][0];

        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $line['order_item_id'], 'qty' => 1]],
        ])->assertCreated()->json();
        $this->assertSame(0.0, (float) $res['return']['refund_amount']);
        $this->assertSame(200.0, (float) $res['sale']['due']);

        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $line['order_item_id'], 'qty' => 1]],
        ])->assertCreated()->json();
        $this->assertSame(300.0, (float) $res['return']['refund_amount']);
        $this->assertSame('Returned', $res['sale']['status']);
        $this->assertSame(0.0, (float) $res['sale']['total']);
        $this->assertSame(10, (int) $p->fresh()->stock_qty);
    }

    public function test_exchange_carries_credit_and_takes_only_the_difference(): void
    {
        $a = $this->product('Shirt', 500);
        $b = $this->product('Panjabi', 700);
        $sale = $this->sale([
            'items' => [['product_id' => $a->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 500]],
        ]);
        $before = BusinessWallet::where('business_id', 1)->value('balance');

        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
            'exchange_items' => [['product_id' => $b->id, 'qty' => 1]],
            'payments' => [['method' => 'bKash', 'amount' => 200]],
        ])->assertCreated()->json();

        $this->assertSame('exchange', $res['return']['type']);
        $this->assertSame(500.0, (float) $res['return']['credit_amount']);
        $this->assertSame(0.0, (float) $res['return']['refund_amount']);
        $this->assertSame('Returned', $res['sale']['status']);
        $this->assertSame(700.0, (float) $res['exchange_sale']['total']);
        $this->assertSame(700.0, (float) $res['exchange_sale']['paid']);
        $this->assertSame(10, (int) $a->fresh()->stock_qty);
        $this->assertSame(9, (int) $b->fresh()->stock_qty);
        // A new unique order entered the book, so its point is spent.
        $this->assertSame($before - 1, BusinessWallet::where('business_id', 1)->value('balance'));
        $this->assertSame(1, PosReturn::count());
    }

    public function test_cheaper_exchange_refunds_the_rest(): void
    {
        $a = $this->product('Panjabi', 700);
        $b = $this->product('Shirt', 500);
        $sale = $this->sale([
            'items' => [['product_id' => $a->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 700]],
        ]);
        $res = $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
            'exchange_items' => [['product_id' => $b->id, 'qty' => 1]],
        ])->assertCreated()->json();
        $this->assertSame(500.0, (float) $res['return']['credit_amount']);
        $this->assertSame(200.0, (float) $res['return']['refund_amount']);
        $this->assertSame(0.0, (float) $res['exchange_sale']['due']);
    }

    public function test_lookup_and_other_shops_sale_is_not_reachable(): void
    {
        $p = $this->product();
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payment_method' => 'Cash',
        ]);
        $this->actingAs($this->seller)->getJson('/pos/lookup?invoice='.$sale['invoice'])
            ->assertOk()->assertJsonPath('sale.id', $sale['id']);

        $other = User::factory()->create(['business_id' => 2, 'is_owner' => true]);
        $this->actingAs($other)->getJson('/pos/lookup?invoice='.$sale['invoice'])->assertNotFound();
        $this->actingAs($other)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
        ])->assertNotFound();
        $this->actingAs($other)->postJson("/pos/orders/{$sale['id']}/payments", [
            'method' => 'Cash', 'amount' => 10,
        ])->assertNotFound();
    }

    public function test_old_single_method_screen_still_pays_in_full(): void
    {
        $p = $this->product();
        $this->actingAs($this->seller)->post('/pos', [
            'items' => [['product_id' => $p->id, 'qty' => 1]],
            'payment_method' => 'bKash',
        ])->assertRedirect();
        $order = Order::firstOrFail();
        $this->assertSame(500.0, (float) $order->advance);
        $this->assertSame('bKash', $order->payment_method);
        $this->assertSame(1, PosPayment::count());
    }
    public function test_finance_sees_collected_money_once_through_split_due_and_refund(): void
    {
        FinanceAccount::create(['business_id' => 1, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        FinanceAccount::create(['business_id' => 1, 'name' => 'bKash', 'type' => 'mobile', 'active' => true]);
        $p = $this->product(price: 500);
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'qty' => 2]],
            'payments' => [['method' => 'Cash', 'amount' => 300], ['method' => 'bKash', 'amount' => 200]],
            'customer_phone' => '01712345678',
        ]);
        $live = fn () => FinanceTransaction::where('business_id', 1)
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->where('ref_type', 'order')->where('ref_id', $sale['id'])->get();
        $net = fn () => round(
            (float) $live()->where('direction', 'in')->sum('amount')
            - (float) $live()->where('direction', 'out')->sum('amount'),
            2
        );
        // Decision 5 (P0-5): split legs post 1 entry per leg into their matching accounts (Cash 300 + bKash 200 = 500).
        $this->assertCount(2, $live(), 'each split leg posts once into its matching account');
        $this->assertSame(500.0, $net());

        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/payments", [
            'method' => 'Cash', 'amount' => 500,
        ])->assertOk();
        $this->assertCount(3, $live(), 'due collection appends a new entry without voiding earlier legs');
        $this->assertSame(1000.0, $net());

        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
        ])->assertCreated();
        $this->assertSame(500.0, $net(), 'refund comes off collected income via an outbound refund leg');
    }
    public function test_variant_return_restocks_the_variant_and_failed_exchange_rolls_back(): void
    {
        $p = $this->product(price: 500, stock: 0);
        $v = ProductVariant::create(['product_id' => $p->id, 'business_id' => 1, 'name' => 'Size: L', 'price' => 550, 'stock_qty' => 5]);
        $sale = $this->sale([
            'items' => [['product_id' => $p->id, 'variant_id' => $v->id, 'qty' => 2]],
            'payment_method' => 'Cash',
        ]);
        $this->assertSame(3, (int) $v->fresh()->stock_qty);

        $empty = $this->product('Empty', 900, 0);
        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
            'exchange_items' => [['product_id' => $empty->id, 'qty' => 1]],
            'payments' => [['method' => 'Cash', 'amount' => 350]],
        ])->assertUnprocessable();
        $this->assertSame(3, (int) $v->fresh()->stock_qty, 'a failed exchange returns nothing');
        $this->assertSame(0, PosReturn::count());
        $this->assertSame(1100.0, (float) Order::find($sale['id'])->grand_total);

        $this->actingAs($this->seller)->postJson("/pos/orders/{$sale['id']}/return", [
            'items' => [['order_item_id' => $sale['items'][0]['order_item_id'], 'qty' => 1]],
        ])->assertCreated();
        $this->assertSame(4, (int) $v->fresh()->stock_qty);
    }
}
