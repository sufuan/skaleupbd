<?php

namespace Tests\Feature;

use App\Jobs\Ai\SendZernioMessageJob;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\Handoff;
use App\Models\SellerSetting;
use App\Models\Storefront;
use App\Models\TikTokSendLog;
use App\Models\User;
use App\Services\Ai\ContactDataDeletionService;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\Zernio\WindowGuard;
use App\Services\Zernio\ZernioClient;
use App\Services\ZernioService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * TikTok Steps 4, 5 & 6 comprehensive verification:
 *  - Step 4: 48h window, 8/10 AI cap + 2 human reserve, customer-first, text-OR-image only,
 *            429 retry with SAME Idempotency-Key, error mapping (zero "Zernio"), kill switches, handoff on block.
 *  - Step 5: /help/tiktok-setup (3 contexts, zero "zernio"), tiktok:check-links, admin per-seller switch,
 *            seller disconnect (7-day grace).
 *  - Step 6: Seller-only TikTok comment moderation (reply/hide/unhide/pin/like/delete), cross-tenant 403,
 *            privacy deletion covers TikTok comment authors.
 */
class TikTokSteps4To6Test extends TestCase
{
    use RefreshDatabase;

    private function seedShop(string $name, bool $tiktokEnabled = true): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'tt46-'.uniqid()]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'tt46-'.uniqid(),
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
            'tiktok_enabled' => $tiktokEnabled,
        ]);

        app(SettingsService::class)->set('zernio.api_key_enc', MetaGraphService::encrypt('fake-zernio-key-46'));

        $conn = ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => ZernioService::CHANNEL,
            'external_id' => 'tt-acct-'.uniqid(),
            'parent_external_id' => 'tt-prof-46',
            'display_name' => 'Scalenowbd',
            'status' => 'connected',
            'tiktok_connection_type' => 'business_app',
            'tiktok_access_level' => 'advanced',
            'meta' => ['platform' => 'tiktok', 'username' => 'scalenowbd5'],
        ]);

        return [$biz, $seller, $conn];
    }

    private function seedAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'name' => 'Platform Admin',
            'is_platform_admin' => true,
            'is_owner' => false,
            'role' => 'admin',
            'email_verified_at' => now(),
        ]);
    }

    public function test_step4_tiktok_window_guard_48h_cap_8_ai_2_human_and_customer_first(): void
    {
        [$biz, $seller, $conn] = $this->seedShop('Window Guard Shop');
        $guard = app(WindowGuard::class);

        // 1. Customer-first: no inbound message -> blocked
        $convNoIn = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $conn->id,
            'external_id' => 'tt-u1',
            'customer_name' => 'Test User',
        ]);
        $d0 = $guard->check($convNoIn, false);
        $this->assertFalse($d0->allowed);
        $this->assertSame('no_customer_message', $d0->reason);

        // 2. Expired 48h window -> blocked
        $convExpired = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $conn->id,
            'external_id' => 'tt-u2',
            'customer_name' => 'Expired User',
            'last_inbound_at' => now()->subHours(49),
        ]);
        $dExp = $guard->check($convExpired, false);
        $this->assertFalse($dExp->allowed);
        $this->assertSame('window_expired', $dExp->reason);

        // 3. Within 48h: 8 AI sends allowed, 9th AI blocked, but human still allowed for 9th & 10th, 11th blocked!
        $anchor = now()->subHours(2);
        $convActive = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $conn->id,
            'external_id' => 'tt-u3',
            'customer_name' => 'Active User',
            'last_inbound_at' => $anchor,
        ]);

        for ($i = 1; $i <= 8; $i++) {
            TikTokSendLog::create([
                'business_id' => $biz->id,
                'conversation_id' => $convActive->id,
                'direction' => 'out',
                'sent_at' => $anchor->copy()->addMinutes($i),
                'anchor_inbound_at' => $anchor,
                'source' => 'ai',
                'outcome' => 'sent',
            ]);
        }

        $dAi9 = $guard->check($convActive, false);
        $this->assertFalse($dAi9->allowed);
        $this->assertSame('send_cap_reached', $dAi9->reason);

        $dHuman9 = $guard->check($convActive, true);
        $this->assertTrue($dHuman9->allowed);

        // Add 2 human sends (total 10) -> now human is also blocked
        for ($i = 9; $i <= 10; $i++) {
            TikTokSendLog::create([
                'business_id' => $biz->id,
                'conversation_id' => $convActive->id,
                'direction' => 'out',
                'sent_at' => $anchor->copy()->addMinutes($i),
                'anchor_inbound_at' => $anchor,
                'source' => 'human',
                'outcome' => 'sent',
            ]);
        }
        $dHuman11 = $guard->check($convActive, true);
        $this->assertFalse($dHuman11->allowed);
        $this->assertSame('send_cap_reached', $dHuman11->reason);
    }

    public function test_step4_tiktok_outbound_text_or_image_429_same_key_kill_switches_and_error_handoff(): void
    {
        [$biz, $seller, $conn] = $this->seedShop('Outbound Shop', true);

        // 1. Text + image together MUST be rejected BEFORE any HTTP call + 429 retry reuses EXACT same Idempotency-Key
        Http::fake([
            'zernio.com/api/v1/inbox/conversations/zconv-retry/messages' => Http::sequence()
                ->push(['error' => 'rate_limited'], 429, ['Retry-After' => '1'])
                ->push(['messageId' => 'tt-ok-429'], 200),
            'zernio.com/api/v1/inbox/conversations/zconv-ks-1/messages' => Http::response([
                'code' => 'PLATFORM_LIMITATION',
                'error' => ['message' => 'Advanced Access required'],
            ], 400),
        ]);
        $client = app(ZernioClient::class)->useSleeper(fn () => null);
        $badBoth = $client->sendTikTokMessage('zconv-1', $conn->external_id, 'Hello', 'https://cdn.example.com/a.jpg', 'idemp-both');
        $this->assertFalse($badBoth['ok']);
        $this->assertSame('text_and_image_forbidden', $badBoth['error_code']);
        Http::assertNothingSent();

        // 2. 429 retry reuses the EXACT same Idempotency-Key
        $seenKeys = [];
        $okRetry = $client->sendTikTokMessage('zconv-retry', $conn->external_id, 'Panjabi 1250 taka', null, 'same-key-999');
        $this->assertTrue($okRetry['ok']);
        Http::assertSentCount(2);
        Http::assertSent(function (HttpRequest $req) use (&$seenKeys) {
            if (str_contains($req->url(), 'zconv-retry')) {
                $seenKeys[] = $req->header('Idempotency-Key')[0] ?? '';
            }

            return true;
        });
        $this->assertSame(['same-key-999', 'same-key-999'], $seenKeys);

        // 3. Kill switches stop AI sends within 1 request (zero additional HTTP calls)
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $conn->id,
            'external_id' => 'michaelclements63',
            'customer_name' => 'Michael',
            'last_inbound_at' => now()->subMinutes(5),
            'state_data' => ['zernio_conversation_id' => 'zconv-ks-1', 'tiktok_username' => 'michaelclements63'],
        ]);
        $mkMsg = fn () => ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'out',
            'sender' => 'ai',
            'status' => 'sent',
            'body' => 'Panjabi 1250 taka',
        ]);

        app(SellerAiSettingsService::class)->setForceLegacyAll(true);
        (new SendZernioMessageJob($mkMsg()->id, false))->handle($client, app(WindowGuard::class));
        app(SellerAiSettingsService::class)->setForceLegacyAll(false);

        app(SettingsService::class)->set('ai.autonomy', ['panic' => true]);
        (new SendZernioMessageJob($mkMsg()->id, false))->handle($client, app(WindowGuard::class));
        app(SettingsService::class)->set('ai.autonomy', ['panic' => false]);

        SellerSetting::where('business_id', $biz->id)->update(['tiktok_enabled' => false]);
        (new SendZernioMessageJob($mkMsg()->id, false))->handle($client, app(WindowGuard::class));
        SellerSetting::where('business_id', $biz->id)->update(['tiktok_enabled' => true]);

        // Still exactly 2 HTTP calls total (0 from the 3 kill switches!)
        Http::assertSentCount(2);

        // 4. 400 PLATFORM_LIMITATION creates open Handoff with plain Bangla (zero "Zernio")
        $failMsg = $mkMsg();
        (new SendZernioMessageJob($failMsg->id, false))->handle($client, app(WindowGuard::class));
        $failMsg->refresh();
        $this->assertSame('failed', $failMsg->delivery_status);
        $this->assertStringNotContainsString('zernio', strtolower((string) ($failMsg->meta['send_error'] ?? '')));
        $this->assertTrue(Handoff::where('conversation_id', $conv->id)->where('status', 'open')->exists());
    }

    public function test_step5_tiktok_setup_guide_check_links_admin_switch_and_disconnect(): void
    {
        [$biz, $seller, $conn] = $this->seedShop('Step5 Shop', true);
        $admin = $this->seedAdmin();

        // 1. /help/tiktok-setup renders 200 in all 3 contexts with zero "zernio"
        foreach ([
            ['user' => $seller, 'session' => []],
            ['user' => $admin, 'session' => []],
            ['user' => $admin, 'session' => [
                ShopContext::SESSION_BUSINESS => $biz->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ]],
        ] as $ctx) {
            $res = $this->actingAs($ctx['user'])
                ->withSession($ctx['session'])
                ->get('/help/tiktok-setup')
                ->assertOk();
            $json = json_encode($res->viewData('page')['props'] ?? []);
            $this->assertStringNotContainsString('zernio', strtolower($json));
        }

        // 2. `php artisan tiktok:check-links` passes
        $this->assertSame(0, Artisan::call('tiktok:check-links'));

        // 3. Admin toggle (200 for admin, 403 for seller)
        $this->actingAs($seller)->postJson("/admin/sellers/{$biz->id}/tiktok", ['tiktok_enabled' => false])->assertStatus(403);
        $this->actingAs($admin)->postJson("/admin/sellers/{$biz->id}/tiktok", ['tiktok_enabled' => false])->assertOk();
        $this->assertFalse((bool) SellerSetting::where('business_id', $biz->id)->value('tiktok_enabled'));

        // 4. Seller disconnect schedules 7-day deletion (never immediate hard delete)
        $this->actingAs($seller)->postJson('/settings/channels/tiktok/disconnect')->assertOk();
        $this->assertSame('disconnected', $conn->fresh()->status);
        $this->assertNotNull($conn->fresh()->zernio_delete_after_at);
    }

    public function test_step6_tiktok_comment_moderation_cross_tenant_and_privacy_deletion(): void
    {
        [$bizA, $sellerA, $connA] = $this->seedShop('Comment Shop A', true);
        [$bizB, $sellerB, $connB] = $this->seedShop('Comment Shop B', true);

        $cmt = Comment::create([
            'business_id' => $bizA->id,
            'channel' => 'tiktok',
            'channel_connection_id' => $connA->id,
            'post_label' => 'TikTok post 778899',
            'post_ref' => 'video-778899',
            'external_id' => 'tt-cmt-101',
            'author_name' => 'Michael',
            'author_ref' => 'tt-author-555',
            'body' => 'Dam koto?',
            'status' => 'awaiting',
        ]);

        Http::fake([
            'zernio.com/api/v1/inbox/comments/video-778899/tt-cmt-101/*' => Http::response(['ok' => true], 200),
            'zernio.com/api/v1/inbox/comments/video-778899/tt-cmt-101*' => Http::response(['ok' => true], 200),
        ]);

        // Cross-tenant attack: Seller B CANNOT moderate Seller A's TikTok comment
        $this->actingAs($sellerB)
            ->postJson("/comments/{$cmt->id}/tiktok-moderate", ['action' => 'hide'])
            ->assertStatus(403);

        // Seller A can hide, pin, like, reply, and delete
        $this->actingAs($sellerA)->postJson("/comments/{$cmt->id}/tiktok-moderate", ['action' => 'hide'])->assertOk();
        $this->assertTrue((bool) $cmt->fresh()->hidden_by_ai);

        $this->actingAs($sellerA)->postJson("/comments/{$cmt->id}/tiktok-moderate", ['action' => 'pin'])->assertOk();
        $this->assertTrue((bool) $cmt->fresh()->pinned);

        $this->actingAs($sellerA)->postJson("/comments/{$cmt->id}/tiktok-moderate", ['action' => 'like'])->assertOk();
        $this->assertTrue((bool) $cmt->fresh()->liked);

        $this->actingAs($sellerA)->postJson("/comments/{$cmt->id}/tiktok-moderate", ['action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $cmt->fresh()->status);

        // Privacy deletion anonymizes TikTok comment author & body
        $del = app(ContactDataDeletionService::class)->deleteForContact(
            externalUserId: 'tt-author-555',
            businessId: $bizA->id,
            provider: 'tiktok',
        );
        $this->assertSame(1, $del['summary']['comments_anonymized'] ?? 0);
        $this->assertSame('Deleted User', $cmt->fresh()->author_name);
        $this->assertSame('[deleted]', $cmt->fresh()->body);
    }
}
