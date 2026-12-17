<?php

namespace Tests\Feature;

use App\Models\DeletionLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Order delete option (owner order 2026-12-17): visible in the order
 * list Actions and on order details, confirm modal, delete permission,
 * deletion-log snapshot restore, stock reservation released on delete
 * and re-reserved on restore, points never refunded, Woo order delete
 * is local only (external_orders tombstone, relinked on restore).
 * Shipped/Delivered/Returned/courier-booked orders cannot be deleted.
 */
class OrderDeleteTest extends TestCase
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
            \App\Models\IntegrationConnection::create([
                'business_id' => $biz, 'platform' => 'woo', 'site_url' => "https://shop{$biz}.example",
                'status' => 'pending', 'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
                'webhook_secret_enc' => 'whsec_test1234', 'webhook_secret_last4' => '1234',
                'public_token' => 'tok_'.str_repeat((string) $biz, 44), 'failure_count' => 0,
            ]);
        }
        $pack = \App\Models\PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => [],
        ]);
        foreach ([1, 2] as $biz) {
            app(\App\Services\TokenService::class)->purchase($biz, $pack->id, 500, 'test', null, null);
        }
    }

    private function seller(int $biz = 1): User
    {
        return User::factory()->create(['business_id' => $biz, 'is_owner' => true]);
    }

    private function order(string $status, ?Product $product = null, int $qty = 1, array $attrs = []): Order
    {
        $order = Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB'.random_int(10000, 99999),
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => $status, 'grand_total' => 500,
        ], $attrs));
        if ($product) {
            OrderItem::create([
                'order_id' => $order->id, 'product_id' => $product->id,
                'name' => $product->name, 'sku' => $product->sku,
                'qty' => $qty, 'price' => 500, 'cost' => 300,
            ]);
        }

        return $order;
    }

    public function test_processing_delete_releases_reservation_points_stay_and_restore_re_reserves(): void
    {
        $seller = $this->seller();
        $product = Product::create([
            'business_id' => 1, 'name' => 'Sharee', 'sku' => 'SH-1',
            'price' => 500, 'cost' => 300, 'stock_qty' => 10, 'is_active' => true,
        ]);
        $order = $this->order('Pending', $product, 3);
        app(\App\Services\OrderService::class)->approve($order, $seller);
        $this->assertSame(3, (int) $product->fresh()->reserved_qty);
        $pointsBefore = app(\App\Services\TokenService::class)->balance(1);

        $this->actingAs($seller)->delete("/orders/{$order->id}", ['reason' => 'Duplicate'])
            ->assertRedirect(); $this->assertNull(session('error'), (string) session('error'));
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertSame(0, (int) $product->fresh()->reserved_qty, 'reservation released');
        $this->assertSame($pointsBefore, app(\App\Services\TokenService::class)->balance(1), 'points never refunded');

        $log = DeletionLog::where('business_id', 1)->firstOrFail();
        $this->assertNotEmpty($log->snapshot['items'] ?? null);
        $this->actingAs($seller)->post("/settings/deletion-logs/{$log->id}/restore")
            ->assertSessionHasNoErrors();
        $restored = Order::where('business_id', 1)->firstOrFail();
        $this->assertSame('Processing', $restored->status);
        $this->assertSame(1, $restored->items()->count());
        $this->assertSame(3, (int) $product->fresh()->reserved_qty, 'restore re-reserves');
        $this->assertSame($pointsBefore, app(\App\Services\TokenService::class)->balance(1), 'restore takes no point');
    }

    public function test_woo_order_delete_is_local_tombstone_and_restore_relinks(): void
    {
        $seller = $this->seller();
        $order = $this->order('Pending');
        $connId = DB::table('integration_connections')->where('business_id', 1)->value('id');
        DB::table('external_orders')->insert([
            'connection_id' => $connId, 'external_order_id' => '555',
            'order_id' => $order->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($seller)->delete("/orders/{$order->id}")->assertRedirect();
        // Tombstone stays: a later Woo update finds the row and cannot
        // resurrect or duplicate the deleted order. Nothing was sent
        // to the Woo site (no write-back call in the delete path).
        $this->assertDatabaseHas('external_orders', [
            'connection_id' => $connId, 'external_order_id' => '555', 'order_id' => $order->id,
        ]);

        $log = DeletionLog::where('business_id', 1)->firstOrFail();
        $this->actingAs($seller)->post("/settings/deletion-logs/{$log->id}/restore")
            ->assertSessionHasNoErrors();
        $restored = Order::where('business_id', 1)->firstOrFail();
        $this->assertDatabaseHas('external_orders', [
            'connection_id' => $connId, 'external_order_id' => '555', 'order_id' => $restored->id,
        ]);
    }

    public function test_shipped_delivered_returned_and_booked_orders_cannot_be_deleted(): void
    {
        $seller = $this->seller();
        foreach (['Shipped', 'Delivered', 'Returned'] as $status) {
            $order = $this->order($status);
            $this->actingAs($seller)->delete("/orders/{$order->id}")->assertSessionHas('error');
            $this->assertDatabaseHas('orders', ['id' => $order->id]);
        }
        $booked = $this->order('Processing', null, 1, ['booking_status' => 'booked', 'tracking_id' => 'TRK1']);
        $this->actingAs($seller)->delete("/orders/{$booked->id}")->assertSessionHas('error');
        $this->assertDatabaseHas('orders', ['id' => $booked->id]);
        $this->assertSame(0, DeletionLog::count());
    }

    public function test_staff_without_delete_permission_and_other_shop_cannot_delete(): void
    {
        $order = $this->order('Pending');
        $staff = User::factory()->create([
            'business_id' => 1, 'is_owner' => false, 'role' => 'staff',
            'permissions' => ['orders'],
        ]);
        $this->actingAs($staff)->delete("/orders/{$order->id}")->assertForbidden();
        $this->assertDatabaseHas('orders', ['id' => $order->id]);

        $otherSeller = $this->seller(2);
        $this->actingAs($otherSeller)->delete("/orders/{$order->id}");
        $this->assertDatabaseHas('orders', ['id' => $order->id]);
    }
}
