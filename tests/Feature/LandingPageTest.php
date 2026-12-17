<?php

namespace Tests\Feature;

use App\Models\PointPack;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Public landing page (AI Studio port): guests get the Landing
 * component fed ONLY from the live point packs + pricing settings —
 * a price/points/Call Center change in Settings must show up on the
 * next request, an inactive pack must never appear, and the
 * onboarding fee follows its admin setting (including the off switch).
 * Signed-in users keep the old behaviour: straight to the dashboard.
 */
class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The pricing migration seeds the starting packs; replace them
        // so every assertion is about data this test controls.
        PointPack::query()->delete();
    }

    private function pack(array $overrides = []): PointPack
    {
        return PointPack::create(array_merge([
            'name' => 'Startup Lite',
            'price_bdt' => 500,
            'credits' => 330,
            'validity_type' => 'monthly',
            'is_active' => true,
            'sort' => 1,
            'features' => [],
        ], $overrides));
    }

    public function test_guest_root_renders_landing_with_active_packs_only_in_sort_order(): void
    {
        $this->pack(['name' => 'Growth Basic', 'price_bdt' => 2500, 'credits' => 1850,
            'sort' => 2, 'features' => ['call_center']]);
        $this->pack(); // Startup Lite, sort 1, no Call Center
        $this->pack(['name' => 'Hidden Retired Pack', 'price_bdt' => 9999, 'credits' => 1,
            'sort' => 0, 'is_active' => false, 'features' => ['call_center']]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->has('packs', 2)
                ->where('packs.0.name', 'Startup Lite')
                ->where('packs.0.price_bdt', 500)
                ->where('packs.0.credits', 330)
                ->where('packs.0.validity_type', 'monthly')
                ->where('packs.0.has_call_center', false)
                ->where('packs.0.feature_labels', [])
                ->where('packs.1.name', 'Growth Basic')
                ->where('packs.1.price_bdt', 2500)
                ->where('packs.1.credits', 1850)
                ->where('packs.1.has_call_center', true)
                ->where('packs.1.feature_labels', ['PBX Call Center']));
    }

    public function test_changed_price_points_and_call_center_are_reflected_on_the_next_request(): void
    {
        $pack = $this->pack();

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->where('packs.0.price_bdt', 500)
                ->where('packs.0.credits', 330)
                ->where('packs.0.has_call_center', false));

        // Exactly what an admin edit in Settings -> Seller Packages does.
        $pack->update([
            'name' => 'Startup Lite Plus',
            'price_bdt' => 777,
            'credits' => 444,
            'validity_type' => 'yearly_wallet',
            'features' => ['call_center'],
        ]);

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->has('packs', 1)
                ->where('packs.0.id', $pack->id)
                ->where('packs.0.name', 'Startup Lite Plus')
                ->where('packs.0.price_bdt', 777)
                ->where('packs.0.credits', 444)
                ->where('packs.0.validity_type', 'yearly_wallet')
                ->where('packs.0.has_call_center', true)
                ->where('packs.0.feature_labels', ['PBX Call Center']));

        // Deactivating it removes it from the public page entirely.
        $pack->update(['is_active' => false]);

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->has('packs', 0));
    }

    public function test_onboarding_fee_and_points_per_order_come_from_pricing_settings(): void
    {
        $this->pack();
        $settings = app(SettingsService::class);
        $settings->set('pricing.onboarding_fee_enabled', true);
        $settings->set('pricing.onboarding_fee_bdt', 1750);
        $settings->set('pricing.points_per_order', 2);

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->where('onboardingFee', 1750)
                ->where('pointsPerOrder', 2));

        // Admin off switch: the fee is 0 everywhere, landing included.
        $settings->set('pricing.onboarding_fee_enabled', false);

        $this->get('/')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Landing')
                ->where('onboardingFee', 0));
    }

    public function test_signed_in_user_is_redirected_to_the_dashboard(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($admin)->get('/')
            ->assertRedirect(route('dashboard'));
    }
}
