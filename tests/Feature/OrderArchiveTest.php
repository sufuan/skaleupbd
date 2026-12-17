<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\OrderArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Delivered-order auto-archive (owner order 2026-12-17): 30 days
 * after delivered_at the order leaves the default list, the Archived
 * tab shows it, manual archive/unarchive works, per-shop on/off +
 * days in Settings, and money/report/P&L figures are IDENTICAL
 * before and after archiving (visibility flag only).
 */
class OrderArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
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

    private function delivered(int $daysAgo, int $biz = 1, int $total = 1000): Order
    {
        $order = Order::create([
            'business_id' => $biz, 'invoice_no' => 'OB'.random_int(10000, 99999),
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => 'Delivered', 'grand_total' => $total,
            'delivered_at' => now()->subDays($daysAgo),
        ]);
        $product = Product::create([
            'business_id' => $biz, 'name' => 'Sharee', 'sku' => 'SH-'.random_int(100, 999),
            'price' => $total, 'cost' => 600, 'stock_qty' => 10, 'is_active' => true,
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id,
            'name' => $product->name, 'sku' => $product->sku,
            'qty' => 1, 'price' => $total, 'cost' => 600,
        ]);

        return $order;
    }

    public function test_sweep_archives_only_due_delivered_and_respects_shop_setting(): void
    {
        $due = $this->delivered(31);
        $fresh = $this->delivered(29);
        $pending = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB'.random_int(10000, 99999),
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'grand_total' => 500,
        ]);
        $otherShopDue = $this->delivered(90, 2);

        // Shop 2 turns auto-archive off; shop 1 keeps default 30 days.
        $this->actingAs($this->seller(2))
            ->post('/settings/order-archive', ['auto_archive_enabled' => false, 'auto_archive_days' => 30])
            ->assertSessionHasNoErrors();

        $stats = app(OrderArchiveService::class)->sweep();
        $this->assertSame(1, $stats['archived']);
        $this->assertNotNull($due->fresh()->archived_at);
        $this->assertNull($fresh->fresh()->archived_at, '29 days is not due yet');
        $this->assertNull($pending->fresh()->archived_at);
        $this->assertNull($otherShopDue->fresh()->archived_at, 'shop 2 disabled it');

        // Custom days: shop 1 moves to 10 days, the 29-day order is due.
        $this->actingAs($this->seller(1))
            ->post('/settings/order-archive', ['auto_archive_enabled' => true, 'auto_archive_days' => 10])
            ->assertSessionHasNoErrors();
        $this->assertSame(['enabled' => true, 'days' => 10], app(OrderArchiveService::class)->config(1));
        app(OrderArchiveService::class)->sweep();
        $this->assertNotNull($fresh->fresh()->archived_at);
    }

    public function test_archived_hidden_from_default_list_and_shown_in_archived_tab(): void
    {
        $seller = $this->seller();
        $due = $this->delivered(31);
        $fresh = $this->delivered(2);
        app(OrderArchiveService::class)->sweep();

        $this->actingAs($seller)->get('/orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.All', 1)
                ->where('counts.Delivered', 1)
                ->where('counts.Archived', 1)
                ->has('rows', 1)
                ->where('rows.0.id', $fresh->id));

        $this->actingAs($seller)->get('/orders?status=Archived')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.id', $due->id)
                ->where('rows.0.archived', true)
                ->where('rows.0.status', 'Delivered'));
    }

    public function test_manual_archive_unarchive_and_guards(): void
    {
        $seller = $this->seller();
        $order = $this->delivered(1);
        $pending = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB'.random_int(10000, 99999),
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'grand_total' => 500,
        ]);

        $this->actingAs($seller)->post("/orders/{$pending->id}/archive")->assertSessionHas('error');
        $this->assertNull($pending->fresh()->archived_at);

        $this->actingAs($seller)->post("/orders/{$order->id}/archive")->assertSessionHasNoErrors();
        $this->assertNotNull($order->fresh()->archived_at);
        $this->actingAs($seller)->post("/orders/{$order->id}/unarchive")->assertSessionHasNoErrors();
        $this->assertNull($order->fresh()->archived_at);

        // Another shop cannot archive this shop's order.
        $this->actingAs($this->seller(2))->post("/orders/{$order->id}/archive");
        $this->assertNull($order->fresh()->archived_at);
    }

    public function test_money_and_pl_are_identical_before_and_after_archive(): void
    {
        $this->delivered(31, 1, 1000);
        $this->delivered(45, 1, 2000);
        $this->delivered(2, 1, 500);
        $finance = app(FinanceService::class);
        $from = now()->subDays(90);
        $to = now()->addDay();

        $before = $finance->figures(1, $from, $to);
        $this->assertSame(3500.0, $before['revenue']);

        $stats = app(OrderArchiveService::class)->sweep();
        $this->assertSame(2, $stats['archived']);

        $after = $finance->figures(1, $from, $to);
        $this->assertSame($before, $after, 'archiving must not move one taka');

        // Success-rate history (delivered/total per phone) also still
        // counts archived orders: the list query behind it has no
        // archived filter, proven here at the data level.
        $deliveredCount = Order::where('business_id', 1)
            ->where('customer_phone', '01711111111')->where('status', 'Delivered')->count();
        $this->assertSame(3, $deliveredCount);
    }
}
