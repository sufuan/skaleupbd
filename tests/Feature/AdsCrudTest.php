<?php
namespace Tests\Feature;
use App\Models\{AdCampaign,BusinessWallet,FinanceAccount,FinanceTransaction,Order,OrderItem,PixelEvent,Role,User};
use App\Services\SettingsService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

/**
 * Ads full gate 2026-12-20. The EXISTING backend only (MetaAdsController,
 * MetaAdsService, PixelService, FinanceService expenses) driven through
 * the real routes with the redesign design's EXACT payloads and prop
 * names: Dashboard / Meta / RecordSpend / Profit / Platform and Settings
 * PixelSettings. There is no ad-sets/ads level, no upload and no real
 * Meta token anywhere yet - every Graph/TikTok/GA4 call is Http::fake
 * with dummy tokens, so this proves our half only, never Meta's.
 */
class AdsCrudTest extends TestCase {
 use RefreshDatabase;
 private User $owner; private User $other; private User $admin; private FinanceAccount $cash;
 private const TOK='DUMMY-META-TOKEN-FOR-TESTS-ONLY-0123456789';
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  DB::table('businesses')->insert([
   ['id'=>1,'name'=>'Ads Shop','public_id'=>'ads-shop','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>2,'name'=>'Other Shop','public_id'=>'other','status'=>'approved','created_at'=>now(),'updated_at'=>now()]]);
  foreach([1,2] as $biz){
   DB::table('storefronts')->insert(['business_id'=>$biz,'subdomain'=>'sf-'.$biz.'-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
   BusinessWallet::create(['business_id'=>$biz,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
  }
  $this->cash=FinanceAccount::create(['business_id'=>1,'name'=>'Cash','type'=>'cash','opening_balance'=>0,'sort'=>0]);
  FinanceAccount::create(['business_id'=>2,'name'=>'Other Cash','type'=>'cash','opening_balance'=>0,'sort'=>0]);
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function setting(string $k) { return app(SettingsService::class)->get($k); }
 /** Faked Graph: account / campaigns-with-insights / daily insights, modes ok|refuse|insights-fail|down. */
 private function fakeGraph(string &$mode): void {
  Http::fake(function($req) use (&$mode){
   if($mode==='down') throw new ConnectionException('timed out');
   $url=$req->url();
   if($mode==='refuse') return Http::response(['error'=>['message'=>'Invalid OAuth access token.']],400);
   if(str_contains($url,'/campaigns')) return Http::response(['data'=>[
    ['id'=>'111','name'=>'Eid Sale','status'=>'ACTIVE','objective'=>'OUTCOME_SALES','daily_budget'=>'500',
     'insights'=>['data'=>[['spend'=>'12.5','impressions'=>'2000','clicks'=>'80']]]],
    ['id'=>'222','name'=>'Old Promo','status'=>'PAUSED','objective'=>'OUTCOME_TRAFFIC']]],200);
   if(str_contains($url,'/insights')){
    if($mode==='insights-fail') return Http::response(['error'=>['message'=>'Insights permission missing.']],403);
    return Http::response(['data'=>[
     ['spend'=>'10','impressions'=>'1000','clicks'=>'50','date_start'=>'2026-12-19'],
     ['spend'=>'10','impressions'=>'900','clicks'=>'40','date_start'=>'2026-12-10'],
     ['spend'=>'10','impressions'=>'800','clicks'=>'30','date_start'=>'2026-10-25']]],200);
   }
   return Http::response(['name'=>'My Ad Account','currency'=>'USD','account_status'=>1],200);
  });
 }
 private function connectMeta($u=null,string $id='1234567890') {
  return $this->actingAs($u??$this->owner)->post('/ads/connect',['ad_account_id'=>$id,'token'=>self::TOK]);
 }
 private function order(array $over=[],float $cost=1000): Order {
  $o=Order::create(array_merge(['business_id'=>1,'invoice_no'=>'OB'.uniqid(),'customer_name'=>'Buyer',
   'customer_phone'=>'01712345678','source'=>'FB','status'=>'Delivered','grand_total'=>2000,'delivery_charge'=>100],$over));
  OrderItem::create(['order_id'=>$o->id,'name'=>'Panjabi','qty'=>1,'price'=>2000,'cost'=>$cost]);
  return $o;
 }
 /** Exactly RecordSpend's form: amount a string, blanks sent, account id from the select. */
 private function spend($u,array $over=[]) {
  return $this->actingAs($u)->post('/ads/spend',array_merge(['platform'=>'TikTok','amount'=>'2500',
   'txn_date'=>'2026-12-20','campaign'=>'','note'=>'','account_id'=>$this->cash->id],$over));
 }

 public function test_empty_state_every_page_and_no_sample_pixel(): void {
  foreach(['/ads','/ads/meta','/ads/record-spend','/ads/ad-profit','/ads/tiktok','/ads/google'] as $u) $this->props($this->owner,$u);
  $a=$this->props($this->owner,'/ads')['ads'];
  $this->assertFalse($a['meta']['connected']); $this->assertSame('', $a['meta']['ad_account_id']);
  $this->assertSame([],$a['campaigns']); $this->assertEquals(0,$a['spend']); $this->assertNull($a['roas']);
  $this->assertSame(0,$a['orders']); $this->assertFalse($a['tiktok']['connected']); $this->assertFalse($a['google']['connected']);
  $this->assertSame(30,$this->props($this->owner,'/ads?days=999')['ads']['days'],'only the design windows');
  $this->assertSame(7,$this->props($this->owner,'/ads?days=7')['ads']['days']);
  $r=$this->props($this->owner,'/ads/record-spend');
  $this->assertSame([],$r['rows']); $this->assertEquals(0,$r['total']); $this->assertSame('Cash',$r['accounts'][0]['name']);
  $this->assertSame([],$this->props($this->owner,'/ads/ad-profit')['data']['rows']);
  $px=$this->props($this->owner,'/settings?group=api')['pixel'];
  foreach(['meta','tiktok','ga4'] as $p){
   $this->assertSame('',$px[$p]['id'],'no sample/demo pixel id shows as real');
   $this->assertFalse($px[$p]['has_token']); $this->assertSame(['sent'=>0,'pending'=>0,'failed'=>0],$px[$p]['health']);
   $this->assertNull($px[$p]['last']);
  }
  // sync / test with nothing connected: honest refusal the design can show as an error
  $this->actingAs($this->owner)->post('/ads/sync',[])->assertSessionHasErrors('ads')->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/ads/sync-all',[])->assertSessionHasErrors('ads');
  $this->actingAs($this->owner)->post('/ads/test-connection',[])->assertSessionHasErrors('ads');
 }

 public function test_meta_connect_options_masking_and_refusals(): void {
  $mode='refuse'; $this->fakeGraph($mode);
  $this->connectMeta()->assertSessionHasErrors('token')->assertSessionHas('error'); // onSuccess must not run
  $this->assertFalse($this->props($this->owner,'/ads/meta')['ads']['meta']['connected'],'refused token never reads Connected');
  $mode='down';
  $this->connectMeta()->assertSessionHasErrors('token'); // network failure is an error, not a 500
  $mode='ok';
  $this->connectMeta($this->owner,'act_1234567890')->assertSessionHas('success'); // pasted act_ prefix tolerated
  $p=$this->props($this->owner,'/ads/meta'); $m=$p['ads']['meta'];
  $this->assertTrue($m['connected']); $this->assertSame('act_1234567890',$m['ad_account_id']);
  $this->assertSame('My Ad Account',$m['name']); $this->assertSame('USD',$m['currency']); $this->assertTrue($m['active']);
  $this->assertStringNotContainsString(self::TOK,json_encode($p),'token never returns in props');
  $this->assertNotSame(self::TOK,$this->setting('meta_ads.1.token_enc'),'stored encrypted');
  $this->assertStringNotContainsString(self::TOK,(string)$this->setting('meta_ads.1.token_enc'));
  // Meta page options (rate a string from the input), then clearing billed_to
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>'125','billed_to'=>'Owner Name','active'=>true])->assertSessionHas('success');
  $m=$this->props($this->owner,'/ads/meta')['ads']['meta'];
  $this->assertEquals(125,$m['usd_rate']); $this->assertSame('Owner Name',$m['billed_to']);
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>'125','billed_to'=>'','active'=>true]);
  $this->assertSame('',$this->props($this->owner,'/ads/meta')['ads']['meta']['billed_to'],'cleared field clears');
  // dashboard options send no billed_to and must not wipe it
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>'125','billed_to'=>'Owner Name','active'=>true]);
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>120,'active'=>false]);
  $m=$this->props($this->owner,'/ads/meta')['ads']['meta'];
  $this->assertSame('Owner Name',$m['billed_to']); $this->assertFalse($m['active']); $this->assertEquals(120,$m['usd_rate']);
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>120,'active'=>true]);
  $this->actingAs($this->owner)->post('/ads/test-connection',[])->assertSessionHas('success');
  $mode='refuse';
  $this->actingAs($this->owner)->post('/ads/test-connection',[])->assertSessionHasErrors('ads'); // no green "answered OK"
  $mode='down';
  $this->actingAs($this->owner)->post('/ads/test-connection',[])->assertSessionHasErrors('ads');
  // other shop sees none of it
  $this->assertFalse($this->props($this->other,'/ads/meta')['ads']['meta']['connected']);
 }

 public function test_sync_campaign_numbers_windows_totals_and_failures(): void {
  $mode='ok'; $this->fakeGraph($mode); $this->connectMeta()->assertSessionHas('success');
  $this->order(); $this->spend($this->owner,['amount'=>'600'])->assertSessionHas('success');
  $this->actingAs($this->owner)->post('/ads/sync',[])->assertSessionHas('success');
  Http::assertSent(fn($r)=>str_contains($r->url(),'/campaigns') && str_contains(urldecode($r->url()),'insights.date_preset(last_30d)'));
  $a=$this->props($this->owner,'/ads')['ads'];
  $c=collect($a['campaigns'])->firstWhere('id','111');
  $this->assertEquals(600,$c['daily_budget'],'$5 budget reads in taka, not 5');
  $this->assertEquals(1500,$c['spend']); $this->assertSame(2000,$c['impressions']); $this->assertSame(80,$c['clicks']);
  $this->assertNull(collect($a['campaigns'])->firstWhere('id','222')['daily_budget']);
  $this->assertEquals(2400,$a['meta_spend'],'30d: $20 x 120'); $this->assertEquals(20,$a['meta_spend_raw']);
  $this->assertEquals(3000,$a['spend'],'synced + recorded, as the design labels it');
  $this->assertEquals(600,$a['recorded_spend']); $this->assertEquals(0,$a['tiktok_spend'],'no invented TikTok sync');
  $this->assertSame(1900,$a['impressions']); $this->assertSame(90,$a['clicks']);
  $this->assertEquals(-2100,$a['profit']); // 2000-1000-100-3000
  $this->assertEquals(0.67,$a['roas']); $this->assertNotEmpty($a['meta']['last_sync']);
  $this->assertEquals(1200,$this->props($this->owner,'/ads?days=7')['ads']['meta_spend'],'7d is its own number');
  $this->assertEquals(3600,$this->props($this->owner,'/ads?days=90')['ads']['meta_spend']);
  $this->assertSame(50,$this->props($this->owner,'/ads/meta?days=7')['ads']['clicks']);
  // re-sync is an update, never a duplicate
  $this->actingAs($this->owner)->post('/ads/sync-all',[])->assertSessionHas('success');
  $this->assertSame(2,AdCampaign::where('business_id',1)->count());
  // insights refused: honest error, last good spend survives
  $mode='insights-fail';
  $this->actingAs($this->owner)->post('/ads/sync',[])->assertSessionHasErrors('ads');
  $this->assertEquals(2400,$this->props($this->owner,'/ads')['ads']['meta_spend']);
  $mode='refuse';
  $this->actingAs($this->owner)->post('/ads/sync',[])->assertSessionHasErrors('ads');
  $this->assertCount(2,$this->props($this->owner,'/ads')['ads']['campaigns'],'a refused sync wipes nothing');
  // active off: synced spend leaves the totals, recorded stays
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>120,'active'=>false]);
  $a=$this->props($this->owner,'/ads')['ads'];
  $this->assertEquals(0,$a['meta_spend']); $this->assertEquals(600,$a['spend']);
  $this->actingAs($this->owner)->post('/ads/options',['usd_rate'=>120,'active'=>true]);
  // disconnect: history stays (design promise), token and counting stop
  $this->actingAs($this->owner)->post('/ads/disconnect',[])->assertSessionHas('success');
  $a=$this->props($this->owner,'/ads')['ads'];
  $this->assertFalse($a['meta']['connected']); $this->assertCount(2,$a['campaigns']);
  $this->assertEquals(1500,collect($a['campaigns'])->firstWhere('id','111')['spend'],'history still in taka');
  $this->assertEquals(0,$a['meta_spend']); $this->assertEquals(600,$a['spend']); $this->assertSame(0,$a['impressions']);
  $this->assertSame('',(string)$this->setting('meta_ads.1.token_enc'));
  // a different account never inherits the old campaigns: connect now
  // syncs by itself (owner 2026-12-20), so with Meta refusing the sync
  // the new account must show NOTHING of the old one - and the connect
  // itself still succeeds, honestly.
  $mode='insights-fail'; $this->connectMeta($this->owner,'9999999999')->assertSessionHas('success');
  $a=$this->props($this->owner,'/ads')['ads'];
  $this->assertTrue($a['meta']['connected']); $this->assertSame('act_9999999999',$a['meta']['ad_account_id']);
  $this->assertEquals(0,$a['meta_spend'],'old spend never inherited'); $this->assertEmpty($a['meta']['last_sync']);
 }

 public function test_record_spend_crud_void_and_isolation(): void {
  $this->spend($this->owner,['campaign'=>'Eid Sale','note'=>'card ref'])->assertSessionHas('success');
  $t=FinanceTransaction::where('business_id',1)->firstOrFail();
  $this->assertSame('expense',$t->type); $this->assertSame('Ad',$t->category->name); $this->assertSame('ads',$t->source);
  $this->assertEquals(2500,(float)$t->amount); $this->assertStringContainsString('TikTok ad spend - Eid Sale',$t->note);
  $this->spend($this->owner,['platform'=>'Meta','amount'=>'500.50','txn_date'=>'2026-12-01','account_id'=>(string)$this->cash->id]);
  $r=$this->props($this->owner,'/ads/record-spend');
  $this->assertEquals(3000.50,$r['total']); $this->assertCount(2,$r['rows']);
  $this->assertSame('TikTok',$r['rows'][0]['platform'],'the name the design keys by');
  $this->assertSame('Cash',$r['rows'][0]['account']); $this->assertSame('2026-12-20',$r['rows'][0]['date']);
  $this->assertCount(1,$this->props($this->owner,'/ads/record-spend?days=7')['rows'],'window filters');
  // refusals: bad platform/amount, another shop's account (error, not 404)
  $this->spend($this->owner,['platform'=>'Snapchat'])->assertSessionHasErrors('platform');
  $this->spend($this->owner,['amount'=>'0'])->assertSessionHasErrors('amount');
  $foreign=FinanceAccount::where('business_id',2)->first();
  $this->spend($this->owner,['account_id'=>$foreign->id])->assertSessionHasErrors('amount')->assertSessionHas('error');
  $this->assertSame(2,FinanceTransaction::where('business_id',1)->count());
  // another shop: sees nothing, voids nothing
  $this->assertSame([],$this->props($this->other,'/ads/record-spend')['rows']);
  $this->actingAs($this->other)->delete('/ads/spend/'.$t->id)->assertSessionHasErrors('ads');
  $this->assertNull($t->fresh()->voided_at);
  // void = reversal in the ledger, totals drop, second void refused
  $this->actingAs($this->owner)->delete('/ads/spend/'.$t->id)->assertSessionHas('success');
  $this->assertNotNull($t->fresh()->voided_at);
  $this->assertSame(1,FinanceTransaction::where('reversal_of',$t->id)->count());
  $this->assertEquals(500.50,$this->props($this->owner,'/ads/record-spend')['total']);
  $this->actingAs($this->owner)->delete('/ads/spend/'.$t->id)->assertSessionHasErrors('ads');
  $this->actingAs($this->owner)->delete('/ads/spend/999999')->assertSessionHasErrors('ads');
  // no account chosen (shop with none in the select) still records
  $this->spend($this->other,['account_id'=>'','amount'=>'300'])->assertSessionHas('success');
  $this->assertEquals(300,$this->props($this->other,'/ads/record-spend')['total']);
 }

 public function test_ad_orders_attribution_and_profit_days(): void {
  $this->order();                                                        // FB
  $this->order(['source'=>'IG']);                                        // chat Instagram code
  $this->order(['source'=>'WEB','utm_source'=>'Facebook']);              // seller-typed case
  $this->order(['source'=>'WEB','fbclid'=>'dummy-click-id']);
  $this->order(['source'=>'WEB']);                                       // not an ad order
  $this->order(['source'=>'WEB','fbclid'=>'']);                          // empty click id is none
  $this->order(['status'=>'Pending']);                                   // not delivered
  $this->order(['is_history'=>true]);
  $this->order(['business_id'=>2]);
  $old=$this->order(); $old->forceFill(['created_at'=>now()->subDays(40)])->save();
  $this->spend($this->owner,['amount'=>'1000']);
  $a=$this->props($this->owner,'/ads')['ads'];
  $this->assertSame(4,$a['orders']); $this->assertEquals(8000,$a['revenue']);
  $this->assertEquals(4000,$a['cogs']); $this->assertEquals(400,$a['delivery']);
  $this->assertEquals(2600,$a['profit']); $this->assertEquals(8.0,$a['roas']);
  $this->assertSame(5,$this->props($this->owner,'/ads?days=90')['ads']['orders'],'90d reaches the old order');
  $d=$this->props($this->owner,'/ads/ad-profit')['data'];
  $this->assertSame(30,$d['days']); $this->assertCount(1,$d['rows']);
  $row=$d['rows'][0];
  $this->assertSame('2026-12-20',$row['date']); $this->assertSame(4,$row['orders']);
  $this->assertEquals(1000,$row['spend']); $this->assertEquals(2600,$row['profit']); $this->assertEquals(8.0,$row['roas']);
  $this->assertEquals(2600,$d['summary']['profit'],'rows and summary reconcile on recorded spend');
  $this->assertSame(1,$this->props($this->other,'/ads')['ads']['orders'],'other shop only its own');
 }

 public function test_tiktok_google_saved_honestly_blank_token_keeps(): void {
  // first save without a token is refused
  $this->actingAs($this->owner)->post('/ads/platform/tiktok/connect',
   ['advertiser_id'=>'7000000001','token'=>'','name'=>'TT Shop'])->assertSessionHasErrors('token');
  $this->assertFalse($this->props($this->owner,'/ads/tiktok')['config']['connected']);
  $this->actingAs($this->owner)->post('/ads/platform/tiktok/connect',
   ['advertiser_id'=>'7000000001','token'=>'DUMMY-TT-TOKEN','name'=>'TT Shop'])->assertSessionHas('success');
  $p=$this->props($this->owner,'/ads/tiktok');
  $this->assertSame('tiktok',$p['platform']); $this->assertTrue($p['config']['connected']);
  $this->assertSame('TT Shop',$p['config']['name']); $this->assertEquals(0,$p['ads']['tiktok_spend'],'sync not live, nothing invented');
  $this->assertStringNotContainsString('DUMMY-TT-TOKEN',json_encode($p));
  $enc=$this->setting('ads.1.tiktok.token_enc'); $this->assertNotSame('DUMMY-TT-TOKEN',$enc);
  // masked form: blank token keeps the saved one while the name updates
  $this->actingAs($this->owner)->post('/ads/platform/tiktok/connect',
   ['advertiser_id'=>'7000000001','token'=>'','name'=>'TT Renamed'])->assertSessionHas('success');
  $this->assertSame($enc,$this->setting('ads.1.tiktok.token_enc'));
  $this->assertSame('TT Renamed',$this->props($this->owner,'/ads/tiktok')['config']['name']);
  $this->actingAs($this->owner)->post('/ads/platform/google/connect',
   ['advertiser_id'=>'123-456-7890','token'=>'DUMMY-G-TOKEN','name'=>''])->assertSessionHas('success');
  $this->assertTrue($this->props($this->owner,'/ads/google')['config']['connected']);
  $this->assertFalse($this->props($this->other,'/ads/tiktok')['config']['connected'],'per shop');
  $this->actingAs($this->owner)->post('/ads/platform/snapchat/connect',['advertiser_id'=>'1','token'=>'x'])->assertNotFound();
  $this->actingAs($this->owner)->post('/ads/platform/tiktok/disconnect',[])->assertSessionHas('success');
  $c=$this->props($this->owner,'/ads/tiktok')['config'];
  $this->assertFalse($c['connected']); $this->assertSame('',$c['advertiser_id']);
  $this->assertTrue($this->props($this->owner,'/ads/google')['config']['connected'],'only that platform');
 }

 public function test_pixel_capi_save_test_health_and_failures(): void {
  $mode='ok';
  Http::fake(function($req) use (&$mode){
   if($mode==='down') throw new ConnectionException('timed out');
   if(str_contains($req->url(),'graph.facebook.com')) return $mode==='refuse'
     ? Http::response(['error'=>['message'=>'Invalid parameter']],400)
     : Http::response(['events_received'=>1],200);
   if(str_contains($req->url(),'tiktok')) return Http::response(['code'=>0,'message'=>'OK'],200);
   return Http::response(['validationMessages'=>[]],200);
  });
  // test before saving: refused, no green "sent cleanly", no health row invented
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHasErrors('pixel');
  $this->assertSame(0,PixelEvent::count());
  $this->actingAs($this->owner)->post('/settings/pixel/meta',
   ['id'=>'111222333444','token'=>'DUMMY-CAPI-TOKEN','test_event_code'=>'TEST12345'])->assertSessionHas('success');
  $p=$this->props($this->owner,'/settings?group=api');
  $this->assertSame('111222333444',$p['pixel']['meta']['id']); $this->assertTrue($p['pixel']['meta']['has_token']);
  $this->assertSame('TEST12345',$p['pixel']['meta']['test_event_code']);
  $this->assertStringNotContainsString('DUMMY-CAPI-TOKEN',json_encode($p['pixel']));
  $enc=$this->setting('pixel.1.meta.token_enc'); $this->assertNotSame('DUMMY-CAPI-TOKEN',$enc);
  // blank token keeps it
  $this->actingAs($this->owner)->post('/settings/pixel/meta',['id'=>'111222333444','token'=>'','test_event_code'=>'TEST12345']);
  $this->assertSame($enc,$this->setting('pixel.1.meta.token_enc'));
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHas('success');
  Http::assertSent(fn($r)=>str_contains($r->url(),'graph.facebook.com/v21.0/111222333444/events')
   && ($r['test_event_code']??null)==='TEST12345' && ($r['data'][0]['event_name']??null)==='Purchase');
  $px=$this->props($this->owner,'/settings?group=api')['pixel']['meta'];
  $this->assertSame(1,$px['health']['sent']); $this->assertSame('sent',$px['last']['status']);
  // Meta refuses / unreachable: error to the design, failed health, never fake success
  $mode='refuse';
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHasErrors('pixel');
  $mode='down';
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHasErrors('pixel');
  $px=$this->props($this->owner,'/settings?group=api')['pixel']['meta'];
  $this->assertSame(1,$px['health']['sent']); $this->assertSame(2,$px['health']['failed']);
  $mode='ok';
  // owner 2026-12-20: no Test Event Code = NO test event (never a fake
  // 1 taka Purchase in real ad data). GA4 debug validates only, so it
  // needs no code.
  $this->actingAs($this->owner)->post('/settings/pixel/tiktok',['id'=>'C1234567890ABCDEF','token'=>'DUMMY-tiktok','test_event_code'=>'']);
  $this->actingAs($this->owner)->post('/settings/pixel/tiktok/test',[])->assertSessionHasErrors('pixel');
  $this->assertSame(0,$this->props($this->owner,'/settings?group=api')['pixel']['tiktok']['health']['sent'],'nothing sent without a test code');
  Http::assertNotSent(fn($r)=>str_contains($r->url(),'tiktok'));
  $this->actingAs($this->owner)->post('/settings/pixel/tiktok',['id'=>'C1234567890ABCDEF','token'=>'','test_event_code'=>'TTTEST1']);
  $this->actingAs($this->owner)->post('/settings/pixel/tiktok/test',[])->assertSessionHas('success');
  Http::assertSent(fn($r)=>str_contains($r->url(),'tiktok') && ($r['test_event_code']??null)==='TTTEST1');
  $this->assertSame(1,$this->props($this->owner,'/settings?group=api')['pixel']['tiktok']['health']['sent']);
  $this->actingAs($this->owner)->post('/settings/pixel/ga4',['id'=>'G-DUMMY12345','token'=>'DUMMY-ga4','test_event_code'=>'']);
  $this->actingAs($this->owner)->post('/settings/pixel/ga4/test',[])->assertSessionHas('success');
  Http::assertSent(fn($r)=>str_contains($r->url(),'debug/mp/collect'));
  $this->assertSame(1,$this->props($this->owner,'/settings?group=api')['pixel']['ga4']['health']['sent']);
  // Meta without a code: refused plainly, nothing reaches Meta
  $this->actingAs($this->owner)->post('/settings/pixel/meta',['id'=>'111222333444','token'=>'','test_event_code'=>'']);
  $sentBefore=$this->props($this->owner,'/settings?group=api')['pixel']['meta']['health']['sent'];
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHasErrors('pixel');
  $this->assertSame($sentBefore,$this->props($this->owner,'/settings?group=api')['pixel']['meta']['health']['sent'],'no fake Meta Purchase');
  $this->actingAs($this->owner)->post('/settings/pixel/snapchat',['id'=>'1'])->assertNotFound();
  // other shop: no id, no health
  $px=$this->props($this->other,'/settings?group=api')['pixel']['meta'];
  $this->assertSame('',$px['id']); $this->assertSame(0,$px['health']['sent']);
  // clearing the id unconfigures it; a test then refuses
  $this->actingAs($this->owner)->post('/settings/pixel/meta',['id'=>'','token'=>'','test_event_code'=>'']);
  $this->assertSame('',$this->props($this->owner,'/settings?group=api')['pixel']['meta']['id']);
  $this->actingAs($this->owner)->post('/settings/pixel/meta/test',[])->assertSessionHasErrors('pixel');
 }

 public function test_admin_own_shop_view_as_staff_and_zero_balance(): void {
  $mode='ok'; $this->fakeGraph($mode);
  foreach(['/ads','/ads/meta','/ads/record-spend','/ads/ad-profit','/ads/tiktok','/ads/google','/settings?group=api'] as $u)
   $this->props($this->admin,$u); // direct, no choose-a-shop, no 403/404
  $own=ShopContext::adminShopId();
  $this->actingAs($this->admin)->post('/ads/spend',['platform'=>'Other','amount'=>'400','txn_date'=>'2026-12-20',
   'campaign'=>'','note'=>'','account_id'=>''])->assertSessionHas('success');
  $this->connectMeta($this->admin)->assertSessionHas('success');
  $this->actingAs($this->admin)->post('/settings/pixel/meta',['id'=>'555000111','token'=>'DUMMY-ADMIN','test_event_code'=>''])->assertSessionHas('success');
  $this->assertEquals(400,$this->props($this->admin,'/ads/record-spend')['total']);
  $this->assertTrue($this->props($this->admin,'/ads/meta')['ads']['meta']['connected']);
  $this->assertSame('555000111',$this->props($this->admin,'/settings?group=api')['pixel']['meta']['id']);
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',$own)->count(),'admin points never move');
  $this->assertFalse($this->props($this->owner,'/ads/meta')['ads']['meta']['connected'],'admin shop is its own');
  // view-as the seller: full power in that shop only
  $s=[ShopContext::SESSION_BUSINESS=>1,ShopContext::SESSION_ADMIN=>$this->admin->id,ShopContext::SESSION_STARTED=>now()->timestamp];
  $this->actingAs($this->admin)->withSession($s)->post('/ads/spend',['platform'=>'Google','amount'=>'700',
   'txn_date'=>'2026-12-20','campaign'=>'','note'=>'','account_id'=>$this->cash->id])->assertSessionHas('success');
  $this->actingAs($this->admin)->withSession($s)->post('/ads/connect',['ad_account_id'=>'1234567890','token'=>self::TOK])->assertSessionHas('success');
  $this->actingAs($this->admin)->withSession($s)->post('/ads/sync',[])->assertSessionHas('success');
  $this->actingAs($this->admin)->withSession($s)->post('/settings/pixel/ga4',['id'=>'G-SELLER1','token'=>'DUMMY','test_event_code'=>''])->assertSessionHas('success');
  $this->assertEquals(700,$this->props($this->owner,'/ads/record-spend')['total']);
  $this->assertCount(2,$this->props($this->owner,'/ads')['ads']['campaigns']);
  $this->assertSame('G-SELLER1',$this->props($this->owner,'/settings?group=api')['pixel']['ga4']['id']);
  $this->assertSame(50,(int)BusinessWallet::where('business_id',1)->value('balance'),'ads work spends no points');
  // staff: view reads, edit writes, delete voids, none blocked
  $mk=function(array $ads){ $role=Role::create(['business_id'=>1,'name'=>'R '.uniqid(),'permissions'=>[
     'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
     'ads'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$ads)]]);
    return User::factory()->create(['business_id'=>1,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true]); };
  $viewer=$mk(['view'=>true]); $this->props($viewer,'/ads');
  $this->spend($viewer)->assertForbidden();
  $editor=$mk(['view'=>true,'edit'=>true]);
  $this->spend($editor,['amount'=>'100'])->assertSessionHas('success');
  $t=FinanceTransaction::where('business_id',1)->latest('id')->first();
  $this->actingAs($editor)->delete('/ads/spend/'.$t->id)->assertForbidden();
  $this->actingAs($mk(['view'=>true,'edit'=>true,'delete'=>true]))->delete('/ads/spend/'.$t->id)->assertSessionHas('success');
  $none=$mk([]); $this->actingAs($none)->get('/ads')->assertForbidden();
  $this->actingAs($none)->post('/settings/pixel/meta',['id'=>'1','token'=>'x','test_event_code'=>''])->assertForbidden();
  // zero balance: view only, nothing moves
  BusinessWallet::where('business_id',1)->update(['balance'=>0]);
  foreach(['/ads','/ads/meta','/ads/record-spend','/ads/ad-profit'] as $u) $this->props($this->owner,$u);
  $n=FinanceTransaction::count();
  $this->spend($this->owner)->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/ads/sync',[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/ads/disconnect',[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/settings/pixel/meta',['id'=>'999','token'=>'x','test_event_code'=>''])->assertSessionHas('error');
  $this->assertSame($n,FinanceTransaction::count());
  $this->assertTrue($this->props($this->owner,'/ads/meta')['ads']['meta']['connected'],'nothing changed');
  $this->assertSame(0,(int)BusinessWallet::where('business_id',1)->value('balance'));
 }
}
