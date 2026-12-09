<?php

// Bulk status change from the orders list (owner order 2026-12-09):
// the seller ticks several orders and moves them all in one go
// instead of opening each order and confirming it one by one. Bulk
// Confirm is the single-order Approve path itself (reservation and
// all); moves the single flow would refuse are skipped, never forced,
// and another shop's orders are never touched.

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderBulkStatusTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    private function order(int $biz, string $status, ?Product $product = null, int $qty = 1): Order
    {
        $this->seq++;
        $order = Order::create([
            'business_id' => $biz, 'invoice_no' => 'OB'.(9000 + $this->seq),
            'customer_name' => 'Bulk Customer', 'customer_phone' => '01711111111',
            'status' => $status, 'grand_total' => 500,
        ]);
        if ($product) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id,
                'name' => $product->name, 'sku' => $product->sku,
                'qty' => $qty, 'price' => 500, 'cost' => 300,
            ]);
        }

        return $order;
    }

    private function product(int $biz, int $stock): Product
    {
        return Product::create([
            'business_id' => $biz, 'name' => 'Bulk Shirt', 'sku' => 'BS-'.$biz.'-'.$stock,
            'price' => 500, 'cost' => 300, 'stock_qty' => $stock, 'is_active' => true,
        ]);
    }

    public function test_bulk_confirm_moves_every_pending_order_and_reserves_stock(): void
    {
        $seller = $this->seller();
        $product = $this->product(1, 10);
        $a = $this->order(1, 'Pending', $product, 2);
        $b = $this->order(1, 'Pending');
        $c = $this->order(1, 'Pending');

        $res = $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$a->id, $b->id, $c->id], 'status' => 'Processing',
        ]);
        $res->assertSessionHas('success');
        $this->assertStringContainsString('3 orders moved to Processing', (string) session('success'));

        foreach ([$a, $b, $c] as $o) {
            $this->assertSame('Processing', $o->fresh()->status);
        }
        // Confirm is approve(): the item order's units are reserved.
        $this->assertSame(2, (int) $product->fresh()->reserved_qty);
    }

    public function test_bulk_confirm_skips_orders_that_cannot_be_confirmed(): void
    {
        $seller = $this->seller();
        $pending = $this->order(1, 'Pending');
        $delivered = $this->order(1, 'Delivered');

        $res = $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$pending->id, $delivered->id], 'status' => 'Processing',
        ]);
        $res->assertSessionHas('success');
        $this->assertStringContainsString('1 orders moved to Processing', (string) session('success'));
        $this->assertStringContainsString('1 skipped', (string) session('success'));
        $this->assertSame('Processing', $pending->fresh()->status);
        $this->assertSame('Delivered', $delivered->fresh()->status);
    }

    public function test_bulk_confirm_skips_an_order_whose_stock_is_short(): void
    {
        $seller = $this->seller();
        $product = $this->product(1, 2);
        $short = $this->order(1, 'Pending', $product, 5);
        $fine = $this->order(1, 'Pending');

        $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$short->id, $fine->id], 'status' => 'Processing',
        ])->assertSessionHas('success');

        $this->assertSame('Pending', $short->fresh()->status, 'short-stocked order stays put');
        $this->assertSame('Processing', $fine->fresh()->status);
        $this->assertSame(0, (int) $product->fresh()->reserved_qty);
    }

    public function test_bulk_never_touches_another_shops_orders(): void
    {
        $seller = $this->seller(1);
        $mine = $this->order(1, 'Pending');
        $foreign = $this->order(2, 'Pending');

        $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$mine->id, $foreign->id], 'status' => 'Processing',
        ])->assertSessionHas('success');

        $this->assertSame('Processing', $mine->fresh()->status);
        $this->assertSame('Pending', $foreign->fresh()->status);
    }

    public function test_bulk_ship_requires_confirmed_orders_and_bulk_cancel_works(): void
    {
        $seller = $this->seller();
        $processing = $this->order(1, 'Processing');
        $pending = $this->order(1, 'Pending');

        // A Pending order cannot jump straight to Shipped.
        $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$processing->id, $pending->id], 'status' => 'Shipped',
        ])->assertSessionHas('success');
        $this->assertSame('Shipped', $processing->fresh()->status);
        $this->assertSame('Pending', $pending->fresh()->status);

        // Cancel works from Pending, with the standard reason recorded.
        $this->actingAs($seller)->post('/orders/bulk-status', [
            'ids' => [$pending->id], 'status' => 'Cancelled',
        ])->assertSessionHas('success');
        $pending->refresh();
        $this->assertSame('Cancelled', $pending->status);
        $this->assertSame('Customer Request', $pending->cancellation_reason);
    }

    public function test_bulk_status_validates_its_input(): void
    {
        $seller = $this->seller();
        // One order on the books: a shop with no trading activity at
        // all is held at the store-setup gate before validation runs.
        $this->order(1, 'Pending');

        $this->actingAs($seller)->post('/orders/bulk-status', ['ids' => [], 'status' => 'Processing'])
            ->assertSessionHasErrors('ids');
        $this->actingAs($seller)->post('/orders/bulk-status', ['ids' => [1], 'status' => 'Banana'])
            ->assertSessionHasErrors('status');
    }
}
