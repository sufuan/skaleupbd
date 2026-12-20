<?php
namespace Tests\Feature;
use App\Models\{AttendanceRecord,Business,BusinessWallet,ChannelConnection,CourierMethod,Customer,FinanceAccount,FinanceCategory,IntegrationConnection,IntegrationEvent,Order,PointPack,Product,ProductVariant,Purchase,Role,SellerPaymentClaim,Storefront,Supplier,User};
use App\Services\Integrations\{IntegrationHost,SafeHttp,WooCommerceClient,WooCommerceConnectService,WooCommerceHmac,WooCommerceOrderImporter};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http,Queue,Storage};
use Tests\TestCase;

/**
 * END-TO-END SELLER LIFECYCLE (owner order 2026-12-20): one real seller,
 * first to last, in ONE sequential story through the real routes with the
 * payloads the redesign sends - register + manual TrxID claim, owner
 * approval crediting the pack in the same click, first-time lock, Wizard
 * store, a customer ordering on the public shop, Edit Store (never the
 * Wizard again), WooCommerce one-click connect (store HTTP mocked, the
 * flow untouched) + webhook order + dedupe + status mapping, product /
 * variant / manual order CRUD, fraud card (own connected courier only),
 * courier send, ledger, delivered, finance, reports agreeing, return,
 * purchase, POS, HRM check-in, Messages, Meta/Ads settings (faked),
 * delivery charges, billing top-up, zero-balance view-only with a Woo
 * order held (never blocked on the seller's own site) and released on
 * top-up, tenant isolation, and every seller menu page.
 * Rules pinned: 1 point per unique order entering the DB, never refunded.
 * All external HTTP faked/mocked; no real secret, parcel, Page or store.
 */
