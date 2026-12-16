<?php

namespace Tests\Feature;

use App\Http\Controllers\CallCenterController;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallLog;
use App\Models\PbxUnmatchedCall;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxSettings;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Browser closed/offline: every incoming call must land in Missed
 * Calls - matched seat offline, unmatched caller, and the reaper
 * path when the end event never arrives.
 */
class MissedIncomingTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        \Illuminate\Support\Facades\DB::table('storefronts')->insert(['business_id' => $this->biz->id, 'subdomain' => 's-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $pack = PointPack::create(['name' => 'Growth', 'price_bdt' => 2000, 'credits' => 1500, 'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center']]);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 100, 'pack_id' => $pack->id, 'pack_snapshot' => ['features' => ['call_center']]]);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'o-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'a-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);
        $settings = app(SettingsService::class);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        $settings->set("pbx.{$this->biz->id}.number", '09639224864');
        $settings->set("pbx.{$this->biz->id}.staff_id", $this->owner->id);
        app(PbxSettings::class)->setBridgeSecret('test-secret');
        app(\App\Services\Pbx\SeatService::class)->ensure($this->biz->id, $this->owner->id);
        $cp = \App\Models\CallPackage::create(['key' => 'mis-'.uniqid(), 'name' => 'Small', 'price_monthly' => 800, 'staff_limit' => 3, 'is_active' => true]);
        \App\Models\CallAccount::create([
            'business_id' => $this->biz->id, 'call_package_id' => $cp->id, 'number_mode' => 'shared',
            'ever_had_minutes' => true, 'test_call_passed' => true,
        ]);
        \App\Models\CallStaff::create(['business_id' => $this->biz->id, 'user_id' => $this->owner->id, 'phone' => '01711000001', 'is_active' => true]);
        // Known customer: a past outgoing call makes the matcher win this shop.
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000007', 'staff_name' => 'A', 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 1, 'state' => 'done', 'created_at' => now()]);
    }

    private function pbx(string $path, array $payload)
    {
        return $this->withHeaders(['X-Pbx-Secret' => 'test-secret'])->postJson($path, $payload);
    }

    public function test_matched_seat_offline_becomes_missed(): void
    {
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in1', 'phone' => '01700000007'])
            ->assertOk()->assertJsonPath('ring', true);
        // Browser closed: bridge ends unanswered.
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 'm-in1', 'answered' => false, 'duration_sec' => 0, 'cause' => 'no_answer'])->assertOk();

        $log = CallLog::where('asterisk_id', 'm-in1')->firstOrFail();
        $this->assertSame('done', $log->state);
        $this->assertSame('no_answer', $log->outcome);
        $rows = CallCenterController::pendingCallbacks($this->biz->id);
        $this->assertContains('01700000007', array_column($rows, 'phone'));
    }

    /** A second seat shop disables the sole-shop unknown-caller fallback. */
    private function secondSeatShop(): void
    {
        $biz2 = Business::create(['name' => 'Shop2', 'public_id' => 's2-'.uniqid(), 'status' => 'approved']);
        $user2 = User::create(['name' => 'Owner2', 'email' => 'o2-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $biz2->id, 'is_owner' => true]);
        app(SettingsService::class)->set("pbx.{$biz2->id}.number", '09639224864');
        app(SettingsService::class)->set("pbx.{$biz2->id}.staff_id", $user2->id);
        app(\App\Services\Pbx\SeatService::class)->ensure($biz2->id, $user2->id);
    }

    public function test_unmatched_caller_visible_to_admin_only_and_ended_acknowledged(): void
    {
        $this->secondSeatShop();
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in2', 'phone' => '01911111111'])
            ->assertOk()->assertJsonPath('match', false);
        $this->assertTrue(PbxUnmatchedCall::where('asterisk_id', 'm-in2')->exists());
        // Ended event for an unmatched call must not 404.
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 'm-in2', 'answered' => false, 'duration_sec' => 0, 'cause' => 'no_answer'])
            ->assertOk()->assertJsonPath('unmatched', true);
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 'm-in2', 'answered' => false, 'duration_sec' => 0, 'cause' => 'no_answer'])->assertOk();

        $ownerRows = $this->actingAs($this->owner)->get('/call-center/missed')->assertOk()
            ->viewData('page')['props']['rows'];
        $this->assertNotContains('01911111111', array_column($ownerRows, 'phone'));
        $this->flushSession();
        $adminRows = $this->actingAs($this->admin)->get('/call-center/missed')->assertOk()
            ->viewData('page')['props']['rows'];
        $this->assertContains('01911111111', array_column($adminRows, 'phone'));
    }

    public function test_reaper_closes_ringing_incoming_as_missed_not_failed(): void
    {
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in3', 'phone' => '01700000007'])->assertOk();
        CallLog::where('asterisk_id', 'm-in3')->update(['started_at' => now()->subSeconds(400)]);
        app(CallService::class)->reapStuck();

        $log = CallLog::where('asterisk_id', 'm-in3')->firstOrFail();
        $this->assertSame('done', $log->state);
        $this->assertSame('no_answer', $log->outcome);
    }

    public function test_sidebar_badge_counts_missed_for_admin_outside_shop(): void
    {
        $this->secondSeatShop();
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in4', 'phone' => '01700000007'])->assertOk();
        $this->pbx('/api/pbx/events', ['type' => 'ended', 'asterisk_id' => 'm-in4', 'answered' => false, 'duration_sec' => 0, 'cause' => 'no_answer'])->assertOk();
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in5', 'phone' => '01922222222'])->assertOk();
        $svc = app(\App\Services\SidebarCountsService::class);
        $this->assertGreaterThanOrEqual(2, $svc->countsFor($this->admin)['callcenter_missed']);
        $this->assertSame(1, $svc->countsFor($this->owner)['callcenter_missed']);
    }

    public function test_old_outgoing_call_still_matches_incoming(): void
    {
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000008', 'staff_name' => 'A', 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 1, 'state' => 'done', 'created_at' => now()->subDays(30)]);
        $this->pbx('/api/pbx/incoming', ['asterisk_id' => 'm-in6', 'phone' => '01700000008'])
            ->assertOk()->assertJsonPath('ring', true)->assertJsonPath('seat_endpoint', 'seat-'.$this->biz->id);
    }
}
