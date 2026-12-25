<?php
namespace Tests\Feature;
use App\Models\{AiRule,AiRuleProposal,Business,BusinessWallet,ChannelConnection,FinanceAccount,KnowledgeEntry,MessageTemplate,Order,OrderSource,PointPack,Role,SellerPaymentClaim,Storefront,User,UserDevice};
use App\Services\SettingsService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt,Http};
use Tests\TestCase;

/**
 * Seller Settings + AI config full gate 2026-12-20. Every design
 * form posted with the exact payload the JSX sends, DB read-back and
 * reload props. Courier connect CRUD and Pixel/CAPI are gated in
 * DeliveryCourierCrudTest / AdsCrudTest (props re-checked here);
 * platform-admin settings belong to the Admin module. The design has
 * no logo upload and no notification settings in Settings.
 */
class SettingsCrudTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void { parent::setUp(); $this->withoutVite(); }
 private function shop(int $bal=500): array {
  $b=Business::create(['name'=>'Set '.uniqid(),'public_id'=>'set-'.uniqid(),'status'=>'approved']);
  BusinessWallet::create(['business_id'=>$b->id,'balance'=>$bal,'first_purchase_at'=>now()]);
  Storefront::create(['business_id'=>$b->id,'subdomain'=>'set-'.uniqid(),'status'=>'published']);
  return [$b,User::factory()->create(['business_id'=>$b->id,'is_owner'=>true,'role'=>'admin'])];
 }
 private function props($u,string $url='/settings'): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }

 public function test_business_merchant_menu_sources_and_isolation(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $p=$this->props($u);
  $this->assertNull($p['packagesData'],'seller never sees platform pricing');
  $this->assertNull($p['platformDynamic']); $this->assertNull($p['platformPaymentGateway']);
  $this->assertSame('',$p['channels']['verify_token']); $this->assertFalse($p['ai']['talkerEditable']);
  $this->assertNull($p['woo']); $this->assertTrue($p['hasShop']);
  // exact BusinessProfileForm payload
  $this->actingAs($u)->post('/settings/business',['name'=>'Ruposhi Fashion','owner_name'=>'Rahim','mobile'=>'01712345678',
   'email'=>'shop@example.com','category'=>'Electronics','website'=>'ruposhi.example.com','currency'=>'BDT','timezone'=>'Asia/Dhaka',
   'language'=>'Bangla','facebook_page'=>'ruposhi','address'=>'Mirpur, Dhaka','invoice_slug'=>'rf',
   'default_delivery_cost'=>70,'default_delivery_cost_outside'=>130])->assertSessionHas('success');
  $this->assertSame('01712345678',Business::find($b->id)->phone,'leading zero kept');
  $m=$this->props($u)['m2']['business'];
  $this->assertSame(['Ruposhi Fashion','Rahim','RF','Bangla'],[$m['name'],$m['owner_name'],$m['invoice_slug'],$m['language']]);
  $this->assertEquals(70,$m['default_delivery_cost']); $this->assertEquals(130,$m['default_delivery_cost_outside']);
  $this->assertNotSame('Ruposhi Fashion',$this->props($u2)['m2']['business']['name']);
  $this->actingAs($u)->post('/settings/business',['name'=>'','invoice_slug'=>'RF','default_delivery_cost'=>-5])->assertSessionHasErrors(['name','default_delivery_cost']);
  $this->actingAs($u)->post('/settings/merchant',['trade_licence'=>'TL-1','tin'=>'TIN-2','bank_account_name'=>'Rahim',
   'bank_branch'=>'Mirpur','account_number'=>'0123456789'])->assertSessionHas('success');
  $this->assertSame('0123456789',$this->props($u)['m2']['merchant']['account_number']);
  $this->assertSame('',$this->props($u2)['m2']['merchant']['account_number']);
  $this->actingAs($u)->post('/settings/features-menu',['hidden'=>['HRM','Ads','Settings','Dashboard']])->assertSessionHas('success');
  $this->assertSame(['HRM','Ads'],$this->props($u)['m2']['features_menu']['hidden'],'Settings/Dashboard can never hide');
  // sources: reset CREATES the defaults for an unseeded shop (was fake success)
  $this->assertSame(0,OrderSource::where('business_id',$b->id)->count());
  $this->actingAs($u)->post('/settings/sources/reset')->assertSessionHas('success');
  $this->assertGreaterThanOrEqual(14,OrderSource::where('business_id',$b->id)->count());
  $this->assertNotNull(OrderSource::where('business_id',$b->id)->where('code','POS')->first());
  $fb=OrderSource::where('business_id',$b->id)->where('code','FB')->first();
  $this->actingAs($u)->post('/settings/sources',['sources'=>[['id'=>$fb->id,'label'=>'FB Page','is_visible'=>true]]])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/sources/add',['label'=>'Mela Stall'])->assertSessionHas('success');
  $custom=OrderSource::where('business_id',$b->id)->where('label','Mela Stall')->firstOrFail();
  $this->actingAs($u)->patch("/settings/sources/{$custom->id}",['label'=>'Mela','is_visible'=>false])->assertSessionHas('success');
  $this->actingAs($u2)->patch("/settings/sources/{$custom->id}",['label'=>'X','is_visible'=>true])->assertForbidden();
  $this->actingAs($u)->delete("/settings/sources/{$custom->id}")->assertSessionHas('success');
  $this->actingAs($u)->delete("/settings/sources/{$fb->id}")->assertSessionHas('error');
  $this->actingAs($u)->post('/settings/courier-methods',['name'=>'Own Rider'])->assertSessionHas('success');
 }

 public function test_templates_paper_print_sms_and_secrets(): void {
  [$b,$u]=$this->shop();
  // fresh shop: design sends empty reminder/advance - paper save must work
  $this->actingAs($u)->post('/settings/templates',['reminder'=>'','advance'=>'','invoice_template'=>'t80',
   'slip_template'=>'t80','shipping_label_template'=>'label','purchase_voucher_template'=>'t80'])
   ->assertSessionHasNoErrors()->assertSessionHas('success');
  $o=Order::create(['business_id'=>$b->id,'invoice_no'=>'RF1','customer_name'=>'A','customer_phone'=>'01711111111',
   'status'=>'Pending','source'=>'FB','subtotal'=>100,'delivery_charge'=>60,'grand_total'=>160,'is_history'=>false]);
  $this->assertSame('80mm',$this->props($u,"/orders/{$o->id}/invoice")['template']);
  $this->assertSame('80mm',$this->props($u,"/orders/{$o->id}/packing-slip")['template'],'t80 was silently label100');
  $this->assertSame('label100',$this->props($u,"/orders/{$o->id}/packing-slip?doc=shipping-label")['template']);
  $this->actingAs($u)->post('/settings/templates',['reminder'=>'Hi {name}','advance'=>'Pay {name}','invoice_template'=>'a5',
   'slip_template'=>'a4','shipping_label_template'=>'a5','purchase_voucher_template'=>'a5'])->assertSessionHas('success');
  $t=$this->props($u)['m2']['templates'];
  $this->assertSame(['Hi {name}','a5','a4'],[$t['reminder'],$t['invoice_template'],$t['slip_template']]);
  $this->actingAs($u)->post('/settings/templates',['reminder'=>'','advance'=>'','invoice_template'=>'bogus','slip_template'=>'a4'])
   ->assertSessionHasErrors('invoice_template');
  // SMS: exact form, key encrypted, never in props, blank keeps
  // owner 2026-12-20: a seller cannot top his own SMS balance up for free
  $this->actingAs($u)->post('/settings/marketing-sms',['rate'=>1.2,'cap_day'=>2,'cap_week'=>5,'add_balance'=>100,
   'provider'=>'nishchit','mode'=>'demo','sender_id'=>'RUPOSHI','api_key'=>'secret-sms-key-9','webhook_secret'=>'wh-1'])
   ->assertSessionHas('error');
  $this->assertEquals(0,app(\App\Services\SmsService::class)->balance($b->id),'no free SMS balance');
  app(\App\Services\SmsService::class)->setSettingLogged($b->id,'sms_balance',100.0,null); // platform credit
  $this->actingAs($u)->post('/settings/marketing-sms',['rate'=>1.2,'cap_day'=>2,'cap_week'=>5,'add_balance'=>'',
   'provider'=>'nishchit','mode'=>'demo','sender_id'=>'RUPOSHI','api_key'=>'secret-sms-key-9','webhook_secret'=>'wh-1'])
   ->assertSessionHas('success');
  $p=$this->props($u); $ms=$p['m2']['marketing_sms'];
  $this->assertTrue($ms['has_key']); $this->assertEquals(100,$ms['balance']); $this->assertSame('RUPOSHI',$ms['sender_id']);
  $this->assertStringNotContainsString('secret-sms-key-9',json_encode($p));
  $enc=app(SettingsService::class)->get("marketing.{$b->id}.sms_api_key_enc");
  $this->assertSame('secret-sms-key-9',Crypt::decryptString($enc));
  $this->actingAs($u)->post('/settings/marketing-sms',['rate'=>1.2,'cap_day'=>2,'cap_week'=>5,'add_balance'=>'',
   'provider'=>'amarsms','mode'=>'demo','sender_id'=>'RUPOSHI','api_key'=>'','webhook_secret'=>''])->assertSessionHas('success');
  $this->assertTrue($this->props($u)['m2']['marketing_sms']['has_key'],'blank keeps key');
  $this->actingAs($u)->post('/settings/marketing-sms',['rate'=>-1,'cap_day'=>2,'cap_week'=>5,'provider'=>'x','mode'=>'demo'])
   ->assertSessionHasErrors(['provider']);
  $this->assertSame(0.0, app(\App\Services\SmsService::class)->rate($b->id), 'seller cannot override admin SMS rate');
  $this->actingAs($u)->post('/settings/sms-test',['phone'=>'01712345678','message'=>'Scalenow Bd test SMS'])->assertSessionHas('success');
  $this->assertDatabaseHas('sms_logs',['business_id'=>$b->id,'source_type'=>'test']);
  [$b2,$u2]=$this->shop();
  $this->actingAs($u2)->postJson('/settings/sms-check',['key'=>''])->assertOk()->assertJson(['ok'=>false]);
 }

 public function test_order_inventory_finance_advanced_devices(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $this->actingAs($u)->post('/settings/sources/reset');
  $this->actingAs($u)->post('/settings/order-toggles',['show_email'=>false,'show_alt_number'=>true,'mandatory_source'=>false,
   'mandatory_shipping_note'=>true,'mandatory_advance_txn'=>false,'cross_sale'=>false])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/auto-approve',['auto_approve_enabled'=>true,'auto_approve_threshold'=>75])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/auto-approve',['auto_approve_enabled'=>true,'auto_approve_threshold'=>101])->assertSessionHasErrors('auto_approve_threshold');
  $this->actingAs($u)->post('/settings/order-archive',['auto_archive_enabled'=>true,'auto_archive_days'=>45])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/inventory',['branch_stock_enabled'=>false,'warehouse_cartons'=>true,
   'stock_management_disabled'=>false,'valuation'=>'average_cost'])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/advanced',['invoice_show_sku'=>false,'default_source'=>'FB'])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/advanced',['invoice_show_sku'=>true,'default_source'=>'NOPE'])->assertSessionHasErrors('default_source');
  $acct=FinanceAccount::create(['business_id'=>$b->id,'name'=>'bKash','type'=>'mobile','active'=>true]);
  $other=FinanceAccount::create(['business_id'=>$b2->id,'name'=>'Other','type'=>'mobile','active'=>true]);
  $this->actingAs($u)->post('/settings/finance',['daily_closing'=>true,'advance_account_id'=>$other->id])
   ->assertSessionHasErrors('advance_account_id');
  $this->actingAs($u)->post('/settings/finance',['daily_closing'=>true,'advance_account_id'=>$acct->id])->assertSessionHas('success');
  $p=$this->props($u);
  $this->assertSame(75,$p['autoApprove']['threshold']); $this->assertSame(45,$p['orderArchive']['days']);
  $this->assertTrue($p['m2']['toggles']['show_alt_number']); $this->assertFalse($p['m2']['toggles']['cross_sale']);
  $this->assertTrue($p['m2']['inventory']['warehouse_cartons']);
  $this->assertSame('FB',$p['m2']['advanced']['default_source']);
  $this->assertSame($acct->id,$p['m2']['finance']['advance_account_id']);
  $this->actingAs($u)->post('/settings/cache-clear')->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/maintenance/rederive-stock')->assertSessionHas('success');
  // devices
  $this->actingAs($u)->post('/settings/devices/toggle',['enabled'=>true])->assertSessionHas('success');
  $d=UserDevice::create(['business_id'=>$b->id,'user_id'=>$u->id,'device_hash'=>hash('sha256','x1'),'status'=>'pending']);
  $this->assertCount(1,$this->props($u)['devices']['pending']);
  $this->actingAs($u2)->post("/settings/devices/{$d->id}/approve")->assertNotFound();
  $this->actingAs($u)->post("/settings/devices/{$d->id}/approve")->assertSessionHas('success');
  $this->actingAs($u)->post("/settings/devices/{$d->id}/revoke")->assertSessionHas('success');
  $this->assertSame('rejected',$d->fresh()->status);
  $this->actingAs($u)->post('/settings/totp',['enabled'=>true])->assertForbidden(); // platform switch
  $this->actingAs($u)->post('/settings/pricing',[])->assertForbidden();
  $this->actingAs($u)->post('/settings/packages',[])->assertForbidden();
  $this->actingAs($u)->post('/settings/ai-talker',[])->assertForbidden();
  $this->actingAs($u)->post('/settings/channels',[])->assertForbidden();
 }

 public function test_ai_rules_knowledge_training_proposals(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $this->actingAs($u)->post('/settings/ai-reply',['facebook'=>'auto','whatsapp'=>'draft','instagram'=>'off',
   'comment'=>'draft','working_hours'=>'9 AM - 10 PM'])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/ai-negotiation',['max_discount'=>10,'step'=>3,'free_delivery_min'=>1500])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/ai-negotiation',['max_discount'=>95,'step'=>3,'free_delivery_min'=>0])->assertSessionHasErrors('max_discount');
  $this->actingAs($u)->post('/settings/ai-behavior',['angry_holding'=>true,'honorific'=>'apu','daily_llm_cap'=>200,'debounce_seconds'=>8])
   ->assertSessionHas('success');
  $ai=$this->props($u)['ai'];
  $this->assertSame('auto',$ai['autonomy']['facebook']); $this->assertSame(10,$ai['negotiation']['max']);
  $this->assertSame('apu',$ai['behavior']['honorific']); $this->assertSame('9 AM - 10 PM',$ai['working_hours']);
  $this->assertNotSame('auto',$this->props($u2)['ai']['autonomy']['facebook'] ?? null);
  // rules CRUD + test box
  $this->actingAs($u)->post('/settings/ai-rules',['name'=>'Delivery time','trigger_type'=>'keyword','match_text'=>'kobe pabo',
   'action'=>'answer','reply_template'=>'2-3 diner moddhe paben'])->assertSessionHas('success');
  $r=AiRule::where('business_id',$b->id)->firstOrFail();
  $this->actingAs($u)->postJson('/settings/ai-rules/test',['text'=>'kobe pabo?'])->assertOk()->assertJson(['matched'=>true]);
  $this->actingAs($u)->patch("/settings/ai-rules/{$r->id}",['name'=>'Delivery time','trigger_type'=>'keyword','match_text'=>'kobe pabo',
   'action'=>'draft','reply_template'=>'3 din','active'=>false])->assertSessionHas('success');
  $this->assertFalse((bool)$r->fresh()->active);
  $this->actingAs($u2)->delete("/settings/ai-rules/{$r->id}")->assertForbidden();
  $this->actingAs($u)->delete("/settings/ai-rules/{$r->id}")->assertSessionHas('success');
  // knowledge + teach
  $this->actingAs($u)->post('/settings/ai-knowledge',['title'=>'Shop address','body'=>'Mirpur 10'])->assertSessionHas('success');
  $k=KnowledgeEntry::where('business_id',$b->id)->firstOrFail();
  $this->actingAs($u)->patch("/settings/ai-knowledge/{$k->id}",['title'=>'Shop address','body'=>'Mirpur 11'])->assertSessionHas('success');
  $this->actingAs($u2)->patch("/settings/ai-knowledge/{$k->id}",['title'=>'X','body'=>'Y'])->assertForbidden();
  $this->actingAs($u)->post('/settings/ai-training/teach',['question'=>'Delivery charge koto','answer'=>'Dhaka 70 taka'])->assertSessionHas('success');
  // training: full profile, then design's charges-only save must not wipe COD/language
  $this->actingAs($u)->post('/settings/ai-training/profile',['delivery_inside'=>70,'delivery_outside'=>130,
   'cod_enabled'=>false,'language'=>'bn','bkash_number'=>'01712345678','return_rule'=>'7 din'])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/ai-training/profile',['delivery_inside'=>80,'delivery_outside'=>140])->assertSessionHas('success');
  $tr=$this->props($u)['ai']['training'];
  $this->assertEquals(80,$tr['delivery_inside']); $this->assertFalse($tr['cod_enabled'],'charges-only save wiped COD');
  $this->assertSame('bn',$tr['language']); $this->assertSame('01712345678',$tr['bkash_number']);
  $this->assertStringContainsString('80',KnowledgeEntry::where('business_id',$b->id)->where('title','Delivery & COD')->value('body'));
  $this->actingAs($u)->post('/settings/ai-training/rules',['rule'=>'Free delivery on 2+ items'])->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/ai-training/learn')->assertSessionHas('error'); // no chats, honest
  $this->actingAs($u)->delete('/settings/ai-training/rules/0')->assertSessionHas('success');
  $this->actingAs($u)->delete('/settings/ai-training/rules/0')->assertNotFound();
  // suggestions: nothing enters brain without approve
  app(SettingsService::class)->set("ai.{$b->id}.training",array_merge(
   (array)app(SettingsService::class)->get("ai.{$b->id}.training",[]),
   ['suggestions'=>[['type'=>'rule','rule'=>'Suggested rule'],['type'=>'qa','question'=>'Q1','answer'=>'A1']]]));
  $this->assertSame([],$this->props($u)['ai']['training']['shop_rules']);
  $this->actingAs($u)->post('/settings/ai-training/suggestions/0/approve')->assertSessionHas('success');
  $this->actingAs($u)->post('/settings/ai-training/suggestions/0/reject')->assertSessionHas('success');
  $tr=$this->props($u)['ai']['training'];
  $this->assertSame(['Suggested rule'],$tr['shop_rules']); $this->assertSame([],$tr['suggestions']);
  $this->assertNull(KnowledgeEntry::where('business_id',$b->id)->where('title','Q1')->first());
  // proposals: approve once, never twice
  $prop=AiRuleProposal::create(['business_id'=>$b->id,'title'=>'New','detail'=>'d','status'=>'pending',
   'rule_data'=>['new_rule'=>['name'=>'P rule','trigger_type'=>'keyword','match_text'=>'dam','action'=>'draft','reply_template'=>'x']]]);
  $this->actingAs($u2)->post("/settings/ai-proposals/{$prop->id}/approve")->assertForbidden();
  $this->actingAs($u)->post("/settings/ai-proposals/{$prop->id}/approve")->assertSessionHas('success');
  $this->actingAs($u)->post("/settings/ai-proposals/{$prop->id}/approve")->assertSessionHas('error');
  $this->assertSame(1,AiRule::where('business_id',$b->id)->where('name','P rule')->count());
  $this->actingAs($u)->delete("/settings/ai-knowledge/{$k->id}")->assertSessionHas('success');
 }

 public function test_gateway_channels_meta_faked(): void {
  [$b,$u]=$this->shop(); [$b2,$u2]=$this->shop();
  $this->actingAs($u)->post('/settings/payment-gateway',['bkash_number'=>'01712345678','bkash_enabled'=>true,
   'nagad_number'=>'01812345678','nagad_enabled'=>true,'rocket_number'=>'','rocket_enabled'=>false,
   'ssl_store_id'=>'store1','ssl_enabled'=>true,'ssl_password'=>'ssl-secret-1','shurjo_username'=>'',
   'shurjo_enabled'=>false,'shurjo_password'=>'','instructions'=>'Send money then TrxID'])->assertSessionHas('success');
  $p=$this->props($u); $g=$p['paymentGateway'];
  $this->assertSame('01712345678',$g['bkash_number']); $this->assertTrue($g['ssl_password_set']);
  $this->assertStringNotContainsString('ssl-secret-1',json_encode($p));
  $this->assertSame('',$this->props($u2)['paymentGateway']['bkash_number']);
  $this->actingAs($u)->post('/settings/payment-gateway/platform',[])->assertForbidden();
  // Meta faked: good Page token connects, token masked; new Page replaces old
  $page='111222333';
  Http::fake(function($req) use (&$page){
   $url=$req->url();
   if(str_contains($url,'/me/permissions')) return Http::response(['data'=>[]],200);
   if(str_contains($url,'/me')) return Http::response(['id'=>$page,'name'=>'Ruposhi'],200);
   if(str_contains($url,'subscribed_apps')) return Http::response(['success'=>true],200);
   return Http::response(['data'=>[]],200);
  });
  $this->actingAs($u)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>$page,
   'parent_external_id'=>'','phone_number'=>'','token'=>'page-token-secret-7'])->assertSessionHas('success');
  $p=$this->props($u);
  $this->assertSame('connected',$p['myChannels']['facebook']['status']);
  $this->assertStringNotContainsString('page-token-secret-7',json_encode($p));
  $this->actingAs($u2)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>$page,'token'=>'x'])
   ->assertSessionHas('error'); // one Page = one shop
  $page='444555666';
  $this->actingAs($u)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>$page,'token'=>'token-2'])
   ->assertSessionHas('success');
  $this->assertSame('disconnected',ChannelConnection::where('external_id','111222333')->value('status'),'old Page stayed live');
  $this->actingAs($u)->postJson('/settings/my-channels/check',['channel'=>'facebook'])->assertOk()->assertJson(['ok'=>true]);
  $this->actingAs($u)->post('/settings/my-channels/disconnect',['channel'=>'facebook'])->assertSessionHas('success');
  $this->assertNull($this->props($u)['myChannels']['facebook']);
  // bad token: honest error, not connected
  Http::fake(['*'=>Http::response(['error'=>['message'=>'Invalid OAuth token']],400)]);
  $this->actingAs($u)->post('/settings/my-channels',['channel'=>'facebook','external_id'=>'999','token'=>'bad'])
   ->assertSessionHas('error');
  $this->assertSame('error',ChannelConnection::where('external_id','999')->value('status'));
 }

 public function test_staff_roles_owner_only_and_billing(): void {
  [$b,$u]=$this->shop();
  $this->actingAs($u)->post('/settings/staff-roles',['name'=>'Delivery','ticks'=>['delivery'=>['view'=>true,'edit'=>true],
   'orders'=>['view'=>true]]])->assertSessionHas('success');
  $role=Role::where('business_id',$b->id)->firstOrFail();
  $this->actingAs($u)->post('/settings/staff-roles',['name'=>'Bad','ticks'=>['settings'=>['view'=>true]]])->assertSessionHas('error');
  $this->actingAs($u)->post('/settings/staff-roles',['name'=>'Bad2','ticks'=>['billing'=>['view'=>true]]])->assertSessionHas('error');
  $this->actingAs($u)->post('/settings/staff',['name'=>'Karim','email'=>'karim-'.uniqid().'@example.com',
   'password'=>'password123','role_id'=>$role->id,'monthly_salary'=>15000])->assertSessionHas('success');
  $staff=User::where('business_id',$b->id)->where('name','Karim')->firstOrFail();
  $staff->forceFill(['password'=>$u->password])->save(); // same session hash for actingAs switches
  $this->actingAs($staff)->get('/settings')->assertForbidden();
  $this->actingAs($staff)->get('/billing')->assertForbidden();
  $this->actingAs($staff)->post('/settings/business',[])->assertForbidden();
  $this->actingAs($u)->delete("/settings/staff-roles/{$role->id}")->assertSessionHas('error'); // staff on it
  $this->actingAs($u)->patch("/settings/staff/{$staff->id}",['name'=>'Karim U','role_id'=>'','monthly_salary'=>16000,
   'staff_active'=>false,'password'=>''])->assertSessionHas('success');
  $this->assertFalse((bool)$staff->fresh()->staff_active);
  $this->actingAs($u)->patch("/settings/staff-roles/{$role->id}",['name'=>'Delivery Team','ticks'=>['delivery'=>['view'=>true]]])
   ->assertSessionHas('success');
  $this->actingAs($u)->delete("/settings/staff-roles/{$role->id}")->assertSessionHas('success');
  $this->actingAs($u)->patch("/settings/staff/{$u->id}",['name'=>$u->name,'role_id'=>'','monthly_salary'=>0,
   'staff_active'=>false,'password'=>''])->assertSessionHas('error'); // last owner / self
  // billing: current pack id, design's lowercase method keys, Rocket
  $pack=PointPack::create(['name'=>'Growth','price_bdt'=>2500,'credits'=>2000,'validity_type'=>'monthly','is_active'=>true,'features'=>[]]);
  $off=PointPack::create(['name'=>'Hidden','price_bdt'=>100,'credits'=>10,'validity_type'=>'monthly','is_active'=>false,'features'=>[]]);
  BusinessWallet::where('business_id',$b->id)->update(['pack_id'=>$pack->id]);
  $admin=User::factory()->platformAdmin()->create();
  $this->actingAs($admin)->post('/settings/payment-gateway/platform',['bkash_number'=>'01700000000','bkash_enabled'=>true,
   'nagad_number'=>'','nagad_enabled'=>false,'rocket_number'=>'01800000000','rocket_enabled'=>true,'ssl_store_id'=>'',
   'ssl_enabled'=>false,'ssl_password'=>'','shurjo_username'=>'','shurjo_enabled'=>false,'shurjo_password'=>'','instructions'=>''])
   ->assertSessionHas('success');
  $p=$this->props($u,'/billing');
  $this->assertSame($pack->id,$p['pack']['id'],'Current tag needs pack.id');
  $this->assertSame(['bkash','rocket'],collect($p['platformPayment'])->pluck('method')->all());
  $this->assertNull(collect($p['packs'])->firstWhere('id',$off->id));
  $this->actingAs($u)->post('/billing/claims',['pack_id'=>$off->id])->assertSessionHas('error');
  $this->actingAs($u)->post('/billing/claims',['pack_id'=>$pack->id])->assertSessionHas('success');
  $claim=SellerPaymentClaim::where('business_id',$b->id)->firstOrFail();
  $this->assertEquals(2500,$claim->total_bdt,'no onboarding fee after first purchase');
  // exact design payload: method is the lowercase platformPayment key
  $this->actingAs($u)->post("/billing/claims/{$claim->id}/submit",['method'=>'rocket',
   'sender_number'=>'01712345678','trx_id'=>'TRX12345'])->assertSessionHas('success');
  $this->assertSame('Rocket',$claim->fresh()->method);
  $this->assertSame(500,BusinessWallet::where('business_id',$b->id)->value('balance'),'points only on admin approval');
 }

 public function test_admin_own_shop_view_as_and_zero_points(): void {
  $admin=User::factory()->platformAdmin()->create(); $own=ShopContext::adminShopId();
  $p=$this->props($admin);
  $this->assertTrue($p['hasShop']); $this->assertNotNull($p['packagesData']);
  $this->assertTrue($p['devices']['can_manage'],'admin own shop devices were 403');
  $this->assertTrue($p['staffRoles']['can_manage'],'admin own shop staff was denied');
  $this->actingAs($admin)->post('/settings/business',['name'=>'Admin Shop','mobile'=>'01799999999','address'=>'Dhaka',
   'invoice_slug'=>'AD','default_delivery_cost'=>60,'default_delivery_cost_outside'=>120])->assertSessionHas('success');
  $this->actingAs($admin)->post('/settings/staff-roles',['name'=>'Admin Role','ticks'=>['orders'=>['view'=>true]]])->assertSessionHas('success');
  $this->actingAs($admin)->post('/settings/devices/toggle',['enabled'=>false])->assertSessionHas('success');
  $this->actingAs($admin)->get('/billing')->assertOk();
  // view-as: AI save lands on the VIEWED shop, never the global defaults
  [$b,$u]=$this->shop();
  $this->actingAs($u)->post('/settings/ai-reply',['facebook'=>'draft','whatsapp'=>'draft','instagram'=>'draft','comment'=>'draft','working_hours'=>'']);
  $this->actingAs($admin)->post(route('platform.viewAs.enter',$b))->assertRedirect('/dashboard');
  $this->actingAs($admin)->post('/settings/ai-reply',['facebook'=>'full_auto','whatsapp'=>'draft','instagram'=>'draft','comment'=>'draft','working_hours'=>'8-8'])
   ->assertSessionHas('success');
  $this->actingAs($admin)->post('/settings/ai-negotiation',['max_discount'=>7,'step'=>2,'free_delivery_min'=>900])->assertSessionHas('success');
  $this->actingAs($admin)->post('/settings/business',['name'=>'Viewed Name','invoice_slug'=>'VN','default_delivery_cost'=>65])->assertSessionHas('success');
  $this->assertNull($this->props($admin)['packagesData'],'platform pricing not inside a viewed shop');
  $this->assertSame('full_auto',$this->props($u)['ai']['autonomy']['facebook'],'view-as AI save hit global, shop unchanged');
  $this->assertSame(7,$this->props($u)['ai']['negotiation']['max']);
  $this->assertSame('Viewed Name',Business::find($b->id)->name);
  $this->assertNotSame('full_auto',((array)app(SettingsService::class)->get('ai.autonomy',[]))['facebook'] ?? null);
  // zero points: view-only, billing claim still open
  BusinessWallet::where('business_id',$b->id)->update(['balance'=>0]);
  $this->actingAs($u)->get('/settings')->assertOk();
  $this->actingAs($u)->post('/settings/business',['name'=>'Nope','invoice_slug'=>'VN','default_delivery_cost'=>65])
   ->assertSessionHas('error');
  $this->assertSame('Viewed Name',Business::find($b->id)->name);
  $pack=PointPack::create(['name'=>'Lite','price_bdt'=>500,'credits'=>400,'validity_type'=>'monthly','is_active'=>true,'features'=>[]]);
  $this->actingAs($u)->post('/billing/claims',['pack_id'=>$pack->id])->assertSessionHas('success');
 }
}
