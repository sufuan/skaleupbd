<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Storefront;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Step 2 (P3-zernio-chunk): verify built Vite chunk filenames and rendered
 * seller HTML + Inertia props never expose the internal "zernio" name in
 * production config (SIMULATION_MODE=false).
 */
class PreprodZernioHtmlCleanTest extends TestCase
{
    use RefreshDatabase;

    public function test_seller_html_inertia_props_and_built_asset_names_never_contain_zernio(): void
    {
        config(['app.simulation' => false, 'services.simulation.enabled' => false]);

        $assetsDir = public_path('build/assets');
        if (is_dir($assetsDir)) {
            $matches = array_values(array_filter(
                scandir($assetsDir) ?: [],
                fn (string $f) => stripos($f, 'zernio') !== false,
            ));
            $this->assertSame([], $matches, 'Built Vite asset filenames must not contain "zernio"');
        }

        $biz = Business::create([
            'name' => 'Clean Html Shop',
            'public_id' => 'CH'.str()->upper(str()->random(6)),
            'status' => 'approved',
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 100,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'cleanhtml-'.strtolower(str()->random(6)),
            'status' => 'published',
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'is_owner' => true,
            'is_platform_admin' => false,
        ]);

        foreach (['/dashboard', '/orders', '/settings'] as $uri) {
            $res = $this->actingAs($seller)->get($uri)->assertOk();
            $html = strtolower((string) $res->getContent());
            $this->assertStringNotContainsString('zernio', $html, "Rendered seller HTML on {$uri} must not contain 'zernio'");
            $props = $res->viewData('page')['props'] ?? [];
            $this->assertStringNotContainsString('zernio', strtolower((string) json_encode($props)), "Seller Inertia props on {$uri} must not contain 'zernio'");
        }
    }
}
