<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\DeviceApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Device Approvals: login records the device, the per-shop switch
 * holds new devices for the owner's approval, and the owner can
 * approve / reject / revoke from Settings.
 */
class DeviceApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->biz = Business::create(['name' => 'Device Shop', 'public_id' => 'device-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert([
            'business_id' => $this->biz->id, 'subdomain' => 'sf-'.$this->biz->id.'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->owner = User::factory()->owner()->create(['business_id' => $this->biz->id]);
        $this->staff = User::factory()->create(['business_id' => $this->biz->id, 'role' => 'staff']);
    }

    private function login(User $user, ?string $deviceId = null)
    {
        $request = $this->withHeaders(['User-Agent' => 'DeviceApprovalTest Browser/1.0']);
        if ($deviceId !== null) {
            $request = $request->withCookie(DeviceApprovalService::COOKIE, $deviceId);
        }

        return $request->post('/admin/login', ['email' => $user->email, 'password' => 'password']);
    }

    private function deviceId(string $seed): string
    {
        return str_pad($seed, 64, 'x');
    }

    public function test_login_records_device_and_issues_cookie_when_approval_is_off(): void
    {
        $response = $this->login($this->staff);

        $response->assertRedirect(route('dashboard', absolute: false));
        $response->assertCookie(DeviceApprovalService::COOKIE);
        $this->assertAuthenticatedAs($this->staff);

        $device = UserDevice::where('user_id', $this->staff->id)->sole();
        $this->assertSame($this->biz->id, (int) $device->business_id);
        $this->assertSame(UserDevice::STATUS_APPROVED, $device->status);
        $this->assertSame('DeviceApprovalTest Browser/1.0', $device->user_agent);
        $this->assertSame('127.0.0.1', $device->ip);
        $this->assertNotNull($device->last_seen_at);
    }

    public function test_new_staff_device_is_blocked_until_owner_approves_it(): void
    {
        $this->biz->update(['require_device_approval' => true]);
        $deviceId = $this->deviceId('staff-phone');

        $this->login($this->staff, $deviceId)
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $device = UserDevice::where('user_id', $this->staff->id)->sole();
        $this->assertSame(hash('sha256', $deviceId), $device->device_hash);
        $this->assertSame(UserDevice::STATUS_PENDING, $device->status);

        // The owner sees it in Settings and approves it.
        $this->actingAs($this->owner)->get('/settings')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/Index')
                ->where('devices.require_device_approval', true)
                ->where('devices.can_manage', true)
                ->has('devices.pending', 1)
                ->where('devices.pending.0.id', $device->id)
                ->where('devices.pending.0.user_email', $this->staff->email));

        $this->actingAs($this->owner)
            ->post("/settings/devices/{$device->id}/approve")
            ->assertRedirect()->assertSessionHasNoErrors();
        $device->refresh();
        $this->assertSame(UserDevice::STATUS_APPROVED, $device->status);
        $this->assertSame($this->owner->id, (int) $device->approved_by);
        $this->assertNotNull($device->approved_at);

        $this->post('/logout');
        $this->login($this->staff, $deviceId)
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->staff);
        // Same device recognised, no second row.
        $this->assertSame(1, UserDevice::where('user_id', $this->staff->id)->count());
    }

    public function test_owner_first_device_is_auto_approved_but_a_second_is_held(): void
    {
        $this->biz->update(['require_device_approval' => true]);

        $this->login($this->owner, $this->deviceId('owner-laptop'))
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->owner);
        $this->assertSame(UserDevice::STATUS_APPROVED, UserDevice::where('user_id', $this->owner->id)->sole()->status);

        $this->post('/logout');
        $this->login($this->owner, $this->deviceId('owner-new-phone'))
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame(1, UserDevice::where('user_id', $this->owner->id)
            ->where('status', UserDevice::STATUS_PENDING)->count());
    }

    public function test_rejected_and_revoked_devices_are_blocked_while_switch_is_on(): void
    {
        $this->biz->update(['require_device_approval' => true]);
        $deviceId = $this->deviceId('staff-tablet');
        $device = UserDevice::create([
            'business_id' => $this->biz->id, 'user_id' => $this->staff->id,
            'device_hash' => hash('sha256', $deviceId), 'status' => UserDevice::STATUS_APPROVED,
            'approved_at' => now(),
        ]);

        // Revoke the approved device: next login is refused.
        $this->actingAs($this->owner)->post("/settings/devices/{$device->id}/revoke")->assertRedirect();
        $this->assertSame(UserDevice::STATUS_REJECTED, $device->fresh()->status);
        $this->post('/logout');
        $this->login($this->staff, $deviceId)->assertSessionHasErrors('email');
        $this->assertGuest();

        // Rejecting a pending device keeps it out too.
        $pending = UserDevice::create([
            'business_id' => $this->biz->id, 'user_id' => $this->staff->id,
            'device_hash' => hash('sha256', $this->deviceId('staff-other')), 'status' => UserDevice::STATUS_PENDING,
        ]);
        $this->actingAs($this->owner)->post("/settings/devices/{$pending->id}/reject")->assertRedirect();
        $this->assertSame(UserDevice::STATUS_REJECTED, $pending->fresh()->status);
    }

    public function test_platform_admin_is_never_blocked(): void
    {
        $this->biz->update(['require_device_approval' => true]);
        $admin = User::factory()->platformAdmin()->create();

        $this->login($admin, $this->deviceId('admin-box'))
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($admin);

        $device = UserDevice::where('user_id', $admin->id)->sole();
        $this->assertNull($device->business_id);
        $this->assertSame(UserDevice::STATUS_APPROVED, $device->status);
    }

    public function test_toggle_endpoint_and_staff_cannot_manage_devices(): void
    {
        $device = UserDevice::create([
            'business_id' => $this->biz->id, 'user_id' => $this->staff->id,
            'device_hash' => hash('sha256', $this->deviceId('staff-own')), 'status' => UserDevice::STATUS_PENDING,
        ]);

        // Staff can neither flip the switch nor approve their own device.
        $this->actingAs($this->staff)->post('/settings/devices/toggle', ['enabled' => true])->assertForbidden();
        $this->actingAs($this->staff)->post("/settings/devices/{$device->id}/approve")->assertForbidden();
        $this->assertFalse((bool) $this->biz->fresh()->require_device_approval);
        $this->assertSame(UserDevice::STATUS_PENDING, $device->fresh()->status);

        // The owner can, both ways, and the change is history-logged.
        $this->actingAs($this->owner)->post('/settings/devices/toggle', ['enabled' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->biz->fresh()->require_device_approval);
        $this->assertDatabaseHas('settings_changes', ['key' => "security.{$this->biz->id}.require_device_approval"]);

        $this->actingAs($this->owner)->post('/settings/devices/toggle', ['enabled' => false])->assertRedirect();
        $this->assertFalse((bool) $this->biz->fresh()->require_device_approval);
    }

    public function test_another_shops_owner_cannot_touch_this_shops_devices(): void
    {
        $otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert([
            'business_id' => $otherBiz->id, 'subdomain' => 'sf-'.$otherBiz->id.'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherOwner = User::factory()->owner()->create(['business_id' => $otherBiz->id]);
        $device = UserDevice::create([
            'business_id' => $this->biz->id, 'user_id' => $this->staff->id,
            'device_hash' => hash('sha256', $this->deviceId('staff-x')), 'status' => UserDevice::STATUS_PENDING,
        ]);

        $this->actingAs($otherOwner)->post("/settings/devices/{$device->id}/approve")->assertNotFound();
        $this->assertSame(UserDevice::STATUS_PENDING, $device->fresh()->status);
    }

    public function test_pending_device_is_let_in_once_the_switch_is_off(): void
    {
        $deviceId = $this->deviceId('staff-waiting');
        UserDevice::create([
            'business_id' => $this->biz->id, 'user_id' => $this->staff->id,
            'device_hash' => hash('sha256', $deviceId), 'status' => UserDevice::STATUS_PENDING,
        ]);

        $this->login($this->staff, $deviceId)
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($this->staff);
        $this->assertSame(UserDevice::STATUS_APPROVED, UserDevice::where('user_id', $this->staff->id)->sole()->status);
    }
}
