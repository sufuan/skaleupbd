<?php

// Cross Sale toggle on order details (owner report 2026-12-15):
// save toast showed but reload turned it off. The value saved fine;
// show() never sent cross_sale back, so the page always read off.

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CrossSaleToggleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_cross_sale_toggle_persists_and_comes_back_on_reload(): void
    {
        $seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        $order = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB9001',
            'customer_name' => 'Toggle Customer', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'grand_total' => 500, 'cross_sale' => false,
        ]);

        $this->actingAs($seller)->patch("/orders/{$order->id}", ['cross_sale' => true])
            ->assertSessionHas('success');
        $this->assertTrue((bool) $order->fresh()->cross_sale);

        // Reload: the detail page must receive the saved value.
        $this->actingAs($seller)->get("/orders/{$order->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('order.cross_sale', true));

        // And turning it back off persists the same way.
        $this->actingAs($seller)->patch("/orders/{$order->id}", ['cross_sale' => false])
            ->assertSessionHas('success');
        $this->assertFalse((bool) $order->fresh()->cross_sale);

        $this->actingAs($seller)->get("/orders/{$order->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('order.cross_sale', false));
    }
}
