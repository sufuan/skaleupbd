<?php
namespace Tests\Feature;
use App\Models\{BusinessWallet,Customer,CustomerUpload,IpPhoneBlock,Order,Role,User};
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Customers full gate 2026-12-20. The EXISTING CustomersController driven
 * with the redesign's EXACT payloads and prop names (Customers/Index add
 * modal + segment lib step10Modules classifyCustomer/filterCustomersList,
 * Customers/Show edit form + block/delete, Customers/Upload CSV preview
 * parser columns Name,Phone,Address,District). The design has no notes,
 * tags, groups, multiple addresses, export button, pagination UI or
 * courier-network card - segments are client-side over the whole list,
 * success rate is this shop's own Delivered/(Delivered+Returned).
 */
class CustomersCrudTest extends TestCase {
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
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function cust(array $over=[]): Customer {
  $this->seq++;
  return Customer::create(array_merge(['business_id'=>1,'name'=>'Customer '.$this->seq,
   'phone'=>'017100000'.str_pad((string)$this->seq,2,'0',STR_PAD_LEFT),'address'=>'House '.$this->seq.', Mirpur','district'=>'Dhaka'],$over));
 }
 private function order(Customer $c,string $status,float $total,array $over=[]): Order {
  $this->seq++;
  return Order::create(array_merge(['business_id'=>$c->business_id,'invoice_no'=>'CU'.(5000+$this->seq),
   'customer_id'=>$c->id,'customer_name'=>$c->name,'customer_phone'=>$c->phone,'source'=>'DIRECT',
   'status'=>$status,'subtotal'=>$total,'grand_total'=>$total,'advance'=>0],$over));
 }
 private function row(array $p,int $id): array { return collect($p['customers'])->firstWhere('id',$id); }

 public function test_list_props_returned_due_rate_stats_sort_and_isolation(): void {
  $a=$this->cust(['name'=>'Farhana Akter','phone'=>'01712345678']);
  $this->order($a,'Delivered',1000); $this->order($a,'Delivered',2000);
  $this->order($a,'Returned',500); $this->order($a,'Pending',700); $this->order($a,'Cancelled',900);
  $b=$this->cust(['name'=>'New Buyer','phone'=>'01812345678','district'=>'Khulna']);
  $this->order($b,'Shipped',4000); // in transit: no rate yet, no spent, NOT returned
  $c=$this->cust(['name'=>'Counter Due','phone'=>'01912345678']);
  $this->order($c,'Delivered',1500,['source'=>'POS','advance'=>600]); // POS due 900
  $this->order($c,'Delivered',1000,['advance'=>0]); // COD delivered is courier-collected, not a due
  $d=$this->cust(['name'=>'Never Ordered','phone'=>'01612345678']);
  // the anonymous POS walk-in aggregate (empty phone) is not a customer
  $w=$this->cust(['name'=>'Walk-in Customer','phone'=>'']);
  $this->order($w,'Delivered',99999,['source'=>'POS','advance'=>99999]);
  $f=$this->cust(['business_id'=>2,'name'=>'Foreign','phone'=>'01712345678']); // same phone, other shop
  $this->order($f,'Delivered',77777);

  $p=$this->props($this->owner,'/customers');
  $this->assertSame(4,$p['stats']['total']); $this->assertCount(4,$p['customers']);
  $r=$this->row($p,$a->id);
  $this->assertSame(5,$r['orders']); $this->assertSame(2,$r['delivered']);
  $this->assertSame(1,$r['returned'],'pending/cancelled must not read as returned');
  $this->assertSame(67,$r['success_rate']); $this->assertEquals(3000,$r['spent']);
  $this->assertEquals(0,$r['due']); $this->assertFalse($r['blacklisted']);
  $this->assertSame('20 Dec 2026',$r['last_order']); $this->assertSame('Dhaka',$r['district']);
  $r=$this->row($p,$b->id);
  $this->assertNull($r['success_rate'],'no decided outcome = no rate, never 0%');
  $this->assertSame(0,$r['returned']); $this->assertEquals(0,$r['spent']);
  $r=$this->row($p,$c->id);
  $this->assertEquals(900,$r['due'],'POS counter due only, same definition as POS list total_due');
  $this->assertEquals(2500,$r['spent']); $this->assertSame(100,$r['success_rate']);
  $r=$this->row($p,$d->id);
  $this->assertSame(0,$r['orders']); $this->assertNull($r['last_order']); $this->assertNull($r['success_rate']);
  // delivered money only: (3000+2500) over 4 delivered orders / 4 customers
  $this->assertSame(1375,$p['stats']['aov']); $this->assertSame(1375,$p['stats']['clv']);
  // sort: total spent desc, zero-spent last (also on SQLite null ordering)
  $this->assertSame([$a->id,$c->id],array_slice(collect($p['customers'])->pluck('id')->all(),0,2));
  // other shop sees only its own, same phone is a different person there
  $p2=$this->props($this->other,'/customers');
  $this->assertSame([$f->id],collect($p2['customers'])->pluck('id')->all());
 }

