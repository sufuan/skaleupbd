<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallAccount;
use App\Models\CallEvidence;
use App\Models\CallLog;
use App\Models\CallPackage;
use App\Models\CallStaff;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\SeatService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IncomingPermanentFixTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->biz = Business::create([
            'name' => 'Sitara Test Shop',
            'public_id' => 'inc-'.uniqid(),
            'status' => 'approved',
        ]);
        DB::table('storefronts')->insert([
            'business_id' => $this->biz->id,
            'subdomain' => 'inc-'.uniqid(),
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pack = PointPack::create([
            'name' => 'Growth',
            'price_bdt' => 2000,
            'credits' => 1500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => ['call_center'],
        ]);
        BusinessWallet::create([
            'business_id' => $this->biz->id,
            'balance' => 100,
            'pack_id' => $pack->id,
            'pack_snapshot' => ['features' => ['call_center']],
        ]);

        $this->owner = User::create([
            'name' => 'Shop Owner',
            'email' => 'inc-'.uniqid().'@example.com',
            'password' => bcrypt('password123'),
            'role' => 'admin',
            'business_id' => $this->biz->id,
            'is_owner' => true,
        ]);

        $cp = CallPackage::create([
            'key' => 'inc-pkg-'.uniqid(),
            'name' => 'Small',
            'price_monthly' => 800,
            'staff_limit' => 3,
            'is_active' => true,
        ]);
        CallAccount::create([
            'business_id' => $this->biz->id,
            'call_package_id' => $cp->id,
            'number_mode' => 'shared',
            'ever_had_minutes' => true,
            'test_call_passed' => true,
        ]);
        CallStaff::create([
            'business_id' => $this->biz->id,
            'user_id' => $this->owner->id,
            'phone' => '01711000099',
            'is_active' => true,
        ]);

        $settings = app(SettingsService::class);
        $settings->set('pbx.bridge_url', 'https://pbx.example.test');
        $settings->set("pbx.{$this->biz->id}.number", '09639224864');
        $settings->set("pbx.{$this->biz->id}.staff_id", $this->owner->id);
        $settings->set("autocall.{$this->biz->id}.balance", 50.0);
        app(PbxSettings::class)->setBridgeSecret('test-bridge-secret');

        Http::fake([
            'https://pbx.example.test/v1/seat' => Http::response(['ok' => true], 200),
        ]);
        app(SeatService::class)->ensure($this->biz->id, $this->owner->id);
    }

    private function pbxPost(string $path, array $payload)
    {
        auth()->logout();

        return $this->withHeaders(['X-Pbx-Secret' => 'test-bridge-secret'])->postJson($path, $payload);
    }

    public function test_incoming_lifecycle_never_charges_before_or_after_answer_and_stamps_timer_only_on_answer(): void
    {
        Order::create([
            'business_id' => $this->biz->id,
            'invoice_no' => 'INV-WOO-1',
            'customer_name' => 'Rahima Begum',
            'customer_phone' => '+8801712345678',
            'customer_address' => 'Mirpur, Dhaka',
            'status' => 'Pending',
            'source' => 'WEB',
            'subtotal' => 950,
            'delivery_charge' => 60,
            'grand_total' => 1010,
        ]);

        // 1. Incoming arrives (+880 format from carrier) -> state=ringing, answered=false, 0 charge
        $res = $this->pbxPost('/api/pbx/incoming', [
            'asterisk_id' => 'ast-inc-101',
            'phone' => '+8801712345678',
            'did' => '+8809639224864',
        ])->assertOk()
            ->assertJsonPath('match', true)
            ->assertJsonPath('ring', true)
            ->assertJsonPath('business_id', $this->biz->id)
            ->assertJsonPath('seat_endpoint', 'seat-'.$this->biz->id);

        $callLogId = (int) $res->json('call_log_id');

        // Pending incoming + customer lookup resolve +8801... WooCommerce customer name & order
        $this->actingAs($this->owner)
            ->getJson('/call-center/incoming/pending')
            ->assertOk()
            ->assertJsonPath('call.id', $callLogId)
            ->assertJsonPath('call.phone', '01712345678')
            ->assertJsonPath('call.name', 'Rahima Begum');

        $this->actingAs($this->owner)
            ->getJson('/call-center/incoming?phone=01712345678')
            ->assertOk()
            ->assertJsonPath('match', true)
            ->assertJsonPath('name', 'Rahima Begum')
            ->assertJsonPath('order.invoice', 'INV-WOO-1');

        // Status before answer: answered=false, answered_at=null, charge=null
        $this->actingAs($this->owner)
            ->getJson("/call-center/call/{$callLogId}/status")
            ->assertOk()
            ->assertJsonPath('state', 'ringing')
            ->assertJsonPath('answered', false)
            ->assertJsonPath('answered_at', null)
            ->assertJsonPath('charge', null);

        $this->assertSame(50.0, app(PbxSettings::class)->balance($this->biz->id));

        // 2. Seat answers -> state=in_call, answered=true, answered_at stamped
        $this->pbxPost('/api/pbx/events', [
            'type' => 'answered',
            'asterisk_id' => 'ast-inc-101',
            'call_log_id' => $callLogId,
        ])->assertOk();

        $statusInCall = $this->actingAs($this->owner)
            ->getJson("/call-center/call/{$callLogId}/status")
            ->assertOk()
            ->assertJsonPath('state', 'in_call')
            ->assertJsonPath('answered', true);
        $this->assertNotEmpty($statusInCall->json('answered_at'));

        // 3. Call ends after 47s of talk -> verified, incoming free (0.00 Tk deducted)
        $this->pbxPost('/api/pbx/events', [
            'type' => 'ended',
            'asterisk_id' => 'ast-inc-101',
            'call_log_id' => $callLogId,
            'answered' => true,
            'duration_sec' => 47,
            'cause' => 'normal',
        ])->assertOk();

        $log = CallLog::findOrFail($callLogId);
        $this->assertSame('done', $log->state);
        $this->assertSame('verified', $log->outcome);
        $this->assertSame(47, (int) $log->duration_sec);
        $this->assertNull($log->charge);
        $this->assertSame(50.0, app(PbxSettings::class)->balance($this->biz->id));

        $evidence = CallEvidence::where('call_log_id', $callLogId)->first();
        $this->assertNotNull($evidence);
        $this->assertSame('in', $evidence->direction);
        $this->assertSame('answered', $evidence->status);
        $this->assertSame(0, (int) $evidence->minutes_charged);
    }

    public function test_unanswered_incoming_decline_settles_as_missed_with_zero_charge(): void
    {
        $res = $this->pbxPost('/api/pbx/incoming', [
            'asterisk_id' => 'ast-inc-decline',
            'phone' => '01812345678',
            'did' => '09639224864',
        ])->assertOk()->assertJsonPath('ring', true);

        $callLogId = (int) $res->json('call_log_id');

        $this->pbxPost('/api/pbx/events', [
            'type' => 'ended',
            'asterisk_id' => 'ast-inc-decline',
            'call_log_id' => $callLogId,
            'answered' => false,
            'duration_sec' => 0,
            'cause' => 'rejected',
        ])->assertOk();

        $log = CallLog::findOrFail($callLogId);
        $this->assertSame('done', $log->state);
        $this->assertSame('no_answer', $log->outcome);
        $this->assertSame(0, (int) $log->duration_sec);
        $this->assertSame(0, (int) $log->minutes);
        $this->assertNull($log->charge);
        $this->assertSame(50.0, app(PbxSettings::class)->balance($this->biz->id));

        $this->assertTrue(
            MissedCallback::where('business_id', $this->biz->id)
                ->where('customer_phone', '01812345678')
                ->exists()
        );
    }

    public function test_dedicated_did_matches_international_88096_and_plus88096_formats(): void
    {
        app(SettingsService::class)->set("pbx.{$this->biz->id}.number", '09611223344');

        $pbx = app(PbxSettings::class);
        $this->assertSame($this->biz->id, $pbx->shopForDid('09611223344'));
        $this->assertSame($this->biz->id, $pbx->shopForDid('8809611223344'));
        $this->assertSame($this->biz->id, $pbx->shopForDid('+8809611223344'));
        // Shared trunk number in +88096 format must still return null (shared, not dedicated)
        $this->assertNull($pbx->shopForDid('+8809639224864'));

        // Unknown non-shared DID MUST NEVER fall back to the sole live seller!
        $matcher = app(\App\Services\Pbx\IncomingMatcher::class);
        $this->assertNull($matcher->match('01700000000', '09699999999'));
        $this->assertNull($matcher->match('01700000000', '+8809699999999'));
    }

    public function test_prove_pbx_incoming_command_verifies_bridge_codecs_contacts_and_isolated_probe(): void
    {
        $endpoint = 'seat-'.$this->biz->id;

        Http::fake([
            'https://pbx.example.test/v1/health' => Http::response([
                'ok' => true,
                'ari' => true,
                'disk' => ['pct' => 42],
            ], 200),
            'https://pbx.example.test/v1/seat' => Http::response(['ok' => true], 200),
            'https://pbx.example.test/v1/seat-status*' => Http::response([
                'ok' => true,
                'ari' => true,
                'active_calls' => 0,
                'seats' => [
                    $endpoint => [
                        'configured' => true,
                        'registered' => true,
                        'contact_count' => 1,
                        'contacts' => ["PJSIP/{$endpoint}/sip:live@127.0.0.1:50123;transport=ws"],
                        'codecs' => 'opus,ulaw,alaw',
                    ],
                ],
            ], 200),
            'https://pbx.example.test/v1/directory' => Http::response(['ok' => true, 'entries' => 2], 200),
            'https://pbx.example.test/v1/probe-incoming' => Http::response([
                'ok' => true,
                'asterisk_id' => 'probe-ast-1',
                'seat_endpoint' => $endpoint,
                'caller' => '01700000000',
                'ring_sec' => 15,
                'isolated' => true,
            ], 200),
            'https://pbx.example.test/v1/probe-status*' => Http::response([
                'ok' => true,
                'probe' => [
                    'asterisk_id' => 'probe-ast-1',
                    'state' => 'ringing',
                    'answered' => false,
                    'duration_sec' => 0,
                ],
            ], 200),
        ]);

        $exit = Artisan::call('pbx:prove-incoming', [
            '--business' => $this->biz->id,
            '--phone' => '01700000000',
            '--probe' => true,
            '--ring' => 15,
        ]);

        $this->assertSame(0, $exit, Artisan::output());
        // Isolated probe MUST NOT dirty the seller's CallLog or MissedCallback tables.
        $this->assertDatabaseMissing('call_logs', ['asterisk_id' => 'probe-ast-1']);
        $this->assertSame(0, MissedCallback::where('business_id', $this->biz->id)->count());
        $this->assertSame(50.0, app(PbxSettings::class)->balance($this->biz->id));
    }

    public function test_prove_pbx_incoming_command_fails_loudly_if_codec_regresses_to_g711_only(): void
    {
        $endpoint = 'seat-'.$this->biz->id;

        Http::fake([
            'https://pbx.example.test/v1/health' => Http::response(['ok' => true, 'ari' => true, 'disk' => ['pct' => 42]], 200),
            'https://pbx.example.test/v1/seat' => Http::response(['ok' => true], 200),
            'https://pbx.example.test/v1/seat-status*' => Http::response([
                'ok' => true,
                'ari' => true,
                'seats' => [
                    $endpoint => [
                        'configured' => true,
                        'registered' => true,
                        'contact_count' => 1,
                        'contacts' => ["PJSIP/{$endpoint}/sip:live@127.0.0.1:50123;transport=ws"],
                        'codecs' => 'ulaw,alaw',
                    ],
                ],
            ], 200),
            'https://pbx.example.test/v1/directory' => Http::response(['ok' => true, 'entries' => 1], 200),
        ]);

        $exit = Artisan::call('pbx:prove-incoming', [
            '--business' => $this->biz->id,
            '--phone' => '01700000000',
        ]);

        $this->assertSame(1, $exit);
    }
}
