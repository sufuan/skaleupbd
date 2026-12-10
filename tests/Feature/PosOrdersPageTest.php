<?php

// POS Orders separation (seller feedback via Tamim, 2026-12-10):
// counter sales get their own page under Orders with their own
// accounts, and the main Orders list + its counts no longer mix
// POS sales into the online orders.

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PosOrdersPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->owner = User::factory()->create(['business_id' => 1, 'is_owner' => true]);

        Order::create([
            'business_id' => 1, 'invoice_no' => 'OB4001', 'source' => 'WEB',
            'customer_name' => 'Online Buyer', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'grand_total' => 500,
        ]);
        Order::create([
            'business_id' => 1, 'invoice_no' => 'OB4002', 'source' => 'POS',
            'customer_name' => 'Walk-in Customer', 'customer_phone' => '01722222222',
            'status' => 'Delivered', 'grand_total' => 1350,
        ]);
        Order::create([
            'business_id' => 2, 'invoice_no' => 'OB4003', 'source' => 'POS',
            'customer_name' => 'Other Shop Sale', 'customer_phone' => '01733333333',
            'status' => 'Delivered', 'grand_total' => 9999,
        ]);
    }

    public function test_main_order_list_excludes_pos_sales_and_their_counts(): void
    {
        $this->actingAs($this->owner)->get('/orders')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('counts.All', 1)
                ->where('rows.0.invoice', 'OB4001')
                ->has('rows', 1));
    }

    public function test_pos_orders_page_shows_only_pos_sales_with_separate_accounts(): void
    {
        $this->actingAs($this->owner)->get('/orders/pos')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/PosIndex')
                ->has('rows', 1)
                ->where('rows.0.invoice', 'OB4002')
                ->where('summary.range_sales', 1350)
                ->where('summary.range_orders', 1)
                ->where('summary.today_sales', 1350)
                ->where('summary.month_sales', 1350));
    }

    public function test_pos_orders_page_search_finds_the_counter_sale(): void
    {
        $this->actingAs($this->owner)->get('/orders/pos?search=Walk-in')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/PosIndex')
                ->has('rows', 1)
                ->where('summary.range_sales', 1350));

        $this->actingAs($this->owner)->get('/orders/pos?search=Online')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/PosIndex')
                ->has('rows', 0)
                ->where('summary.range_sales', 0));
    }
}