 public function test_search_matches_design_fields_and_phone_forms(): void {
  $a=$this->cust(['name'=>'Farhana Akter','phone'=>'01712345678','address'=>'House 5, Dhanmondi','district'=>'Dhaka']);
  $b=$this->cust(['name'=>'Rahim Uddin','phone'=>'01898765432','address'=>'Agrabad','district'=>'Chattogram']);
  $this->cust(['name'=>'100% Genuine','phone'=>'01911111111']);
  foreach(['farhana','0171234','+8801712345678','8801712345678','1712345678','Dhanmondi','Dhaka'] as $q){
   $p=$this->props($this->owner,'/customers?q='.urlencode($q));
   $this->assertContains($a->id,collect($p['customers'])->pluck('id')->all(),"search: $q");
  }
  // Enter (server) must not lose what typing (client filter) already showed
  $p=$this->props($this->owner,'/customers?q=Chattogram');
  $this->assertSame([$b->id],collect($p['customers'])->pluck('id')->all());
  $this->assertSame('Chattogram',$p['q']); $this->assertSame(1,$p['stats']['total']);
  // LIKE wildcards in the box are text, not a match-everything pattern
  $p=$this->props($this->owner,'/customers?q='.urlencode('100%'));
  $this->assertCount(1,$p['customers']);
  $p=$this->props($this->owner,'/customers?q='.urlencode('%'));
  $this->assertCount(1,$p['customers']);
 }

 public function test_create_normalizes_phone_refuses_duplicate_and_invalid_keeping_modal_open(): void {
  // exactly the add modal payload
  $this->actingAs($this->owner)->post('/customers',['name'=>'Sharmin Akter','phone'=>'+880 1812-345678',
   'address'=>'Mirpur 10','district'=>'Dhaka'])->assertSessionHas('success');
  $c=Customer::where('business_id',1)->firstOrFail();
  $this->assertSame('01812345678',$c->phone); $this->assertSame('Mirpur 10',$c->address);
  // same person typed nationally / Bangla digits: refused WITH a field error,
  // so Inertia onSuccess never fires and the design modal stays open
  foreach(['01812345678','০১৮১২৩৪৫৬৭৮','8801812345678'] as $phone){
   $this->actingAs($this->owner)->post('/customers',['name'=>'Copy','phone'=>$phone,'address'=>'','district'=>''])
    ->assertSessionHasErrors('phone')->assertSessionHas('error');
  }
  $this->actingAs($this->owner)->post('/customers',['name'=>'Bad','phone'=>'12345','address'=>'','district'=>''])
   ->assertSessionHasErrors('phone');
  $this->actingAs($this->owner)->post('/customers',['name'=>'','phone'=>'01712345678','address'=>'','district'=>''])
   ->assertSessionHasErrors('name');
  $this->assertSame(1,Customer::where('business_id',1)->count());
  $this->assertSame(50,(int)BusinessWallet::where('business_id',1)->value('balance'),'a customer is not an order, no point');
  // the same phone in another shop is fine
  $this->actingAs($this->other)->post('/customers',['name'=>'Sharmin','phone'=>'01812345678','address'=>'','district'=>''])
   ->assertSessionHas('success');
  // a phone already on the Block List arrives blocked, not clean
  IpPhoneBlock::create(['business_id'=>1,'type'=>'phone','value'=>'01912345678','reason'=>'Fraud','added_by'=>'Shop Owner']);
  $this->actingAs($this->owner)->post('/customers',['name'=>'Blocked One','phone'=>'01912345678','address'=>'','district'=>''])
   ->assertSessionHas('success');
  $this->assertTrue((bool)Customer::where('business_id',1)->where('phone','01912345678')->value('is_blacklisted'));
 }

