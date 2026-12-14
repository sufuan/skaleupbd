<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use App\Services\PushService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tab open but minimized / other app in front (owner 2026-12-14):
 * a matched incoming call must Web-Push a ringing alert to the seat
 * holder, synchronously, with the caller in the body.
 */
class IncomingCallPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_matched_incoming_call_pushes_ringing_alert_to_seat_holder(): void
    {
        $biz = Business::create(['name' => 'Push Shop', 'public_id' => 'push-'.uniqid(), 'status' => 'approved']);
        \Illuminate\Support\Facades\DB::table('storefronts')->insert([
            'business_id' => $biz->id, 'subdomain' => 'push-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner = User::create([
            'name' => 'Push Owner', 'email' => 'push-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        $pack->update(['features' => ['call_center']]);
        app(TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'push test', $owner->id);
        $settings = app(SettingsService::class);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        $settings->set("pbx.{$biz->id}.number", '09639224864');
        $settings->set("pbx.{$biz->id}.staff_id", $owner->id);
        app(PbxSettings::class)->setBridgeSecret('test-secret');
        app(\App\Services\Pbx\SeatService::class)->ensure($biz->id, $owner->id);
        CallLog::create(['business_id' => $biz->id, 'phone' => '01700000009', 'staff_name' => 'A', 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 1, 'state' => 'done', 'created_at' => now()]);

        $sent = [];
        $mock = \Mockery::mock(PushService::class);
        $mock->shouldReceive('sendToUser')->once()
            ->with($owner->id, 'Incoming call', \Mockery::on(fn ($b) => str_contains($b, '01700000009')), '/call-center',
                \Mockery::on(fn ($o) => ($o['urgency'] ?? null) === 'high' && ($o['ttl'] ?? 999) <= 60 && ! empty($o['requireInteraction'])))
            ->andReturnUsing(function () use (&$sent) { $sent[] = func_get_args(); });
        $this->app->instance(PushService::class, $mock);

        $this->withHeaders(['X-Pbx-Secret' => 'test-secret'])
            ->postJson('/api/pbx/incoming', ['asterisk_id' => 't-push1', 'phone' => '01700000009'])
            ->assertOk()->assertJsonPath('ring', true);

        $this->assertCount(1, $sent);
    }
}
