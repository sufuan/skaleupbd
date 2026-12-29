<?php
namespace Tests\Feature;
use App\Models\{BusinessWallet,ComboComponent,FinanceAccount,FinanceTransaction,Order,PosPayment,PosReturn,Product,ProductCategory,ProductVariant,Role,User};
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * POS full gate 2026-12-20. The EXISTING backend only (PosController,
 * PosService from main 448051b, OrderService stock/points pipeline,
 * FinanceService advance posting, OrderController POS list + invoice)
 * driven with the redesign design's EXACT payloads and prop names:
 * Pos/Index form.transform, PosReturnExchangeModal payload, PosIndex
 * due modal + invoice lookup. Held bills and the beep are browser-only
 * in the design (localStorage), there is no upload in POS, and no POS
 * settings page exists (invoice template + stock switch are Settings).
 */
class PosCrudTest extends TestCase {
 use RefreshDatabase;
 private User $owner; private User $other; private User $admin; private Product $shirt; private Product $panjabi; private ProductVariant $large;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  DB::table('businesses')->insert([
   ['id'=>1,'name'=>'Counter Shop','public_id'=>'counter','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>2,'name'=>'Other Shop','public_id'=>'other','status'=>'approved','created_at'=>now(),'updated_at'=>now()]]);
  foreach([1,2] as $biz){
   DB::table('storefronts')->insert(['business_id'=>$biz,'subdomain'=>'sf-'.$biz.'-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
   BusinessWallet::create(['business_id'=>$biz,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
   FinanceAccount::create(['business_id'=>$biz,'name'=>'Cash','type'=>'cash','opening_balance'=>0,'sort'=>0]);
  }
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
  $cat=ProductCategory::create(['business_id'=>1,'name'=>'Shirts']);
  $this->shirt=Product::create(['business_id'=>1,'name'=>'Counter Shirt','sku'=>'CS-1','barcode'=>'8801234567890','category_id'=>$cat->id,'price'=>1000,'cost'=>600,'stock_qty'=>20,'is_active'=>true]);
  $this->panjabi=Product::create(['business_id'=>1,'name'=>'Panjabi','sku'=>'PJ-1','price'=>1500,'cost'=>800,'stock_qty'=>0,'is_active'=>true]);
  $this->large=ProductVariant::create(['product_id'=>$this->panjabi->id,'business_id'=>1,'name'=>'Size: L','sku'=>'PJ-1-L','price'=>1600,'stock_qty'=>6]);
  ProductVariant::create(['product_id'=>$this->panjabi->id,'business_id'=>1,'name'=>'Size: M','sku'=>'PJ-1-M','price'=>1500,'stock_qty'=>0]);
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function bal(int $biz=1): int { return (int)BusinessWallet::where('business_id',$biz)->value('balance'); }
 /** Exactly Pos/Index complete(): primaryMethod may be Split/Due, cash line is the note tendered. */
 private function sell($u,array $over=[]) {
  return $this->actingAs($u)->post('/pos',array_merge([
   'discount'=>0,'payment_method'=>'Cash','customer_name'=>'','customer_phone'=>'',
   'payments'=>[['method'=>'Cash','amount'=>1000,'reference'=>'']],
   'items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>1]]],$over));
 }
 private function last(int $biz=1): Order { return Order::where('business_id',$biz)->latest('id')->firstOrFail(); }
 /** Exactly PosReturnExchangeModal handleSubmit(), client money included. */
 private function retPayload(Order $o,array $over=[]): array {
  return array_merge(['order_id'=>$o->id,'invoice'=>$o->invoice_no,'mode'=>'return',
   'return_items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'name'=>'Counter Shirt','variant_name'=>null,'qty'=>1,'unit_price'=>1000,'restock'=>true]],
   'exchange_items'=>[],'reason'=>'Size / Fit issue','settlement_method'=>'Cash','settlement_amount'=>1000,
   'settlement_direction'=>'refund','return_value'=>1000,'exchange_value'=>0,'note'=>''],$over);
 }

 public function test_terminal_props_barcode_variant_categories_and_isolation(): void {
  Product::create(['business_id'=>1,'name'=>'Hidden','sku'=>'H-1','price'=>10,'stock_qty'=>5,'is_active'=>false]);
  Product::create(['business_id'=>2,'name'=>'Foreign','sku'=>'F-1','price'=>10,'stock_qty'=>5,'is_active'=>true]);
  $p=$this->props($this->owner,'/pos');
  $this->assertCount(2,$p['products']);
  $s=collect($p['products'])->firstWhere('id',$this->shirt->id);
  $this->assertSame('8801234567890',$s['barcode']); $this->assertSame('Shirts',$s['category']);
  $this->assertEquals(1000,$s['price']); $this->assertSame(20,$s['available']);
  $v=collect($p['products'])->firstWhere('id',$this->panjabi->id)['variants'];
  $this->assertSame('PJ-1-L',collect($v)->firstWhere('id',$this->large->id)['sku']); // variant scan code
  $this->assertSame(6,collect($v)->firstWhere('id',$this->large->id)['available']);
  $this->assertSame(['Cash','bKash','Nagad','Rocket','Bank','Card'],$p['paymentMethods']);
  $this->assertSame(1,$p['categories'][0]['product_count']);
  $this->assertSame(0,$p['today']['count']); $this->assertSame([],$p['recent']); $this->assertNull($p['sale']);
  // variant sale through the design cart, banner + recent carry what the screen reads
  $this->sell($this->owner,['payment_method'=>'bKash','payments'=>[['method'=>'bKash','amount'=>3200,'reference'=>'TRX9']],
   'items'=>[['product_id'=>$this->panjabi->id,'variant_id'=>$this->large->id,'qty'=>2]]])->assertSessionHas('success');
  $o=$this->last(); $this->assertSame(4,(int)$this->large->fresh()->stock_qty); $this->assertSame(50,$this->bal());
  $p=$this->props($this->owner,'/pos?sale='.$o->id);
  $this->assertSame(2,$p['sale']['items']); $this->assertEquals(3200,$p['sale']['total']);
  $this->assertSame('TRX9',$p['sale']['payments'][0]['reference']);
  $this->assertSame('bKash',$p['recent'][0]['payment_method']); $this->assertSame('Delivered',$p['recent'][0]['status']);
  $this->assertSame($this->panjabi->id,$p['recent'][0]['items_detail'][0]['product_id']); // return modal lines
  $this->assertSame($this->large->id,$p['recent'][0]['items_detail'][0]['variant_id']);
  $this->assertSame(1,$p['today']['count']); $this->assertEquals(3200,$p['today']['by_method']['bKash']);
  $this->assertNull($this->props($this->other,'/pos?sale='.$o->id)['sale']); // other shop sees no banner
 }

 public function test_cash_change_discount_and_money_is_server_calculated(): void {
  // Bill 2x1000-200=1800, customer hands a 2000 note: the design sends 2000.
  $this->sell($this->owner,['discount'=>200,'payments'=>[['method'=>'Cash','amount'=>2000,'reference'=>'']],
   'items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>2,'price'=>1]],'grand_total'=>1])
   ->assertSessionHas('success');
  $o=$this->last();
  $this->assertEquals(2000,(float)$o->subtotal); $this->assertEquals(1800,(float)$o->grand_total);
  $this->assertEquals(1800,(float)$o->advance,'change is not collected money');
  $this->assertEquals(1800,(float)PosPayment::where('order_id',$o->id)->sum('amount'));
  $this->assertSame(18,(int)$this->shirt->fresh()->stock_qty); $this->assertSame(0,(int)$this->shirt->fresh()->reserved_qty);
  $this->assertSame(50,$this->bal(),'POS counter sale deducts zero points');
  $this->assertSame(1,FinanceTransaction::where('source','pos')->where('ref_id',$o->id)->count());
  $this->assertEquals(1800,(float)FinanceTransaction::where('source','pos')->where('ref_id',$o->id)->value('amount'));
  // discount past the bill clamps, a free sale is not labelled Due
  $this->sell($this->owner,['discount'=>99999,'payments'=>[]])->assertSessionHas('success');
  $this->assertEquals(0,(float)$this->last()->grand_total); $this->assertNotSame('Due',$this->last()->payment_method);
  // mobile money cannot overpay - there is no change to give back
  $this->sell($this->owner,['payment_method'=>'bKash','payments'=>[['method'=>'bKash','amount'=>1200,'reference'=>'']]])
   ->assertSessionHas('error');
  $this->assertSame(2,Order::where('business_id',1)->count()); $this->assertSame(50,$this->bal());
 }

 public function test_split_full_due_partial_and_refusals_roll_back(): void {
  // Split exactly as the design sends it: payment_method 'Split', cash tendered over
  $this->sell($this->owner,['payment_method'=>'Split','customer_name'=>'Rahim','customer_phone'=>'01712345678',
   'payments'=>[['method'=>'Cash','amount'=>1000,'reference'=>''],['method'=>'bKash','amount'=>700,'reference'=>'TRX1']]])
   ->assertSessionHas('success'); // bill 1000: bKash 700 + cash 300 applied, 700 change
  $o=$this->last(); $this->assertSame('Split',$o->payment_method); $this->assertEquals(1000,(float)$o->advance);
  $this->assertEquals(300,(float)PosPayment::where('order_id',$o->id)->where('method','Cash')->value('amount'));
  $this->assertEquals(700,(float)PosPayment::where('order_id',$o->id)->where('method','bKash')->value('amount'));
  // Full due: payment_method 'Due', no lines
  $this->sell($this->owner,['payment_method'=>'Due','payments'=>[],'customer_name'=>'Rahim','customer_phone'=>'01712345678'])
   ->assertSessionHas('success');
  $this->assertSame('Due',$this->last()->payment_method); $this->assertEquals(0,(float)$this->last()->advance);
  // Partial due
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'customer_name'=>'Karim','customer_phone'=>'01812345678'])->assertSessionHas('success');
  $this->assertEquals(600,1000-(float)$this->last()->advance);
  $n=Order::count(); $bal=$this->bal(); $stock=(int)$this->shirt->fresh()->stock_qty;
  $this->sell($this->owner,['payment_method'=>'Due','payments'=>[]])->assertSessionHas('error'); // walk-in due
  $this->sell($this->owner,['payment_method'=>'Due','payments'=>[],'customer_name'=>'X','customer_phone'=>'123456'])->assertSessionHas('error');
  $this->sell($this->owner,['items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>999]]])->assertSessionHas('error');
  $foreign=Product::create(['business_id'=>2,'name'=>'Foreign','sku'=>'F-2','price'=>10,'stock_qty'=>5,'is_active'=>true]);
  $hidden=Product::create(['business_id'=>1,'name'=>'Hidden','sku'=>'H-2','price'=>10,'stock_qty'=>5,'is_active'=>false]);
  $this->sell($this->owner,['items'=>[['product_id'=>$foreign->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('error');
  $this->sell($this->owner,['items'=>[['product_id'=>$hidden->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('error');
  $this->sell($this->owner,['items'=>[['product_id'=>$this->shirt->id,'variant_id'=>$this->large->id,'qty'=>1]]])->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/pos',['items'=>[],'payment_method'=>'Cash'])->assertSessionHasErrors('items');
  $this->assertSame($n,Order::count()); $this->assertSame($bal,$this->bal());
  $this->assertSame($stock,(int)$this->shirt->fresh()->stock_qty);
 }

 public function test_customer_lookup_partial_history_due_and_collection(): void {
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'customer_name'=>'Rahim Uddin','customer_phone'=>'01712345678'])->assertSessionHas('success');
  $o=$this->last();
  Order::create(['business_id'=>1,'invoice_no'=>'ON1','customer_name'=>'Rahim Uddin','customer_phone'=>'01712345678',
   'source'=>'WEB','status'=>'Delivered','subtotal'=>900,'grand_total'=>900,'advance'=>0]); // COD is not a counter due
  // the design starts searching at 6 digits
  $j=$this->actingAs($this->owner)->getJson('/pos/customer?phone=017123')->assertOk()->json();
  $this->assertCount(1,$j['customers']);
  $c=$j['customers'][0];
  $this->assertSame('Rahim Uddin',$c['name']); $this->assertEquals(600,$c['previous_due']);
  $this->assertSame(1,$c['total_orders']); $this->assertEquals(400,$c['total_spent']);
  $this->assertSame($o->invoice_no,$c['recent_orders'][0]['invoice']);
  $this->assertEquals(600,$c['recent_orders'][0]['due']); $this->assertNotEmpty($c['recent_orders'][0]['date']);
  $this->assertStringContainsString('Counter Shirt',$c['recent_orders'][0]['items_summary']);
  $j=$this->actingAs($this->owner)->getJson('/pos/customer?phone=%2B8801712345678')->assertOk()->json();
  $this->assertTrue($j['found']); $this->assertEquals(600,$j['due_total']); $this->assertEquals(600,$j['customer']['previous_due']);
  $this->assertSame([],$this->actingAs($this->other)->getJson('/pos/customer?phone=017123')->json('customers'));
  // PosIndex due modal payload, part then rest
  $this->actingAs($this->other)->post("/pos/orders/{$o->id}/payments",['method'=>'Cash','amount'=>100])->assertNotFound();
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/payments",['method'=>'bKash','amount'=>900])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/payments",['method'=>'bKash','amount'=>250,'reference'=>'TRX2'])->assertSessionHas('success');
  $this->assertEquals(650,(float)$o->fresh()->advance); $this->assertSame('Split',$o->fresh()->payment_method);
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/payments",['method'=>'Cash','amount'=>350])->assertSessionHas('success');
  $this->assertEquals(1000,(float)$o->fresh()->advance);
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/payments",['method'=>'Cash','amount'=>10])->assertSessionHas('error');
  // Step 2.1 (Decision 5): initial Cash 400 + bKash due 250 + Cash due 350 = 3 live POS legs summing to 1000, zero voids.
  $live=FinanceTransaction::where('source','pos')->where('ref_id',$o->id)->whereNull('voided_at')->whereNull('reversal_of');
  $this->assertSame(3,(clone $live)->count(),'each POS payment leg posts once without voiding earlier legs');
  $this->assertEquals(1000,(float)$live->sum('amount'));
 }

 public function test_design_return_defective_note_and_due_first(): void {
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>2000,'reference'=>'']],
   'items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>2]]])->assertSessionHas('success');
  $o=$this->last(); $this->assertSame(18,(int)$this->shirt->fresh()->stock_qty);
  $this->actingAs($this->other)->post("/pos/orders/{$o->id}/return",$this->retPayload($o))->assertNotFound();
  // defective: restock unchecked in the modal, refund by bKash, note typed
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o,[
   'return_items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'name'=>'Counter Shirt','variant_name'=>null,'qty'=>1,'unit_price'=>1000,'restock'=>false]],
   'reason'=>'Defective / Damaged','settlement_method'=>'bKash','note'=>'Seam torn','settlement_amount'=>99999]))
   ->assertSessionHas('success');
  $o->refresh(); $this->assertEquals(1000,(float)$o->grand_total); $this->assertEquals(1000,(float)$o->advance);
  $this->assertSame(18,(int)$this->shirt->fresh()->stock_qty,'defective unit does not go back on the shelf');
  $r=PosReturn::firstOrFail(); $this->assertEquals(1000,(float)$r->refund_amount,'server money, not the client 99999');
  $this->assertStringContainsString('Defective',$r->reason); $this->assertStringContainsString('Seam torn',$r->reason);
  $this->assertSame('bKash',PosPayment::where('kind','refund')->value('method'));
  $this->assertSame(50,$this->bal(),'POS sales and returns do not touch points');
  // returning more than sold / a product not on the sale: nothing moves
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o,[
   'return_items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>5,'unit_price'=>1000,'restock'=>true]]]))->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o,[
   'return_items'=>[['product_id'=>$this->panjabi->id,'variant_id'=>null,'qty'=>1,'unit_price'=>1500,'restock'=>true]]]))->assertSessionHas('error');
  $this->assertSame(1,PosReturn::count());
  // restock checked: last unit back, sale closes Returned
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o))->assertSessionHas('success');
  $this->assertSame(19,(int)$this->shirt->fresh()->stock_qty); $this->assertSame('Returned',$o->fresh()->status);
  $this->assertEquals(0,(float)$o->fresh()->grand_total);
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o))->assertSessionHas('error');
  // due sale returned: due clears first, only collected money refunds
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'customer_name'=>'Rahim','customer_phone'=>'01712345678'])->assertSessionHas('success');
  $d=$this->last();
  $this->actingAs($this->owner)->post("/pos/orders/{$d->id}/return",$this->retPayload($d))->assertSessionHas('success');
  $this->assertEquals(400,(float)PosReturn::latest('id')->first()->refund_amount);
  $this->assertEquals(0,(float)$d->fresh()->advance);
 }

 public function test_design_exchange_collect_refund_even_and_discount_share(): void {
  // 1000 shirt, 100 discount = 900 paid. Exchange for 1600 panjabi L:
  // credit is the 900 actually paid, server collects 700 (design shows 600).
  $this->sell($this->owner,['discount'=>100,'payments'=>[['method'=>'Cash','amount'=>900,'reference'=>'']]])->assertSessionHas('success');
  $o=$this->last();
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o,['mode'=>'exchange',
   'exchange_items'=>[['product_id'=>$this->panjabi->id,'variant_id'=>$this->large->id,'name'=>'Panjabi','variant_name'=>'Size: L','qty'=>1,'unit_price'=>1600]],
   'settlement_method'=>'Nagad','settlement_amount'=>600,'settlement_direction'=>'collect','exchange_value'=>1600]))
   ->assertSessionHas('success');
  $r=PosReturn::firstOrFail(); $this->assertSame('exchange',$r->type);
  $this->assertEquals(900,(float)$r->credit_amount); $this->assertEquals(0,(float)$r->refund_amount);
  $x=Order::findOrFail($r->exchange_order_id);
  $this->assertEquals(1600,(float)$x->grand_total); $this->assertEquals(1600,(float)$x->advance,'settled in full at the counter');
  $this->assertEquals(700,(float)PosPayment::where('order_id',$x->id)->where('method','Nagad')->value('amount'));
  $this->assertEquals(900,(float)PosPayment::where('order_id',$x->id)->where('method','Exchange Credit')->value('amount'));
  $this->assertSame(20,(int)$this->shirt->fresh()->stock_qty); $this->assertSame(5,(int)$this->large->fresh()->stock_qty);
  // Owner rule (2026-12-29): POS sales and POS exchanges deduct zero points.
  $this->assertSame(50,$this->bal());
  // cheaper exchange refunds the rest; even exchange moves no cash
  $cheap=Product::create(['business_id'=>1,'name'=>'Cap','sku'=>'C-1','price'=>300,'cost'=>100,'stock_qty'=>10,'is_active'=>true]);
  $this->sell($this->owner)->assertSessionHas('success'); $o2=$this->last();
  $this->actingAs($this->owner)->post("/pos/orders/{$o2->id}/return",$this->retPayload($o2,['mode'=>'exchange',
   'exchange_items'=>[['product_id'=>$cheap->id,'variant_id'=>null,'name'=>'Cap','variant_name'=>null,'qty'=>1,'unit_price'=>300]],
   'settlement_amount'=>700,'settlement_direction'=>'refund','exchange_value'=>300]))->assertSessionHas('success');
  $r2=PosReturn::latest('id')->first(); $this->assertEquals(300,(float)$r2->credit_amount); $this->assertEquals(700,(float)$r2->refund_amount);
  $this->sell($this->owner)->assertSessionHas('success'); $o3=$this->last();
  $this->actingAs($this->owner)->post("/pos/orders/{$o3->id}/return",$this->retPayload($o3,['mode'=>'exchange',
   'exchange_items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'name'=>'Counter Shirt','variant_name'=>null,'qty'=>1,'unit_price'=>1000]],
   'settlement_method'=>null,'settlement_amount'=>0,'settlement_direction'=>'even','exchange_value'=>1000]))->assertSessionHas('success');
  $r3=PosReturn::latest('id')->first(); $this->assertEquals(1000,(float)$r3->credit_amount); $this->assertEquals(0,(float)$r3->refund_amount);
  $this->assertEquals(1000,(float)Order::findOrFail($r3->exchange_order_id)->advance);
  // exchange for stock that is not there rolls the whole return back
  $this->sell($this->owner)->assertSessionHas('success'); $o4=$this->last(); $n=PosReturn::count();
  $this->actingAs($this->owner)->post("/pos/orders/{$o4->id}/return",$this->retPayload($o4,['mode'=>'exchange',
   'exchange_items'=>[['product_id'=>$cheap->id,'variant_id'=>null,'qty'=>999,'unit_price'=>300]],
   'settlement_direction'=>'collect']))->assertSessionHas('error');
  $this->assertSame($n,PosReturn::count()); $this->assertEquals(1000,(float)$o4->fresh()->grand_total);
 }

 public function test_pos_orders_list_filters_summary_lookup_and_receipt(): void {
  $this->sell($this->owner,['payment_method'=>'Split','customer_name'=>'Rahim','customer_phone'=>'01712345678',
   'payments'=>[['method'=>'Cash','amount'=>600,'reference'=>''],['method'=>'bKash','amount'=>400,'reference'=>'TRX1']]])->assertSessionHas('success');
  $split=$this->last();
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'customer_name'=>'Karim','customer_phone'=>'01812345678'])->assertSessionHas('success');
  $due=$this->last();
  $this->sell($this->owner)->assertSessionHas('success'); $gone=$this->last();
  $this->actingAs($this->owner)->post("/pos/orders/{$gone->id}/return",$this->retPayload($gone))->assertSessionHas('success');
  Order::create(['business_id'=>1,'invoice_no'=>'ON9','customer_name'=>'Web','customer_phone'=>'01912345678',
   'source'=>'WEB','status'=>'Delivered','subtotal'=>5000,'grand_total'=>5000,'advance'=>0]);
  $p=$this->props($this->owner,'/orders/pos');
  $this->assertCount(3,$p['rows'],'POS only');
  $this->assertEquals(2000,$p['summary']['today_sales'],'returned sale is not takings');
  $this->assertEquals(600,$p['summary']['total_due']);
  $this->assertEquals(1000,$p['summary']['refunds_today']);
  $this->assertEquals(1000,$p['summary']['cash_in_hand'],'600+400+1000 in, 1000 refund out');
  $this->assertEquals(400,$p['summary']['bkash_sales']);
  $row=collect($p['rows'])->firstWhere('id',$split->id);
  $this->assertCount(2,$row['payments']); $this->assertSame('Shop Owner',$row['staff_name']);
  $this->assertSame($this->shirt->id,$row['items_detail'][0]['product_id']);
  $this->assertNotEmpty($p['products']); $this->assertContains('Rocket',$p['paymentMethods']);
  $ids=fn($url)=>collect($this->props($this->owner,$url)['rows'])->pluck('id')->all();
  $this->assertSame([$split->id],$ids('/orders/pos?payment_method=bKash'));
  $this->assertSame([$split->id],$ids('/orders/pos?payment_method=Split'));
  $this->assertSame([$due->id],$ids('/orders/pos?status=due'));
  $this->assertSame([$gone->id],$ids('/orders/pos?status=Returned'));
  $this->assertSame([$due->id],$ids('/orders/pos?search=Karim'));
  $this->assertSame([$due->id],$ids('/orders/pos?search=01812345678'));
  $this->assertCount(3,$ids('/orders/pos?from=2026-12-20&to=2026-12-20&per_page=50'));
  $this->assertCount(0,$ids('/orders/pos?from=2026-12-21'));
  $this->assertSame([],$this->props($this->other,'/orders/pos')['rows']);
  // invoice lookup: the design reads payload.order and opens the return modal
  $j=$this->actingAs($this->owner)->getJson('/pos/lookup?invoice='.$split->invoice_no)->assertOk()->json();
  $this->assertSame($split->id,$j['order']['id']); $this->assertSame('Rahim',$j['order']['customer']);
  $this->assertSame($this->shirt->id,$j['order']['items_detail'][0]['product_id']);
  $this->actingAs($this->other)->getJson('/pos/lookup?invoice='.$split->invoice_no)->assertNotFound();
  $this->actingAs($this->owner)->getJson('/pos/lookup?invoice=NOPE')->assertNotFound();
  // receipt: split lines on the print, Settings template in the design's keys
  $this->actingAs($this->owner)->post('/settings/templates',['reminder'=>'r','advance'=>'a',
   'invoice_template'=>'t80','slip_template'=>'a4'])->assertSessionHas('success');
  $p=$this->props($this->owner,"/orders/{$split->id}/invoice?size=80mm");
  $this->assertSame('80mm',$p['template']);
  $this->assertEquals(1000,collect($p['order']['payments'])->sum('amount'));
  $this->assertSame('TRX1',collect($p['order']['payments'])->firstWhere('method','bKash')['reference']);
  $this->assertEquals(0,$p['order']['due']);
  $this->actingAs($this->other)->get("/orders/{$split->id}/invoice")->assertNotFound();
  $this->assertEquals(600,$this->props($this->owner,"/orders/{$due->id}/invoice?size=58mm")['order']['due']);
 }

 public function test_stock_switch_off_counter_still_sells(): void {
  $this->actingAs($this->owner)->post('/settings/inventory',['branch_stock_enabled'=>false,
   'warehouse_cartons'=>false,'stock_management_disabled'=>true,'valuation'=>'average_cost'])->assertSessionHas('success');
  $p=$this->props($this->owner,'/pos');
  $this->assertTrue(collect($p['products'])->firstWhere('id',$this->panjabi->id)['available'],'tile not disabled when stock is off');
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>1500,'reference'=>'']],
   'items'=>[['product_id'=>$this->panjabi->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('success');
 }

 public function test_admin_staff_and_zero_balance(): void {
  // admin own shop: pages open, sale works, no points ever
  $this->props($this->admin,'/pos'); $this->props($this->admin,'/orders/pos');
  $own=ShopContext::adminShopId();
  $ap=Product::create(['business_id'=>$own,'name'=>'Admin Item','sku'=>'A-1','price'=>500,'cost'=>100,'stock_qty'=>5,'is_active'=>true]);
  $this->sell($this->admin,['payments'=>[['method'=>'Cash','amount'=>500,'reference'=>'']],
   'items'=>[['product_id'=>$ap->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('success');
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',$own)->count());
  $this->assertCount(1,$this->props($this->admin,'/orders/pos')['rows']);
  // view-as the seller: full power in that shop only, seller point for seller order
  $s=[ShopContext::SESSION_BUSINESS=>1,ShopContext::SESSION_ADMIN=>$this->admin->id,ShopContext::SESSION_STARTED=>now()->timestamp];
  $this->actingAs($this->admin)->withSession($s)->get('/pos')->assertOk();
  $this->actingAs($this->admin)->withSession($s)->post('/pos',['discount'=>0,'payment_method'=>'Cash',
   'customer_name'=>'','customer_phone'=>'','payments'=>[['method'=>'Cash','amount'=>1000,'reference'=>'']],
   'items'=>[['product_id'=>$this->shirt->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('success');
  $this->assertSame(50,$this->bal()); $sale=$this->last();
  $this->actingAs($this->admin)->withSession($s)->post("/pos/orders/{$sale->id}/return",$this->retPayload($sale))->assertSessionHas('success');
  // staff: orders edit sells, view only reads, no permission blocked
  $mk=function(array $ord) { $role=Role::create(['business_id'=>1,'name'=>'R '.uniqid(),'permissions'=>[
     'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
     'orders'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$ord)]]);
    return User::factory()->create(['business_id'=>1,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true,'name'=>'Counter Staff']); };
  $cashier=$mk(['view'=>true,'edit'=>true]);
  $this->sell($cashier)->assertSessionHas('success');
  $this->assertSame('Counter Staff',$this->last()->taken_by);
  $viewer=$mk(['view'=>true]); $this->props($viewer,'/pos');
  $this->sell($viewer)->assertForbidden();
  $none=$mk([]); $this->actingAs($none)->get('/pos')->assertForbidden();
  $this->actingAs($none)->get('/orders/pos')->assertForbidden();
  // zero balance: POS counter sales, due collection and returns STILL work (points apply only to web orders)
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'customer_name'=>'Rahim','customer_phone'=>'01712345678'])->assertSessionHas('success');
  $due=$this->last(); BusinessWallet::where('business_id',1)->update(['balance'=>0]);
  $this->props($this->owner,'/pos'); $this->props($this->owner,'/orders/pos');
  $n=Order::count();
  $this->sell($this->owner)->assertSessionHas('success');
  $this->actingAs($this->owner)->post("/pos/orders/{$due->id}/payments",['method'=>'Cash','amount'=>100])->assertSessionHas('success');
  $this->actingAs($this->owner)->post("/pos/orders/{$due->id}/return",$this->retPayload($due))->assertSessionHas('success');
  $this->assertSame($n+1,Order::count()); $this->assertEquals(0,(float)$due->fresh()->advance);
  $this->assertSame(0,$this->bal());
 }

 public function test_offer_price_combo_components_and_exchanged_filter(): void {
  $this->shirt->update(['offer_price'=>800]);
  $p=$this->props($this->owner,'/pos');
  $this->assertEquals(800,collect($p['products'])->firstWhere('id',$this->shirt->id)['price']);
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>800,'reference'=>'']]])->assertSessionHas('success');
  $o=$this->last(); $this->assertEquals(800,(float)$o->grand_total,'offer price is the counter price');
  $combo=Product::create(['business_id'=>1,'name'=>'Eid Combo','sku'=>'CB-1','type'=>'combo','price'=>2000,'cost'=>0,'stock_qty'=>0,'is_active'=>true]);
  ComboComponent::create(['business_id'=>1,'combo_product_id'=>$combo->id,'component_product_id'=>$this->shirt->id,'qty'=>2]);
  $this->sell($this->owner,['payments'=>[['method'=>'Cash','amount'=>2000,'reference'=>'']],
   'items'=>[['product_id'=>$combo->id,'variant_id'=>null,'qty'=>1]]])->assertSessionHas('success');
  $this->assertSame(17,(int)$this->shirt->fresh()->stock_qty,'combo moves its components');
  $cheap=Product::create(['business_id'=>1,'name'=>'Cap','sku'=>'C-9','price'=>300,'cost'=>100,'stock_qty'=>10,'is_active'=>true]);
  $this->actingAs($this->owner)->post("/pos/orders/{$o->id}/return",$this->retPayload($o,['mode'=>'exchange',
   'exchange_items'=>[['product_id'=>$cheap->id,'variant_id'=>null,'qty'=>1,'unit_price'=>300]],
   'settlement_direction'=>'refund']))->assertSessionHas('success');
  $rows=$this->props($this->owner,'/orders/pos?status=Exchanged')['rows'];
  $this->assertSame([$o->id],collect($rows)->pluck('id')->all());
  $this->assertSame('Exchanged',$rows[0]['status']);
 }
}