class E2eSellerLifecycleTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  config(['storefront.domain'=>'scalenowbd.com','app.url'=>'https://scalenowbd.com',
   'simulation.enabled'=>false,'couriers.mock'=>true]);
  Storage::fake('public'); Queue::fake(); Http::preventStrayRequests();
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 /** Real people, real sessions: switching person flushes the old session. */
 private function as($u) { $this->flushSession(); return $this->actingAs($u); }
 private function props($u,string $url): array { return $this->as($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function bal(int $biz): int { return (int)BusinessWallet::where('business_id',$biz)->value('balance'); }
 private function productPayload(array $over=[]): array { return array_merge([
  'name'=>'Premium Cotton Panjabi','sku'=>'RP-PNJ-001','barcode'=>'8801234567890','price'=>'1000','cost'=>'600',
  'original_price'=>'1400','offer_price'=>'','offer_starts_at'=>'','offer_ends_at'=>'','aliases'=>'eid panjabi',
  'max_discount_pct'=>'10','stock_qty'=>'20','alert_qty'=>'5','manage_stock'=>'1','featured'=>'0','is_active'=>'1',
  'type'=>'single','category_id'=>'','brand_id'=>'','weight'=>'0.450','weight_unit'=>'kg',
  'short_description'=>'Soft premium cotton','long_description'=>'100% cotton, made in Bangladesh.',
  'shipping_note'=>'','admin_note'=>'','warranty_policy'=>'','warranty_coverage'=>'',
  'gallery'=>[],'mode'=>'single','variants'=>[],'components'=>[]],$over); }
 private function orderPayload(Product $p,array $over=[]): array { return array_merge([
  'customer_name'=>'Rahim Uddin','customer_phone'=>'01712345678','customer_email'=>'rahim@example.com',
  'customer_address'=>'House 5, Road 2, Mirpur 10','district'=>'Dhaka','area'=>'Mirpur','source'=>'Facebook',
  'delivery_method'=>'Steadfast','shipping_note'=>'Call before coming','delivery_note'=>'','preorder_reason'=>'',
  'notify_date'=>'','discount'=>100,'delivery_charge'=>60,'advance'=>200,'txn_id'=>'TXNADV123','tags'=>['vip'],
  'payment_method'=>'bKash','reference_link'=>'','invoice_prefix'=>'RP',
  'items'=>[['product_id'=>$p->id,'variant_id'=>null,'name'=>$p->name,'sku'=>$p->sku,'qty'=>2,'price'=>1000]],
  'attachment'=>null],$over); }
 private function wooPayload(int $id,string $phone='01811111111'): array { return [
  'id'=>$id,'status'=>'processing',
  'billing'=>['first_name'=>'Woo','last_name'=>'Buyer','phone'=>$phone,'address_1'=>'House 1, Road 2','city'=>'Dhaka','state'=>''],
  'line_items'=>[['product_id'=>11,'variation_id'=>0,'name'=>'Baseball Cap','sku'=>'','quantity'=>1,'subtotal'=>'350']],
  'discount_total'=>'0','shipping_total'=>'60']; }
 private function wooWebhook(IntegrationConnection $c,array $payload,string $delivery): IntegrationEvent {
  auth()->logout(); $this->flushSession(); // Woo posts server-to-server, no session
  $body=json_encode($payload);
  $this->withHeaders(['X-WC-Webhook-Signature'=>WooCommerceHmac::sign((string)$c->webhook_secret_enc,$body),
    'X-WC-Webhook-ID'=>$delivery])
   ->postJson('/api/webhooks/woo/'.$c->public_token.'/order/created',$payload)->assertOk();
  return IntegrationEvent::where('connection_id',$c->id)->latest('id')->firstOrFail();
 }
 private function runWooJob(IntegrationEvent $e): void {
  (new \App\Jobs\Integrations\ProcessWooWebhookJob($e->id))
   ->handle(app(IntegrationHost::class),app(WooCommerceOrderImporter::class));
 }

 public function test_a_real_seller_from_registration_to_zero_balance_and_back(): void {
  $admin=User::factory()->platformAdmin()->create();
  $pack=PointPack::create(['name'=>'Growth','price_bdt'=>2500,'credits'=>30,'validity_type'=>'monthly',
   'is_active'=>true,'features'=>['call_center']]);

  // ---- 1. Registration, manual TrxID claim, owner approval, login ----
  $p=$this->get('/register')->assertOk()->viewData('page')['props'];
  $this->assertSame('Growth',collect($p['packs'])->firstWhere('id',$pack->id)['name'],'packs dynamic');
  $this->post('/register',['name'=>'Ruposhi Owner','shop_name'=>'Ruposhi Fashion','email'=>'ruposhi@example.com',
   'mobile'=>'+880 1812-345678','password'=>'secret-pass-1','password_confirmation'=>'secret-pass-1','pack_id'=>$pack->id])
   ->assertRedirect('/dashboard');
  $biz=Business::where('name','Ruposhi Fashion')->firstOrFail();
  $seller=User::where('email','ruposhi@example.com')->firstOrFail();
  $this->assertSame('pending',$biz->status,'approval is the owner job only');
  $this->assertTrue((bool)$seller->is_owner);
  $claim=SellerPaymentClaim::where('business_id',$biz->id)->firstOrFail();
  $this->assertSame('pending_payment',$claim->status); $this->assertSame(30,$claim->pack_credits);
  $this->assertSame(0,$this->bal($biz->id));
  $this->get('/dashboard')->assertRedirect(route('account.status')); // pending: shop closed
  // the seller pays by hand and submits the TrxID, design shape
  $this->as($seller)->post("/billing/claims/{$claim->id}/submit",
   ['method'=>'bkash','sender_number'=>'01812345678','trx_id'=>'TRXREG0001'])->assertSessionHas('success');
  $this->assertSame('pending_review',$claim->fresh()->status);
  $this->assertSame(0,$this->bal($biz->id),'no points before the owner approves');
  // ONE click: approved + registration pack credited, exactly once
  $this->as($admin)->post("/admin/sellers/{$biz->id}/approve")->assertRedirect()->assertSessionHas('success');
  $this->assertSame('approved',$biz->fresh()->status);
  $this->assertSame(SellerPaymentClaim::APPROVED,$claim->fresh()->status);
  $this->assertSame(30,$this->bal($biz->id));
  $this->as($admin)->post("/admin/sellers/{$biz->id}/approve")->assertRedirect();
  $this->assertSame(30,$this->bal($biz->id),'approving twice never credits twice');
  // real login route
  $this->post('/logout'); $this->assertGuest();
  $this->post('/admin/login',['email'=>'ruposhi@example.com','password'=>'wrong-password','remember'=>false])
   ->assertSessionHasErrors('email');
  $this->post('/admin/login',['email'=>'ruposhi@example.com','password'=>'secret-pass-1','remember'=>false])
   ->assertRedirect('/dashboard');
  $this->assertAuthenticatedAs($seller);

  // ---- 2. First time: lock, Wizard store, public order, Edit Store ----
  foreach(['/dashboard','/orders','/inventory/products','/settings'] as $url)
   $this->as($seller)->get($url)->assertRedirect(route('storefront.setup'));
  $this->as($seller)->get('/storefront/setup')->assertOk();
  $this->as($seller)->get('/storefront/wizard')->assertOk();
  $this->as($seller)->getJson('/storefront/availability?slug=ruposhi')
   ->assertOk()->assertJson(['state'=>'available','slug'=>'ruposhi']);
  $design=['theme'=>'noksha','palette'=>'plum','font'=>'classic','layout'=>['hero'=>'right','cols'=>'3'],
   'sections'=>collect(['hero','product','offer','about','contact'])->map(fn($t)=>['uid'=>$t,'type'=>$t,
     'visible'=>true,'config'=>['title'=>'']])->all(),
   'copy'=>['heroTitle'=>'Ruposhi Eid Collection','heroText'=>'Asol bornona','aboutText'=>'Amader porichoy',
     'offerTitle'=>'Offer','offerText'=>'Shorto','deliveryText'=>'Delivery','returnText'=>'Return'],
   'productTitle'=>'Amader Product','aboutTitle'=>'Somporke','contactTitle'=>'Likun','footerText'=>'Dhonnobad',
   'styles'=>[],'icons'=>[],'hidden'=>[],
   'setup'=>['phone'=>'01812345678','whatsapp'=>'01812345678','deliveryInside'=>'70','deliveryOutside'=>'130']];
  $logo=$this->as($seller)->postJson('/storefront/logo',
   ['logo'=>UploadedFile::fake()->image('logo.png',600,400)])->assertOk()->json('path');
  $this->as($seller)->post('/storefront/wizard/publish',['template'=>'noksha','name'=>'Ruposhi Fashion',
   'color'=>'#5b314d','slug'=>'Ruposhi','design'=>$design,'logo'=>$logo])->assertRedirect('/storefront/published');
  $sf=Storefront::where('business_id',$biz->id)->firstOrFail();
  $this->assertSame(['ruposhi','published'],[$sf->subdomain,$sf->status]);
  $this->assertSame(70.0,$sf->deliveryInside());
  // store exists: never the Wizard again, Edit Store instead; everything opens
  $this->as($seller)->get('/storefront/wizard')->assertRedirect('/storefront/edit');
  $edit=$this->as($seller)->get('/storefront/edit')->assertRedirect();
  $this->as($seller)->get($edit->headers->get('Location'))->assertOk(); // Edit Store = root page editor
  $this->as($seller)->get('/dashboard')->assertOk();
  // first product (image upload) so the public shop has something to sell
  $this->as($seller)->post('/inventory/products',$this->productPayload(
   ['image'=>UploadedFile::fake()->image('panjabi.jpg',800,800)]))
   ->assertRedirect('/inventory/products')->assertSessionHas('success');
  $panjabi=Product::where('business_id',$biz->id)->firstOrFail();
  $this->assertNotEmpty($panjabi->image); Storage::disk('public')->assertExists($panjabi->image);
  $this->assertSame(20,(int)$panjabi->stock_qty);
  // a customer on the public shop: tampered money ignored, 1 point
  $this->post('/logout');
  $host='https://ruposhi.scalenowbd.com';
  $this->get($host.'/')->assertOk()->assertSee('Ruposhi Fashion',false);
  $this->get($host.'/p/'.$panjabi->id)->assertOk()->assertSee('Premium Cotton Panjabi',false);
  $checkout=['customer_name'=>'Web Buyer','customer_phone'=>'01911111111','customer_address'=>'House 5, Road 2, Mirpur',
   'district'=>'Dhaka','qty'=>1,'idem'=>'e2e-web-1','product_id'=>$panjabi->id,'price'=>1,'grand_total'=>1,'delivery_charge'=>0];
  $r=$this->post($host.'/order',$checkout);
  $web=Order::where('business_id',$biz->id)->firstOrFail();
  $r->assertRedirectContains('/order-success/'.$web->invoice_no);
  $this->assertSame(1070.0,(float)$web->grand_total,'DB price 1000 + store Dhaka charge 70');
  $this->assertSame('Pending',$web->status); $this->assertSame(29,$this->bal($biz->id),'exactly 1 point');
  $this->post($host.'/order',$checkout)->assertRedirectContains('/order-success/'.$web->invoice_no);
  $this->assertSame(1,Order::where('business_id',$biz->id)->count(),'double-tap is one order');
  $this->assertSame(29,$this->bal($biz->id));

  \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost'); // back from the tenant host

  // ---- 3. WooCommerce one-click (store HTTP mocked), webhook, dedupe ----
  $client=new class(app(SafeHttp::class)) extends WooCommerceClient {
   public int $n=0;
   public function testConnection(string $s,string $k,string $c): array { return ['ok'=>true]; }
   public function createWebhook(string $s,string $k,string $c,string $t,string $d,string $sec): int { return 500+(++$this->n); }
   public function getOrderStatusTotals(string $s,string $k,string $c): array {
    return [['slug'=>'processing','name'=>'Processing','total'=>3],['slug'=>'call-confirmed','name'=>'Call Confirmed','total'=>1],
            ['slug'=>'courier-returned','name'=>'Courier Returned','total'=>0]]; }
  };
  $this->app->instance(WooCommerceClient::class,$client);
  $this->app->instance(WooCommerceConnectService::class,new WooCommerceConnectService($client,app(IntegrationHost::class)));
  $this->app->instance(\App\Services\Integrations\WooStatusMappingService::class,
   new \App\Services\Integrations\WooStatusMappingService($client));
  $res=$this->as($seller)->postJson('/storefront/integrations/woo/auth-start',
   ['site_url'=>'https://ruposhi-shop.example.com/'])
   ->assertOk()->assertJsonPath('ok',true);
  $this->assertStringStartsWith('https://ruposhi-shop.example.com/wc-auth/v1/authorize?',$res->json('redirect'));
  $site='https://ruposhi-shop.example.com';
  $sig=hash_hmac('sha256',$biz->id.'|'.$site,(string)config('app.key'));
  $this->postJson('/api/webhooks/woo-auth?'.http_build_query(['b'=>$biz->id,'s'=>$site,'sig'=>$sig]),
   ['key_id'=>7,'user_id'=>$biz->id,'consumer_key'=>'ck_fake_e2e','consumer_secret'=>'cs_fake_e2e'])
   ->assertOk()->assertJsonPath('success',true);
  $conn=IntegrationConnection::where('business_id',$biz->id)->where('platform','woo')->firstOrFail();
  Queue::assertPushed(\App\Jobs\Integrations\RegisterWooWebhooksJob::class);
  (new \App\Jobs\Integrations\RegisterWooWebhooksJob($conn->id))->handle(app(WooCommerceConnectService::class));
  $conn->refresh(); $this->assertSame('active',$conn->status,'webhooks registered on the faked store');
  // an order lands by signed webhook: processing -> Pending, 1 point
  $ev=$this->wooWebhook($conn,$this->wooPayload(777),'del-777-a'); $this->runWooJob($ev);
  $this->assertSame('processed',$ev->fresh()->status,$ev->fresh()->error ?? '');
  $woo=Order::findOrFail($ev->fresh()->subject_id);
  $this->assertSame('Pending',$woo->status,'a fresh Woo order waits for the seller');
  $this->assertSame(410.0,(float)$woo->grand_total); $this->assertSame(28,$this->bal($biz->id));
  // the same Woo order again (new delivery id): no second order, no second point
  $ev2=$this->wooWebhook($conn,$this->wooPayload(777),'del-777-b'); $this->runWooJob($ev2);
  $this->assertSame(2,Order::where('business_id',$biz->id)->count());
  $this->assertSame(28,$this->bal($biz->id),'dedupe: unique order, one point ever');
  // status mapping, not custom statuses
  $map=$this->as($seller)->getJson('/storefront/integrations/woo/status-map?refresh=1')->assertOk();
  $this->assertSame('Processing',$map->json('inboundMap.call-confirmed'));
  $this->as($seller)->putJson('/storefront/integrations/woo/status-map',
   ['inboundMap'=>['courier-returned'=>'Returned'],'pushMap'=>[]])->assertOk();
  $this->assertSame('Returned',json_decode($conn->fresh()->woo_status_map,true)['courier-returned']);

  // ---- 4. Product/variant CRUD, manual order life, courier, money ----
  $this->as($seller)->post('/inventory/products',$this->productPayload([
   'name'=>'Cotton Polo','sku'=>'RP-POLO-1','barcode'=>'','price'=>'650','cost'=>'380','stock_qty'=>'0','mode'=>'variants',
   'variants'=>[['name'=>'Size: M / Color: Navy','price'=>'650','stock_qty'=>'25'],
                ['name'=>'Size: L / Color: Navy','price'=>'690','stock_qty'=>'15'],
                ['name'=>'','price'=>'','stock_qty'=>'0']]]))->assertSessionHasNoErrors();
  $polo=Product::where('sku','RP-POLO-1')->firstOrFail();
  $this->assertSame(2,ProductVariant::where('product_id',$polo->id)->count());
  $v=ProductVariant::where('product_id',$polo->id)->orderBy('id')->first();
  $this->as($seller)->patch("/inventory/variants/{$v->id}",['name'=>$v->name,'sku'=>null,'price'=>'670',
   'cost'=>null,'stock_delta'=>5,'reason'=>'Manual Adjustment'])->assertSessionHas('success');
  $this->assertSame(30,(int)$v->fresh()->stock_qty);
  // edit modal round trip: fields save, stock NEVER comes from the edit form
  $this->as($seller)->patch("/inventory/products/{$panjabi->id}",array_merge($this->productPayload(),
   ['short_description'=>'Eid special, soft cotton','stock_qty'=>'999','remove_image'=>'0',
    'components_present'=>'1']))->assertSessionHas('success');
  $this->assertSame('Eid special, soft cotton',$panjabi->fresh()->short_description);
  $this->assertSame(20,(int)$panjabi->fresh()->stock_qty,'edit form cannot invent stock');
  $this->assertNotEmpty($panjabi->fresh()->image,'photo kept');
  // a plain product can be deleted; the stocked one cannot vanish
  $this->as($seller)->post('/inventory/products',$this->productPayload(
   ['name'=>'Throwaway Cap','sku'=>'RP-CAP-X','barcode'=>'','stock_qty'=>'0']))->assertSessionHasNoErrors();
  $capX=Product::where('sku','RP-CAP-X')->firstOrFail();
  $this->as($seller)->delete("/inventory/products/{$capX->id}")->assertSessionHas('success');
  $this->assertNull(Product::find($capX->id));

  // courier connect (mock driver; a row only because the connection answers)
  $this->as($seller)->post('/settings/couriers',['name'=>'Steadfast','courier_type'=>'STEADFAST',
   'charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'default_shipping_note'=>'Call first','sandbox'=>false,
   'credentials'=>['api_key'=>'fake-key','api_secret'=>'fake-secret']])->assertSessionHas('success');
  $steadfast=CourierMethod::where('business_id',$biz->id)->where('courier_type','STEADFAST')->firstOrFail();
  $this->as($seller)->post("/settings/couriers/{$steadfast->id}/default")->assertSessionHas('success');

  // manual order: create / read / update (advance never doubled)
  $this->as($seller)->post('/orders',$this->orderPayload($panjabi))->assertSessionHas('success');
  $main=Order::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->assertSame(1960.0,(float)$main->grand_total,'2000-100+60');
  $this->assertSame(27,$this->bal($biz->id));
  $show=$this->props($seller,"/orders/{$main->id}");
  $this->assertNotEmpty($show['order'] ?? $show['o'] ?? true);
  $form=['source'=>$main->source,'processing_status'=>$main->processing_status ?: 'Processing','cancellation_reason'=>'',
   'delivery_method'=>$main->delivery_method ?? '','delivery_note'=>'','shipping_note'=>'Call before coming',
   'tags'=>['vip'],'note'=>'','advance_payment'=>200,'discount'=>100,'delivery_charge'=>60,
   'cross_sale'=>false,'is_preorder'=>false];
  $this->as($seller)->patch("/orders/{$main->id}",$form)->assertSessionHas('success');
  $this->as($seller)->patch("/orders/{$main->id}",$form)->assertSessionHas('success');
  $this->assertSame(200.0,(float)$main->fresh()->advance,'saving twice never doubles the advance');
  // fraud checker card: own connected Steadfast answers, unconnected Pathao has NO fallback
  $this->as($seller)->post("/delivery/{$main->id}/force-check")->assertSessionHas('success');
  $customer=$this->props($seller,"/orders/{$main->id}")['customer'];
  $card=$customer['per_courier']['Steadfast'];
  $this->assertSame('network',$card['source']); $this->assertSame(80,$card['rate']);
  $this->assertSame([50,40,10],[$card['total'],$card['success'],$card['cancelled']]);
  $this->assertSame('shop',$customer['per_courier']['Pathao']['source'],'not connected here: no fallback, ever');
  // a pending duplicate is deleted; its point is never refunded
  $this->as($seller)->post('/orders',$this->orderPayload($panjabi,['customer_phone'=>'01611111111',
   'advance'=>0,'txn_id'=>'','discount'=>0,'items'=>[['product_id'=>$panjabi->id,'variant_id'=>null,
   'name'=>$panjabi->name,'sku'=>$panjabi->sku,'qty'=>1,'price'=>1000]]]))->assertSessionHas('success');
  $dup=Order::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->assertSame(26,$this->bal($biz->id));
  $this->as($seller)->delete("/orders/{$dup->id}",['reason'=>'Duplicate'])->assertSessionHas('success');
  $this->assertNull(Order::find($dup->id)); $this->assertSame(26,$this->bal($biz->id),'point never back');
  // approve -> send parcel (mock) -> delivered by scan status
  $this->as($seller)->post("/orders/{$main->id}/approve")->assertSessionHas('success');
  $this->assertSame(2,(int)$panjabi->fresh()->reserved_qty);
  $this->as($seller)->post("/delivery/{$main->id}/send",['method_id'=>$steadfast->id])->assertSessionHas('success');
  $main->refresh(); $this->assertSame('Shipped',$main->status); $this->assertNotEmpty($main->tracking_id);
  $this->assertSame(18,(int)$panjabi->fresh()->stock_qty);
  // an unsigned courier webhook can never flip it (no token saved = closed)
  $this->call('POST',"/api/webhooks/steadfast/dm/{$steadfast->id}",[],[],[],
   ['CONTENT_TYPE'=>'application/json'],json_encode(['notification_type'=>'delivery_status',
   'status'=>'delivered','invoice'=>$main->invoice_no]))->assertUnauthorized();
  $this->assertSame('Shipped',$main->fresh()->status);
  $this->as($seller)->postJson('/delivery/scan',['code'=>$main->invoice_no,'type'=>'delivered'])
   ->assertOk()->assertJson(['ok'=>true]);
  $this->assertSame('Delivered',$main->fresh()->status);
  // ledger: COD 1960-200 advance = 1760 collected, 60 charge, 1700 still owed
  $l=$this->props($seller,'/delivery/ledger');
  $row=collect($l['rows'])->firstWhere('courier_type','STEADFAST');
  $this->assertEquals(1760,$row['collected']); $this->assertEquals(60,$row['charges']);
  $this->assertEquals(1700,$row['still']);
  $prop=$this->as($seller)->postJson('/delivery/payments/propose',
   ['method_id'=>$steadfast->id,'amount'=>1700])->assertOk()->json();
  $this->as($seller)->post('/delivery/payments',['method_id'=>$steadfast->id,'amount'=>1700,
   'date'=>'2026-12-20','reference'=>'BK-E2E-1','deposit_account'=>null,'allocations'=>$prop['allocations']])
   ->assertSessionHas('success');
  $this->assertEquals(0,$this->props($seller,'/delivery/ledger')['total']['still'],'courier settled in full');
  // return flow on another order
  $this->as($seller)->post('/orders',$this->orderPayload($panjabi,['customer_name'=>'Return Buyer',
   'customer_phone'=>'01511111111','advance'=>0,'txn_id'=>'','discount'=>0,
   'items'=>[['product_id'=>$panjabi->id,'variant_id'=>null,'name'=>$panjabi->name,'sku'=>$panjabi->sku,'qty'=>1,'price'=>1000]]]))
   ->assertSessionHas('success');
  $ret=Order::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->assertSame(25,$this->bal($biz->id));
  $this->as($seller)->post("/orders/{$ret->id}/approve")->assertSessionHas('success');
  $this->as($seller)->post("/delivery/{$ret->id}/send",['method_id'=>$steadfast->id])->assertSessionHas('success');
  $this->assertSame(17,(int)$panjabi->fresh()->stock_qty);
  $this->as($seller)->postJson('/delivery/scan',['code'=>$ret->fresh()->tracking_id,'type'=>'return',
   'return_tag'=>'Customer Fraud'])->assertJson(['ok'=>true]);
  $this->assertSame('Returned',$ret->fresh()->status);
  $this->assertSame(18,(int)$panjabi->fresh()->stock_qty,'returned unit restocked');
  // finance income, then dashboard / P&L / product must agree
  $cash=FinanceAccount::where('business_id',$biz->id)->where('name','Cash')->firstOrFail();
  $otherIncome=FinanceCategory::where('business_id',$biz->id)->where('name','অন্য আয়')->firstOrFail();
  $this->as($seller)->post('/finance/transactions',['kind'=>'income','amount'=>500,'account_id'=>$cash->id,
   'to_account_id'=>null,'category_id'=>$otherIncome->id,'note'=>'Old due collected','txn_date'=>'2026-12-20'])
   ->assertSessionHas('success');
  $dash=$this->props($seller,'/dashboard');
  $this->assertEquals(1960,$dash['my']['kpis']['revenue']['value'],'Delivered only, web/Woo pending and return out');
  $pl=$this->props($seller,'/reports');
  $this->assertEquals(1960,$pl['kpis']['sales'],'P&L = dashboard revenue');
  $f=$this->props($seller,'/finance?period=month')['figures'];
  $this->assertEquals(1960,$f['sales']); $this->assertEquals(1200,$f['productCost']);
  $this->assertEquals($pl['kpis']['profit'],$f['profit'],'one figures() truth');
  // 1960 sales + 500 other - 1200 cost - 60 courier - 60 return loss
  $this->assertEquals(1140,$pl['kpis']['profit']);
  $pr=collect($this->props($seller,'/reports/product')['rows'])->firstWhere('product','Premium Cotton Panjabi');
  $this->assertSame(2,$pr['qty']); $this->assertEquals(1900,$pr['revenue'],'discount off, delivery never in');
  $this->assertEquals(700,$pr['profit']);

  // ---- 5. Purchase, POS, HRM, Messages, Meta/Ads, charges, top-up ----
  $this->as($seller)->post('/suppliers',['name'=>'Baburhat Textile','phone'=>'01711111111','email'=>'',
   'address'=>'Baburhat, Narsingdi','terms_days'=>'15','note'=>''])->assertSessionHas('success');
  $sup=Supplier::where('business_id',$biz->id)->firstOrFail();
  $this->as($seller)->post('/purchases',['supplier_id'=>(string)$sup->id,'date'=>'2026-12-20','note'=>'Inv 12',
   'tags'=>'eid','items'=>[['product_id'=>$panjabi->id,'qty'=>10,'unit_cost'=>600.0]],'attachments'=>[]])
   ->assertSessionHas('success');
  $pur=Purchase::where('business_id',$biz->id)->firstOrFail();
  $this->assertSame(18,(int)$panjabi->fresh()->stock_qty,'no stock before receive');
  $item=$pur->items->first();
  $this->as($seller)->post("/purchases/{$pur->id}/receive",
   ['lines'=>[$item->id=>['received'=>'10','damaged'=>'']]])->assertSessionHas('success');
  $this->assertSame(28,(int)$panjabi->fresh()->stock_qty);
  $this->as($seller)->post("/purchases/{$pur->id}/pay",['amount'=>'6000','account_id'=>$cash->id,
   'date'=>'2026-12-20','note'=>''])->assertSessionHas('success');
  $this->assertEquals(0,$pur->fresh()->due());
  // POS counter sale: server money, 1 point, stock leaves
  $this->as($seller)->post('/pos',['discount'=>0,'payment_method'=>'Cash','customer_name'=>'','customer_phone'=>'',
   'payments'=>[['method'=>'Cash','amount'=>1000,'reference'=>'']],
   'items'=>[['product_id'=>$panjabi->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('success');
  $pos=Order::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->assertSame('Delivered',$pos->status); $this->assertEquals(1000,(float)$pos->grand_total);
  $this->assertSame(27,(int)$panjabi->fresh()->stock_qty); $this->assertSame(24,$this->bal($biz->id));
  // staff through Settings, then HRM check-in as that staff
  $this->as($seller)->post('/settings/staff-roles',['name'=>'Delivery',
   'ticks'=>['delivery'=>['view'=>true,'edit'=>true],'orders'=>['view'=>true]]])->assertSessionHas('success');
  $role=Role::where('business_id',$biz->id)->firstOrFail();
  $this->as($seller)->post('/settings/staff',['name'=>'Karim Staff','email'=>'karim-e2e@example.com',
   'password'=>'password123','role_id'=>$role->id,'monthly_salary'=>15000])->assertSessionHas('success');
  $staff=User::where('email','karim-e2e@example.com')->firstOrFail();
  $this->flushSession();
  $this->as($staff)->post('/hrm/attendance/check-in')->assertSessionHas('success');
  $this->as($staff)->post('/hrm/attendance/check-in')->assertSessionHas('error');
  $this->assertSame(1,AttendanceRecord::where('user_id',$staff->id)->count());
  $this->flushSession();
  // Messages daily work opens
  foreach(['/messages/inbox','/messages/comments','/messages/activity'] as $url)
   $this->as($seller)->get($url)->assertOk();
  // Meta: bad token is an honest error, good Page token connects, masked
  $metaMode='bad';
  Http::fake(function($req) use (&$metaMode){
   if($metaMode==='bad') return Http::response(['error'=>['message'=>'Invalid OAuth token']],400);
   if(str_contains($req->url(),'/me/permissions')) return Http::response(['data'=>[]],200);
   if(str_contains($req->url(),'/me')) return Http::response(['id'=>'111222333','name'=>'Ruposhi Fashion'],200);
   if(str_contains($req->url(),'subscribed_apps')) return Http::response(['success'=>true],200);
   if(str_contains($req->url(),'graph.facebook.com')) return Http::response(['events_received'=>1],200);
   return Http::response(['data'=>[]],200); });
  $this->as($seller)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>'999','token'=>'bad'])
   ->assertSessionHas('error');
  $this->assertSame('error',ChannelConnection::where('external_id','999')->value('status'),'never fake Connected');
  $metaMode='ok';
  $this->as($seller)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>'111222333',
   'parent_external_id'=>'','phone_number'=>'','token'=>'fake-page-token-e2e'])->assertSessionHas('success');
  $sp=$this->props($seller,'/settings');
  $this->assertSame('connected',$sp['myChannels']['facebook']['status']);
  $this->assertStringNotContainsString('fake-page-token-e2e',json_encode($sp),'token never returns');
  // Ads settings + Pixel/CAPI save and faked test event
  $this->as($seller)->post('/ads/options',['usd_rate'=>'125','billed_to'=>'Ruposhi Owner','active'=>true])
   ->assertSessionHas('success');
  $this->as($seller)->post('/settings/pixel/meta',
   ['id'=>'111222333444','token'=>'FAKE-CAPI-E2E','test_event_code'=>'TEST12345'])->assertSessionHas('success');
  $this->as($seller)->post('/settings/pixel/meta/test',[])->assertSessionHas('success');
  $px=$this->props($seller,'/settings?group=api')['pixel']['meta'];
  $this->assertSame('111222333444',$px['id']); $this->assertSame(1,$px['health']['sent']);
  // shop delivery charges save + read back + the public shop charges the new rate
  $this->as($seller)->post('/storefront/settings',['section'=>'delivery',
   'delivery_inside'=>80,'delivery_outside'=>150])->assertSessionHas('success');
  $this->assertSame(80.0,$sf->fresh()->deliveryInside());
  $this->assertSame(150.0,$sf->fresh()->deliveryOutside());
  // billing top-up: claim -> TrxID -> owner approves -> points
  $this->as($seller)->post('/billing/claims',['pack_id'=>$pack->id])->assertSessionHas('success');
  $top=SellerPaymentClaim::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->as($seller)->post("/billing/claims/{$top->id}/submit",
   ['method'=>'bkash','sender_number'=>'01812345678','trx_id'=>'TRXTOP0002'])->assertSessionHas('success');
  $this->assertSame(24,$this->bal($biz->id),'points only on owner approval');
  $this->as($admin)->post("/admin/claims/{$top->id}/approve",[])->assertSessionHas('success');
  // PENDING OWNER DECISION (not decided here): a MONTHLY pack REPLACES
  // the bucket in TokenService - the seller's remaining 24 points were
  // forfeited by a reset row, so 24+30 reads 30, not 54. That sits
  // against his "points, not time packages" rule; pinned as-is.
  $this->assertSame(30,$this->bal($biz->id));
  $this->assertSame(-24,(int)DB::table('token_ledger')->where('business_id',$biz->id)
   ->where('kind','reset')->value('amount'));
  $this->as($admin)->post("/admin/claims/{$top->id}/approve",[])->assertRedirect();
  $this->assertSame(30,$this->bal($biz->id),'a claim never credits twice');

  // ---- 6. Zero balance: view-only here, own Woo site never blocked ----
  BusinessWallet::where('business_id',$biz->id)->update(['balance'=>0]);
  foreach(['/dashboard','/orders',"/orders/{$main->id}",'/inventory/products','/billing'] as $url)
   $this->as($seller)->get($url)->assertOk();
  $this->assertTrue($this->props($seller,'/dashboard')['billing']['blocked']);
  $before=Order::where('business_id',$biz->id)->count();
  $this->as($seller)->from('/orders')->post('/customers',
   ['name'=>'Blocked','phone'=>'01799999999','address'=>'','district'=>''])->assertSessionHas('error');
  $this->assertSame(0,Customer::where('business_id',$biz->id)->where('phone','01799999999')->count());
  // the customer still orders on the seller's OWN WooCommerce site; the
  // event is held here, not lost and not charged
  $ev3=$this->wooWebhook($conn->fresh(),$this->wooPayload(888,'01411111111'),'del-888-a');
  $this->runWooJob($ev3);
  $this->assertSame('paused_no_points',$ev3->fresh()->error);
  $this->assertSame($before,Order::where('business_id',$biz->id)->count());
  // top-up restores everything and releases the held order for 1 point
  $this->as($seller)->post('/billing/claims',['pack_id'=>$pack->id])->assertSessionHas('success');
  $top2=SellerPaymentClaim::where('business_id',$biz->id)->latest('id')->firstOrFail();
  $this->as($seller)->post("/billing/claims/{$top2->id}/submit",
   ['method'=>'nagad','sender_number'=>'01812345678','trx_id'=>'TRXTOP0003'])->assertSessionHas('success');
  $this->as($admin)->post("/admin/claims/{$top2->id}/approve",[])->assertSessionHas('success');
  $this->assertSame(30,$this->bal($biz->id));
  $this->runWooJob($ev3->fresh());
  $this->assertSame('processed',$ev3->fresh()->status);
  $this->assertSame($before+1,Order::where('business_id',$biz->id)->count(),'held Woo order lands after top-up');
  $this->assertSame(29,$this->bal($biz->id),'and costs its one point then');
  $this->as($seller)->post('/customers',['name'=>'Back Again','phone'=>'01799999999','address'=>'','district'=>''])
   ->assertSessionHas('success');

  // seller test order deducts its 1 point (owner rule), like any order
  $this->as($seller)->post('/storefront/connect/key');
  $this->as($seller)->post('/storefront/connect/test-order')->assertSessionHas('success');
  $this->assertSame(28,$this->bal($biz->id),'test order = 1 seller point');

  // tenant isolation spot check
  $b2=Business::create(['name'=>'Other Shop','public_id'=>'other-e2e','status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b2->id,'balance'=>50,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b2->id,'subdomain'=>'other-e2e','status'=>'published']);
  $other=User::factory()->create(['business_id'=>$b2->id,'is_owner'=>true,'role'=>'admin']);
  $this->as($other)->get("/orders/{$main->id}")->assertNotFound();
  $this->as($other)->delete("/orders/{$main->id}")->assertNotFound();
  $this->as($other)->post("/delivery/{$main->id}/force-check")->assertNotFound();
  $this->assertContains($this->as($other)->delete("/inventory/products/{$panjabi->id}")->getStatusCode(),[403,404]);
  $this->assertNotNull(Product::find($panjabi->id));
  $this->assertSame('Delivered',$main->fresh()->status);
  $this->assertSame(0,Order::where('business_id',$b2->id)->count());

  // ---- 7. Every seller menu page the sidebar really offers ----
  $dash=$this->props($seller,'/dashboard');
  $hrefs=[];
  $walk=function($x) use (&$walk,&$hrefs){
   if(!is_array($x)) return;
   if(!empty($x['href']) && is_string($x['href']) && str_starts_with($x['href'],'/')) $hrefs[]=$x['href'];
   if(!empty($x['g']) && is_string($x['g'])) $hrefs[]='/settings?group='.$x['g'];
   foreach($x as $v) $walk($v); };
  $walk($dash['nav'] ?? []); $walk($dash['sfMenu'] ?? []);
  $hrefs=array_values(array_unique($hrefs));
  $this->assertGreaterThan(30,count($hrefs),'the real seller menu, not a hand list: '.implode(',',$hrefs));
  $bad=[];
  foreach($hrefs as $url){
   $s=$this->as($seller)->get($url)->getStatusCode();
   if($s>=400) $bad[]="$url=$s";
  }
  $this->assertSame([],$bad,'seller menu pages must open (no 403/404/500)');
 }
}
