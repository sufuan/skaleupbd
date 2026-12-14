<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallLog;
use App\Models\PointPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Opening the browser must show a ringing incoming call at once
 * (owner 2026-12-14), without tapping the push notification:
 * the frontend polls this endpoint every 2s while visible.
 */
class PendingIncomingTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;
    private Business $other;
    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        $this->other = Business::create(['name' => 'Other', 'public_id' => 'o-'.uniqid(), 'status' => 'approved']);
        $pack = PointPack::create(['name' => 'Growth', 'price_bdt' => 2000, 'credits' => 1500, 'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center']]);
        BusinessWallet::create(['business_id' => $this->biz->id, 'balance' => 100, 'pack_id' => $pack->id, 'pack_snapshot' => ['features' => ['call_center']]]);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'o-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $this->biz->id, 'is_owner' => true]);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'a-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);
    }

    private function ringing(int $biz, string $phone, $createdAt = null): CallLog
    {
        return CallLog::create([
            'business_id' => $biz, 'phone' => $phone, 'direction' => 'in', 'source' => 'human',
            'outcome' => 'no_answer', 'minutes' => 0, 'state' => 'ringing',
            'created_at' => $createdAt ?? now(),
        ]);
    }

    public function test_seller_sees_own_ringing_call(): void
    {
        $log = $this->ringing($this->biz->id, '01315775550');
        $this->ringing($this->other->id, '01700000001');

        $this->actingAs($this->owner)->getJson('/call-center/incoming/pending')
            ->assertOk()
            ->assertJsonPath('call.id', $log->id)
            ->assertJsonPath('call.phone', '01315775550');
    }

    public function test_admin_outside_shop_sees_ringing_across_shops(): void
    {
        $this->ringing($this->other->id, '01700000001');

        $this->actingAs($this->admin)->getJson('/call-center/incoming/pending')
            ->assertOk()
            ->assertJsonPath('call.phone', '01700000001');
    }

    public function test_no_call_when_none_ringing_or_stale(): void
    {
        // Stale ringing row (reaper has not closed it yet) and a
        // finished incoming call must never show a popup. (A call
        // row also marks the shop established for StoreSetupGate,
        // exactly as a real ringing call would.)
        $this->ringing($this->biz->id, '01315775550', now()->subMinutes(5));
        CallLog::create(['business_id' => $this->biz->id, 'phone' => '01700000002', 'direction' => 'in', 'source' => 'human', 'outcome' => 'no_answer', 'minutes' => 0, 'state' => 'done', 'created_at' => now()]);

        $this->actingAs($this->owner)->getJson('/call-center/incoming/pending')
            ->assertOk()->assertJsonPath('call', null);
    }
}