 public function test_profile_history_edit_delete_and_tenant_404s(): void {
  $a=$this->cust(['name'=>'Farhana Akter','phone'=>'01712345678','email'=>'f@example.com','area'=>'Dhanmondi']);
  for($i=0;$i<53;$i++) $this->order($a,$i%2?'Delivered':'Pending',100+$i);
  // an imported old order (new id, old date) must not jump the history queue
  $old=$this->order($a,'Delivered',555);
  DB::table('orders')->where('id',$old->id)->update(['created_at'=>'2024-01-05 06:00:00']);
  $p=$this->props($this->owner,"/customers/{$a->id}");
  $this->assertSame(54,$p['ordersTotal']); $this->assertCount(50,$p['orders']);
  $this->assertNotContains($old->id,collect($p['orders'])->pluck('id')->all());
  $this->assertSame('20 Dec 2026',$p['customer']['last_order']);
  $this->assertSame('f@example.com',$p['customer']['email']); $this->assertSame('Dhanmondi',$p['customer']['area']);
  $this->assertArrayHasKey('returned',$p['customer']); $this->assertArrayHasKey('due',$p['customer']);
  $this->assertSame('20 Dec 2026',$p['customer']['since']);
  $this->assertContains($p['orders'][0]['status'],['Pending','Delivered']);
  $this->assertNotEmpty($p['orders'][0]['invoice']); $this->assertArrayHasKey('total',$p['orders'][0]);
  // exactly the Show edit form; phone is read-only in the design and stays
  $this->actingAs($this->owner)->patch("/customers/{$a->id}",['name'=>'Farhana A.','address'=>'House 9, Banani',
   'district'=>'Dhaka','area'=>'Banani','email'=>'new@example.com','phone'=>'01999999999'])->assertSessionHas('success');
  $a->refresh();
  $this->assertSame('Farhana A.',$a->name); $this->assertSame('Banani',$a->area);
  $this->assertSame('01712345678',$a->phone,'phone is the identity, a hand-made field cannot move it');
  $this->actingAs($this->owner)->patch("/customers/{$a->id}",['name'=>'Farhana A.','address'=>'','district'=>'','area'=>'','email'=>'not-an-email'])
   ->assertSessionHasErrors('email');
  // a customer with orders is never deleted
  $this->actingAs($this->owner)->delete("/customers/{$a->id}")->assertSessionHas('error');
  $this->assertDatabaseHas('customers',['id'=>$a->id]);
  // no orders: deletes, and a phone block survives the row
  $b=$this->cust(['phone'=>'01612345678','is_blacklisted'=>true]);
  IpPhoneBlock::create(['business_id'=>1,'type'=>'phone','value'=>'01612345678','reason'=>'Fraud','added_by'=>'Shop Owner']);
  $this->actingAs($this->owner)->delete("/customers/{$b->id}")->assertRedirect(route('customers.index'));
  $this->assertDatabaseMissing('customers',['id'=>$b->id]);
  $this->assertDatabaseHas('ip_phone_blocks',['business_id'=>1,'value'=>'01612345678']);
  // tenant isolation on every bound route
  $this->actingAs($this->other)->get("/customers/{$a->id}")->assertNotFound();
  $this->actingAs($this->other)->patch("/customers/{$a->id}",['name'=>'Hijack'])->assertNotFound();
  $this->actingAs($this->other)->delete("/customers/{$a->id}")->assertNotFound();
  $this->actingAs($this->other)->post("/customers/{$a->id}/blacklist")->assertNotFound();
  $this->assertSame('Farhana A.',$a->fresh()->name); $this->assertFalse((bool)$a->fresh()->is_blacklisted);
 }

