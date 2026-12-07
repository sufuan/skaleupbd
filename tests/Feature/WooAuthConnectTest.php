<?php

// Goes in: tests/Feature/WooAuthConnectTest.php (new file).
// Owner order 2026-12-07: WooCommerce connect must be automatic — the
// seller types only their store address, approves on their own site,
// and WooCommerce posts the keys to our signed callback. Covers the
// auth-start redirect and the callback's signature trust model.

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WooAuthConnectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function callbackUrl(int $biz, string $site, ?string $sig = null): string
    {
        $sig ??= hash_hmac('sha256', $biz.'|'.$site, (string) config('app.key'));

        return '/api/webhooks/woo-auth?'.http_build_query(['b' => $biz, 's' => $site, 'sig' => $sig]);
    }

    public function test_auth_start_returns_wc_auth_redirect_with_signed_callback(): void
    {
        $res = $this->actingAs($this->seller())
            ->postJson('/storefront/integrations/woo/auth-start', ['site_url' => 'https://shop.example.com/'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $redirect = $res->json('redirect');
        $this->assertStringStartsWith('https://shop.example.com/wc-auth/v1/authorize?', $redirect);
        $this->assertStringContainsString('scope=read_write', $redirect);
        $this->assertStringContainsString('user_id=1', $redirect);
        $this->assertStringContainsString('callback_url=', $redirect);
        $this->assertStringContainsString('sig=', urldecode($redirect));
    }

    public function test_callback_with_valid_signature_saves_connection(): void
    {
        Queue::fake();

        $this->postJson($this->callbackUrl(1, 'https://shop.example.com'), [
            'key_id'          => 7,
            'user_id'         => 1,
            'consumer_key'    => 'ck_from_woo',
            'consumer_secret' => 'cs_from_woo',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('integration_connections', [
            'business_id' => 1,
            'platform'    => 'woo',
            'site_url'    => 'https://shop.example.com',
            'status'      => 'pending',
        ]);
        Queue::assertPushed(\App\Jobs\Integrations\RegisterWooWebhooksJob::class);
    }

    public function test_callback_with_bad_signature_is_rejected(): void
    {
        Queue::fake();

        $this->postJson($this->callbackUrl(1, 'https://shop.example.com', 'deadbeef'), [
            'user_id'         => 1,
            'consumer_key'    => 'ck_from_woo',
            'consumer_secret' => 'cs_from_woo',
        ])->assertStatus(403);

        $this->assertDatabaseMissing('integration_connections', ['business_id' => 1]);
    }

    public function test_callback_with_mismatched_user_is_rejected(): void
    {
        Queue::fake();

        $this->postJson($this->callbackUrl(1, 'https://shop.example.com'), [
            'user_id'         => 99,
            'consumer_key'    => 'ck_from_woo',
            'consumer_secret' => 'cs_from_woo',
        ])->assertStatus(403);

        $this->assertDatabaseMissing('integration_connections', ['business_id' => 1]);
    }
}
