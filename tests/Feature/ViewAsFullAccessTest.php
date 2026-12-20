<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\CourierMethod;
use App\Models\MessageTemplate;
use App\Models\PbxSeat;
use App\Models\PlatformViewLog;
use App\Models\PointPack;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\SeatService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * View-as-seller full access (owner order 2026-12-10): the platform
 * admin inside a shop works there EXACTLY like the shop owner - the
 * old read-only regime (ViewAsReadOnly write blocks, shopBiz reading
 * the admin's own empty business, the PBX seat refusing anyone but
 * the holder) is retired. Enter/exit stay audit-logged, and an admin
 * with NO shop in scope is still refused by the shop-scoped saves.
 */
class ViewAsFullAccessTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private Business $otherBiz;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->biz = Business::create(['name' => 'Viewed Shop', 'public_id' => 'viewed-'.uniqid(), 'status' => 'approved']);
        $this->otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-'.uniqid(), 'status' => 'approved']);
        foreach ([$this->biz, $this->otherBiz] as $b) {
            DB::table('storefronts')->insert([
                'business_id' => $b->id, 'subdomain' => 'sf-'.$b->id.'-'.uniqid(), 'status' => 'published',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->owner = User::create([
            'name' => 'Viewed Owner', 'email' => 'viewed-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $this->biz->id, 'is_owner' => true,
        ]);
        User::create([
            'name' => 'Other Owner', 'email' => 'other-'.uniqid().'@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $this->otherBiz->id, 'is_owner' => true,
        ]);
        $this->admin = User::factory()->platformAdmin()->create();

        // The viewed shop runs a pack with the Call Center in it and
        // has its PBX connected to its owner as calling staff.
        $pack = PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        $pack->update(['features' => ['call_center']]);
        app(TokenService::class)->purchase($this->biz->id, $pack->id, null, 'test', 'view-as test', $this->owner->id);

        $settings = app(SettingsService::class);
        $settings->set("pbx.{$this->biz->id}.number", '09639224864');
        $settings->set("pbx.{$this->biz->id}.staff_id", $this->owner->id);
        $settings->set("autocall.{$this->biz->id}.balance", 100);
        $settings->set('pbx.bridge_url', 'https://bridge.invalid');
        app(PbxSettings::class)->setBridgeSecret('test-secret');
    }

    private function enterViewAs(): void
    {
        $this->actingAs($this->admin)
            ->post(route('platform.viewAs.enter', $this->biz))
            ->assertRedirect('/dashboard');
    }

    public function test_enter_and_exit_are_audit_logged(): void
    {
        $this->enterViewAs();
        $this->assertSame($this->biz->id, (int) session(\App\Support\ShopContext::SESSION_BUSINESS));
        $this->assertTrue(PlatformViewLog::where('admin_id', $this->admin->id)
            ->where('business_id', $this->biz->id)->where('action', 'enter')->exists());

        $this->actingAs($this->admin)->post(route('platform.viewAs.exit'))
            ->assertRedirect('/admin/sellers');
        $this->assertTrue(PlatformViewLog::where('admin_id', $this->admin->id)
            ->where('business_id', $this->biz->id)->where('action', 'exit')->exists());
        $this->assertNull(session(\App\Support\ShopContext::SESSION_BUSINESS));
    }

    public function test_a_seller_cannot_enter_view_as(): void
    {
        $this->actingAs($this->owner)
            ->post(route('platform.viewAs.enter', $this->otherBiz))
            ->assertForbidden();
    }

    public function test_admin_in_view_as_saves_templates_on_the_viewed_shop_only(): void
    {
        $this->enterViewAs();

        $this->actingAs($this->admin)->post('/settings/templates', [
            'reminder' => 'Reminder for {name}',
            'advance' => 'Advance for {name}',
            'invoice_template' => 't80',
            'slip_template' => 'label',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $this->assertSame('t80', $settings->bizGet($this->biz->id, "invoice.{$this->biz->id}.template", 'invoice.template', 'a4'));
        $this->assertSame('label', $settings->bizGet($this->biz->id, "invoice.{$this->biz->id}.slip_template", 'invoice.slip_template', 'a4'));
        // The other shop is untouched, and nothing was written under
        // the admin's own (empty) scope.
        $this->assertSame('a4', $settings->bizGet($this->otherBiz->id, "invoice.{$this->otherBiz->id}.template", 'invoice.template', 'a4'));
        $this->assertSame('Reminder for {name}', MessageTemplate::where('business_id', $this->biz->id)->where('key', 'reminder')->value('body'));
        // No write was blocked on the way.
        $this->assertFalse(PlatformViewLog::where('action', 'write_blocked')->exists());
    }

    public function test_view_as_window_slides_while_the_admin_works(): void
    {
        $this->enterViewAs();

        // Two hours inside the shop: dead under the old 30-minute
        // absolute limit (settings answered "These settings belong
        // to a shop"), alive under the sliding 12-hour window.
        session([\App\Support\ShopContext::SESSION_STARTED => now()->subHours(2)->timestamp]);

        $this->actingAs($this->admin)->post('/settings/templates', [
            'reminder' => 'Reminder for {name}',
            'advance' => 'Advance for {name}',
            'invoice_template' => 'a5',
            'slip_template' => 'a4',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = app(SettingsService::class);
        $this->assertSame('a5', $settings->bizGet($this->biz->id, "invoice.{$this->biz->id}.template", 'invoice.template', 'a4'));
        // And the window slid forward to this activity.
        $this->assertGreaterThan(now()->subMinutes(5)->timestamp, (int) session(\App\Support\ShopContext::SESSION_STARTED));
    }

    public function test_admin_in_view_as_adds_a_courier_to_the_viewed_shop(): void
    {
        $this->enterViewAs();

        $this->actingAs($this->admin)->post(route('settings.couriers.store'), [
            'name' => 'Admin Test Courier',
            'courier_type' => 'OTHERS',
            'charge_inside_dhaka' => 70,
            'charge_outside_dhaka' => 130,
        ])->assertRedirect()->assertSessionHas('success');

        $method = CourierMethod::where('name', 'Admin Test Courier')->first();
        $this->assertNotNull($method);
        $this->assertSame($this->biz->id, (int) $method->business_id);
        $this->assertSame(0, CourierMethod::where('business_id', $this->otherBiz->id)->where('name', 'Admin Test Courier')->count());
    }

    public function test_admin_in_view_as_saves_pbx_setup_for_the_viewed_shop(): void
    {
        $this->enterViewAs();

        $this->actingAs($this->admin)->post(route('callcenter.setup.save'), [
            'number' => '09639224864',
            'staff_id' => $this->owner->id,
            'ring_mode' => 'together',
        ])->assertRedirect()->assertSessionHas('success');

        $settings = app(SettingsService::class);
        $this->assertSame('together', $settings->get("pbx.{$this->biz->id}.ring_mode"));
        $this->assertSame($this->owner->id, (int) $settings->get("pbx.{$this->biz->id}.staff_id"));
    }

    public function test_admin_in_view_as_uses_the_shop_seat_without_rotating_it(): void
    {
        // The shop's seat exists, held by its owner.
        $seat = app(SeatService::class)->ensure($this->biz->id, $this->owner->id);
        $password = $seat->password();

        $this->enterViewAs();

        // The admin's browser phone gets the shop's seat config...
        $this->actingAs($this->admin)->getJson('/call-center/phone-config')
            ->assertOk()
            ->assertJsonPath('is_seat', true)
            ->assertJsonPath('engine_ready', true)
            ->assertJsonPath('config.username', 'seat-'.$this->biz->id)
            ->assertJsonPath('config.password', $password);

        // ...and he can place a call on it, logged as the seat holder.
        $res = $this->actingAs($this->admin)->postJson('/call-center/call/start', ['phone' => '01700000001']);
        $res->assertOk()->assertJsonPath('ok', true);
        $log = CallLog::findOrFail($res->json('call_log_id'));
        $this->assertSame($this->biz->id, (int) $log->business_id);
        $this->assertSame($this->owner->id, (int) $log->staff_id);

        // The seat itself never moved: same holder, same password.
        $seat->refresh();
        $this->assertSame($this->owner->id, (int) $seat->user_id);
        $this->assertSame($password, $seat->password());
        $this->assertSame(1, PbxSeat::where('business_id', $this->biz->id)->count());
    }

    public function test_admin_without_view_as_works_in_his_own_shop(): void
    {
        // Owner 2026-12-20: no view-as = admin's OWN shop, never refused,
        // and the seller's shop is untouched.
        $this->actingAs($this->admin)->post('/settings/templates', [
            'reminder' => 'Reminder',
            'advance' => 'Advance',
            'invoice_template' => 't80',
            'slip_template' => 'label',
        ])->assertRedirect();
        $this->assertNotNull(\App\Models\Business::where('public_id', \App\Support\ShopContext::ADMIN_SHOP)->first());
    }
}
