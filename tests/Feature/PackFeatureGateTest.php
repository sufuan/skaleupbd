<?php

// Owner order 2026-12-08: features vary by pack. The PBX Call Center
// shows (menu + pages) only for sellers whose current pack includes
// it, and a seller's Billing page carries an Upgrade Package button
// on the current-pack card.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\PointPack;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PackFeatureGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // A connected store keeps the StoreSetupGate open.
        IntegrationConnection::create([
            'business_id' => 1,
            'platform' => 'woo',
            'site_url' => 'https://testshop.example',
            'status' => 'pending',
            'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
            'webhook_secret_enc' => 'whsec_test1234',
            'webhook_secret_last4' => '1234',
            'public_token' => 'tok_'.str_repeat('a', 44),
            'failure_count' => 0,
        ]);
    }

    private function seller(): User
    {
        return User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function pack(array $features): PointPack
    {
        return PointPack::create([
            'name' => 'Pack '.count($features), 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => $features,
        ]);
    }

    private function buy(PointPack $pack): void
    {
        app(TokenService::class)->purchase(1, $pack->id, 500, 'test', null, null);
    }

    private function navLabels($response): array
    {
        $page = $response->viewData('page');
        $labels = [];
        foreach ($page['props']['nav']['sections'] ?? [] as $sec) {
            foreach ($sec['items'] ?? [] as $item) {
                $labels[] = is_array($item) ? ($item['label'] ?? null) : $item;
                foreach ((is_array($item) ? ($item['children'] ?? []) : []) as $child) {
                    $labels[] = is_array($child) ? ($child['label'] ?? null) : $child;
                }
            }
        }

        return $labels;
    }

    public function test_no_pack_means_no_call_center(): void
    {
        $seller = $this->seller();

        $labels = $this->navLabels($this->actingAs($seller)->get('/dashboard')->assertOk());
        $this->assertNotContains('Call Center', $labels);
        $this->assertNotContains('Auto Call Center', $labels);

        $this->actingAs($seller)->get('/call-center/dashboard')->assertForbidden();
        $this->actingAs($seller)->get('/orders/autocall')->assertForbidden();
    }

    public function test_pack_without_the_feature_keeps_call_center_hidden(): void
    {
        $this->buy($this->pack([]));
        $seller = $this->seller();

        $labels = $this->navLabels($this->actingAs($seller)->get('/dashboard')->assertOk());
        $this->assertNotContains('Call Center', $labels);

        $this->actingAs($seller)->get('/call-center/dashboard')->assertForbidden();
    }

    public function test_pack_with_the_feature_shows_call_center(): void
    {
        $this->buy($this->pack(['call_center']));
        $seller = $this->seller();

        $labels = $this->navLabels($this->actingAs($seller)->get('/dashboard')->assertOk());
        $this->assertContains('Call Center', $labels);
        $this->assertContains('Auto Call Center', $labels);

        $this->actingAs($seller)->get('/call-center/setup')->assertOk();
        $this->actingAs($seller)->get('/call-center/dashboard')->assertRedirect('/call-center/setup');
    }

    public function test_features_are_snapshotted_at_purchase(): void
    {
        $pack = $this->pack(['call_center']);
        $this->buy($pack);
        $pack->update(['features' => []]);

        $seller = $this->seller();
        $labels = $this->navLabels($this->actingAs($seller)->get('/dashboard')->assertOk());
        $this->assertContains('Call Center', $labels, 'editing the pack later must not take the feature from an existing buyer');
    }

    public function test_admin_sets_pack_features_in_settings(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true, 'business_id' => null]);
        $pack = $this->pack([]);

        $this->actingAs($admin)->patch('/settings/packages/'.$pack->id, [
            'name' => $pack->name, 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'active' => true, 'features' => ['call_center'],
        ])->assertRedirect();

        $this->assertSame(['call_center'], $pack->fresh()->features);
    }

    public function test_one_click_connect_sets_the_shared_number_and_seat(): void
    {
        $this->buy($this->pack(['call_center']));
        $seller = $this->seller();

        $this->actingAs($seller)->post('/call-center/connect')
            ->assertRedirect('/call-center/setup');

        $settings = app(\App\Services\SettingsService::class);
        $this->assertSame('09639224864', $settings->bizGet(1, 'pbx.1.number', 'pbx.number', ''));
        $this->assertSame($seller->id, (int) $settings->bizGet(1, 'pbx.1.staff_id', 'pbx.staff_id', 0));
        $this->assertTrue(\App\Models\PbxSeat::where('business_id', 1)->exists());
    }

    public function test_one_click_connect_is_forbidden_without_the_feature(): void
    {
        $this->buy($this->pack([]));
        $seller = $this->seller();

        $this->actingAs($seller)->post('/call-center/connect')->assertForbidden();
        $this->assertFalse(\App\Models\PbxSeat::where('business_id', 1)->exists());
    }

    public function test_locked_seller_can_connect_from_the_setup_page(): void
    {
        // Business 2 has NO store yet - it sits inside the setup gate.
        DB::table('businesses')->insert([
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $pack = $this->pack(['call_center']);
        app(TokenService::class)->purchase(2, $pack->id, 500, 'test', null, null);
        $seller2 = User::factory()->create(['business_id' => 2, 'is_owner' => true]);

        $this->actingAs($seller2)->post('/call-center/connect')
            ->assertRedirect('/storefront/setup');

        $settings = app(\App\Services\SettingsService::class);
        $this->assertSame('09639224864', $settings->bizGet(2, 'pbx.2.number', 'pbx.number', ''));
    }

    public function test_billing_pack_card_carries_features_for_the_upgrade_card(): void
    {
        $this->buy($this->pack(['call_center']));
        $seller = $this->seller();

        $this->actingAs($seller)->get('/billing')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->where('pack.feature_labels', ['PBX Call Center'])
            );
    }
}
