<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Batch2And3NotesFixesTest extends TestCase
{
    use RefreshDatabase;

    private function setupSeller(): array
    {
        $biz = Business::create([
            'name' => 'Batch23 Shop',
            'public_id' => 'b23-shop-' . uniqid(),
            'status' => 'approved',
        ]);
        \App\Models\BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 5000,
            'first_purchase_at' => now(),
        ]);
        \App\Models\Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'b23-' . uniqid(),
            'status' => 'published',
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        FinanceAccount::create([
            'business_id' => $biz->id,
            'name' => 'Cash Counter',
            'type' => 'cash',
            'opening_balance' => 10000,
            'active' => true,
        ]);

        return [$biz, $user];
    }

    public function test_sidebar_counts_poll_does_not_swallow_flash_messages(): void
    {
        [, $user] = $this->setupSeller();

        $this->actingAs($user)
            ->withSession(['success' => 'Shop data has been reset.'])
            ->getJson('/sidebar-counts')
            ->assertOk();

        // Flash must still survive for the next Inertia page response
        $this->assertSame('Shop data has been reset.', session('success'));
    }

    public function test_note_24_ready_to_ship_reserves_only_and_send_to_courier_deducts_stock_and_ships(): void
    {
        [$biz, $user] = $this->setupSeller();
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Test Kurta',
            'sku' => 'KURTA-01',
            'price' => 1000,
            'cost' => 600,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $order = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Karim',
            'customer_phone' => '01711112222',
            'customer_address' => 'Mirpur 10, Dhaka',
            'district' => 'Dhaka',
            'status' => 'Pending',
            'delivery_charge' => 60,
            'items' => [['product_id' => $product->id, 'qty' => 2, 'price' => 1000]],
        ], $user);

        // Pending: nothing reserved, nothing deducted
        $product->refresh();
        $this->assertSame(10, (int) $product->stock_qty);
        $this->assertSame(0, (int) $product->reserved_qty);

        // Move Pending -> Ready to Ship directly from Order List (bulk-status)
        $this->actingAs($user)
            ->post('/orders/bulk-status', ['ids' => [$order->id], 'status' => 'Ready to Ship'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $product->refresh();
        $this->assertSame('Ready to Ship', $order->status);
        $this->assertSame(10, (int) $product->stock_qty, 'Ready to Ship must NOT deduct stock_qty');
        $this->assertSame(2, (int) $product->reserved_qty, 'Ready to Ship must reserve stock');
        $this->assertSame(8, $product->available());

        // Must immediately appear in Delivery -> Ready to Ship (/delivery/ready)
        $this->actingAs($user)
            ->get('/delivery/ready')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Delivery/ReadyToShip')
                ->has('orders', 1)
                ->where('orders.0.id', $order->id)
                ->where('orders.0.status', 'Ready to Ship')
            );

        // Send to Courier from Ready to Ship -> automatically Shipped AND deducts stock_qty
        $courier = CourierMethod::create([
            'business_id' => $biz->id,
            'name' => 'Manual Courier',
            'courier_type' => 'OTHERS',
            'is_active' => true,
            'is_default' => true,
        ]);

        $this->actingAs($user)
            ->post("/delivery/{$order->id}/send", [
                'method_id' => $courier->id,
                'tracking_id' => 'CN-BATCH2-001',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $product->refresh();
        $this->assertSame('Shipped', $order->status);
        $this->assertSame('CN-BATCH2-001', $order->tracking_id);
        $this->assertSame(8, (int) $product->stock_qty, 'Shipped must deduct physical stock_qty');
        $this->assertSame(0, (int) $product->reserved_qty, 'Shipped must clear reserved_qty');

        // Leaves Ready to Ship queue once Shipped
        $this->actingAs($user)
            ->get('/delivery/ready')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders', 0));
    }

    public function test_note_24_processing_to_ready_to_ship_keeps_single_reservation_and_no_deduction(): void
    {
        [$biz, $user] = $this->setupSeller();
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Silk Scarf',
            'sku' => 'SCARF-01',
            'price' => 500,
            'cost' => 300,
            'stock_qty' => 10,
            'reserved_qty' => 0,
            'manage_stock' => true,
            'is_active' => true,
        ]);

        $order = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Nadia',
            'customer_phone' => '01811112222',
            'customer_address' => 'Dhanmondi, Dhaka',
            'status' => 'Pending',
            'items' => [['product_id' => $product->id, 'qty' => 3, 'price' => 500]],
        ], $user);

        // Approve -> Processing (reserves 3)
        app(OrderService::class)->approve($order, $user);
        $product->refresh();
        $this->assertSame(10, (int) $product->stock_qty);
        $this->assertSame(3, (int) $product->reserved_qty);

        // Move Processing -> Ready to Ship from Order Details PATCH
        $this->actingAs($user)
            ->patch("/orders/{$order->id}", [
                'status' => 'Ready to Ship',
                'processing_status' => 'Ready to Ship',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $order->refresh();
        $product->refresh();
        $this->assertSame('Ready to Ship', $order->status);
        $this->assertSame(10, (int) $product->stock_qty, 'stock_qty must remain untouched');
        $this->assertSame(3, (int) $product->reserved_qty, 'must not double-reserve');

        // Move back Ready to Ship -> Pending releases reservation cleanly
        $this->actingAs($user)
            ->patch("/orders/{$order->id}", [
                'status' => 'Pending',
                'processing_status' => 'Pending',
            ])
            ->assertRedirect();

        $order->refresh();
        $product->refresh();
        $this->assertSame('Pending', $order->status);
        $this->assertSame(10, (int) $product->stock_qty);
        $this->assertSame(0, (int) $product->reserved_qty);
    }

    public function test_note_23_order_details_and_list_share_clean_status_options_without_clutter(): void
    {
        [$biz, $user] = $this->setupSeller();
        $order = app(OrderService::class)->create($biz->id, [
            'customer_name' => 'Hasan',
            'customer_phone' => '01911112222',
            'customer_address' => 'Uttara, Dhaka',
            'status' => 'Pending',
            'items' => [['name' => 'Custom Item', 'qty' => 1, 'price' => 400]],
        ], $user);

        $opts = $order->changeStatusOptions();
        $this->assertSame(Order::LIFECYCLE_STATUSES, $opts);
        $this->assertContains('Ready to Ship', $opts);
        $this->assertContains('Shipped', $opts);
        $this->assertNotContains('No Response', $opts);
        $this->assertNotContains('Good But No Response', $opts);
        $this->assertNotContains('Advance Payment', $opts);
        $this->assertNotContains('On Hold', $opts);
        $this->assertNotContains('Stock Out', $opts);
    }

    public function test_notes_16_19_20_inline_brand_supplier_validation_and_product_default_supplier(): void
    {
        [$biz, $user] = $this->setupSeller();

        // Inline brand JSON creation (Note 16)
        $brandRes = $this->actingAs($user)
            ->postJson('/inventory/brands', ['name' => 'Deshi Loom'])
            ->assertCreated()
            ->assertJsonPath('brand.name', 'Deshi Loom');
        $brandId = $brandRes->json('brand.id');

        // Supplier BD phone validation rejects invalid numbers (Note 20)
        $this->actingAs($user)
            ->postJson('/suppliers', ['name' => 'Bad Phone Vendor', 'phone' => '12345'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        $this->actingAs($user)
            ->postJson('/suppliers', ['name' => 'Bad Prefix Vendor', 'phone' => '01112345678'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone']);

        // Valid BD phone (+880 normalized) succeeds and returns JSON for inline modal
        $supRes = $this->actingAs($user)
            ->postJson('/suppliers', [
                'name' => 'Narayanganj Yarn Mill',
                'phone' => '+8801712345678',
                'address' => 'Tanbazar, Narayanganj',
            ])
            ->assertCreated()
            ->assertJsonPath('supplier.name', 'Narayanganj Yarn Mill')
            ->assertJsonPath('supplier.phone', '01712345678');
        $supplierId = $supRes->json('supplier.id');

        // Inline new product creation (Note 19) saves brand_id + supplier_id + opening stock/cost
        $prodRes = $this->actingAs($user)
            ->postJson('/inventory/products', [
                'name' => 'Linen Panjabi',
                'sku' => 'LP-200',
                'price' => 1500,
                'cost' => 500,
                'stock_qty' => 50,
                'brand_id' => $brandId,
                'supplier_id' => $supplierId,
                'manage_stock' => true,
                'is_active' => true,
                'type' => 'single',
            ])
            ->assertCreated()
            ->assertJsonPath('product.name', 'Linen Panjabi')
            ->assertJsonPath('product.supplier_id', $supplierId)
            ->assertJsonPath('product.stock', 50);

        $productId = $prodRes->json('product.id');

        // New Purchase page receives product's default supplier_id + categories + brands
        $this->actingAs($user)
            ->get('/purchases/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchase/Create')
                ->where('products.0.id', $productId)
                ->where('products.0.supplier_id', $supplierId)
                ->has('brands', 1)
                ->has('suppliers', 1)
            );
    }
}
