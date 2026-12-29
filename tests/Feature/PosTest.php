<?php

// POS counter sales (owner order 2026-12-08): an offline sale is an
// ordinary order (source POS) in the SAME inventory and ledger as
// online sales - stock moves once, the point is spent once, and the
// money shows in the same reports.

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosTest extends TestCase
{
    use RefreshDatabase;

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
        }
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    private function fund(int $biz = 1): void
    {
        $pack = PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        app(TokenService::class)->purchase($biz, $pack->id, 500, 'test', null, null);
    }

    private function product(int $stock = 10, float $price = 500): Product
    {
        return Product::create([
            'business_id' => 1, 'name' => 'Counter Shirt', 'sku' => 'CS-1',
            'price' => $price, 'cost' => 300, 'stock_qty' => $stock, 'is_active' => true,
        ]);
    }

    public function test_counter_sale_completes_and_moves_stock_and_points_once(): void
    {
        $this->fund();
        $seller = $this->seller();
        $product = $this->product(10, 500);
        $before = BusinessWallet::where('business_id', 1)->value('balance');

        $res = $this->actingAs($seller)->post('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'payment_method' => 'Cash',
        ]);
        $order = Order::where('business_id', 1)->firstOrFail();
        $res->assertRedirect('/pos?sale='.$order->id);

        $this->assertSame('POS', $order->source);
        $this->assertSame('Delivered', $order->status);
        $this->assertSame(1000.0, (float) $order->grand_total);
        $this->assertSame(1000.0, (float) $order->advance);
        $this->assertSame('Cash', $order->payment_method);

        $product->refresh();
        $this->assertSame(8, (int) $product->stock_qty, 'sold units leave the shelf');
        $this->assertSame(0, (int) $product->reserved_qty, 'nothing stays reserved after a counter sale');

        $after = BusinessWallet::where('business_id', 1)->value('balance');
        $this->assertSame($before, $after, 'POS counter sale must not deduct any points');
        $this->assertSame(0, DB::table('token_ledger')->where('business_id', 1)->where('kind', 'deduct')->count());

        $this->actingAs($seller)->get('/pos')->assertOk()
            ->assertInertia(fn ($page) => $page->where('today.count', 1)->where('today.total', 1000));
    }

    public function test_counter_sale_refuses_more_than_the_shelf_holds(): void
    {
        $this->fund();
        $seller = $this->seller();
        $product = $this->product(1, 500);
        $before = BusinessWallet::where('business_id', 1)->value('balance');

        $this->actingAs($seller)->post('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 2]],
            'payment_method' => 'Cash',
        ])->assertSessionHas('error');

        $this->assertSame(0, Order::where('business_id', 1)->count());
        $this->assertSame(1, (int) $product->fresh()->stock_qty);
        $this->assertSame($before, BusinessWallet::where('business_id', 1)->value('balance'));
    }

    public function test_zero_balance_still_allows_pos_counter_sales(): void
    {
        // Owner rule (2026-12-29): points apply ONLY to web/online orders,
        // never to POS counter sales. A wallet at zero balance can still
        // complete POS sales and deducts nothing.
        BusinessWallet::create(['business_id' => 2, 'balance' => 0, 'status' => 'active']);
        $seller = $this->seller(2);
        $product = Product::create([
            'business_id' => 2, 'name' => 'Shop Two Item', 'sku' => 'S2-1',
            'price' => 100, 'cost' => 50, 'stock_qty' => 5, 'is_active' => true,
        ]);

        $this->actingAs($seller)->post('/pos', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'payment_method' => 'Cash',
        ])->assertRedirect();

        $this->assertSame(1, Order::where('business_id', 2)->where('source', 'POS')->count());
        $this->assertSame(0, (int) BusinessWallet::where('business_id', 2)->value('balance'));
        $this->assertSame(0, DB::table('token_ledger')->where('business_id', 2)->where('kind', 'deduct')->count());
    }

    public function test_variant_sale_moves_the_variant_stock(): void
    {
        $this->fund();
        $seller = $this->seller();
        $product = $this->product(0, 500);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'business_id' => 1, 'name' => 'Size: L', 'price' => 550, 'stock_qty' => 5,
        ]);

        $this->actingAs($seller)->post('/pos', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'qty' => 2]],
            'payment_method' => 'bKash',
        ])->assertRedirect();

        $order = Order::where('business_id', 1)->firstOrFail();
        $this->assertSame(1100.0, (float) $order->grand_total);
        $this->assertSame(3, (int) $variant->fresh()->stock_qty);
    }

    public function test_pos_is_in_the_seller_menu(): void
    {
        $seller = $this->seller();
        $response = $this->actingAs($seller)->get('/pos')->assertOk();
        $page = $response->viewData('page');
        $labels = [];
        foreach ($page['props']['nav']['sections'] ?? [] as $sec) {
            foreach ($sec['items'] ?? [] as $item) {
                $labels[] = is_array($item) ? ($item['label'] ?? null) : $item;
            }
        }
        $this->assertContains('POS', $labels);
    }

    public function test_web_order_still_deducts_point_even_if_source_pos_is_spoofed_on_orders_route(): void
    {
        $this->fund();
        $seller = $this->seller();
        $product = $this->product(10, 500);
        $before = (int) BusinessWallet::where('business_id', 1)->value('balance');

        $this->actingAs($seller)->post('/orders', [
            'customer_name' => 'Online Buyer',
            'customer_phone' => '01711223344',
            'customer_address' => 'Mirpur, Dhaka',
            'source' => 'POS',
            'items' => [['product_id' => $product->id, 'name' => $product->name, 'qty' => 1, 'price' => 500]],
        ])->assertRedirect();

        $order = Order::where('business_id', 1)->latest('id')->firstOrFail();
        $this->assertSame('DIRECT', $order->source, 'manual/web /orders route must not allow spoofing source=POS');
        $this->assertSame($before - 1, (int) BusinessWallet::where('business_id', 1)->value('balance'), 'web/manual order must still deduct 1 point');
    }
}
