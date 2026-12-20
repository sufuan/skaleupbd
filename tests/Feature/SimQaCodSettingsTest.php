<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\Storefront;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\DashboardStatsService;
use App\Services\FinanceService;
use App\Services\SettlementService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Simulation browser QA 2026-12-20: Dashboard Pending COD ৳0 with a
 * shipped ৳384 parcel; Finance COD panel label vs figure; admin
 * Customer dues ৳680 unexplained; seller Settings home blank.
 */
class SimQaCodSettingsTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['simulation.enabled' => false]);
    }

    private function shop(): array
    {
        $b = Business::create(['name' => 'QA '.uniqid(), 'public_id' => 'qa-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'qa-'.uniqid(), 'status' => 'published']);
        app(BusinessProvisioner::class)->ensureSeeds($b);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);

        return [$b, $u];
    }

    private function order(int $biz, array $o = []): Order
    {
        $this->seq++;

        return Order::create(array_merge([
            'business_id' => $biz, 'invoice_no' => 'OB'.(300 + $this->seq),
            'customer_name' => 'Rahim', 'customer_phone' => '01711111111',
            'customer_address' => 'House 5, Mirpur', 'district' => 'Dhaka', 'area' => 'Mirpur',
            'status' => 'Shipped', 'source' => 'FB', 'subtotal' => 424, 'discount' => 0,
            'delivery_charge' => 60, 'advance' => 100, 'grand_total' => 484,
            'approved_at' => now(), 'shipped_at' => now(),
        ], $o));
    }

    public function test_dashboard_pending_cod_counts_shipped_plus_delivered_courier_still_only(): void
    {
        [$b] = $this->shop();
        [$b2] = $this->shop();
        $m = CourierMethod::create(['business_id' => $b->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST',
            'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true,
            'credentials' => ['api_key' => 'k', 'api_secret' => 's']]);

        // The QA parcel: shipped, COD 484 - 100 advance = 384. Was 0.
        $this->order($b->id, ['courier_method_id' => $m->id]);
        $this->assertEquals(384, app(SettlementService::class)->pendingCod($b->id));

        // Not pending COD: not gone out, will not be collected, history,
        // fully advanced, another shop, hand-delivered (cash in hand).
        foreach (['Pending', 'Processing', 'Returned', 'Cancelled', 'Pending Return'] as $s) {
            $this->order($b->id, ['status' => $s, 'advance' => 0, 'grand_total' => 9999]);
        }
        $this->order($b->id, ['is_history' => true, 'advance' => 0, 'grand_total' => 9999]);
        $this->order($b->id, ['advance' => 484]);
        $this->order($b->id, ['status' => 'Delivered', 'advance' => 0, 'grand_total' => 440]); // hand: no courier
        $this->order($b2->id, ['advance' => 0, 'grand_total' => 9999]);
        $this->assertEquals(384, app(SettlementService::class)->pendingCod($b->id));

        // Delivered courier parcel adds its NET still-with-courier
        // (1060 COD - 60 charge = 1000), exactly Finance's figure.
        $this->order($b->id, ['status' => 'Delivered', 'courier_method_id' => $m->id,
            'advance' => 0, 'grand_total' => 1060, 'delivered_at' => now()]);
        $bridge = app(FinanceService::class)->bridge($b->id);
        // Bridge "sales" is courier-delivered COD only: not the 440
        // hand delivery, not the shipped 384, not delivered sales.
        $this->assertEquals(1060, $bridge['sales']);
        $this->assertEquals(1000, $bridge['still']);
        $this->assertEquals(1384, app(SettlementService::class)->pendingCod($b->id));

        // Dashboard surface, and all-time: a range with no orders in it
        // still owes the same Pending COD (never the date cohort).
        $ov = app(DashboardStatsService::class)->overview($b->id, '2020-01-01', '2020-01-02');
        $this->assertEquals(1384, $ov['pending_cod']);
        $this->assertEquals(0, $ov['revenue']); // profit/revenue definitions untouched
        $this->assertEquals(0, $ov['profit']);
    }

    public function test_admin_customer_dues_is_his_own_shop_only_and_never_leaks_sellers(): void
    {
        [$b] = $this->shop();
        $admin = User::factory()->create(['is_platform_admin' => true, 'business_id' => null, 'role' => 'admin']);
        $own = ShopContext::adminShopId();
        $this->assertNotSame($b->id, $own);

        // Admin's own shipped order due 680 (the QA figure), plus a
        // seller's much larger dues and admin delivered/cancelled rows.
        $this->order($own, ['advance' => 0, 'grand_total' => 680]);
        $this->order($own, ['status' => 'Delivered', 'advance' => 0, 'grand_total' => 5000]);
        $this->order($own, ['status' => 'Cancelled', 'advance' => 0, 'grand_total' => 5000]);
        $this->order($b->id, ['advance' => 0, 'grand_total' => 9999]);
        $this->order($b->id, ['status' => 'Pending', 'advance' => 0, 'grand_total' => 8888]);

        $this->assertSame(['total' => 680.0, 'count' => 1], app(FinanceService::class)->dues($own));
        $props = $this->actingAs($admin)->get('/finance')->assertOk()->viewData('page')['props'];
        $this->assertEquals(680, $props['dues']);
        $this->assertSame(1, $props['duesCount']);
    }

    public function test_seller_settings_home_props_are_complete_and_unknown_group_means_home(): void
    {
        [, $u] = $this->shop();

        foreach (['/settings', '/settings?group=home', '/settings?group=dashboard', '/settings?group=nonsense'] as $url) {
            $p = $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
            $this->assertSame('home', $p['group'], $url);
            $this->assertTrue($p['hasShop'], $url);
            $this->assertFalse($p['isPlatform'], $url);
            $this->assertCount(6, $p['home']['checks'], $url);
            $this->assertCount(5, $p['home']['cards'], $url);
        }
        // Real groups and the courier alias still pass through.
        $this->assertSame('api', $this->actingAs($u)->get('/settings?group=courier')->assertOk()->viewData('page')['props']['group']);
        $this->assertSame('business', $this->actingAs($u)->get('/settings?group=business')->assertOk()->viewData('page')['props']['group']);
    }
}
