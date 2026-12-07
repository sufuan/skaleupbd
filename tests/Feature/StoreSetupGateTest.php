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
