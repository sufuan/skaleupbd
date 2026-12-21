<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\PlatformViewLog;
use App\Models\PointPack;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Backend fix round 2026-12-19 (UI redesign merge, design untouched):
 * single courier send in the redesign shape, Billing and Staff & Roles
 * for the platform admin in view-as (full power) and the is_owner
 * owner, link aliases, order filter/export/next shapes, one Auto Pick
 * queue, seller props carrying no platform controls, POS Orders
 * catalogue, scoring rules storage, auth props.
 */
class RedesignBackendFixRoundTest extends TestCase
{
    use RefreshDatabase;

    private User $owner; // is_owner, role string NOT 'admin' (the blank-page shape)

    private User $admin;

    private PointPack $pack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([1, 2] as $biz) {
            DB::table('storefronts')->insert([
                'business_id' => $biz, 'subdomain' => 'sf-'.$biz.'-'.uniqid(), 'status' => 'published',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            Product::create([
                'business_id' => $biz, 'name' => 'Cap '.$biz, 'sku' => 'CAP-'.$biz,
                'price' => 350, 'cost' => 200, 'stock_qty' => 10, 'is_active' => true,
            ]);
        }
        $this->pack = PointPack::create([
            'name' => 'Fund Pack', 'price_bdt' => 500, 'credits' => 100,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center'],
        ]);
        foreach ([1, 2] as $biz) {
            app(TokenService::class)->purchase($biz, $this->pack->id, 500, 'test', null, null);
        }
        $this->owner = User::factory()->create(['business_id' => 1, 'is_owner' => true, 'role' => 'staff', 'name' => 'Shop Owner']);
        $this->admin = User::factory()->platformAdmin()->create();
    }

    private function order(array $extra = []): Order
    {
        return Order::create(array_merge([
            'business_id' => 1, 'invoice_no' => 'OB'.random_int(10000, 99999),
            'customer_name' => 'Karim', 'customer_phone' => '01711111111',
            'status' => 'Pending', 'source' => 'WEB', 'grand_total' => 500,
        ], $extra));
    }

    private function enterViewAs(int $biz = 1): void
    {
        $this->actingAs($this->admin)
            ->post(route('platform.viewAs.enter', Business::findOrFail($biz)))
            ->assertRedirect('/dashboard');
    }

    // B1
    public function test_single_courier_send_redesign_shape_and_own_shop_only(): void
    {
        $method = CourierMethod::create([
            'business_id' => 1, 'name' => 'Shop Rider', 'courier_type' => 'OTHERS',
            'is_active' => true, 'credentials' => [],
        ]);
        $order = $this->order(['status' => 'Processing']);
        $foreign = $this->order(['business_id' => 2, 'status' => 'Processing']);

        $this->actingAs($this->owner)->post("/delivery/{$foreign->id}/send", [
            'method_id' => $method->id, 'tracking_id' => 'CN-X',
        ])->assertNotFound();

        $this->actingAs($this->owner)->from('/orders')->post("/delivery/{$order->id}/send", [
            'method_id' => $method->id, 'pickup_store_id' => null,
            'tracking_id' => 'CN-123', 'method_label' => 'Forged', 'invoice' => 'FORGED',
        ])->assertSessionHas('success');
        $this->assertSame('Shipped', $order->fresh()->status);
        $this->assertSame('CN-123', $order->fresh()->tracking_id);
    }

    // B11 + B10
    public function test_billing_and_staff_roles_in_view_as_and_for_is_owner_owner(): void
    {
        // Superseded by the owner rule of 2026-12-20 (this asserted a
        // redirect to /admin/claims): the admin has ALL seller menus
        // working directly in his own shop, so Billing opens there -
        // and his own shop is never points-blocked.
        $this->actingAs($this->admin)->get('/billing')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('Billing/Index')->where('blocked', false)->where('low', false));

        $this->enterViewAs();
        $this->actingAs($this->admin)->get('/billing')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Billing/Index')->has('balance'));
        $this->actingAs($this->admin)->get('/settings')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('staffRoles.can_manage', true)->has('staffRoles.staff'));

        // Admin-acted claim: audited with the real admin, points unchanged
        // (points move only on approval).
        $before = (int) DB::table('business_wallets')->where('business_id', 1)->value('balance');
        $this->actingAs($this->admin)->post('/billing/claims', ['pack_id' => $this->pack->id])
            ->assertSessionHas('success');
        $this->assertTrue(PlatformViewLog::where('admin_id', $this->admin->id)
            ->where('business_id', 1)->where('action', 'billing.claim_created')->exists());
        $this->assertSame($before, (int) DB::table('business_wallets')->where('business_id', 1)->value('balance'));

        // View-as staff write lands on the viewed shop, audited as admin.
        $this->actingAs($this->admin)->post('/settings/staff-roles', [
            'name' => 'Caller', 'ticks' => ['orders' => ['view' => true]],
        ])->assertSessionHas('success');
        $this->assertTrue(Role::where('business_id', 1)->where('name', 'Caller')->exists());
        $this->assertDatabaseHas('role_change_logs', ['business_id' => 1, 'actor_id' => $this->admin->id]);

