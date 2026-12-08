<?php

// Goes in: tests/Feature/StoreSetupGateTest.php (new file).
// Owner order 2026-12-07: after registration + approval, a seller's
// dashboard stays locked (redirect to the setup wizard) until a store
// exists — hosted store built, WooCommerce connected, or a connection
// key made for their own website.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoreSetupGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    public function test_new_seller_is_redirected_to_setup(): void
    {
        $this->actingAs($this->seller())
            ->get('/dashboard')
            ->assertRedirect('/storefront/setup');
    }

    public function test_setup_page_itself_is_reachable(): void
    {
        $this->actingAs($this->seller())
            ->get('/storefront/setup')
            ->assertOk();
    }

    public function test_seller_with_woo_connection_passes(): void
    {
        IntegrationConnection::create([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'pending',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_'.str_repeat('a', 44),
            'failure_count'        => 0,
        ]);

        $this->actingAs($this->seller())->get('/dashboard')->assertOk();
    }

    public function test_seller_with_hosted_store_passes(): void
    {
        DB::table('storefronts')->insert([
            'business_id' => 1,
            'subdomain'   => 'shopone',
            'status'      => 'draft',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $this->actingAs($this->seller())->get('/dashboard')->assertOk();
    }

    public function test_auto_seeded_default_courier_method_does_not_unlock(): void
    {
        // Registration provisioning auto-seeds a "Manual (Other)"
        // courier method for every new shop (BusinessProvisioner).
        // That seed must NOT count as setup — it silently unlocked
        // every new seller before this regression test (2026-12-07).
        app(\App\Services\BusinessProvisioner::class)
            ->ensureDefaultCourierMethod(\App\Models\Business::findOrFail(1));
        $this->assertDatabaseHas('courier_methods', ['business_id' => 1]);

        $this->actingAs($this->seller())
            ->get('/dashboard')
            ->assertRedirect('/storefront/setup');
    }

    /** @return array<int, array> flattened nav items from the Inertia page props */
    private function navItems($response): array
    {
        $page = $response->viewData('page');
        $items = [];
        foreach ($page['props']['nav']['sections'] ?? [] as $sec) {
            foreach ($sec['items'] ?? [] as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    public function test_locked_seller_nav_shows_all_menus_disabled_except_setup(): void
    {
        $response = $this->actingAs($this->seller())->get('/storefront/setup')->assertOk();
        $items = $this->navItems($response);

        $labels = array_column($items, 'label');
        $this->assertContains('Store Setup', $labels);
        $this->assertContains('Orders', $labels, 'locked menus stay visible');
        foreach ($items as $item) {
            if ($item['label'] === 'Store Setup') {
                $this->assertEmpty($item['locked'] ?? false);
            } else {
                $this->assertTrue($item['locked'] ?? false, "menu {$item['label']} must be locked");
            }
        }
    }

    public function test_platform_admin_nav_has_platform_and_shop_menus(): void
    {
        // Owner order 2026-12-08: an admin login shows everything —
        // the platform menu AND the full shop menu.
        $admin = User::factory()->create(['is_platform_admin' => true, 'business_id' => null]);
        $response = $this->actingAs($admin)->get('/dashboard')->assertOk();
        $labels = array_column($this->navItems($response), 'label');

        $this->assertContains('Sellers', $labels);
        $this->assertContains('All Storefronts', $labels);
        $this->assertContains('Orders', $labels);
        $this->assertContains('Inventory', $labels);
    }

    public function test_unlocked_seller_nav_has_no_platform_menus(): void
    {
        DB::table('storefronts')->insert([
            'business_id' => 1,
            'subdomain'   => 'shopone',
            'status'      => 'draft',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        $response = $this->actingAs($this->seller())->get('/dashboard')->assertOk();
        $labels = array_column($this->navItems($response), 'label');

        $this->assertContains('Orders', $labels);
        $this->assertNotContains('Sellers', $labels);
        $this->assertNotContains('All Storefronts', $labels);
    }

    public function test_disabled_connection_does_not_unlock(): void
    {
        IntegrationConnection::create([
            'business_id'          => 1,
            'platform'             => 'woo',
            'site_url'             => 'https://testshop.example',
            'status'               => 'disabled',
            'credentials_enc'      => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc'   => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token'         => 'tok_'.str_repeat('b', 44),
            'failure_count'        => 0,
        ]);

        $this->actingAs($this->seller())
            ->get('/dashboard')
            ->assertRedirect('/storefront/setup');
    }
}
