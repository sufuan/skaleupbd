<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\Storefront;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BugFixesNotes15_16_22Test extends TestCase
{
    use RefreshDatabase;

    private function makeBusinessWithOwner(array $packFeatures = []): array
    {
        $biz = Business::create([
            'name' => 'Test Shop '.uniqid(),
            'public_id' => 'bf-'.uniqid(),
            'status' => 'approved',
        ]);

        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'bf-'.uniqid(),
            'status' => 'published',
        ]);

        $pack = PointPack::create([
            'name' => 'Pack '.uniqid(),
            'price_bdt' => 500,
            'credits' => 500,
            'validity_type' => 'monthly',
            'is_active' => true,
            'features' => $packFeatures,
        ]);

        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'pack_id' => $pack->id,
            'pack_snapshot' => [
                'name' => $pack->name,
                'features' => $packFeatures,
            ],
            'first_purchase_at' => now(),
        ]);

        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'email_verified_at' => now(),
        ]);

        return [$biz, $owner];
    }

    public function test_note_22_settings_calls_tab_reports_call_center_access_without_403_for_basic_pack(): void
    {
        [$biz, $owner] = $this->makeBusinessWithOwner([]);

        $this->actingAs($owner)
            ->get('/settings?group=calls&tab=pbx')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('callCenterAccess.has_pack', false)
                ->where('callCenterAccess.can_manage', true)
            );

        $this->actingAs($owner)
            ->get('/billing')
            ->assertOk();
    }

    public function test_note_22_settings_calls_tab_enables_call_center_for_pack_owner(): void
    {
        [$biz, $owner] = $this->makeBusinessWithOwner(['call_center']);

        $this->actingAs($owner)
            ->get('/settings?group=calls&tab=pbx')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('callCenterAccess.has_pack', true)
                ->where('callCenterAccess.can_manage', true)
            );

        $this->actingAs($owner)
            ->get('/call-center/setup')
            ->assertOk();
    }

    public function test_note_22_platform_admin_has_full_call_center_access(): void
    {
        $admin = User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'is_owner' => false,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get('/settings?group=calls&tab=pbx')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('callCenterAccess.has_pack', true)
                ->where('callCenterAccess.can_manage', true)
            );

        $this->actingAs($admin)
            ->get('/call-center/setup')
            ->assertOk();
    }

    public function test_note_16_order_without_courier_history_is_not_checked_and_never_high_risk(): void
    {
        [$biz, $owner] = $this->makeBusinessWithOwner([]);

        $order = Order::create([
            'business_id' => $biz->id,
            'invoice_no' => 'OB-TEST-16',
            'customer_name' => 'New Buyer',
            'customer_phone' => '01711000099',
            'customer_address' => 'House 1, Dhaka',
            'status' => 'Pending',
            'subtotal' => 1000,
            'delivery_charge' => 60,
            'grand_total' => 1060,
            'source' => 'FB',
        ]);

        $this->actingAs($owner)
            ->get("/orders/{$order->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Show')
                ->where('customer.verdict', 'not_checked')
                ->where('customer.rate', null)
                ->where('order.fraud.verdict', 'not_checked')
                ->where('order.fraud.rate', null)
            );
    }
}
