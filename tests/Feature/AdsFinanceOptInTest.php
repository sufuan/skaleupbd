<?php
namespace Tests\Feature;
use App\Models\{Business, Order, OrderItem, User};
use App\Services\{FinanceService, MetaAdsService, SettingsService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner 2026-12-21: synced Meta spend enters Finance only if the
 *  seller turns it on, at the seller's own USD rate. */
class AdsFinanceOptInTest extends TestCase {
    use RefreshDatabase;
    private Business $biz; private User $owner; private string $today;
    protected function setUp(): void {
        parent::setUp();
        $this->today = now('Asia/Dhaka')->toDateString();
        $this->biz = Business::create(['name' => 'Opt Shop', 'public_id' => 'opt-' . uniqid(), 'status' => 'approved']);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'opt-' . uniqid() . '@e.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        DB::table('business_wallets')->updateOrInsert(['business_id' => $this->biz->id],
            ['balance' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('api_keys')->insert(['business_id' => $this->biz->id,
            'key_hash' => hash('sha256', 'sk_opt_test'), 'last4' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
        $o = Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'OB' . uniqid(),
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678',
            'source' => 'FB', 'status' => 'Delivered', 'grand_total' => 10000, 'delivery_charge' => 0]);
        OrderItem::create(['order_id' => $o->id, 'name' => 'Panjabi', 'qty' => 1, 'price' => 10000, 'cost' => 4000]);
        // Connected USD Meta account, $10 synced today, $5 outside window.
        $s = app(SettingsService::class);
        $s->set("meta_ads.{$this->biz->id}.token_enc", 'x');
        $s->set("meta_ads.{$this->biz->id}.currency", 'USD');
        $s->set("meta_ads.{$this->biz->id}.active", true);
        $s->set("meta_ads.{$this->biz->id}.insights_daily",
            [$this->today => 10.0, now('Asia/Dhaka')->subDays(60)->toDateString() => 5.0]);
    }
    private function figures(?int $biz = null): array {
        return app(FinanceService::class)->figures($biz ?? $this->biz->id,
            now('Asia/Dhaka')->startOfDay(), now('Asia/Dhaka')->endOfDay());
    }
    public function test_off_by_default_then_on_at_seller_rate_and_off_again(): void {
        $base = $this->figures();
        $this->assertSame(0.0, $base['metaAdSpend']);
        // Seller turns it on at their own rate 125 (not the 120 default).
        $this->actingAs($this->owner)->post('/ads/options',
            ['usd_rate' => 125, 'active' => true, 'finance_sync' => true])->assertSessionHas('success');
        $on = $this->figures();
        $this->assertSame(1250.0, $on['metaAdSpend']); // $10 x 125, outside-window $5 excluded
        $this->assertSame(round($base['profit'] - 1250, 2), $on['profit']);
        $this->assertSame(round($base['expense'] + 1250, 2), $on['expense']);
        // Re-sync writes the same daily cache again: never double.
        app(SettingsService::class)->set("meta_ads.{$this->biz->id}.insights_daily", [$this->today => 10.0]);
        $this->assertSame($on['profit'], $this->figures()['profit']);
        // Rate change recalculates from the same raw dollars.
        app(MetaAdsService::class)->saveOptions($this->biz->id, ['usd_rate' => 130], $this->owner);
        $this->assertSame(1300.0, $this->figures()['metaAdSpend']);
        // Off removes the effect cleanly.
        app(MetaAdsService::class)->saveOptions($this->biz->id, ['finance_sync' => false], $this->owner);
        $this->assertSame($base['profit'], $this->figures()['profit']);
    }
    public function test_manual_meta_spend_is_never_counted_twice(): void {
        $svc = app(MetaAdsService::class);
        $svc->saveOptions($this->biz->id, ['usd_rate' => 120, 'finance_sync' => true], $this->owner);
        $svc->recordSpend($this->biz->id, ['platform' => 'Meta', 'amount' => 500, 'txn_date' => $this->today], $this->owner);
        $f = $this->figures();
        // Synced 1200, hand-recorded 500 already in expense: add 700 only.
        $this->assertSame(700.0, $f['metaAdSpend']);
        $this->assertSame(1200.0, $f['expense']);
        // Hand figure higher than synced stands as-is, nothing added.
        $svc->recordSpend($this->biz->id, ['platform' => 'Meta', 'amount' => 1000, 'txn_date' => $this->today], $this->owner);
        $f = $this->figures();
        $this->assertSame(0.0, $f['metaAdSpend']);
        $this->assertSame(1500.0, $f['expense']);
    }
    public function test_other_shop_unaffected_and_rate_is_per_shop(): void {
        $other = Business::create(['name' => 'Other', 'public_id' => 'oth-' . uniqid(), 'status' => 'approved']);
        app(MetaAdsService::class)->saveOptions($this->biz->id, ['usd_rate' => 140, 'finance_sync' => true], $this->owner);
        $this->assertSame(0.0, $this->figures($other->id)['metaAdSpend']);
        $this->assertSame(120.0, app(MetaAdsService::class)->config($other->id)['usd_rate']);
        $this->assertFalse(app(MetaAdsService::class)->config($other->id)['finance_sync']);
    }
}
