<?php

namespace Tests\Feature;

use App\Jobs\ProcessAiReplyJob;
use App\Jobs\ProcessMediaMessageJob;
use App\Jobs\ProcessVoiceMessageJob;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\User;
use App\Services\SidebarCountsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Module 7 (Messages & AI Auto Reply) full end-to-end verification:
 * - Incoming customer chat -> unread notification badge increment
 * - Inbox load, live poll, mark read, product search, link product, send product card, manual reply,
 *   Take Over Chat (toggle AI), internal staff note
 * - Comments & AI Activity pages
 * - Cross-tenant isolation (Shop B gets 403 on Shop A conversations and cannot see them in poll)
 * - Q6-NEW-001: zero "zernio" strings leaked in seller HTML (@routes Ziggy or Inertia translations)
 * - Q2-006: ProcessAiReplyJob, ProcessMediaMessageJob, ProcessVoiceMessageJob define $tries, $backoff, $timeout, failed()
 * - Q2-007: ai:process-pending scheduled command has withoutOverlapping()
 * - 3 user contexts: Seller, Platform Admin (all shops), View-as-Seller (single shop)
 */
class Module7MessagesTest extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, string $email): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'MSG'.str()->upper(str()->random(7)),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'email' => $email,
            'is_platform_admin' => false,
        ]);
        $product = Product::create([
            'business_id' => $biz->id,
            'name' => 'Premium Cotton Panjabi - Navy',
            'sku' => 'MSG-CP-'.$biz->id,
            'price' => 1450,
            'cost' => 820,
            'stock_qty' => 25,
            'reserved_qty' => 0,
            'is_active' => true,
            'manage_stock' => true,
        ]);

        return [$biz, $user, $product];
    }

    public function test_full_messages_end_to_end_chat_crud_badges_and_cross_tenant_isolation(): void
    {
        Http::fake();

        [$bizA, $sellerA, $prodA] = $this->seedShop('Messages Shop A', 'msg-a@test.local');
        [$bizB, $sellerB, $prodB] = $this->seedShop('Messages Shop B', 'msg-b@test.local');

        $this->actingAs($sellerA);

        $unreadBefore = (int) (app(SidebarCountsService::class)->countsFor($sellerA, $bizA->id)['messages_inbox'] ?? 0);

        // 1. Incoming customer conversation & message -> unread badge increments
        $convA = Conversation::create([
            'business_id' => $bizA->id,
            'channel' => 'whatsapp',
            'external_id' => 'wa_8801711000111',
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01711000111',
            'unread_count' => 1,
            'ai_paused' => false,
            'last_message_at' => now(),
            'last_inbound_at' => now(),
        ]);
        $inbound = ChatMessage::create([
            'business_id' => $bizA->id,
            'conversation_id' => $convA->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => 'Assalamu alaikum, Navy Panjabi tar dam koto?',
            'status' => 'sent',
        ]);

        $unreadAfter = (int) (app(SidebarCountsService::class)->countsFor($sellerA, $bizA->id)['messages_inbox'] ?? 0);
        $this->assertSame($unreadBefore + 1, $unreadAfter, 'Unread inbox badge must increment for incoming customer message.');

        // 2. Inbox, Poll, Product Search, Comments, AI Activity all load 200 OK
        $this->get('/messages/inbox')->assertStatus(200);
        $this->get('/messages/comments')->assertStatus(200);
        $this->get('/messages/activity')->assertStatus(200);

        $pollRes = $this->getJson('/messages/inbox/poll?c='.$convA->id.'&since_msg_id=0')
            ->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sidebar_unread_count', 1)
            ->assertJsonPath('latest_inbound_id', $inbound->id);
        $this->assertGreaterThanOrEqual(1, (int) $pollRes->json('channel_counts.whatsapp'));

        $this->getJson('/messages/products/search?q=Panjabi')
            ->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('products.0.id', $prodA->id);

        // 3. Mark Read -> unread_count becomes 0 & badge drops
        $this->postJson('/messages/conversations/'.$convA->id.'/read')
            ->assertStatus(200)
            ->assertJsonPath('sidebar_unread_count', 0);
        $this->assertSame(0, (int) $convA->fresh()->unread_count);

        // 4. Link product to conversation
        $this->postJson('/messages/conversations/'.$convA->id.'/product', [
            'product_id' => $prodA->id,
        ])->assertStatus(200)->assertJsonPath('product_id', $prodA->id);
        $this->assertSame($prodA->id, (int) $convA->fresh()->product_id);

        // 5. Send Product card -> outbound product_card message persisted
        $this->post('/messages/conversations/'.$convA->id.'/send-product', [
            'product_id' => $prodA->id,
        ])->assertRedirect();

        $prodMsg = ChatMessage::where('conversation_id', $convA->id)
            ->where('direction', 'out')
            ->where('sender', 'staff')
            ->latest('id')
            ->first();
        $this->assertNotNull($prodMsg);
        $this->assertStringContainsString('Premium Cotton Panjabi - Navy', (string) $prodMsg->body);
        $this->assertStringContainsString('1,450', (string) $prodMsg->body);
        $this->assertSame('product_card', ($prodMsg->meta ?? [])['kind'] ?? null);

        // 6. Send manual staff reply
        $this->post('/messages/conversations/'.$convA->id.'/reply', [
            'body' => 'Ji bhaiya, 1450 taka, size M/L/XL stock e ache.',
        ])->assertRedirect();

        $this->assertDatabaseHas('chat_messages', [
            'business_id' => $bizA->id,
            'conversation_id' => $convA->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'Ji bhaiya, 1450 taka, size M/L/XL stock e ache.',
        ]);

        // 7. Take Over Chat / Return to AI toggle
        $this->post('/messages/conversations/'.$convA->id.'/toggle-ai')->assertRedirect();
        $this->assertTrue((bool) $convA->fresh()->ai_paused);

        $this->post('/messages/conversations/'.$convA->id.'/toggle-ai')->assertRedirect();
        $this->assertFalse((bool) $convA->fresh()->ai_paused);

        // 8. Save internal staff note
        $this->post('/messages/conversations/'.$convA->id.'/note', [
            'note' => 'VIP repeat customer, prefers evening delivery.',
        ])->assertRedirect();
        $this->assertSame('VIP repeat customer, prefers evening delivery.', $convA->fresh()->staff_note);

        // 9. Cross-tenant isolation: Seller B gets 403 on Shop A conversation
        $this->actingAs($sellerB);
        $this->post('/messages/conversations/'.$convA->id.'/reply', ['body' => 'Intrusion'])->assertStatus(403);
        $this->post('/messages/conversations/'.$convA->id.'/toggle-ai')->assertStatus(403);
        $this->post('/messages/conversations/'.$convA->id.'/note', ['note' => 'Nope'])->assertStatus(403);
        $this->postJson('/messages/conversations/'.$convA->id.'/read')->assertStatus(403);
        $this->postJson('/messages/conversations/'.$convA->id.'/product', ['product_id' => $prodB->id])->assertStatus(403);

        $pollB = $this->getJson('/messages/inbox/poll')->assertStatus(200);
        $this->assertSame(0, (int) $pollB->json('channel_counts.all'));
        $this->assertSame(0, (int) $pollB->json('sidebar_unread_count'));
    }

    public function test_q6_new_001_seller_html_and_translations_never_leak_zernio(): void
    {
        [, $seller] = $this->seedShop('Clean Seller Shop', 'clean-seller@test.local');

        $response = $this->actingAs($seller)->get('/messages/inbox');
        $response->assertStatus(200);

        $html = (string) $response->getContent();

        // 1. Ziggy @routes script must not expose any internal zernio route names or URIs
        $this->assertMatchesRegularExpression('/(?:const Ziggy=|Object\.assign\(Ziggy\.routes,)/', $html);
        if (preg_match('/(?:const Ziggy=|Object\.assign\(Ziggy\.routes,)(\{.*?\})(?:;|\))/s', $html, $m)) {
            $this->assertStringNotContainsString(
                'zernio',
                strtolower($m[1]),
                'Ziggy @routes script must never leak internal "zernio" routes to sellers (Q6-NEW-001).'
            );
        }

        // 2. Inertia data-page payload (props + translations + nav) must not contain any "zernio" string
        $this->assertMatchesRegularExpression('/data-page="([^"]+)"/', $html);
        if (preg_match('/data-page="([^"]+)"/', $html, $pm)) {
            $decodedPage = html_entity_decode($pm[1], ENT_QUOTES, 'UTF-8');
            $this->assertStringNotContainsString(
                'zernio',
                strtolower($decodedPage),
                'Seller Inertia payload & translations must never leak internal "zernio" strings (Q6-NEW-001).'
            );
        }
    }

    public function test_q2_006_and_q2_007_ai_jobs_and_scheduler_hardening(): void
    {
        foreach ([ProcessAiReplyJob::class, ProcessMediaMessageJob::class, ProcessVoiceMessageJob::class] as $jobClass) {
            $job = new $jobClass(999999);
            $this->assertGreaterThanOrEqual(2, $job->tries, "{$jobClass} must define \$tries >= 2");
            $this->assertNotEmpty($job->backoff, "{$jobClass} must define \$backoff");
            $this->assertGreaterThan(0, $job->timeout, "{$jobClass} must define \$timeout > 0");
            $this->assertTrue(method_exists($job, 'failed'), "{$jobClass} must implement failed()");
        }

        // Verify failed() runs cleanly without throwing
        (new ProcessAiReplyJob(999999))->failed(new \RuntimeException('simulated ai failure'));
        (new ProcessMediaMessageJob(999999))->failed(new \RuntimeException('simulated media failure'));
        (new ProcessVoiceMessageJob(999999))->failed(new \RuntimeException('simulated voice failure'));

        // Q2-007: ai:process-pending has withoutOverlapping()
        $schedule = app(Schedule::class);
        $aiEvents = collect($schedule->events())->filter(
            fn ($event) => str_contains((string) $event->command, 'ai:process-pending')
        );
        $this->assertNotEmpty($aiEvents, 'ai:process-pending must be registered in scheduler');
        foreach ($aiEvents as $event) {
            $this->assertTrue((bool) $event->withoutOverlapping, 'ai:process-pending must use withoutOverlapping()');
        }
    }

    public function test_messages_module_works_across_seller_admin_and_view_as_seller_contexts(): void
    {
        [$bizA] = $this->seedShop('Shop Alpha', 'alpha-m7@test.local');
        [$bizB] = $this->seedShop('Shop Beta', 'beta-m7@test.local');

        $convA = Conversation::create([
            'business_id' => $bizA->id,
            'channel' => 'messenger',
            'external_id' => 'fb_alpha_1',
            'customer_name' => 'Alpha Buyer',
            'unread_count' => 1,
            'last_message_at' => now(),
        ]);
        $convB = Conversation::create([
            'business_id' => $bizB->id,
            'channel' => 'whatsapp',
            'external_id' => 'wa_beta_1',
            'customer_name' => 'Beta Buyer',
            'unread_count' => 1,
            'last_message_at' => now(),
        ]);

        $platformAdmin = User::factory()->create([
            'business_id' => null,
            'role' => 'admin',
            'email' => 'admin-m7@test.local',
            'is_platform_admin' => true,
        ]);

        // 1. Platform Admin (all shops) sees BOTH Shop A and Shop B conversations
        $this->actingAs($platformAdmin);
        $adminInbox = $this->get('/messages/inbox')->assertStatus(200);
        $this->get('/messages/comments')->assertStatus(200);
        $this->get('/messages/activity')->assertStatus(200);

        $adminPoll = $this->getJson('/messages/inbox/poll')->assertStatus(200);
        $this->assertSame(2, (int) $adminPoll->json('channel_counts.all'));
        $this->assertSame(1, (int) $adminPoll->json('channel_counts.facebook'));
        $this->assertSame(1, (int) $adminPoll->json('channel_counts.whatsapp'));

        // 2. Platform Admin in View-as-Seller mode (Shop A) sees ONLY Shop A
        $viewPoll = $this->withSession([
            \App\Support\ShopContext::SESSION_BUSINESS => $bizA->id,
            \App\Support\ShopContext::SESSION_ADMIN => $platformAdmin->id,
            \App\Support\ShopContext::SESSION_STARTED => now()->timestamp,
        ])
            ->getJson('/messages/inbox/poll')
            ->assertStatus(200);
        $this->assertSame(1, (int) $viewPoll->json('channel_counts.all'));
        $this->assertSame(1, (int) $viewPoll->json('channel_counts.facebook'));
        $this->assertSame(0, (int) $viewPoll->json('channel_counts.whatsapp'));
    }
}
