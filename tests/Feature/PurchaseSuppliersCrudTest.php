<?php
namespace Tests\Feature;
use App\Models\{Business,BusinessWallet,FinanceAccount,Product,Purchase,PurchasePayment,Storefront,Supplier,User};
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Storage};
use Tests\TestCase;

/** Purchase + Suppliers full CRUD gate 2026-12-20, exact redesign payloads. */
class PurchaseSuppliersCrudTest extends TestCase {
 use RefreshDatabase;
 private function shop(int $bal=500): array {
  $b=Business::create(['name'=>'Pur '.uniqid(),'public_id'=>'pur-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>$bal,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'pur-'.uniqid(),'status'=>'published']);
  $u=User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin']);
  return [$b,$u];
 }
 private function product(int $biz,array $o=[]): Product { return Product::create(array_merge(['business_id'=>$biz,'name'=>'Panjabi '.uniqid(),'sku'=>'SKU-'.uniqid(),'price'=>1450,'cost'=>300,'stock_qty'=>10,'reserved_qty'=>2,'alert_qty'=>5,'is_active'=>true,'type'=>'single'],$o)); }
 private function supplier(int $biz,array $o=[]): Supplier { return Supplier::create(array_merge(['business_id'=>$biz,'name'=>'Baburhat Textile','phone'=>'01711111111','terms_days'=>30],$o)); }
 private function account(int $biz): FinanceAccount { return FinanceAccount::create(['business_id'=>$biz,'name'=>'Cash','type'=>'cash','opening_balance'=>100000,'active'=>true]); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function bill($u,$s,$p,int $qty=10,$cost='400',string $date='2026-12-20'): Purchase {
  $this->actingAs($u)->post('/purchases',['supplier_id'=>(string)$s->id,'date'=>$date,'note'=>'Inv 12','tags'=>'eid','items'=>[['product_id'=>$p->id,'qty'=>$qty,'unit_cost'=>(float)$cost]],'attachments'=>[]])->assertSessionHasNoErrors()->assertSessionHas('success');
  return Purchase::latest('id')->first();
 }

 public function test_supplier_crud_duplicate_search_and_delete_guards(): void {
  [$b,$u]=$this->shop();
  $this->actingAs($u)->post('/suppliers',['name'=>'Baburhat Textile','phone'=>'01711111111','email'=>'a@b.com','address'=>'Narsingdi','terms_days'=>'15','note'=>'lot'])->assertSessionHas('success');
  $s=Supplier::first(); $this->assertSame(15,(int)$s->terms_days);
  // same name, phone written +880 style is still the same supplier
  $this->actingAs($u)->post('/suppliers',['name'=>'baburhat textile','phone'=>'+8801711111111','email'=>'','address'=>'','terms_days'=>30,'note'=>''])->assertSessionHas('error');
  $this->assertSame(1,Supplier::count());
  $this->actingAs($u)->patch("/suppliers/{$s->id}",['name'=>'Baburhat Textile Ltd','phone'=>'01711111111','email'=>'','address'=>'Baburhat','terms_days'=>'7','note'=>''])->assertSessionHas('success');
  $this->assertSame('Baburhat Textile Ltd',$s->fresh()->name);
  $this->assertCount(1,$this->props($u,'/suppliers?q=01711')['rows']);
  $this->assertCount(0,$this->props($u,'/suppliers?q=zzz')['rows']);
  // a supplier holding advance credit must not vanish
  $a=$this->account($b->id);
  $this->actingAs($u)->post("/suppliers/{$s->id}/pay",['amount'=>'5000','account_id'=>$a->id,'date'=>'2026-12-20','note'=>'advance'])->assertSessionHas('success');
  $this->actingAs($u)->delete("/suppliers/{$s->id}")->assertSessionHas('error');
  $this->assertDatabaseHas('suppliers',['id'=>$s->id]);
  $empty=$this->supplier($b->id,['name'=>'Empty','phone'=>'018']);
  $this->actingAs($u)->delete("/suppliers/{$empty->id}")->assertSessionHas('success');
 }

 public function test_purchase_upload_receive_pay_show_voucher_dashboard(): void {
  Storage::fake('public'); [$b,$u]=$this->shop(); $s=$this->supplier($b->id); $p=$this->product($b->id); $a=$this->account($b->id);
  $this->actingAs($u)->post('/purchases',['supplier_id'=>(string)$s->id,'date'=>'2026-12-20','note'=>'Inv','tags'=>'eid',
   'items'=>[['product_id'=>$p->id,'qty'=>10,'unit_cost'=>400.0]],
   'attachments'=>[UploadedFile::fake()->image('invoice.jpg',800,600),UploadedFile::fake()->create('bill.pdf',100,'application/pdf')]])
   ->assertSessionHasNoErrors()->assertSessionHas('success');
  $pur=Purchase::first(); $this->assertEquals(4000,(float)$pur->total); $this->assertSame(2,$pur->attachments()->count());
  foreach($pur->attachments as $at) Storage::disk('public')->assertExists($at->path);
  $this->assertSame(10,$p->fresh()->stock_qty); // no stock before receive
  $this->assertSame(0,DB::table('finance_transactions')->count()); // credit moves no cash
  // Receive page must carry what the design reads
  $item=$pur->items->first();
  $rp=$this->props($u,"/purchases/{$pur->id}/receive")['purchase']['items'][0];
  $this->assertSame(10,$rp['current_stock']); $this->assertEquals(300,$rp['current_cost']);
  $this->assertEquals(400,$rp['unit_cost']); $this->assertSame($p->sku,$rp['sku']); $this->assertArrayHasKey('image',$rp);
  // all-zero receive is not fake success
  $this->actingAs($u)->post("/purchases/{$pur->id}/receive",['lines'=>[$item->id=>['received'=>'','damaged'=>'']]])->assertSessionHas('error');
  // over-receive blocked, nothing moves
  $this->actingAs($u)->post("/purchases/{$pur->id}/receive",['lines'=>[$item->id=>['received'=>'9','damaged'=>'2']]])->assertSessionHas('error');
  $this->assertSame(10,$p->fresh()->stock_qty);
  $this->actingAs($u)->post("/purchases/{$pur->id}/receive",['lines'=>[$item->id=>['received'=>'6','damaged'=>'1']]])->assertSessionHas('success');
  $p->refresh(); $this->assertSame(16,$p->stock_qty); $this->assertEquals(337.5,(float)$p->cost); // WAC
  // voucher shows ordered qty + supplier address, not 6-as-qty
  $s->update(['address'=>'Baburhat, Narsingdi']);
  $v=$this->props($u,"/purchases/{$pur->id}/voucher")['purchase'];
  $this->assertSame(10,$v['items'][0]['ordered']); $this->assertSame(6,$v['items'][0]['received']);
  $this->assertSame('Baburhat, Narsingdi',$v['supplier']['address']);
  // pay: over due blocked, partial ok, one finance entry, account shown
  $this->actingAs($u)->post("/purchases/{$pur->id}/pay",['amount'=>'4001','account_id'=>$a->id,'date'=>'2026-12-20','note'=>''])->assertSessionHas('error');
  $this->actingAs($u)->post("/purchases/{$pur->id}/pay",['amount'=>'1500','account_id'=>$a->id,'date'=>'2026-12-20','note'=>''])->assertSessionHas('success');
  $this->assertSame(1,DB::table('finance_transactions')->count());
  $show=$this->props($u,"/purchases/{$pur->id}")['purchase'];
  // Step 2.3 (P0-7): 1 damaged unit (400) reduces supplier payable from 4000 to 3600; 3600 - 1500 paid = 2100 due.
  $this->assertEquals(2100,$show['due']); $this->assertSame('Cash',$show['payments'][0]['account']);
  $this->assertCount(2,$show['attachments']);
  // cannot delete received/paid
  $this->actingAs($u)->delete("/purchases/{$pur->id}")->assertSessionHas('error');
  foreach(['/purchase','/purchase?period=today','/purchase?period=30d','/purchases','/purchases?tab=receive','/purchases?tab=pay','/purchases?tab=quick','/purchases/create','/purchases/quick','/suppliers','/suppliers?tab=reorder','/suppliers?tab=report'] as $url)
   $this->actingAs($u)->get($url)->assertOk();
  $this->assertEquals(2100,$this->props($u,'/purchase')['rightNow']['owed']);
 }

 public function test_quick_stock_zero_cost_keeps_cost_and_delete_unreceived(): void {
  [$b,$u]=$this->shop(); $p=$this->product($b->id);
  $this->actingAs($u)->post('/purchases/quick',['date'=>'2026-12-20','note'=>'','items'=>[['product_id'=>$p->id,'qty'=>5,'unit_cost'=>0]]])->assertSessionHas('success');
  $p->refresh(); $this->assertSame(15,$p->stock_qty); $this->assertEquals(300,(float)$p->cost); // 0 cost must not wipe WAC
  $s=$this->supplier($b->id); $pur=$this->bill($u,$s,$p,2,'400');
  $this->actingAs($u)->delete("/purchases/{$pur->id}")->assertSessionHas('success');
  $this->assertDatabaseMissing('purchases',['id'=>$pur->id]);
 }

 public function test_supplier_payment_fifo_credit_and_report(): void {
  [$b,$u]=$this->shop(); $s=$this->supplier($b->id); $p=$this->product($b->id); $a=$this->account($b->id);
  $old=$this->bill($u,$s,$p,10,'100','2026-11-01'); $new=$this->bill($u,$s,$p,10,'200','2026-12-20');
  $this->actingAs($u)->post("/suppliers/{$s->id}/pay",['amount'=>'1500','account_id'=>$a->id,'date'=>'2026-12-20','note'=>''])->assertSessionHas('success');
  $this->assertEquals(0,$old->fresh()->due()); $this->assertEquals(1500,$new->fresh()->due());
  $this->assertSame(1,DB::table('finance_transactions')->count());
  // overpay -> credit settles next bill
  $this->actingAs($u)->post("/suppliers/{$s->id}/pay",['amount'=>'2500','account_id'=>$a->id,'date'=>'2026-12-20','note'=>''])->assertSessionHas('success');
  $third=$this->bill($u,$s,$p,10,'100');
  $this->assertEquals(0,$third->fresh()->due());
  $this->actingAs($u)->get('/suppliers?tab=report&from=bad&to=worse')->assertOk();
 }

 public function test_tenant_isolation_including_receive_search(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $s2=$this->supplier($b2->id,['name'=>'Secret Supplier']); $p2=$this->product($b2->id);
  $pur2=$this->bill($u2,$s2,$p2);
  $this->assertCount(0,$this->props($u,'/purchases?tab=receive&q=Secret')['lineRows']);
  $this->assertCount(0,$this->props($u,'/purchases?q=Secret')['rows']);
  foreach(["/purchases/{$pur2->id}","/purchases/{$pur2->id}/receive","/purchases/{$pur2->id}/voucher"] as $url) $this->actingAs($u)->get($url)->assertNotFound();
  $this->actingAs($u)->patch("/suppliers/{$s2->id}",['name'=>'X'])->assertNotFound();
  $this->actingAs($u)->delete("/suppliers/{$s2->id}")->assertNotFound();
  $this->actingAs($u)->post('/purchases',['supplier_id'=>$s2->id,'date'=>'2026-12-20','items'=>[['product_id'=>$p2->id,'qty'=>1,'unit_cost'=>1]]])->assertNotFound();
 }

 public function test_admin_own_shop_and_view_as_full_power_no_points(): void {
  $admin=User::factory()->platformAdmin()->create(); $own=ShopContext::adminShopId();
  $p=$this->product($own); $a=$this->account($own);
  foreach(['/purchase','/purchases','/purchases/create','/purchases/quick','/suppliers'] as $url) $this->actingAs($admin)->get($url)->assertOk();
  $this->actingAs($admin)->post('/suppliers',['name'=>'Admin Supplier','phone'=>'01700000001','terms_days'=>30])->assertSessionHas('success');
  $s=Supplier::where('business_id',$own)->first();
  $pur=$this->bill($admin,$s,$p,4,'250');
  $item=$pur->items->first();
  $this->actingAs($admin)->post("/purchases/{$pur->id}/receive",['lines'=>[$item->id=>['received'=>'4','damaged'=>'']]])->assertSessionHas('success');
  $this->actingAs($admin)->post("/purchases/{$pur->id}/pay",['amount'=>'1000','account_id'=>$a->id,'date'=>'2026-12-20','note'=>''])->assertSessionHas('success');
  // view-as seller
  [$b,$u]=$this->shop(); $sp=$this->product($b->id);
  $this->actingAs($admin)->post(route('platform.viewAs.enter',$b))->assertRedirect('/dashboard');
  $this->actingAs($admin)->post('/suppliers',['name'=>'For Seller','phone'=>'01900000001','terms_days'=>30])->assertSessionHas('success');
  $this->assertDatabaseHas('suppliers',['business_id'=>$b->id,'name'=>'For Seller']);
  $this->actingAs($admin)->post('/purchases/quick',['date'=>'2026-12-20','note'=>'','items'=>[['product_id'=>$sp->id,'qty'=>3,'unit_cost'=>300]]])->assertSessionHas('success');
  $this->assertSame(13,$sp->fresh()->stock_qty);
 }
}
