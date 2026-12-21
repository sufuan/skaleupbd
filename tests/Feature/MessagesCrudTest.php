<?php
namespace Tests\Feature;
use App\Models\{AiActivity,AiRule,AiRuleProposal,BusinessWallet,ChannelConnection,ChatMessage,Comment,CommentReply,Conversation,Order,Product,ProductVariant,Role,User};
use App\Services\{MetaGraphService,SettingsService};
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http,Queue};
use Tests\TestCase;

/**
 * Messages full gate 2026-12-20. EXISTING backend only
 * (MessagesController, CommentsController, RuleBrainService,
 * MetaGraphService, MetaWebhookController, OrderService points)
 * driven with the redesign design's EXACT routes, payloads and prop
 * names: Messages/Inbox, Comments, AiActivity + messagesHelpers.
 * No upload exists in the design (composer is text only, saved
 * replies are screen-built), AI config lives in Settings, and no
 * real Meta/Gemini call can leave this file: Http is faked and the
 * only "connected" rows carry a throwaway test token.
 */
class MessagesCrudTest extends TestCase {
 use RefreshDatabase;
 private User $owner; private User $other; private User $admin; private Product $shirt; private Conversation $conv;
 protected function setUp(): void {
  parent::setUp(); $this->withoutVite();
  Http::fake(['*' => Http::response([], 200)]);
  Carbon::setTestNow(Carbon::parse('2026-12-20 06:00:00','UTC')); // 12:00 Dhaka
  DB::table('businesses')->insert([
   ['id'=>1,'name'=>'Chat Shop','public_id'=>'chat','status'=>'approved','created_at'=>now(),'updated_at'=>now()],
   ['id'=>2,'name'=>'Other Shop','public_id'=>'other','status'=>'approved','created_at'=>now(),'updated_at'=>now()]]);
  foreach([1,2] as $biz){
   DB::table('storefronts')->insert(['business_id'=>$biz,'subdomain'=>'sf-'.$biz.'-'.uniqid(),'status'=>'published','created_at'=>now(),'updated_at'=>now()]);
   BusinessWallet::create(['business_id'=>$biz,'balance'=>50,'status'=>'active','first_purchase_at'=>now()]);
  }
  $this->owner=User::factory()->create(['business_id'=>1,'is_owner'=>true,'name'=>'Shop Owner']);
  $this->other=User::factory()->create(['business_id'=>2,'is_owner'=>true,'name'=>'Other Owner']);
  $this->admin=User::factory()->platformAdmin()->create();
  $this->shirt=Product::create(['business_id'=>1,'name'=>'Chat Shirt','sku'=>'CS-1','price'=>1000,'cost'=>600,'stock_qty'=>10,'image'=>'products/shirt.jpg','is_active'=>true]);
  app(SettingsService::class)->set('business.1.default_delivery_cost',80);
  $this->conv=Conversation::create(['business_id'=>1,'channel'=>'facebook','customer_name'=>'Rahim Uddin',
   'customer_phone'=>'+880 1712-345678','customer_address'=>'House 1, Road 2, Dhaka','product_id'=>$this->shirt->id,
   'unread_count'=>2,'needs_human'=>true,'last_message_at'=>now()->subMinutes(5),
   'last_inbound_at'=>now()->subHours(2),'window_expires_at'=>now()->addHours(22)]);
  ChatMessage::create(['business_id'=>1,'conversation_id'=>$this->conv->id,'direction'=>'in','sender'=>'customer','body'=>'dam koto?','status'=>'sent']);
 }
 protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }
 private function props($u,string $url): array { return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props']; }
 private function bal(int $biz=1): int { return (int)BusinessWallet::where('business_id',$biz)->value('balance'); }
 private function comment(array $over=[]): Comment {
  return Comment::create(array_merge(['business_id'=>1,'channel'=>'facebook','post_label'=>'Shirt post',
   'author_name'=>'Karim','body'=>'dam koto?','status'=>'awaiting','product_id'=>$this->shirt->id],$over));
 }
 private function draft(array $over=[]): ChatMessage {
  return ChatMessage::create(array_merge(['business_id'=>1,'conversation_id'=>$this->conv->id,'direction'=>'out',
   'sender'=>'ai','body'=>'Apnar jonno product ti ache.','status'=>'draft','meta'=>[]],$over));
 }
 private function summaryDraft(?Conversation $c=null,array $meta=[]): ChatMessage {
  $c ??= $this->conv;
  return ChatMessage::create(['business_id'=>1,'conversation_id'=>$c->id,'direction'=>'out','sender'=>'ai','status'=>'draft',
   'body'=>$c->customer_name."\nফোন: ".$c->customer_phone."\nঠিকানা: ".$c->customer_address.
    "\nChat Shirt (×1) 1,000 টাকা\nডেলিভারি চার্জ: 80 টাকা\nমোট: 1,080 টাকা (Cash on Delivery)",
   'meta'=>array_merge(['kind'=>'order_summary','product_id'=>$this->shirt->id,'total'=>1080,'unit_price'=>1000,'variant_name'=>null,'qty'=>1,'delivery'=>80],$meta)]);
 }

 public function test_inbox_props_live_product_window_delivery_and_report(): void {
  $rule=AiRule::create(['business_id'=>1,'name'=>'Price answer','trigger_type'=>'intent','match_text'=>'price','action'=>'answer','active'=>true]);
  ChatMessage::create(['business_id'=>1,'conversation_id'=>$this->conv->id,'direction'=>'out','sender'=>'ai','body'=>'dam janiye dilam','status'=>'sent','ai_rule_id'=>$rule->id]);
  $d=$this->summaryDraft();
  Order::create(['business_id'=>1,'invoice_no'=>'INV-1','customer_name'=>'Rahim Uddin','customer_phone'=>'01712345678',
   'source'=>'FB','status'=>'Delivered','grand_total'=>1080,'subtotal'=>1000,'delivery_charge'=>80]);
  AiActivity::create(['business_id'=>1,'action'=>'auto_sent','detail'=>'Rahim - price','ai_rule_id'=>$rule->id,'conversation_id'=>$this->conv->id]);
  $p=$this->props($this->owner,'/messages/inbox?c='.$this->conv->id);
  $row=$p['conversations'][0];
  $this->assertSame('Chat Shirt',$row['product_name']); $this->assertSame('CS-1',$row['product_sku']);
  $this->assertSame('+880 1712-345678',$row['customer_phone']);
  $this->assertTrue($row['order_taken'],'Order Taken tab has data'); $this->assertTrue($row['has_draft']);
  $this->assertSame(0,$row['unread'],'opening the thread marks it read');
  $s=$p['selected'];
  $this->assertTrue($s['window_open']); $this->assertSame(22,$s['window_hours_left']);
  $this->assertEquals(80,$s['delivery_charge'],'shop charge, not the screen 60 fallback');
  $this->assertSame('CS-1',$s['product']['sku']); $this->assertSame('/storage/products/shirt.jpg',$s['product']['image']);
  $this->assertSame(10,$s['product']['available']); $this->assertEquals(1000,$s['product']['price']);
  $this->assertSame(1,$s['stats']['orders']); $this->assertSame(100,$s['stats']['success']);
  $this->assertEquals(1080,$s['stats']['ltv']); $this->assertSame('INV-1',$s['orders'][0]['invoice']);
  $this->assertSame('Price answer',collect($s['messages'])->firstWhere('sender','ai')['rule']);
  $card=collect($s['drafts'])->firstWhere('id',$d->id);
  $this->assertSame('order_summary',$card['kind']);
  $this->assertSame('Chat Shirt',$card['order_summary']['product_name']);
  $this->assertEquals(1000,$card['order_summary']['subtotal']);
  $this->assertEquals(80,$card['order_summary']['delivery_charge']);
  $this->assertEquals(1080,$card['order_summary']['total']);
  $this->assertEquals(1080,$card['money_check']['draft_total']);
  $this->assertSame(1,$p['report']['conversations']); $this->assertSame(1,$p['report']['drafts_waiting']);
  $this->assertSame(1,$p['report']['orders_from_chat']); $this->assertEquals(1080,$p['report']['orders_revenue']);
  $this->assertSame(1,collect($p['report']['rule_stats'])->firstWhere('name','Price answer')['count']);
  $this->assertSame('draft',$p['aiMode']); $this->assertFalse($p['aiPanic']); $this->assertFalse($p['listTruncated']);
  // offer price is the live price; variant stock is the shelf; stock 0 is visible
  $this->shirt->update(['offer_price'=>850]);
  $this->assertEquals(850,$this->props($this->owner,'/messages/inbox')['selected']['product']['price']);
  $vp=Product::create(['business_id'=>1,'name'=>'Panjabi','sku'=>'PJ-1','price'=>1500,'stock_qty'=>0,'is_active'=>true]);
  ProductVariant::create(['product_id'=>$vp->id,'business_id'=>1,'name'=>'Size: L','sku'=>'PJ-1-L','price'=>1600,'stock_qty'=>6]);
  $vc=Conversation::create(['business_id'=>1,'channel'=>'whatsapp','customer_name'=>'Sakib','product_id'=>$vp->id,'last_message_at'=>now()]);
  $this->assertSame(6,$this->props($this->owner,'/messages/inbox?c='.$vc->id)['selected']['product']['available']);
  $this->shirt->update(['stock_qty'=>0]);
  $s=$this->props($this->owner,'/messages/inbox?c='.$this->conv->id)['selected'];
  $this->assertSame(0,$s['product']['available'],'design can finally block the order button');
  // closed window is honest, unknown/foreign selection never leaks
  $this->conv->update(['window_expires_at'=>now()->subHour()]);
  $s=$this->props($this->owner,'/messages/inbox?c='.$this->conv->id)['selected'];
  $this->assertFalse($s['window_open']); $this->assertNull($s['window_hours_left']);
  $foreign=Conversation::create(['business_id'=>2,'channel'=>'facebook','customer_name'=>'Foreign','last_message_at'=>now()]);
  $p=$this->props($this->owner,'/messages/inbox?c='.$foreign->id);
  $this->assertNotSame($foreign->id,$p['selected']['id']);
  $this->assertCount(0,collect($p['conversations'])->where('customer_name','Foreign'));
 }

 public function test_reply_toggle_ai_draft_approve_reject_and_meta_failure(): void {
  // design composer payload: {body}
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>'Assalamu alaikum, achi.'])
   ->assertSessionHas('success');
  $m=ChatMessage::where('sender','staff')->latest('id')->firstOrFail();
  $this->assertSame($this->owner->id,$m->user_id); $this->assertFalse((bool)$this->conv->fresh()->needs_human);
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>''])->assertSessionHasErrors('body');
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>str_repeat('a',4001)])->assertSessionHasErrors('body');
  // take over / give back
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/toggle-ai",[]);
  $this->assertTrue((bool)$this->conv->fresh()->ai_paused);
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/toggle-ai",[]);
  $this->assertFalse((bool)$this->conv->fresh()->ai_paused);
  // live thread, no token: saved as failed, chat STAYS needs-human, no fake success
  $live=Conversation::create(['business_id'=>1,'channel'=>'facebook','customer_name'=>'Live','external_id'=>'PSID-1',
   'needs_human'=>true,'last_message_at'=>now()]);
  $this->actingAs($this->owner)->post("/messages/conversations/{$live->id}/reply",['body'=>'hello'])->assertSessionHas('error');
  $failed=ChatMessage::where('conversation_id',$live->id)->latest('id')->firstOrFail();
  $this->assertSame('failed',$failed->meta['send_status']);
  $this->assertTrue((bool)$live->fresh()->needs_human);
  $s=$this->props($this->owner,'/messages/inbox?c='.$live->id)['selected'];
  $this->assertSame('failed',$s['messages'][0]['send_status'],'thread shows the failure');
  // draft approve (edited, design sends {body} only when editing) + proposal, no rule by itself
  $d=$this->draft();
  $this->actingAs($this->owner)->post("/messages/drafts/{$d->id}/approve",['body'=>'Ji, product ti ache. Order korben?'])
   ->assertSessionHas('success');
  $this->assertSame('sent',$d->fresh()->status);
  $this->assertSame(1,AiRuleProposal::where('business_id',1)->where('status','pending')->count());
  $this->assertSame(0,AiRule::where('business_id',1)->where('name','like','Learned:%')->count(),'nothing enters Rule Brain unapproved');
  $this->actingAs($this->owner)->post("/messages/drafts/{$d->id}/approve",[])->assertSessionHas('error'); // double approve
  $this->actingAs($this->owner)->post("/messages/drafts/{$d->id}/reject",[])->assertSessionHas('error'); // sent stays sent
  $d2=$this->draft();
  $this->actingAs($this->owner)->post("/messages/drafts/{$d2->id}/reject",[])->assertSessionHas('success');
  $this->assertSame('rejected',$d2->fresh()->status);
  // money guard at approval: figures that are not the live price are held, never sent
  $bad=$this->draft(['body'=>'Chat Shirt er dam 5,555 taka.']);
  $this->actingAs($this->owner)->post("/messages/drafts/{$bad->id}/approve",[])->assertSessionHas('error');
  $this->assertSame('flagged',$bad->fresh()->status);
  // isolation
  $fc=Conversation::create(['business_id'=>2,'channel'=>'facebook','customer_name'=>'Foreign']);
  $fd=ChatMessage::create(['business_id'=>2,'conversation_id'=>$fc->id,'direction'=>'out','sender'=>'ai','body'=>'x','status'=>'draft']);
  $this->actingAs($this->owner)->post("/messages/conversations/{$fc->id}/reply",['body'=>'hi'])->assertForbidden();
  $this->actingAs($this->owner)->post("/messages/conversations/{$fc->id}/toggle-ai",[])->assertForbidden();
  $this->actingAs($this->owner)->post("/messages/drafts/{$fd->id}/approve",[])->assertForbidden();
  $this->actingAs($this->owner)->post("/messages/drafts/{$fd->id}/reject",[])->assertForbidden();
 }

 public function test_order_summary_approve_one_point_stock_zero_and_no_fake_customer(): void {
  $d=$this->summaryDraft();
  $this->actingAs($this->owner)->post("/messages/drafts/{$d->id}/approve",[])->assertSessionHas('success');
  $o=Order::where('business_id',1)->latest('id')->firstOrFail();
  $this->assertSame('FB',$o->source); $this->assertSame('01712345678',$o->customer_phone);
  $this->assertEquals(1080,(float)$o->grand_total,'summary total exactly, server side');
  $this->assertEquals(80,(float)$o->delivery_charge);
  $this->assertSame(49,$this->bal(),'exactly one point');
  $this->actingAs($this->owner)->post("/messages/drafts/{$d->id}/approve",[])->assertSessionHas('error');
  $this->assertSame(1,Order::where('business_id',1)->count()); $this->assertSame(49,$this->bal());
  $row=$this->props($this->owner,'/messages/inbox')['conversations'][0];
  $this->assertTrue($row['order_taken']);
  // stock emptied after the summary was drafted: blocked before send, draft waits, no point
  $c2=Conversation::create(['business_id'=>1,'channel'=>'facebook','customer_name'=>'Nusrat','customer_phone'=>'01812345678',
   'customer_address'=>'Dhaka','product_id'=>$this->shirt->id,'last_message_at'=>now()]);
  $d2=$this->summaryDraft($c2); $this->shirt->update(['stock_qty'=>0]);
  $this->actingAs($this->owner)->post("/messages/drafts/{$d2->id}/approve",[])->assertSessionHas('error');
  $this->assertSame('draft',$d2->fresh()->status);
  $this->assertSame(1,Order::where('business_id',1)->count()); $this->assertSame(49,$this->bal());
  // qty past the shelf is blocked too
  $this->shirt->update(['stock_qty'=>1]);
  $d3=$this->summaryDraft($c2,['qty'=>3,'total'=>3080]);
  $this->actingAs($this->owner)->post("/messages/drafts/{$d3->id}/approve",[])->assertSessionHas('error');
  $this->assertSame(1,Order::where('business_id',1)->count());
  // no phone: no invented name/number, no order
  $this->shirt->update(['stock_qty'=>10]);
  $c3=Conversation::create(['business_id'=>1,'channel'=>'whatsapp','customer_name'=>'+8801999999999',
   'customer_address'=>'Dhaka','product_id'=>$this->shirt->id,'last_message_at'=>now()]);
  $d4=$this->summaryDraft($c3);
  $this->actingAs($this->owner)->post("/messages/drafts/{$d4->id}/approve",[])->assertSessionHas('error');
  $this->assertSame(1,Order::where('business_id',1)->count()); $this->assertSame(49,$this->bal());
 }

 public function test_comments_full_crud_and_meta_failures_are_honest(): void {
  $c=$this->comment(['author_ref'=>'PSID-9']);
  Conversation::create(['business_id'=>1,'channel'=>'facebook','customer_name'=>'Karim','external_id'=>'PSID-9','last_message_at'=>now()]);
  $p=$this->props($this->owner,'/messages/comments');
  $this->assertSame('Chat Shop',$p['shop_name']); $this->assertSame(1,$p['counts']['today']);
  $this->assertSame(1,$p['counts']['awaiting']); $this->assertSame(['Shirt post'],$p['posts']);
  $this->assertNotNull($p['comments'][0]['conversation_id'],'Open in Inbox points at the chat');
  // public reply {body}, like toggle, hide/unhide restores, done, delete
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/reply",['body'=>'Dam inbox e janiye dilam.'])->assertSessionHas('success');
  $this->assertSame('replied',$c->fresh()->status);
  $this->assertSame('sent',CommentReply::where('comment_id',$c->id)->value('status'));
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/like",[]);
  $this->assertTrue((bool)$c->fresh()->liked);
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/like",[]);
  $this->assertFalse((bool)$c->fresh()->liked);
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/hide",[]);
  $this->assertSame('hidden',$c->fresh()->status);
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/reply",['body'=>'x'])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/done",[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/hide",[]);
  $this->assertSame('replied',$c->fresh()->status,'unhide restores what it was');
  // private reply: design posts {}, live offer price, once only
  $this->shirt->update(['offer_price'=>850]);
  $c2=$this->comment(['author_name'=>'Rina']);
  $this->actingAs($this->owner)->post("/messages/comments/{$c2->id}/private-reply",[])->assertSessionHas('success');
  $this->assertSame('private_sent',$c2->fresh()->status);
  $this->assertStringContainsString('850',$c2->fresh()->private_reply_body);
  $this->actingAs($this->owner)->post("/messages/comments/{$c2->id}/private-reply",[])->assertSessionHas('error');
  $old=$this->comment(); $old->forceFill(['created_at'=>now()->subDays(9)])->save();
  $this->actingAs($this->owner)->post("/messages/comments/{$old->id}/private-reply",[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/comments/{$old->id}/done",[]);
  $this->assertSame('done',$old->fresh()->status);
  $this->actingAs($this->owner)->delete("/messages/comments/{$old->id}")->assertSessionHas('success');
  $this->assertNull(Comment::find($old->id));
  // live comment, no token: nothing is faked and every chance stays retryable
  $live=$this->comment(['external_id'=>'CMT-1','author_name'=>'Live']);
  $this->actingAs($this->owner)->post("/messages/comments/{$live->id}/reply",['body'=>'hello'])->assertSessionHas('error');
  $this->assertSame('awaiting',$live->fresh()->status);
  $this->assertSame('failed',CommentReply::where('comment_id',$live->id)->value('status'));
  $this->actingAs($this->owner)->post("/messages/comments/{$live->id}/private-reply",[])->assertSessionHas('error');
  $this->assertNull($live->fresh()->private_reply_at,'the one private reply is not burned');
  $this->assertSame('awaiting',$live->fresh()->status);
  $this->actingAs($this->owner)->post("/messages/comments/{$live->id}/like",[])->assertSessionHas('error');
  $this->assertFalse((bool)$live->fresh()->liked);
  $this->actingAs($this->owner)->delete("/messages/comments/{$live->id}")->assertSessionHas('error');
  $this->assertNotNull(Comment::find($live->id),'still public, still reachable');
  $this->actingAs($this->owner)->post("/messages/comments/{$live->id}/hide",[])->assertSessionHas('error');
  // isolation on every verb
  $f=Comment::create(['business_id'=>2,'channel'=>'facebook','post_label'=>'X','author_name'=>'Foreign','body'=>'x','status'=>'awaiting']);
  foreach(['reply','ai-draft','private-reply','like','hide','done'] as $v)
   $this->actingAs($this->owner)->post("/messages/comments/{$f->id}/{$v}",['body'=>'x'])->assertForbidden();
  $this->actingAs($this->owner)->delete("/messages/comments/{$f->id}")->assertForbidden();
 }

 public function test_comment_ai_draft_approve_reject_and_full_auto_dispatch(): void {
  $c=$this->comment();
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/ai-draft",[])->assertSessionHas('success');
  $r=CommentReply::where('comment_id',$c->id)->firstOrFail();
  $this->assertContains($r->status,['draft','flagged']);
  $this->assertStringContainsString('1,000',$r->body,'live price from inventory');
  $this->actingAs($this->owner)->post("/messages/comments/{$c->id}/ai-draft",[])->assertSessionHas('error'); // one waiting
  $this->actingAs($this->owner)->post("/messages/comment-replies/{$r->id}/approve",['body'=>'Dam 1,000 taka, inbox korun.'])
   ->assertSessionHas('success');
  $this->assertSame('sent',$r->fresh()->status); $this->assertSame('replied',$c->fresh()->status);
  $this->assertSame(1,AiRuleProposal::where('business_id',1)->where('status','pending')->count(),'staff edit is a proposal only');
  $this->actingAs($this->owner)->post("/messages/comment-replies/{$r->id}/approve",[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/comment-replies/{$r->id}/reject",[])->assertSessionHas('error');
  $c2=$this->comment();
  $this->actingAs($this->owner)->post("/messages/comments/{$c2->id}/ai-draft",[])->assertSessionHas('success');
  $r2=CommentReply::where('comment_id',$c2->id)->firstOrFail();
  $this->actingAs($this->owner)->post("/messages/comment-replies/{$r2->id}/reject",[])->assertSessionHas('success');
  $this->assertSame('rejected',$r2->fresh()->status);
  // no product, no honest price: a waiting clarification draft, nothing invented (live "Dam koto", 2026-12-21)
  $c3=$this->comment(['product_id'=>null,'body'=>'dam koto?']);
  $this->actingAs($this->owner)->post("/messages/comments/{$c3->id}/ai-draft",[])->assertRedirect();
  $this->assertSame('draft',$c3->replies()->sole()->status);
  // full-auto on a live comment with no token: dispatched, refused, back to a waiting draft
  app(SettingsService::class)->set('ai.1.autonomy',['facebook'=>'draft','whatsapp'=>'draft','instagram'=>'draft','comment'=>'full_auto']);
  $live=$this->comment(['external_id'=>'CMT-2']);
  $this->actingAs($this->owner)->post("/messages/comments/{$live->id}/ai-draft",[])->assertSessionHas('error');
  $this->assertSame('draft',CommentReply::where('comment_id',$live->id)->value('status'));
  $this->assertSame('awaiting',$live->fresh()->status);
  // full-auto local record: sent
  $c4=$this->comment();
  $this->actingAs($this->owner)->post("/messages/comments/{$c4->id}/ai-draft",[])->assertSessionHas('success');
  $this->assertSame('sent',CommentReply::where('comment_id',$c4->id)->value('status'));
  // connected Page (throwaway token, Http faked): the reply really goes to Graph
  ChannelConnection::create(['business_id'=>1,'channel'=>'facebook','external_id'=>'PAGE-1','status'=>'connected',
   'token_enc'=>MetaGraphService::encrypt('test-token-only')]);
  $c5=$this->comment(['external_id'=>'CMT-3']);
  $this->actingAs($this->owner)->post("/messages/comments/{$c5->id}/reply",['body'=>'hello'])->assertSessionHas('success');
  Http::assertSent(fn($req)=>str_contains($req->url(),'CMT-3/comments'));
  $this->actingAs($this->owner)->post("/messages/comments/{$c5->id}/like",[]);
  Http::assertSent(fn($req)=>str_contains($req->url(),'CMT-3/likes'));
  $this->actingAs($this->owner)->delete("/messages/comments/{$c5->id}")->assertSessionHas('success');
  $this->assertNull(Comment::find($c5->id));
 }

 public function test_ai_activity_props_draft_queue_suggested_rules_and_panic(): void {
  $d=$this->draft(); $s=$this->summaryDraft();
  $c=$this->comment();
  $cr=CommentReply::create(['business_id'=>1,'comment_id'=>$c->id,'kind'=>'public','sender'=>'ai','body'=>'dam janiye dilam','status'=>'flagged']);
  AiRuleProposal::create(['business_id'=>1,'title'=>'Staff edit','detail'=>'note','status'=>'pending',
   'rule_data'=>['customer_message'=>'delivery kobe?','edited_body'=>'2-3 dine paben.','pattern_key'=>'p1']]);
  AiRuleProposal::create(['business_id'=>1,'title'=>'Old','detail'=>'x','status'=>'rejected','rule_data'=>[]]);
  AiActivity::create(['business_id'=>1,'action'=>'handed_human','detail'=>'Rahim Uddin — stock question needs a person','conversation_id'=>$this->conv->id,'source'=>'brain','latency_ms'=>1200]);
  AiActivity::create(['business_id'=>1,'action'=>'auto_sent','detail'=>'Rahim - price','conversation_id'=>$this->conv->id,'source'=>'talker','latency_ms'=>800]);
  Order::create(['business_id'=>1,'invoice_no'=>'INV-9','customer_name'=>'Rahim','customer_phone'=>'01712345678',
   'source'=>'FB','status'=>'Delivered','grand_total'=>1080,'subtotal'=>1000,'delivery_charge'=>80]);
  $p=$this->props($this->owner,'/messages/activity');
  $this->assertSame(3,$p['stats']['drafts_waiting']);
  $this->assertSame(1,$p['stats']['handed']); $this->assertSame(1,$p['stats']['orders_taken']);
  $this->assertEquals(1080,$p['stats']['orders_revenue']);
  $this->assertSame(1,$p['metrics']['auto_sent']); $this->assertNotNull($p['metrics']['avg_latency_s']);
  $q=collect($p['draftQueue']);
  $this->assertSame('order_summary',$q->firstWhere('id',$s->id)['summary_kind']);
  $this->assertSame('chat',$q->firstWhere('id',$d->id)['kind']);
  $this->assertSame('dam koto?',$q->firstWhere('id',$d->id)['customer_text']);
  $this->assertSame('comment',collect($p['draftQueue'])->first(fn($x)=>$x['kind']==='comment')['kind']);
  $this->assertCount(1,$p['suggestedRules'],'pending only');
  $this->assertSame('delivery kobe?',$p['suggestedRules'][0]['trigger_sample']);
  $this->assertSame('2-3 dine paben.',$p['suggestedRules'][0]['proposed_reply']);
  $this->assertSame(1,$p['suggestedRules'][0]['occurrences']);
  $this->assertStringContainsString('stock question',$p['handed'][0]['reason']);
  $this->assertNotEmpty($p['feed']);
  // approving from the activity queue uses the same routes the design posts
  $this->actingAs($this->owner)->post("/messages/comment-replies/{$cr->id}/approve",[])->assertSessionHas('success');
  // panic is platform-wide: seller cannot, admin can, and the inbox says so
  $this->actingAs($this->owner)->post('/messages/panic',[])->assertForbidden();
  $this->actingAs($this->admin)->post('/messages/panic',[])->assertSessionHas('success');
  $this->assertTrue($this->props($this->owner,'/messages/inbox')['aiPanic']);
  $c2=$this->comment();
  $this->actingAs($this->owner)->post("/messages/comments/{$c2->id}/ai-draft",[])->assertSessionHas('error');
  $this->assertSame(0,CommentReply::where('comment_id',$c2->id)->count(),'paused AI writes nothing');
  $this->actingAs($this->admin)->post('/messages/panic',[])->assertSessionHas('success');
  $this->assertFalse($this->props($this->owner,'/messages/inbox')['aiPanic']);
 }

 public function test_webhook_verify_signature_routing_dedupe_and_comment_intake(): void {
  Queue::fake();
  $settings=app(SettingsService::class);
  $settings->set('meta.verify_token','verify-me');
  $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=verify-me&hub_challenge=12345')
   ->assertOk()->assertSee('12345');
  $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=1')->assertForbidden();
  ChannelConnection::create(['business_id'=>1,'channel'=>'facebook','external_id'=>'PAGE-1','status'=>'connected',
   'token_enc'=>MetaGraphService::encrypt('test-token-only')]);
  $payload=['object'=>'page','entry'=>[['id'=>'PAGE-1',
   'messaging'=>[['sender'=>['id'=>'PSID-7'],'message'=>['mid'=>'m.1','text'=>'hello']]],
   'changes'=>[['field'=>'feed','value'=>['item'=>'comment','verb'=>'add','comment_id'=>'CMT-7','post_id'=>'POST-7',
     'from'=>['name'=>'Tania','id'=>'PSID-8'],'message'=>'nice']]]]]];
  $this->postJson('/api/webhooks/meta',$payload)->assertOk();
  $conv=Conversation::where('business_id',1)->where('external_id','PSID-7')->firstOrFail();
  $this->assertSame(1,ChatMessage::where('conversation_id',$conv->id)->where('direction','in')->count());
  $this->assertSame(1,Comment::where('business_id',1)->where('external_id','CMT-7')->count());
  $this->postJson('/api/webhooks/meta',$payload)->assertOk(); // Meta redelivery
  $this->assertSame(1,ChatMessage::where('conversation_id',$conv->id)->where('direction','in')->count());
  $this->assertSame(1,Comment::where('external_id','CMT-7')->count());
  // unknown Page: dropped, never guessed into a shop
  $payload['entry'][0]['id']='PAGE-UNKNOWN';
  $payload['entry'][0]['messaging'][0]['message']['mid']='m.2';
  $payload['entry'][0]['messaging'][0]['sender']['id']='PSID-X';
  $this->postJson('/api/webhooks/meta',$payload)->assertOk();
  $this->assertSame(0,Conversation::where('external_id','PSID-X')->count());
  // signature: with a secret saved, unsigned is refused and signed passes
  $settings->set('meta.app_secret_enc',MetaGraphService::encrypt('test-secret'));
  $body=json_encode(['object'=>'page','entry'=>[]]);
  $this->call('POST','/api/webhooks/meta',[],[],[],['CONTENT_TYPE'=>'application/json'],$body)->assertForbidden();
  $sig='sha256='.hash_hmac('sha256',$body,'test-secret');
  $this->call('POST','/api/webhooks/meta',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_X_HUB_SIGNATURE_256'=>$sig],$body)->assertOk();
 }

 public function test_admin_staff_permissions_and_zero_balance(): void {
  // admin own shop: every Messages page opens directly, no gate, no points
  foreach(['/messages/inbox','/messages/comments','/messages/activity'] as $u) $this->props($this->admin,$u);
  $own=ShopContext::adminShopId();
  $ac=Conversation::create(['business_id'=>$own,'channel'=>'facebook','customer_name'=>'Admin Chat','last_message_at'=>now()]);
  $this->actingAs($this->admin)->post("/messages/conversations/{$ac->id}/reply",['body'=>'hi'])->assertSessionHas('success');
  $this->assertSame(0,DB::table('token_ledger')->where('business_id',$own)->count());
  // view-as seller: full power in that shop
  $s=[ShopContext::SESSION_BUSINESS=>1,ShopContext::SESSION_ADMIN=>$this->admin->id,ShopContext::SESSION_STARTED=>now()->timestamp];
  $this->actingAs($this->admin)->withSession($s)->get('/messages/inbox')->assertOk();
  $this->actingAs($this->admin)->withSession($s)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>'admin here'])
   ->assertSessionHas('success');
  $d=$this->summaryDraft();
  $this->actingAs($this->admin)->withSession($s)->post("/messages/drafts/{$d->id}/approve",[])->assertSessionHas('success');
  $this->assertSame(49,$this->bal(),'seller order, seller point');
  // staff ticks: edit works, view reads only, delete needs its tick, none is shut out
  $mk=function(array $msg){ $role=Role::create(['business_id'=>1,'name'=>'R '.uniqid(),'permissions'=>[
     'dashboard'=>['view'=>true,'edit'=>false,'delete'=>false,'export'=>false],
     'messages'=>array_merge(['view'=>false,'edit'=>false,'delete'=>false,'export'=>false],$msg)]]);
    return User::factory()->create(['business_id'=>1,'role'=>'staff','role_id'=>$role->id,'staff_active'=>true,'name'=>'Chat Staff']); };
  $agent=$mk(['view'=>true,'edit'=>true]);
  $this->actingAs($agent)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>'staff reply'])->assertSessionHas('success');
  $c=$this->comment();
  $this->actingAs($agent)->delete("/messages/comments/{$c->id}")->assertForbidden();
  $lead=$mk(['view'=>true,'edit'=>true,'delete'=>true]);
  $this->actingAs($lead)->delete("/messages/comments/{$c->id}")->assertSessionHas('success');
  $viewer=$mk(['view'=>true]); $this->props($viewer,'/messages/inbox');
  $this->actingAs($viewer)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>'x'])->assertForbidden();
  $none=$mk([]);
  foreach(['/messages/inbox','/messages/comments','/messages/activity'] as $u)
   $this->actingAs($none)->get($u)->assertForbidden();
  // zero balance: view only, nothing moves
  BusinessWallet::where('business_id',1)->update(['balance'=>0]);
  foreach(['/messages/inbox','/messages/comments','/messages/activity'] as $u) $this->props($this->owner,$u);
  $n=ChatMessage::count(); $c2=$this->comment(); $d2=$this->draft();
  $this->actingAs($this->owner)->post("/messages/conversations/{$this->conv->id}/reply",['body'=>'x'])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/drafts/{$d2->id}/approve",[])->assertSessionHas('error');
  $this->actingAs($this->owner)->post("/messages/comments/{$c2->id}/reply",['body'=>'x'])->assertSessionHas('error');
  $this->assertSame($n+1,ChatMessage::count(),'only the fixture draft');
  $this->assertSame('awaiting',$c2->fresh()->status); $this->assertSame(0,$this->bal());
 }
}
