<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\User;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Steps 2 & 3 tests:
 *  - Step 2: `tiktok:verify-connection` read-only probe + allowlisted `--send-test` (Outcome A & B, non-allowlisted blocked).
 *  - Step 3: Additive schema, TikTok DM & Comment webhooks (`message.received`, `message.sent/delivered/read`,
 *            `comment.received/updated/deleted`), event dedupe, unknown account ignored, cross-tenant isolation,
 *            `ai:simulate-inbound --platform=tiktok`, and Inbox TikTok rendering.
 */
class TikTokStep2And3InboundTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'test-zernio-webhook-secret-tt';

    private function seedShop(string $name, string $publicId = 'demo-shop'): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => $publicId]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'tt-'.uniqid(),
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
            'ai_mode' => 'draft',
            'tiktok_enabled' => true,
        ]);

        $s = app(SettingsService::class);
        $s->set('zernio.api_key_enc', MetaGraphService::encrypt('zernio-fake-key-1234'));
        $s->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($this->secret));

        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'tt-acct-'.uniqid(),
            'parent_external_id' => 'tt-prof-1',
            'display_name' => 'Scalenowbd',
            'status' => 'connected',
            'meta' => ['platform' => 'tiktok', 'username' => 'scalenowbd5'],
        ]);

        return [$biz, $seller, $conn];
    }

    private function postZernioWebhook(array $payload)
    {
        $json = (string) json_encode($payload);
        $sig = hash_hmac('sha256', $json, $this->secret);

        return $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $sig,
            'HTTP_X_ZERNIO_EVENT' => (string) ($payload['event'] ?? ''),
        ], $json);
    }

    public function test_step2_verify_connection_read_only_and_allowlisted_send_probe(): void
    {
        [$biz, $seller, $conn] = $this->seedShop('Demo Shop');

        Http::fake([
            'zernio.com/api/v1/accounts' => Http::response([
                'accounts' => [
                    [
                        '_id' => $conn->external_id,
                        'platform' => 'tiktok',
                        'profileId' => 'tt-prof-1',
                        'username' => 'scalenowbd5',
                        'displayName' => 'Scalenowbd',
                        'connectionType' => 'business_app',
                        'scopeAreas' => ['messaging', 'comments'],
                    ],
                ],
            ], 200),
            'zernio.com/api/v1/inbox/conversations/zconv-tt-1/messages' => Http::response([
                'messageId' => 'tt-sent-1',
            ], 200),
        ]);

        // 1. Read-only probe stores connection_type & last_verified_at
        $exit = Artisan::call('tiktok:verify-connection', ['business' => $biz->id]);
        $this->assertSame(0, $exit);
        $fresh = $conn->fresh();
        $this->assertSame('business_app', $fresh->tiktok_connection_type);
        $this->assertNotNull($fresh->last_verified_at);

        // 2. Non-allowlisted conversation MUST be blocked on --send-test
        $blockedConv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'random_stranger_99',
            'customer_name' => 'Stranger',
            'state_data' => ['zernio_conversation_id' => 'zconv-tt-blocked', 'tiktok_username' => 'random_stranger_99'],
            'last_message_at' => now(),
        ]);
        $exitBlocked = Artisan::call('tiktok:verify-connection', [
            'business' => $biz->id,
            '--send-test' => true,
            '--conversation' => $blockedConv->id,
        ]);
        $this->assertSame(1, $exitBlocked);

        // 3. Allowlisted conversation (michaelclements63) succeeds and records tiktok_access_level = advanced
        $allowedConv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-uid-owner-2',
            'customer_name' => 'Michael Clements',
            'state_data' => ['zernio_conversation_id' => 'zconv-tt-1', 'tiktok_username' => 'michaelclements63'],
            'last_message_at' => now(),
        ]);
        $exitOk = Artisan::call('tiktok:verify-connection', [
            'business' => $biz->id,
            '--send-test' => true,
            '--conversation' => $allowedConv->id,
        ]);
        $this->assertSame(0, $exitOk);
        $this->assertSame('advanced', $conn->fresh()->tiktok_access_level);
    }

    public function test_step3_tiktok_dm_and_comment_webhooks_ingest_dedupe_and_isolate_tenants(): void
    {
        [$bizA, $sellerA, $connA] = $this->seedShop('Demo Shop');
        [$bizB, $sellerB, $connB] = $this->seedShop('Other Shop', 'other-shop');

        // 1. TikTok DM inbound (message.received)
        $dmPayload = [
            'event' => 'message.received',
            'id' => 'evt-tt-dm-1',
            'account' => [
                'accountId' => $connA->external_id,
                'platform' => 'tiktok',
                'profileId' => 'tt-prof-1',
            ],
            'message' => [
                'id' => 'tt-msg-100',
                'conversationId' => 'zconv-tt-abc',
                'direction' => 'incoming',
                'text' => 'Panjabi er dam koto?',
                'sender' => [
                    'id' => 'tt-user-555',
                    'name' => 'Michael',
                    'username' => 'michaelclements63',
                ],
            ],
        ];
        $this->postZernioWebhook($dmPayload)->assertOk();
        // Duplicate event id -> ignored (no duplicate ChatMessage)
        $this->postZernioWebhook($dmPayload)->assertOk();

        $conv = Conversation::where('business_id', $bizA->id)->where('channel', 'tiktok')->sole();
        $this->assertSame('tt-user-555', $conv->external_id);
        $this->assertSame('Michael', $conv->customer_name);
        $this->assertSame('michaelclements63', $conv->state_data['tiktok_username'] ?? null);
        $this->assertSame('zconv-tt-abc', $conv->state_data['zernio_conversation_id'] ?? null);
        $this->assertSame(1, ChatMessage::where('conversation_id', $conv->id)->where('external_id', 'tt-msg-100')->count());
        // Tenant B must NEVER see Shop A's conversation
        $this->assertSame(0, Conversation::where('business_id', $bizB->id)->where('channel', 'tiktok')->count());

        // 2. Unknown account -> safely ignored
        $this->postZernioWebhook([
            'event' => 'message.received',
            'id' => 'evt-tt-unknown-1',
            'account' => ['accountId' => 'acct-does-not-exist', 'platform' => 'tiktok'],
            'message' => ['id' => 'tt-msg-unknown', 'direction' => 'incoming', 'text' => 'hi', 'sender' => ['id' => 'u1']],
        ])->assertOk();
        $this->assertSame(0, ChatMessage::where('external_id', 'tt-msg-unknown')->count());

        // 3. TikTok comment.received -> comment.updated (hide+pin) -> comment.deleted
        $this->postZernioWebhook([
            'event' => 'comment.received',
            'id' => 'evt-tt-cmt-1',
            'account' => ['accountId' => $connA->external_id, 'platform' => 'tiktok'],
            'comment' => [
                'id' => 'tt-cmt-900',
                'platformPostId' => 'video-778899',
                'text' => 'Price koto bhai?',
                'author' => ['id' => 'tt-auth-1', 'username' => 'michaelclements63'],
            ],
        ])->assertOk();

        $cmt = Comment::where('business_id', $bizA->id)->where('external_id', 'tt-cmt-900')->sole();
        $this->assertSame('tiktok', $cmt->channel);
        $this->assertSame('Price koto bhai?', $cmt->body);
        $this->assertSame('awaiting', $cmt->status); // default OFF auto-reply on TikTok

        $this->postZernioWebhook([
            'event' => 'comment.updated',
            'id' => 'evt-tt-cmt-2',
            'account' => ['accountId' => $connA->external_id, 'platform' => 'tiktok'],
            'comment' => ['id' => 'tt-cmt-900', 'hidden' => true, 'pinned' => true],
        ])->assertOk();
        $this->assertTrue((bool) $cmt->fresh()->hidden_by_ai);
        $this->assertTrue((bool) $cmt->fresh()->pinned);

        $this->postZernioWebhook([
            'event' => 'comment.deleted',
            'id' => 'evt-tt-cmt-3',
            'account' => ['accountId' => $connA->external_id, 'platform' => 'tiktok'],
            'comment' => ['id' => 'tt-cmt-900'],
        ])->assertOk();
        $this->assertSame('deleted', $cmt->fresh()->status);
        $this->assertNotNull($cmt->fresh()->deleted_externally_at);

        // 4. Inbox renders TikTok conversation for Seller A (and NOT Seller B)
        $inboxA = $this->actingAs($sellerA)->followingRedirects()->get('/messages')->assertOk();
        $convsA = $inboxA->viewData('page')['props']['conversations'] ?? [];
        $this->assertTrue(collect($convsA)->contains(fn ($c) => ($c['channel'] ?? '') === 'tiktok'));

        // 5. `ai:simulate-inbound --platform=tiktok` works on Demo Shop & refuses non-demo shop
        $simOk = Artisan::call('ai:simulate-inbound', [
            '--business' => $bizA->id,
            '--platform' => 'tiktok',
            '--contact' => 'michaelclements63',
            '--text' => 'TikTok test message',
        ]);
        $this->assertSame(0, $simOk);

        $simRefused = Artisan::call('ai:simulate-inbound', [
            '--business' => $bizB->id,
            '--platform' => 'tiktok',
            '--contact' => 'michaelclements63',
            '--text' => 'Should be refused',
        ]);
        $this->assertSame(1, $simRefused);
    }
}
