<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,CourierMethod,CourierPayment,FinanceAccount,FinanceCategory,FinanceTransaction,Order,Product,Storefront,User};
use App\Services\{BusinessProvisioner,FinanceService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http,Queue};
use Tests\TestCase;

/**
 * Browser QA 2026-12-20: "Finance Cash shows 0 entries despite money
 * received." Real routes, design payloads, a provisioned shop (its only
 * account is "Cash"):
 *  - a hand-delivered order (no courier booked) is cash in hand, yet
 *    nothing ever posted its COD;
 *  - a courier payout recorded with the deposit field blank, or with
 *    the design's own hard-coded "Main Cash" / "bKash Merchant" names
 *    (no such account exists), never mirrored into Finance;
 *  - a Steadfast API payout allocated parcels but posted no money.
 * Courier-delivered is NOT money received (the courier holds it) - it
 * must stay out of Cash until a settlement lands, then appear once.
 */
class FinanceCashReceivedTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  config(['couriers.mock'=>true,'simulation.enabled'=>false]);
  Queue::fake(); Http::preventStrayRequests();
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function shop(): array {
  $b=Business::create(['name'=>'Cash '.uniqid(),'public_id'=>'cash-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>500,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'cash-'.uniqid(),'status'=>'published']);
  app(BusinessProvisioner::class)->ensureSeeds($b); // Cash account, categories, manual method
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  $p=Product::create(['business_id'=>$b->id,'name'=>'Panjabi','sku'=>'P-'.uniqid(),'price'=>1000,'cost'=>600,'stock_qty'=>30,'is_active'=>true]);
  return [$b,$u,$p];
 }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function cash(int $biz): FinanceAccount { return FinanceAccount::where('business_id',$biz)->where('name','Cash')->firstOrFail(); }
 private function bal(FinanceAccount $a): float { return app(FinanceService::class)->accountBalance($a->fresh()); }
 private function live(int $biz) { return FinanceTransaction::where('business_id',$biz)->whereNull('voided_at')->whereNull('reversal_of'); }
 private function order($u,Product $p,array $over=[]): Order {
  $this->actingAs($u)->post('/orders',array_merge([
   'customer_name'=>'Rahim Uddin','customer_phone'=>'01712345678','customer_email'=>'',
   'customer_address'=>'House 5, Mirpur 10','district'=>'Dhaka','area'=>'Mirpur','source'=>'Facebook',
   'delivery_method'=>'','shipping_note'=>'','delivery_note'=>'','preorder_reason'=>'','notify_date'=>'',
   'discount'=>100,'delivery_charge'=>60,'advance'=>200,'txn_id'=>'TXN1','tags'=>[],
   'payment_method'=>'Cash','reference_link'=>'','invoice_prefix'=>'QA',
   'items'=>[['product_id'=>$p->id,'variant_id'=>null,'name'=>$p->name,'sku'=>$p->sku,'qty'=>2,'price'=>1000]],
   'attachment'=>null],$over))->assertSessionHas('success');
  return Order::where('business_id',$p->business_id)->latest('id')->firstOrFail();
 }
 private function courierDelivered($u,Product $p,CourierMethod $m,array $over=[]): Order {
  $o=$this->order($u,$p,array_merge(['advance'=>0,'txn_id'=>'','discount'=>0,
   'items'=>[['product_id'=>$p->id,'variant_id'=>null,'name'=>$p->name,'sku'=>$p->sku,'qty'=>1,'price'=>1000]]],$over));
  $this->actingAs($u)->post("/orders/{$o->id}/approve")->assertSessionHas('success');
  $this->actingAs($u)->post("/delivery/{$o->id}/send",['method_id'=>$m->id])->assertSessionHas('success');
  $this->actingAs($u)->postJson('/delivery/scan',['code'=>$o->fresh()->invoice_no,'type'=>'delivered'])->assertJson(['ok'=>true]);
  $this->assertSame('Delivered',$o->fresh()->status);
  return $o->fresh(); // grand 1060, COD 1060, charge 60, expected net 1000
 }
 private function steadfast($u,int $biz): CourierMethod {
  $this->actingAs($u)->post('/settings/couriers',['name'=>'Steadfast','courier_type'=>'STEADFAST',
   'charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'default_shipping_note'=>'','sandbox'=>false,
   'credentials'=>['api_key'=>'fake-key','api_secret'=>'fake-secret']])->assertSessionHas('success');
  return CourierMethod::where('business_id',$biz)->where('courier_type','STEADFAST')->firstOrFail();
 }

 public function test_hand_delivered_cod_and_manual_entry_show_in_cash_once(): void {
  [$b,$u,$p]=$this->shop(); $cash=$this->cash($b->id);
  $o=$this->order($u,$p); // 2000-100+60=1960, advance 200, COD 1760, no courier booked
  $this->assertNull($o->courier_method_id);
  $this->actingAs($u)->post("/orders/{$o->id}/approve")->assertSessionHas('success');
  $this->actingAs($u)->post('/orders/bulk-status',['ids'=>[$o->id],'status'=>'Delivered'])->assertSessionHas('success');
  $this->assertSame('Delivered',$o->fresh()->status);

  // The exact QA surface: Cash Flow filtered to Cash, and Accounts.
  $cf=$this->props($u,"/finance/cash-flow?account={$cash->id}");
  $this->assertCount(2,$cf['list'],'advance + COD received, not 0 entries');
  $cod=collect($cf['list'])->firstWhere('amount',1760.0);
  $this->assertNotNull($cod); $this->assertSame('in',$cod['direction']);
  $this->assertSame('order',$cod['source']); $this->assertSame('Cash',$cod['account']);
  $this->assertSame('2026-12-20',$cod['date_full'],'Dhaka today');
  $this->assertEquals(1960,$cf['days'][0]['in']);
  $this->assertEquals(1960,$this->bal($cash));
  $acc=collect($this->props($u,'/finance/accounts')['accounts'])->firstWhere('id',$cash->id);
  $this->assertEquals(1960,$acc['balance']); $this->assertEquals(1960,$acc['today_in']);
  // P&L / dashboard: revenue once, the COD row is never other income.
  // Step 2.2: hand-delivered orders carry 0 courier cost (profit = 1960 - 1200 = 760).
  $f=$this->props($u,'/finance?period=month')['figures'];
  $this->assertEquals(1960,$f['sales']); $this->assertEquals(0,$f['otherIncome']);
  $this->assertEquals(1960-1200,$f['profit']);
  $this->assertEquals($f['profit'],$this->props($u,'/reports')['kpis']['profit']);
  $this->assertEquals(1960,$this->props($u,'/dashboard')['my']['kpis']['revenue']['value']);
  // Income & Expense does not re-count the sale.
  $this->assertEquals(0,$this->props($u,'/finance/income-expense')['totalIncome']);

  // Re-delivering / re-syncing never doubles it.
  $this->actingAs($u)->post('/orders/bulk-status',['ids'=>[$o->id],'status'=>'Delivered']);
  app(FinanceService::class)->syncOrderDeliveryMoney($o->fresh(),$u);
  $this->assertSame(1,$this->live($b->id)->where('type','cod_received')->count());
  $this->assertEquals(1960,$this->bal($cash));

  // A manual cash entry shows beside it, in Cash and in P&L other income.
  $cat=FinanceCategory::where('business_id',$b->id)->where('name','অন্য আয়')->firstOrFail();
  $this->actingAs($u)->post('/finance/transactions',['kind'=>'income','amount'=>500,'account_id'=>$cash->id,
   'to_account_id'=>null,'category_id'=>$cat->id,'note'=>'Old due collected','txn_date'=>'2026-12-20'])->assertSessionHas('success');
  $this->assertCount(3,$this->props($u,"/finance/cash-flow?account={$cash->id}")['list']);
  $this->assertEquals(2460,$this->bal($cash));
  $this->assertEquals(500,$this->props($u,'/finance?period=month')['figures']['otherIncome']);

  // Goods come back: the COD leaves Cash again (audit pair stays), the
  // advance stays until the seller refunds it from the order.
  $this->actingAs($u)->post('/orders/bulk-status',['ids'=>[$o->id],'status'=>'Returned'])->assertSessionHas('success');
  $this->assertSame(0,$this->live($b->id)->where('type','cod_received')->count());
  $this->assertEquals(700,$this->bal($cash),'advance 200 + manual 500');
  $this->assertEquals(0,$this->props($u,'/finance?period=month')['figures']['sales']);

  // Tenant isolation: another shop sees none of it.
  [$b2,$u2]=$this->shop();
  $this->assertCount(0,$this->props($u2,'/finance/cash-flow')['list']);
  $this->assertEquals(0,$this->bal($this->cash($b2->id)));
 }

 public function test_pos_due_is_never_invented_as_cash(): void {
  [$b,$u,$p]=$this->shop(); $cash=$this->cash($b->id);
  // Counter sale 1000, 400 paid, 600 due: only the 400 is in the drawer.
  $this->actingAs($u)->post('/pos',['discount'=>0,'payment_method'=>'Cash',
   'customer_name'=>'Due Buyer','customer_phone'=>'01711111111',
   'payments'=>[['method'=>'Cash','amount'=>400,'reference'=>'']],
   'items'=>[['product_id'=>$p->id,'qty'=>1]]])->assertRedirect();
  $this->assertSame('Delivered',Order::where('business_id',$b->id)->latest('id')->value('status'));
  $this->assertEquals(400,$this->bal($cash));
  $this->assertSame(0,$this->live($b->id)->where('type','cod_received')->count());
 }

 public function test_courier_money_waits_for_settlement_then_lands_in_cash_once(): void {
  [$b,$u,$p]=$this->shop(); $cash=$this->cash($b->id); $m=$this->steadfast($u,$b->id);
  $o=$this->courierDelivered($u,$p,$m);
  // Delivered by a courier = the courier holds 1060. Cash must NOT show it.
  $this->assertCount(0,$this->props($u,'/finance/cash-flow')['list']);
  $this->assertEquals(1000,$this->props($u,'/finance')['bridge']['still']);

  // One-line payment exactly as QA sent it: deposit account left blank.
  $prop=$this->actingAs($u)->postJson('/delivery/payments/propose',['method_id'=>$m->id,'amount'=>1000])->assertOk()->json();
  $this->actingAs($u)->post('/delivery/payments',['method_id'=>$m->id,'amount'=>1000,'date'=>'2026-12-20',
   'reference'=>'BK-1','deposit_account'=>null,'allocations'=>$prop['allocations']])->assertSessionHas('success');
  $cf=$this->props($u,"/finance/cash-flow?account={$cash->id}");
  $this->assertCount(1,$cf['list'],'received courier money is in Cash');
  $this->assertEquals(1000,$cf['list'][0]['amount']); $this->assertSame('courier',$cf['list'][0]['source']);
  $this->assertEquals(1000,$this->bal($cash));
  $this->assertEquals(0,$this->props($u,'/finance')['bridge']['still']);
  $f=$this->props($u,'/finance?period=month')['figures'];
  $this->assertEquals(1060,$f['sales']); $this->assertEquals(0,$f['otherIncome'],'payout never double profit');
  $this->assertEquals(1060-600-60,$f['profit']);
  // Idempotent: mirroring the same payment again adds nothing.
  app(FinanceService::class)->syncCourierPayment(CourierPayment::firstOrFail());
  $this->assertSame(1,$this->live($b->id)->where('source','courier')->count());

  // The design's manual-settlement select offers only hard-coded names
  // ("Main Cash" / "bKash Merchant" / "DBBL Business") - this shop's
  // account is "Cash", so the exact-name lookup used to drop the money.
  $o2=$this->courierDelivered($u,$p,$m,['customer_phone'=>'01811111111']);
  $this->actingAs($u)->post('/delivery/invoice/confirm',['lines'=>[['invoice'=>$o2->invoice_no,'paid_amount'=>1000]],
   'source'=>'manual','deposit_account'=>'Main Cash'])->assertSessionHas('success');
  $this->assertEquals(2000,$this->bal($cash),'"Main Cash" is the Cash account');

  $o3=$this->courierDelivered($u,$p,$m,['customer_phone'=>'01911111111']);
  $this->actingAs($u)->post('/delivery/invoice/confirm',['lines'=>[['invoice'=>$o3->invoice_no,'paid_amount'=>1000]],
   'source'=>'manual','deposit_account'=>'bKash Merchant'])->assertSessionHas('success');
  $bkash=FinanceAccount::where('business_id',$b->id)->where('type','mobile')->first();
  $this->assertNotNull($bkash,'the selected wallet exists and holds the money');
  $this->assertEquals(1000,$this->bal($bkash));
  $this->assertEquals(2000,$this->bal($cash),'and Cash did not take it');

  // Statement upload sends no deposit account at all (design payload).
  $o4=$this->courierDelivered($u,$p,$m,['customer_phone'=>'01611111111']);
  $this->actingAs($u)->post('/delivery/invoice/confirm',['lines'=>[['invoice'=>$o4->invoice_no,'paid_amount'=>1000]]])
   ->assertSessionHas('success');
  $this->assertEquals(3000,$this->bal($cash));
  $this->assertSame(4,$this->live($b->id)->where('source','courier')->count());
 }

 public function test_api_payout_posts_the_allocated_money_once(): void {
  [$b,$u,$p]=$this->shop(); $cash=$this->cash($b->id); $m=$this->steadfast($u,$b->id);
  $this->courierDelivered($u,$p,$m);
  $this->actingAs($u)->post('/delivery/pull',['method_id'=>$m->id])->assertSessionHas('success');
  $this->assertEquals(0,$this->props($u,'/finance')['bridge']['still']);
  $cf=$this->props($u,'/finance/cash-flow');
  $this->assertCount(1,$cf['list'],'API payout is visible money, not only allocations');
  $this->assertEquals(1000,$cf['list'][0]['amount']);
  $this->assertEquals(1000,app(FinanceService::class)->totalCash($b->id));
  // Pulling again settles and posts nothing twice.
  $this->actingAs($u)->post('/delivery/pull',['method_id'=>$m->id])->assertSessionHas('success');
  $this->assertSame(1,$this->live($b->id)->where('source','courier')->count());
  $this->assertEquals(1000,app(FinanceService::class)->totalCash($b->id));
 }
}
