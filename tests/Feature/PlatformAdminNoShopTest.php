<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner rule 2026-12-20: platform admin never sees 403. */
class PlatformAdminNoShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_pages_redirect_admin_instead_of_403(): void
    {
        $biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $admin = User::factory()->platformAdmin()->create();

        foreach (['/storefront', '/storefront/pages', '/storefront/settings', '/storefront/connect', '/storefront/wizard'] as $url) {
            $this->actingAs($admin)->get($url)->assertRedirect('/admin/storefronts');
        }
        $this->actingAs($admin)->get('/admin/storefronts')->assertOk();
        $this->actingAs($admin)->get('/privacy-policy')->assertOk();
        // Shop write with no shop: redirect, nothing changed, no 403.
        $this->actingAs($admin)->post('/settings/couriers', ['name' => 'X', 'courier_type' => 'PATHAO'])->assertRedirect('/admin/sellers');
        $this->actingAs($admin)->getJson('/storefront/integrations/woo/status-map')->assertStatus(409);
    }

    public function test_seller_unchanged(): void
    {
        $biz = Business::create(['name' => 'Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert(['business_id' => $biz->id, 'subdomain' => 'sf-'.uniqid(), 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::factory()->owner()->create(['business_id' => $biz->id]);
        $this->actingAs($owner)->get('/admin/storefronts')->assertForbidden();
        $this->actingAs($owner)->get('/storefront/pages')->assertOk();
    }
}