 public function test_block_and_unblock_stay_in_step_with_the_block_list(): void {
  $a=$this->cust(['phone'=>'01712345678']);
  $this->actingAs($this->owner)->post("/customers/{$a->id}/blacklist")->assertSessionHas('success');
  $this->assertTrue((bool)$a->fresh()->is_blacklisted);
  // the banner promises Block List - that page reads ip_phone_blocks only
  $blocks=$this->props($this->owner,'/orders/block-list')['blocks'];
  $this->assertSame('01712345678',collect($blocks)->firstWhere('type','phone')['value']);
  // unblocking here must really unblock: no active phone block left behind
  $this->actingAs($this->owner)->post("/customers/{$a->id}/blacklist")->assertSessionHas('success');
  $this->assertFalse((bool)$a->fresh()->is_blacklisted);
  $this->assertSame(0,IpPhoneBlock::where('business_id',1)->where('value','01712345678')->count());
  // an EXPIRED block re-blocked from the customer page is active again
  IpPhoneBlock::create(['business_id'=>1,'type'=>'phone','value'=>'01712345678','reason'=>'Old','added_by'=>'Shop Owner','expires_at'=>now()->subDay()]);
  $this->actingAs($this->owner)->post("/customers/{$a->id}/blacklist")->assertSessionHas('success');
  $this->assertNull(IpPhoneBlock::where('business_id',1)->where('value','01712345678')->value('expires_at'));
  $this->assertSame(1,IpPhoneBlock::where('business_id',1)->where('value','01712345678')->count(),'one row, never stacked');
  // another shop's block on the same phone is untouched
  IpPhoneBlock::create(['business_id'=>2,'type'=>'phone','value'=>'01712345678','reason'=>'Theirs','added_by'=>'Other']);
  $this->actingAs($this->owner)->post("/customers/{$a->id}/blacklist");
  $this->assertSame(1,IpPhoneBlock::where('business_id',2)->count());
 }

 public function test_csv_import_design_columns_headers_duplicates_and_history(): void {
  $this->cust(['name'=>'Already Here','phone'=>'01712345678']);
  IpPhoneBlock::create(['business_id'=>1,'type'=>'phone','value'=>'01512345678','reason'=>'Fraud','added_by'=>'Shop Owner']);
  // the design's own sample shape + a blank line, an existing phone in +880
  // form, a blocked phone and an over-long name
  $csv="\xEF\xBB\xBFName,Phone,Address,District\n"
   ."Tahmid Rahman,01812345678,\"House 12, Banani Road 4\",Dhaka\n"
   ."Maliha Chowdhury,+8801912233445,\"Agrabad C/A\",Chattogram\n"
   ."\n"
   .",01911223344,\"Mirpur 11\",Dhaka\n"
   ."Invalid Number Row,0123456,\"Uttara\",Dhaka\n"
   ."Duplicate In File,+8801812345678,\"Gulshan 1\",Dhaka\n"
   ."Already Here Again,+8801712345678,\"Mirpur\",Dhaka\n"
   ."Blocked Import,01512345678,\"Somewhere\",Sylhet\n"
   .str_repeat('Long',100).",01412345678,\"Long address\",Rajshahi\n";
  $file=UploadedFile::fake()->createWithContent('customers.csv',$csv);
  $this->actingAs($this->owner)->post('/customers/upload',['file'=>$file])->assertSessionHas('success');
  $t=Customer::where('business_id',1)->where('phone','01812345678')->firstOrFail();
  $this->assertSame('Dhaka',$t->district,'the design CSV district column must be saved');
  $this->assertSame('House 12, Banani Road 4',$t->address);
  $this->assertSame('Chattogram',Customer::where('business_id',1)->where('phone','01912233445')->value('district'));
  $this->assertTrue((bool)Customer::where('business_id',1)->where('phone','01512345678')->value('is_blacklisted'));
  $this->assertSame(5,Customer::where('business_id',1)->count(),'1 existing + 4 imported, junk never lands');
  $h=CustomerUpload::where('business_id',1)->firstOrFail();
  $this->assertSame(4,(int)$h->imported);
  $this->assertSame(4,(int)$h->skipped,'missing name, invalid, in-file duplicate, existing - a blank line is not a skipped customer');
  $p=$this->props($this->owner,'/customers/upload');
  $this->assertSame('customers.csv',$p['history'][0]['file']); $this->assertSame('Done',$p['history'][0]['status']);
  $this->assertSame(4,$p['history'][0]['imported']); $this->assertSame('20 Dec 2026',$p['history'][0]['date']);
  $this->assertSame([],$this->props($this->other,'/customers/upload')['history']);
  // reordered + Bangla headers, exactly what the design preview maps
  $csv2="ফোন,নাম,জেলা,ঠিকানা\n01312345678,Reordered Person,Barishal,\"Sadar Road\"\n";
  $this->actingAs($this->owner)->post('/customers/upload',['file'=>UploadedFile::fake()->createWithContent('b.csv',$csv2)])
   ->assertSessionHas('success');
  $r=Customer::where('business_id',1)->where('phone','01312345678')->firstOrFail();
  $this->assertSame('Reordered Person',$r->name); $this->assertSame('Barishal',$r->district); $this->assertSame('Sadar Road',$r->address);
  // headerless still works, no file is a validation error
  $this->actingAs($this->owner)->post('/customers/upload',['file'=>UploadedFile::fake()->createWithContent('c.csv',"No Header,01212345678,Somewhere\n")]);
  $this->actingAs($this->owner)->post('/customers/upload',[])->assertSessionHasErrors('file');
  // sample CSV carries the district column the page previews
  $res=$this->actingAs($this->owner)->get('/customers/sample-csv')->assertOk();
  $this->assertStringContainsString('Name,Phone,Address,District',$res->getContent());
 }

