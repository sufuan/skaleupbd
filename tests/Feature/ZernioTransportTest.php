<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\User;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Zernio is only the door: a v1 webhook event lands in the existing
 * Rule Brain pipeline and the finished reply leaves through the
 * Zernio v2 API. No live call is made here - Http is faked and the
 * exact request shape is asserted.
 */
class ZernioTransportTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 12:00', 'Asia/Dhaka'));
        $s = app(SettingsService::class);
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('test-api-key-1234'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($this->secret));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow(null);
        parent::tearDown();
    }

    private function shop(): Business
    {
        $biz = Business::create(['name' => 'Demo Shop', 'public_id' => 'demo-' . uniqid(), 'status' => 'approved']);
        Product::create([
            'business_id' => $biz->id, 'name' => 'Premium Cotton Panjabi', 'sku' => 'PNJ-101',
            'price' => 1450, 'cost' => 900, 'stock_qty' => 15, 'is_active' => true,
        ]);
        ChannelConnection::create([
            'business_id' => $biz->id, 'channel' => 'zernio', 'external_id' => 'acct-1',
            'parent_external_id' => 'prof-1', 'display_name' => 'Scalenow Bd Test',
            'status' => 'connected', 'meta' => ['page_id' => '1456854980854682'],
        ]);
        $s = app(SettingsService::class);
        $s->set("ai.{$biz->id}.autonomy", ['facebook' => 'full_auto', 'whatsapp' => 'draft', 'instagram' => 'draft', 'comment' => 'full_auto']);
        $s->set("ai.{$biz->id}.working_hours", '9 AM - 11 PM');

        return $biz;
    }

    private function deliver(array $payload, ?string $signature = null)
    {
        $json = json_encode($payload);

        return $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $signature ?? hash_hmac('sha256', $json, $this->secret),
            'HTTP_X_ZERNIO_EVENT' => $payload['event'] ?? '',
        ], $json);
    }

    private function messagePayload(array $over = []): array
    {
        return array_replace_recursive([
            'id' => 'evt-1',
            'event' => 'message.received',
            'profiles' => [['id' => 'prof-1']],
            'account' => ['id' => 'acct-1', 'accountId' => 'acct-1', 'profileId' => 'prof-1', 'pageId' => '1456854980854682', 'platform' => 'facebook'],
            'message' => [
                'id' => 'zmsg-1', 'conversationId' => 'zconv-1', 'direction' => 'incoming',
                'text' => 'PNJ-101 er dam koto?',
                'sender' => ['id' => 'psid-99', 'name' => 'Customer One'],
            ],
        ], $over);
    }

    public function test_dm_webhook_runs_rule_brain_and_sends_ai_reply_through_zernio(): void
    {
        $biz = $this->shop();
        Http::fake(['api.zernio.com/*' => Http::response(['messageId' => 'sent-1'], 200)]);

        $this->deliver($this->messagePayload())->assertOk();

        $conv = Conversation::where('business_id', $biz->id)->sole();
        $this->assertSame('facebook', $conv->channel);
        $this->assertSame('zconv-1', $conv->state_data['zernio_conversation_id']);
        $out = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->latest('id')->first();
        $this->assertNotNull($out, 'Rule Brain produced no reply');
        $this->assertStringContainsString('1,450', $out->body); // live price, not invented
        $this->assertSame('delivered_to_zernio', $out->meta['send_status']);

        Http::assertSent(function (HttpRequest $r) use ($out) {
            return $r->url() === 'https://api.zernio.com/v2/messages'
                && $r['conversationId'] === 'zconv-1'
                && $r['accountId'] === 'acct-1'
                && $r['message'] === $out->body
                && ! isset($r['text'])
                && $r->header('Idempotency-Key')[0] === 'evt-1-' . $out->id
                && $r->header('Authorization')[0] === 'Bearer test-api-key-1234';
        });
    }

    public function test_redelivery_is_deduped_and_unmapped_account_is_ignored(): void
    {
        $this->shop();
        Http::fake(['api.zernio.com/*' => Http::response(['messageId' => 'sent-1'], 200)]);
        $this->deliver($this->messagePayload())->assertOk();
        $this->deliver($this->messagePayload())->assertOk();
        $this->assertSame(1, ChatMessage::where('direction', 'in')->count());
        Http::assertSentCount(1);

        $this->deliver($this->messagePayload([
            'id' => 'evt-2',
            'account' => ['id' => 'acct-unknown', 'accountId' => 'acct-unknown', 'profileId' => 'prof-x', 'pageId' => '999'],
            'message' => ['id' => 'zmsg-2'],
        ]))->assertOk();
        $this->assertSame(1, Conversation::count());
    }

    public function test_bad_signature_is_rejected_fail_closed(): void
    {
        $this->shop();
        Http::fake();
        $this->deliver($this->messagePayload(), 'deadbeef')->assertForbidden();
        $this->assertSame(0, Conversation::count());
    }

    public function test_comment_reply_uses_v2_composite_id_and_text_and_own_echo_is_filtered(): void
    {
        $biz = $this->shop();
        Http::fake(['api.zernio.com/*' => Http::response(['id' => 'reply-1'], 200)]);
        $payload = [
            'id' => 'evt-c1', 'event' => 'comment.received',
            'account' => ['id' => 'acct-1', 'accountId' => 'acct-1', 'profileId' => 'prof-1', 'pageId' => '1456854980854682', 'platform' => 'facebook'],
            'comment' => [
                'id' => 'cmt-1', 'postId' => 'zpost-1', 'platformPostId' => '1456854980854682_777',
                'platform' => 'facebook', 'text' => 'PNJ-101 dam koto',
                'author' => ['id' => 'psid-99', 'name' => 'Customer One'],
            ],
            'post' => ['content' => 'Panjabi post'],
        ];
        $this->deliver($payload)->assertOk();
        $comment = Comment::where('business_id', $biz->id)->sole();
        $this->assertSame('replied', $comment->status);
        Http::assertSent(function (HttpRequest $r) {
            $composite = rawurlencode(implode(':', array_map('rawurlencode', ['acct-1', '1456854980854682_777', 'cmt-1'])));

            return $r->url() === 'https://api.zernio.com/v2/comments/' . $composite . '/replies'
                && str_contains((string) $r['text'], '1,450')
                && $r->header('Idempotency-Key') !== [];
        });

        $payload['id'] = 'evt-c2';
        $payload['comment']['id'] = 'cmt-own';
        $payload['comment']['author']['isOwnAccount'] = true;
        $this->deliver($payload)->assertOk();
        $this->assertSame(1, Comment::count()); // own reply echo never stored/answered
    }

    public function test_send_refusal_is_recorded_with_zernio_error_text(): void
    {
        $this->shop();
        Http::fake(['api.zernio.com/*' => Http::response(['error' => ['message' => 'conversation not found']], 404)]);
        $this->deliver($this->messagePayload())->assertOk();
        $out = ChatMessage::where('direction', 'out')->latest('id')->first();
        $this->assertSame('failed', $out->meta['send_status']);
        $this->assertStringContainsString('conversation not found', $out->meta['send_error']);
    }

    public function test_banglish_price_queries_match_the_price_rule(): void
    {
        $biz = $this->shop();
        $brain = app(RuleBrainService::class);
        foreach (['Dam koto', 'price koto', 'koto taka', 'daam koto?', 'damta bolen', 'koto kore porbe'] as $q) {
            $this->assertSame('price', $brain->detectIntent($q), $q);
            $this->assertSame('price', $brain->matchRule($biz->id, $q, 'comment')?->match_text, $q);
        }
        // No product on the post: a waiting clarification draft, no figure.
        $comment = Comment::create([
            'business_id' => $biz->id, 'channel' => 'facebook', 'post_label' => 'Post',
            'author_name' => 'Customer', 'body' => 'Dam koto', 'status' => 'awaiting',
        ]);
        $reply = $brain->handleComment($comment);
        $this->assertNotNull($reply);
        $this->assertSame('draft', $reply->status);
    }

    public function test_admin_saves_encrypted_keys_and_mapping_seller_cannot(): void
    {
        $biz = Business::create(['name' => 'Map Shop', 'public_id' => 'map-' . uniqid(), 'status' => 'approved']);
        $admin = User::create(['name' => 'Admin', 'email' => 'a-' . uniqid() . '@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);

        $this->actingAs($admin)->post('/admin/settings/zernio', ['api_key' => 'live-key-9876', 'webhook_secret' => 'shh-5432'])->assertRedirect();
        $stored = app(SettingsService::class)->get('zernio.api_key_enc');
        $this->assertStringNotContainsString('live-key-9876', (string) $stored);
        $view = app(\App\Services\ZernioService::class)->adminView();
        $this->assertSame('9876', $view['api_key_last4']);
        $this->assertSame('5432', $view['webhook_secret_last4']);

        $this->actingAs($admin)->post('/admin/settings/zernio/mapping', [
            'business_id' => $biz->id, 'account_id' => 'acct-9', 'profile_id' => 'prof-9',
            'page_id' => '1456854980854682', 'display_name' => 'Scalenow Bd Test',
        ])->assertRedirect();
        $conn = ChannelConnection::where('channel', 'zernio')->sole();
        $this->assertSame($biz->id, (int) $conn->business_id);
        $this->assertSame('1456854980854682', $conn->meta['page_id']);

        $seller = User::create(['name' => 'Seller', 'email' => 's-' . uniqid() . '@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $biz->id, 'is_owner' => true]);
        // A seller is turned away (gate redirect or 403) and the
        // platform key is untouched either way.
        $res = $this->actingAs($seller)->post('/admin/settings/zernio', ['api_key' => 'seller-key-0000']);
        $this->assertContains($res->getStatusCode(), [302, 403]);
        $this->assertSame('9876', app(\App\Services\ZernioService::class)->adminView()['api_key_last4']);
    }
}
