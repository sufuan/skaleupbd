<?php
namespace Tests\Feature;
use App\Models\{Business, Order, OrderItem, User};
use App\Services\MetaAdsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Owner 2026-12-20: "Orders from Ads 4" printed identically on the
 *  Meta, TikTok and Google pages. A platform page shows only its own
 *  orders / revenue / hand-recorded spend; the Ads dashboard shows
 *  everything, unattributed included. */
class AdsPlatformOrdersTest extends TestCase {
    use RefreshDatabase;
    private Business $biz; private User $owner;
    protected function setUp(): void {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Platform Shop', 'public_id' => 'plat-' . uniqid(), 'status' => 'approved']);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'plat-' . uniqid() . '@e.com',
            'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        DB::table('business_wallets')->updateOrInsert(['business_id' => $this->biz->id],
            ['balance' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('api_keys')->insert(['business_id' => $this->biz->id,
            'key_hash' => hash('sha256', 'sk_plat_test'), 'last4' => 'test',
            'created_at' => now(), 'updated_at' => now()]);
    }
    private function order(array $attrs, float $total): Order {
        $o = Order::create($attrs + ['business_id' => $this->biz->id, 'invoice_no' => 'OB' . uniqid(),
            'customer_name' => 'Buyer', 'customer_phone' => '01712345678',
            'status' => 'Delivered', 'grand_total' => $total, 'delivery_charge' => 100]);
        OrderItem::create(['order_id' => $o->id, 'name' => 'Panjabi', 'qty' => 1, 'price' => $total, 'cost' => $total / 2]);
        return $o;
    }
    /** The simulation shape the owner caught: Meta orders only, TikTok and
     *  Google connected to nothing - their pages must read zero, not Meta's. */
    public function test_meta_orders_never_print_on_tiktok_or_google(): void {
        for ($i = 0; $i < 4; $i++) $this->order(['source' => 'FB'], 1000);
        $svc = app(MetaAdsService::class);
        $this->assertSame(4, $svc->summary($this->biz->id, 30)['orders']);
        $this->assertSame(4, $svc->summary($this->biz->id, 30, 'meta')['orders']);
        foreach (['tiktok', 'google'] as $p) {
            $s = $svc->summary($this->biz->id, 30, $p);
            $this->assertSame(0, $s['orders'], $p);
            $this->assertSame(0.0, $s['revenue'], $p);
        }
        // Through the real pages, props and all.
        $this->actingAs($this->owner)->get('/ads/tiktok')->assertOk()
            ->assertInertia(fn (Assert $a) => $a->where('ads.orders', 0)->where('ads.revenue', 0));
        $this->actingAs($this->owner)->get('/ads/google')->assertOk()
            ->assertInertia(fn (Assert $a) => $a->where('ads.orders', 0));
        $this->actingAs($this->owner)->get('/ads/meta')->assertOk()
            ->assertInertia(fn (Assert $a) => $a->where('ads.orders', 4));
        $this->actingAs($this->owner)->get('/ads')->assertOk()
            ->assertInertia(fn (Assert $a) => $a->where('ads.orders', 4));
    }
    public function test_each_platform_keeps_its_own_orders_revenue_and_spend(): void {
        $this->order(['source' => 'FB'], 2000);                                        // meta, chat code
        $this->order(['source' => 'website', 'utm_source' => 'Instagram'], 1000);     // meta, ad link
        $this->order(['source' => 'website', 'fbclid' => 'IwAR123'], 500);            // meta, click id
        $this->order(['source' => 'website', 'utm_source' => 'tiktok'], 800);         // tiktok
        $this->order(['source' => 'TIKTOK'], 200);                                     // tiktok
        $this->order(['source' => 'website', 'utm_source' => 'Google'], 600);         // google
        // The ad link's own tag wins over the order source code, so this
        // order is TikTok's and is never counted on Meta as well.
        $this->order(['source' => 'FB', 'utm_source' => 'tiktok'], 300);
        // Unattributed: an ad-ish order whose link names no known platform.
        $this->order(['source' => 'FB', 'utm_source' => 'youtube'], 400);
        $this->order(['source' => 'phone'], 9999);                                     // not an ad order at all
        $svc = app(MetaAdsService::class);
        foreach ([['Meta', 350], ['TikTok', 150], ['Google', 50], ['Other', 70]] as [$p, $amt]) {
            $svc->recordSpend($this->biz->id, ['platform' => $p, 'amount' => $amt], $this->owner);
        }

        $meta = $svc->summary($this->biz->id, 30, 'meta');
        $this->assertSame(3, $meta['orders']);
        $this->assertSame(3500.0, $meta['revenue']);
        $this->assertSame(350.0, $meta['recorded_spend']);
        $tt = $svc->summary($this->biz->id, 30, 'tiktok');
        $this->assertSame(3, $tt['orders']);
        $this->assertSame(1300.0, $tt['revenue']);
        $this->assertSame(150.0, $tt['recorded_spend']);
        $this->assertSame(150.0, $tt['spend']); // Meta's bill never lands here
        $g = $svc->summary($this->biz->id, 30, 'google');
        $this->assertSame(1, $g['orders']);
        $this->assertSame(600.0, $g['revenue']);
        $this->assertSame(50.0, $g['recorded_spend']);

        // Dashboard overall: every ad order, unattributed and Other spend
        // included, the phone order still out.
        $all = $svc->summary($this->biz->id, 30);
        $this->assertSame(8, $all['orders']);
        $this->assertSame(5800.0, $all['revenue']);
        $this->assertSame(620.0, $all['recorded_spend']);
        // Pages + unattributed reconcile with the dashboard, nothing twice.
        $this->assertSame($all['orders'] - 1, $meta['orders'] + $tt['orders'] + $g['orders']);
        $this->assertSame($all['revenue'] - 400.0, $meta['revenue'] + $tt['revenue'] + $g['revenue']);
    }
}
