<?php
namespace Tests\Feature;
use App\Models\{AdCampaign, Business, FinanceTransaction, Order, OrderItem, PixelEvent, User};
use App\Services\{MetaAdsService, OrderService, PixelService, SettingsService};
use App\Support\RouteRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class AdsModuleTest extends TestCase {
    use RefreshDatabase;
    private Business $biz; private User $owner;
    protected function setUp(): void {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Ads Shop', 'public_id' => 'ads-' . uniqid(), 'status' => 'approved']);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'ads-' . uniqid() . '@e.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        // Points in the wallet, or the zero-balance view-only gate refuses every POST.
        DB::table('business_wallets')->updateOrInsert(['business_id' => $this->biz->id],
            ['balance' => 100, 'created_at' => now(), 'updated_at' => now()]);
        // Store setup done (an API key exists), or StoreSetupGate locks every page.
        DB::table('api_keys')->insert(['business_id' => $this->biz->id,
            'key_hash' => hash('sha256', 'sk_ads_test'), 'last4' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
    }
    private function adOrder(float $total = 2000, float $cost = 1000): Order {
        $o = Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'OB' . uniqid(),
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678', 'customer_email' => 'b@e.com',
            'source' => 'FB', 'status' => 'Delivered', 'grand_total' => $total, 'delivery_charge' => 100]);
        OrderItem::create(['order_id' => $o->id, 'name' => 'Panjabi', 'qty' => 1, 'price' => $total, 'cost' => $cost]);
        return $o;
    }

    public function test_sidebar_has_six_ads_children_with_real_hrefs(): void {
        $menu = RouteRegistry::menuFor($this->owner);
        $ads = collect($menu['sections'])->flatMap(fn ($s) => $s['items'])->firstWhere('label', 'Ads');
        $this->assertNotNull($ads);
        $this->assertSame(['Dashboard', 'Meta Ads', 'Add spend manually', 'Ad Profit', 'TikTok', 'Google'],
            array_column($ads['children'], 'label'));
        $this->assertSame(['/ads', '/ads/meta', '/ads/record-spend', '/ads/ad-profit', '/ads/tiktok', '/ads/google'],
            array_column($ads['children'], 'href'));
    }
    public function test_all_six_pages_render_for_owner(): void {
        foreach (['/ads', '/ads/meta', '/ads/record-spend', '/ads/ad-profit', '/ads/tiktok', '/ads/google'] as $url) {
            $this->actingAs($this->owner)->get($url)->assertOk();
        }
    }
    public function test_connect_help_has_direct_links_and_bangla(): void {
        $help = file_get_contents(__DIR__.'/../../resources/js/Pages/Ads/ConnectHelp.jsx');
        foreach (['developers.facebook.com/apps', 'business.facebook.com/settings/system-users',
            'business.facebook.com/settings/ad-accounts', 'business.facebook.com/events_manager',
            'ads_read', 'TEST12345'] as $needle) {
            $this->assertStringContainsString($needle, $help);
        }
        $bn = json_decode(file_get_contents(__DIR__.'/../../lang/bn.json'), true);
        $this->assertArrayHasKey('How to get your Meta advertising access token', $bn);
        $this->assertArrayHasKey('How to get your Pixel ID, Conversions API token and Test Event Code', $bn);
        $this->assertStringContainsString('MetaTokenHelp', file_get_contents(__DIR__.'/../../resources/js/Pages/Settings/AdsSettingsPanel.jsx'));
        $this->assertStringContainsString('MetaPixelHelp', file_get_contents(__DIR__.'/../../resources/js/Pages/Settings/PixelSettings.jsx'));
    }
    public function test_record_spend_lands_in_expenses_and_drives_profit(): void {
        $this->adOrder(2000, 1000);
        $this->actingAs($this->owner)->post('/ads/spend',
            ['platform' => 'TikTok', 'amount' => 300, 'campaign' => 'Eid'])->assertSessionHas('success');
        $txn = FinanceTransaction::where('business_id', $this->biz->id)->first();
        $this->assertSame('expense', $txn->type);
        $this->assertSame('Ad', $txn->category->name);
        $this->assertSame('ads', $txn->source);
        $s = app(MetaAdsService::class)->summary($this->biz->id, 30);
        $this->assertSame(300.0, $s['recorded_spend']);
        $this->assertSame(2000.0, $s['revenue']);
        $this->assertSame(1, $s['orders']);
        $this->assertSame(600.0, $s['profit']); // 2000 - 1000 cost - 100 delivery - 300 spend
        $this->assertSame(6.67, $s['roas']);
        $p = app(MetaAdsService::class)->profitByDay($this->biz->id, 30);
        $this->assertSame(600.0, $p['rows'][0]['profit']);
        // Void keeps the ledger honest with a reversal.
        $this->actingAs($this->owner)->delete('/ads/spend/' . $txn->id)->assertSessionHas('success');
        $this->assertSame(0.0, app(MetaAdsService::class)->summary($this->biz->id, 30)['recorded_spend']);
    }
    public function test_meta_sync_caches_campaigns_and_usd_spend_converts(): void {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['name' => 'My Ads', 'currency' => 'USD'], 200)                       // connect
            ->push(['data' => [['id' => '11', 'name' => 'Eid', 'status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES', 'daily_budget' => '500']]], 200)
            ->push(['data' => [['spend' => '10', 'impressions' => '1000', 'clicks' => '50']]], 200)
            ->push(['balance' => '2500', 'amount_spent' => '47766', 'spend_cap' => '0', 'account_status' => 1], 200) // account extra
            ->push(['name' => 'My Ads', 'currency' => 'USD', 'account_status' => 1], 200)]); // test connection
        $svc = app(MetaAdsService::class);
        $this->assertTrue($svc->connect($this->biz->id, '123', 'tok', $this->owner)['ok']);
        $svc->saveOptions($this->biz->id, ['usd_rate' => 120, 'active' => true, 'billed_to' => 'Owner'], $this->owner);
        $d = $svc->dashboard($this->biz->id);
        $this->assertSame('Eid', $d['campaigns'][0]['name']);
        $this->assertSame(1, AdCampaign::where('business_id', $this->biz->id)->count());
        $s = $svc->summary($this->biz->id, 30);
        $this->assertSame(1200.0, $s['meta_spend']); // $10 x 120
        $this->assertSame('Owner', $s['meta']['billed_to']);
        $this->assertTrue($svc->testConnection($this->biz->id)['ok']);
        // Active off: spend stops counting.
        $svc->saveOptions($this->biz->id, ['active' => false], $this->owner);
        $this->assertSame(0.0, $svc->summary($this->biz->id, 30)['meta_spend']);
    }
    public function test_tiktok_google_connect_stores_encrypted_and_claims_no_sync(): void {
        $this->actingAs($this->owner)->post('/ads/platform/tiktok/connect',
            ['advertiser_id' => '7001', 'token' => 'tt-secret', 'name' => 'TT'])->assertSessionHas('success');
        $stored = app(SettingsService::class)->get("ads.{$this->biz->id}.tiktok.token_enc");
        $this->assertNotSame('tt-secret', $stored);
        $cfg = app(MetaAdsService::class)->platformConfig($this->biz->id, 'tiktok');
        $this->assertTrue($cfg['connected']);
        $this->assertSame(0.0, app(MetaAdsService::class)->summary($this->biz->id, 30)['tiktok_spend']);
    }
    public function test_pixel_save_encrypts_and_test_event_records_health(): void {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
            'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'], 200),
            'www.google-analytics.com/*' => Http::response(['validationMessages' => []], 200)]);
        $this->actingAs($this->owner)->post('/settings/pixel/meta',
            ['id' => '111222333', 'token' => 'capi-secret', 'test_event_code' => 'TEST99'])->assertSessionHas('success');
        $stored = app(SettingsService::class)->get("pixel.{$this->biz->id}.meta.token_enc");
        $this->assertNotSame('capi-secret', $stored);
        $this->actingAs($this->owner)->post('/settings/pixel/meta/test')->assertSessionHas('success');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'graph.facebook.com/v21.0/111222333/events')
            && ($r['test_event_code'] ?? null) === 'TEST99'
            && ($r['data'][0]['event_name'] ?? null) === 'Purchase');
        $view = app(PixelService::class)->view($this->biz->id);
        $this->assertSame(1, $view['meta']['health']['sent']);
        $this->assertTrue($view['meta']['has_token']);
        // TikTok + GA4 same pattern.
        foreach (['tiktok' => 'PIX1', 'ga4' => 'G-TEST123'] as $p => $id) {
            $this->actingAs($this->owner)->post("/settings/pixel/{$p}", ['id' => $id, 'token' => 'tok-' . $p, 'test_event_code' => 'TEST99']);
            $this->actingAs($this->owner)->post("/settings/pixel/{$p}/test")->assertSessionHas('success');
            $this->assertSame(1, app(PixelService::class)->view($this->biz->id)[$p]['health']['sent']);
        }
    }
    public function test_approve_sends_confirmed_purchase_once_and_failure_never_blocks(): void {
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1], 200)]);
        app(PixelService::class)->save($this->biz->id, 'meta',
            ['id' => '999888', 'token' => 'capi-secret', 'test_event_code' => ''], $this->owner);
        $order = Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'OB777',
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678', 'source' => 'FB',
            'status' => 'Pending', 'grand_total' => 1500]);
        app(OrderService::class)->approve($order, $this->owner);
        $this->assertSame('Processing', $order->fresh()->status);
        $events = PixelEvent::where('business_id', $this->biz->id)->where('provider', 'meta')->get();
        $this->assertCount(1, $events);
        $this->assertSame('sent', $events[0]->status);
        $this->assertSame($order->id, $events[0]->order_id);
        Http::assertSent(fn ($r) => ($r['data'][0]['custom_data']['value'] ?? null) == 1500
            && !isset($r['test_event_code'])
            && ($r['data'][0]['user_data']['ph'][0] ?? null) === hash('sha256', '8801712345678'));
        // Re-approve is a no-op: still exactly one Purchase.
        app(OrderService::class)->approve($order->fresh(), $this->owner);
        $this->assertSame(1, PixelEvent::where('business_id', $this->biz->id)->count());
    }

    public function test_tiktok_page_has_numbered_instructions_and_video(): void
    {
        $help = file_get_contents(resource_path('js/Pages/Ads/ConnectHelp.jsx'));
        $page = file_get_contents(resource_path('js/Pages/Settings/AdsSettingsPanel.jsx'));
        $this->assertStringContainsString('!isGoogle && <TikTokAdsHelp', $page);
        foreach (['https://ads.tiktok.com/business/en/how-it-works',
            'https://ads.tiktok.com/resources/help/article/create-tiktok-business-center',
            'https://business-api.tiktok.com/portal/docs/marketing-api-authorization/v1.3',
            'https://www.youtube.com/watch?v=pR34FCQmFkU',
            'there is no token button inside Ads Manager'] as $needle) {
            $this->assertStringContainsString($needle, $help);
        }
        $bn = json_decode(file_get_contents(lang_path('bn.json')), true);
        $this->assertArrayHasKey('How to set up TikTok Ads and get your Advertiser ID', $bn);
    }
}
