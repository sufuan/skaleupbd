<?php

// Goes in: tests/Feature/CourierJourneyFixTest.php (new file).
// Journey fix round 2026-12-09, Group B — courier booking correctness:
//   B1  a Dhaka Woo order (district stored as the "BD-13" state code)
//       must resolve to Inside Dhaka charges, not Outside.
//   B4  deleting a courier removes its zone names from the order
//       forms' delivery-method list.
//   B5  saving an API courier with credentials the courier rejects
//       must NOT leave it shown as Connected.
//   B6  the Parcels page gains a Delivered filter, and its courier
//       filter lists the shop's own courier methods (two manual
//       couriers no longer collapse into one "Manual (Other)").

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\IntegrationConnection;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\DeliveryMethodList;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CourierJourneyFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    /** A product counts as trading activity, which completes the store
     *  setup gate for the settings / delivery routes below. */
    private function unlockSetup(): void
    {
        Product::create([
            'business_id' => 1, 'name' => 'Baseball Cap', 'sku' => 'CAP-1',
            'price' => 350, 'cost' => 200, 'stock_qty' => 10, 'reserved_qty' => 0, 'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------ B1

    public function test_dhaka_zone_matching_accepts_names_codes_and_extra_text(): void
    {
        $this->assertTrue(CourierMethod::isInsideDhaka('Dhaka'));
        $this->assertTrue(CourierMethod::isInsideDhaka('dhaka'));
        $this->assertTrue(CourierMethod::isInsideDhaka('BD-13'));   // WooCommerce's state code for Dhaka
        $this->assertTrue(CourierMethod::isInsideDhaka('bd-13'));
        $this->assertTrue(CourierMethod::isInsideDhaka('Dhaka, Bangladesh'));
        $this->assertFalse(CourierMethod::isInsideDhaka('Gaibandha'));
        $this->assertFalse(CourierMethod::isInsideDhaka('BD-27'));  // Gaibandha's code is not Dhaka's
        $this->assertFalse(CourierMethod::isInsideDhaka(''));
        $this->assertFalse(CourierMethod::isInsideDhaka(null));
    }

    public function test_woo_order_with_bd13_state_code_gets_inside_dhaka_charge(): void
    {
        app(TokenService::class)->manualCredit(1, 10, 'test grant', null);

        $conn = IntegrationConnection::create([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'active',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat('b', 44),
            'failure_count'        => 0,
        ]);

        // The payload shape a real Bangladeshi Woo store sends: the
        // state carries the ISO code, the city carries the name.
        $wooOrder = [
            'id' => 9101, 'status' => 'processing',
            'billing' => [
                'first_name' => 'Dhaka', 'last_name' => 'Buyer', 'phone' => '01744444444',
                'address_1' => 'House 2, Road 5, Dhanmondi', 'city' => 'Dhaka', 'state' => 'BD-13',
            ],
            'line_items' => [
                ['product_id' => 501, 'variation_id' => 0, 'name' => 'Baseball Cap', 'sku' => 'CAP-1', 'quantity' => 1, 'subtotal' => '350'],
            ],
            'discount_total' => '0', 'shipping_total' => '60', 'total' => '410',
        ];

        $orderId = app(WooCommerceOrderImporter::class)->importOrder($conn, $wooOrder, ['processing' => 'Pending']);
        $this->assertNotNull($orderId);

        $order = Order::findOrFail($orderId);
        $method = CourierMethod::create([
            'business_id' => 1, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'credentials' => [],
        ]);

        // The stored district is the code, yet the zone decision (and
        // therefore the charge and the saved "- Inside Dhaka" label)
        // must land on Inside Dhaka.
        $this->assertSame('BD-13', $order->district);
        $this->assertEquals(60.0, $method->chargeFor($order->effectiveDistrict()));
    }

    // ------------------------------------------------------------------ B4 + B5

    public function test_deleting_a_courier_removes_its_zone_names_from_the_method_list(): void
    {
        $this->unlockSetup();
        $seller = $this->seller();
        // Saving an API courier proves the credentials against the courier
        // itself (owner order 2026-12-11, covered by the rejected/accepted
        // tests below), so the connect here must fake Steadfast accepting
        // them - without this the test made a real network call with dummy
        // keys and the (correct) refusal left nothing to delete.
        config(['couriers.mock' => false]);
        Http::fake([
            'https://portal.packzy.com/api/v1/ping' => Http::response(['message' => 'pong'], 200),
            'https://portal.packzy.com/api/v1/get_balance' => Http::response(['current_balance' => 500], 200),
        ]);

        $this->actingAs($seller)->post('/settings/couriers', [
            'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120,
            'credentials' => ['api_key' => 'key-1', 'api_secret' => 'secret-1'],
        ])->assertSessionHas('success');

        $list = app(DeliveryMethodList::class);
        $this->assertContains('Steadfast - Inside Dhaka', $list->forBusiness(1));
        $this->assertContains('Steadfast - Outside Dhaka', $list->forBusiness(1));

        $method = CourierMethod::where('business_id', 1)->where('courier_type', 'STEADFAST')->firstOrFail();
        $this->actingAs($seller)->delete('/settings/couriers/' . $method->id)
            ->assertSessionHas('success');

        $after = $list->forBusiness(1);
        $this->assertNotContains('Steadfast - Inside Dhaka', $after);
        $this->assertNotContains('Steadfast - Outside Dhaka', $after);
    }

    public function test_api_courier_with_rejected_credentials_is_not_saved_as_connected(): void
    {
        $this->unlockSetup();
        config(['couriers.mock' => false]);
        Http::fake([
            'https://portal.packzy.com/api/v1/ping' => Http::response(['message' => 'pong'], 200),
            'https://portal.packzy.com/api/v1/get_balance' => Http::response(['message' => 'Unauthenticated'], 401),
        ]);

        $this->actingAs($this->seller())->post('/settings/couriers', [
            'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120,
            'credentials' => ['api_key' => 'fake-key', 'api_secret' => 'fake-secret'],
        ])->assertSessionHas('error', 'Steadfast did not accept these credentials (HTTP 401)');

        // Owner order 2026-12-11: connect হলে row দেখাবে, না হলে
        // কিছুই দেখাবে না - a rejected connection saves no row.
        $this->assertNull(CourierMethod::where('business_id', 1)->where('courier_type', 'STEADFAST')->first());
    }

    public function test_api_courier_with_accepted_credentials_stays_connected(): void
    {
        $this->unlockSetup();
        config(['couriers.mock' => false]);
        Http::fake([
            'https://portal.packzy.com/api/v1/ping' => Http::response(['message' => 'pong'], 200),
            'https://portal.packzy.com/api/v1/get_balance' => Http::response(['current_balance' => 500], 200),
        ]);

        $this->actingAs($this->seller())->post('/settings/couriers', [
            'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120,
            'credentials' => ['api_key' => 'real-key', 'api_secret' => 'real-secret'],
        ])->assertSessionHas('success');

        $method = CourierMethod::where('business_id', 1)->where('courier_type', 'STEADFAST')->firstOrFail();
        $this->assertTrue((bool) $method->is_active);
    }

    public function test_manual_courier_saves_connected_without_any_api_check(): void
    {
        $this->unlockSetup();
        config(['couriers.mock' => false]);
        Http::fake();

        $this->actingAs($this->seller())->post('/settings/couriers', [
            'name' => 'Journey Manual Courier', 'courier_type' => 'OTHERS',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120,
        ])->assertSessionHas('success');

        $method = CourierMethod::where('business_id', 1)->where('courier_type', 'OTHERS')->firstOrFail();
        $this->assertTrue((bool) $method->is_active);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ B6

    public function test_parcels_page_has_delivered_filter_and_per_method_courier_filter(): void
    {
        $this->unlockSetup();
        $seller = $this->seller();

        $journey = CourierMethod::create([
            'business_id' => 1, 'name' => 'Journey Manual Courier', 'courier_type' => 'OTHERS',
            'is_active' => true, 'credentials' => [],
        ]);
        $rider = CourierMethod::create([
            'business_id' => 1, 'name' => 'Shop Rider', 'courier_type' => 'OTHERS',
            'is_active' => true, 'credentials' => [],
        ]);

        $mk = fn (CourierMethod $m, string $status, array $extra = []) => Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB' . $m->id . $status, 'customer_name' => 'Parcel Buyer',
            'customer_phone' => '01755555555', 'status' => $status, 'courier_method_id' => $m->id,
            'source' => 'WEB', 'grand_total' => 500,
        ], $extra));
        $delivered = $mk($journey, 'Delivered', ['shipped_at' => now()->subDays(2), 'delivered_at' => now()->subDay()]);
        $mk($rider, 'Shipped', ['shipped_at' => now()->subDay(), 'tracking_id' => 'TRK-1']);

        // The Delivered pill exists, counts the delivered parcel and
        // filters to it.
        $this->actingAs($seller)->get('/delivery/parcels?status=Delivered')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Delivery/Parcels')
                ->where('counts.Delivered', 1)
                ->where('parcels.0.id', $delivered->id)
                // The courier filter is built from the shop's own
                // methods, each under its own name.
                ->where('couriers.0.label', 'Journey Manual Courier')
                ->where('couriers.1.label', 'Shop Rider'));

        // Filtering by the Journey method (its id) returns only its
        // parcels — the two manual couriers are told apart now.
        $this->actingAs($seller)->get('/delivery/parcels?status=all&courier=' . $journey->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Delivery/Parcels')
                ->has('parcels', 1)
                ->where('parcels.0.id', $delivered->id));
    }
}
