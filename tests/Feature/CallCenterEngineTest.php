<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallBalanceHold;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Call Center engine wiring (assistant build, 2026-12-01): the seller-side
 * endpoints around Claude's Pbx services — phone config, call start /
 * status / hangup, incoming lookup, auto-call toggle — plus the guarantee
 * that the shipped pages count FINISHED calls only.
 */
class CallCenterEngineTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Engine Shop', 'public_id' => 'engine-'.uniqid(), 'status' => 'approved']);
        // An operating shop: it finished store setup long ago (the
        // store-setup gate must not lock it out of the call center).
        \Illuminate\Support\Facades\DB::table('storefronts')->insert([
            'business_id' => $this->biz->id, 'subdomain' => 'engine-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->owner = User::create([
            'name' => 'Engine Owner', 'email' => 'engine-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $this->biz->id, 'is_owner' => true,
        ]);
        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        // Pack-feature gate (2026-12-08): the call center only exists
        // on packs that include it - this shop runs on such a pack.
        $pack->update(['features' => ['call_center']]);
        app(TokenService::class)->purchase($this->biz->id, $pack->id, null, 'test', 'engine test', $this->owner->id);

        $settings = app(SettingsService::class);
        $settings->set("pbx.{$this->biz->id}.number", '09639224864');
        $settings->set("pbx.{$this->biz->id}.staff_id", $this->owner->id);
        $settings->set("autocall.{$this->biz->id}.balance", 100);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        app(PbxSettings::class)->setBridgeSecret('test-secret');

        $cp = \App\Models\CallPackage::create(['key' => 'eng-'.uniqid(), 'name' => 'Small', 'price_monthly' => 800, 'staff_limit' => 3, 'is_active' => true]);
        \App\Models\CallAccount::create([
            'business_id' => $this->biz->id, 'call_package_id' => $cp->id, 'number_mode' => 'shared',
            'ever_had_minutes' => true, 'test_call_passed' => true,
        ]);
        \App\Models\CallStaff::create(['business_id' => $this->biz->id, 'user_id' => $this->owner->id, 'phone' => '01711000001', 'is_active' => true]);
    }

    public function test_phone_config_gives_the_seat_holder_their_credentials(): void
    {
        $res = $this->actingAs($this->owner)->getJson('/call-center/phone-config');
        $res->assertOk()->assertJsonPath('is_seat', true)->assertJsonPath('engine_ready', true)
            ->assertJsonPath('config.username', 'seat-'.$this->biz->id);
    }

    public function test_phone_config_hides_credentials_from_other_staff(): void
    {
        $staff = User::create([
            'name' => 'Engine Staff', 'email' => 'staff-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'staff',
            'business_id' => $this->biz->id, 'permissions' => ['callcenter'],
        ]);
        $res = $this->actingAs($staff)->getJson('/call-center/phone-config');
        $res->assertOk()->assertJsonPath('is_seat', false)->assertJsonPath('config', null);
    }

    public function test_start_call_refuses_when_balance_cannot_cover_a_call(): void
    {
        app(SettingsService::class)->set("autocall.{$this->biz->id}.balance", 0);
        $res = $this->actingAs($this->owner)->postJson('/call-center/call/start', ['phone' => '01700000001']);
        $res->assertStatus(422)->assertJsonPath('reason', 'balance');
        $this->assertSame(0, CallLog::where('business_id', $this->biz->id)->count());
    }

    public function test_start_call_holds_money_and_hangup_releases_it(): void
    {
        $res = $this->actingAs($this->owner)->postJson('/call-center/call/start', ['phone' => '01700000001']);
        $res->assertOk()->assertJsonPath('ok', true);
        $id = $res->json('call_log_id');
        $this->assertNotEmpty($res->json('token'));
        $log = CallLog::findOrFail($id);
        $this->assertSame('dialing', $log->state);
        $this->assertTrue(CallBalanceHold::where('call_log_id', $id)->where('state', 'held')->exists());

        $this->actingAs($this->owner)->getJson("/call-center/call/{$id}/status")
            ->assertOk()->assertJsonPath('state', 'dialing');

        $this->actingAs($this->owner)->postJson("/call-center/call/{$id}/hangup")
            ->assertOk()->assertJsonPath('done', true);
        $this->assertSame('released', CallBalanceHold::where('call_log_id', $id)->value('state'));
        $this->assertSame(100.0, app(\App\Services\Pbx\CallBalance::class)->balance($this->biz->id));
    }

    public function test_call_status_of_another_shop_is_404(): void
    {
        $otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-'.uniqid(), 'status' => 'approved']);
        $other = CallLog::create(['business_id' => $otherBiz->id, 'phone' => '01700000009', 'staff_name' => 'X', 'outcome' => 'failed', 'minutes' => 0, 'state' => 'done']);
        $this->actingAs($this->owner)->getJson("/call-center/call/{$other->id}/status")->assertNotFound();
    }

    public function test_incoming_lookup_returns_this_shops_history(): void
    {
        Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'ENG-1', 'customer_name' => 'Repeat Buyer', 'customer_phone' => '01700000007', 'status' => 'Delivered', 'source' => 'WEB', 'grand_total' => 900]);
        Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'ENG-2', 'customer_name' => 'Repeat Buyer', 'customer_phone' => '01700000007', 'status' => 'Cancelled', 'source' => 'WEB', 'grand_total' => 500]);
        $res = $this->actingAs($this->owner)->getJson('/call-center/incoming?phone=01700000007');
        $res->assertOk()->assertJsonPath('match', true)->assertJsonPath('name', 'Repeat Buyer')
            ->assertJsonPath('stats.orders', 2)->assertJsonPath('stats.success_rate', 50);
    }

    public function test_auto_toggle_records_when_it_was_switched_on(): void
    {
        $this->actingAs($this->owner)->post('/call-center/auto/toggle', ['enabled' => 1])->assertRedirect();
        $settings = app(SettingsService::class);
        $this->assertTrue((bool) $settings->get("autocall.{$this->biz->id}.enabled"));
        $this->assertNotEmpty($settings->get("autocall.{$this->biz->id}.enabled_at"));
    }

    public function test_pages_count_only_finished_calls(): void
    {
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000001', 'staff_name' => 'A', 'outcome' => 'no_answer', 'minutes' => 0, 'state' => 'ringing', 'direction' => 'in', 'source' => 'human']);
        $this->assertSame([], \App\Http\Controllers\CallCenterController::pendingCallbacks($this->biz->id));
        $this->actingAs($this->owner)->get('/call-center/dashboard')->assertOk();
        $this->actingAs($this->owner)->get('/call-center/history')->assertOk();
        $this->actingAs($this->owner)->get('/call-center/orders?tab=auto')->assertOk();
    }

    public function test_hangup_parks_an_answered_call_and_redial_works_at_once(): void
    {
        // Owner's 2026-12-02 report: hang up, redial the same number,
        // get "already on a call" for 2-3 minutes. The row must leave
        // the busy set the moment the browser says the call is over,
        // while the money still settles from the bridge's end event.
        $calls = app(\App\Services\Pbx\CallService::class);
        $start = $calls->startHuman($this->owner, $this->biz->id, '01712345678', null);
        $log = CallLog::find($start['call_log_id']);
        $log->forceFill(['asterisk_id' => 't-hangup-1', 'state' => 'in_call', 'answered_at' => now()])->save();

        $this->actingAs($this->owner)->postJson("/call-center/call/{$log->id}/hangup")->assertOk();
        $this->assertSame('ending', $log->fresh()->state);
        // Nothing settled yet: the hold is still the only movement.
        $this->assertEqualsWithDelta(100.0, app(PbxSettings::class)->balance($this->biz->id), 0.001);

        // The seat is free at once - a fresh dial succeeds immediately.
        $again = $calls->startHuman($this->owner, $this->biz->id, '01712345678', null);
        $this->assertNotSame($log->id, $again['call_log_id']);

        // The bridge's end event still settles the first call exactly
        // once, with Asterisk's own duration.
        $calls->handleEvent(['type' => 'ended', 'asterisk_id' => 't-hangup-1', 'call_log_id' => $log->id, 'answered' => true, 'duration_sec' => 61, 'cause' => 'normal']);
        $done = $log->fresh();
        $this->assertSame('done', $done->state);
        $this->assertEqualsWithDelta(1.02, (float) $done->charge, 0.001);
        $this->assertEqualsWithDelta(98.98, app(PbxSettings::class)->balance($this->biz->id), 0.001);
        $calls->handleEvent(['type' => 'ended', 'asterisk_id' => 't-hangup-1', 'call_log_id' => $log->id, 'answered' => true, 'duration_sec' => 61, 'cause' => 'normal']);
        $this->assertEqualsWithDelta(98.98, app(PbxSettings::class)->balance($this->biz->id), 0.001);
    }

    public function test_start_call_pulls_a_delayed_end_event_before_the_busy_check(): void
    {
        // The end event exists only in the bridge's outbox (its live
        // push was cut). Dialling again must pull it first and settle
        // the old row instead of refusing as "already on a call".
        $calls = app(\App\Services\Pbx\CallService::class);
        $start = $calls->startHuman($this->owner, $this->biz->id, '01712345678', null);
        $log = CallLog::find($start['call_log_id']);
        $log->forceFill(['asterisk_id' => 't-delayed-1', 'state' => 'in_call', 'answered_at' => now()])->save();

        \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use ($log) {
            if (str_contains($request->url(), '/v1/events')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                if ((int) ($q['since'] ?? 0) >= 1) {
                    return \Illuminate\Support\Facades\Http::response(['ok' => true, 'events' => [], 'last_id' => 1, 'more' => false]);
                }

                return \Illuminate\Support\Facades\Http::response(['ok' => true, 'events' => [[
                    'id' => 1,
                    'payload' => ['type' => 'ended', 'asterisk_id' => 't-delayed-1', 'call_log_id' => $log->id, 'answered' => true, 'duration_sec' => 30, 'cause' => 'normal'],
                ]], 'last_id' => 1, 'more' => false]);
            }

            return \Illuminate\Support\Facades\Http::response(['ok' => true]);
        });

        $res = $this->actingAs($this->owner)->postJson('/call-center/call/start', ['phone' => '01712345678']);
        $res->assertOk();
        $this->assertNotSame($log->id, (int) $res->json('call_log_id'));
        $this->assertSame('done', $log->fresh()->state);
        $this->assertEqualsWithDelta(99.50, app(PbxSettings::class)->balance($this->biz->id), 0.001);
    }

    public function test_reaper_closes_an_ending_row_whose_event_never_arrived(): void
    {
        $log = CallLog::create(['business_id' => $this->biz->id, 'phone' => '01712345678', 'staff_name' => 'Engine Owner', 'staff_id' => $this->owner->id, 'direction' => 'out', 'source' => 'human', 'outcome' => 'failed', 'minutes' => 0, 'state' => 'ending', 'asterisk_id' => 't-ending-1']);
        $log->forceFill(['started_at' => now()->subSeconds(200), 'answered_at' => now()->subSeconds(190), 'ended_at' => now()->subSeconds(130)])->save();
        app(\App\Services\Pbx\CallBalance::class)->hold($this->biz->id, $log->fresh(), 120);

        app(\App\Services\Pbx\CallService::class)->reapStuck();

        $done = $log->fresh();
        $this->assertSame('done', $done->state);
        // Answered at -190s, hung up at -130s: 60 charged seconds.
        $this->assertEqualsWithDelta(99.0, app(PbxSettings::class)->balance($this->biz->id), 0.001);
    }

    public function test_start_issues_a_signed_token_that_verifies_locally(): void
    {
        // The bridge verifies this token on its own (HMAC, shared
        // secret) - the whole point of the 2026-12-02 resilience fix:
        // no live question to the app in the middle of a call.
        $start = app(\App\Services\Pbx\CallService::class)->startHuman($this->owner, $this->biz->id, '01712345678', null);

        $claims = app(\App\Services\Pbx\PbxToken::class)->verify($start['token']);
        $this->assertNotNull($claims);
        $this->assertSame('seat', $claims['kind']);
        $this->assertSame($start['call_log_id'], (int) $claims['call_log_id']);
        $this->assertSame($this->biz->id, (int) $claims['business_id']);
        $this->assertSame('seat-'.$this->biz->id, $claims['endpoint']);
        $this->assertSame('01712345678', $claims['dest']);
        $this->assertSame('09639224864', $claims['caller_id']);
        $this->assertGreaterThan(0, (int) $claims['max_sec']);

        // Tampering with either half breaks the signature.
        $this->assertNull(app(\App\Services\Pbx\PbxToken::class)->verify($start['token'].'x'));
        $this->assertNull(app(\App\Services\Pbx\PbxToken::class)->verify('not-a-token'));
    }
}
