<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallEvidence;
use App\Models\CallMinutePack;
use App\Models\CallPackage;
use App\Models\CourierMethod;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PixelEvent;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\SmsLog;
use App\Models\Storefront;
use App\Models\StorefrontDomain;
use App\Models\User;
use App\Services\AttributionService;
use App\Services\CallCenter\CallConfigService;
use App\Services\CallCenter\CallReportService;
use App\Services\DashboardStatsService;
use App\Services\FinanceService;
use App\Services\MetaAdsService;
use App\Services\OrderService;
use App\Services\PixelService;
use App\Services\PosService;
use App\Services\RegistrationVerificationService;
use App\Services\SettingsService;
use App\Services\SmsService;
use App\Services\TokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PartABAndDecisionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->platformAdmin()->create();
    }

    private function shop(string $name = 'Test Shop', int $balance = 500): array
    {
        $b = Business::create([
            'name' => $name, 'public_id' => 'sh-'.uniqid(), 'status' => 'approved',
            'owner_name' => 'Owner', 'phone' => '01711111111',
        ]);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => $balance, 'status' => 'active', 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published']);
        app(FinanceService::class)->ensureCategories($b->id);
        $cash = FinanceAccount::create(['business_id' => $b->id, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0, 'active' => true]);
        $u = User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin']);

        return [$b, $u, $cash];
    }

    public function test_custom_package_days_create_purchase_wipe_and_expire_to_zero(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00', 'UTC'));
        try {
            // Admin creates custom 7-day pack & 15-day pack
            $this->actingAs($this->admin)->post('/settings/packages', [
                'name' => 'Weekly Trial', 'price_bdt' => 199, 'credits' => 100,
                'validity_type' => 'custom', 'validity_days' => 7,
            ])->assertSessionHas('success');

            $pack7 = PointPack::where('name', 'Weekly Trial')->firstOrFail();
            $this->assertSame(7, (int) $pack7->validity_days);

            // Custom without days is refused
            $this->actingAs($this->admin)->post('/settings/packages', [
                'name' => 'Bad Custom', 'price_bdt' => 100, 'credits' => 50,
                'validity_type' => 'custom',
            ])->assertSessionHasErrors('validity_days');

            [$b] = $this->shop('Cycle Shop', 0);
            $tokens = app(TokenService::class);
            $tokens->purchase($b->id, $pack7->id, 199, 'bKash', null, $this->admin->id);
            $w = BusinessWallet::where('business_id', $b->id)->firstOrFail();
            $this->assertSame(100, (int) $w->balance);
            $this->assertSame('2026-12-27', $w->cycle_end->toDateString());

            // Buying monthly pack wipes remaining 100 (never adds!)
            $monthly = PointPack::create([
                'name' => 'Monthly 30', 'price_bdt' => 500, 'credits' => 330,
                'validity_type' => 'monthly', 'is_active' => true,
            ]);
            $tokens->purchase($b->id, $monthly->id, 500, 'bKash', null, $this->admin->id);
            $w->refresh();
            $this->assertSame(330, (int) $w->balance);
            $this->assertSame('2027-01-19', $w->cycle_end->toDateString());

            // After 30 days end -> blocked immediately & expireCycles zeroes to 0
            Carbon::setTestNow(Carbon::parse('2027-01-20 06:00:00', 'UTC'));
            $this->assertFalse($tokens->canAfford($b->id));
            $tokens->expireCycles();
            $this->assertSame(0, $tokens->balance($b->id));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_branding_logo_exists_and_shared_to_login_register_and_blade(): void
    {
        $this->assertFileExists(public_path('images/scalenow-logo.png'));
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->actingAs($this->admin)->post('/admin/settings/branding', [
            'site_name' => 'Brand Live BD', 'logo_url' => $png,
        ])->assertSessionHas('success');

        auth()->logout();
        $login = $this->get('/admin/login')->assertOk();
        $this->assertSame('Brand Live BD', $login->viewData('page')['props']['branding']['site_name']);
        $this->assertStringStartsWith('/storage/platform/', $login->viewData('page')['props']['branding']['logo_url']);
        $this->assertStringContainsString('<link rel="icon"', $login->getContent());

        $reg = $this->get('/register')->assertOk();
        $this->assertSame('Brand Live BD', $reg->viewData('page')['props']['branding']['site_name']);
        $this->assertStringStartsWith('/storage/platform/', $reg->viewData('page')['props']['branding']['logo_url']);
    }

    public function test_live_sms_otp_and_call_center_pricing_wired_to_engines(): void
    {
        $this->actingAs($this->admin)->post('/admin/settings/sms-otp', [
            'provider' => 'amarsms', 'sender_id' => 'SCALENOW', 'mode' => 'live',
            'api_key' => 'live_platform_sms_9999', 'otp_length' => 8, 'otp_expiry_minutes' => 15,
        ])->assertSessionHas('success');

        $cfg = app(SmsService::class)->providerConfig(999, platform: true);
        $this->assertSame('amarsms', $cfg['provider']);
        $this->assertSame('live', $cfg['mode']);
        $this->assertSame('SCALENOW', $cfg['sender_id']);
        $this->assertSame('live_platform_sms_9999', $cfg['api_key']);

        // Call center pricing syncs live rate without modifying CallPackage / CallMinutePack
        $pkgBefore = CallPackage::count();
        $packBefore = CallMinutePack::count();
        $this->actingAs($this->admin)->post('/admin/settings/call-center-pricing', [
            'rate_per_minute_bdt' => 2.5, 'minimum_recharge_bdt' => 500,
        ])->assertSessionHas('success');
        $this->assertEquals(2.5, app(CallConfigService::class)->perMinuteRate());
        $this->assertSame(200, app(CallConfigService::class)->minRechargeMinutes());
        $this->assertSame($pkgBefore, CallPackage::count());
        $this->assertSame($packBefore, CallMinutePack::count());
    }

    public function test_admin_missed_calls_multi_shop_and_reports_100_percent_pure(): void
    {
        [$b1, $u1] = $this->shop('Shop Alpha');
        [$b2, $u2] = $this->shop('Shop Beta');

        $cb1 = MissedCallback::create(['business_id' => $b1->id, 'customer_phone' => '01710000001', 'name' => 'Alpha Caller', 'tries' => 1, 'last_missed_at' => now()]);
        $cb2 = MissedCallback::create(['business_id' => $b2->id, 'customer_phone' => '01710000002', 'name' => 'Beta Caller', 'tries' => 1, 'last_missed_at' => now()]);
        CallEvidence::create(['business_id' => $b1->id, 'call_log_id' => 9001, 'user_id' => $u1->id, 'customer_phone' => '01710000001', 'direction' => 'out', 'status' => 'answered', 'duration_seconds' => 30, 'started_at' => now()]);
        CallEvidence::create(['business_id' => $b2->id, 'call_log_id' => 9002, 'user_id' => $u2->id, 'customer_phone' => '01710000002', 'direction' => 'out', 'status' => 'answered', 'duration_seconds' => 45, 'started_at' => now()]);

        // Admin sees BOTH shops' missed callbacks with real IDs and can resolve Shop 1's callback
        $props = $this->actingAs($this->admin)->get('/call-center/missed')->assertOk()->viewData('page')['props'];
        $ids = collect($props['rows'])->pluck('id')->all();
        $this->assertContains($cb1->id, $ids);
        $this->assertContains($cb2->id, $ids);

        $this->actingAs($this->admin)->post("/call-center/missed/{$cb1->id}/result", ['result' => 'done'])->assertSessionHas('success');
        $this->assertSame('done', $cb1->fresh()->result);
        $this->assertNull($cb2->fresh()->result);

        // Reports are 100% pure per shop
        $r1 = app(CallReportService::class)->staffReport($b1->id, $u1);
        $r2 = app(CallReportService::class)->staffReport($b2->id, $u2);
        $this->assertSame(1, $r1['summary']['total_calls']);
        $this->assertSame(1, $r2['summary']['total_calls']);
        $this->assertSame([$u1->name], collect($r1['rows'])->pluck('staff_name')->all());
        $this->assertSame([$u2->name], collect($r2['rows'])->pluck('staff_name')->all());
    }

    public function test_cancelled_and_returned_orders_never_send_pixel_purchase(): void
    {
        Http::fake(['*' => Http::response(['events_received' => 1, 'code' => 0], 200)]);
        [$b, $u] = $this->shop('Pixel Shop');
        $px = app(PixelService::class);
        $px->save($b->id, 'meta', ['id' => '123456789', 'token' => 'EAA_FAKE_TEST_TOKEN_1234567890'], $u);

        $ord1 = app(OrderService::class)->create($b->id, [
            'customer_name' => 'Buyer 1', 'customer_phone' => '01712345678', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'Item', 'qty' => 1, 'price' => 500]],
        ], $u);
        app(OrderService::class)->changeStatus($ord1, 'Cancelled', $u, 'Customer Request');
        $this->assertSame(0, PixelEvent::where('order_id', $ord1->id)->count());

        // Direct guard check on PixelService
        $px->sendPurchase($ord1->fresh());
        $this->assertSame(0, PixelEvent::where('order_id', $ord1->id)->count());

        // Approve sends Purchase ONCE; later Return never sends again
        $ord2 = app(OrderService::class)->create($b->id, [
            'customer_name' => 'Buyer 2', 'customer_phone' => '01712345679', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'Item', 'qty' => 1, 'price' => 500]],
        ], $u);
        app(OrderService::class)->approve($ord2, $u);
        $this->assertSame(1, PixelEvent::where('order_id', $ord2->id)->where('status', 'sent')->count());
        app(OrderService::class)->changeStatus($ord2->fresh(), 'Shipped', $u);
        app(OrderService::class)->changeStatus($ord2->fresh(), 'Returned', $u);
        $this->assertSame(1, PixelEvent::where('order_id', $ord2->id)->count());
    }

    public function test_order_delete_never_double_refunds_already_refunded_advance(): void
    {
        [$b, $u, $cash] = $this->shop('Adv Shop');
        $ord = app(OrderService::class)->create($b->id, [
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678', 'customer_address' => 'Dhaka',
            'advance' => 500, 'items' => [['name' => 'Item', 'qty' => 1, 'price' => 1000]],
        ], $u);
        $fin = app(FinanceService::class);
        $this->assertEquals(500.0, $fin->accountBalance($cash));

        app(OrderService::class)->changeStatus($ord, 'Cancelled', $u, 'Customer Request');
        $this->actingAs($u)->post("/orders/{$ord->id}/refund-advance")->assertSessionHas('success');
        $this->assertEquals(0.0, $fin->accountBalance($cash));

        // Now delete the cancelled order: must NOT void the advance a second time!
        $this->actingAs($u)->delete("/orders/{$ord->id}", ['reason' => 'Cleanup'])->assertRedirect('/orders');
        $this->assertEquals(0.0, $fin->accountBalance($cash));
    }

    public function test_storefront_setup_key_and_domain_aliases(): void
    {
        [$b, $u] = $this->shop('SF Shop');
        $this->actingAs($u)->from('/storefront/setup')->post('/storefront/connect/key')
            ->assertRedirect('/storefront/setup')->assertSessionHas('fresh_api_key');

        $props = $this->actingAs($u)->get('/storefront/setup')->assertOk()->viewData('page')['props'];
        $this->assertNotEmpty($props['freshKey']);
        $this->assertNotNull($props['apiKey']);

        $sf = Storefront::where('business_id', $b->id)->firstOrFail();
        $dom = StorefrontDomain::create([
            'storefront_id' => $sf->id, 'business_id' => $b->id, 'domain' => 'custom-test.example',
            'status' => 'pending_dns', 'txt_token' => 'skaleup-verify=abc', 'is_primary' => true,
        ]);
        $this->actingAs($u)->post('/storefront/domains/verify')->assertRedirect();
        $this->actingAs($u)->delete('/storefront/domains')->assertSessionHas('success');
        $this->assertFalse(StorefrontDomain::whereKey($dom->id)->exists());
    }

    public function test_call_panel_post_order_edit_saves_and_uses_server_prices(): void
    {
        [$b, $u] = $this->shop('Call Edit Shop');
        $prod = Product::create(['business_id' => $b->id, 'name' => 'Shirt', 'sku' => 'SH1', 'price' => 1250, 'cost' => 700, 'stock_qty' => 20, 'is_active' => true]);
        $ord = app(OrderService::class)->create($b->id, [
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678', 'customer_address' => 'Old Addr',
            'delivery_charge' => 60, 'items' => [['product_id' => $prod->id, 'name' => 'Shirt', 'qty' => 1, 'price' => 1250]],
        ], $u);
        $line = $ord->items()->firstOrFail();

        $this->actingAs($u)->post("/orders/{$ord->id}", [
            'address' => 'New House 99, Mirpur',
            'delivery_area' => 'Mirpur',
            'delivery_charge' => 120,
            'items' => [['id' => $line->id, 'qty' => 3, 'price' => 1]], // tampered price!
        ])->assertSessionHas('success');

        $ord->refresh();
        $this->assertSame('New House 99, Mirpur', $ord->customer_address);
        $this->assertSame('Mirpur', $ord->area);
        $this->assertEquals(1250.0, (float) $line->fresh()->price);
        $this->assertEquals(3750.0, (float) $ord->subtotal);
        $this->assertEquals(3870.0, (float) $ord->grand_total);
    }

    public function test_pos_due_in_finance_dues_and_no_courier_return_double_count_and_zero_cost_consistency(): void
    {
        [$b, $u, $cash] = $this->shop('Money Shop');
        $prod = Product::create(['business_id' => $b->id, 'name' => 'Panjabi', 'sku' => 'PN1', 'price' => 1000, 'cost' => 600, 'stock_qty' => 20, 'is_active' => true]);

        // POS partial due sale
        $pos = app(PosService::class)->createSale($b->id, [['product_id' => $prod->id, 'qty' => 1]], 0, [['method' => 'Cash', 'amount' => 400]], 0, 'Due Customer', '01712345678', $u);
        $this->assertNotNull($pos->delivered_at);
        $dues = app(FinanceService::class)->dues($b->id);
        $this->assertEquals(600.0, $dues['total']);
        $this->assertSame(1, $dues['count']);

        // Courier & Return ক্ষতি no double count in P&L
        $m = CourierMethod::create(['business_id' => $b->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST', 'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'credentials' => []]);
        $deliv = Order::create(['business_id' => $b->id, 'invoice_no' => 'DL1', 'customer_name' => 'A', 'customer_phone' => '01711111112', 'district' => 'Dhaka', 'status' => 'Delivered', 'delivered_at' => now(), 'courier_method_id' => $m->id, 'subtotal' => 1000, 'grand_total' => 1000, 'delivery_charge' => 60, 'source' => 'FB']);
        OrderItem::create(['order_id' => $deliv->id, 'product_id' => $prod->id, 'name' => 'Panjabi', 'qty' => 1, 'price' => 1000, 'cost' => 0]); // cost=0 snapshot!
        Order::create(['business_id' => $b->id, 'invoice_no' => 'RT1', 'customer_name' => 'B', 'customer_phone' => '01711111113', 'district' => 'Dhaka', 'status' => 'Returned', 'returned_at' => now(), 'courier_method_id' => $m->id, 'subtotal' => 1000, 'grand_total' => 1000, 'delivery_charge' => 60, 'source' => 'FB']);

        $courierCat = FinanceCategory::where('business_id', $b->id)->where('name', 'Courier')->firstOrFail();
        $returnCat = FinanceCategory::where('business_id', $b->id)->where('name', 'Return ক্ষতি')->firstOrFail();
        $fin = app(FinanceService::class);
        $fin->post($b->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 60, 'category_id' => $courierCat->id], $u);
        $fin->post($b->id, ['account_id' => $cash->id, 'direction' => 'out', 'type' => 'expense', 'amount' => 60, 'category_id' => $returnCat->id], $u);

        $figs = $fin->figures($b->id, now('Asia/Dhaka')->startOfDay(), now('Asia/Dhaka')->endOfDay());
        $this->assertEquals(60.0, $figs['courierCharges']);
        $this->assertEquals(60.0, $figs['returnLoss']);
        $this->assertEquals(0.0, $figs['expenses']); // Courier & Return ক্ষতি NOT stacked into expenses!
        // Product cost fallback when order_items.cost = 0: POS (600) + deliv (fallback 600) = 1200!
        $this->assertEquals(1200.0, $figs['productCost']);

        // DashboardStatsService & MetaAdsService also fall back to product.cost (600) on 0-cost order item!
        $adsSummary = app(MetaAdsService::class)->summary($b->id, 30);
        $this->assertEquals(600.0, $adsSummary['cogs']);
        $myDash = app(DashboardStatsService::class)->myDashboard($b->id, now('Asia/Dhaka')->toDateString(), 'created');
        $this->assertEquals(740.0, $myDash['kpis']['profit']['value']); // rev 2000 - cost 1200 - delivery 60 = 740
    }

    public function test_ads_profit_daily_rows_include_synced_meta_spend_and_parcels_filter_and_settings_courier_alias(): void
    {
        Http::fake([
            'https://graph.facebook.com/*/campaigns*' => Http::response(['data' => []], 200),
            'https://graph.facebook.com/*/insights*' => Http::response(['data' => [
                ['spend' => '10', 'impressions' => '500', 'clicks' => '25', 'date_start' => now('Asia/Dhaka')->toDateString()],
            ]], 200),
            'https://graph.facebook.com/*/act_*' => Http::response(['name' => 'Biz Ads', 'currency' => 'USD', 'account_status' => 1], 200),
        ]);
        [$b, $u] = $this->shop('Ads & Courier Shop');
        $this->actingAs($u)->post('/ads/connect', ['ad_account_id' => '1234567890', 'token' => 'DUMMY-TOKEN-12345678901234567890'])->assertSessionHas('success');
        $this->actingAs($u)->post('/ads/sync')->assertSessionHas('success');

        $profit = app(MetaAdsService::class)->profitByDay($b->id, 30);
        $rowSpendSum = round(collect($profit['rows'])->sum('spend'), 2);
        $this->assertEquals(1200.0, $profit['summary']['spend']);
        $this->assertEquals(1200.0, $rowSpendSum);

        // Long invalid token gets explicit error toast
        $this->actingAs($u)->post('/ads/connect', ['ad_account_id' => '1234567890', 'token' => str_repeat('A', 4500)])
            ->assertSessionHasErrors('token')->assertSessionHas('error');

        // Parcels courier filter matches label, key, and ID
        $m = CourierMethod::create(['business_id' => $b->id, 'name' => 'Steadfast', 'courier_type' => 'STEADFAST', 'charge_inside_dhaka' => 60, 'charge_outside_dhaka' => 120, 'is_active' => true, 'credentials' => []]);
        Order::create(['business_id' => $b->id, 'invoice_no' => 'PC1', 'customer_name' => 'C', 'customer_phone' => '01711111114', 'status' => 'Shipped', 'shipped_at' => now(), 'courier_method_id' => $m->id, 'tracking_id' => 'T1', 'subtotal' => 500, 'grand_total' => 500, 'source' => 'FB']);
        $p1 = $this->actingAs($u)->get('/delivery/parcels?courier=Steadfast')->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $p1['parcels']);
        $this->assertSame('Steadfast', $p1['couriers'][0]['value']);
        $p2 = $this->actingAs($u)->get('/delivery/parcels?courier=steadfast')->assertOk()->viewData('page')['props'];
        $this->assertCount(1, $p2['parcels']);

        // /settings?group=courier maps to 'api'
        $sProps = $this->actingAs($u)->get('/settings?group=courier')->assertOk()->viewData('page')['props'];
        $this->assertSame('api', $sProps['group']);
    }
}
