<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WooOrderBadgeAndIdTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->biz = Business::create([
            'name' => 'Woo Badge Test Shop',
            'public_id' => 'woo-badge-shop',
            'status' => 'approved',
        ]);
        $this->owner = User::factory()->create([
            'business_id' => $this->biz->id,
            'role' => 'admin',
        ]);
        BusinessWallet::create([
            'business_id' => $this->biz->id,
            'balance' => 100,
        ]);
    }

    private function makeOrder(string $invoice, string $status, string $source = 'WEB', ?string $wooOrderId = null, ?string $wooRawStatus = null): Order
    {
        $order = Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => $invoice,
            'customer_name' => 'Test Buyer',
            'customer_phone' => '01711000111',
            'customer_address' => 'Mirpur, Dhaka',
            'district' => 'Dhaka',
            'source' => $source,
            'site' => $wooOrderId ? 'https://shop.example.com' : null,
            'status' => $status,
            'subtotal' => 1200,
            'delivery_charge' => 60,
            'grand_total' => 1260,
        ]);

        if ($wooOrderId !== null) {
            DB::table('external_orders')->insert([
                'connection_id' => 1,
                'external_order_id' => $wooOrderId,
                'order_id' => $order->id,
                'last_seen_status' => $wooRawStatus,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $order;
    }

    public function test_all_four_woo_statuses_and_non_woo_order_on_orders_list_and_detail(): void
    {
        $cancelled = $this->makeOrder('ORD-2612-0001', 'Cancelled', 'WEB', '1011', 'cancelled');
        $pending = $this->makeOrder('ORD-2612-0002', 'Pending', 'WEB', '1012', 'pending');
        $shipping = $this->makeOrder('ORD-2612-0003', 'Shipped', 'WEB', '1013', 'shipping');
        $completed = $this->makeOrder('ORD-2612-0004', 'Delivered', 'WEB', '1014', 'completed');
        $nonWoo = $this->makeOrder('ORD-2612-0005', 'Cancelled', 'WEB', null, null);

        // 1. Order list (/orders) exposes is_woo, woo_order_id, and woo_status_label accurately
        $listRes = $this->actingAs($this->owner)->get('/orders');
        $listRes->assertOk();
        $listRes->assertInertia(fn (Assert $page) => $page
            ->component('Orders/Index')
            ->has('rows', 5)
            ->where('rows', function ($rows) use ($cancelled, $pending, $shipping, $completed, $nonWoo) {
                $byId = collect($rows)->keyBy('id');

                // Cancelled Woo order: is_woo=true, woo_order_id='1011', woo_status_label=null (renders "WooCommerce")
                $c = $byId->get($cancelled->id);
                $this->assertTrue($c['is_woo']);
                $this->assertSame('1011', $c['woo_order_id']);
                $this->assertNull($c['woo_status_label']);

                // Pending Woo order: is_woo=true, woo_order_id='1012', woo_status_label=null (renders "WooCommerce")
                $p = $byId->get($pending->id);
                $this->assertTrue($p['is_woo']);
                $this->assertSame('1012', $p['woo_order_id']);
                $this->assertNull($p['woo_status_label']);

                // Shipping Woo order: is_woo=true, woo_order_id='1013', woo_status_label='Shipping' (renders "WooCommerce · Shipping")
                $s = $byId->get($shipping->id);
                $this->assertTrue($s['is_woo']);
                $this->assertSame('1013', $s['woo_order_id']);
                $this->assertSame('Shipping', $s['woo_status_label']);

                // Completed Woo order: is_woo=true, woo_order_id='1014', woo_status_label='Completed' (renders "WooCommerce · Completed")
                $d = $byId->get($completed->id);
                $this->assertTrue($d['is_woo']);
                $this->assertSame('1014', $d['woo_order_id']);
                $this->assertSame('Completed', $d['woo_status_label']);

                // Non-Woo WEB order: is_woo=false, woo_order_id=null, woo_status_label=null (no badge!)
                $n = $byId->get($nonWoo->id);
                $this->assertFalse($n['is_woo']);
                $this->assertNull($n['woo_order_id']);
                $this->assertNull($n['woo_status_label']);

                return true;
            })
        );

        // 2. Order detail (/orders/{order}) exposes identical Woo badge + woo_order_id for all 5 cases
        $cases = [
            [$cancelled, true, '1011', null],
            [$pending, true, '1012', null],
            [$shipping, true, '1013', 'Shipping'],
            [$completed, true, '1014', 'Completed'],
            [$nonWoo, false, null, null],
        ];
        foreach ($cases as [$ord, $expIsWoo, $expWooId, $expLabel]) {
            $this->actingAs($this->owner)
                ->get("/orders/{$ord->id}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Orders/Show')
                    ->where('order.is_woo', $expIsWoo)
                    ->where('order.woo_order_id', $expWooId)
                    ->where('order.woo_status_label', $expLabel)
                );
        }
    }
}