 public function test_large_list_is_one_batched_aggregate_not_five_queries_per_customer(): void {
  $measure=function(){ DB::flushQueryLog(); DB::enableQueryLog();
   $p=$this->props($this->owner,'/customers'); $n=count(DB::getQueryLog()); DB::disableQueryLog();
   return [$p,$n]; };
  for($i=0;$i<10;$i++){ $c=$this->cust(['phone'=>'017'.str_pad((string)$i,8,'0',STR_PAD_LEFT)]); $this->order($c,'Delivered',1000+$i); }
  [, $small]=$measure();
  for($i=10;$i<130;$i++){ $c=$this->cust(['phone'=>'017'.str_pad((string)$i,8,'0',STR_PAD_LEFT)]); $this->order($c,'Delivered',1000+$i); }
  [$p,$big]=$measure();
  $this->assertCount(130,$p['customers']);
  // was ~5 extra queries a customer (120 customers = 677): a live shop
  // with 1,324 must cost the same page as a shop with ten
  $this->assertLessThanOrEqual($small+5,$big,"10 customers=$small queries, 130 customers=$big");
 }

 public function test_real_order_intake_links_the_manually_added_customer(): void {
  $this->actingAs($this->owner)->post('/customers',['name'=>'Farhana Akter','phone'=>'+8801712345678',
   'address'=>'Dhanmondi','district'=>'Dhaka'])->assertSessionHas('success');
  $c=Customer::where('business_id',1)->firstOrFail();
  // the one intake pipeline, phone typed nationally
  $o=app(\App\Services\OrderService::class)->create(1,['customer_name'=>'Farhana Akter',
   'customer_phone'=>'01712-345678','customer_address'=>'House 5, Dhanmondi','district'=>'Dhaka',
   'status'=>'Pending','items'=>[['name'=>'Saree','qty'=>1,'price'=>1200]]],$this->owner);
  $this->assertSame($c->id,(int)$o->customer_id,'one person, one row, whatever the phone form');
  $this->assertSame(1,Customer::where('business_id',1)->count());
  $this->assertSame(49,(int)BusinessWallet::where('business_id',1)->value('balance'),'the order costs its one point');
  $p=$this->props($this->owner,"/customers/{$c->id}");
  $this->assertSame(1,$p['customer']['orders']); $this->assertSame(0,$p['customer']['returned']);
  $this->assertSame($o->invoice_no,$p['orders'][0]['invoice']);
 }