        // The is_owner owner (role != admin) manages his own shop; the
        // last owner still cannot be deactivated, owner-only ticks refused.
        $this->actingAs($this->owner)->post('/settings/staff-roles', [
            'name' => 'Packer', 'ticks' => ['delivery' => ['view' => true, 'edit' => true]],
        ])->assertSessionHas('success');
        $this->actingAs($this->owner)->post('/settings/staff-roles', [
            'name' => 'Sneaky', 'ticks' => ['billing' => ['view' => true]],
        ])->assertSessionHas('error');
        $this->actingAs($this->owner)->patch("/settings/staff/{$this->owner->id}", [
            'name' => 'Shop Owner', 'staff_active' => false,
        ])->assertSessionHas('error');
        $this->assertTrue((bool) $this->owner->fresh()->staff_active);
    }

    // B8/B9
    public function test_link_aliases_redirect_to_the_real_homes(): void
    {
        $this->actingAs($this->owner)->get('/support')->assertRedirect('/module/support');
        $this->actingAs($this->owner)->get('/account')->assertRedirect('/profile');
        $this->actingAs($this->owner)->get('/inventory')->assertRedirect('/inventory/dashboard');
        // Call Center gating still applies: admin in view-as reaches setup.
        $this->enterViewAs();
        $this->actingAs($this->admin)->get('/call-center/agents')->assertRedirect('/call-center/setup');
    }

    // B5
    public function test_order_filters_export_ids_and_next_from_status(): void
    {
        $staff = User::factory()->create(['business_id' => 1, 'role' => 'staff', 'name' => 'Rina Caller']);
        $tried = $this->order(['processed_by' => $staff->id, 'invoice_no' => 'OBTRIED', 'created_at' => now()->subDays(5)]);
        $other = $this->order(['invoice_no' => 'OBOTHER']);
        CallLog::create(['business_id' => 1, 'order_id' => $tried->id, 'phone' => '01711111111', 'outcome' => 'no_answer', 'minutes' => 0]);

        foreach (['tried_1', 'tried1'] as $key) {
            $this->actingAs($this->owner)->get("/orders?call={$key}")
                ->assertOk()->assertInertia(fn (Assert $p) => $p->where('pagination.total', 1));
        }
        $this->actingAs($this->owner)->get('/orders?processed_by='.urlencode('Rina Caller'))
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('pagination.total', 1));
        $this->actingAs($this->owner)->get('/orders?processed_by=Nobody')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->where('pagination.total', 0));

        $foreign = $this->order(['business_id' => 2, 'invoice_no' => 'OBFOREIGN']);
        $csv = $this->actingAs($this->owner)
            ->get("/orders/export?ids={$tried->id},{$foreign->id}")->assertOk()->streamedContent();
        $this->assertStringContainsString('OBTRIED', $csv);
        $this->assertStringNotContainsString('OBOTHER', $csv);
        $this->assertStringNotContainsString('OBFOREIGN', $csv);

        // Next from a tab skips POS + archived rows in that status.
        $this->order(['status' => 'Processing', 'source' => 'POS', 'created_at' => now()->subDays(3)]);
        $this->order(['status' => 'Processing', 'archived_at' => now(), 'created_at' => now()->subDays(2)]);
        $want = $this->order(['status' => 'Processing', 'created_at' => now()->subDay()]);
        $this->actingAs($this->owner)->get('/orders/next?from=Processing')
            ->assertRedirect(route('orders.show', $want));
        $this->actingAs($this->owner)->get('/orders/next?from=nonsense')
            ->assertRedirect(route('orders.show', $tried)); // falls back to oldest Pending
    }

    // B13
    public function test_autopick_counts_and_next_share_one_queue(): void
    {
        $this->order(['source' => 'POS']);
        $this->order(['archived_at' => now()]);
        $this->order(['is_history' => true]);
        $this->order(['business_id' => 2]);
        $want = $this->order();

        $this->actingAs($this->owner)->get('/orders/autopick')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('queues.0.status', 'Processing')->where('queues.0.count', 1));
        $this->actingAs($this->owner)->get('/orders/autopick/Processing/next')
            ->assertRedirect(route('orders.show', $want));
    }

    // B12: seller never receives platform controls; admin power unchanged.
    public function test_seller_props_have_no_platform_controls_and_platform_posts_403(): void
    {
        $this->actingAs($this->owner)->get('/settings')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('platformDynamic', null)->where('packagesData', null)
                ->where('platformPaymentGateway', null));
        $this->actingAs($this->owner)->post('/admin/settings/branding', ['site_name' => 'Hacked'])
            ->assertForbidden();
        $this->actingAs($this->owner)->post('/admin/settings/call-center-pricing', [])
            ->assertForbidden();

        // Admin in view-as keeps full power (platformDynamic present).
        $this->enterViewAs();
        $this->actingAs($this->admin)->get('/settings')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->has('platformDynamic.branding'));
    }

    // B15 + B16
    public function test_scoring_rules_pos_orders_props_and_auth_props(): void
    {
        $this->enterViewAs();
        $rules = [['id' => 'greeting', 'label' => 'Greeting', 'desc' => 'Polite', 'weight' => 15, 'enabled' => true]];
        $this->actingAs($this->admin)->post('/call-center/report/scoring-rules', ['rules' => $rules])
            ->assertSessionHas('success');
        $this->assertSame('greeting', app(SettingsService::class)->get('callcenter.1.scoring_rules')[0]['id']);
        $this->assertNull(app(SettingsService::class)->get('callcenter.2.scoring_rules'));

        $this->actingAs($this->owner)->get('/orders/pos')
            ->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('Orders/PosIndex')->has('products', 1)->has('paymentMethods'));

        auth()->logout();
        // The login lives at /admin/login; /login is only a shortcut
        // redirect (routes/web.php, AuthenticationTest).
        $this->get('/login')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('maintenance', false)->where('registrationOpen', true));
        $this->get('/register')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('paymentInstructions')->where('registrationOpen', true));
    }
}
