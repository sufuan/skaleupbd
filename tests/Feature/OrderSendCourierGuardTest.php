<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierBookingLog;
use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\Storefront;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Simulation browser QA 2026-12-20 (Orders Show / Send to Courier):
 *  - the modal showed no courier logo: Order Show's courierMethods
 *    carried only `type` (the modal read courier_type, then the
 *    seller's free-text label), so a custom-named connection fell
 *    back to a monogram;
 *  - Send stayed enabled on a Shipped order: the server must refuse a
 *    second booking plainly, whatever page asks;
 *  - Change Status opened on Processing for a Shipped order (stale
 *    processing_status) - the props the page now opens from are the
 *    real status leading its own option set.
 */
class OrderSendCourierGuardTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['couriers.mock' => true]);
        Http::preventStrayRequests();
    }

    private function shop(): array
    {
        $b = Business::create(['name' => 'Guard ' . uniqid(), 'public_id' => 'guard-' . uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'guard-' . uniqid(), 'status' => 'published']);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);

        return [$b, $u];
    }

    private function order(int $biz, array $o = []): Order
    {
        $this->seq++;
        $order = Order::create(array_merge([
            'business_id' => $biz, 'invoice_no' => 'GD' . (8000 + $this->seq),
            'customer_name' => 'Rahim ' . $this->seq,
            'customer_phone' => '017222222' . str_pad((string) $this->seq, 2, '0', STR_PAD_LEFT),
            'customer_address' => 'House 5, Mirpur', 'district' => 'Dhaka', 'area' => 'Mirpur',
            'status' => 'Processing', 'processing_status' => 'Processing', 'source' => 'FB',
            'subtotal' => 1450, 'discount' => 0, 'delivery_charge' => 60, 'advance' => 0,
            'grand_total' => 1510, 'approved_at' => now(),
        ], $o));
        $order->items()->create(['name' => 'Panjabi', 'sku' => 'P-1', 'qty' => 1, 'price' => 1450, 'cost' => 700]);

        return $order;
    }

    private function method(int $biz, string $type, string $name): CourierMethod
    {
        return CourierMethod::create([
            'business_id' => $biz, 'name' => $name, 'courier_type' => $type,
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => $type === 'OTHERS' ? [] : ['api_key' => 'k1', 'api_secret' => 's1'],
        ]);
    }

    public function test_show_props_carry_courier_type_for_custom_named_connections_and_real_status(): void
    {
        [$b, $u] = $this->shop();
        // Names a seller really types: neither contains the courier's name.
        $this->method($b->id, 'STEADFAST', 'Sitara Main');
        $this->method($b->id, 'PATHAO', 'আমার কুরিয়ার');
        $this->method($b->id, 'OTHERS', 'Manual (Other)');
        $shipped = $this->order($b->id, ['status' => 'Shipped', 'tracking_id' => 'CN-1', 'booking_status' => 'booked', 'shipped_at' => now()]);

        $props = $this->actingAs($u)->get('/orders/' . $shipped->id)->assertOk()->viewData('page')['props'];

        $byType = collect($props['courierMethods'])->keyBy('courier_type');
        $this->assertSame(['OTHERS', 'PATHAO', 'STEADFAST'], $byType->keys()->sort()->values()->all());
        $this->assertSame('Sitara Main', $byType['STEADFAST']['label'], 'label stays the seller\'s own name; the logo keys off the type');

        // The stale sub-status is really there - which is why the page
        // must open Change Status on the status itself outside the flow.
        $this->assertSame('Shipped', $props['order']['status']);
        $this->assertSame('Processing', $props['order']['processing_status']);
        $this->assertSame('Shipped', $props['changeStatusOptions'][0]);
    }

    public function test_already_sent_or_unbookable_orders_are_refused_without_a_second_booking(): void
    {
        [$b, $u] = $this->shop();
        $manual = $this->method($b->id, 'OTHERS', 'Manual (Other)');

        $cases = [
            'shipped' => [['status' => 'Shipped', 'tracking_id' => 'CN-OLD', 'booking_status' => 'booked', 'shipped_at' => now()], 'already been sent'],
            'delivered' => [['status' => 'Delivered', 'tracking_id' => 'CN-OLD', 'booking_status' => 'booked'], 'already been sent'],
            'returned' => [['status' => 'Returned', 'tracking_id' => 'CN-OLD', 'booking_status' => 'booked'], 'already been sent'],
            // Tracking-less Shipped (hand/scan shipped) is still already gone.
            'shipped-no-cn' => [['status' => 'Shipped', 'shipped_at' => now()], 'already been sent'],
            // Booked but not yet moved on: the old claim path claimed ok:true here.
            'processing-booked' => [['tracking_id' => 'CN-OLD', 'booking_status' => 'booked'], 'already been sent'],
            'pending' => [['status' => 'Pending', 'approved_at' => null], 'Only Processing'],
            'cancelled' => [['status' => 'Cancelled'], 'Only Processing'],
            'archived' => [['archived_at' => now()], 'archived'],
        ];

        foreach ($cases as $name => [$attrs, $needle]) {
            $order = $this->order($b->id, $attrs);
            $this->actingAs($u)
                ->post('/delivery/' . $order->id . '/send', ['method_id' => $manual->id, 'tracking_id' => 'CN-NEW'])
                ->assertSessionHas('error', fn ($e) => str_contains((string) $e, $needle));
            $fresh = $order->fresh();
            $this->assertSame($attrs['status'] ?? 'Processing', $fresh->status, $name);
            $this->assertSame($attrs['tracking_id'] ?? null, $fresh->tracking_id, $name . ': CN untouched');
            $this->assertSame(0, CourierBookingLog::where('order_id', $order->id)->count(), $name . ': no booking attempted');
        }
    }

    public function test_a_processing_order_books_once_and_the_same_post_again_is_refused(): void
    {
        [$b, $u] = $this->shop();
        $manual = $this->method($b->id, 'OTHERS', 'Manual (Other)');
        $order = $this->order($b->id);

        $this->actingAs($u)
            ->post('/delivery/' . $order->id . '/send', ['method_id' => $manual->id, 'tracking_id' => 'CN-100'])
            ->assertSessionHas('success');
        $this->assertSame('Shipped', $order->fresh()->status);
        $this->assertSame('CN-100', $order->fresh()->tracking_id);

        // Double click / stale tab / bulk racing the single send.
        $this->actingAs($u)
            ->post('/delivery/' . $order->id . '/send', ['method_id' => $manual->id, 'tracking_id' => 'CN-200'])
            ->assertSessionHas('error', fn ($e) => str_contains((string) $e, 'already been sent'));
        $this->actingAs($u)
            ->post('/delivery/send-bulk', ['order_ids' => [$order->id], 'method_id' => $manual->id, 'cn_map' => [$order->id => 'CN-300']])
            ->assertSessionHas('error');

        $this->assertSame('CN-100', $order->fresh()->tracking_id);
        $this->assertSame(1, CourierBookingLog::where('order_id', $order->id)->where('booking_status', 'booked')->count());
    }
}
