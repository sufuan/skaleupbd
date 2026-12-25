<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,CallLog,CourierMethod,Customer,FinanceAccount,FinanceCategory,Order,OrderSource,OrderStatusHistory,PointPack,Product,Role,Storefront,User};
use App\Services\FinanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reports full gate 2026-12-20. Every page in the design + routes
 * (P&L, Orders, Products, Couriers, Customers, Team, Calls, Limits,
 * CSV export, estimate toggle) with exact hand-computed numbers.
 * There is no inventory / purchase / sales page inside Reports in the
 * design or the routes - stock and purchase figures live in their own
 * modules (gated there), sales is the P&L / Order report here. No
 * custom date range, search or pagination exists in the design either:
 * the only filter is the today / 7d / month preset.
 * Time is frozen at 2026-12-20 10:00 Asia/Dhaka so every window and
 * boundary below is deterministic.
 */
class ReportsCrudTest extends TestCase {
 use RefreshDatabase;
 private int $seq=0;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  $this->travelTo(Carbon::parse('2026-12-20 10:00','Asia/Dhaka'));
 }
 /** Dhaka wall time -> the UTC instant storage holds. */
 private function at(string $s): Carbon { return Carbon::parse($s,'Asia/Dhaka')->utc(); }
 private function shop(int $bal=500,array $features=[]): array {
  $b=Business::create(['name'=>'Rep '.uniqid(),'public_id'=>'rep-'.uniqid(),'status'=>'approved']);
  $pack=$features ? PointPack::create(['name'=>'P '.uniqid(),'price_bdt'=>2500,'credits'=>2000,'validity_type'=>'monthly','is_active'=>true,'features'=>$features]) : null;
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>$bal,'first_purchase_at'=>now(),'pack_id'=>$pack?->id,
   'pack_snapshot'=>$features ? ['features'=>$features] : null]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'rep-'.uniqid(),'status'=>'published']);
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  return [$b,$u];
 }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function order(int $biz,array $o=[],?array $items=null): Order {
  $this->seq++;
  $order=Order::create(array_merge(['business_id'=>$biz,'invoice_no'=>'RP'.(8000+$this->seq),'customer_name'=>'Buyer '.$this->seq,
   'customer_phone'=>'017111111'.str_pad((string)$this->seq,2,'0',STR_PAD_LEFT),'customer_address'=>'House 5, Mirpur','district'=>'Dhaka','area'=>'Mirpur',
   'status'=>'Pending','source'=>'FB','subtotal'=>1450,'discount'=>0,'delivery_charge'=>60,'advance'=>0,'grand_total'=>1510,
   'is_history'=>false,'created_at'=>$this->at('2026-12-10 12:00'),'updated_at'=>$this->at('2026-12-10 12:00')],$o));
  foreach($items ?? [['name'=>'Panjabi','sku'=>'P-1','qty'=>1,'price'=>1450,'cost'=>700]] as $i) $order->items()->create($i);
  return $order;
 }
 private function row(array $rows,string $key,string $val): ?array { return collect($rows)->firstWhere($key,$val); }

 public function test_empty_shop_is_zeros_not_a_crash_and_bad_preset_falls_back(): void {
  [$b,$u]=$this->shop(500,['call_center']);
  $pl=$this->props($u,'/reports');
  $this->assertEquals(0,$pl['kpis']['sales']); $this->assertEquals(0,$pl['kpis']['profit']);
  $this->assertSame(0,$pl['kpis']['margin']); $this->assertEquals(0,$pl['kpis']['avg_profit']);
  $this->assertEquals(0,collect($pl['rows'])->sum(fn($r)=>($r['total']??false)?0:$r['amount']));
  $this->assertFalse($pl['estimate_enabled']); $this->assertNull($pl['estimate']);
  $o=$this->props($u,'/reports/order');
  $this->assertSame(['total'=>0,'delivered_pct'=>0,'returned_pct'=>0,'cancelled_pct'=>0],$o['kpis']); $this->assertSame([],$o['rows']);
  $this->assertSame([],$this->props($u,'/reports/product')['rows']);
  $c=$this->props($u,'/reports/courier'); $this->assertSame([],$c['rows']); $this->assertNull($c['best']); $this->assertSame([],$c['connectedCouriers']);
  $cu=$this->props($u,'/reports/customer');
  $this->assertSame(0,$cu['kpis']['total']); $this->assertSame(0,$cu['kpis']['new']); $this->assertSame(0,$cu['kpis']['repeat_pct']); $this->assertEquals(0,$cu['kpis']['avg_value']);
  $this->assertSame([],$this->props($u,'/reports/employee')['rows']);
  $ca=$this->props($u,'/reports/call');
  $this->assertSame(0,$ca['kpis']['total']); $this->assertSame(0,$ca['kpis']['answered_pct']); $this->assertSame('0:00',$ca['kpis']['avg']); $this->assertNull($ca['best_slot']);
  $this->actingAs($u)->get('/reports/limits')->assertOk();
  // junk / hostile presets never 500 and land on This month, labelled so
  foreach(['garbage','2026-13-45','<script>',''] as $p){
   $this->assertSame('month',$this->props($u,'/reports?preset='.urlencode($p))['preset'],$p);
   $this->actingAs($u)->get('/reports/order/export?preset='.urlencode($p))->assertOk();
  }
  $this->actingAs($u)->get('/reports/nope/export')->assertNotFound();
  auth()->logout(); $this->get('/reports')->assertRedirect();
 }

 public function test_pl_exact_money_product_report_agrees_wac_discount_history_and_touched_old_orders(): void {
  [$b,$u]=$this->shop();
  app(FinanceService::class)->ensureCategories($b->id);
  $cash=FinanceAccount::create(['business_id'=>$b->id,'name'=>'Cash','type'=>'cash','opening_balance'=>0]);
  $panjabi=Product::create(['business_id'=>$b->id,'name'=>'Panjabi','sku'=>'P-1','price'=>1450,'cost'=>700,'stock_qty'=>10,'is_active'=>true]);
  $shirt=Product::create(['business_id'=>$b->id,'name'=>'Shirt','sku'=>'S-1','price'=>500,'cost'=>300,'stock_qty'=>10,'is_active'=>true]);
  // A: item cost snapshot 0 (cost set after the order) - real WAC 700 must be used.
  // 2x1450 - 200 discount + 60 delivery = 2760
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-12-10 15:00'),'shipped_at'=>$this->at('2026-12-08 10:00'),
    'subtotal'=>2900,'discount'=>200,'delivery_charge'=>60,'grand_total'=>2760],
   [['product_id'=>$panjabi->id,'name'=>'Panjabi','sku'=>'P-1','qty'=>2,'price'=>1450,'cost'=>0]]);
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-12-12 15:00'),'shipped_at'=>$this->at('2026-12-10 10:00'),
    'subtotal'=>500,'delivery_charge'=>120,'grand_total'=>620],
   [['product_id'=>$shirt->id,'name'=>'Shirt','sku'=>'S-1','qty'=>1,'price'=>500,'cost'=>300]]);
  // delivered last month, merely touched (note edit) this month: in neither report
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-11-15 15:00'),'grand_total'=>9999,
   'created_at'=>$this->at('2026-11-10 12:00'),'updated_at'=>$this->at('2026-12-19 12:00')]);
  // imported Woo history inside the window: never post-connect money
  $this->order($b->id,['status'=>'Delivered','is_history'=>true,'delivered_at'=>$this->at('2026-12-10 15:00'),'grand_total'=>8888]);
  $this->order($b->id,['status'=>'Returned','returned_at'=>$this->at('2026-12-13 15:00'),'shipped_at'=>$this->at('2026-12-09 10:00'),'grand_total'=>1000]);
  $this->order($b->id,['status'=>'Processing','created_at'=>$this->at('2026-12-18 12:00')]); // 1510, cost 700, delivery 60
  $this->order($b->id,['status'=>'Shipped','shipped_at'=>$this->at('2026-11-29 10:00'),'created_at'=>$this->at('2026-11-28 12:00'),
    'subtotal'=>500,'delivery_charge'=>120,'grand_total'=>620],
   [['name'=>'Shirt','sku'=>'S-1','qty'=>1,'price'=>500,'cost'=>300]]); // still on the road
  $cat=fn($n)=>FinanceCategory::where('business_id',$b->id)->where('name',$n)->firstOrFail()->id;
  $fin=app(FinanceService::class);
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'out','type'=>'expense','amount'=>1000,'category_id'=>$cat('Ad'),'txn_date'=>'2026-12-05'],$u);
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'out','type'=>'expense','amount'=>300,'category_id'=>$cat('Packaging'),'txn_date'=>'2026-12-06'],$u);
  // a supplier payment filed under Ad is not a P&L expense at all - it must not
  // swallow the whole expense line into "Ad cost" either
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'out','type'=>'expense','amount'=>5000,'category_id'=>$cat('Ad'),'source'=>'purchase','txn_date'=>'2026-12-06'],$u);
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'in','type'=>'income','amount'=>500,'category_id'=>$cat('অন্য আয়'),'txn_date'=>'2026-12-07'],$u);
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'in','type'=>'income','amount'=>9999,'category_id'=>$cat('বিক্রি'),'txn_date'=>'2026-12-07'],$u);
  $fin->post($b->id,['account_id'=>$cash->id,'direction'=>'out','type'=>'expense','amount'=>777,'category_id'=>$cat('Ad'),'txn_date'=>'2026-11-20'],$u);

  $pl=$this->props($u,'/reports');
  // Step 2.2: all orders here are hand-delivered (courier_method_id = null), so courier & RTO cost = 0.
  // sales 3380 + other 500 - cost 1700 - courier 0 - RTO 0 - expenses 1300 = 880
  $this->assertEquals(3380,$pl['kpis']['sales']); $this->assertEquals(880,$pl['kpis']['profit']);
  $this->assertSame(26,$pl['kpis']['margin']); $this->assertEquals(440,$pl['kpis']['avg_profit']);
  $lines=collect($pl['rows'])->filter(fn($r)=>!($r['total']??false));
  $this->assertEquals(880,$lines->sum('amount')); // statement reconciles to the taka
  $this->assertEquals(-1000,$lines->firstWhere('label',__('Ad cost'))['amount']);
  $this->assertEquals(-300,$lines->firstWhere('label',__('Other expenses (rent, packaging, SMS)'))['amount']);
  $this->assertEquals(-1700,$lines->firstWhere('label',__('Product cost'))['amount']);
  $this->assertNull($lines->firstWhere('label',__('Return loss')));
  // same numbers on Finance (one figures() truth)
  $f=$this->props($u,'/finance?period=month')['figures'];
  $this->assertEquals(3380,$f['sales']); $this->assertEquals(1700,$f['productCost']); $this->assertEquals(880,$f['profit']);

  $pr=$this->props($u,'/reports/product');
  $p=$this->row($pr['rows'],'product','Panjabi'); $s=$this->row($pr['rows'],'product','Shirt');
  $this->assertSame(2,$p['qty']); $this->assertEquals(2700,$p['revenue']); // discount taken off, delivery never in
  $this->assertEquals(1300,$p['profit']); $this->assertSame(48,$p['margin']); // WAC, not 0-cost fantasy
  $this->assertEquals(500,$s['revenue']); $this->assertEquals(200,$s['profit']);
  $this->assertCount(2,$pr['rows']); // old touched + history + returned + in-flight all out
  // the bridge a seller can check: product revenue + delivery charged = P&L sales
  $this->assertEquals(3380,collect($pr['rows'])->sum('revenue')+180);
  $this->assertEquals(1500,collect($pr['rows'])->sum('profit'));
  $this->assertNull($pr['worst']); // nothing under 20% margin

  // estimate: toggle is a real write; 2 delivered / 1 returned = 66.7%,
  // in-flight NOW (incl. the November parcel still on the road) 750 + 200
  $this->actingAs($u)->post('/reports/pl/estimate',['enabled'=>true])->assertSessionHas('success');
  $e=$this->props($u,'/reports')['estimate'];
  $this->assertSame(66.7,(float)$e['delivery_rate']); $this->assertSame(2,$e['pending_orders']);
  $this->assertEquals(633.33,$e['expected_profit']);
  $this->assertEquals(880,$this->props($u,'/reports')['kpis']['profit']); // estimate never mixed in
  $this->actingAs($u)->post('/reports/pl/estimate',['enabled'=>'junk'])->assertSessionHasErrors('enabled');
  $this->actingAs($u)->post('/reports/pl/estimate',['enabled'=>false])->assertSessionHas('success');
  $this->assertNull($this->props($u,'/reports')['estimate']);
  // today window: nothing delivered today
  $this->assertEquals(0,$this->props($u,'/reports?preset=today')['kpis']['sales']);
 }

 public function test_order_sources_sum_to_total_dhaka_boundaries_and_presets(): void {
  [$b,$u]=$this->shop();
  foreach([['FB','Facebook'],['WEB','Website'],['UNKNOWN','Unknown']] as $i=>[$c,$l])
   OrderSource::create(['business_id'=>$b->id,'code'=>$c,'label'=>$l,'is_visible'=>true,'sort'=>$i]);
  $d=fn($s,$o=[])=>$this->order($b->id,array_merge(['created_at'=>$this->at($s),'updated_at'=>$this->at($s)],$o));
  $d('2026-12-10 12:00',['source'=>'FB','status'=>'Delivered','delivered_at'=>$this->at('2026-12-12 12:00'),'grand_total'=>1000]);
  $d('2026-12-10 13:00',['source'=>'fb','status'=>'Returned','grand_total'=>1000]); // same channel, other case
  $d('2026-12-19 12:00',['source'=>'FB','status'=>'Pending','grand_total'=>1000]);
  $d('2026-12-20 09:00',['source'=>'WEB','status'=>'Delivered','delivered_at'=>$this->at('2026-12-20 09:30'),'grand_total'=>500]);
  $d('2026-12-15 12:00',['source'=>'','status'=>'Cancelled','grand_total'=>1000]);
  $d('2026-12-01 00:30',['source'=>'WEB','status'=>'Pending']); // Nov 30 in UTC, Dec in Dhaka: in
  $d('2026-11-30 23:30',['source'=>'FB','status'=>'Delivered','grand_total'=>7777]); // out
  $d('2026-12-10 12:00',['source'=>'FB','status'=>'Delivered','is_history'=>true,'grand_total'=>8888]); // Woo history out
  $p=$this->props($u,'/reports/order');
  $this->assertSame(6,$p['kpis']['total']);
  $this->assertSame(33,$p['kpis']['delivered_pct']); $this->assertSame(17,$p['kpis']['returned_pct']); $this->assertSame(17,$p['kpis']['cancelled_pct']);
  $this->assertSame(6,collect($p['rows'])->sum('orders')); // sources can never pass the total
  $this->assertCount(3,$p['rows']);
  $fb=$this->row($p['rows'],'source','Facebook');
  $this->assertSame(3,$fb['orders']); $this->assertSame(33,$fb['delivered_pct']); $this->assertSame(33,$fb['returned_pct']);
  $this->assertEquals(1000,$fb['sales']); // delivered only, returned/pending are not sales
  $this->assertSame(1,$this->row($p['rows'],'source','Unknown')['orders']);
  $this->assertEquals(1500,collect($p['rows'])->sum('sales'));
  $this->assertSame(1,$this->props($u,'/reports/order?preset=today')['kpis']['total']);
  $this->assertSame(3,$this->props($u,'/reports/order?preset=7d')['kpis']['total']); // Dec 14-20 Dhaka
 }

 public function test_courier_one_row_per_brand_shipped_cohort_exact_counts_and_ledger_agrees(): void {
  [$b,$u]=$this->shop();
  $mk=fn($n,$t,$a=true)=>CourierMethod::create(['business_id'=>$b->id,'name'=>$n,'courier_type'=>$t,'charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'is_active'=>$a]);
  $pathao=$mk('My Pathao','PATHAO'); $pathaoOld=$mk('Pathao old','PATHAO',false); $sf=$mk('Steadfast','STEADFAST');
  $ship=function($o,$days=null) use ($b){
   $order=$this->order($b->id,array_merge(['shipped_at'=>$this->at('2026-12-05 10:00'),'created_at'=>$this->at('2026-12-04 12:00'),'updated_at'=>$this->at('2026-12-09 12:00')],$o));
   if($days!==null){
    OrderStatusHistory::create(['order_id'=>$order->id,'from_status'=>'Processing','to_status'=>'Shipped','created_at'=>$this->at('2026-12-05 10:00')]);
    OrderStatusHistory::create(['order_id'=>$order->id,'from_status'=>'Shipped','to_status'=>'Delivered','created_at'=>$this->at('2026-12-05 10:00')->addDays($days)]);
   }
   return $order;
  };
  $ship(['status'=>'Delivered','courier_method_id'=>$pathao->id,'delivered_at'=>$this->at('2026-12-07 10:00')],2);
  $ship(['status'=>'Delivered','courier_method_id'=>$pathao->id,'delivered_at'=>$this->at('2026-12-09 10:00')],4);
  $ship(['status'=>'Returned','courier_method_id'=>$pathaoOld->id,'returned_at'=>$this->at('2026-12-09 10:00')]);
  $ship(['status'=>'Shipped','delivery_method'=>'pathao - Inside Dhaka']); // by hand, same brand
  $ship(['status'=>'Delivered','courier_method_id'=>$sf->id,'delivered_at'=>$this->at('2026-12-07 10:00')]);
  $ship(['status'=>'Delivered','courier_method_id'=>$sf->id,'delivered_at'=>$this->at('2026-12-07 10:00')]);
  $ship(['status'=>'Returned','courier_method_id'=>$sf->id,'returned_at'=>$this->at('2026-12-09 10:00')]);
  $ship(['status'=>'Delivered','delivery_method'=>'E-Courier - Inside Dhaka','delivered_at'=>$this->at('2026-12-07 10:00')]);
  // last month's parcel, touched today: not this month's "sent"
  $this->order($b->id,['status'=>'Delivered','courier_method_id'=>$pathao->id,'shipped_at'=>$this->at('2026-11-10 10:00'),
   'delivered_at'=>$this->at('2026-11-12 10:00'),'created_at'=>$this->at('2026-11-09 12:00'),'updated_at'=>$this->at('2026-12-19 12:00')]);
  $ship(['status'=>'Delivered','courier_method_id'=>$pathao->id,'is_history'=>true,'delivered_at'=>$this->at('2026-12-07 10:00')]);
  $this->order($b->id,['status'=>'Processing','courier_method_id'=>$pathao->id]); // never sent
  $p=$this->props($u,'/reports/courier');
  $this->assertCount(3,$p['rows']); // Pathao once, not three times
  $pa=$this->row($p['rows'],'courier','Pathao');
  $this->assertSame(4,$pa['sent']); $this->assertSame(2,$pa['delivered']); $this->assertSame(1,$pa['returned']);
  $this->assertEquals(50,$pa['delivered_pct']); $this->assertEquals(25,$pa['return_pct']); $this->assertEquals(3.0,$pa['avg_days']);
  $s=$this->row($p['rows'],'courier','Steadfast');
  // the design rebuilds counts from the percentage: 67% of 3 would still
  // round right here, but 33% of 1000 loses 3 parcels - send it exact
  $this->assertEquals(66.6667,$s['delivered_pct']); $this->assertEquals(33.3333,$s['return_pct']);
  $this->assertSame(2,(int)round($s['sent']*$s['delivered_pct']/100));
  $this->assertNotNull($this->row($p['rows'],'courier','eCourier')); // real brand, not chopped to "E"
  $this->assertSame('Steadfast',$p['best']);
  $this->assertSame(['Pathao','Steadfast'],collect($p['connectedCouriers'])->pluck('label')->sort()->values()->all());
  // ledger (all-time money) counts the same real parcels: 2 this month + 1
  // last month on this method, imported history in neither place
  $led=$this->props($u,'/delivery/ledger');
  $this->assertSame(3,collect($led['rows'])->firstWhere('courier','My Pathao')['delivered']);
 }

 public function test_customer_new_repeat_possible_same_person_one_buyer(): void {
  [$b,$u]=$this->shop();
  Customer::create(['business_id'=>$b->id,'name'=>'Stale Row','phone'=>'01300000000']); // table rows are not buyers
  $o=fn($s,$x)=>$this->order($b->id,array_merge(['created_at'=>$this->at($s),'updated_at'=>$this->at($s)],$x));
  $o('2026-11-10 12:00',['customer_name'=>'Rahim','customer_phone'=>'01711111111','status'=>'Delivered','grand_total'=>700]);
  $o('2026-12-05 12:00',['customer_name'=>'Rahim','customer_phone'=>'01711111111','status'=>'Delivered','grand_total'=>1000]);
  $o('2026-12-06 12:00',['customer_name'=>'Rahim','customer_phone'=>'+8801711111111','status'=>'Delivered','grand_total'=>500]);
  $o('2026-12-07 12:00',['customer_name'=>'Karim','customer_phone'=>'01822222222','status'=>'Delivered','grand_total'=>800]);
  $o('2026-12-08 12:00',['customer_name'=>'Sumi','customer_phone'=>'01933333333','status'=>'Pending','grand_total'=>2000]);
  $o('2026-12-09 12:00',['customer_name'=>'Ghost','customer_phone'=>'01644444444','status'=>'Cancelled','grand_total'=>900]);
  $o('2026-12-09 12:00',['customer_name'=>'Woo Old','customer_phone'=>'01555555555','status'=>'Delivered','is_history'=>true,'grand_total'=>900]);
  $p=$this->props($u,'/reports/customer');
  $this->assertSame(3,$p['kpis']['total']);   // unique buyers in period, as the card says
  $this->assertSame(2,$p['kpis']['new']);     // Karim + Sumi; Rahim bought in November
  $this->assertSame(33,$p['kpis']['repeat_pct']); // 1 of 3 - new + repeat = total, always possible
  $this->assertEquals(766.67,$p['kpis']['avg_value']); // delivered 2300 / 3, pending 2000 never in
  $this->assertCount(3,$p['rows']);
  $r=$this->row($p['rows'],'name','Rahim');
  $this->assertSame(2,$r['orders']); $this->assertEquals(1500,$r['spent']); // 017.. and +88017.. one man
  $this->assertSame('Rahim',$p['rows'][0]['name']);
  $this->assertEquals(0,$this->row($p['rows'],'name','Sumi')['spent']);
 }

 public function test_team_processed_when_approved_not_when_touched_and_no_null_percent(): void {
  [$b,$u]=$this->shop();
  $staff=fn($n,$a=true)=>User::factory()->create(['business_id'=>$b->id,'name'=>$n,'role'=>'staff','staff_active'=>$a]);
  $ayesha=$staff('Ayesha'); $staff('Bilal'); $staff('Gone',false);
  $this->order($b->id,['status'=>'Delivered','processed_by'=>$ayesha->id,'approved_at'=>$this->at('2026-12-05 12:00'),'delivered_at'=>$this->at('2026-12-09 12:00')]);
  $this->order($b->id,['status'=>'Returned','processed_by'=>$ayesha->id,'approved_at'=>$this->at('2026-12-06 12:00'),'returned_at'=>$this->at('2026-12-10 12:00')]);
  // approved in November, courier webhook touched it yesterday
  $this->order($b->id,['status'=>'Delivered','processed_by'=>$ayesha->id,'approved_at'=>$this->at('2026-11-10 12:00'),
   'created_at'=>$this->at('2026-11-09 12:00'),'updated_at'=>$this->at('2026-12-19 12:00')]);
  $this->order($b->id,['status'=>'Delivered','processed_by'=>$ayesha->id,'approved_at'=>$this->at('2026-12-05 12:00'),'is_history'=>true]);
  $this->order($b->id,['status'=>'Delivered','processed_by'=>$u->id,'approved_at'=>$this->at('2026-12-05 12:00')]); // owner is not staff
  $p=$this->props($u,'/reports/employee');
  $this->assertCount(2,$p['rows']); // active staff only
  $a=$this->row($p['rows'],'name','Ayesha');
  $this->assertSame(2,$a['processed']); $this->assertSame(50,$a['delivered_pct']); $this->assertSame(50,$a['return_pct']);
  $bl=$this->row($p['rows'],'name','Bilal');
  $this->assertSame(0,$bl['processed']); $this->assertSame(0,$bl['delivered_pct']); $this->assertSame(0,$bl['return_pct']); // design prints it raw: "null%"
 }

 public function test_call_report_finished_only_distinct_orders_real_talk_time_and_pack_gate(): void {
  [$b,$u]=$this->shop(500,['call_center']);
  $o1=$this->order($b->id); $o2=$this->order($b->id); $o3=$this->order($b->id);
  $log=fn($x)=>CallLog::create(array_merge(['business_id'=>$b->id,'phone'=>'01711111111','source'=>'human','direction'=>'out',
   'state'=>'done','outcome'=>'verified','minutes'=>0,'duration_sec'=>0,'created_at'=>$this->at('2026-12-10 11:15')],$x));
  $log(['order_id'=>$o1->id,'duration_sec'=>120]);
  $log(['order_id'=>$o1->id,'duration_sec'=>60,'created_at'=>$this->at('2026-12-10 11:45')]); // same order again
  $log(['order_id'=>$o2->id,'minutes'=>2,'created_at'=>$this->at('2026-12-10 15:05')]); // manual log, minutes only
  $log(['order_id'=>$o3->id,'outcome'=>'no_answer','created_at'=>$this->at('2026-12-10 11:20')]);
  $log(['outcome'=>'failed']);
  $log(['order_id'=>$o3->id,'state'=>'ringing','outcome'=>'failed']); // still ringing is not a statistic
  $log(['order_id'=>$o1->id,'duration_sec'=>600,'created_at'=>$this->at('2026-11-10 11:15')]);
  $p=$this->props($u,'/reports/call');
  $this->assertSame(5,$p['kpis']['total']); $this->assertSame(60,$p['kpis']['answered_pct']);
  $this->assertSame(2,$p['kpis']['orders']); // distinct confirmed orders, conversion can not pass 100%
  $this->assertSame('1:40',$p['kpis']['avg']); // (120+60+120)/3 connected, unanswered never dilutes
  $this->assertSame('11:00–13:00',$p['best_slot']); // Dhaka clock
  // no call-center pack: page AND its CSV both shut
  [$b2,$u2]=$this->shop();
  CallLog::create(['business_id'=>$b2->id,'phone'=>'01711111111','state'=>'done','outcome'=>'verified','minutes'=>3,'created_at'=>$this->at('2026-12-10 11:15')]);
  $this->actingAs($u2)->get('/reports/call')->assertForbidden();
  $this->actingAs($u2)->get('/reports/call/export')->assertForbidden();
  $this->actingAs($u)->get('/reports/call/export')->assertOk();
 }

 public function test_csv_exports_every_key_exact_numbers_and_no_formula_injection(): void {
  [$b,$u]=$this->shop(500,['call_center']);
  OrderSource::create(['business_id'=>$b->id,'code'=>'FB','label'=>'Facebook','is_visible'=>true,'sort'=>0]);
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-12-10 15:00'),'shipped_at'=>$this->at('2026-12-08 10:00'),
    'delivery_method'=>'Pathao - Inside Dhaka','grand_total'=>1510,'customer_name'=>'Rahim','customer_phone'=>'01711111111'],
   [['name'=>'=2+5 Panjabi','sku'=>'P-1','qty'=>1,'price'=>1450,'cost'=>700]]);
  CallLog::create(['business_id'=>$b->id,'phone'=>'01711111111','state'=>'done','outcome'=>'verified','minutes'=>2,'created_at'=>$this->at('2026-12-10 11:15')]);
  $csv=function($key) use ($u){
   $r=$this->actingAs($u)->get("/reports/{$key}/export?preset=month")->assertOk();
   $this->assertStringContainsString('text/csv',$r->headers->get('Content-Type'));
   $this->assertStringContainsString("report-{$key}.csv",$r->headers->get('Content-Disposition'));
   return $r->getContent();
  };
  $this->assertStringContainsString('"1510"',$csv('pl'));
  $this->assertStringContainsString('"Facebook","1","100","0","1510"',$csv('order'));
  $this->assertStringContainsString('"Pathao","1"',$csv('courier'));
  $prod=$csv('product');
  $this->assertStringContainsString('"\'=2+5 Panjabi"',$prod); // a product name is never a spreadsheet formula
  $this->assertStringContainsString('"1450"',$prod);
  $this->assertStringContainsString('"Rahim","1","1510"',$csv('customer'));
  $this->assertStringContainsString('"1"',$csv('call'));
  $csv('employee');
  // preset is honoured: nothing happened today
  $this->assertStringNotContainsString('Facebook',$this->actingAs($u)->get('/reports/order/export?preset=today')->assertOk()->getContent());
 }

 public function test_tenant_isolation_staff_permissions_admin_own_shop_view_as_and_zero_balance(): void {
  [$b,$u]=$this->shop(500,['call_center']); [$b2,$u2]=$this->shop();
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-12-10 15:00'),'grand_total'=>1510,'customer_name'=>'Mine','customer_phone'=>'01711111111']);
  $this->order($b2->id,['status'=>'Delivered','delivered_at'=>$this->at('2026-12-10 15:00'),'grand_total'=>99999,'customer_name'=>'Theirs','customer_phone'=>'01822222222']);
  $this->assertEquals(1510,$this->props($u,'/reports')['kpis']['sales']);
  $this->assertSame(1,$this->props($u,'/reports/order')['kpis']['total']);
  $this->assertSame(['Mine'],collect($this->props($u,'/reports/customer')['rows'])->pluck('name')->all());
  $this->assertStringNotContainsString('99999',$this->actingAs($u)->get('/reports/pl/export')->assertOk()->getContent());
  // staff: view tick sees, export/edit ticks are their own gates
  $mk=function(array $rep) use ($b){
   $role=Role::create(['business_id'=>$b->id,'name'=>'R '.uniqid(),'permissions'=>[
    'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
    'reports'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$rep)]]);
   return User::factory()->create(['business_id'=>$b->id,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true]);
  };
  $viewer=$mk(['view'=>true]);
  $this->actingAs($viewer)->get('/reports')->assertOk();
  $this->actingAs($viewer)->get('/reports/pl/export')->assertForbidden();
  $this->actingAs($viewer)->post('/reports/pl/estimate',['enabled'=>true])->assertForbidden();
  $this->actingAs($mk([]))->get('/reports')->assertForbidden();
  // platform admin: own shop direct (call report too), then view-as full power
  $admin=User::factory()->create(['is_platform_admin'=>true,'business_id'=>null]);
  foreach(['/reports','/reports/order','/reports/product','/reports/courier','/reports/customer','/reports/employee','/reports/call','/reports/limits'] as $url)
   $this->actingAs($admin)->get($url)->assertOk();
  BusinessWallet::where('business_id',$b->id)->update(['balance'=>0]);
  $s=[\App\Support\ShopContext::SESSION_BUSINESS=>$b->id,\App\Support\ShopContext::SESSION_ADMIN=>$admin->id,\App\Support\ShopContext::SESSION_STARTED=>now()->timestamp];
  $p=$this->actingAs($admin)->withSession($s)->get('/reports')->assertOk()->viewData('page')['props'];
  $this->assertEquals(1510,$p['kpis']['sales']); // the seller's real numbers
  $this->actingAs($admin)->withSession($s)->post('/reports/pl/estimate',['enabled'=>true])->assertSessionHas('success');
  $this->actingAs($admin)->withSession($s)->get('/reports/call/export')->assertOk();
  $this->assertSame(0,(int)BusinessWallet::where('business_id',$b->id)->value('balance')); // no points touched
  // zero-balance seller: every report still loads, the one write is refused
  foreach(['/reports','/reports/order','/reports/product','/reports/courier','/reports/customer','/reports/employee','/reports/call'] as $url)
   $this->actingAs($u)->get($url)->assertOk();
  $this->actingAs($u)->post('/reports/pl/estimate',['enabled'=>false])->assertSessionHas('error');
  $this->assertTrue($this->props($u,'/reports')['estimate_enabled']); // unchanged
 }
}
