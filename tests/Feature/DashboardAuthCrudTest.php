<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,Customer,FinanceAccount,FinanceCategory,FinanceTransaction,Order,OrderActivity,OrderItem,PointPack,Product,SellerPayment,SellerPaymentClaim,TokenLedger,User,WorkTask};
use App\Services\PlatformDynamicSettings;
use Carbon\Carbon;
use App\Notifications\ResetPasswordNotification as ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Hash,Notification};
use Tests\TestCase;

/**
 * Dashboard + Auth full gate 2026-12-20. The EXISTING DashboardController /
 * DashboardStatsService / PlatformHomeService and the Breeze auth controllers
 * driven with the redesign's exact prop names (Dashboard.jsx my/history/ov/dc/
 * ops/prod/mkt/team/act/billing, Platform/Dashboard.jsx stats, Auth/Register
 * useForm payload, Auth/Login payload) and the four gates around them
 * (approval, store setup, zero-balance view-only, platform maintenance /
 * registration switch). Money: revenue = Delivered grand_total, pre-connect
 * history only in the history card, booked value = Cancelled excluded (the
 * one definition PlatformHomeService states). Dashboard profit still reads
 * delivery_charge - the dashboard-vs-P&L courier-cost question is the owner's
 * pending decision and is NOT decided here. Register steps 3-4 stay
 * preview-only for the same reason.
 */
