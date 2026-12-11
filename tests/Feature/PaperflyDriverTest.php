<?php

// Paperfly wire contract (rebuilt 2026-12-10): the old driver called
// a retired endpoint (/order_information/new_order_v2.php) with the
// key in the body and receiver* fields, and Paperfly's live server
// answered an Apache 404 - a real Sitara Fashion booking failed with
// "Paperfly rejected the booking (HTTP 404)". These tests pin the
// current contract: POST /merchant/api/service/new_order_v2.php,
// Basic Auth (panel login) + the paperflykey HEADER on every call,
// camelCase create fields with string numerics, an 11-digit customer
// phone, and the milestone-matrix tracking response.

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Couriers\PaperflyDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperflyDriverTest extends TestCase
{
    use RefreshDatabase;

    private CourierMethod $method;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Sitara Fashion', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->method = CourierMethod::create([
            'business_id' => 1, 'name' => 'Paperfly', 'courier_type' => 'PAPERFLY',
            'charge_inside_dhaka' => 100, 'charge_outside_dhaka' => 150, 'is_active' => true,
            'credentials' => ['username' => 'panel-user', 'password' => 'panel-pass', 'api_key' => 'pf-key-123'],
        ]);
        $this->order = Order::create([
            'business_id' => 1, 'invoice_no' => 'OB2001',
            'customer_name' => 'Nur Islam', 'customer_phone' => '+8801351175022',
            'customer_address' => 'Singra Bazar', 'area' => 'Singra', 'district' => 'Natore',
            'status' => 'Processing', 'grand_total' => 1350, 'advance' => 0,
        ]);
        OrderItem::create([
            'order_id' => $this->order->id, 'name' => 'Three Piece', 'qty' => 1,
            'price' => 1200,
        ]);
        $this->order->load('items');
    }

    public function test_create_booking_uses_the_current_endpoint_auth_and_fields(): void
    {
        Http::fake([
            'api.paperfly.com.bd/*' => Http::response([
                'success' => ['message' => 'successfully inserted', 'tracking_number' => 'Z-101225-12345-A1-A1', 'tracking_barcode' => '751820115459'],
                'response_code' => 200,
            ], 200),
        ]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $this->method);

        $this->assertTrue($result['ok']);
        $this->assertSame('Z-101225-12345-A1-A1', $result['tracking_id']);

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://api.paperfly.com.bd/merchant/api/service/new_order_v2.php'
                && $request->hasHeader('Authorization', 'Basic ' . base64_encode('panel-user:panel-pass'))
                && $request->hasHeader('paperflykey', 'pf-key-123')
                && $data['merchantOrderReference'] === 'SN1-OB2001'
                && $data['storeName'] === 'Sitara Fashion'
                && $data['productBrief'] === 'Three Piece x1'
                && $data['packagePrice'] === '1350'
                && $data['max_weight'] === '1'
                && $data['customerName'] === 'Nur Islam'
                && $data['customerPhone'] === '01351175022'; // +880 form normalised to 11 digits
        });
    }

    public function test_create_booking_reports_a_rejection_with_its_http_status(): void
    {
        // A plain-text refusal is reported in Paperfly's own words.
        Http::fake(['api.paperfly.com.bd/*' => Http::response('Not Found', 404)]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $this->method);

        $this->assertFalse($result['ok']);
        $this->assertSame('Not Found', $result['error']);
    }

    public function test_create_booking_falls_back_to_the_http_status_when_paperfly_says_nothing(): void
    {
        Http::fake(['api.paperfly.com.bd/*' => Http::response('', 500)]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $this->method);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('500', $result['error']);
    }

    public function test_a_422_with_a_plain_text_body_is_reported_word_for_word(): void
    {
        // Live lesson 2026-12-10: Paperfly's 422 carried no json
        // message, so the booking log could only say "HTTP 422".
        // The raw body text must reach the error and the log.
        Http::fake(['api.paperfly.com.bd/*' => Http::response('The customer address field is required.', 422)]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $this->method);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('customer address', $result['error']);
        $this->assertSame('The customer address field is required.', $result['raw']['body']);
    }

    public function test_a_wordless_422_means_the_invoice_already_exists_at_paperfly(): void
    {
        // Live proof 2026-12-10: the same payload books under a fresh
        // reference, so a 422 with no words is the duplicate refusal.
        Http::fake(['api.paperfly.com.bd/*' => Http::response('', 422)]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $this->method);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('already has an order with this reference number', $result['error']);
    }

    public function test_tracking_derives_status_from_the_milestone_matrix(): void
    {
        // One fake per test: Laravel answers from the first matching stub.
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['success' => ['message' => 'success', 'trackingStatus' => [[
            'Pick' => 'Yes', 'PickTime' => '2026-12-10 09:00:00',
            'inTransit' => 'Yes', 'inTransitTime' => '2026-12-10 10:00:00',
            'Delivered' => '', 'DeliveredTime' => '', 'Returned' => '', 'ReturnedTime' => '',
        ]]], 'response_code' => 200], 200)]);

        $this->assertSame('In Transit', app(PaperflyDriver::class)->getStatus($this->order, $this->method)['courier_status']);
    }

    public function test_tracking_reads_a_delivered_matrix(): void
    {
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['success' => ['message' => 'success', 'trackingStatus' => [[
            'Pick' => 'Yes', 'inTransit' => 'Yes',
            'Delivered' => 'Yes', 'DeliveredTime' => '2026-12-10 12:00:00', 'Returned' => '',
        ]]], 'response_code' => 200], 200)]);

        $this->assertSame('Delivered', app(PaperflyDriver::class)->getStatus($this->order, $this->method)['courier_status']);
    }

    public function test_tracking_reads_a_returned_matrix(): void
    {
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['success' => ['message' => 'success', 'trackingStatus' => [[
            'Pick' => 'Yes', 'Delivered' => '', 'Returned' => 'Yes', 'ReturnedTime' => '2026-12-10 13:00:00',
        ]]], 'response_code' => 200], 200)]);

        $this->assertSame('Returned', app(PaperflyDriver::class)->getStatus($this->order, $this->method)['courier_status']);
    }

    public function test_tracking_with_no_milestone_reached_is_booked_awaiting_pickup(): void
    {
        Http::fake(['api.paperfly.com.bd/*' => Http::response(['success' => ['message' => 'success', 'trackingStatus' => [[
            'Pick' => '', 'PickTime' => '', 'inTransit' => '', 'Delivered' => '', 'Returned' => '',
        ]]], 'response_code' => 200], 200)]);

        // The parcel exists at Paperfly; nothing reached yet means
        // booked and awaiting pickup, not a failed check.
        $result = app(PaperflyDriver::class)->getStatus($this->order, $this->method);
        $this->assertTrue($result['ok']);
        $this->assertSame('Booked', $result['courier_status']);
    }

    public function test_the_guide_paperflykey_is_sent_when_the_seller_saved_none(): void
    {
        $noKey = CourierMethod::create([
            'business_id' => 1, 'name' => 'Paperfly No Key', 'courier_type' => 'PAPERFLY',
            'charge_inside_dhaka' => 100, 'charge_outside_dhaka' => 150, 'is_active' => true,
            'credentials' => ['username' => 'panel-user', 'password' => 'panel-pass'],
        ]);
        Http::fake([
            'api.paperfly.com.bd/*' => Http::response([
                'success' => ['message' => 'successfully inserted', 'tracking_number' => 'Z-1', 'tracking_barcode' => '7'],
                'response_code' => 200,
            ], 200),
        ]);

        $result = app(PaperflyDriver::class)->createBooking($this->order, $noKey);

        $this->assertTrue($result['ok']);
        // The shared key printed in Paperfly's own Developer Guide.
        Http::assertSent(fn ($request) => $request->hasHeader('paperflykey', 'Paperfly_~La?Rj73FcLm'));
    }

    public function test_connection_test_requires_the_panel_login(): void
    {
        $noLogin = CourierMethod::create([
            'business_id' => 1, 'name' => 'Paperfly No Login', 'courier_type' => 'PAPERFLY',
            'charge_inside_dhaka' => 100, 'charge_outside_dhaka' => 150, 'is_active' => true,
            'credentials' => ['api_key' => 'pf-key-123'],
        ]);

        $result = app(PaperflyDriver::class)->testConnection($noLogin);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Username + Password', $result['message']);
    }

    public function test_connection_is_connected_only_when_login_returns_a_token(): void
    {
        Http::fake([
            'go-app.paperfly.com.bd/merchant/api/react/authentication/login_using_password.php' => Http::sequence()
                ->push(['token' => 'tok-1'])
                ->push(['message' => 'Invalid credentials'], 401),
        ]);

        $this->assertTrue(app(PaperflyDriver::class)->testConnection($this->method)['ok']);
        $this->assertFalse(app(PaperflyDriver::class)->testConnection($this->method)['ok']);
    }

    public function test_smart_check_counts_delivered_vs_returned_records(): void
    {
        Http::fake([
            'go-app.paperfly.com.bd/merchant/api/react/authentication/login_using_password.php' => Http::response(['token' => 'tok-1']),
            'go-app.paperfly.com.bd/merchant/api/react/smart-check/smart-check-v2.php*' => Http::response([
                'delivered' => 3,
                'partial' => 0,
                'returned' => 1,
                'total' => 4,
                'smart_check' => ['label' => 'Good', 'delivery_rate' => 75, 'return_rate' => 25],
            ]),
        ]);

        $result = app(PaperflyDriver::class)->fraudCheck('01351175022', $this->method);

        $this->assertSame(75.0, $result['rate']);
        $this->assertSame(3, $result['delivered']);
        $this->assertSame(1, $result['returned']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'smart-check/smart-check-v2.php')
            && $request->hasHeader('Authorization', 'Bearer tok-1')
            && $request['search_text'] === '01351175022');
    }

    public function test_smart_check_with_no_finished_history_is_no_signal(): void
    {
        Http::fake([
            'go-app.paperfly.com.bd/merchant/api/react/authentication/login_using_password.php' => Http::response(['token' => 'tok-1']),
            'go-app.paperfly.com.bd/merchant/api/react/smart-check/smart-check-v2.php*' => Http::response([
                'delivered' => 0,
                'partial' => 0,
                'returned' => 0,
                'total' => 0,
                'smart_check' => ['label' => 'No Data Available', 'delivery_rate' => 0, 'return_rate' => 0],
            ]),
        ]);

        $this->assertNull(app(PaperflyDriver::class)->fraudCheck('01351175022', $this->method));
    }
}
