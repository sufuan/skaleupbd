<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,CourierMethod,CourierPayment,DailyClosing,FinanceAccount,FinanceCategory,FinanceTransaction,Order,Product,Role,Storefront,Supplier,User,WorkEvent};
use App\Services\FinanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Finance full gate 2026-12-20. The EXISTING backend only
 * (FinanceController, FinanceService, SettlementService bridge,
 * PurchaseService / PayrollService / PosService postings, Reports P&L)
 * driven with the redesign design's exact payloads and prop names.
 * No loans / partners / investments / balance-sheet page exists in the
 * design or the routes, and there is no upload in Finance.
 */
class FinanceCrudTest extends TestCase {
 use RefreshDatabase;
 private int $seq=0;
 protected function setUp(): void { parent::setUp(); $this->withoutVite(); }
 private function today(): string { return now('Asia/Dhaka')->toDateString(); }
 private function shop(int $bal=500): array {
  $b=Business::create(['name'=>'Fin '.uniqid(),'public_id'=>'fin-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>$bal,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'fin-'.uniqid(),'status'=>'published']);
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  return [$b,$u];
 }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function accounts($b,$u): array {
  $this->props($u,'/finance'); // seeds categories, wizard shows
  foreach([['Shop Cash Drawer','cash',10000],['bKash Merchant','mobile',5000],['Business Bank','bank',20000]] as [$n,$t,$o])
   $this->actingAs($u)->post('/finance/accounts',['name'=>$n,'type'=>$t,'opening_balance'=>$o])->assertSessionHas('success');
  return FinanceAccount::where('business_id',$b->id)->orderBy('id')->get()->all();
 }
 private function cat(int $biz,string $name): FinanceCategory { return FinanceCategory::where('business_id',$biz)->where('name',$name)->firstOrFail(); }
 private function entry($u,array $d) { return $this->actingAs($u)->post('/finance/transactions',array_merge(
  ['kind'=>'expense','amount'=>100,'account_id'=>null,'to_account_id'=>null,'category_id'=>'','note'=>'','txn_date'=>$this->today()],$d)); }
 private function bal(FinanceAccount $a): float { return app(FinanceService::class)->accountBalance($a->fresh()); }
 private function order(int $biz,array $o=[]): Order {
  $this->seq++;
  $order=Order::create(array_merge(['business_id'=>$biz,'invoice_no'=>'FN'.(7000+$this->seq),'customer_name'=>'Rahim '.$this->seq,
   'customer_phone'=>'017111111'.str_pad((string)$this->seq,2,'0',STR_PAD_LEFT),'customer_address'=>'House 5, Mirpur','district'=>'Dhaka','area'=>'Mirpur',
   'status'=>'Processing','source'=>'FB','subtotal'=>1450,'discount'=>0,'delivery_charge'=>60,'advance'=>0,'grand_total'=>1510,'approved_at'=>now()],$o));
  $order->items()->create(['name'=>'Panjabi','sku'=>'P-1','qty'=>1,'price'=>1450,'cost'=>700]);
  return $order;
 }

 public function test_setup_wizard_accounts_crud_and_design_props(): void {
  [$b,$u]=$this->shop();
  $p=$this->props($u,'/finance');
  $this->assertFalse($p['setupDone']); $this->assertTrue($p['canSee']);
  $this->assertSame(10,count($p['categories']));
  $this->assertTrue(collect($p['categories'])->firstWhere('name','বিক্রি')['system']);
  [$cash,$bkash,$bank]=$this->accounts($b,$u);
  // bad type / negative opening refused, nothing created
  $this->actingAs($u)->post('/finance/accounts',['name'=>'X','type'=>'crypto','opening_balance'=>1])->assertSessionHasErrors('type');
  $this->actingAs($u)->post('/finance/accounts',['name'=>'X','type'=>'cash','opening_balance'=>-5])->assertSessionHasErrors('opening_balance');
  $this->assertSame(3,FinanceAccount::count());
  $p=$this->props($u,'/finance');
  $this->assertTrue($p['setupDone']); $this->assertEquals(35000,$p['totalCash']);
  foreach(['sales','expenses','returnLoss','margin','deliveredOrders','profit','productCost','courierCharges','otherIncome'] as $k)
   $this->assertArrayHasKey($k,$p['figures'],$k);
  $this->assertIsNumeric($p['dues']); $this->assertIsInt($p['stalePayouts']);
  // edit + switch off, off account takes no entry, other shop 404
  $this->actingAs($u)->patch("/finance/accounts/{$bkash->id}",['name'=>'bKash Personal','type'=>'mobile','active'=>false])->assertSessionHas('success');
  $this->assertFalse($bkash->fresh()->active);
  $this->entry($u,['account_id'=>$bkash->id,'category_id'=>$this->cat($b->id,'Ad')->id])->assertSessionHas('error');
  $this->assertSame(0,FinanceTransaction::count());
  [$b2,$u2]=$this->shop();
  $this->actingAs($u2)->patch("/finance/accounts/{$cash->id}",['name'=>'Hacked','type'=>'cash'])->assertNotFound();
  $this->entry($u2,['account_id'=>$cash->id])->assertNotFound();
  $a=$this->props($u,'/finance/accounts');
  $this->assertEquals(10000,collect($a['accounts'])->firstWhere('id',$cash->id)['balance']);
  $this->assertArrayHasKey('today_in',$a['accounts'][0]);
 }

 public function test_every_entry_kind_money_is_never_created_or_destroyed(): void {
  [$b,$u]=$this->shop(); [$cash,$bkash,$bank]=$this->accounts($b,$u);
  $this->entry($u,['kind'=>'expense','amount'=>1000,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id,'note'=>'Facebook ads'])->assertSessionHas('success');
  $this->entry($u,['kind'=>'income','amount'=>500,'account_id'=>$bkash->id,'category_id'=>$this->cat($b->id,'অন্য আয়')->id])->assertSessionHas('success');
  $this->entry($u,['kind'=>'transfer','amount'=>2000,'account_id'=>$cash->id,'to_account_id'=>$bkash->id])->assertSessionHas('success');
  // design deposit = From cash To bank; old code only added +in to cash
  $this->entry($u,['kind'=>'deposit','amount'=>3000,'account_id'=>$cash->id,'to_account_id'=>$bank->id])->assertSessionHas('success');
  $this->entry($u,['kind'=>'withdrawal','amount'=>1000,'account_id'=>$bank->id,'to_account_id'=>$cash->id])->assertSessionHas('success');
  $this->entry($u,['kind'=>'owner_in','amount'=>4000,'account_id'=>$bank->id])->assertSessionHas('success');
  $this->entry($u,['kind'=>'owner_out','amount'=>1500,'account_id'=>$bank->id])->assertSessionHas('success');
  $this->entry($u,['kind'=>'courier_payout','amount'=>6000,'account_id'=>$bank->id,'note'=>'Steadfast payout'])->assertSessionHas('success');
  $this->assertEquals(10000-1000-2000-3000+1000,$this->bal($cash));
  $this->assertEquals(5000+500+2000,$this->bal($bkash));
  $this->assertEquals(20000+3000-1000+4000-1500+6000,$this->bal($bank));
  // moves net to zero across the shop
  $this->assertEquals(35000-1000+500+2500+6000,app(FinanceService::class)->totalCash($b->id));
  foreach(['transfer','deposit','withdrawal'] as $t){
   $rows=FinanceTransaction::where('type',$t)->get();
   $this->assertSame(2,$rows->count(),$t); $this->assertNotNull($rows[0]->transfer_pair_id);
  }
  // same-account transfer, zero amount, other shop's / wrong-kind category
  $this->entry($u,['kind'=>'transfer','amount'=>10,'account_id'=>$cash->id,'to_account_id'=>$cash->id])->assertSessionHas('error');
  $this->entry($u,['amount'=>0,'account_id'=>$cash->id])->assertSessionHasErrors('amount');
  [$b2,$u2]=$this->shop(); $this->props($u2,'/finance');
  $this->entry($u,['account_id'=>$cash->id,'category_id'=>$this->cat($b2->id,'Ad')->id])->assertSessionHas('error');
  $this->entry($u,['kind'=>'expense','account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'অন্য আয়')->id])->assertSessionHas('error');
  // void a paired deposit: both legs reverse, balance back, audit rows stay
  $dep=FinanceTransaction::where('type','deposit')->where('direction','out')->first();
  $this->actingAs($u)->post("/finance/transactions/{$dep->id}/void")->assertSessionHas('success');
  $this->assertEquals(8000,$this->bal($cash)); $this->assertEquals(27500,$this->bal($bank));
  $this->assertSame(2,FinanceTransaction::whereNotNull('reversal_of')->count());
  $this->actingAs($u)->post("/finance/transactions/{$dep->id}/void")->assertSessionHas('error');
  [$x,$u3]=[$b2,$u2]; $this->actingAs($u3)->post("/finance/transactions/{$dep->id}/void")->assertNotFound();
 }

 public function test_income_expense_edit_categories_export_and_breakdown(): void {
  [$b,$u]=$this->shop(); [$cash]=$this->accounts($b,$u);
  $this->entry($u,['amount'=>1000,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id,'note'=>'Ads'])->assertSessionHas('success');
  $this->entry($u,['kind'=>'income','amount'=>500,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'অন্য আয়')->id])->assertSessionHas('success');
  $p=$this->props($u,'/finance/income-expense');
  $this->assertEquals(500,$p['totalIncome']); $this->assertEquals(1000,$p['totalExpense']);
  $ad=collect($p['byCategory'])->firstWhere('name','Ad');
  $this->assertSame('expense',$ad['kind']); $this->assertEquals(1000,$ad['total']); $this->assertSame($this->cat($b->id,'Ad')->id,$ad['id']);
  $this->assertEquals(-500,$p['listTotal']);
  // design edit seeds the DISPLAY date ('20 Dec') - must not break or move the day
  $txn=FinanceTransaction::where('type','expense')->first();
  $row=collect($p['list'])->firstWhere('id',$txn->id);
  $this->actingAs($u)->patch("/finance/transactions/{$txn->id}",['amount'=>'1200','txn_date'=>$row['date'],'category_id'=>$row['category_id'],'note'=>'Ads fixed'])->assertSessionHas('success');
  $txn->refresh(); $this->assertEquals(1200,(float)$txn->amount); $this->assertSame($this->today(),$txn->txn_date->toDateString());
  // tab + category filter, export foots to the page
  $p=$this->props($u,'/finance/income-expense?tab=expense&category='.$this->cat($b->id,'Ad')->id);
  $this->assertCount(1,$p['list']); $this->assertEquals(-1200,$p['listTotal']);
  $csv=$this->actingAs($u)->get('/finance/income-expense/export')->assertOk()->getContent();
  $this->assertStringContainsString('-1200.00',$csv); $this->assertStringContainsString('Active',$csv);
  // categories CRUD + guards
  $this->actingAs($u)->post('/finance/categories',['name'=>'Photoshoot','kind'=>'expense'])->assertSessionHas('success');
  $c=$this->cat($b->id,'Photoshoot');
  $this->actingAs($u)->patch("/finance/categories/{$c->id}",['name'=>'Shoot'])->assertSessionHas('success');
  $this->actingAs($u)->delete("/finance/categories/{$c->id}")->assertSessionHas('success');
  $this->actingAs($u)->delete('/finance/categories/'.$this->cat($b->id,'Ad')->id)->assertSessionHas('error'); // has entries
  $sys=$this->cat($b->id,'বিক্রি');
  $this->actingAs($u)->delete("/finance/categories/{$sys->id}")->assertSessionHas('error');
  $this->actingAs($u)->patch("/finance/categories/{$sys->id}",['name'=>'Salezz'])->assertSessionHas('error');
  $this->assertSame('বিক্রি',$sys->fresh()->name);
 }

 public function test_cashflow_ledger_running_balance_filters_daily_and_month_close(): void {
  [$b,$u]=$this->shop(); [$cash,$bkash]=$this->accounts($b,$u);
  $this->entry($u,['amount'=>1000,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id]);
  $this->entry($u,['kind'=>'income','amount'=>500,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'অন্য আয়')->id]);
  $p=$this->props($u,"/finance/cash-flow?account={$cash->id}");
  $this->assertSame($this->today(),$p['days'][0]['date']);
  $this->assertEquals(500,$p['days'][0]['in']); $this->assertEquals(1000,$p['days'][0]['out']); $this->assertEquals(-500,$p['days'][0]['net']);
  $this->assertEquals(9500,$p['list'][0]['balance']); // newest row, running
  $this->assertCount(1,$this->props($u,'/finance/cash-flow?direction=in')['list']);
  $this->assertCount(2,$this->props($u,'/finance/cash-flow?source=manual')['list']);
  // daily close mismatch raises a Work Inbox task, exact close matches
  $this->actingAs($u)->post('/finance/daily-close',['account_id'=>$cash->id,'counted'=>9400])->assertSessionHas('error');
  $this->assertSame(1,WorkEvent::where('kind','finance_mismatch')->count());
  $d=$this->props($u,'/finance')['closingToday'];
  $this->assertEquals(9500,$d['expected']); $this->assertEquals(-100,$d['diff']); $this->assertEquals(9400,$d['counted']);
  $this->actingAs($u)->post('/finance/daily-close',['account_id'=>$cash->id,'counted'=>9500])->assertSessionHas('success');
  $this->assertSame(1,DailyClosing::count());
  $this->actingAs($u)->post('/finance/payout-task')->assertSessionHas('success');
  // close previous month: back-dated entry / edit / void all refused
  $last=now('Asia/Dhaka')->subMonthNoOverflow();
  $this->entry($u,['amount'=>300,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'ভাড়া')->id,'txn_date'=>$last->copy()->startOfMonth()->toDateString()])->assertSessionHas('success');
  $old=FinanceTransaction::where('amount',300)->first();
  $this->actingAs($u)->post('/finance/close-month')->assertSessionHas('success');
  $this->assertSame($last->format('Y-m'),$this->props($u,'/finance/cash-flow')['closedThrough']);
  $this->entry($u,['amount'=>50,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id,'txn_date'=>$last->toDateString()])->assertSessionHas('error');
  $this->actingAs($u)->post("/finance/transactions/{$old->id}/void")->assertSessionHas('error');
  $this->actingAs($u)->patch("/finance/transactions/{$old->id}",['amount'=>301,'txn_date'=>$this->today(),'category_id'=>'','note'=>''])->assertSessionHas('error');
  $this->assertEquals(300,(float)$old->fresh()->amount);
  // finance settings (existing Settings route) really drive the dashboard
  $this->actingAs($u)->post('/settings/finance',['daily_closing'=>true,'advance_account_id'=>$bkash->id])->assertSessionHas('success');
  $this->assertTrue($this->props($u,'/finance')['dailyClosingOn']);
 }

 public function test_delivered_only_profit_bridge_dues_and_pl_single_truth(): void {
  [$b,$u]=$this->shop(); [$cash]=$this->accounts($b,$u);
  $m=CourierMethod::create(['business_id'=>$b->id,'name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'is_active'=>true,'credentials'=>['api_key'=>'k','api_secret'=>'s']]);
  $this->order($b->id,['status'=>'Delivered','delivered_at'=>now(),'courier_method_id'=>$m->id,'tracking_id'=>'SF1']);
  $this->order($b->id,['status'=>'Returned','returned_at'=>now(),'courier_method_id'=>$m->id,'tracking_id'=>'SF2','shipped_at'=>now()->subDays(3)]);
  $this->order($b->id,['status'=>'Processing','advance'=>200]); // never revenue
  $this->order($b->id,['status'=>'Cancelled']);
  $this->entry($u,['amount'=>100,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id]);
  $this->entry($u,['kind'=>'income','amount'=>50,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'অন্য আয়')->id]);
  $this->entry($u,['kind'=>'income','amount'=>9999,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'বিক্রি')->id]); // sales never double counted
  $p=$this->props($u,'/finance?period=month'); $f=$p['figures'];
  $this->assertEquals(1510,$f['sales']); $this->assertEquals(700,$f['productCost']);
  $this->assertEquals(60,$f['courierCharges']); $this->assertEquals(60,$f['returnLoss']);
  $this->assertEquals(100,$f['expenses']); $this->assertEquals(50,$f['otherIncome']);
  $this->assertEquals(1510+50-700-60-60-100,$f['profit']);
  $this->assertSame(1,$f['deliveredOrders']); $this->assertSame((int)round($f['profit']/1510*100),$f['margin']);
  $this->assertEquals(1310,$p['dues']); $this->assertSame(1,$p['duesCount']);
  $this->assertEquals(1510,$p['bridge']['sales']); $this->assertEquals(1450,$p['bridge']['still']);
  foreach(['today','week','month','last_month'] as $per) $this->props($u,"/finance?period={$per}");
  $this->assertEquals(0,$this->props($u,'/finance?period=last_month')['figures']['sales']);
  // P&L = the same figures, design names present, estimate toggle real
  $pl=$this->props($u,'/reports');
  $this->assertEquals(1510,$pl['kpis']['sales']); $this->assertEquals($f['profit'],$pl['kpis']['profit']);
  $this->assertEquals($f['profit'],$pl['kpis']['avg_profit']);
  $this->actingAs($u)->post('/reports/pl/estimate',['enabled'=>true])->assertSessionHas('success');
  $pl=$this->props($u,'/reports');
  foreach(['delivery_rate','pending_orders','expected_profit'] as $k) $this->assertArrayHasKey($k,$pl['estimate'],$k);
 }

 public function test_purchase_payroll_courier_pos_links_and_system_rows_locked(): void {
  [$b,$u]=$this->shop(); [$cash,$bkash,$bank]=$this->accounts($b,$u);
  // supplier payment through the real Purchase route: cash out, NOT P&L expense
  $sup=Supplier::create(['business_id'=>$b->id,'name'=>'Baburhat Textile','phone'=>'01711111111','terms_days'=>30]);
  $this->actingAs($u)->post("/suppliers/{$sup->id}/pay",['amount'=>5000,'account_id'=>$bank->id,'date'=>$this->today(),'note'=>''])->assertSessionHas('success');
  $pay=FinanceTransaction::where('source','purchase')->firstOrFail();
  $this->assertEquals(15000,$this->bal($bank));
  $this->assertEquals(0,$this->props($u,'/finance')['figures']['expenses']);
  $this->assertCount(1,$this->props($u,'/finance/cash-flow?source=supplier')['list']); // design filter name
  $this->actingAs($u)->post("/finance/transactions/{$pay->id}/void")->assertSessionHas('error');
  $this->actingAs($u)->patch("/finance/transactions/{$pay->id}",['amount'=>1,'txn_date'=>$this->today(),'category_id'=>'','note'=>''])->assertSessionHas('error');
  $this->assertEquals(5000,(float)$pay->fresh()->amount);
  // payroll row (posted by PayrollService, real run covered in HRM gate): P&L expense, locked
  $pr=app(FinanceService::class)->post($b->id,['account_id'=>$cash->id,'direction'=>'out','type'=>'expense','amount'=>8000,
   'category_id'=>$this->cat($b->id,'বেতন')->id,'source'=>'payroll','note'=>'Payroll - '.$this->today()],$u);
  $this->assertEquals(8000,$this->props($u,'/finance')['figures']['expenses']);
  $this->actingAs($u)->post("/finance/transactions/{$pr->id}/void")->assertSessionHas('error');
  // courier payout sync: idempotent, lands in the named account once
  $m=CourierMethod::create(['business_id'=>$b->id,'name'=>'Steadfast','courier_type'=>'STEADFAST','charge_inside_dhaka'=>60,'charge_outside_dhaka'=>120,'is_active'=>true,'credentials'=>['api_key'=>'k','api_secret'=>'s']]);
  $cp=CourierPayment::create(['business_id'=>$b->id,'courier_method_id'=>$m->id,'amount'=>1450,'date'=>$this->today(),'deposit_account'=>'Business Bank']);
  app(FinanceService::class)->syncCourierPayment($cp); app(FinanceService::class)->syncCourierPayment($cp->fresh());
  $this->assertSame(1,FinanceTransaction::where('source','courier')->count());
  $this->assertEquals(16450,$this->bal($bank));
  // POS sale through the real route: money in Finance once (source=pos per Decision 5), delivered revenue
  $prod=Product::create(['business_id'=>$b->id,'name'=>'Counter Shirt','sku'=>'CS-1','price'=>500,'cost'=>300,'stock_qty'=>10,'is_active'=>true]);
  $this->actingAs($u)->post('/pos',['items'=>[['product_id'=>$prod->id,'qty'=>2]],'payment_method'=>'Cash'])->assertRedirect();
  $this->assertSame(1,FinanceTransaction::where('source','pos')->where('amount',1000)->count());
  $this->assertEquals(1000,$this->props($u,'/finance')['figures']['sales']);
  // order advance idempotent + refund is not an expense
  $o=$this->order($b->id,['advance'=>200,'status'=>'Cancelled']);
  app(FinanceService::class)->syncOrderAdvance($o,$u); app(FinanceService::class)->syncOrderAdvance($o->fresh(),$u);
  $this->assertSame(1,FinanceTransaction::where('type','advance')->where('ref_id',$o->id)->count());
  app(FinanceService::class)->refundOrderAdvance($o,$u); app(FinanceService::class)->refundOrderAdvance($o,$u);
  $this->assertSame(1,FinanceTransaction::where('type','advance_refund')->count());
  $this->assertEquals(8000,$this->props($u,'/finance')['figures']['expenses']);
 }

 public function test_staff_entry_only_sees_no_balance_and_no_permission_is_blocked(): void {
  [$b,$u]=$this->shop(); [$cash]=$this->accounts($b,$u);
  $mk=function(array $fin,string $access) use ($b){
   $role=Role::create(['business_id'=>$b->id,'name'=>'R '.uniqid(),'permissions'=>[
    'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
    'finance'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$fin)]]);
   return User::factory()->create(['business_id'=>$b->id,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true,'finance_access'=>$access]);
  };
  $entryStaff=$mk(['view'=>true,'edit'=>true],'entry');
  $p=$this->props($entryStaff,'/finance');
  $this->assertFalse($p['canSee']); $this->assertNotEmpty($p['accounts']); // can still pick an account
  $this->assertNull($p['accounts'][0]['balance']);
  $this->assertNull($this->props($entryStaff,'/finance/accounts')['accounts'][0]['balance']);
  $this->assertNull($this->props($entryStaff,'/finance/cash-flow')['accounts'][0]['balance']);
  $this->entry($entryStaff,['amount'=>250,'account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Packaging')->id])->assertSessionHas('success');
  $this->assertEquals(9750,$this->bal($cash));
  $none=$mk([],'entry');
  $this->actingAs($none)->get('/finance')->assertForbidden();
  $this->entry($none,['account_id'=>$cash->id])->assertForbidden();
  $viewOnly=$mk(['view'=>true],'entry');
  $this->entry($viewOnly,['account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id])->assertForbidden();
  $this->actingAs($viewOnly)->get('/finance/income-expense/export')->assertForbidden();
 }

 public function test_admin_own_shop_and_view_as_full_power_zero_balance_seller_view_only(): void {
  [$b,$u]=$this->shop(); [$cash]=$this->accounts($b,$u);
  $admin=User::factory()->create(['is_platform_admin'=>true,'business_id'=>null]);
  foreach(['/finance','/finance/accounts','/finance/income-expense','/finance/cash-flow'] as $url)
   $this->actingAs($admin)->get($url)->assertOk();
  // admin creates in his own shop, no points anywhere near it
  $this->actingAs($admin)->post('/finance/accounts',['name'=>'Admin Cash','type'=>'cash','opening_balance'=>1000])->assertSessionHas('success');
  // view-as the seller: full power, even at seller zero balance, seller points untouched
  BusinessWallet::where('business_id',$b->id)->update(['balance'=>0]);
  $s=[\App\Support\ShopContext::SESSION_BUSINESS=>$b->id,\App\Support\ShopContext::SESSION_ADMIN=>$admin->id,\App\Support\ShopContext::SESSION_STARTED=>now()->timestamp];
  $this->actingAs($admin)->withSession($s)->get('/finance')->assertOk();
  $this->actingAs($admin)->withSession($s)->post('/finance/transactions',['kind'=>'expense','amount'=>111,'account_id'=>$cash->id,
   'category_id'=>$this->cat($b->id,'Ad')->id,'txn_date'=>$this->today()])->assertSessionHas('success');
  $this->assertEquals(9889,$this->bal($cash));
  $this->assertSame(0,(int)BusinessWallet::where('business_id',$b->id)->value('balance'));
  // zero-balance seller: pages load, every write refused, nothing changes
  $this->props($u,'/finance');
  $this->entry($u,['account_id'=>$cash->id,'category_id'=>$this->cat($b->id,'Ad')->id])->assertSessionHas('error');
  $this->actingAs($u)->post('/finance/accounts',['name'=>'Nope','type'=>'cash','opening_balance'=>1])->assertSessionHas('error');
  $this->assertEquals(9889,$this->bal($cash)); $this->assertSame(3,FinanceAccount::where('business_id',$b->id)->count());
 }
}
