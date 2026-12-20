<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,CourierMethod,Order,Product,Storefront,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Browser QA 2026-12-20, delivery round. Exact redesign payloads:
 *  (1) Order Details "Mark Hand Delivered" = fetch POST /delivery/scan
 *      {code: order.invoice, type:'delivered'} with the CSRF token read
 *      from meta[name="csrf-token"] (Show.jsx handleHandDeliver).
 *  (2) Courier Management default view (Parcels.jsx: status prop
 *      defaults 'all', rows re-filtered client-side by
 *      resolveEffectiveParcelStatus against the active pill).
 *  (3) SendCourierModal reads order.address on the Ready to Ship row.
 *  (4) Parcels header KPIs / sub-status pills are counted client-side
 *      from the parcels prop (liveCounts) plus the server counts prop.
 */
class QaDeliveryFixTest extends TestCase {
 use RefreshDatabase;
 private int $seq=0;
 protected function setUp(): void { parent::setUp(); $this->withoutVite(); config(['couriers.mock'=>true]); Http::preventStrayRequests(); }
 private function shop(): array {
  $b=Business::create(['name'=>'QA '.uniqid(),'public_id'=>'qa-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>500,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'qa-'.uniqid(),'status'=>'published']);
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  $p=Product::create(['business_id'=>$b->id,'name'=>'Panjabi','sku'=>'P-'.uniqid(),'price'=>1450,'cost'=>700,'stock_qty'=>50,'is_active'=>true]);
  return [$b,$u,$p];
 }
 private function order(int $biz,array $o=[],?Product $p=null): Order {
  $this->seq++;
  $order=Order::create(array_merge(['business_id'=>$biz,'invoice_no'=>'QA'.(7000+$this->seq),'customer_name'=>'Rahim '.$this->seq,
   'customer_phone'=>'017111111'.str_pad((string)$this->seq,2,'0',STR_PAD_LEFT),'customer_address'=>'House 5, Road 2, Mirpur','district'=>'Dhaka','area'=>'Mirpur',
   'status'=>'Processing','source'=>'FB','subtotal'=>1450,'discount'=>0,'delivery_charge'=>60,'advance'=>0,'grand_total'=>1510,'approved_at'=>now()],$o));
  $order->items()->create(['product_id'=>$p?->id,'name'=>'Panjabi','sku'=>'P-1','qty'=>1,'price'=>1450,'cost'=>700]);
  return $order;
 }
 private function method(int $biz,string $type='OTHERS',array $o=[]): CourierMethod {
  return CourierMethod::create(array_merge(['business_id'=>$biz,'name'=>'Own Rider','courier_type'=>$type,
   'charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'is_active'=>true,'credentials'=>[]],$o));
 }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 /** The design helper's verdict (deliveryHelpers.resolveEffectiveParcelStatus), pill names only. */
 private function effective(array $p): string {
  $c=strtolower(trim((string)($p['courier_status']??''))); $s=trim((string)($p['status']??''));
  if (in_array($c,['delivered','parcel delivered'],true)) return 'Delivered';
  if (in_array($c,['returned','returned to merchant'],true)) return 'Returned';
  if (in_array($c,['return pending','partial return','return initiated'],true)) return 'Return Pending';
  if (str_contains($c,'lost')||str_contains($c,'damage')) return 'Damage & Lost';
  if (in_array(strtolower($s),['returned','delivered','cancelled'],true)) return $s;
  return trim((string)($p['courier_status']??'')) ?: ($s ?: 'In Transit');
 }

 public function test_hand_delivered_button_works_in_a_real_browser(): void {
  [$b,$u,$p]=$this->shop();
  $o=$this->order($b->id,[],$p); // Processing, no courier: hand delivery
  // The button is offered, and the page carries the CSRF token the
  // design's fetch() reads - without the meta every fetch POST in the
  // app sent X-CSRF-TOKEN: '' and died 419, swallowed by the catch.
  $page=$this->actingAs($u)->get("/orders/{$o->id}")->assertOk();
  $this->assertTrue($page->viewData('page')['props']['deliverableByHand']);
  $this->assertSame(1,preg_match('/<meta name="csrf-token" content="[^"]+">/',$page->getContent()),'csrf-token meta the design fetch() reads');
  // Exact design payload.
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$o->invoice_no,'type'=>'delivered'])
   ->assertOk()->assertJson(['ok'=>true,'status'=>'Delivered']);
  $o->refresh();
  $this->assertSame('Delivered',$o->status); $this->assertNotNull($o->delivered_at);
  $this->assertSame(49,(int)$p->fresh()->stock_qty,'direct hand delivery consumes stock exactly once');
  $this->assertSame(500,(int)BusinessWallet::where('business_id',$b->id)->value('balance'),'no point charged or refunded here');
  $this->assertEquals(1510,(float)$o->grand_total);
  // Repeat click: duplicate, stock does not move again.
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$o->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>false,'duplicate'=>true]);
  $this->assertSame(49,(int)$p->fresh()->stock_qty);
  $this->assertFalse($this->props($u,"/orders/{$o->id}")['deliverableByHand'],'button leaves a delivered order');
 }

 public function test_hand_deliver_guards_stay_intact(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  // Pending is not approved yet: no button, endpoint refuses.
  $pending=$this->order($b->id,['status'=>'Pending','approved_at'=>null]);
  $this->assertFalse($this->props($u,"/orders/{$pending->id}")['deliverableByHand']);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$pending->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>false]);
  $this->assertSame('Pending',$pending->fresh()->status);
  // The scan console ('delivery') still needs a shipped parcel.
  $proc=$this->order($b->id);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$proc->invoice_no,'type'=>'delivery'])->assertJson(['ok'=>false]);
  $this->assertSame('Processing',$proc->fresh()->status);
  // Tenant isolation: another shop cannot hand-deliver this invoice.
  $this->actingAs($u2)->postJson('/delivery/scan',['code'=>$proc->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>false]);
  $this->assertSame('Processing',$proc->fresh()->status);
  // A real API courier confirms delivery itself, never by hand.
  config(['couriers.mock'=>false]);
  $api=$this->method($b->id,'STEADFAST',['name'=>'Steadfast','credentials'=>['api_key'=>'k','api_secret'=>'s']]);
  $shipped=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$api->id,'tracking_id'=>'SF1','booking_status'=>'booked','courier_status'=>'Booked','shipped_at'=>now()]);
  $this->assertFalse($this->props($u,"/orders/{$shipped->id}")['deliverableByHand']);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$shipped->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>false]);
  $this->assertSame('Shipped',$shipped->fresh()->status);
  // Manual courier, shipped: hand delivery still works.
  $manual=$this->method($b->id);
  $m=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>'OWN1','booking_status'=>'booked','courier_status'=>'Booked','shipped_at'=>now()]);
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$m->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>true]);
  $this->assertSame('Delivered',$m->fresh()->status);
 }

 public function test_parcels_default_view_shows_the_parcel_and_header_counts_agree(): void {
  [$b,$u]=$this->shop(); $manual=$this->method($b->id);
  // Exactly what BookingService writes on a booking: Shipped + 'Booked'.
  $booked=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>'OWN1','booking_status'=>'booked','courier_status'=>'Booked','shipped_at'=>now()]);
  $delivered=$this->order($b->id,['status'=>'Delivered','courier_method_id'=>$manual->id,'tracking_id'=>'OWN2','booking_status'=>'booked','courier_status'=>'Delivered','shipped_at'=>now()->subDay(),'delivered_at'=>now()]);
  $returned=$this->order($b->id,['status'=>'Returned','courier_method_id'=>$manual->id,'tracking_id'=>'OWN3','booking_status'=>'booked','courier_status'=>'Returned','shipped_at'=>now()->subDays(2),'returned_at'=>now()]);

  // Default view, no query: was "Showing 0 of 1" - backend defaulted
  // to the 'In Transit' pill, returned the Shipped parcel labelled
  // 'Booked', and the design's own filter then hid it; the header KPIs
  // (counted from that filtered prop) all read 0.
  $p=$this->props($u,'/delivery/parcels');
  $this->assertSame('all',$p['status']);
  $this->assertCount(3,$p['parcels']);
  $eff=collect($p['parcels'])->mapWithKeys(fn($r)=>[$r['id']=>$this->effective($r)]);
  $this->assertSame('In Transit',$eff[$booked->id]);
  $this->assertSame('Delivered',$eff[$delivered->id]);
  $this->assertSame('Returned',$eff[$returned->id]);
  // Header: server sub-status counts, all pills the design draws.
  foreach (['All Parcels'=>3,'In Transit'=>1,'Assigned for Delivery'=>0,'Delivered'=>1,'Cancelled'=>0,'Pending Entry'=>0,'Return Pending'=>0,'Returned'=>1,'Damage & Lost'=>0] as $k=>$v)
   $this->assertSame($v,$p['counts'][$k]??null,"counts.{$k}");
  // Raw courier word is not lost.
  $this->assertSame('Booked',collect($p['parcels'])->firstWhere('id',$booked->id)['courier_status_raw']);

  // Every pill the design can click: rows returned must survive the
  // design's client-side re-filter (shown == returned, never 0 of N).
  $noCn=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>null,'booking_status'=>'booked','courier_status'=>null,'shipped_at'=>now()]);
  $retPend=$this->order($b->id,['status'=>'Shipped','courier_method_id'=>$manual->id,'tracking_id'=>'OWN4','booking_status'=>'booked','courier_status'=>'Booked','return_tag'=>'Customer Fraud','shipped_at'=>now()]);
  foreach (['In Transit','Delivered','Returned','Pending Entry','Return Pending'] as $pill) {
   $r=$this->props($u,'/delivery/parcels?status='.urlencode($pill));
   $this->assertNotEmpty($r['parcels'],$pill);
   foreach ($r['parcels'] as $row) $this->assertSame($pill,$this->effective($row),"{$pill} row hidden by design filter");
  }
  $this->assertContains($noCn->id,collect($this->props($u,'/delivery/parcels?status='.urlencode('Pending Entry'))['parcels'])->pluck('id')->all());
  $this->assertContains($retPend->id,collect($this->props($u,'/delivery/parcels?status='.urlencode('Return Pending'))['parcels'])->pluck('id')->all());
 }

 public function test_courier_send_modal_gets_the_order_address(): void {
  [$b,$u]=$this->shop(); $this->method($b->id);
  $o=$this->order($b->id);
  // Ready to Ship row -> SendCourierModal order.address (was missing).
  $row=collect($this->props($u,'/delivery/ready')['orders'])->firstWhere('id',$o->id);
  $this->assertSame('House 5, Road 2, Mirpur, Dhaka',$row['address']??null);
  // Order list and details rows already carried it; keep them proven.
  $this->assertSame('House 5, Road 2, Mirpur',collect($this->props($u,'/orders')['rows'])->firstWhere('id',$o->id)['address']);
  $this->assertSame('House 5, Road 2, Mirpur',$this->props($u,"/orders/{$o->id}")['order']['address']);
 }

 public function test_orders_header_counts_and_sub_status_props(): void {
  [$b,$u]=$this->shop();
  $this->order($b->id,['status'=>'Pending','approved_at'=>null,'processing_status'=>'No Response']);
  $o=$this->order($b->id,['processing_status'=>'On Hold']);
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>now()]);
  $p=$this->props($u,'/orders');
  // Every tab ORDER_STATUS_TABS draws has a server count.
  foreach (['All'=>3,'Pending'=>1,'Processing'=>1,'Shipped'=>0,'Delivered'=>1,'Returned'=>0,'Cancelled'=>0,'Incomplete'=>0,'Pending Return'=>0,'Pending Cancel'=>0,'Lost'=>0,'Archived'=>0] as $k=>$v)
   $this->assertSame($v,$p['counts'][$k]??null,"counts.{$k}");
  $this->assertSame('On Hold',collect($p['rows'])->firstWhere('id',$o->id)['processing_status']);
  $show=$this->props($u,"/orders/{$o->id}");
  $this->assertSame('On Hold',$show['order']['processing_status']);
  $this->assertContains('On Hold',$show['processingStatuses']);
  $this->assertContains('On Hold',$show['changeStatusOptions']);
 }
}
