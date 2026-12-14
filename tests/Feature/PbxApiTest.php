<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallBalanceHold;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PointPack;
use App\Models\PbxUnmatchedCall;
use App\Models\Product;
use App\Models\User;
use App\Services\Pbx\CallBalance;
use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxSettings;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * E8 for the Call Center engine (assistant build, 2026-12-01): the
 * machine contract between the VPS bridge and the app, driven over HTTP
 * exactly as the bridge drives it - fail-closed auth, the outbound
 * authorisation handshake, exactly-once money on events, cross-shop
 * refusal, the daily caps, incoming matching and DTMF write-back.
 */
class PbxApiTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->biz, $this->owner] = $this->shop('Main');
        $settings = app(SettingsService::class);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        app(PbxSettings::class)->setBridgeSecret('test-secret');
    }

    /** @return array{Business, User} */
    private function shop(string $name): array
    {
        $biz = Business::create(['name' => $name.' Shop', 'public_id' => strtolower($name).'-'.uniqid(), 'status' => 'approved']);
        // An operating shop: store setup was finished long ago.
        \Illuminate\Support\Facades\DB::table('storefronts')->insert([
            'business_id' => $biz->id, 'subdomain' => strtolower($name).'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner = User::create([
            'name' => $name.' Owner', 'email' => strtolower($name).'-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        // Pack-feature gate (2026-12-08): the call center only exists
        // on packs that include it - this shop runs on such a pack.
        $pack->update(['features' => ['call_center']]);
        app(TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'pbx test', $owner->id);
        $settings = app(SettingsService::class);
        $settings->set("pbx.{$biz->id}.number", '09639224864');
        $settings->set("pbx.{$biz->id}.staff_id", $owner->id);
        $settings->set("autocall.{$biz->id}.balance", 100);

        return [$biz, $owner];
    }

    private function pbx(string $path, array $payload, ?string $secret = 'test-secret')
    {
        $req = $secret === null ? $this : $this->withHeaders(['X-Pbx-Secret' => $secret]);

        return $req->postJson($path, $payload);
    }

    public function test_endpoints_fail_closed_without_the_secret(): void
    {
        $this->pbx('/api/pbx/events', ['type' => 'ringing', 'asterisk_id' => 'x'], null)->assertUnauthorized();
        $this->pbx('/api/pbx/events', ['type' => 'ringing', 'asterisk_id' => 'x'], 'wrong')->assertUnauthorized();
        app(PbxSettings::class)->setBridgeSecret('');
        $this->pbx('/api/pbx/events', ['type' => 'ringing', 'asterisk_id' => 'x'], 'test-secret')->assertUnauthorized();
    }

    public function test_authorize_handshake_and_token_rules(): void
    {
        $start = app(CallService::class)->startHuman($this->owner, $this->biz->id, '01700000001', null);
        $endpoint = 'seat-'.$this->biz->id;

        $this->pbx('/api/pbx/authorize', ['endpoint' => $endpoint, 'asterisk_id' => 't-a1', 'dest' => '01700000001', 'token' => 'wrong', 'call_log_id' => $start['call_log_id']])
            ->assertOk()->assertJsonPath('allow', false);

        $this->pbx('/api/pbx/authorize', ['endpoint' => $endpoint, 'asterisk_id' => 't-a1', 'dest' => '01700000001', 'token' => $start['token'], 'call_log_id' => $start['call_log_id']])
            ->assertOk()->assertJsonPath('allow', true)->assertJsonPath('max_sec', 1800);

        // A bridge retry with the same channel id gets the same answer.
        $this->pbx('/api/pbx/authorize', ['endpoint' => $endpoint, 'asterisk_id' => 't-a1', 'dest' => '01700000001', 'token' => $start['token'], 'call_log_id' => $start['call_log_id']])
            ->assertOk()->assertJsonPath('allow', true);

        // Close the first call so the seat is free for the next one.
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 't-a1', 'answered' => false, 'duration_sec' => 0, 'cause' => 'cancelled'])->assertOk();

        // A token older than 90 seconds is dead.
        $old = app(CallService::class)->startHuman($this->owner, $this->biz->id, '01700000002', null);
        CallLog::whereKey($old['call_log_id'])->update(['started_at' => now()->subSeconds(120)]);
        $this->pbx('/api/pbx/authorize', ['endpoint' => $endpoint, 'asterisk_id' => 't-a2', 'dest' => '01700000002', 'token' => $old['token'], 'call_log_id' => $old['call_log_id']])
            ->assertOk()->assertJsonPath('allow', false);
    }

    public function test_event_flow_settles_money_exactly_once(): void
    {
        $start = app(CallService::class)->startHuman($this->owner, $this->biz->id, '01700000001', null);
        $this->pbx('/api/pbx/authorize', ['endpoint' => 'seat-'.$this->biz->id, 'asterisk_id' => 't-a1', 'dest' => '01700000001', 'token' => $start['token'], 'call_log_id' => $start['call_log_id']])->assertOk();

        $this->pbx('/api/pbx/events', ['type' => 'ringing', 'asterisk_id' => 't-a1'])->assertOk();
        $this->pbx('/api/pbx/events', ['type' => 'answered', 'asterisk_id' => 't-a1'])->assertOk();
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 't-a1', 'answered' => true, 'duration_sec' => 61, 'cause' => 'normal'])->assertOk();

        $bal = app(CallBalance::class);
        $this->assertSame(98.98, $bal->balance($this->biz->id));
        $this->assertSame('settled', CallBalanceHold::where('call_log_id', $start['call_log_id'])->value('state'));

        // The bridge re-delivers the same end event: claimed already, no money moves.
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 't-a1', 'answered' => true, 'duration_sec' => 61, 'cause' => 'normal'])->assertOk();
        $this->assertSame(98.98, $bal->balance($this->biz->id));
    }

    public function test_event_for_another_shops_call_is_refused(): void
    {
        [$biz2] = $this->shop('Other');
        $mine = CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000001', 'staff_name' => 'A', 'outcome' => 'failed', 'minutes' => 0, 'state' => 'in_call', 'asterisk_id' => 't-x1']);
        CallLog::create(['business_id' => $biz2->id, 'phone' => '01700000002', 'staff_name' => 'B', 'outcome' => 'failed', 'minutes' => 0, 'state' => 'in_call', 'asterisk_id' => 't-x2']);

        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 't-x2', 'call_log_id' => $mine->id, 'answered' => false, 'duration_sec' => 0, 'cause' => 'normal'])
            ->assertStatus(409);
    }

    public function test_daily_shop_cap_blocks_new_calls(): void
    {
        app(SettingsService::class)->set('pbx.cap.shop_day_taka', 1);
        $res = $this->actingAs($this->owner)->postJson('/call-center/call/start', ['phone' => '01700000001']);
        $res->assertStatus(422)->assertJsonPath('reason', 'cap_shop');
    }

    public function test_incoming_match_rings_the_seat_and_unknown_callers_are_logged(): void
    {
        app(\App\Services\Pbx\SeatService::class)->ensure($this->biz->id, $this->owner->id);
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000007', 'staff_name' => 'A', 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 1, 'state' => 'done', 'created_at' => now()]);

        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 't-in1', 'phone' => '01700000007'])
            ->assertOk()->assertJsonPath('match', true)->assertJsonPath('ring', true)
            ->assertJsonPath('seat_endpoint', 'seat-'.$this->biz->id);

        // Second seat shop: sole-shop unknown-caller fallback off.
        [$biz2, $owner2] = $this->shop('Second');
        app(\App\Services\Pbx\SeatService::class)->ensure($biz2->id, $owner2->id);
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 't-in2', 'phone' => '01911111111'])
            ->assertOk()->assertJsonPath('match', false);
        $this->assertTrue(PbxUnmatchedCall::where('asterisk_id', 't-in2')->exists());
    }

    public function test_incoming_rings_seat_row_user_even_when_staff_id_setting_differs(): void
    {
        // Live 2026-12-14: seat-4's browser was registered as the
        // platform admin (outside the shop) while pbx.{biz}.staff_id
        // pointed at the shop owner. Matcher returned the business
        // but ringable=false -> seat_endpoint=null -> bridge hung up
        // "no seat to ring". The seat row user must ring regardless.
        $admin = User::create([
            'name' => 'Platform Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => null, 'is_platform_admin' => true,
        ]);
        app(\App\Services\Pbx\SeatService::class)->ensure($this->biz->id, $admin->id);
        // staff_id setting still points at the owner (set in shop()).

        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 't-in-admin', 'phone' => '01922222222'])
            ->assertOk()->assertJsonPath('match', true)->assertJsonPath('ring', true)
            ->assertJsonPath('business_id', $this->biz->id)
            ->assertJsonPath('seat_endpoint', 'seat-'.$this->biz->id);

        $log = CallLog::where('asterisk_id', 't-in-admin')->firstOrFail();
        $this->assertSame('ringing', $log->state);
        $this->assertSame($admin->id, (int) $log->staff_id);
    }

    public function test_dtmf_press_1_approves_the_order_over_the_api(): void
    {
        $product = Product::create(['business_id' => $this->biz->id, 'name' => 'API Panjabi', 'sku' => 'API-'.uniqid(), 'price' => 500, 'cost' => 300, 'stock_qty' => 10]);
        $order = Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'API-1', 'customer_name' => 'Api Buyer', 'customer_phone' => '01700000008', 'customer_address' => 'Dhaka', 'status' => 'Pending', 'source' => 'WEB', 'subtotal' => 500, 'delivery_charge' => 60, 'grand_total' => 560, 'auto_call_status' => 'calling']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'qty' => 1, 'price' => 500, 'cost' => 300]);
        $log = CallLog::create(['business_id' => $this->biz->id, 'order_id' => $order->id, 'phone' => '01700000008', 'staff_name' => 'Auto Call', 'direction' => 'out', 'source' => 'auto', 'outcome' => 'failed', 'minutes' => 0, 'state' => 'in_call', 'attempt_no' => 1, 'asterisk_id' => 't-auto1', 'started_at' => now(), 'answered_at' => now(), 'created_at' => now()]);
        app(CallBalance::class)->hold($this->biz->id, $log, 120);

        $this->pbx('/api/pbx/events', ['type' => 'dtmf', 'asterisk_id' => 't-auto1', 'digit' => '1'])
            ->assertOk()->assertJsonPath('play', 'scalenow/ac-thanks-confirm');

        $this->assertSame('Processing', $order->fresh()->status);
        $this->assertSame('verified', $order->fresh()->auto_call_status);
        $this->assertSame(1, (int) $product->fresh()->reserved_qty);
    }

    public function test_incoming_event_creates_the_call_row_exactly_once(): void
    {
        // The bridge matched this caller from its synced directory
        // (or could not reach the app to ask) and reported the call
        // as an "incoming" EVENT - live push or outbox pull, the row
        // is created here, and a re-delivery creates nothing twice.
        app(\App\Services\Pbx\SeatService::class)->ensure($this->biz->id, $this->owner->id);
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000007', 'staff_name' => 'A', 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 1, 'state' => 'done', 'created_at' => now()]);

        $this->pbx('/api/pbx/events', ['type' => 'incoming', 'asterisk_id' => 't-ev-in1', 'phone' => '01700000007'])
            ->assertOk()->assertJsonPath('match', true)->assertJsonPath('ring', true)
            ->assertJsonPath('seat_endpoint', 'seat-'.$this->biz->id);
        $this->assertSame(1, CallLog::where('asterisk_id', 't-ev-in1')->where('direction', 'in')->count());

        $this->pbx('/api/pbx/events', ['type' => 'incoming', 'asterisk_id' => 't-ev-in1', 'phone' => '01700000007'])
            ->assertOk();
        $this->assertSame(1, CallLog::where('asterisk_id', 't-ev-in1')->where('direction', 'in')->count());

        // An unknown caller is logged once as unmatched, never as a call.
        // (Second seat shop first: sole-shop fallback would ring it.)
        [$biz2, $owner2] = $this->shop('Second');
        app(\App\Services\Pbx\SeatService::class)->ensure($biz2->id, $owner2->id);
        $this->pbx('/api/pbx/events', ['type' => 'incoming', 'asterisk_id' => 't-ev-in2', 'phone' => '01911111111'])
            ->assertOk()->assertJsonPath('match', false);
        $this->assertTrue(PbxUnmatchedCall::where('asterisk_id', 't-ev-in2')->exists());
        $this->assertSame(0, CallLog::where('asterisk_id', 't-ev-in2')->count());
    }
}
