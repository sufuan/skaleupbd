<?php

// Goes in: tests/Feature/WooShippingZoneTest.php (new file).
// Owner's simple rule 2026-12-07: at WooCommerce connect time, check
// ONCE whether the store has any shipping method. If it has, touch
// nothing. If it has none, create ONE Bangladesh zone with ONE flat
// rate — the rate being the seller's existing outside-Dhaka delivery
// charge (business.default_delivery_cost_outside), never a new
// setting of its own.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class WooShippingZoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function connection(): IntegrationConnection
    {
        return IntegrationConnection::create([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'active',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_' . str_repeat('c', 44),
            'failure_count'        => 0,
        ]);
    }

    private function service(WooCommerceClient $client): WooCommerceConnectService
    {
        return new WooCommerceConnectService($client, app(IntegrationHost::class));
    }

    public function test_existing_shipping_method_is_left_alone(): void
    {
        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listShippingZones')->once()
            ->andReturn([['id' => 0], ['id' => 5, 'name' => 'Inside Dhaka']]);
        $client->shouldReceive('listShippingZoneMethods')->once()
            ->with(Mockery::any(), Mockery::any(), Mockery::any(), 5)
            ->andReturn([['id' => 1, 'method_id' => 'flat_rate']]);
        $client->shouldNotReceive('createShippingZone');

        $this->assertSame('exists', $this->service($client)->ensureShippingZone($this->connection()));
    }

    public function test_no_shipping_method_creates_one_bangladesh_zone_with_the_shops_own_charge(): void
    {
        // The one usual place: the shop's outside-Dhaka delivery charge.
        app(SettingsService::class)->set('business.1.default_delivery_cost_outside', 130);

        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listShippingZones')->once()
            ->andReturn([['id' => 0], ['id' => 7, 'name' => 'Empty zone']]);
        $client->shouldReceive('listShippingZoneMethods')->once()
            ->andReturn([]);
        $client->shouldReceive('createShippingZone')->once()
            ->with(Mockery::any(), Mockery::any(), Mockery::any(), 'Bangladesh')
            ->andReturn(9);
        $client->shouldReceive('setShippingZoneLocations')->once()
            ->with(Mockery::any(), Mockery::any(), Mockery::any(), 9, [['code' => 'BD', 'type' => 'country']])
            ->andReturn(true);
        $client->shouldReceive('createShippingZoneMethod')->once()
            ->with(Mockery::any(), Mockery::any(), Mockery::any(), 9, '130')
            ->andReturn(true);

        $this->assertSame('created', $this->service($client)->ensureShippingZone($this->connection()));
    }

    public function test_store_unreachable_reports_failed_without_throwing(): void
    {
        $client = Mockery::mock(WooCommerceClient::class);
        $client->shouldReceive('listShippingZones')->once()
            ->andThrow(new \RuntimeException('connection refused'));

        $this->assertSame('failed', $this->service($client)->ensureShippingZone($this->connection()));
    }
}