class DashboardAuthCrudTest extends TestCase {
 use RefreshDatabase;
 private User $owner; private User $other; private User $admin; private int $seq=0;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  DB::table('businesses')->insert([
   ['id'=>1,'name'=>'Fashion Shop','public_id'=>'fashion','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>2,'name'=>'Other Shop','public_id'=>'other','status'=>'approved','created_at'=>now(),'updated_at'=>now()]]);
  foreach([1,2] as $biz){
   DB::table('storefronts')->insert(['business_id'=>$biz,'subdomain'=>'sf-'.$biz.'-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
   BusinessWallet::create(['business_id'=>$biz,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
  }
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner','email'=>'owner@example.com']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function dhaka(string $s): Carbon { return Carbon::parse($s,'Asia/Dhaka')->utc(); }
 private function order(string $status,float $total,array $over=[]): Order {
  $this->seq++; $noon=$this->dhaka('2026-12-20 10:00');
  return Order::create(array_merge(['business_id'=>1,'invoice_no'=>'DA'.(6000+$this->seq),
   'customer_name'=>'Buyer '.$this->seq,'customer_phone'=>'01712345678','source'=>'WEB',
   'status'=>$status,'subtotal'=>$total,'grand_total'=>$total,'advance'=>0,'delivery_charge'=>0,
   'created_at'=>$noon,'updated_at'=>$noon,'approved_at'=>$noon],$over));
 }
 private function pack(array $over=[]): PointPack {
  return PointPack::create(array_merge(['name'=>'Growth '.uniqid(),'price_bdt'=>2500,'credits'=>2000,
   'validity_type'=>'monthly','is_active'=>true],$over));
 }

 private function seedShop(): void {
  $panjabi=Product::create(['business_id'=>1,'name'=>'Panjabi','sku'=>'PJ-1','price'=>1000,'cost'=>700,'stock_qty'=>3,'alert_qty'=>5,'is_active'=>true]);
  $shirt=Product::create(['business_id'=>1,'name'=>'Shirt','sku'=>'SH-1','price'=>1000,'cost'=>400,'stock_qty'=>20,'alert_qty'=>5,'is_active'=>true]);
  Product::create(['business_id'=>1,'name'=>'Cap','sku'=>'CP-1','price'=>300,'cost'=>100,'stock_qty'=>0,'alert_qty'=>2,'is_active'=>true]);
  Product::create(['business_id'=>1,'name'=>'Hidden','sku'=>'H-1','price'=>300,'cost'=>100,'stock_qty'=>0,'alert_qty'=>2,'is_active'=>false]);
  $a=Customer::create(['business_id'=>1,'name'=>'Farhana','phone'=>'01712345678','district'=>'Dhaka']);
  $b=Customer::create(['business_id'=>1,'name'=>'Rahim','phone'=>'01812345678','district'=>'Dhaka']);
  Customer::create(['business_id'=>1,'name'=>'Never','phone'=>'01912345678','district'=>'Khulna']);
  $item=fn(Order $o,Product $p,int $qty,float $cost)=>OrderItem::create(['order_id'=>$o->id,'product_id'=>$p->id,
   'name'=>$p->name,'sku'=>$p->sku,'qty'=>$qty,'price'=>1000,'cost'=>$cost]);
  $today=$this->dhaka('2026-12-20 10:00'); $yest=$this->dhaka('2026-12-19 10:00');
  $d1=$this->order('Delivered',2000,['delivery_charge'=>60,'shipped_at'=>$today,'customer_id'=>$a->id,'processed_by'=>$this->owner->id]);
  $item($d1,$panjabi,2,700);
  $d2=$this->order('Delivered',1000,['source'=>'FB','customer_id'=>$b->id]); $item($d2,$shirt,1,400);
  $r=$this->order('Returned',500); $item($r,$panjabi,1,700);
  $this->order('Cancelled',900);
  $this->order('Pending',700,['approved_at'=>null]);
  $this->order('Processing',800,['source'=>'DIRECT','customer_id'=>$a->id,'processed_by'=>$this->owner->id]);
  $this->order('Shipped',1200,['shipped_at'=>$today]);
  $this->order('Incomplete',300,['source'=>'INCOMPLETE_ORDER','approved_at'=>null]);
  $y=$this->order('Delivered',1000,['delivery_charge'=>50,'created_at'=>$yest,'updated_at'=>$yest,'approved_at'=>$yest]);
  $item($y,$shirt,1,500);
  // pre-connect Woo history: the card only, never the main numbers
  $old=$this->dhaka('2026-10-01 10:00');
  $this->order('Delivered',100000,['is_history'=>true,'created_at'=>$old,'updated_at'=>$old,'approved_at'=>$old]);
  $this->order('Returned',5000,['is_history'=>true,'created_at'=>$old,'updated_at'=>$old,'approved_at'=>$old]);
  $this->order('Cancelled',7000,['is_history'=>true,'created_at'=>$old,'updated_at'=>$old,'approved_at'=>null]);
  $this->order('Delivered',77777,['business_id'=>2]); // other shop never leaks in
  WorkTask::create(['business_id'=>1,'rule_key'=>'pending_stuck','title'=>'Stuck','priority'=>'critical','status'=>'open']);
  WorkTask::create(['business_id'=>1,'rule_key'=>'ready_to_ship','title'=>'RTS','priority'=>'normal','status'=>'in_progress']);
  WorkTask::create(['business_id'=>1,'rule_key'=>'pending_stuck','title'=>'Done','priority'=>'critical','status'=>'done']);
  WorkTask::create(['business_id'=>2,'rule_key'=>'pending_stuck','title'=>'Foreign','priority'=>'critical','status'=>'open']);
  OrderActivity::create(['order_id'=>$d1->id,'text'=>'Order delivered','created_at'=>$today]);
  $cat=FinanceCategory::create(['business_id'=>1,'name'=>'Ad','kind'=>'expense','is_system'=>false,'sort'=>0]);
  $acc=FinanceAccount::create(['business_id'=>1,'name'=>'Cash','type'=>'cash','active'=>true]);
  foreach([['2026-12-20',250],['2026-12-19',999]] as [$date,$amt])
   FinanceTransaction::create(['business_id'=>1,'account_id'=>$acc->id,'direction'=>'out','type'=>'expense',
    'amount'=>$amt,'category_id'=>$cat->id,'txn_date'=>$date,'source'=>'manual']);
 }

 public function test_seller_dashboard_exact_numbers_today(): void {
  $this->seedShop();
  $p=$this->props($this->owner,'/dashboard');
  $my=$p['my'];
  $this->assertSame('2026-12-20',$my['from']); $this->assertTrue($my['is_today']);
  // approved cohort today: 2 Delivered + Returned + Cancelled + Processing + Shipped
  $this->assertSame(6,$my['kpis']['orders']['value']); $this->assertSame(1,$my['kpis']['orders']['prev']);
  $this->assertEquals(3000,$my['kpis']['revenue']['value'],'Delivered grand_total only');
  $this->assertEquals(1000,$my['kpis']['revenue']['prev']);
  $this->assertEquals(1140,$my['kpis']['profit']['value'],'3000 - (1400+60) - 400, delivery_charge basis');
  $this->assertEquals(4000,$my['revenue_all_time'],'history 100000 and the other shop stay out');
  $this->assertSame(1,$my['pending_web']);
  $src=collect($my['sources'])->keyBy('label');
  $this->assertSame(4,$src['WEB']['count']);
  $this->assertEquals(3700,$src['WEB']['value'],'booked = Cancelled excluded, Returned was booked (2000+500+1200)');
  $this->assertEquals(1000,$src['FB']['value']); $this->assertEquals(800,$src['DIRECT']['value']);
  $chan=collect($my['channels'])->keyBy('label');
  $this->assertEquals(3700,$chan['Website']['value']); $this->assertEquals(1000,$chan['Social']['value']);
  $this->assertSame(8,collect($my['counts30'])->last()['created']);
  $this->assertSame(2,collect($my['counts30'])->last()['sent']);
  $this->assertSame('Panjabi',$my['top_products'][0]['name']); $this->assertSame(3,$my['top_products'][0]['qty']);
  // history card = imported pre-connect totals
  $this->assertSame(3,$p['history']['orders']); $this->assertEquals(105000,$p['history']['booked_value']);
  $this->assertEquals(100000,$p['history']['revenue']); $this->assertSame(1,$p['history']['returned']);
  $ov=$p['ov'];
  $this->assertSame(8,$ov['received']); $this->assertSame(4,$ov['approved']);
  $this->assertSame(1,$ov['processing']); $this->assertSame(1,$ov['shipped']); $this->assertSame(2,$ov['delivered']);
  $this->assertSame(1,$ov['cancelled']); $this->assertSame(13,$ov['cancelled_pct']);
  $this->assertSame(1,$ov['returned']); $this->assertSame(1,$ov['incomplete']); $this->assertSame(5,$ov['web']);
  $this->assertEquals(3000,$ov['revenue']); $this->assertEquals(1000,$ov['revenue_prev']);
  $this->assertEquals(60,$ov['courier_cost']); $this->assertSame(2,$ov['sent']);
  $this->assertEquals(250,$ov['ad_spend'],'today Ad expense only');
  $this->assertEquals(250,$p['mkt']['ad_spend'],'Marketing tab must agree with Overview, never a hard-coded 0');
  $this->assertEquals(1000,$p['mkt']['ad_revenue'],'Delivered FB order, the Ads module definition');
  $this->assertSame(2,$p['dc']['open_tasks']); $this->assertSame(1,$p['dc']['critical_open']);
  $this->assertSame('major',$p['dc']['verdict']);
  $stuck=collect($p['ops']['stuck'])->keyBy('label');
  $this->assertSame(1,$stuck['Web orders stuck']['count']); $this->assertSame(1,$stuck['RTS not sent']['count']);
  $this->assertSame(2,$p['ops']['not_sent_total'],'Pending + Processing');
  $this->assertSame(2,$p['prod']['low_count'],'Panjabi 3<=5 and Cap 0, inactive Hidden out');
  $this->assertSame(23,$p['prod']['low_total_stock']); $this->assertSame(5,$p['prod']['total_sold']);
  $this->assertSame('Panjabi',$p['prod']['top'][0]['name']); $this->assertSame(3,$p['prod']['top'][0]['qty']);
  $this->assertSame(1,count($p['team']['agents']));
  $this->assertSame(2,$p['team']['agents'][0]['processed']); $this->assertSame(50,$p['team']['agents'][0]['processing_pct']);
  $this->assertEquals(2000,$p['team']['agents'][0]['revenue']);
  $c=$p['team']['customers'];
  $this->assertSame([3,1,1,1],[$c['total'],$c['repeat'],$c['one'],$c['none']]);
  $this->assertSame([5,1,8,2],[$p['act']['web_day'],$p['act']['inc_day'],$p['act']['created_day'],$p['act']['sent_day']]);
  $this->assertSame('Order delivered',$p['act']['feed'][0]['text']);
  $this->assertSame(50,$p['billing']['balance']); $this->assertFalse($p['billing']['blocked']);
  // created basis counts every order created today, pending included
  $p2=$this->props($this->owner,'/dashboard?basis=created');
  $this->assertSame(8,$p2['my']['kpis']['orders']['value']);
  // month range reads the same definitions over the whole window
  $p3=$this->props($this->owner,'/dashboard?from=2026-12-01&to=2026-12-20');
  $this->assertSame(9,$p3['ov']['received']); $this->assertEquals(4000,$p3['ov']['revenue']);
  $this->assertEquals(1249,$p3['ov']['ad_spend']);
  // a future / reversed / absurd range is clamped, never a 500
  $this->actingAs($this->owner)->get('/dashboard?from=2027-06-01&to=2026-01-01')->assertOk();
  $this->actingAs($this->owner)->get('/dashboard?from=garbage&basis=nope')->assertOk();
 }

 public function test_empty_shop_zeros_and_earnings_dhaka_month(): void {
  $p=$this->props($this->other,'/dashboard');
  $this->assertNull($p['history']); $this->assertSame(0,$p['my']['kpis']['orders']['value']);
  $this->assertEquals(0,$p['ov']['revenue']); $this->assertSame(0,$p['ov']['cancelled_pct']);
  $this->assertSame(100,$p['dc']['confidence']); $this->assertSame('none',$p['dc']['verdict']);
  $this->assertSame([],$p['act']['feed']); $this->assertSame(0,$p['prod']['low_count']);
  // 1 Dec 02:00 Dhaka is still 30 Nov in UTC - it belongs to December
  $edge=$this->dhaka('2026-12-01 02:00');
  $this->order('Delivered',600,['created_at'=>$edge,'updated_at'=>$edge,'approved_at'=>$edge]);
  $this->order('Delivered',99999,['is_history'=>true]);
  $this->order('Returned',5000);
  $j=$this->actingAs($this->owner)->getJson('/dashboard/earnings')->assertOk()->json();
  $this->assertSame(2026,$j['year']); $this->assertCount(12,$j['months']);
  $this->assertEquals(0,$j['months'][10]['revenue'],'November must not steal the Dhaka 1 Dec order');
  $this->assertEquals(600,$j['months'][11]['revenue'],'history and Returned out');
 }

 public function test_admin_dashboard_counts_own_shop_excluded(): void {
  DB::table('businesses')->insert([
   ['id'=>3,'name'=>'Scalenow Bd','public_id'=>'scalenow-admin','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>4,'name'=>'Pending Shop','public_id'=>'pending','status'=>'pending','created_at'=>now(),'updated_at'=>now()]]);
  $this->order('Delivered',2000); $this->order('Cancelled',900); $this->order('Pending',700,['approved_at'=>null]);
  $this->order('Delivered',9999,['business_id'=>3]); // admin's own test order is not platform trade
  SellerPayment::create(['business_id'=>1,'amount'=>2500,'method'=>'bKash','note'=>'Growth pack purchase','paid_at'=>now()]);
  SellerPayment::create(['business_id'=>1,'amount'=>500,'method'=>'bKash','note'=>'Manual top up note','paid_at'=>now()]);
  SellerPayment::create(['business_id'=>2,'amount'=>1000,'method'=>'Nagad','note'=>'Lite pack purchase','paid_at'=>$this->dhaka('2026-11-10 10:00')]);
  TokenLedger::create(['business_id'=>1,'kind'=>'purchase','amount'=>2000,'balance_after'=>2000]);
  TokenLedger::create(['business_id'=>1,'kind'=>'order','amount'=>-3,'balance_after'=>1997]);
  $pack=$this->pack(['name'=>'Growth Pack']);
  BusinessWallet::where('business_id',1)->update(['pack_id'=>$pack->id]);
  $page=$this->actingAs($this->admin)->get('/dashboard')->assertOk()->viewData('page');
  $this->assertSame('Platform/Dashboard',$page['component']);
  $s=$page['props']['stats'];
  $this->assertSame(3,$s['sellers'],'own shop never counts as a seller');
  $this->assertSame(1,$s['pending_approvals']); $this->assertSame(3,$s['new_today']);
  $this->assertSame(3,$s['orders_total'],'admin own-shop order out of platform orders');
  $this->assertEquals(2700,$s['sales_total'],'booked, Cancelled and own shop out');
  $this->assertEquals(3500,$s['income_total'],'package payments only, manual 500 out');
  $this->assertEquals(2500,$s['income_month']); $this->assertSame(2000,$s['points_sold']);
  $this->assertSame(1,collect($page['props']['packages'])->firstWhere('name','Growth Pack')['sellers']);
  $this->actingAs($this->admin)->get('/admin')->assertOk();
  $this->actingAs($this->owner)->get('/admin')->assertForbidden();
 }

 public function test_register_full_flow_claim_created_points_not_credited(): void {
  $pack=$this->pack(['name'=>'Growth Pack','price_bdt'=>2500,'credits'=>2000]);
  $this->pack(['name'=>'Retired Pack','is_active'=>false]);
  $p=$this->get('/register')->assertOk()->viewData('page')['props'];
  $names=collect($p['packs'])->pluck('name')->all();
  $this->assertContains('Growth Pack',$names,'a pack just added in DB shows at once - dynamic, never hard-coded');
  $this->assertNotContains('Retired Pack',$names,'inactive hidden');
  $this->assertEquals(2500,collect($p['packs'])->firstWhere('name','Growth Pack')['price_bdt']);
  // exactly the design useForm payload
  $this->post('/register',['name'=>'New Seller','shop_name'=>'New Fashion','email'=>'new@example.com',
   'mobile'=>'+880 1812-345678','password'=>'secret-pass-1','password_confirmation'=>'secret-pass-1','pack_id'=>$pack->id])
   ->assertRedirect('/dashboard');
  $this->assertAuthenticated();
  $biz=Business::where('name','New Fashion')->firstOrFail();
  $this->assertSame('pending',$biz->status,'approval is the owner job only');
  $claim=SellerPaymentClaim::where('business_id',$biz->id)->firstOrFail();
  $this->assertSame('pending_payment',$claim->status); $this->assertEquals(2500,$claim->amount_bdt);
  $this->assertSame(2000,$claim->pack_credits);
  $this->assertSame(0,(int)(BusinessWallet::where('business_id',$biz->id)->value('balance')??0),'no points before approval');
  $this->assertSame('01812345678',app(\App\Services\SettingsService::class)->get("business.{$biz->id}.mobile"));
  // pending: status page + paying stay open, the shop does not
  $this->get('/dashboard')->assertRedirect(route('account.status'));
  $this->get('/orders')->assertRedirect(route('account.status'));
  $this->get('/account/status')->assertOk();
  $this->get('/billing')->assertOk();
  $this->get("/billing/pay/{$claim->id}")->assertOk(); // paying must never deadlock
  $this->post("/billing/pay/{$claim->id}/complete",['wallet_number'=>'01812345678'])->assertRedirect('/billing');
  $this->assertSame('pending_review',$claim->fresh()->status);
  $this->assertSame(0,(int)(BusinessWallet::where('business_id',$biz->id)->value('balance')??0),'still no points until the owner approves');
 }

 public function test_register_honest_errors(): void {
  $pack=$this->pack(); $dead=$this->pack(['is_active'=>false]);
  $base=['name'=>'X Seller','shop_name'=>'X Shop','email'=>'x@example.com','mobile'=>'01812345678',
   'password'=>'secret-pass-1','password_confirmation'=>'secret-pass-1','pack_id'=>$pack->id];
  $this->post('/register',array_merge($base,['email'=>'owner@example.com']))->assertSessionHasErrors('email');
  $this->post('/register',array_merge($base,['mobile'=>'12345']))->assertSessionHasErrors('mobile');
  $this->post('/register',array_merge($base,['mobile'=>'not-a-number']))->assertSessionHasErrors('mobile');
  $this->post('/register',array_merge($base,['pack_id'=>'']))->assertSessionHasErrors('pack_id');
  $this->post('/register',array_merge($base,['pack_id'=>$dead->id]))->assertSessionHasErrors('pack_id');
  $this->post('/register',array_merge($base,['password_confirmation'=>'different-1']))->assertSessionHasErrors('password');
  // (a 7th try in a minute is the throttle, not validation)
  $this->assertSame(0,Business::where('name','X Shop')->count(),'a refused signup creates nothing');
  $this->assertGuest();
 }

 public function test_login_logout_and_guest_roads(): void {
  $this->get('/dashboard')->assertRedirect(route('login'));
  $this->get('/login')->assertRedirect('/admin/login');
  $this->get('/admin/login')->assertOk();
  $this->post('/admin/login',['email'=>'owner@example.com','password'=>'wrong-password','remember'=>false])
   ->assertSessionHasErrors('email');
  $this->assertGuest();
  $this->post('/admin/login',['email'=>'owner@example.com','password'=>'password','remember'=>false])
   ->assertRedirect('/dashboard');
  $this->assertAuthenticatedAs($this->owner);
  $this->post('/logout')->assertRedirect('/');
  $this->assertGuest();
  $this->get('/dashboard')->assertRedirect(route('login'));
 }

 public function test_password_reset_faked_mail_and_unknown_email(): void {
  Notification::fake();
  $this->get('/forgot-password')->assertOk();
  $this->post('/forgot-password',['email'=>'nobody@example.com'])->assertSessionHas('status');
  Notification::assertNothingSent(); // same answer, no account revealed
  $this->post('/forgot-password',['email'=>'owner@example.com'])->assertSessionHas('status');
  $token=null;
  Notification::assertSentTo($this->owner,ResetPassword::class,function($n) use (&$token){ $token=$n->token; return true; });
  $this->get("/reset-password/{$token}?email=owner@example.com")->assertOk();
  $this->post('/reset-password',['token'=>'bogus','email'=>'owner@example.com',
   'password'=>'brand-new-pass-1','password_confirmation'=>'brand-new-pass-1'])->assertSessionHasErrors('email');
  $this->post('/reset-password',['token'=>$token,'email'=>'owner@example.com',
   'password'=>'brand-new-pass-1','password_confirmation'=>'brand-new-pass-1'])->assertRedirect(route('login'));
  $this->post('/admin/login',['email'=>'owner@example.com','password'=>'password'])->assertSessionHasErrors('email');
  $this->post('/admin/login',['email'=>'owner@example.com','password'=>'brand-new-pass-1'])->assertRedirect('/dashboard');
 }

 public function test_first_time_lock_until_store_exists_admin_never_locked(): void {
  DB::table('businesses')->insert(['id'=>5,'name'=>'Fresh Shop','public_id'=>'fresh','status'=>'approved','created_at'=>now(),'updated_at'=>now()]);
  BusinessWallet::create(['business_id'=>5,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
  $fresh=User::factory()->create(['business_id'=>5,'is_owner'=>true]);
  foreach(['/dashboard','/orders','/customers','/profile','/settings','/support'] as $url)
   $this->actingAs($fresh)->get($url)->assertRedirect(route('storefront.setup'));
  $this->actingAs($fresh)->get('/storefront/setup')->assertOk();
  $this->actingAs($fresh)->get('/storefront/wizard')->assertOk();
  $this->actingAs($fresh)->get('/billing')->assertOk(); // paying never deadlocks
  $this->actingAs($this->admin)->get('/dashboard')->assertOk();
  $this->actingAs($this->admin)->get('/storefront/wizard')->assertOk();
  // store exists -> everything opens
  DB::table('storefronts')->updateOrInsert(['business_id'=>5],['subdomain'=>'fresh-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
  $this->actingAs($fresh)->get('/dashboard')->assertOk();
  $this->actingAs($fresh)->get('/orders')->assertOk();
  $this->actingAs($fresh)->get('/profile')->assertOk();
 }

 public function test_zero_balance_view_only_pages_open_account_keeping_open(): void {
  BusinessWallet::where('business_id',1)->update(['balance'=>0]);
  foreach(['/dashboard','/orders','/customers','/billing','/profile','/storefront/setup'] as $url)
   $this->actingAs($this->owner)->get($url)->assertOk();
  $p=$this->props($this->owner,'/dashboard');
  $this->assertTrue($p['billing']['blocked']); $this->assertSame(0,$p['billing']['balance']);
  $this->actingAs($this->owner)->from('/customers')->post('/customers',
   ['name'=>'Blocked','phone'=>'01712345678','address'=>'','district'=>''])
   ->assertRedirect('/customers')->assertSessionHas('error');
  $this->assertSame(0,Customer::where('business_id',1)->count(),'view-only creates nothing');
  // the way out stays open: a pack claim, and account-keeping
  $pack=$this->pack();
  $this->actingAs($this->owner)->post('/billing/claims',['pack_id'=>$pack->id])->assertSessionHas('success');
  $this->actingAs($this->owner)->patch('/profile',['name'=>'Renamed Owner','email'=>'owner@example.com'])
   ->assertRedirect(route('profile.edit'));
  $this->assertSame('Renamed Owner',$this->owner->fresh()->name);
  $this->actingAs($this->owner)->put('/password',['current_password'=>'password',
   'password'=>'changed-pass-1','password_confirmation'=>'changed-pass-1'])->assertSessionHasNoErrors();
  $this->assertTrue(Hash::check('changed-pass-1',$this->owner->fresh()->password),'zero balance must not trap the password');
  // admin is never gated and never charged
  $this->flushSession();
  $this->actingAs($this->admin)->get('/dashboard')->assertOk();
 }

 public function test_maintenance_and_registration_closed(): void {
  app(PlatformDynamicSettings::class)->save('branding',['maintenance_mode'=>true,'maintenance_message'=>'Back soon']);
  $this->get('/')->assertStatus(503)->assertSee('Back soon');
  $this->actingAs($this->owner)->get('/dashboard')->assertStatus(503);
  $this->actingAs($this->admin)->get('/dashboard')->assertOk();
  $this->post('/logout');
  $this->get('/admin/login')->assertOk(); // a signed-out admin must still get in
  $this->get('/forgot-password')->assertOk();
  $this->get('/up')->assertOk();
  app(PlatformDynamicSettings::class)->save('branding',['maintenance_mode'=>false,'registration_open'=>false]);
  $this->get('/register')->assertForbidden();
  $pack=$this->pack();
  $this->post('/register',['name'=>'Late','shop_name'=>'Late Shop','email'=>'late@example.com','mobile'=>'01812345678',
   'password'=>'secret-pass-1','password_confirmation'=>'secret-pass-1','pack_id'=>$pack->id])->assertForbidden();
  $this->assertSame(0,Business::where('name','Late Shop')->count());
  $this->get('/admin/login')->assertOk();
  $this->actingAs($this->owner)->get('/dashboard')->assertOk();
 }

 public function test_profile_support_task_and_account_pages(): void {
  $this->actingAs($this->owner)->get('/support')->assertRedirect('/module/support');
  $this->actingAs($this->owner)->get('/module/support')->assertOk();
  $this->actingAs($this->owner)->get('/module/task')->assertRedirect('/tasks/board');
  $this->actingAs($this->owner)->get('/tasks/board')->assertOk();
  $this->actingAs($this->owner)->get('/module/whatever')->assertNotFound();
  $this->actingAs($this->owner)->get('/account')->assertRedirect('/profile');
  $this->actingAs($this->admin)->get('/module/support')->assertOk();
  $this->actingAs($this->admin)->get('/profile')->assertOk();
  $this->actingAs($this->owner)->get('/account/status')->assertRedirect('/dashboard'); // approved
  $p=$this->props($this->owner,'/profile');
  $this->assertSame('Fashion Shop',$p['shopName']);
  $this->actingAs($this->owner)->patch('/profile',['name'=>'Shop Owner','email'=>$this->other->email])
   ->assertSessionHasErrors('email');
  $this->actingAs($this->owner)->patch('/profile',['name'=>'New Name','email'=>'moved@example.com'])
   ->assertRedirect(route('profile.edit'));
  $this->assertSame('moved@example.com',$this->owner->fresh()->email);
  $this->assertNull($this->owner->fresh()->email_verified_at,'a changed email is unverified again');
  // wrong current password changes nothing
  $this->actingAs($this->owner)->put('/password',['current_password'=>'nope-nope',
   'password'=>'changed-pass-1','password_confirmation'=>'changed-pass-1'])->assertSessionHasErrors('current_password');
  $this->assertTrue(Hash::check('password',$this->owner->fresh()->password));
 }
}
