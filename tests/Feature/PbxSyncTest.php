<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\PbxSync;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The dependable direction (2026-12-02 resilience fix): the app
 * pulls the bridge's outbox and pushes the incoming directory, so
 * calls and their records survive the host firewall cutting the
 * bridge's own calls to the app.
 */
class PbxSyncTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Sync Shop', 'public_id' => 'sync-'.uniqid(), 'status' => 'approved']);
        $this->owner = User::create([
            'name' => 'Sync Owner', 'email' => 'sync-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $this->biz->id, 'is_owner' => true,
        ]);
        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        app(TokenService::class)->purchase($this->biz->id, $pack->id, null, 'test', 'sync test', $this->owner->id);
        $settings = app(SettingsService::class);
        $settings->set("pbx.{$this->biz->id}.number", '09639224864');
        $settings->set("pbx.{$this->biz->id}.staff_id", $this->owner->id);
        $settings->set("autocall.{$this->biz->id}.balance", 100);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        app(PbxSettings::class)->setBridgeSecret('test-secret');
    }

    public function test_pull_processes_outbox_events_and_settles_exactly_once(): void
    {
        $start = app(CallService::class)->startHuman($this->owner, $this->biz->id, '01712345678', null);

        Http::fake(function (Request $request) use ($start) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            if ((int) ($q['since'] ?? 0) >= 1) {
                return Http::response(['ok' => true, 'events' => [], 'last_id' => 1, 'more' => false]);
            }

            return Http::response(['ok' => true, 'events' => [[
                'id' => 1,
                'payload' => ['type' => 'ended', 'asterisk_id' => 'pull-1', 'call_log_id' => $start['call_log_id'],
                    'answered' => true, 'duration_sec' => 61, 'cause' => 'normal'],
            ]], 'last_id' => 1, 'more' => false]);
        });

        $sync = app(PbxSync::class);
        $this->assertSame(1, $sync->pullEvents());

        $log = CallLog::find($start['call_log_id']);
        $this->assertSame('done', $log->state);
        $this->assertSame('pull-1', $log->asterisk_id);
        // 61 answered seconds at 1 taka/min, charged per second.
        $this->assertEqualsWithDelta(98.98, app(PbxSettings::class)->balance($this->biz->id), 0.001);
        $this->assertSame(1, (int) app(SettingsService::class)->get('pbx.events_cursor', 0));

        // Nothing new in the box: no movement, no second charge.
        $this->assertSame(0, $sync->pullEvents());
        $this->assertEqualsWithDelta(98.98, app(PbxSettings::class)->balance($this->biz->id), 0.001);
    }

    public function test_directory_push_sends_the_match_winners(): void
    {
        $seat = new \App\Models\PbxSeat(['business_id' => $this->biz->id, 'user_id' => $this->owner->id, 'endpoint' => 'seat-'.$this->biz->id]);
        $seat->setPassword('seat-pass');
        $seat->save();
        Order::create(['business_id' => $this->biz->id, 'invoice_no' => 'SYNC-1', 'customer_name' => 'Sync Buyer', 'customer_phone' => '01700000009', 'customer_address' => 'Dhaka', 'status' => 'Pending', 'source' => 'WEB', 'subtotal' => 500, 'delivery_charge' => 60, 'grand_total' => 560]);

        Http::fake(['bridge.invalid/*' => Http::response(['ok' => true, 'entries' => 2])]);

        // Winner entry + sole-seat-shop '*' fallback for unknown callers.
        $this->assertSame(2, app(PbxSync::class)->pushDirectory());
        Http::assertSent(function (Request $request) {
            $entries = $request->data()['entries'] ?? [];

            return str_contains($request->url(), '/v1/directory')
                && ($entries['01700000009']['business_id'] ?? null) === $this->biz->id
                && ($entries['01700000009']['seat_endpoint'] ?? null) === 'seat-'.$this->biz->id
                && ($entries['*']['seat_endpoint'] ?? null) === 'seat-'.$this->biz->id;
        });
    }

    public function test_directory_sole_seat_fallback_ignores_admin_junk_seat_zero(): void
    {
        $seat = new \App\Models\PbxSeat(['business_id' => $this->biz->id, 'user_id' => $this->owner->id, 'endpoint' => 'seat-'.$this->biz->id]);
        $seat->setPassword('seat-pass');
        $seat->save();
        // Live junk: seat-0 / business_id 0 must not count as a
        // second shop and kill the '*' fallback.
        $junk = new \App\Models\PbxSeat(['business_id' => 0, 'user_id' => $this->owner->id, 'endpoint' => 'seat-0']);
        $junk->setPassword('seat-pass');
        $junk->save();
        app(SettingsService::class)->set('pbx.0.number', '09639224864');

        Http::fake(['bridge.invalid/*' => Http::response(['ok' => true, 'entries' => 1])]);

        $this->assertSame(1, app(PbxSync::class)->pushDirectory());
        Http::assertSent(function (Request $request) {
            $entries = $request->data()['entries'] ?? [];

            return ($entries['*']['business_id'] ?? null) === $this->biz->id
                && ($entries['*']['seat_endpoint'] ?? null) === 'seat-'.$this->biz->id;
        });
    }
}
