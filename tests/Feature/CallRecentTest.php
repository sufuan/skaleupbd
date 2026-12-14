<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\CallLog;
use App\Models\PointPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Dial pad Recent tab: seller sees own shop, admin outside shop sees all. */
class CallRecentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        $other = Business::create(['name' => 'Other', 'public_id' => 'o-'.uniqid(), 'status' => 'approved']);
        $pack = PointPack::create(['name' => 'Growth', 'price_bdt' => 2000, 'credits' => 1500, 'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center']]);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 100, 'pack_id' => $pack->id, 'pack_snapshot' => ['features' => ['call_center']]]);
        $this->owner = User::create(['name' => 'Owner', 'email' => 'o-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'business_id' => $biz->id, 'is_owner' => true]);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'a-'.uniqid().'@example.com', 'password' => bcrypt('password123'), 'role' => 'admin', 'is_platform_admin' => true]);
        foreach ([[$biz->id, '01315775550', 'done'], [$other->id, '01700000001', 'ending']] as [$b, $phone, $state]) {
            CallLog::create(['business_id' => $b, 'phone' => $phone, 'direction' => 'out', 'source' => 'human', 'outcome' => 'verified', 'minutes' => 0, 'state' => $state, 'created_at' => now()]);
        }
    }

    public function test_seller_sees_own_shop_recent(): void
    {
        $this->actingAs($this->owner)->getJson('/call-center/recent')->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.phone', '01315775550');
    }

    public function test_admin_outside_shop_sees_recent_across_shops(): void
    {
        $this->actingAs($this->admin)->getJson('/call-center/recent')->assertOk()
            ->assertJsonCount(2, 'rows');
    }
}
