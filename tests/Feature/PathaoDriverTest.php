<?php

// Pathao wire contract (raw sandbox proof 2026-12-11): token via
// /aladdin/api/v1/issue-token (password grant), booking POST /orders
// with 11-digit phone, status GET /orders/{id}/info. The official
// reference has NO cancel, label or success-rate endpoint; sandbox
// answers success-rate with "Unauthorized!" which must read as no
// signal, never a clean record.

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Couriers\PathaoDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PathaoDriverTest extends TestCase
{
    use RefreshDatabase;

    private CourierMethod $method;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        config(['couriers.mock' => false]);
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Test Shop', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->method = CourierMethod::create([
            'business_id' => 1, 'name' => 'Pathao', 'courier_type' => 'PATHAO',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['client_id' => 'cid', 'client_secret' => 'secret', 'client_email' => 'seller@example.com', 'password' => 'pw', 'store_id' => '606'],
        ]);
        $this->order = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB2001',
            'customer_name' => 'Nur Islam', 'customer_phone' => '+8801315775550',
            'customer_address' => 'House 1, Road 1', 'area' => 'Mirpur', 'district' => 'Dhaka',
            'status' => 'Processing', 'grand_total' => 1350, 'advance' => 0,
        ]);
        OrderItem::create(['order_id' => $this->order->id, 'name' => 'Three Piece', 'qty' => 1, 'price' => 1200]);
        $this->order->load('items');
    }

    private function fakeToken(): void
    {
        Http::fake([
            'api-hermes.pathao.com/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'tok', 'token_type' => 'Bearer', 'expires_in' => 7776000]),
            'api-hermes.pathao.com/*' => Http::response(['data' => ['consignment_id' => 'DS1112269Z79SW', 'order_status' => 'Pending', 'delivery_fee' => 110]]),
        ]);
    }

    public function test_booking_sends_11_digit_phone_and_reads_consignment(): void
    {
        $this->fakeToken();
        $result = (new PathaoDriver)->createBooking($this->order, $this->method);
        $this->assertTrue($result['ok']);
        $this->assertSame('DS1112269Z79SW', $result['consignment_id']);
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/aladdin/api/v1/orders')
            && $req['recipient_phone'] === '01315775550'
            && $req['store_id'] === 606
            && $req['amount_to_collect'] === 1350);
    }

    public function test_status_reads_order_info(): void
    {
        Http::fake([
            'api-hermes.pathao.com/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'tok', 'expires_in' => 7776000]),
            'api-hermes.pathao.com/*' => Http::response(['data' => ['consignment_id' => 'DS1', 'order_status_slug' => 'delivered']]),
        ]);
        $this->order->update(['consignment_id' => 'DS1', 'tracking_id' => 'DS1']);
        $result = (new PathaoDriver)->getStatus($this->order, $this->method);
        $this->assertTrue($result['ok']);
        $this->assertSame('delivered', $result['courier_status']);
    }

    public function test_success_rate_unauthorized_is_no_signal(): void
    {
        // Panel login fails -> no signal, never a clean record.
        Http::fake([
            'merchant.pathao.com/api/v1/login' => Http::response(['message' => 'Invalid credentials'], 401),
        ]);
        $this->assertNull((new PathaoDriver)->fraudCheck('01315775550', $this->method));
    }

    public function test_success_rate_via_panel_login(): void
    {
        Http::fake([
            'merchant.pathao.com/api/v1/login' => Http::response(['access_token' => 'paneltok', 'expires_in' => 3600]),
            'merchant.pathao.com/api/v1/user/success' => Http::response([
                'message' => 'user success rate', 'type' => 'success', 'code' => 200,
                'data' => ['version' => 'v2', 'show_count' => true, 'customer_rating' => 'good_customer',
                    'customer' => ['total_delivery' => 10, 'successful_delivery' => 8]],
            ]),
        ]);
        $result = (new PathaoDriver)->fraudCheck('01315775550', $this->method);
        $this->assertSame(80.0, $result['rate']);
        $this->assertSame(8, $result['delivered']);
        $this->assertSame(2, $result['returned']);
    }

    public function test_success_rate_new_customer_is_no_signal(): void
    {
        Http::fake([
            'merchant.pathao.com/api/v1/login' => Http::response(['access_token' => 'paneltok', 'expires_in' => 3600]),
            'merchant.pathao.com/api/v1/user/success' => Http::response([
                'message' => 'user success rate', 'type' => 'success', 'code' => 200,
                'data' => ['version' => 'v2', 'address_book' => [], 'show_count' => false, 'customer_rating' => 'new_customer'],
            ]),
        ]);
        $this->assertNull((new PathaoDriver)->fraudCheck('01315775550', $this->method));
    }

    public function test_cancel_reports_no_cancel_api(): void
    {
        $result = (new PathaoDriver)->cancelBooking($this->order, $this->method);
        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('no cancel API', $result['note']);
    }

    public function test_connection_proves_token(): void
    {
        $this->fakeToken();
        $this->assertTrue((new PathaoDriver)->testConnection($this->method)['ok']);
    }
}
