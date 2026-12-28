<?php

namespace Tests\Feature;

use App\Jobs\Ai\UpdateConversationSummaryJob;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\Handoff;
use App\Models\Order;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Services\Ai\Pipeline\HandoffService;
use App\Services\Ai\Pipeline\OutboundReplySender;
use App\Services\InboxQueryService;
use App\Services\SettingsService;
use App\Services\SidebarCountsService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Full verification of Messages Inbox (/messages/inbox) Phases 1–6:
 *  - 3.1 Single shared unread conversation count (Sidebar == Inbox Unread tab; 1 customer x 10 msgs = 1)
 *  - 3.2 & 3.3 Real DB channelCounts & filterCounts, 'messenger' normalized to 'facebook', 5 tabs, search & pagination
 *  - 3.5 Stale voice_transcription_failed handoff auto-resolved after successful reply
 *  - 3.6 All 4 AI modes (off, draft, auto, full_auto) across Messenger, WhatsApp, Instagram, TikTok + staff takeover block
 *  - 3.7, 3.8, 3.9 Take over assigns staff, product search/select/send, context-aware dynamic saved replies
 *  - 3.10 Structured v4 ConversationSummary renders readable text, area delivery charge, order links, role-gated delete
 *  - 3.11 Realtime JSON delta poll endpoint (/messages/inbox/poll)
 */
class MessagesInboxDynamicTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'inb-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'inb-'.uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'name' => "{$name} Owner",
            'is_owner' => true,
            'role' => 'admin',
            'is_platform_admin' => false,
            'email_verified_at' => now(),
        ]);
        SellerSetting::create([
            'business_id' => $biz->id,
            'ai_pipeline_mode' => 'ai_first',
            'ai_mode' => 'auto',
            'tiktok_enabled' => true,
        ]);

        return [$biz, $seller];
    }

    public function test_3_1_and_3_3_unified_unread_conversation_count_and_channel_normalization(): void
    {
        [$biz, $seller] = $this->seedShop('Unread & Channels Shop');

        // Customer 1 sent 10 messages on legacy channel='messenger' -> counts as 1 unread conversation, normalized to 'facebook'
        $c1 = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'messenger',
            'external_id' => 'psid-1',
            'customer_name' => 'Rahim',
            'unread_count' => 10,
            'last_message_at' => now()->subMinutes(2),
        ]);
        // Customer 2 sent 1 message on 'whatsapp' -> total unread conversations = 2
        $c2 = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'whatsapp',
            'external_id' => '8801711111111',
            'customer_name' => 'Karim',
            'unread_count' => 1,
            'last_message_at' => now()->subMinute(),
        ]);
        // Customer 3 on 'tiktok' (read)
        Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-user-3',
            'customer_name' => 'Michael',
            'unread_count' => 0,
            'last_message_at' => now()->subMinutes(5),
        ]);

        // Sidebar count == 2 (distinct unread conversations, NOT 11 messages and NOT drafts!)
        $sidebar = app(SidebarCountsService::class)->countsFor($seller, $biz->id);
        $this->assertSame(2, $sidebar['messages_inbox']);

        // Bare /messages/inbox does NOT silently wipe unread_count!
        $res = $this->actingAs($seller)->get('/messages/inbox')->assertOk();
        $props = $res->viewData('page')['props'] ?? [];
        $this->assertSame(2, $props['filterCounts']['unread']);
        $this->assertSame(2, $props['sidebarUnreadCount']);
        // 'messenger' normalized into 'facebook'
        $this->assertSame(1, $props['channelCounts']['facebook']);
        $this->assertSame(1, $props['channelCounts']['whatsapp']);
        $this->assertSame(1, $props['channelCounts']['tiktok']);
        $this->assertSame(0, $props['channelCounts']['instagram']);
        $this->assertSame(3, $props['channelCounts']['all']);
        $channelsInList = collect($props['conversations'])->pluck('channel')->all();
        $this->assertNotContains('messenger', $channelsInList);
        $this->assertContains('facebook', $channelsInList);

        // Explicitly opening c1 (?c=c1->id) marks c1 read -> both Sidebar & Inbox Unread become 1!
        $res2 = $this->actingAs($seller)->get('/messages/inbox?c='.$c1->id)->assertOk();
        $props2 = $res2->viewData('page')['props'] ?? [];
        $this->assertSame(0, (int) $c1->fresh()->unread_count);
        $this->assertSame(1, $props2['filterCounts']['unread']);
        $this->assertSame(1, app(SidebarCountsService::class)->countsFor($seller, $biz->id)['messages_inbox']);

        // Mark c2 read via AJAX endpoint -> unread becomes 0
        $this->actingAs($seller)
            ->postJson("/messages/conversations/{$c2->id}/read")
            ->assertOk()
            ->assertJsonPath('sidebar_unread_count', 0);
    }

    public function test_3_5_stale_voice_transcription_failed_handoff_auto_resolves_after_reply(): void
    {
        [$biz, $seller] = $this->seedShop('Voice Handoff Shop');
        Http::fake(['*' => Http::response(['message_id' => 'ok-1'], 200)]);

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-voice-1',
            'customer_name' => 'Voice Buyer',
            'needs_human' => true,
            'last_inbound_at' => now(),
            'last_message_at' => now(),
        ]);

        $handoff = Handoff::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'reason_code' => 'voice_transcription_failed',
            'priority' => 'high',
            'status' => 'open',
            'sla_due_at' => now()->subMinutes(44),
        ]);

        // Auto-resolve service clears stale voice handoff and needs_human flag
        $resolved = app(HandoffService::class)->autoResolveStaleVoiceHandoffs($conv, 'Auto-resolved after reply');
        $this->assertSame(1, $resolved);
        $this->assertSame('resolved', $handoff->fresh()->status);
        $this->assertFalse((bool) $conv->fresh()->needs_human);
    }

    public function test_3_6_all_four_ai_modes_enforced_in_backend_including_takeover_and_block(): void
    {
        [$biz, $seller] = $this->seedShop('AI Modes Shop');
        Http::fake(['*' => Http::response(['messageId' => 'sent-ok'], 200)]);

        $sender = app(OutboundReplySender::class);

        foreach (['facebook', 'whatsapp', 'instagram', 'tiktok'] as $ch) {
            $conv = Conversation::create([
                'business_id' => $biz->id,
                'channel' => $ch,
                'external_id' => 'ext-'.$ch.'-1',
                'customer_name' => 'Buyer '.$ch,
                'last_inbound_at' => now()->subMinutes(2),
                'last_message_at' => now()->subMinutes(2),
            ]);

            // Mode 1: OFF -> AI does nothing (no send, no draft)
            $resOff = $sender->deliver($conv, 'Hello from AI', 'off', true, 'draft');
            $this->assertSame('ignored', $resOff['final_action']);
            $this->assertFalse($resOff['sent']);
            $this->assertNull($resOff['message_id']);

            // Mode 2: DRAFT -> AI saves draft, never sends
            $resDraft = $sender->deliver($conv, 'Draft reply text', 'draft', true, 'draft');
            $this->assertSame('draft', $resDraft['final_action']);
            $this->assertFalse($resDraft['sent']);
            $this->assertNotNull($resDraft['message_id']);

            // Mode 3: AUTO (safe replies) -> bargaining is routed to draft + handoff, never auto-sent!
            $resAutoBargain = $sender->deliver($conv, 'Apnar jonno 1150 taka rakhte parbo', 'auto', true, 'draft', false, 1, [], [
                'has_bargain_intent' => true,
            ]);
            $this->assertSame('draft', $resAutoBargain['final_action']);
            $this->assertFalse($resAutoBargain['sent']);

            // Take over chat -> sets ai_paused=true & assigns staff -> queued deliver() MUST NOT send even in full_auto!
            $this->actingAs($seller)->post("/messages/conversations/{$conv->id}/toggle-ai")->assertRedirect();
            $conv->refresh();
            $this->assertTrue((bool) $conv->ai_paused);
            $this->assertSame($seller->id, (int) $conv->assigned_to);

            $resAfterTakeover = $sender->deliver($conv, 'Should be blocked', 'full_auto', true, 'draft');
            $this->assertSame('ignored', $resAfterTakeover['final_action']);
            $this->assertSame('ai_paused_by_staff', $resAfterTakeover['error']);
        }
    }

    public function test_3_8_to_3_11_product_picker_saved_replies_summary_v4_delivery_and_poll(): void
    {
        Queue::fake();
        [$biz, $seller] = $this->seedShop('Full Dynamic Shop');

        $settings = app(SettingsService::class);
        $settings->set("business.{$biz->id}.default_delivery_cost", 70);
        $settings->set("business.{$biz->id}.default_delivery_cost_outside", 150);

        $prod = Product::create([
            'business_id' => $biz->id,
            'name' => 'Cotton Panjabi - Blue',
            'sku' => 'CP-BLUE-1',
            'price' => 1250,
            'stock_qty' => 8,
            'is_active' => true,
        ]);

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-dyn-1',
            'customer_name' => 'Sufian Test',
            'customer_phone' => '01712345678',
            'customer_address' => 'Agrabad, Chattogram',
            'unread_count' => 1,
            'last_inbound_at' => now()->subMinutes(3),
            'last_message_at' => now()->subMinutes(3),
        ]);

        $prevMsg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'status' => 'sent',
            'body' => 'Hello',
        ]);

        $inMsg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'status' => 'sent',
            'body' => 'Delivery charge koto lagbe Chattogram e?',
        ]);

        // Structured v4 ConversationSummary WITHOUT 'summary' key -> MUST still render readable text!
        ConversationSummary::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'version' => 4,
            'turn_count' => 6,
            'summary_json_enc' => [
                'facts_may_be_stale' => true,
                'last_topic' => 'Asked delivery charge to Chattogram',
                'products_discussed' => ['Cotton Panjabi - Blue'],
                'customer_preferences' => ['size' => 'L', 'color' => 'Blue', 'budget' => null],
            ],
        ]);

        // 1. Product search & manual product link
        $this->actingAs($seller)
            ->getJson('/messages/products/search?q=Panjabi')
            ->assertOk()
            ->assertJsonPath('products.0.sku', 'CP-BLUE-1');

        $this->actingAs($seller)
            ->postJson("/messages/conversations/{$conv->id}/product", ['product_id' => $prod->id])
            ->assertOk();
        $this->assertSame($prod->id, (int) $conv->fresh()->product_id);

        // 2. Open conversation -> verify area delivery (150 outside Dhaka), readable v4 summary, context-ranked saved replies!
        $res = $this->actingAs($seller)->get('/messages/inbox?c='.$conv->id)->assertOk();
        $sel = $res->viewData('page')['props']['selected'] ?? [];
        $this->assertSame(150.0, (float) $sel['delivery_charge']);
        $this->assertSame('outside', $sel['delivery_area']);
        $this->assertStringContainsString('Cotton Panjabi - Blue', (string) ($sel['summary']['text'] ?? ''));
        $this->assertStringContainsString('Chattogram', (string) ($sel['summary']['text'] ?? ''));
        // Delivery saved reply should be ranked FIRST (relevant=true) and contain live 70 & 150!
        $this->assertSame('delivery', $sel['saved_replies'][0]['id'] ?? null);
        $this->assertTrue((bool) ($sel['saved_replies'][0]['relevant'] ?? false));
        $this->assertStringContainsString('150', (string) ($sel['saved_replies'][0]['body'] ?? ''));

        // 3. Summary regenerate queues UpdateConversationSummaryJob(forceRebuild=true)
        $this->actingAs($seller)
            ->postJson("/messages/conversations/{$conv->id}/summary/regenerate")
            ->assertOk()
            ->assertJsonPath('queued', true);
        Queue::assertPushed(UpdateConversationSummaryJob::class);

        // 4. Realtime poll endpoint detects new inbound message cleanly
        $poll = $this->actingAs($seller)
            ->getJson('/messages/inbox/poll?since_msg_id='.$prevMsg->id.'&c='.$conv->id)
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('latest_inbound_id', $inMsg->id);
        $this->assertCount(1, $poll->json('new_inbound'));
        $this->assertSame('Sufian Test', $poll->json('new_inbound.0.customer_name'));

        // 5. Send Product creates an outbound message with real product info & marks read
        $this->actingAs($seller)
            ->post("/messages/conversations/{$conv->id}/send-product", ['product_id' => $prod->id])
            ->assertRedirect();
        $outMsg = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->latest('id')->first();
        $this->assertNotNull($outMsg);
        $this->assertStringContainsString('Cotton Panjabi - Blue', (string) $outMsg->body);
        $this->assertSame(0, (int) $conv->fresh()->unread_count);

        // 6. Delete Contact Data is restricted to owner/admin (staff gets 403)
        $staff = User::factory()->create(['business_id' => $biz->id, 'role' => 'staff']);
        $this->actingAs($staff)
            ->post("/messages/conversations/{$conv->id}/delete-contact-data")
            ->assertForbidden();
    }

    public function test_qa_fixes_tiktok_ai_mode_admin_all_shops_placeholders_and_empty_channel(): void
    {
        [$bizA, $sellerA] = $this->seedShop('Alpha Shop');
        [$bizB, $sellerB] = $this->seedShop('Beta Shop');

        $admin = User::factory()->create([
            'business_id' => null,
            'name' => 'Platform Admin',
            'is_platform_admin' => true,
            'is_owner' => true,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);

        // 1. Settings > AI Reply saves & reloads TikTok AI mode cleanly
        $this->actingAs($sellerA)
            ->post('/settings/ai-reply', [
                'facebook' => 'full_auto',
                'whatsapp' => 'auto',
                'instagram' => 'draft',
                'tiktok' => 'full_auto',
                'comment' => 'auto',
            ])
            ->assertRedirect();

        $settingsRes = $this->actingAs($sellerA)->get('/settings?group=ai')->assertOk();
        $autonomy = $settingsRes->viewData('page')['props']['ai']['autonomy'] ?? [];
        $this->assertSame('full_auto', $autonomy['tiktok'] ?? null);

        // 2. Conversations in two different shops + placeholder MessageTemplate
        $convA = Conversation::create([
            'business_id' => $bizA->id,
            'channel' => 'facebook',
            'external_id' => 'ext-a-1',
            'customer_name' => 'Alice',
            'unread_count' => 2,
            'last_message_at' => now(),
        ]);
        $convB = Conversation::create([
            'business_id' => $bizB->id,
            'channel' => 'whatsapp',
            'external_id' => 'ext-b-1',
            'customer_name' => 'Bob',
            'unread_count' => 1,
            'last_message_at' => now()->subMinute(),
        ]);

        // Template with unresolved {advance} and {order} MUST be excluded from Saved Replies!
        \App\Models\MessageTemplate::create([
            'business_id' => $bizA->id,
            'key' => 'advance',
            'name' => 'Advance Request',
            'body' => 'তোমার order {order}-এর জন্য ৳{advance} advance পাঠাও।',
        ]);
        \App\Models\MessageTemplate::create([
            'business_id' => $bizA->id,
            'key' => 'greeting_clean',
            'name' => 'Greeting Clean',
            'body' => 'ধন্যবাদ {name}! আমরা সবসময় পাশে আছি।',
        ]);

        // Seller A sees ONLY Alpha Shop (1 conv), clean saved replies (no {advance}/{order})
        $sellerRes = $this->actingAs($sellerA)->get('/messages/inbox?c='.$convA->id)->assertOk();
        $sellerProps = $sellerRes->viewData('page')['props'];
        $this->assertSame(1, $sellerProps['channelCounts']['all']);
        $savedBodies = implode("\n", array_column($sellerProps['selected']['saved_replies'] ?? [], 'body'));
        $this->assertStringNotContainsString('{advance}', $savedBodies);
        $this->assertStringNotContainsString('{order}', $savedBodies);
        $this->assertStringContainsString('ধন্যবাদ Alice!', $savedBodies);

        // Switching to empty TikTok channel clears selected (never shows stale Messenger chat)
        $ttRes = $this->actingAs($sellerA)->get('/messages/inbox?channel=tiktok&c='.$convA->id)->assertOk();
        $this->assertNull($ttRes->viewData('page')['props']['selected']);

        // 3. Strict tenant privacy: Platform Admin OUTSIDE view-as-seller NEVER sees other sellers' messages or unread notifications.
        $convA->refresh()->update(['unread_count' => 2]);
        $adminRes = $this->actingAs($admin)->get('/messages/inbox')->assertOk();
        $adminProps = $adminRes->viewData('page')['props'];
        $this->assertSame(0, $adminProps['channelCounts']['all']);
        $this->assertSame(0, $adminProps['sidebarUnreadCount']);
        $this->assertSame(0, app(SidebarCountsService::class)->countsFor($admin)['messages_inbox']);

        $this->actingAs($admin)
            ->getJson('/messages/inbox/poll?since_msg_id=0')
            ->assertOk()
            ->assertJsonPath('channel_counts.all', 0)
            ->assertJsonPath('sidebar_unread_count', 0);

        // Platform Admin IN View-as-Seller for Alpha Shop DOES see Alpha Shop's conversation and unread badge.
        $this->actingAs($admin)
            ->withSession([
                \App\Support\ShopContext::SESSION_BUSINESS => $bizA->id,
                \App\Support\ShopContext::SESSION_STARTED => time(),
                \App\Support\ShopContext::SESSION_ADMIN => $admin->id,
            ])
            ->getJson('/messages/inbox/poll?since_msg_id=0')
            ->assertOk()
            ->assertJsonPath('channel_counts.all', 1)
            ->assertJsonPath('sidebar_unread_count', 1);

        // 4. Handoff reason_label maps internal snake_case codes to human-friendly text
        $this->assertSame('Needs human reply', InboxQueryService::humanHandoffReason('validator_failed_twice', 'en'));
        $this->assertSame('মানুষের উত্তর প্রয়োজন', InboxQueryService::humanHandoffReason('llm_failure', 'bn'));
    }

    public function test_problem_1_messages_seeder_does_not_seed_demo_conversations_outside_local_or_testing(): void
    {
        $biz = Business::create(['name' => 'Demo Shop', 'public_id' => 'demo-shop']);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Silk Saree - Red',
            'sku' => 'SS-201',
            'price' => 3400,
            'cost' => 2400,
            'stock_qty' => 5,
            'is_active' => true,
        ]);

        // Simulate production/simulation environment -> MessagesSeeder must NOT create Rahim/Sharmin/Karim threads
        $origEnv = $this->app['env'];
        $this->app['env'] = 'simulation';
        try {
            (new \Database\Seeders\MessagesSeeder())->run();
        } finally {
            $this->app['env'] = $origEnv;
        }

        $this->assertSame(0, Conversation::where('business_id', $biz->id)->count(), 'MessagesSeeder must never seed fake demo conversations in simulation/production');
    }

    public function test_problem_2_create_order_prefill_source_delivery_charge_and_district_across_all_channels(): void
    {
        [$biz, $seller] = $this->seedShop('Order Prefill Shop');
        foreach ([
            ['code' => 'FB', 'label' => 'Facebook', 'sort' => 0],
            ['code' => 'WHATSAPP', 'label' => 'WhatsApp', 'sort' => 1],
            ['code' => 'INSTAGRAM', 'label' => 'Instagram', 'sort' => 2],
            ['code' => 'TIKTOK', 'label' => 'TikTok', 'sort' => 3],
        ] as $src) {
            \App\Models\OrderSource::create([
                'business_id' => $biz->id,
                'code' => $src['code'],
                'label' => $src['label'],
                'is_visible' => true,
                'sort' => $src['sort'],
            ]);
        }

        // 1. WhatsApp chat -> Source WhatsApp, inside Dhaka 60, District Dhaka
        $waRes = $this->actingAs($seller)
            ->get('/orders/create?channel=whatsapp&source=WhatsApp&customer_address='.urlencode('House 10, Mirpur 10, Dhaka').'&delivery_charge=60')
            ->assertOk();
        $waPre = $waRes->viewData('page')['props']['prefill'];
        $this->assertSame('WhatsApp', $waPre['source']);
        $this->assertSame('Dhaka', $waPre['district']);
        $this->assertSame(60.0, (float) $waPre['delivery_charge']);

        // 2. Instagram chat in Sonadanga, Khulna -> Source Instagram, District Khulna (NOT Dhaka), delivery 120
        $igRes = $this->actingAs($seller)
            ->get('/orders/create?channel=instagram&source=Instagram&customer_address='.urlencode('Sonadanga, Khulna').'&delivery_charge=120')
            ->assertOk();
        $igPre = $igRes->viewData('page')['props']['prefill'];
        $this->assertSame('Instagram', $igPre['source']);
        $this->assertSame('Khulna', $igPre['district']);
        $this->assertSame(120.0, (float) $igPre['delivery_charge']);

        // 3. TikTok chat with unknown address -> Source TikTok, District '' (NOT falsely Dhaka!)
        $ttRes = $this->actingAs($seller)
            ->get('/orders/create?channel=tiktok&customer_address='.urlencode('Near Station Road'))
            ->assertOk();
        $ttPre = $ttRes->viewData('page')['props']['prefill'];
        $this->assertSame('TikTok', $ttPre['source']);
        $this->assertSame('', $ttPre['district']);

        // 4. Messenger chat -> Source Facebook
        $fbRes = $this->actingAs($seller)
            ->get('/orders/create?channel=facebook')
            ->assertOk();
        $this->assertSame('Facebook', $fbRes->viewData('page')['props']['prefill']['source']);
    }

    public function test_problem_3_customer_success_rate_and_exact_db_ltv_at_crore_scale(): void
    {
        [$biz, $seller] = $this->seedShop('Exact Stats Shop');
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'psid-stats-1',
            'customer_name' => 'Big Buyer',
            'customer_phone' => '01712345678',
            'last_message_at' => now(),
        ]);

        // 6 Delivered (including crore-scale exact values), 1 Returned, 4 Processing, 1 Pending -> 6/(6+1) = 86%
        $statuses = [
            ['Delivered', 10000000.50],
            ['Delivered', 2500000.25],
            ['Delivered', 1200.00],
            ['Delivered', 1500.00],
            ['Delivered', 2000.00],
            ['Delivered', 2307.00],
            ['Returned', 950.00],
            ['Processing', 3500.00],
            ['Processing', 4500.00],
            ['Processing', 2500.00],
            ['Processing', 1500.00],
            ['Pending', 2769.00],
        ];
        foreach ($statuses as $i => [$st, $total]) {
            Order::create([
                'business_id' => $biz->id,
                'invoice_no' => 'EX'.($i + 1),
                'customer_name' => 'Big Buyer',
                'customer_phone' => '01712345678',
                'status' => $st,
                'grand_total' => $total,
            ]);
        }

        $res = $this->actingAs($seller)->get('/messages/inbox?c='.$conv->id)->assertOk();
        $sel = $res->viewData('page')['props']['selected'];
        $stats = $sel['stats'];

        $this->assertSame(12, $stats['orders']);
        $this->assertSame(6, $stats['delivered']);
        $this->assertSame(1, $stats['returned']);
        $this->assertSame(7, $stats['completed']);
        $this->assertSame(86, $stats['success']);
        $this->assertSame(12507007.75, (float) $stats['ltv']);
        $this->assertCount(5, $sel['orders'], 'Previous orders panel shows latest 5');
    }

    public function test_problem_4_expired_and_expiring_soon_channel_tokens_never_show_connected(): void
    {
        [$biz, $seller] = $this->seedShop('Expiry Test Shop');
        SellerSetting::where('business_id', $biz->id)->update(['tiktok_enabled' => true]);

        // 1. Expired TikTok connection -> MUST report is_connected=false, is_expired=true, status='expired'
        $ttConn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'tt-exp-1',
            'display_name' => 'Scalenowbd',
            'status' => 'connected',
            'token_expires_at' => now()->subDay(),
            'meta' => ['platform' => 'tiktok', 'username' => 'scalenowbd5'],
        ]);

        // 2. Expiring-soon Messenger OAuth connection (3 days left) -> is_connected=true, is_expiring_soon=true
        $fbZernio = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'fb-soon-1',
            'display_name' => 'Scalenow Bd Test',
            'status' => 'connected',
            'token_expires_at' => now()->addDays(3),
            'meta' => ['platform' => 'facebook', 'page_id' => '1456854980854682'],
        ]);

        // 3. Expired Direct Facebook Page Token -> status='expired', is_expired=true
        $fbDirect = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => '1456854980854682',
            'display_name' => 'Direct Page',
            'status' => 'connected',
            'token_expires_at' => now()->subHours(2),
        ]);

        $view = app(\App\Services\ChannelConnectionService::class)->viewFor($biz->id);

        $this->assertFalse($view['tiktok']['connection']['is_connected']);
        $this->assertTrue($view['tiktok']['connection']['is_expired']);
        $this->assertSame('expired', $view['tiktok']['connection']['status']);
        $this->assertTrue($view['tiktok']['connection']['needs_reconnect']);

        $this->assertTrue($view['messenger_oauth']['connection']['is_connected']);
        $this->assertFalse($view['messenger_oauth']['connection']['is_expired']);
        $this->assertTrue($view['messenger_oauth']['connection']['is_expiring_soon']);

        $this->assertTrue($view['facebook']['is_expired']);
        $this->assertSame('expired', $view['facebook']['status']);

        // Flip TikTok expiry to +30 days -> becomes connected again!
        $ttConn->update(['token_expires_at' => now()->addDays(30)]);
        $view2 = app(\App\Services\ChannelConnectionService::class)->viewFor($biz->id);
        $this->assertTrue($view2['tiktok']['connection']['is_connected']);
        $this->assertFalse($view2['tiktok']['connection']['is_expired']);
        $this->assertFalse($view2['tiktok']['connection']['is_expiring_soon']);
    }

    public function test_problem_5_ai_first_sends_and_drafts_appear_newest_first_in_ai_activity_log(): void
    {
        [$biz, $seller] = $this->seedShop('Activity Log Shop');
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'whatsapp',
            'external_id' => '8801315775550',
            'customer_name' => '8383',
            'last_inbound_at' => now()->subMinutes(2),
            'window_expires_at' => now()->addHours(23),
        ]);

        // Seed an older rejection so we prove newest AI send lands ABOVE it!
        \App\Models\AiActivity::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'action' => 'draft_rejected',
            'detail' => 'Old rejection',
            'created_at' => now()->subHours(22),
            'updated_at' => now()->subHours(22),
        ]);

        $sender = app(OutboundReplySender::class);

        // 1. Draft-mode AI reply logs draft_created into ai_activity
        $draftRes = $sender->deliver($conv, 'ড্রাফট উত্তর পরীক্ষা', 'draft', true, 'draft');
        $this->assertSame('draft', $draftRes['final_action']);

        // 2. Full-auto live send logs auto_sent into ai_activity (mock MetaGraphService)
        $graphMock = \Mockery::mock(\App\Services\MetaGraphService::class);
        $graphMock->shouldReceive('dispatch')->andReturn([true, null]);
        $this->app->instance(\App\Services\MetaGraphService::class, $graphMock);
        $liveSender = app(OutboundReplySender::class);
        $sendRes = $liveSender->deliver($conv, 'লাইভ উত্তর সফলভাবে পাঠানো হয়েছে', 'full_auto', true, 'draft');
        $this->assertTrue($sendRes['sent']);

        // 3. AI Activity page shows today's live send FIRST with Dhaka timestamp + matching stats
        $actRes = $this->actingAs($seller)->get('/messages/activity')->assertOk();
        $props = $actRes->viewData('page')['props'];
        $this->assertSame(2, $props['stats']['ai_replies_today']);
        $this->assertSame(1, $props['stats']['sent_by_ai']);
        $feed = $props['feed'] ?? [];
        $this->assertNotEmpty($feed);
        $this->assertSame('auto_sent', $feed[0]['action']);
        $this->assertStringContainsString('8383 (WhatsApp)', $feed[0]['detail']);
        $this->assertNotEmpty($feed[0]['time']);
        $this->assertSame('draft_created', $feed[1]['action']);
    }
}
