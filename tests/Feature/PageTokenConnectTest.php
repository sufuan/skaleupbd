<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PageTokenConnectTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): array
    {
        $biz = Business::create(['name' => 'Shop', 'public_id' => 's-' . uniqid(), 'status' => 'approved']);
        $user = User::create([
            'name' => 'Owner', 'email' => 'o-' . uniqid() . '@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $pack = \App\Models\PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        app(\App\Services\TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'page token test', $user->id);
        \App\Models\ApiKey::create([
            'business_id' => $biz->id,
            'key_hash' => hash('sha256', 'sk_' . str_repeat('c', 48)),
            'last4' => 'cccc', 'scopes' => [],
        ]);

        return [$biz, $user];
    }

    public function test_page_token_connect_validates_subscribes_and_stores_encrypted(): void
    {
        [$biz, $user] = $this->owner();
        Http::fake([
            'graph.facebook.com/*/me/permissions*' => Http::response(['data' => [
                ['permission' => 'pages_messaging', 'status' => 'granted'],
                ['permission' => 'pages_manage_engagement', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
            ]]),
            'graph.facebook.com/*/me*' => Http::response(['id' => '123456', 'name' => 'Sitara Fashion']),
            'graph.facebook.com/*/123456/conversations*' => Http::response(['data' => []]),
            'graph.facebook.com/*/123456/subscribed_apps' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)->post('/settings/my-channels', [
            'channel' => 'facebook', 'external_id' => '123456', 'token' => 'page-token-secret',
        ])->assertSessionHas('success');

        $conn = ChannelConnection::where('business_id', $biz->id)->where('channel', 'facebook')->firstOrFail();
        $this->assertSame('connected', $conn->status);
        $this->assertSame('Sitara Fashion', $conn->display_name);
        $this->assertNotSame('page-token-secret', $conn->token_enc);
        $this->assertSame('page-token-secret', $conn->token());
        Http::assertSent(fn ($req) => str_contains($req->url(), 'subscribed_apps')
            && str_contains((string) $req['subscribed_fields'], 'messages')
            && str_contains((string) $req['subscribed_fields'], 'feed'));

        // Disconnect clears the token.
        Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
        $this->actingAs($user)->post('/settings/my-channels/disconnect', ['channel' => 'facebook'])
            ->assertSessionHas('success');
        $this->assertNull($conn->fresh()->token_enc);
        $this->assertSame('disconnected', $conn->fresh()->status);
    }

    public function test_token_of_another_page_is_refused(): void
    {
        [, $user] = $this->owner();
        Http::fake([
            'graph.facebook.com/*/me*' => Http::response(['id' => '999999', 'name' => 'Other Page']),
        ]);
        $this->actingAs($user)->post('/settings/my-channels', [
            'channel' => 'facebook', 'external_id' => '123456', 'token' => 'wrong-token',
        ])->assertSessionHas('error');
        $this->assertSame('error', ChannelConnection::firstOrFail()->status);
    }
}
