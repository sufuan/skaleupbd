<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\User;
use App\Services\AiClassifierService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use App\Services\Zernio\ZernioWebhookProcessor;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TikTokMessagingAndAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private function seedShopWithTikTok(): array
    {
        $biz = Business::create([
            'name' => 'Sitara Fashion',
            'public_id' => 'sitara-test-'.uniqid(),
            'status' => 'approved',
        ]);
        $user = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
        ]);
        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            ['zernio_connect_enabled' => true, 'tiktok_enabled' => true, 'ai_pipeline_mode' => 'legacy'],
        );
        app(SettingsService::class)->set('zernio.api_key_enc', encrypt('zk_test_1234567890'));
        app(SettingsService::class)->set('zernio.billing_blocked', false);

        $ttConn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'acc-tt-sitara',
            'parent_external_id' => 'prof-sitara',
            'display_name' => 'Sitarafashion',
            'status' => 'connected',
            'tiktok_connection_type' => 'business_app',
            'meta' => ['platform' => 'tiktok', 'username' => 'sitarafashion70'],
        ]);

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-cust-001',
            'customer_name' => 'user148223',
            'channel_connection_id' => $ttConn->id,
            'needs_human' => true,
            'last_inbound_at' => now()->subMinutes(5),
            'window_expires_at' => now()->addHours(47),
            'state_data' => [
                'tiktok_username' => 'user148223',
                'zernio_conversation_id' => 'zconv-tt-sitara-1',
                'zernio_last_event_id' => 'evt-in-1',
            ],
        ]);

        return [$biz, $user, $ttConn, $conv];
    }

    public function test_zernio_message_sent_echo_persists_external_text_and_image_without_duplicates(): void
    {
        [$biz, , $ttConn, $conv] = $this->seedShopWithTikTok();
        $processor = app(ZernioWebhookProcessor::class);

        $textPayload = [
            'id' => 'wev-echo-1',
            'event' => 'message.sent',
            'message' => [
                'id' => 'zmsg-out-101',
                'conversationId' => 'zconv-tt-sitara-1',
                'platform' => 'tiktok',
                'platformMessageId' => 'tt-pm-101',
                'direction' => 'outgoing',
                'text' => '১২০০ টাকা, ডেলিভারি ১৫০ মোট ১৩৫০',
                'attachments' => [],
            ],
            'conversation' => [
                'id' => 'zconv-tt-sitara-1',
                'participantId' => 'tt-cust-001',
                'participantName' => 'user148223',
            ],
            'account' => [
                'id' => $ttConn->external_id,
                'accountId' => $ttConn->external_id,
                'platform' => 'tiktok',
                'profileId' => 'prof-sitara',
            ],
        ];

        $this->assertSame('processed', $processor->processRawPayload($textPayload, 'message.sent'));

        $stored = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->first();
        $this->assertNotNull($stored);
        $this->assertSame('staff', $stored->sender);
        $this->assertSame('sent', $stored->status);
        $this->assertSame('sent', $stored->delivery_status);
        $this->assertSame('zmsg-out-101', $stored->external_id);
        $this->assertSame('১২০০ টাকা, ডেলিভারি ১৫০ মোট ১৩৫০', $stored->body);
        $this->assertFalse((bool) $conv->fresh()->needs_human);

        // Replaying the same echo must NOT create a duplicate message
        $this->assertSame('processed', $processor->processRawPayload($textPayload, 'message.sent'));
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->count());

        // Image-only echo from TikTok app is stored with attachment_type=image and attachment_meta.url
        $imgPayload = $textPayload;
        $imgPayload['message']['id'] = 'zmsg-out-102';
        $imgPayload['message']['text'] = null;
        $imgPayload['message']['attachments'] = [
            ['type' => 'image', 'url' => 'https://media.zernio.com/tiktok-dm-media/sample.jpg'],
        ];
        $this->assertSame('processed', $processor->processRawPayload($imgPayload, 'message.sent'));

        $imgMsg = ChatMessage::where('external_id', 'zmsg-out-102')->first();
        $this->assertNotNull($imgMsg);
        $this->assertSame('image', $imgMsg->attachment_type);
        $this->assertSame('https://media.zernio.com/tiktok-dm-media/sample.jpg', $imgMsg->attachment_meta['url'] ?? null);
    }

    public function test_approve_draft_on_tiktok_uses_tiktok_v1_endpoint_and_clears_needs_human(): void
    {
        [$biz, $user, , $conv] = $this->seedShopWithTikTok();
        $prod = Product::create([
            'business_id' => $biz->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'WOO-326',
            'price' => 1200,
            'stock_qty' => 50,
            'is_active' => true,
        ]);
        $conv->product_id = $prod->id;
        $conv->save();

        Http::fake([
            'zernio.com/api/v1/inbox/conversations/zconv-tt-sitara-1/messages' => Http::response([
                'ok' => true,
                'message' => ['id' => 'zmsg-approved-55'],
            ], 200),
        ]);

        $draft = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => '৩ পিস ১২০০ টাকা। অর্ডার করতে নাম ও ঠিকানা দিন।',
            'status' => 'draft',
        ]);

        $res = $this->actingAs($user)->post("/messages/drafts/{$draft->id}/approve");
        $res->assertRedirect();
        $res->assertSessionHas('success');

        $draft->refresh();
        $this->assertSame('sent', $draft->status);
        $this->assertSame('sent', $draft->delivery_status);
        $this->assertSame('zmsg-approved-55', $draft->external_id);
        $this->assertFalse((bool) $conv->fresh()->needs_human);

        Http::assertSent(fn ($req) => str_contains($req->url(), '/api/v1/inbox/conversations/zconv-tt-sitara-1/messages'));
    }

    public function test_seller_can_send_photo_document_and_link_attachments_from_inbox_on_tiktok(): void
    {
        Storage::fake('public');
        [$biz, $user, , $conv] = $this->seedShopWithTikTok();

        $sentPayloads = [];
        $seq = 0;
        Http::fake([
            'zernio.com/api/v1/inbox/conversations/zconv-tt-sitara-1/messages' => function ($req) use (&$sentPayloads, &$seq) {
                $seq++;
                $sentPayloads[] = $req->data();

                return Http::response(['messageId' => 'zmsg-att-'.$seq], 200);
            },
        ]);

        // 1. Photo + caption (TikTok requires 2 separate calls: image first, caption text second)
        $photo = UploadedFile::fake()->create('three-piece.png', 120, 'image/png');
        $r1 = $this->actingAs($user)->post("/messages/conversations/{$conv->id}/reply", [
            'body' => 'এই ডিজাইনটা আছে',
            'attachment' => $photo,
        ]);
        $r1->assertRedirect();
        $r1->assertSessionHas('success');

        $imgRow = ChatMessage::where('conversation_id', $conv->id)->where('attachment_type', 'image')->latest('id')->first();
        $this->assertNotNull($imgRow);
        $this->assertNotNull($imgRow->attachment_path);
        Storage::disk('public')->assertExists($imgRow->attachment_path);
        $this->assertCount(2, $sentPayloads);
        $this->assertSame('image', $sentPayloads[0]['attachmentType'] ?? null);
        $this->assertArrayNotHasKey('message', $sentPayloads[0]);
        $this->assertSame('এই ডিজাইনটা আছে', $sentPayloads[1]['message'] ?? null);

        // 2. PDF Document (TikTok delivers as clean clickable download link)
        $sentPayloads = [];
        $pdf = UploadedFile::fake()->create('catalog.pdf', 200, 'application/pdf');
        $r2 = $this->actingAs($user)->post("/messages/conversations/{$conv->id}/reply", [
            'attachment' => $pdf,
        ]);
        $r2->assertRedirect();
        $r2->assertSessionHas('success');

        $docRow = ChatMessage::where('conversation_id', $conv->id)->where('attachment_type', 'document')->latest('id')->first();
        $this->assertNotNull($docRow);
        Storage::disk('public')->assertExists($docRow->attachment_path);
        $this->assertCount(1, $sentPayloads);
        $this->assertStringContainsString('catalog.pdf', (string) ($sentPayloads[0]['message'] ?? ''));
        $this->assertStringContainsString('/storage/chat-attachments/', (string) ($sentPayloads[0]['message'] ?? ''));

        // 3. Link-only message
        $sentPayloads = [];
        $r3 = $this->actingAs($user)->post("/messages/conversations/{$conv->id}/reply", [
            'link_url' => 'https://scalenowbd.com/sitara',
            'link_title' => 'Sitara Catalog',
        ]);
        $r3->assertRedirect();
        $r3->assertSessionHas('success');

        $linkRow = ChatMessage::where('conversation_id', $conv->id)->where('attachment_type', 'link')->latest('id')->first();
        $this->assertNotNull($linkRow);
        $this->assertStringContainsString('https://scalenowbd.com/sitara', (string) $linkRow->body);
        $this->assertCount(1, $sentPayloads);
        $this->assertStringContainsString('https://scalenowbd.com/sitara', (string) ($sentPayloads[0]['message'] ?? ''));
    }

    public function test_tiktok_ai_improves_booking_catalog_and_never_drops_customer_address_as_spam(): void
    {
        [$biz, , , $conv] = $this->seedShopWithTikTok();
        $conv->needs_human = false;
        $conv->save();

        // One real sellable product + one 0-price 0-stock placeholder (mirrors Sitara Fashion)
        Product::create([
            'business_id' => $biz->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'WOO-326',
            'price' => 1200,
            'stock_qty' => 50,
            'is_active' => true,
        ]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'joypuri',
            'sku' => 'WOO-1568',
            'price' => 0,
            'stock_qty' => 0,
            'is_active' => true,
        ]);

        // Mock Stage-2 classifier to simulate misclassifying a customer address as spam
        $this->mock(AiClassifierService::class, function ($mock) {
            $mock->shouldReceive('setContext')->andReturnNull();
            $mock->shouldReceive('classify')->andReturn(['intent' => 'spam', 'product_id' => null]);
        });

        app(SettingsService::class)->set("ai.{$biz->id}.autonomy", [
            'facebook' => 'draft',
            'tiktok' => 'draft',
        ]);

        $brain = app(RuleBrainService::class);

        // Case 1: Customer sends address + BD mobile number -> NEVER dropped as spam!
        $reply1 = $brain->handleIncoming($conv, 'চট্টগ্রাম বিশ্ব কলোনি থানা আকবরশাহ 01723161900 সেভেন মার্কেট', ['external_id' => 'in-addr-1']);
        $this->assertNotNull($reply1);
        $this->assertSame('draft', $reply1->status);
        $this->assertDatabaseMissing('ai_activity', [
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'action' => 'spam_ignored',
        ]);

        // Case 2: Built-in TikTok prompt on fresh thread produces a helpful catalog draft, not unanswered!
        $conv2 = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-cust-002',
            'customer_name' => 'shanti602',
            'last_inbound_at' => now(),
        ]);
        $reply2 = $brain->handleIncoming($conv2, 'কিভাবে বুকিং করতে হয়?', ['external_id' => 'in-book-1']);
        $this->assertNotNull($reply2);
        $this->assertSame('draft', $reply2->status);
        $this->assertFalse((bool) $conv2->fresh()->needs_human);
    }
}
