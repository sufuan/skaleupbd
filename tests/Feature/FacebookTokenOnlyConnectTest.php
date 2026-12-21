<?php
namespace Tests\Feature;
use App\Models\{Business, BusinessWallet, ChannelConnection, Storefront, User};
use App\Services\{ChannelConnectionService, MetaGraphService, SettingsService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Token-only Facebook Page connect (owner 2026-12-20, same shape as
 *  Ads): paste only the token, Meta names the Page(s), the seller
 *  confirms, only then is anything saved. Per-shop webhook verify
 *  token + app secret signature. All Graph calls faked; no real token. */
class FacebookTokenOnlyConnectTest extends TestCase {
    use RefreshDatabase;
    private const TOK = 'EAAB-fake-page-token-0123456789-0123456789';
    protected function setUp(): void { parent::setUp(); $this->withoutVite(); }
    private function shop(): array {
        $b = Business::create(['name' => 'FB '.uniqid(), 'public_id' => 'fb-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $b->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $b->id, 'subdomain' => 'fb-'.uniqid(), 'status' => 'published']);
        return [$b, User::factory()->create(['business_id' => $b->id, 'is_owner' => true, 'role' => 'admin'])];
    }
    /** Modes: multi | single | invalid | expired | noperm | nopage | down */
    private string $mode = 'multi'; private bool $faked = false;
    private function fakeGraph(string $mode): void {
        $this->mode = $mode; if ($this->faked) return; $this->faked = true;
        Http::fake(function ($req) { $mode = $this->mode;
            $url = $req->url();
            if ($mode === 'down') throw new ConnectionException('timed out');
            if (str_contains($url, '/me/accounts')) {
                return match ($mode) {
                    'invalid' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token.']], 400),
                    'expired' => Http::response(['error' => ['code' => 190, 'error_subcode' => 463, 'message' => 'Session has expired']], 400),
                    'noperm' => Http::response(['error' => ['code' => 200, 'message' => 'Permissions error']], 403),
                    'nopage' => Http::response(['data' => []], 200),
                    'single' => Http::response(['error' => ['code' => 100, 'message' => 'nonexisting field (accounts)']], 400),
                    default => Http::response(['data' => [
                        ['id' => '111111', 'name' => 'Ruposhi Fashion', 'category' => 'Clothing store', 'followers_count' => 12345,
                         'picture' => ['data' => ['url' => 'https://img.example/ruposhi.jpg']], 'access_token' => 'PAGE-TOKEN-111111-secret'],
                        ['id' => '222222', 'name' => 'Second Page', 'access_token' => 'PAGE-TOKEN-222222-secret'],
                    ]], 200),
                };
            }
            if (str_contains($url, '/me/permissions')) return Http::response(['data' => [
                ['permission' => 'pages_messaging', 'status' => 'granted'],
                ['permission' => 'pages_manage_engagement', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted']]], 200);
            if (preg_match('#/me(\?|$)#', $url)) {
                if ($mode === 'invalid') return Http::response(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token.']], 400);
                $id = str_contains($url, '222222') || str_contains((string) $req['access_token'], '222222') ? '222222' : '111111';
                return Http::response(['id' => $id, 'name' => $id === '111111' ? 'Ruposhi Fashion' : 'Second Page',
                    'category' => 'Clothing store', 'fan_count' => 12345,
                    'picture' => ['data' => ['url' => 'https://img.example/ruposhi.jpg']]], 200);
            }
            if (str_contains($url, '/conversations')) return Http::response(['data' => []], 200);
            if (str_contains($url, '/subscribed_apps')) return Http::response(['success' => true], 200);
            return Http::response([], 200);
        });
    }

    public function test_lookup_multiple_pages_saves_nothing_and_leaks_no_token(): void {
        [$b, $u] = $this->shop(); $this->fakeGraph('multi');
        $r = $this->actingAs($u)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->assertOk()->json();
        $this->assertCount(2, $r['pages']);
        $this->assertSame('Ruposhi Fashion', $r['pages'][0]['name']);
        $this->assertSame('Clothing store', $r['pages'][0]['category']);
        $this->assertSame(12345, $r['pages'][0]['followers']);
        $this->assertStringContainsString('ruposhi.jpg', $r['pages'][0]['picture_url']);
        $this->assertNull($r['pages'][1]['followers'], 'missing fields must not break the picker');
        $flat = json_encode($r);
        $this->assertStringNotContainsString(self::TOK, $flat);
        $this->assertStringNotContainsString('PAGE-TOKEN', $flat, 'page tokens never reach the browser');
        $this->assertSame(0, ChannelConnection::count(), 'lookup must save nothing');
    }

    public function test_single_page_token_and_confirm_saves_encrypted_with_app_details(): void {
        [$b, $u] = $this->shop(); $this->fakeGraph('single');
        $r = $this->actingAs($u)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->assertOk()->json();
        $this->assertCount(1, $r['pages']); $this->assertSame('111111', $r['pages'][0]['id']);
        $this->actingAs($u)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '111111',
            'lookup_id' => $r['lookup_id'], 'app_id' => '999888777', 'app_secret' => 'shop-app-secret-abc'])
            ->assertSessionHas('success');
        $c = ChannelConnection::firstOrFail();
        $this->assertSame($b->id, (int) $c->business_id); $this->assertSame('connected', $c->status);
        $this->assertSame('Ruposhi Fashion', $c->display_name);
        $this->assertSame(self::TOK, $c->token()); $this->assertNotSame(self::TOK, $c->token_enc);
        $this->assertSame('999888777', $c->app_id);
        $this->assertSame('shop-app-secret-abc', MetaGraphService::decrypt($c->app_secret_enc));
        $this->assertStringNotContainsString('shop-app-secret', (string) $c->app_secret_enc);
        // props: photo/name/webhook, never a token or secret value
        $p = $this->actingAs($u)->get('/settings')->assertOk()->viewData('page')['props'];
        $fb = $p['myChannels']['facebook'];
        $this->assertSame('111111', $fb['external_id']); $this->assertTrue($fb['app_secret_set']);
        $this->assertStringEndsWith('/api/webhooks/meta', $p['myChannels']['webhook']['url']);
        $this->assertNotSame('', $p['myChannels']['webhook']['verify_token']);
        $flat = json_encode($p['myChannels']);
        $this->assertStringNotContainsString(self::TOK, $flat);
        $this->assertStringNotContainsString('shop-app-secret-abc', $flat);
        // blank secret on a later save keeps the old one
        $this->actingAs($u)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '111111',
            'app_id' => '999888777', 'app_secret' => ''])->assertSessionHas('success');
        $this->assertSame('shop-app-secret-abc', MetaGraphService::decrypt($c->fresh()->app_secret_enc));
        // test button = a real (faked) Graph check with an honest answer
        $this->actingAs($u)->postJson('/settings/my-channels/check', ['channel' => 'facebook'])
            ->assertOk()->assertJson(['ok' => true, 'status' => 'connected']);
        $this->fakeGraph('invalid');
        $this->actingAs($u)->postJson('/settings/my-channels/check', ['channel' => 'facebook'])
            ->assertOk()->assertJson(['ok' => false]);
        $this->assertSame('error', $c->fresh()->status);
    }

    public function test_multi_pick_saves_that_pages_own_token(): void {
        [$b, $u] = $this->shop(); $this->fakeGraph('multi');
        $r = $this->actingAs($u)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->json();
        $this->actingAs($u)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '222222',
            'lookup_id' => $r['lookup_id']])->assertSessionHas('success');
        $this->assertSame('PAGE-TOKEN-222222-secret', ChannelConnection::firstOrFail()->token());
    }

    public function test_plain_distinct_errors(): void {
        [$b, $u] = $this->shop();
        foreach (['invalid' => 'not valid', 'expired' => 'expired', 'noperm' => 'permission',
                  'nopage' => 'no Facebook Page is attached', 'down' => 'could not be reached'] as $mode => $needle) {
            $this->fakeGraph($mode);
            $r = $this->actingAs($u)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->assertStatus(422)->json();
            $this->assertStringContainsString($needle, $r['error'], $mode);
            $this->assertStringNotContainsString(self::TOK, $r['error']);
        }
        $this->assertSame(0, ChannelConnection::count());
    }

    public function test_cross_shop_isolation_and_admin_view_as(): void {
        [$b, $u] = $this->shop(); [$b2, $u2] = $this->shop(); $this->fakeGraph('multi');
        $r = $this->actingAs($u)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->json();
        // another shop cannot spend this shop's lookup
        $this->actingAs($u2)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '111111',
            'lookup_id' => $r['lookup_id']])->assertSessionHas('error');
        $this->assertSame(0, ChannelConnection::count());
        $this->actingAs($u)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '111111',
            'lookup_id' => $r['lookup_id']])->assertSessionHas('success');
        // the other shop sees the Page as taken, and its own webhook token differs
        $r2 = $this->actingAs($u2)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->json();
        $this->assertTrue(collect($r2['pages'])->firstWhere('id', '111111')['already_connected']);
        $svc = app(ChannelConnectionService::class);
        $this->assertNotSame($svc->webhookFor($b->id)['verify_token'], $svc->webhookFor($b2->id)['verify_token']);
        $this->assertNull($svc->viewFor($b2->id)['facebook']);
        // admin view-as: full power in the viewed shop
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->post(route('platform.viewAs.enter', $b2))->assertRedirect('/dashboard');
        $r3 = $this->actingAs($admin)->postJson('/settings/my-channels/pages', ['token' => self::TOK])->assertOk()->json();
        $this->actingAs($admin)->post('/settings/my-channels', ['channel' => 'facebook', 'external_id' => '222222',
            'lookup_id' => $r3['lookup_id']])->assertSessionHas('success');
        $this->assertSame($b2->id, (int) ChannelConnection::where('external_id', '222222')->firstOrFail()->business_id);
    }

    public function test_webhook_verify_and_per_shop_signature_fail_closed(): void {
        [$b, $u] = $this->shop();
        $svc = app(ChannelConnectionService::class);
        $verify = $svc->webhookFor($b->id)['verify_token'];
        $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token='.urlencode($verify).'&hub_challenge=CH42')
            ->assertOk()->assertSee('CH42');
        $this->get('/api/webhooks/meta?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=CH42')->assertForbidden();
        ChannelConnection::create(['business_id' => $b->id, 'channel' => 'facebook', 'external_id' => '111111',
            'token_enc' => MetaGraphService::encrypt(self::TOK), 'status' => 'connected',
            'app_id' => '999', 'app_secret_enc' => MetaGraphService::encrypt('shop-secret')]);
        app(SettingsService::class)->set('meta.app_secret_enc', MetaGraphService::encrypt('global-secret'));
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '111111', 'messaging' => []]]]);
        $send = fn ($secret) => $this->call('POST', '/api/webhooks/meta', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
        $send('shop-secret')->assertOk();
        $send('global-secret')->assertForbidden(); // own secret set: global never rescues
        $send('nope')->assertForbidden();
        // a Page with no shop secret keeps the existing global behaviour
        ChannelConnection::where('external_id', '111111')->update(['app_secret_enc' => null]);
        $send('global-secret')->assertOk();
        $send('nope')->assertForbidden();
    }
}
