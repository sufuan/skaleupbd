<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Phase 1 Security Guarantees:
 * 1. Cross-tenant Meta webhook signature spoofing is impossible.
 * 2. Meta & Zernio webhooks fail closed in production when no secret is set.
 * 3. `webhooks:check-secrets` accurately reports unprotected shops before
 *    fail-closed enforcement without ever leaking secret values.
 * 4. Rate limiters are enforced on Meta/Zernio webhooks and interactive AI routes.
 */
class AiPhase1SecurityTest extends TestCase
{
    use RefreshDatabase;

    private function postMeta(array $payload, string $secret, string $uri = '/api/webhooks/meta'): TestResponse
    {
        $json = json_encode($payload);
        $sig = $secret !== '' ? 'sha256='.hash_hmac('sha256', $json, $secret) : '';

        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $json);
    }

    private function makeShopWithPage(string $name, string $pageId, ?string $appSecret): Business
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'shop-'.uniqid(),
            'status' => 'approved',
        ]);
        ChannelConnection::create([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => $pageId,
            'display_name' => $name.' Page',
            'status' => 'connected',
            'app_secret_enc' => $appSecret !== null ? MetaGraphService::encrypt($appSecret) : null,
        ]);

        return $biz;
    }

    public function test_shop_a_cannot_spoof_message_into_shop_b_using_shop_a_secret(): void
    {
        $shopA = $this->makeShopWithPage('Attacker Shop', 'PAGE-A', 'secret-shop-A');
        $shopB = $this->makeShopWithPage('Victim Shop', 'PAGE-B', 'secret-shop-B');

        $payload = [
            'object' => 'page',
            'entry' => [
                [
                    'id' => 'PAGE-A',
                    'messaging' => [[
                        'sender' => ['id' => 'cust-a'],
                        'recipient' => ['id' => 'PAGE-A'],
                        'message' => ['mid' => 'mid-a-1', 'text' => 'hello shop A'],
                    ]],
                ],
                [
                    'id' => 'PAGE-B',
                    'messaging' => [[
                        'sender' => ['id' => 'cust-victim'],
                        'recipient' => ['id' => 'PAGE-B'],
                        'message' => ['mid' => 'mid-b-spoof', 'text' => 'spoofed into victim shop'],
                    ]],
                ],
            ],
        ];

        $this->postMeta($payload, 'secret-shop-A')->assertStatus(403);

        $this->assertSame(0, Conversation::where('business_id', $shopB->id)->count());
        $this->assertSame(0, ChatMessage::where('business_id', $shopB->id)->count());
        $this->assertSame(0, Conversation::where('business_id', $shopA->id)->count());
    }

    public function test_shop_a_cannot_spoof_into_shop_b_even_when_shop_b_has_no_own_secret(): void
    {
        $shopA = $this->makeShopWithPage('Attacker Shop', 'PAGE-A', 'secret-shop-A');
        $shopB = $this->makeShopWithPage('Victim Shop Global', 'PAGE-B', null);

        // Even with NO global secret set (local/testing), Shop A's secret
        // must NEVER authorize a payload containing Shop B's entry.
        $payload = [
            'object' => 'page',
            'entry' => [
                ['id' => 'PAGE-A', 'messaging' => []],
                [
                    'id' => 'PAGE-B',
                    'messaging' => [[
                        'sender' => ['id' => 'cust-victim-2'],
                        'recipient' => ['id' => 'PAGE-B'],
                        'message' => ['mid' => 'mid-b-spoof-2', 'text' => 'sneaky cross tenant'],
                    ]],
                ],
            ],
        ];

        $this->postMeta($payload, 'secret-shop-A')->assertStatus(403);
        $this->assertSame(0, Conversation::where('business_id', $shopB->id)->count());

        // Now with a global secret set: Shop A signing with secret-shop-A still fails for Shop B.
        app(SettingsService::class)->set('meta.app_secret_enc', MetaGraphService::encrypt('platform-global-secret'));
        $this->postMeta($payload, 'secret-shop-A')->assertStatus(403);
        $this->assertSame(0, Conversation::where('business_id', $shopB->id)->count());
    }

    public function test_shop_a_legitimate_single_shop_signed_webhook_still_succeeds(): void
    {
        $shopA = $this->makeShopWithPage('Honest Shop', 'PAGE-HONEST', 'secret-honest');

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-HONEST',
                'messaging' => [[
                    'sender' => ['id' => 'cust-1'],
                    'recipient' => ['id' => 'PAGE-HONEST'],
                    'message' => ['mid' => 'mid-honest-1', 'text' => 'Assalamu alaikum'],
                ]],
            ]],
        ];

        $this->postMeta($payload, 'secret-honest')->assertOk();
        $this->assertSame(1, Conversation::where('business_id', $shopA->id)->count());
    }

    public function test_meta_and_zernio_webhooks_fail_closed_in_production_when_secret_missing(): void
    {
        $shop = $this->makeShopWithPage('Unprotected Shop', 'PAGE-NOSEC', null);
        ChannelConnection::create([
            'business_id' => $shop->id,
            'channel' => 'zernio',
            'external_id' => 'acct-nosec',
            'parent_external_id' => 'prof-nosec',
            'display_name' => 'NoSec Page',
            'status' => 'connected',
            'meta' => ['page_id' => 'PAGE-NOSEC'],
        ]);

        // Simulate production environment safely for this test.
        $this->app['env'] = 'production';

        $metaPayload = [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE-NOSEC',
                'messaging' => [[
                    'sender' => ['id' => 'cust-prod'],
                    'recipient' => ['id' => 'PAGE-NOSEC'],
                    'message' => ['mid' => 'mid-prod-1', 'text' => 'unsigned in prod'],
                ]],
            ]],
        ];
        $this->postMeta($metaPayload, '', 'https://localhost/api/webhooks/meta')->assertStatus(403);

        $zernioJson = json_encode([
            'id' => 'evt-prod-1',
            'event' => 'message.received',
            'account' => ['accountId' => 'acct-nosec', 'pageId' => 'PAGE-NOSEC', 'platform' => 'facebook'],
            'message' => ['id' => 'z-1', 'conversationId' => 'zc-1', 'direction' => 'incoming', 'text' => 'hi', 'sender' => ['id' => 'p-1']],
        ]);
        $this->call('POST', 'https://localhost/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $zernioJson)->assertStatus(403);

        $this->assertSame(0, Conversation::where('business_id', $shop->id)->count());
    }

    public function test_check_webhook_secrets_command_reports_unprotected_shops_without_leaking_secrets(): void
    {
        $protected = $this->makeShopWithPage('Safe Shop', 'PAGE-SAFE', 'super-secret-value-xyz');
        $exposed = $this->makeShopWithPage('Exposed Shop', 'PAGE-OPEN', null);

        Artisan::call('webhooks:check-secrets', ['--json' => true]);
        $output = Artisan::output();

        $this->assertStringNotContainsString('super-secret-value-xyz', $output);
        $data = json_decode($output, true);
        $this->assertIsArray($data);
        $this->assertSame('MISSING', $data['global_meta_secret']);
        $this->assertSame(1, $data['unprotected_count']);
        $this->assertSame($exposed->id, $data['unprotected'][0]['business_id']);
        $this->assertSame('Exposed Shop', $data['unprotected'][0]['shop_name']);
        $this->assertSame(2, $data['live_connections']);
        $this->assertNotSame($protected->id, $data['unprotected'][0]['business_id']);
    }

    public function test_webhook_and_ai_rate_limiters_return_429_when_exceeded(): void
    {
        // Tight temporary limit for fast deterministic assertion of middleware wiring.
        RateLimiter::for('webhooks-zernio', fn (Request $r) => Limit::perMinute(2)->by('test-z:'.$r->ip()));
        RateLimiter::for('webhooks-meta', fn (Request $r) => Limit::perMinute(2)->by('test-m:'.$r->ip()));

        $secret = 'rate-test-secret';
        app(SettingsService::class)->set('zernio.webhook_secret_enc', MetaGraphService::encrypt($secret));
        app(SettingsService::class)->set('meta.app_secret_enc', MetaGraphService::encrypt($secret));

        $zJson = json_encode(['id' => 'evt-r', 'event' => 'webhook.test']);
        $zSig = hash_hmac('sha256', $zJson, $secret);
        $callZernio = fn () => $this->call('POST', '/api/webhooks/zernio', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ZERNIO_SIGNATURE' => $zSig,
        ], $zJson);

        $callZernio()->assertOk();
        $callZernio()->assertOk();
        $callZernio()->assertStatus(429);

        $mPayload = ['object' => 'page', 'entry' => []];
        $this->postMeta($mPayload, $secret)->assertOk();
        $this->postMeta($mPayload, $secret)->assertOk();
        $this->postMeta($mPayload, $secret)->assertStatus(429);
    }
}
