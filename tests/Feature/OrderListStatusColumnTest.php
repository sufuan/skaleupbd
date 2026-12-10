<?php

// Order list current-state columns (owner order 2026-12-10, repeated
// many times): every row must carry where the order stands right now -
// status, processing sub-status, courier booking state, courier name
// and tracking, amount and advance - so the table can show Pending /
// Processing / Confirmed / Ready to Ship / Shipped at a glance.

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrderListStatusColumnTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_rows_carry_the_current_state_for_the_list_columns(): void
    {
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        $method = CourierMethod::create([
            'business_id' => 1, 'courier_type' => 'PAPERFLY', 'name' => 'Paperfly',
            'is_active' => true, 'credentials' => [],
        ]);
        Order::create([
            'business_id' => 1, 'invoice_no' => 'OB5001', 'source' => 'WEB',
            'customer_name' => 'Buyer', 'customer_phone' => '01711111111',
            'status' => 'Processing', 'processing_status' => 'On Hold',
            'booking_status' => 'failed', 'courier_method_id' => $method->id,
            'tracking_id' => 'PF-123', 'grand_total' => 1350, 'advance' => 200,
        ]);

        $this->actingAs($owner)->get('/orders')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('rows.0.status', 'Processing')
                ->where('rows.0.processing_status', 'On Hold')
                ->where('rows.0.booking_status', 'failed')
                ->where('rows.0.courier_name', 'Paperfly')
                ->where('rows.0.tracking_id', 'PF-123')
                ->where('rows.0.total', 1350)
                ->where('rows.0.advance', 200)
                // The Send to Courier button under the status dropdown
                // (owner order 2026-12-10) opens the Ready to Ship
                // modal from the list, so the row carries the modal's
                // fields and the page carries the shop's couriers.
                ->where('rows.0.cod', 1150)
                ->where('rows.0.zone', 'Outside Dhaka')
                ->has('rows.0.suggested_method_id')
                ->has('courierMethods', 1)
                ->where('courierMethods.0.label', 'Paperfly'));
    }
}
