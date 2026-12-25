<?php
namespace Tests\Feature;
use App\Models\{BusinessWallet,Order,Product,User};
use App\Services\SettingsService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

/**
 * Browser-QA round 2026-12-20: (1) Ads token connect/save read as a
 * silent no-op, (2) dashboard counts did not reflect orders just
 * created/updated. The Ads design (Meta.jsx / Platform.jsx /
 * PixelSettings.jsx) renders NO form.errors anywhere - the only error
 * surface it has is AppLayout's flash.error toast (and flash.success),
 * so every refusal, validation included, must arrive as a flash or
 * the seller sees literally nothing. Dashboard work goes through the
 * real New Order / approve / bulk-status routes with the design's
 * exact payloads, never seeded stamps. Every Meta call is Http::fake
 * with dummy tokens - this proves our half only, never Meta's.
 */
class QaAdsDashboardStaleTest extends TestCase {
 use RefreshDatabase;
 private User $owner; private User $other; private User $admin; private Product $product;
 private const TOK='EAAB-DUMMY-META-TOKEN-FOR-TESTS-ONLY-0123456789ABCDEF';
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  DB::table('businesses')->insert([
   ['id'=>1,'name'=>'QA Shop','public_id'=>'qa-shop','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>2,'name'=>'Other Shop','public_id'=>'other','status'=>'approved','created_at'=>now(),'updated_at'=>now()]]);
  foreach([1,2] as $biz){
   DB::table('storefronts')->insert(['business_id'=>$biz,'subdomain'=>'sf-'.$biz.'-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
   BusinessWallet::create(['business_id'=>$biz,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
  }
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
  $this->product=Product::create(['business_id'=>1,'name'=>'Panjabi','sku'=>'PJ-1','price'=>1000,'cost'=>700,'stock_qty'=>20,'alert_qty'=>2,'is_active'=>true]);
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function setting(string $k) { return app(SettingsService::class)->get($k); }
 private function fakeGraph(string &$mode): void {
  Http::fake(function($req) use (&$mode){
   if($mode==='down') throw new ConnectionException('timed out');
   if($mode==='refuse') return Http::response(['error'=>['message'=>'Invalid OAuth access token - Cannot parse access token']],400);
   return Http::response(['name'=>'My Ad Account','currency'=>'USD','account_status'=>1],200);
  });
 }
 /** Exactly Orders/Create.jsx's 22-field useForm (no mode is ever sent). */
 private function createOrder($u,array $over=[],?Product $p=null) {
  $p??=$this->product;
  return $this->actingAs($u)->post('/orders',array_merge([
   'customer_name'=>'QA Buyer','customer_phone'=>'01712345678','customer_email'=>'',
   'customer_address'=>'House 1, Dhaka','district'=>'Dhaka','area'=>'','source'=>'Facebook',
   'delivery_method'=>'Pathao','shipping_note'=>'','delivery_note'=>'','preorder_reason'=>'',
   'notify_date'=>'','discount'=>0,'delivery_charge'=>60,'advance'=>0,'txn_id'=>'','tags'=>[],
   'payment_method'=>'Cash on Delivery','reference_link'=>'','invoice_prefix'=>'',
   'items'=>[['product_id'=>$p->id,'name'=>$p->name,'sku'=>$p->sku,'qty'=>1,'price'=>1000]],
  ],$over));
 }

 // ------------------------------------------------------------- Ads token

 public function test_meta_connect_refusals_reach_the_flash_the_design_actually_shows(): void {
  $mode='refuse'; $this->fakeGraph($mode);
  // A fake token exactly as browser QA pasted one: Meta says no, and the
  // refusal must be in the flash PROP of the page the seller lands back
  // on (AppLayout's toast), not only in the session error bag the
  // design never renders.
  $this->actingAs($this->owner)->from('/ads/meta')
   ->post('/ads/connect',['ad_account_id'=>'1234567890','token'=>self::TOK])
   ->assertRedirect('/ads/meta')->assertSessionHasErrors('token');
  $p=$this->props($this->owner,'/ads/meta');
  $this->assertNotEmpty($p['flash']['error'],'the toast the design shows carries the refusal');
  $this->assertStringContainsString('Invalid OAuth',$p['flash']['error'],'Meta\'s own reason, not a generic shrug');
  $this->assertFalse($p['ads']['meta']['connected'],'a refused token never reads Connected');

  // Validation failures were the true silent no-op: $r->validate()
  // bounced with errors only, and no Ads page renders form.errors.
  foreach([
   ['ad_account_id'=>'1234567890','token'=>''],
   ['ad_account_id'=>'','token'=>self::TOK],
   ['ad_account_id'=>'12','token'=>self::TOK],          // too short to be an ad account
   ['ad_account_id'=>'1234567890','token'=>'short'],    // incomplete paste
  ] as $payload){
   $this->actingAs($this->owner)->from('/ads/meta')->post('/ads/connect',$payload)
    ->assertSessionHas('error')->assertSessionHasErrors();
   $this->assertNotEmpty($this->props($this->owner,'/ads/meta')['flash']['error']);
   $this->assertFalse($this->props($this->owner,'/ads/meta')['ads']['meta']['connected']);
  }
  $mode='down';
  $this->actingAs($this->owner)->from('/ads/meta')
   ->post('/ads/connect',['ad_account_id'=>'1234567890','token'=>self::TOK])->assertSessionHas('error');
  $this->assertNotEmpty($this->props($this->owner,'/ads/meta')['flash']['error'],'unreachable Meta is said out loud');
 }

 public function test_meta_connect_valid_persists_encrypted_and_the_page_says_so(): void {
  $mode='ok'; $this->fakeGraph($mode);
  $this->actingAs($this->owner)->from('/ads/meta')
   ->post('/ads/connect',['ad_account_id'=>'act_1234567890','token'=>'  '.self::TOK.'  '])
   ->assertRedirect('/ads/meta')->assertSessionHas('success')->assertSessionHasNoErrors();
  $p=$this->props($this->owner,'/ads/meta');
  $this->assertNotEmpty($p['flash']['success'],'success toast, not silence');
  $m=$p['ads']['meta'];
  $this->assertTrue($m['connected']); $this->assertSame('act_1234567890',$m['ad_account_id']);
  $this->assertSame('My Ad Account',$m['name']); $this->assertSame('USD',$m['currency']);
  $this->assertStringNotContainsString(self::TOK,json_encode($p),'token never returns in props');
  $enc=(string)$this->setting('meta_ads.1.token_enc');
  $this->assertNotSame('', $enc); $this->assertStringNotContainsString(self::TOK,$enc,'stored encrypted');
  $this->assertFalse($this->props($this->other,'/ads/meta')['ads']['meta']['connected'],'tenant isolation');
  $this->assertSame(50,(int)BusinessWallet::where('business_id',1)->value('balance'),'ads spends no points');
  // Options: a rate the backend cannot take must say so, never bounce silently
  $this->actingAs($this->owner)->from('/ads/meta')
   ->post('/ads/options',['usd_rate'=>'0','billed_to'=>'','active'=>true])->assertSessionHas('error');
  $this->assertNotEmpty($this->props($this->owner,'/ads/meta')['flash']['error']);
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>'125','billed_to'=>'Owner','active'=>true])
   ->assertSessionHas('success');
  $this->assertEquals(125,$this->props($this->owner,'/ads/meta')['ads']['meta']['usd_rate']);
 }

 public function test_platform_and_pixel_token_saves_persist_or_say_why_not(): void {
  // Platform.jsx exact payloads
  $this->actingAs($this->owner)->from('/ads/google')
   ->post('/ads/platform/google/connect',['advertiser_id'=>'123-456-7890','token'=>'DUMMY-GOOGLE-TOKEN','name'=>''])
   ->assertSessionHas('success');
  $p=$this->props($this->owner,'/ads/google');
  $this->assertTrue($p['config']['connected']); $this->assertSame('123-456-7890',$p['config']['advertiser_id']);
  $this->assertStringNotContainsString('DUMMY-GOOGLE-TOKEN',json_encode($p));
  $this->actingAs($this->owner)->from('/ads/tiktok')
   ->post('/ads/platform/tiktok/connect',['advertiser_id'=>'','token'=>'DUMMY-TT','name'=>''])
   ->assertSessionHas('error')->assertSessionHasErrors();
  $this->assertNotEmpty($this->props($this->owner,'/ads/tiktok')['flash']['error'],'no silent bounce');
  $this->actingAs($this->owner)->from('/ads/tiktok')
   ->post('/ads/platform/tiktok/connect',['advertiser_id'=>'7000000001','token'=>'','name'=>''])
   ->assertSessionHas('error');
  $this->assertFalse($this->props($this->owner,'/ads/tiktok')['config']['connected']);

  // PixelSettings.jsx: a token pasted with no ID used to "save" into a
  // card that still read Not configured - a success toast for nothing.
  $this->actingAs($this->owner)->from('/settings?group=api')
   ->post('/settings/pixel/meta',['id'=>'','token'=>'DUMMY-CAPI-TOKEN','test_event_code'=>''])
   ->assertSessionHas('error')->assertSessionHasErrors();
  $this->assertSame('',(string)$this->setting('pixel.1.meta.token_enc'),'nothing half-saved');
  $this->actingAs($this->owner)->from('/settings?group=api')
   ->post('/settings/pixel/meta',['id'=>str_repeat('1',200),'token'=>'DUMMY-CAPI-TOKEN','test_event_code'=>''])
   ->assertSessionHas('error');
  $this->actingAs($this->owner)->from('/settings?group=api')
   ->post('/settings/pixel/meta',['id'=>'111222333444','token'=>'DUMMY-CAPI-TOKEN','test_event_code'=>'TEST12345'])
   ->assertSessionHas('success');
  $px=$this->props($this->owner,'/settings?group=api')['pixel']['meta'];
  $this->assertSame('111222333444',$px['id']); $this->assertTrue($px['has_token']);
  $this->assertStringNotContainsString('DUMMY-CAPI-TOKEN',(string)$this->setting('pixel.1.meta.token_enc'));
  // clearing the ID (blank everything) still works - it is not a token save
  $this->actingAs($this->owner)->post('/settings/pixel/meta',['id'=>'','token'=>'','test_event_code'=>''])
   ->assertSessionHas('success');
  $this->assertSame('',$this->props($this->owner,'/settings?group=api')['pixel']['meta']['id']);
 }

 public function test_admin_own_shop_ads_token_and_refusal(): void {
  $mode='refuse'; $this->fakeGraph($mode);
  $this->actingAs($this->admin)->from('/ads/meta')
   ->post('/ads/connect',['ad_account_id'=>'1234567890','token'=>self::TOK])->assertSessionHas('error');
  $this->assertNotEmpty($this->props($this->admin,'/ads/meta')['flash']['error']);
  $mode='ok';
  $this->actingAs($this->admin)->from('/ads/meta')
   ->post('/ads/connect',['ad_account_id'=>'1234567890','token'=>self::TOK])->assertSessionHas('success');
  $this->assertTrue($this->props($this->admin,'/ads/meta')['ads']['meta']['connected'],'admin own shop, directly');
  $this->assertFalse($this->props($this->owner,'/ads/meta')['ads']['meta']['connected'],'never a seller\'s shop');
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',ShopContext::adminShopId())->count(),'admin points exempt');
 }

 // ------------------------------------------------------------- Dashboard

 public function test_dashboard_reflects_a_real_order_through_its_whole_lifecycle(): void {
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(0,$p['ov']['received']); $this->assertSame(0,$p['ops']['not_sent_total']);

  // Created through the real form: Pending, so the design's default
  // Approved-date headline honestly stays 0 - but every created/current
  // count must move at once, with no cache in between.
  $this->createOrder($this->owner)->assertSessionHas('success');
  $order=Order::where('business_id',1)->sole();
  $this->assertSame('Pending',$order->status); $this->assertFalse((bool)$order->is_history);
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(1,$p['ov']['received'],'Orders Received moves now');
  $this->assertSame(1,$p['ov']['pending']);
  $this->assertSame(1,$p['act']['created_day']);
  $this->assertSame(1,collect($p['my']['counts30'])->last()['created']);
  $this->assertSame(1,array_sum($p['my']['hourly_day']['combined']));
  $this->assertSame(1,$p['ops']['not_sent_total'],'waiting work is current state');
  $this->assertSame(1,$p['team']['customers']['total']);
  $this->assertSame(49,$p['billing']['balance'],'one point, shown at once');
  $this->assertSame(1,$p['sidebarCounts']['orders_list']);
  $this->assertSame(0,$p['my']['kpis']['orders']['value'],'Approved-date basis: not approved yet');
  $this->assertSame(1,$this->props($this->owner,'/dashboard?basis=created')['my']['kpis']['orders']['value']);

  // Approve through the real button: headline, stages, ready badge
  $this->actingAs($this->owner)->post("/orders/{$order->id}/approve",[])->assertSessionHas('success');
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(1,$p['my']['kpis']['orders']['value'],'approved today counts today');
  $this->assertSame(1,$p['ov']['approved']); $this->assertSame(1,$p['ov']['processing']);
  $this->assertSame(0,$p['ov']['pending']);
  $this->assertSame(1,$p['sidebarCounts']['delivery_ready']);
  $this->assertSame(1,$p['prod']['total_sold']);

  // Bulk-status to Shipped (the order list's own move, no courier
  // booking): shipped_at was never stamped on this road, so Sent to
  // Courier / counts30 sent / the Courier-date basis stayed 0 forever.
  $this->actingAs($this->owner)->post('/orders/bulk-status',['ids'=>[$order->id],'status'=>'Shipped'])
   ->assertSessionHas('success');
  $this->assertNotNull($order->fresh()->shipped_at,'a shipped order knows when it shipped');
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(1,$p['ov']['shipped']); $this->assertSame(1,$p['ov']['sent'],'Sent to Courier moves');
  $this->assertSame(1,$p['act']['sent_day']);
  $this->assertSame(1,collect($p['my']['counts30'])->last()['sent']);
  $this->assertSame(0,$p['ops']['not_sent_total']);
  $this->assertSame(1,$this->props($this->owner,'/dashboard?basis=courier')['my']['kpis']['orders']['value'],
   'Courier-date basis sees it the day it shipped');

  // Delivered: revenue/profit are the server money, at once
  $this->actingAs($this->owner)->post('/orders/bulk-status',['ids'=>[$order->id],'status'=>'Delivered'])
   ->assertSessionHas('success');
  $this->assertNotNull($order->fresh()->delivered_at);
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(1,$p['ov']['delivered']);
  $this->assertEquals(1060,$p['ov']['revenue'],'1000 + 60 delivery, grand_total');
  $this->assertEquals(1060,$p['my']['kpis']['revenue']['value']);
  $this->assertEquals(360,$p['my']['kpis']['profit']['value'],'1060 - 700 cost (hand-delivered = 0 courier cost)');
  $this->assertEquals(1060,$p['my']['revenue_all_time']);
  $this->assertNotEmpty($p['act']['feed']);
  $this->assertStringContainsString('Delivered',collect($p['act']['feed'])->pluck('text')->implode(' | '),
   'the activity feed hears about status moves, not only intake');

  // The other shop saw none of it; history still never enters the numbers
  Order::create(['business_id'=>1,'invoice_no'=>'HIST1','customer_name'=>'Old','customer_phone'=>'01712345678',
   'source'=>'WEB','status'=>'Delivered','grand_total'=>100000,'is_history'=>true,
   'created_at'=>now(),'updated_at'=>now(),'approved_at'=>now(),'shipped_at'=>now()]);
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame(1,$p['ov']['received'],'pre-connect history stays in its card');
  $this->assertEquals(1060,$p['ov']['revenue']); $this->assertSame(1,$p['history']['orders']);
  $o=$this->props($this->other,'/dashboard');
  $this->assertSame(0,$o['ov']['received']); $this->assertSame(0,$o['sidebarCounts']['orders_list']);
 }

 public function test_dashboard_dhaka_day_not_utc_day(): void {
  // 20:30 UTC on 20 Dec is 02:30 on 21 Dec in Dhaka: an order taken
  // then belongs to the seller's 21st, and "Today" must show it.
  Carbon::setTestNow(Carbon::parse('2026-12-20 20:30:00','UTC'));
  $this->createOrder($this->owner)->assertSessionHas('success');
  $order=Order::where('business_id',1)->sole();
  $this->actingAs($this->owner)->post("/orders/{$order->id}/approve",[])->assertSessionHas('success');
  $p=$this->props($this->owner,'/dashboard');
  $this->assertSame('2026-12-21',$p['my']['from']);
  $this->assertSame(1,$p['ov']['received']); $this->assertSame(1,$p['my']['kpis']['orders']['value']);
  $this->assertSame(0,$this->props($this->owner,'/dashboard?from=2026-12-20&to=2026-12-20')['ov']['received'],
   'not stolen by the UTC day');
 }

 public function test_admin_own_shop_counts_and_platform_seller_counts(): void {
  // A seller order reaches the platform dashboard at once
  $this->createOrder($this->owner)->assertSessionHas('success');
  $p=$this->props($this->admin,'/dashboard');
  $this->assertSame(1,$p['stats']['orders_total']);
  $this->assertEquals(1060,$p['stats']['sales_total'],'booked, Cancelled excluded');
  $this->assertSame(2,$p['stats']['sellers']);

  // The admin's OWN shop: seller menus work directly there, but the
  // shell counts resolved "viewed shop or the user's business_id" -
  // both empty for the admin - so every badge stayed 0 however much
  // work his own shop held.
  $own=ShopContext::adminShopId();
  $adminProduct=Product::create(['business_id'=>$own,'name'=>'Admin Panjabi','sku'=>'AP-1','price'=>1000,
   'cost'=>700,'stock_qty'=>20,'alert_qty'=>2,'is_active'=>true]);
  $this->createOrder($this->admin,[],$adminProduct)->assertSessionHas('success');
  $adminOrder=Order::where('business_id',$own)->sole();
  $p=$this->props($this->admin,'/dashboard');
  $this->assertSame(1,$p['sidebarCounts']['orders_list'],'his own pending order badges');
  $this->assertSame(1,$p['stats']['orders_total'],'his own shop is still not a seller figure');
  $poll=$this->actingAs($this->admin)->getJson('/sidebar-counts')->assertOk()->json();
  $this->assertSame(1,$poll['orders_list'],'the poll agrees with the first paint');
  $this->actingAs($this->admin)->post("/orders/{$adminOrder->id}/approve",[])->assertSessionHas('success');
  $poll=$this->actingAs($this->admin)->getJson('/sidebar-counts')->assertOk()->json();
  $this->assertSame(0,$poll['orders_list']); $this->assertSame(1,$poll['delivery_ready']);
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',$own)->count(),'admin points exempt');

  // View-as the seller: that shop's dashboard and badges, full power
  $s=[ShopContext::SESSION_BUSINESS=>1,ShopContext::SESSION_ADMIN=>$this->admin->id,ShopContext::SESSION_STARTED=>now()->timestamp];
  $p=$this->actingAs($this->admin)->withSession($s)->get('/dashboard')->assertOk()->viewData('page')['props'];
  $this->assertSame(1,$p['ov']['received']); $this->assertSame(1,$p['ov']['pending']);
  $this->assertSame(1,$p['sidebarCounts']['orders_list'],'the viewed shop, not his own');
 }
}