 public function test_admin_staff_and_zero_balance(): void {
  // admin own shop: every page direct, CRUD works, no points
  $this->props($this->admin,'/customers'); $this->props($this->admin,'/customers/upload');
  $own=ShopContext::adminShopId();
  $this->actingAs($this->admin)->post('/customers',['name'=>'Admin Customer','phone'=>'01712345678','address'=>'','district'=>'Dhaka'])
   ->assertSessionHas('success');
  $ac=Customer::where('business_id',$own)->firstOrFail();
  $this->props($this->admin,"/customers/{$ac->id}");
  $this->actingAs($this->admin)->patch("/customers/{$ac->id}",['name'=>'Admin C.','address'=>'','district'=>'','area'=>'','email'=>''])
   ->assertSessionHas('success');
  $this->actingAs($this->admin)->post("/customers/{$ac->id}/blacklist")->assertSessionHas('success');
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',$own)->count());
  // view-as the seller: full power in that shop only
  $s=[ShopContext::SESSION_BUSINESS=>1,ShopContext::SESSION_ADMIN=>$this->admin->id,ShopContext::SESSION_STARTED=>now()->timestamp];
  $a=$this->cust(['phone'=>'01812345678']);
  $this->actingAs($this->admin)->withSession($s)->get('/customers')->assertOk();
  $this->actingAs($this->admin)->withSession($s)->patch("/customers/{$a->id}",['name'=>'Fixed By Admin','address'=>'','district'=>'','area'=>'','email'=>''])
   ->assertSessionHas('success');
  $this->assertSame('Fixed By Admin',$a->fresh()->name);
  $this->actingAs($this->admin)->withSession($s)->delete("/customers/{$a->id}")->assertRedirect(route('customers.index'));
  // staff ticks: view reads, edit writes, delete is its own tick, none is shut out
  $mk=function(array $cu){ $role=Role::create(['business_id'=>1,'name'=>'R '.uniqid(),'permissions'=>[
     'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
     'customers'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$cu)]]);
    return User::factory()->create(['business_id'=>1,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true,'name'=>'Staff']); };
  $b=$this->cust(['phone'=>'01912345678']);
  $viewer=$mk(['view'=>true]); $this->props($viewer,'/customers'); $this->props($viewer,"/customers/{$b->id}");
  $this->actingAs($viewer)->post('/customers',['name'=>'No','phone'=>'01612345678'])->assertForbidden();
  $this->actingAs($viewer)->post("/customers/{$b->id}/blacklist")->assertForbidden();
  $editor=$mk(['view'=>true,'edit'=>true]);
  $this->actingAs($editor)->post('/customers',['name'=>'Staff Added','phone'=>'01612345678','address'=>'','district'=>''])->assertSessionHas('success');
  $this->actingAs($editor)->delete("/customers/{$b->id}")->assertForbidden();
  $deleter=$mk(['view'=>true,'edit'=>true,'delete'=>true]);
  $this->actingAs($deleter)->delete("/customers/{$b->id}")->assertRedirect(route('customers.index'));
  $none=$mk([]);
  $this->actingAs($none)->get('/customers')->assertForbidden();
  $this->actingAs($none)->get('/customers/upload')->assertForbidden();
  // zero balance: view only, nothing moves
  BusinessWallet::where('business_id',1)->update(['balance'=>0]);
  $c=Customer::where('business_id',1)->where('phone','01612345678')->firstOrFail();
  $this->props($this->owner,'/customers'); $this->props($this->owner,"/customers/{$c->id}"); $this->props($this->owner,'/customers/upload');
  $this->actingAs($this->owner)->post('/customers',['name'=>'No','phone'=>'01512345678'])->assertSessionHas('error');
  $this->actingAs($this->owner)->patch("/customers/{$c->id}",['name'=>'Changed'])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/customers/{$c->id}/blacklist")->assertSessionHas('error');
  $this->actingAs($this->owner)->delete("/customers/{$c->id}")->assertSessionHas('error');
  $this->actingAs($this->owner)->post('/customers/upload',['file'=>UploadedFile::fake()->createWithContent('x.csv',"X,01512345678,Y\n")])
   ->assertSessionHas('error');
  $this->assertSame('Staff Added',$c->fresh()->name); $this->assertFalse((bool)$c->fresh()->is_blacklisted);
  $this->assertSame(1,Customer::where('business_id',1)->count());
  // the admin is never gated by a seller's balance
  $this->actingAs($this->admin)->withSession($s)->patch("/customers/{$c->id}",['name'=>'Admin Still Works','address'=>'','district'=>'','area'=>'','email'=>''])
   ->assertSessionHas('success');
 }
}
