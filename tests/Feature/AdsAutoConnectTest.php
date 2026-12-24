<?php
namespace Tests\Feature;
use App\Models\{ApiKey, Business, Order, OrderItem, User};
use App\Services\{MetaAdsService, SettingsService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Queue};
use Tests\TestCase;

/** Owner round 2026-12-20, late: token-only connect (Meta lists the
 *  accounts, the seller picks), connect syncs at once, data refreshes
 *  itself when stale, campaign -> orders with honest attribution, the
 *  Pixel settings deep link, and UTM capture on the custom-website API.
 *  Every Graph call is Http::fake - no real token exists in this file. */
class AdsAutoConnectTest extends TestCase {
    use RefreshDatabase;
    private Business $biz; private User $owner;
    private const TOK = 'EAAB-fake-test-token-0123456789-0123456789';
    protected function setUp(): void {
        parent::setUp();
        Queue::fake();
        $this->biz = Business::create(['name' => 'Auto Ads Shop', 'public_id' => 'auto-ads-' . uniqid(), 'status' => 'approved']);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'auto' . uniqid() . '@e.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        DB::table('business_wallets')->updateOrInsert(['business_id' => $this->biz->id],
            ['balance' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('api_keys')->insert(['business_id' => $this->biz->id,
            'key_hash' => hash('sha256', 'sk_auto_ads'), 'last4' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
    }
    private function props(string $url): array {
        return $this->actingAs($this->owner)->get($url)->assertOk()->viewData('page')['props'];
    }
    /** Faked Graph. Modes: ok | invalid | noperm | noaccounts | insights-fail. */
    private function fakeGraph(string &$mode): void {
        Http::fake(function ($req) use (&$mode) {
            $url = $req->url();
            if (str_contains($url, '/me/adaccounts')) {
                return match ($mode) {
                    'invalid' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token.']], 400),
                    'noperm' => Http::response(['error' => ['code' => 200, 'message' => 'Permissions error']], 403),
                    'noaccounts' => Http::response(['data' => []], 200),
                    default => Http::response(['data' => [
                        ['id' => 'act_1234567890', 'name' => 'My Ad Account', 'account_status' => 1, 'currency' => 'USD'],
                        ['id' => 'act_9876543210', 'name' => 'Second Account', 'account_status' => 1, 'currency' => 'BDT'],
                    ]], 200),
                };
            }
            if (str_contains($url, '/campaigns')) return Http::response(['data' => [
                ['id' => '111', 'name' => 'Eid Sale', 'status' => 'ACTIVE', 'objective' => 'OUTCOME_SALES', 'daily_budget' => '500',
                 'insights' => ['data' => [['spend' => '12.5', 'impressions' => '2000', 'clicks' => '80']]]],
                ['id' => '222', 'name' => 'Old Promo', 'status' => 'PAUSED', 'objective' => 'OUTCOME_TRAFFIC']]], 200);
            if (str_contains($url, '/insights')) {
                if ($mode === 'insights-fail') return Http::response(['error' => ['message' => 'Insights permission missing.']], 403);
                return Http::response(['data' => [[
                    'spend' => '10', 'impressions' => '1000', 'clicks' => '50',
                    'date_start' => now('Asia/Dhaka')->subDay()->toDateString(),
                    'actions' => [
                        ['action_type' => 'purchase', 'value' => '7'],
                        ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '7'],
                        ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '33'],
                    ]]]], 200);
            }
            if (str_contains(urldecode($url), 'balance,amount_spent')) {
                return Http::response(['balance' => '2500', 'amount_spent' => '47766', 'spend_cap' => '0', 'account_status' => 1], 200);
            }
            return Http::response(['name' => 'My Ad Account', 'currency' => 'USD', 'account_status' => 1], 200);
        });
    }
    private function order(array $over = [], float $cost = 1000): Order {
        $o = Order::create(array_merge(['business_id' => $this->biz->id, 'invoice_no' => 'OB' . uniqid(),
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678', 'source' => 'WEB',
            'status' => 'Delivered', 'grand_total' => 2000, 'delivery_charge' => 100], $over));
        OrderItem::create(['order_id' => $o->id, 'name' => 'Panjabi', 'qty' => 1, 'price' => 2000, 'cost' => $cost]);
        return $o;
    }

    public function test_token_only_lists_accounts_and_saves_nothing(): void {
        $mode = 'ok'; $this->fakeGraph($mode);
        $res = $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => self::TOK])->assertOk();
        $res->assertJsonPath('accounts.0.id', 'act_1234567890')
            ->assertJsonPath('accounts.0.name', 'My Ad Account')
            ->assertJsonPath('accounts.1.currency', 'BDT');
        $this->assertStringNotContainsString(self::TOK, $res->getContent(), 'token never comes back');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/me/adaccounts')
            && str_contains(urldecode($r->url()), 'id,name,account_status,currency'));
        $this->assertFalse(app(MetaAdsService::class)->config($this->biz->id)['connected'], 'listing saves nothing');
        // Short paste refused by name before any Graph call is spent.
        $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => 'short'])->assertStatus(422);
    }
    public function test_invalid_no_permission_and_no_accounts_say_which(): void {
        $mode = 'invalid'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => self::TOK])
            ->assertStatus(422)->assertJsonPath('ok', false)
            ->assertSee('not valid, or it has expired', false);
        $mode = 'noperm';
        $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => self::TOK])
            ->assertStatus(422)->assertSee('does not have permission to read ads', false);
        $mode = 'noaccounts';
        $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => self::TOK])
            ->assertStatus(422)->assertSee('no ad account is attached', false);
        $this->assertFalse(app(MetaAdsService::class)->config($this->biz->id)['connected']);
    }
    public function test_pick_connects_and_everything_shows_immediately(): void {
        $mode = 'ok'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->postJson('/ads/accounts', ['token' => self::TOK])->assertOk();
        // Exactly what the pick button posts - no Sync press anywhere.
        $this->actingAs($this->owner)->from('/ads/meta')
            ->post('/ads/connect', ['ad_account_id' => 'act_1234567890', 'token' => self::TOK])
            ->assertSessionHas('success')->assertSessionHasNoErrors();
        $p = $this->props('/ads/meta'); $a = $p['ads'];
        $this->assertTrue($a['meta']['connected']);
        $this->assertCount(2, $a['campaigns'], 'campaigns already there');
        $this->assertSame(1000, $a['impressions']);
        $this->assertEquals(1200, $a['meta_spend'], '$10 x 120, already synced');
        $this->assertNotEmpty($a['meta']['last_sync']);
        $this->assertFalse($a['sync_stale'], 'fresh data is not re-polled');
        // The useful extra data, reconciling with the printed sums.
        $this->assertEquals(5.0, $a['ctr']);            // 50 / 1000
        $this->assertEquals(24.0, $a['cpc']);           // 1200 taka / 50
        $this->assertEquals(1200.0, $a['cpm']);
        $this->assertSame(7, $a['meta_purchases'], 'aggregated purchase only, never pixel double-count');
        $this->assertSame(33, $a['meta_messages']);
        $this->assertEquals(25.0, $a['meta']['account_extra']['balance'], 'cents read as dollars');
        $this->assertEquals(477.66, $a['meta']['account_extra']['amount_spent']);
        $this->assertStringNotContainsString(self::TOK, json_encode($p), 'token never in props');
    }
    public function test_first_sync_failure_keeps_the_connection_and_says_so(): void {
        $mode = 'insights-fail'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->from('/ads/meta')
            ->post('/ads/connect', ['ad_account_id' => '1234567890', 'token' => self::TOK])
            ->assertSessionHas('success');
        $p = $this->props('/ads/meta');
        $this->assertTrue($p['ads']['meta']['connected'], 'a failed first sync never undoes the connect');
        $this->assertStringContainsString('retry by itself', (string) ($p['flash']['success'] ?? ''));
    }
    public function test_manual_id_fallback_still_connects(): void {
        $mode = 'ok'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->post('/ads/connect',
            ['ad_account_id' => '1234567890', 'token' => self::TOK])->assertSessionHas('success');
        $this->assertTrue($this->props('/ads/meta')['ads']['meta']['connected']);
    }
    public function test_auto_sync_only_when_stale_and_scheduler_sweep(): void {
        $mode = 'ok'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->post('/ads/connect',
            ['ad_account_id' => '1234567890', 'token' => self::TOK])->assertSessionHas('success');
        // Fresh: the background call is a no-op, Meta is not polled again.
        $this->actingAs($this->owner)->postJson('/ads/auto-sync')->assertOk()->assertJsonPath('synced', false);
        // Older than 15 minutes: it refreshes itself.
        $s = app(SettingsService::class);
        $s->set("meta_ads.{$this->biz->id}.last_sync_at", time() - 1000);
        $s->set("meta_ads.{$this->biz->id}.last_sync_attempt_at", time() - 1000);
        $this->assertTrue($this->props('/ads')['ads']['sync_stale'], 'page knows, renders cache anyway');
        $this->actingAs($this->owner)->postJson('/ads/auto-sync')->assertOk()->assertJsonPath('synced', true);
        $this->assertFalse(app(MetaAdsService::class)->syncStale($this->biz->id));
        // A just-failed attempt is not hammered again for 5 minutes.
        $s->set("meta_ads.{$this->biz->id}.last_sync_at", time() - 1000);
        $s->set("meta_ads.{$this->biz->id}.last_sync_attempt_at", time());
        $this->assertFalse(app(MetaAdsService::class)->syncStale($this->biz->id));
        // The scheduler sweep finds the connected shop and refreshes it.
        $s->set("meta_ads.{$this->biz->id}.last_sync_attempt_at", time() - 1000);
        $this->assertContains($this->biz->id, app(MetaAdsService::class)->connectedBusinessIds());
        $this->artisan('ads:sync-meta')->assertSuccessful();
        $this->assertFalse(app(MetaAdsService::class)->syncStale($this->biz->id));
    }
    public function test_campaign_orders_honest_attribution(): void {
        $mode = 'ok'; $this->fakeGraph($mode);
        $this->actingAs($this->owner)->post('/ads/connect',
            ['ad_account_id' => '1234567890', 'token' => self::TOK])->assertSessionHas('success');
        $this->order(['utm_source' => 'facebook', 'utm_campaign' => 'Eid Sale']);            // delivered, by name
        $this->order(['utm_campaign' => '111', 'status' => 'Pending']);                      // same campaign, by Meta id
        $this->order(['utm_campaign' => 'Some Old Tag']);                                     // tag, no synced campaign
        $this->order(['source' => 'FB']);                                                     // chat order, no tag
        $d = $this->props('/ads')['ads']['campaign_orders'];
        $eid = collect($d['rows'])->firstWhere('id', '111');
        $this->assertSame(2, $eid['orders']);
        $this->assertSame(1, $eid['delivered']);
        $this->assertEquals(2000, $eid['revenue'], 'delivered revenue only');
        $this->assertEquals(1500, $eid['spend'], '$12.5 x 120');
        $this->assertEquals(-600, $eid['profit']); // 2000 - 1000 cost - 100 delivery - 1500 spend
        $this->assertEquals(750, $eid['cost_per_order']);
        $old = collect($d['rows'])->firstWhere('id', '222');
        $this->assertSame(0, $old['orders'], 'nothing spread onto a campaign that brought none');
        $this->assertNull($old['cost_per_order']);
        $this->assertSame(1, $d['unmatched'][0]['orders']);
        $this->assertSame('Some Old Tag', $d['unmatched'][0]['tag']);
        $this->assertNull($d['unmatched'][0]['spend'], 'unknown spend stays unknown');
        $this->assertSame(1, $d['untagged']['orders']);
        $this->assertSame(2, $d['attributed_orders']);
    }
    public function test_pixel_deep_link_opens_the_ads_tab(): void {
        // Note 44 (Settings Refactor Step 2): Meta Pixel & all Ad connections
        // live under Connect Accounts -> Ads (?group=api&tab=ads).
        $p = $this->props('/settings?group=api&tab=ads');
        $this->assertSame('api', $p['group']);
        $this->assertSame('ads', $p['initialTab']);
        foreach (['Meta.jsx', 'Platform.jsx'] as $f) {
            $src = file_get_contents(__DIR__ . '/../../resources/js/Pages/Ads/' . $f);
            $this->assertStringContainsString('/settings?group=api&tab=ads', $src);
            $this->assertStringNotContainsString('href="/settings?group=api"', $src);
        }
    }
    public function test_custom_website_api_captures_campaign_tag(): void {
        $raw = 'sk_auto_ads_api_key_0123456789';
        ApiKey::create(['business_id' => $this->biz->id, 'key_hash' => hash('sha256', $raw),
            'last4' => substr($raw, -4), 'label' => 'Custom site',
            'scopes' => ['orders.read', 'orders.write', 'products.read', 'products.write', 'stock.read']]);
        $this->withHeaders(['x-api-key' => $raw, 'businessId' => $this->biz->public_id])
            ->postJson('/api/external/v1/orders', [
                'customerName' => 'Rahim Uddin', 'customerNumber' => '01712345678',
                'customerAddress' => 'House 1, Mirpur, Dhaka', 'district' => 'Dhaka',
                'externalRef' => 'SHOP-UTM-1', 'deliveryCharge' => 60,
                'utmSource' => 'facebook', 'utmMedium' => 'paid', 'utmCampaign' => 'Eid Sale',
                'fbclid' => 'IwAR-fake-click-id',
                'products' => [['name' => 'Website item', 'quantity' => 1, 'price' => 500]],
            ])->assertSuccessful();
        $o = Order::where('business_id', $this->biz->id)->first();
        $this->assertSame('Eid Sale', $o->utm_campaign);
        $this->assertSame('facebook', $o->utm_source);
        $this->assertSame('IwAR-fake-click-id', $o->fbclid);
    }
}
