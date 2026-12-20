<?php

// Defect 2026-12-17: /storefront/connect (the Woo status-mapping
// screen) returned 403 for the platform admin in view-as Sitara.
// Root cause: IntegrationHost::currentBusinessId() read
// $user->business_id directly — a platform admin belongs to no
// shop, so it aborted 403 even though ShopContext had the viewed
// shop. The connect screen + status-map endpoints also sat behind
// the storefront tick; they hold shop credentials, so they follow
// the settings permission (owner-only key) instead.

namespace Tests\Feature;

use App\Models\Business;
use App\Models\IntegrationConnection;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WooConnectAccessTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private Business $otherBiz;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->biz = Business::create(['name' => 'Sitara-like', 'public_id' => 'sitara-'.uniqid(), 'status' => 'approved']);
        $this->otherBiz = Business::create(['name' => 'Other Shop', 'public_id' => 'other-'.uniqid(), 'status' => 'approved']);
        foreach ([$this->biz, $this->otherBiz] as $b) {
            DB::table('storefronts')->insert([
                'business_id' => $b->id, 'subdomain' => 'sf-'.$b->id.'-'.uniqid(), 'status' => 'published',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->owner = User::factory()->owner()->create(['business_id' => $this->biz->id]);
        $this->admin = User::factory()->platformAdmin()->create();

        IntegrationConnection::create([
            'business_id' => $this->biz->id,
            'platform' => 'woo',
            'site_url' => 'https://sitara.example',
            'status' => 'active',
            'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('c', 44),
            'failure_count' => 0,
            'woo_store_statuses' => json_encode([
                ['slug' => 'call-confirmed', 'name' => 'Call Confirmed', 'total' => 5],
                ['slug' => 'shipping', 'name' => 'Shipping', 'total' => 2],
            ]),
            'woo_statuses_synced_at' => now(),
        ]);
    }

    private function viewAs(Business $biz): void
    {
        $this->actingAs($this->admin)->withSession([
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $this->admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ]);
    }

    public function test_shop_owner_opens_connect_and_status_map(): void
    {
        $this->actingAs($this->owner)->get('/storefront/connect')->assertOk();
        $this->actingAs($this->owner)->getJson('/storefront/integrations/woo/status-map')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('pushMap.Shipped', 'shipping');
    }

    public function test_platform_admin_in_view_as_opens_connect_and_status_map(): void
    {
        $this->viewAs($this->biz);

        $this->get('/storefront/connect')->assertOk();
        $this->getJson('/storefront/integrations/woo/status-map')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('pushMap.Processing', 'call-confirmed');

        // And he can save the mapping for the viewed shop.
        $this->putJson('/storefront/integrations/woo/status-map', [
            'pushMap' => ['Shipped' => 'shipping', 'Returned' => 'cancelled'],
        ])->assertOk()->assertJsonPath('ok', true);
    }

    public function test_platform_admin_without_view_as_has_no_shop_scope(): void
    {
        // Owner rule 2026-12-20: admin never meets 403 - the page
        // sends him to pick a shop, JSON gets an honest 409.
        $this->actingAs($this->admin)->get('/storefront/connect')->assertRedirect('/admin/storefronts');
        $this->actingAs($this->admin)->getJson('/storefront/integrations/woo/status-map')->assertStatus(409);
    }

    public function test_staff_follows_settings_permission_not_storefront(): void
    {
        // Storefront tick alone no longer opens the credential screen.
        $staff = User::factory()->create([
            'business_id' => $this->biz->id, 'is_owner' => false, 'role' => 'staff',
            'permissions' => ['storefront', 'orders'],
        ]);
        $this->actingAs($staff)->get('/storefront/connect')->assertForbidden();
        $this->actingAs($staff)->getJson('/storefront/integrations/woo/status-map')->assertForbidden();
        $this->actingAs($staff)->putJson('/storefront/integrations/woo/status-map', [
            'pushMap' => ['Shipped' => 'shipping'],
        ])->assertForbidden();
    }

    public function test_cross_shop_owner_cannot_reach_another_shops_mapping(): void
    {
        $otherOwner = User::factory()->owner()->create(['business_id' => $this->otherBiz->id]);

        // His own scope only: no connection configured there, and a
        // save attempt cannot touch Sitara-like's connection.
        $this->actingAs($otherOwner)->getJson('/storefront/integrations/woo/status-map')
            ->assertOk()
            ->assertJsonPath('connected', false);
        $this->actingAs($otherOwner)->putJson('/storefront/integrations/woo/status-map', [
            'pushMap' => ['Shipped' => 'shipping'],
        ])->assertStatus(422);

        $conn = IntegrationConnection::where('business_id', $this->biz->id)->first();
        $this->assertNull($conn->woo_push_map, 'other shop save must not write this shop map');
    }
}
