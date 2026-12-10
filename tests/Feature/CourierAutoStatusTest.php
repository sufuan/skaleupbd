<?php

// Automatic courier status updates (owner order 2026-12-10): a seller
// who connects a courier must never have to register a webhook URL or
// invent / sync a webhook secret in the courier's panel. Two mechanisms
// make the statuses arrive by themselves, both proven here on Paperfly:
//   1. the courier:sync-statuses sweep pulls each in-flight parcel's
//      live status from the courier's own API (BookingService::
//      forceCheck) on a 10-minute-per-parcel throttle;
//   2. a Paperfly webhook with NO secret saved is only a doorbell -
//      the payload is never believed; the status truth is pulled from
//      Paperfly's API before anything is applied.
// A saved secret keeps the old strict behaviour: a wrong signature
// still fails closed with a 401.

namespace Tests\Feature;

use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CourierAutoStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The dev .env runs couriers in mock mode (the mock driver always
        // answers "In Transit"); these tests need the real Paperfly
        // driver behind Http::fake.
        config(['couriers.mock' => false]);

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    /** Paperfly connected the way a seller connects it: panel login +
     *  API key only. Deliberately NO webhook_secret. */
    private function paperfly(array $credentials = []): CourierMethod
    {
        return CourierMethod::create([
            'business_id' => 1, 'name' => 'Paperfly', 'courier_type' => 'PAPERFLY',
            'charge_inside_dhaka' => 100, 'charge_outside_dhaka' => 150, 'is_active' => true,
            'credentials' => array_merge([
                'username' => 'panel-user', 'password' => 'panel-pass', 'api_key' => 'pf-api-key',
            ], $credentials),
        ]);
    }

    private function shippedOrder(CourierMethod $method, string $invoice, string $tracking, array $extra = []): Order
    {
        return Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => $invoice,
            'customer_name' => 'Courier Customer', 'customer_phone' => '01712345678',
            'status' => 'Shipped', 'grand_total' => 850,
            'courier_method_id' => $method->id,
            'tracking_id' => $tracking, 'consignment_id' => $tracking,
            'courier_status' => 'In Transit',
        ], $extra));
    }

    /** Fake Paperfly's tracking API: the driver asks by ReferenceNumber
     *  (the shop-prefixed reference, SN{business}-OB1001) and reads the
     *  MILESTONE MATRIX Paperfly answers with (value + time columns;
     *  "" means "not happened"). */
    private function fakePaperflyTracking(array $statusByInvoice): void
    {
        Http::fake(function ($request) use ($statusByInvoice) {
            $ref = preg_replace('/^SN\d+-/', '', (string) ($request->data()['ReferenceNumber'] ?? ''));
            $status = $statusByInvoice[$ref] ?? 'In Transit';
            $matrix = [
                'Pick' => 'Yes', 'PickTime' => '2026-12-10 09:00:00',
                'inTransit' => '', 'inTransitTime' => '',
                'Delivered' => '', 'DeliveredTime' => '',
                'Returned' => '', 'ReturnedTime' => '',
            ];
            if ($status === 'Delivered') {
                $matrix['inTransit'] = 'Yes';
                $matrix['Delivered'] = 'Yes';
                $matrix['DeliveredTime'] = '2026-12-10 12:00:00';
            } elseif ($status === 'In Transit') {
                $matrix['inTransit'] = 'Yes';
                $matrix['inTransitTime'] = '2026-12-10 10:00:00';
            }

            return Http::response(['success' => ['message' => 'success', 'trackingStatus' => [$matrix]], 'response_code' => 200], 200);
        });
    }

    // ------------------------------------------------------------- sweep

    public function test_sweep_pulls_statuses_from_the_courier_api_by_itself(): void
    {
        $method = $this->paperfly();
        $delivered = $this->shippedOrder($method, 'OB1001', 'PF-TRK-1');
        $inTransit = $this->shippedOrder($method, 'OB1002', 'PF-TRK-2');
        // Checked a minute ago: the 10-minute throttle must leave it
        // alone even though Paperfly would now call it delivered.
        $throttled = $this->shippedOrder($method, 'OB1003', 'PF-TRK-3', ['courier_checked_at' => now()->subMinute()]);

        $this->fakePaperflyTracking(['OB1001' => 'Delivered', 'OB1002' => 'In Transit', 'OB1003' => 'Delivered']);

        $this->artisan('courier:sync-statuses')->assertExitCode(0);

        $this->assertSame('Delivered', $delivered->fresh()->status);
        $this->assertNotNull($delivered->fresh()->courier_checked_at);

        $this->assertSame('Shipped', $inTransit->fresh()->status);
        $this->assertNotNull($inTransit->fresh()->courier_checked_at);

        $this->assertSame('Shipped', $throttled->fresh()->status);
    }

    // ------------------------------------------------- webhook doorbell

    public function test_paperfly_webhook_without_secret_believes_the_api_not_the_payload(): void
    {
        $method = $this->paperfly();
        $order = $this->shippedOrder($method, 'OB1001', 'PF-TRK-1');
        $this->fakePaperflyTracking(['OB1001' => 'Delivered']);

        // The payload CLAIMS delivery; with no secret saved it is only
        // a doorbell - but Paperfly's API confirms it, so it lands.
        $this->postJson('/api/webhooks/paperfly/dm/' . $method->id, [
            'tracking_id' => 'PF-TRK-1', 'merchant_reference' => 'OB1001',
            'event' => 'order.delivered', 'status' => 'Delivered',
        ])->assertOk();

        $this->assertSame('Delivered', $order->fresh()->status);
    }

    public function test_paperfly_webhook_without_secret_ignores_a_lying_payload(): void
    {
        $method = $this->paperfly();
        $order = $this->shippedOrder($method, 'OB1001', 'PF-TRK-1');
        // The API says the parcel is still travelling.
        $this->fakePaperflyTracking(['OB1001' => 'In Transit']);

        // A forged doorbell ring claiming delivery must move nothing.
        $this->postJson('/api/webhooks/paperfly/dm/' . $method->id, [
            'tracking_id' => 'PF-TRK-1', 'merchant_reference' => 'OB1001',
            'event' => 'order.delivered', 'status' => 'Delivered',
        ])->assertOk();

        $this->assertSame('Shipped', $order->fresh()->status);
    }

    // ------------------------------------------- secret mode stays strict

    public function test_paperfly_webhook_with_secret_still_rejects_a_wrong_signature(): void
    {
        $method = $this->paperfly(['webhook_secret' => 'pf-webhook-secret']);
        $order = $this->shippedOrder($method, 'OB1001', 'PF-TRK-1');
        $this->fakePaperflyTracking(['OB1001' => 'Delivered']);

        $this->postJson('/api/webhooks/paperfly/dm/' . $method->id, [
            'tracking_id' => 'PF-TRK-1', 'merchant_reference' => 'OB1001',
            'event' => 'order.delivered', 'status' => 'Delivered',
        ], ['X-Webhook-Signature' => 'totally-wrong'])->assertStatus(401);

        $this->assertSame('Shipped', $order->fresh()->status);
    }
}
