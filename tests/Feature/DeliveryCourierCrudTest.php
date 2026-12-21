<?php
namespace Tests\Feature;
use App\Models\{Business,Role,BusinessWallet,CourierAssignmentRule,CourierMethod,CourierPayment,CourierPickupStore,CourierSettlementAllocation,Order,Product,Storefront,User};
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

/**
 * Delivery / Courier full gate 2026-12-20. The EXISTING backend only
 * (DeliveryController, CourierSettingsController, CourierLedgerController,
 * BookingService, SettlementService, SuccessRateService fraud checker,
 * drivers, webhooks) with the redesign design's exact payloads.
 * Courier APIs are the app's own MockDriver or Http::fake - no real
 * courier is ever called, no real parcel exists.
 */
class DeliveryCourierCrudTest extends TestCase {
 use RefreshDatabase;
 private int $seq=0;
 protected function setUp(): void { parent::setUp(); $this->withoutVite(); config(['couriers.mock'=>true]); Http::preventStrayRequests(); }
 private function shop(int $bal=500): array {
  $b=Business::create(['name'=>'Del '.uniqid(),'public_id'=>'del-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>$bal,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'del-'.uniqid(),'status'=>'published']);
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  Product::create(['business_id'=>$b->id,'name'=>'Panjabi','sku'=>'P-'.uniqid(),'price'=>1450,'cost'=>700,'stock_qty'=>50,'is_active'=>true]);
  return [$b,$u];
 }
 private function order(int $biz,array $o=[]): Order {
  $this->seq++;
  $order=Order::create(array_merge(['business_id'=>$biz,'invoice_no'=>'DL'.(7000+$this->seq),'customer_name'=>'Rahim '.$this->seq,
   'customer_phone'=>'017111111'.str_pad((string)$this->seq,2,'0',STR_PAD_LEFT),'customer_address'=>'House 5, Mirpur','district'=>'Dhaka','area'=>'Mirpur',
   'status'=>'Processing','source'=>'FB','subtotal'=>1450,'discount'=>0,'delivery_charge'=>60,'advance'=>0,'grand_total'=>1510,'approved_at'=>now()],$o));
  $order->items()->create(['name'=>'Panjabi','sku'=>'P-1','qty'=>1,'price'=>1450,'cost'=>700]);
  return $order;
 }
 private function method(int $biz,string $type='STEADFAST',array $o=[]): CourierMethod {
  return CourierMethod::create(array_merge(['business_id'=>$biz,'name'=>CourierMethod::LABELS[$type]??$type,'courier_type'=>$type,
   'charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'is_active'=>true,'credentials'=>['api_key'=>'k1','api_secret'=>'s1']],$o));
 }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }

 public function test_every_design_logo_path_serves_a_real_logo(): void {
  // Every /images/courier/*.webp the JSX references (Paperfly/eCourier
  // joined the design lists too - deliveryHelpers.js, Orders/Show.jsx).
  $jsx=collect(glob(resource_path('js/**/*.jsx')))->merge(glob(resource_path('js/**/*.js')))
   ->merge(glob(resource_path('js/*/*.jsx')))->merge(glob(resource_path('js/*/*/*.jsx')))->merge(glob(resource_path('js/*/*/*.js')));
  $refs=[];
  foreach($jsx as $f) if(preg_match_all('#/images/courier/([a-z]+)\.webp#',file_get_contents($f),$m)) $refs=array_merge($refs,$m[1]);
  $refs=array_values(array_unique($refs)); sort($refs);
  $this->assertSame(['carrybee','ecourier','paperfly','pathao','redx','steadfast'],$refs);
  foreach($refs as $name){
   $this->assertFileExists(public_path("images/courier/{$name}.svg"));
   $r=$this->get("/images/courier/{$name}.webp");
   $r->assertOk(); $this->assertStringContainsString('image/svg+xml',(string)$r->headers->get('Content-Type'));
   $this->assertGreaterThan(300,filesize(public_path("images/courier/{$name}.svg")));
  }
  $this->get('/images/courier/unknown.webp')->assertNotFound();
 }

 public function test_courier_connect_crud_duplicate_default_rules_delete(): void {
  [$b,$u]=$this->shop();
  // RedX appears in the redesign design, but the owner ordered it OUT
  // of the implemented list (2026-12-08, CourierDiscoveryTest) - that
  // decision stands until he changes it, so the server refuses it.
  $this->actingAs($u)->post('/settings/couriers',['name'=>'RedX','courier_type'=>'REDX','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>130,
   'default_shipping_note'=>null,'sandbox'=>false,'credentials'=>['access_token'=>'tok-1','pickup_store'=>'99']])->assertSessionHasErrors('courier_type');
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Carrybee','courier_type'=>'CARRYBEE','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>130,
   'default_shipping_note'=>null,'sandbox'=>false,'credentials'=>['client_id'=>'c','client_secret'=>'s','client_context'=>'x']])->assertSessionHas('success');
  $redx=CourierMethod::where('courier_type','CARRYBEE')->firstOrFail();
  // duplicate live connection refused server-side too
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Carrybee 2','courier_type'=>'CARRYBEE','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>130,
   'credentials'=>['client_id'=>'c2','client_secret'=>'s2','client_context'=>'x2']])->assertSessionHas('error');
  $this->assertSame(1,CourierMethod::where('courier_type','CARRYBEE')->count());
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,
   'default_shipping_note'=>'Call first','sandbox'=>false,'credentials'=>['api_key'=>'k1','api_secret'=>'s1']])->assertSessionHas('success');
  $sf=CourierMethod::where('courier_type','STEADFAST')->firstOrFail();
  // edit charges, blank secrets keep the saved ones
  $this->actingAs($u)->patch("/settings/couriers/{$sf->id}",['name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>70,'charge_outside_dhaka'=>140,
   'default_shipping_note'=>'Call first','sandbox'=>false,'credentials'=>['api_key'=>'','api_secret'=>'']])->assertSessionHas('success');
  $sf->refresh(); $this->assertEquals(70,(float)$sf->charge_inside_dhaka); $this->assertSame('k1',$sf->credentials['api_key']);
  $this->actingAs($u)->post("/settings/couriers/{$sf->id}/test")->assertSessionHas('success');
  $this->actingAs($u)->post("/settings/couriers/{$sf->id}/default")->assertSessionHas('success');
  $this->actingAs($u)->post("/settings/couriers/{$redx->id}/preferred")->assertSessionHas('success');
  $this->assertTrue($sf->fresh()->is_default); $this->assertTrue($redx->fresh()->is_preferred);
  // rules: dead rule refused, other shop's product 404, real rule fires in suggestion
  [$b2,$u2]=$this->shop(); $p2=Product::where('business_id',$b2->id)->first();
  $this->actingAs($u)->post('/settings/courier-rules',['scope'=>'district','product_id'=>null,'category'=>null,'district'=>'','area'=>null,'courier_method_id'=>$sf->id,'priority'=>10])->assertSessionHas('error');
  $this->actingAs($u)->post('/settings/courier-rules',['scope'=>'product','product_id'=>$p2->id,'courier_method_id'=>$sf->id,'priority'=>10])->assertNotFound();
  $this->actingAs($u)->post('/settings/courier-rules',['scope'=>'district','district'=>'Chattogram','courier_method_id'=>$redx->id,'priority'=>5])->assertSessionHas('success');
  $o=$this->order($b->id,['district'=>'Chattogram']);
  $ready=$this->props($u,'/delivery/ready')['orders'];
  $this->assertSame($redx->id,collect($ready)->firstWhere('id',$o->id)['suggested_method_id']);
  $rule=CourierAssignmentRule::first();
  $this->actingAs($u2)->delete("/settings/courier-rules/{$rule->id}")->assertNotFound();
  $this->actingAs($u)->delete("/settings/courier-rules/{$rule->id}")->assertSessionHas('success');
  // toggle off/on, delete guard with in-flight parcel, then delete
  $this->actingAs($u)->post("/settings/couriers/{$redx->id}/toggle")->assertSessionHas('success');
  $this->assertFalse($redx->fresh()->is_active);
  $this->actingAs($u)->post("/settings/couriers/{$redx->id}/toggle")->assertSessionHas('success');
  $o->update(['courier_method_id'=>$redx->id,'status'=>'Shipped','tracking_id'=>'RX1','booking_status'=>'booked']);
  $this->actingAs($u)->delete("/settings/couriers/{$redx->id}")->assertSessionHas('error');
  $o->update(['status'=>'Delivered','delivered_at'=>now()]);
  $this->actingAs($u)->delete("/settings/couriers/{$redx->id}")->assertSessionHas('success');
 }

 public function test_rejected_credentials_never_connect_or_switch_on(): void {
  config(['couriers.mock'=>false]);
  Http::fake(['*' => Http::response(['status'=>401],401)]);
  [$b,$u]=$this->shop();
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,
   'credentials'=>['api_key'=>'bad','api_secret'=>'bad']])->assertSessionHas('error');
  $this->assertSame(0,CourierMethod::count()); // no row at all
  $off=$this->method($b->id,'STEADFAST',['is_active'=>false]);
  $this->actingAs($u)->post("/settings/couriers/{$off->id}/toggle")->assertSessionHas('error');
  $this->actingAs($u)->post("/settings/couriers/{$off->id}/default")->assertSessionHas('error'); // was: switched on unproven
  $this->actingAs($u)->post("/settings/couriers/{$off->id}/preferred")->assertSessionHas('error');
  $this->assertFalse($off->fresh()->is_active);
 }

 public function test_send_modal_store_string_bulk_retry_change_cancel_force_check(): void {
  [$b,$u]=$this->shop();
  $pathao=$this->method($b->id,'PATHAO',['credentials'=>['client_id'=>'c','client_secret'=>'s','client_email'=>'a@b.c','password'=>'p']]);
  $this->actingAs($u)->post("/settings/couriers/{$pathao->id}/sync-stores")->assertSessionHas('success');
  $store=CourierPickupStore::where('courier_method_id',$pathao->id)->firstOrFail();
  $o=$this->order($b->id);
  // Design modal sends the courier-side store_id STRING, not our row id
  $this->actingAs($u)->post("/delivery/{$o->id}/send",['method_id'=>$pathao->id,'pickup_store_id'=>(string)$store->store_id,
   'tracking_id'=>null,'method_label'=>'Pathao','invoice'=>$o->invoice_no])->assertSessionHas('success');
  $o->refresh(); $this->assertSame('Shipped',$o->status); $this->assertSame($store->id,$o->pickup_store_id); $this->assertNotEmpty($o->tracking_id);
  $this->actingAs($u)->post("/delivery/{$o->id}/force-check")->assertSessionHas('success');
  // cancel a shipped booking: back to Ready queue, tracking cleared
  $this->actingAs($u)->post("/delivery/{$o->id}/cancel-booking")->assertSessionHas('success');
  $o->refresh(); $this->assertSame('Processing',$o->status); $this->assertNull($o->tracking_id);
  $this->actingAs($u)->post("/delivery/{$o->id}/cancel-booking")->assertSessionHas('error'); // nothing to cancel
  // delivered parcel booking can never be cancelled away
  $d=$this->order($b->id,['status'=>'Delivered','courier_method_id'=>$pathao->id,'tracking_id'=>'PT9','booking_status'=>'booked','delivered_at'=>now()]);
  $this->actingAs($u)->post("/delivery/{$d->id}/cancel-booking")->assertSessionHas('error');
  $this->assertSame('PT9',$d->fresh()->tracking_id);
  // change courier: active only
  $off=$this->method($b->id,'CARRYBEE',['is_active'=>false]);
  $this->actingAs($u)->post("/delivery/{$o->id}/change-courier",['method_id'=>$off->id])->assertSessionHas('error');
  $sf=$this->method($b->id);
  $this->actingAs($u)->post("/delivery/{$o->id}/change-courier",['method_id'=>$sf->id])->assertSessionHas('success');
  // bulk: one good, one not Processing is counted, manual CN send
  $o2=$this->order($b->id);
  $this->actingAs($u)->post('/delivery/send-bulk',['order_ids'=>[$o->id,$o2->id,$d->id],'method_id'=>$sf->id])->assertSessionHas('success');
  $this->assertSame('Shipped',$o->fresh()->status); $this->assertSame('Shipped',$o2->fresh()->status);
  // failure phone -> failed row with reason, retry after fixing phone
  $bad=$this->order($b->id,['customer_phone'=>'01711000000']);
  $this->actingAs($u)->post("/delivery/{$bad->id}/send",['method_id'=>$sf->id])->assertSessionHas('error');
  $this->assertSame('failed',$bad->fresh()->booking_status);
  $bad->update(['customer_phone'=>'01711222333']);
  $this->actingAs($u)->post("/delivery/{$bad->id}/retry")->assertSessionHas('success');
  $manual=$this->method($b->id,'OTHERS',['name'=>'Sundarban','credentials'=>[]]);
  $o3=$this->order($b->id);
  $this->actingAs($u)->post("/delivery/{$o3->id}/send",['method_id'=>$manual->id,'tracking_id'=>'SUN-123'])->assertSessionHas('success');
  $this->assertSame('SUN-123',$o3->fresh()->tracking_id);
  // parcels page + parcel edits + export + packing slip
  $p=$this->props($u,'/delivery/parcels?status=all');
  $this->assertNotEmpty($p['parcels']); $this->assertSame('PATHAO',collect($p['couriers'])->firstWhere('id',$pathao->id)['courier_type']);
  $this->actingAs($u)->patch("/delivery/parcels/{$o->id}",['call_slot'=>'1PM','call_status'=>'CONNECTED'])->assertSessionHas('success');
  $this->actingAs($u)->patch("/delivery/parcels/{$o->id}",['in_charge'=>'Karim'])->assertSessionHas('success');
  $this->actingAs($u)->patch("/delivery/parcels/{$o->id}",['claim_status'=>'Pending','claim_amount'=>500])->assertSessionHas('success');
  $this->assertSame('Karim',$o->fresh()->in_charge);
  $this->actingAs($u)->get('/delivery/entries/export')->assertOk()->assertSee($o->invoice_no);
  $this->actingAs($u)->get("/orders/{$o->id}/packing-slip")->assertOk();
  foreach(['/delivery/ready','/delivery/parcels','/delivery/scan','/delivery/ledger','/delivery/invoice','/reports/courier'] as $url)
   $this->actingAs($u)->get($url)->assertOk();
 }

 public function test_scan_console_and_hand_deliver_alias(): void {
  [$b,$u]=$this->shop(); $manual=$this->method($b->id,'OTHERS',['name'=>'Own Rider','credentials'=>[]]);
  $o=$this->order($b->id);
  $this->actingAs($u)->post("/delivery/{$o->id}/send",['method_id'=>$manual->id,'tracking_id'=>'OWN1'])->assertSessionHas('success');
  // Order Details hand-deliver sends type 'delivered' (was 422, silent)
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$o->invoice_no,'type'=>'delivered'])->assertOk()->assertJson(['ok'=>true]);
  $this->assertSame('Delivered',$o->fresh()->status);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$o->invoice_no,'type'=>'delivery'])->assertJson(['ok'=>false,'duplicate'=>true]);
  $o2=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>'OWN2','booking_status'=>'booked','shipped_at'=>now()]);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>'OWN2','type'=>'return','return_tag'=>'Customer Fraud'])->assertJson(['ok'=>true]);
  $this->assertSame('Returned',$o2->fresh()->status);
  $o3=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>'OWN3','booking_status'=>'booked','shipped_at'=>now()]);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>'OWN3','type'=>'rts'])->assertJson(['ok'=>true]);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>'NOPE','type'=>'shipping'])->assertJson(['ok'=>false]);
  $this->assertNotEmpty($this->props($u,'/delivery/scan')['todayEvents']);
 }

 public function test_fraud_checker_network_feeds_design_cards_per_seller_only(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $sf=$this->method($b->id); // mock fraud: 01712345678 => 80%, 40/10
  $this->method($b2->id,'PATHAO'); // other shop's courier must never answer here
  $o=$this->order($b->id,['status'=>'Pending','customer_phone'=>'01712345678']);
  // Recheck button on an unbooked order refreshes the real fraud checker
  $this->actingAs($u)->post("/delivery/{$o->id}/force-check")->assertSessionHas('success');
  $customer=$this->props($u,"/orders/{$o->id}")['customer'];
  $card=$customer['per_courier']['Steadfast'];
  $this->assertSame('network',$card['source']); $this->assertSame(80,$card['rate']);
  $this->assertSame(50,$card['total']); $this->assertSame(40,$card['success']); $this->assertSame(10,$card['cancelled']);
  $this->assertSame('shop',$customer['per_courier']['Pathao']['source']); // not connected here: no fallback
  $this->assertSame(80,$customer['rate']);
  // own history by booked connection even when renamed
  $sf->update(['name'=>'Sitara Express']);
  $old=$this->order($b->id,['status'=>'Delivered','customer_phone'=>'01899999999','courier_method_id'=>$sf->id,'delivery_method'=>'Sitara Express - Inside Dhaka','delivered_at'=>now()]);
  $o2=$this->order($b->id,['status'=>'Pending','customer_phone'=>'01899999999']);
  $c2=$this->props($u,"/orders/{$o2->id}")['customer']['per_courier']['Steadfast'];
  $this->assertSame(1,$c2['success']);
 }

 public function test_ledger_statement_payment_pull_dispute_money(): void {
  [$b,$u]=$this->shop(); $sf=$this->method($b->id);
  $d1=$this->order($b->id,['status'=>'Delivered','courier_method_id'=>$sf->id,'tracking_id'=>'S1','booking_status'=>'booked','delivered_at'=>now(),'grand_total'=>1510]);
  $d2=$this->order($b->id,['status'=>'Delivered','courier_method_id'=>$sf->id,'tracking_id'=>'S2','booking_status'=>'booked','delivered_at'=>now(),'grand_total'=>1000,'district'=>'Chattogram']);
  $hist=$this->order($b->id,['status'=>'Delivered','is_history'=>true,'grand_total'=>9999]); // history never in ledger
  $l=$this->props($u,'/delivery/ledger');
  $row=collect($l['rows'])->firstWhere('courier_type','STEADFAST');
  $this->assertEquals(2510,$row['collected']); $this->assertEquals(180,$row['charges']); $this->assertEquals(2330,$row['still']);
  $this->assertEquals(2510,$l['total']['collected']);
  // CSV preview + confirm (exact design flow), overpay capped server-side
  $csv="invoice,paid_amount\n{$d1->invoice_no},9999\nUNKNOWN,100\n";
  $file=UploadedFile::fake()->createWithContent('statement.csv',$csv);
  $this->actingAs($u)->post('/delivery/invoice/preview',['file'=>$file])->assertOk()->assertJson(['ok'=>true]);
  $this->actingAs($u)->post('/delivery/invoice/confirm',['lines'=>[['invoice'=>$d1->invoice_no,'paid_amount'=>9999]]])->assertSessionHas('success');
  $this->assertEquals(1450,(float)CourierSettlementAllocation::where('order_id',$d1->id)->sum('amount')); // 1510-60 cap
  $this->actingAs($u)->post('/delivery/invoice/confirm',['lines'=>[['invoice'=>'UNKNOWN','paid_amount'=>100]]])->assertSessionHas('error'); // no fake success
  // one-line payment propose + store
  $prop=$this->actingAs($u)->postJson('/delivery/payments/propose',['method_id'=>$sf->id,'amount'=>880])->assertOk()->json();
  $this->assertSame($d2->id,$prop['allocations'][0]['order_id']);
  $this->actingAs($u)->post('/delivery/payments',['method_id'=>$sf->id,'amount'=>880,'date'=>'2026-12-20','reference'=>'BK1','deposit_account'=>null,'allocations'=>$prop['allocations']])->assertSessionHas('success');
  $this->assertEquals(0,$this->props($u,'/delivery/ledger')['total']['still']);
  $alloc=CourierSettlementAllocation::where('order_id',$d2->id)->first();
  [$b2,$u2]=$this->shop();
  $this->actingAs($u2)->post("/delivery/allocations/{$alloc->id}/dispute")->assertNotFound();
  $this->actingAs($u)->post("/delivery/allocations/{$alloc->id}/dispute")->assertSessionHas('success');
  // Steadfast API pull (mock driver) settles a fresh delivered parcel; manual refused
  $d3=$this->order($b->id,['status'=>'Delivered','courier_method_id'=>$sf->id,'tracking_id'=>'S3','booking_status'=>'booked','delivered_at'=>now()]);
  $this->actingAs($u)->post('/delivery/pull',['method_id'=>$sf->id])->assertSessionHas('success');
  $this->assertGreaterThan(0,(float)CourierSettlementAllocation::where('order_id',$d3->id)->sum('amount'));
  $manual=$this->method($b->id,'OTHERS',['name'=>'Own','credentials'=>[]]);
  $this->actingAs($u)->post('/delivery/pull',['method_id'=>$manual->id])->assertSessionHas('error');
  $this->assertNotEmpty($this->props($u,'/delivery/invoice')['history']);
  // report: only active connected, real courier name
  $rep=$this->props($u,'/reports/courier');
  $this->assertNotEmpty($rep['connectedCouriers']);
  $this->assertSame('Steadfast',collect($rep['rows'])->first()['courier']);
 }

 public function test_webhook_status_sync_and_tenant_isolation(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $sf=$this->method($b->id,'STEADFAST',['credentials'=>['api_key'=>'k','api_secret'=>'s','webhook_token'=>'wtok']]);
  $o=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$sf->id,'tracking_id'=>'CN77','consignment_id'=>'CN77','booking_status'=>'booked','shipped_at'=>now()]);
  // wrong token cannot move it; right token delivers (existing webhook)
  $body=json_encode(['notification_type'=>'delivery_status','consignment_id'=>'CN77','status'=>'delivered','invoice'=>$o->invoice_no]);
  $this->call('POST',"/api/webhooks/steadfast/dm/{$sf->id}",[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer wrong','HTTP_X_SIGNATURE'=>'x'],$body)->assertUnauthorized();
  $this->assertSame('Shipped',$o->fresh()->status);
  $this->call('POST',"/api/webhooks/steadfast/dm/{$sf->id}",[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_AUTHORIZATION'=>'Bearer wtok','HTTP_X_SIGNATURE'=>hash_hmac('sha256',$body,'wtok')],$body)->assertOk();
  $this->assertSame('Delivered',$o->fresh()->status);
  // isolation: every write on another shop's order/courier 404s
  foreach(["/delivery/{$o->id}/send","/delivery/{$o->id}/retry","/delivery/{$o->id}/force-check","/delivery/{$o->id}/cancel-booking"] as $url)
   $this->actingAs($u2)->post($url,['method_id'=>$sf->id])->assertNotFound();
  $this->actingAs($u2)->patch("/delivery/parcels/{$o->id}",['in_charge'=>'X'])->assertNotFound();
  $this->actingAs($u2)->patch("/settings/couriers/{$sf->id}",['name'=>'X'])->assertNotFound();
  $this->actingAs($u2)->delete("/settings/couriers/{$sf->id}")->assertNotFound();
  $this->assertCount(0,$this->props($u2,'/delivery/parcels?status=all')['parcels']);
 }

 public function test_admin_own_shop_view_as_zero_balance_and_staff(): void {
  $admin=User::factory()->platformAdmin()->create(); $own=ShopContext::adminShopId();
  foreach(['/delivery/ready','/delivery/parcels','/delivery/scan','/delivery/ledger','/delivery/invoice','/reports/courier'] as $url)
   $this->actingAs($admin)->get($url)->assertOk();
  $this->actingAs($admin)->post('/settings/couriers',['name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,
   'credentials'=>['api_key'=>'k','api_secret'=>'s']])->assertSessionHas('success');
  $sf=CourierMethod::where('business_id',$own)->where('courier_type','STEADFAST')->firstOrFail();
  $o=$this->order($own);
  $this->actingAs($admin)->post("/delivery/{$o->id}/send",['method_id'=>$sf->id])->assertSessionHas('success');
  $this->assertSame('Shipped',$o->fresh()->status);
  // view-as: full power in the seller shop
  [$b,$u]=$this->shop(); $sellerSf=$this->method($b->id); $so=$this->order($b->id);
  $this->actingAs($admin)->post(route('platform.viewAs.enter',$b))->assertRedirect('/dashboard');
  $this->actingAs($admin)->post("/delivery/{$so->id}/send",['method_id'=>$sellerSf->id])->assertSessionHas('success');
  $this->actingAs($admin)->get('/delivery/ledger')->assertOk();
  // staff can do daily delivery work
  $role=Role::create(['business_id'=>$b->id,'name'=>'Delivery staff','permissions'=>['dashboard'=>['view'=>true],'delivery'=>['view'=>true,'edit'=>true],'orders'=>['view'=>true,'edit'=>true]]]);
  $staff=User::factory()->create(['business_id'=>$b->id,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true]);
  $o2=$this->order($b->id);
  $this->actingAs($staff)->get('/delivery/ready')->assertOk();
  $this->actingAs($staff)->post("/delivery/{$o2->id}/send",['method_id'=>$sellerSf->id])->assertSessionHas('success');
  // zero balance: views open, existing order still ships via redesign
  // modal route, new courier connection blocked
  BusinessWallet::where('business_id',$b->id)->update(['balance'=>0]);
  $o3=$this->order($b->id);
  $this->actingAs($u)->get('/delivery/ready')->assertOk();
  $this->actingAs($u)->post("/delivery/{$o3->id}/send",['method_id'=>$sellerSf->id])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Pathao','courier_type'=>'PATHAO','credentials'=>['client_id'=>'c']])->assertSessionHas('error');
  $this->assertSame(0,CourierMethod::where('business_id',$b->id)->where('courier_type','PATHAO')->count());
  // delivery method name list (Order Details add-method) per shop
  BusinessWallet::where('business_id',$b->id)->update(['balance'=>50]);
  $this->actingAs($u)->post('/settings/courier-methods',['name'=>'Own Rider - Inside Dhaka'])->assertSessionHas('success');
 }
}
