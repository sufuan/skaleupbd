<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\PointPack;
use App\Models\User;
use App\Services\PaymentClaimService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Simulation QA 2026-12-20: a custom 45-day pack was shown as a
 * "Yearly Wallet / 12 months" with "Call Center included" on the
 * landing (configureLandingData treated everything non-monthly as
 * yearly and the wallet card hard-coded the Call Center caption),
 * while registration correctly said no Call Center. The same
 * else-means-yearly ternary sat in Pricing, the register summary,
 * the admin assign dropdown, claims and Billing.
 *
 * A custom pack is a cycle pack: points reset after its own days and
 * buying it replaces the balance (TokenService::purchase). Only
 * yearly_wallet is yearly, and Call Center inclusion always comes
 * from the pack's real features.
 */
class CustomPackValidityLabelsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PointPack $custom;

    private PointPack $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->platformAdmin()->create();
        PointPack::query()->delete();
        // The QA pack: 45 days, NO Call Center.
        $this->custom = PointPack::create([
            'name' => 'Eid 45 Day Pack', 'price_bdt' => 900, 'credits' => 600,
            'validity_type' => 'custom', 'validity_days' => 45,
            'is_active' => true, 'sort' => 1, 'features' => [],
        ]);
        // A real yearly wallet that also has no Call Center - the old
        // wallet card claimed "included" for this one too.
        $this->wallet = PointPack::create([
            'name' => 'Plain Wallet', 'price_bdt' => 9000, 'credits' => 8000,
            'validity_type' => 'yearly_wallet',
            'is_active' => true, 'sort' => 2, 'features' => [],
        ]);
    }

    private function props(string $url, ?User $as = null): array
    {
        $req = $as ? $this->actingAs($as) : $this;

        return $req->get($url)->assertOk()->viewData('page')['props'];
    }

    private function byName(array $rows, string $name): array
    {
        foreach ($rows as $r) {
            if (($r['name'] ?? $r['pack_name'] ?? null) === $name) {
                return $r;
            }
        }
        $this->fail("No row named {$name} in ".json_encode(array_column($rows, 'name')));
    }

    public function test_landing_pricing_and_registration_props_carry_custom_days_and_real_call_center(): void
    {
        $landing = $this->props('/');
        $c = $this->byName($landing['packs'], 'Eid 45 Day Pack');
        $this->assertSame('custom', $c['validity_type']);
        $this->assertSame(45, $c['validity_days']);
        $this->assertFalse($c['has_call_center'], 'landing must not invent Call Center');
        $this->assertFalse($this->byName($landing['packs'], 'Plain Wallet')['has_call_center']);

        $pricing = $this->props('/pricing');
        // Custom is a cycle pack: with the monthly cards, never a wallet.
        $c = $this->byName($pricing['monthly'], 'Eid 45 Day Pack');
        $this->assertSame('custom', $c['validity_type']);
        $this->assertSame(45, $c['validity_days']);
        $this->assertSame([], $c['feature_labels']);
        $this->assertSame(['Plain Wallet'], array_column($pricing['wallets'], 'name'));

        $register = $this->props('/register?pack='.$this->custom->id);
        $this->assertSame('custom', $register['pack']['validity_type']);
        $this->assertSame(45, $register['pack']['validity_days']);
        $this->assertSame(45, $this->byName($register['packs'], 'Eid 45 Day Pack')['validity_days']);
    }

    public function test_admin_claims_and_assign_dropdown_props_carry_custom_days(): void
    {
        $shop = Business::create([
            'name' => 'QA Shop', 'public_id' => 'qa-'.uniqid(), 'status' => 'approved',
            'owner_name' => 'Owner', 'phone' => '01711111111',
        ]);
        app(PaymentClaimService::class)->createClaim($shop->id, $this->custom);

        // claimRow used to omit validity_days, so the claims queue
        // could only guess - and it guessed "Yearly wallet".
        $claims = $this->props('/admin/claims', $this->admin);
        $row = $this->byName($claims['claims'], 'Eid 45 Day Pack');
        $this->assertSame('custom', $row['validity_type']);
        $this->assertSame(45, $row['validity_days']);

        $detail = $this->props('/admin/sellers/'.$shop->id, $this->admin);
        $pack = $this->byName($detail['packages'], 'Eid 45 Day Pack');
        $this->assertSame('custom', $pack['validity_type']);
        $this->assertSame(45, $pack['validity_days']);
        $this->assertSame(45, $this->byName($detail['claims'], 'Eid 45 Day Pack')['validity_days']);
    }

    public function test_stray_days_never_shorten_a_monthly_or_yearly_pack(): void
    {
        // The edit form carries the old effective days in a hidden
        // field: monthly -> yearly used to store 30 days (a "12
        // months" wallet expiring in 30 days), custom 45 -> monthly
        // kept 45 under a "30 days" label.
        $this->actingAs($this->admin)->patch('/settings/packages/'.$this->custom->id, [
            'name' => 'Eid 45 Day Pack', 'price_bdt' => 900, 'credits' => 600,
            'validity_type' => 'monthly', 'validity_days' => 45, 'active' => true, 'features' => [],
        ])->assertSessionHas('success');
        $this->assertNull($this->custom->fresh()->validity_days);
        $this->assertSame(30, $this->custom->fresh()->effectiveValidityDays());

        $this->actingAs($this->admin)->patch('/settings/packages/'.$this->custom->id, [
            'name' => 'Eid 45 Day Pack', 'price_bdt' => 900, 'credits' => 600,
            'validity_type' => 'yearly_wallet', 'validity_days' => 30, 'active' => true, 'features' => [],
        ])->assertSessionHas('success');
        $this->assertNull($this->custom->fresh()->validity_days);
        $this->assertSame(365, $this->custom->fresh()->effectiveValidityDays());

        // Custom still keeps its own days, on create and on edit.
        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'Ninety Days', 'price_bdt' => 1500, 'credits' => 1000,
            'validity_type' => 'custom', 'validity_days' => 90, 'features' => ['call_center'],
        ])->assertSessionHas('success');
        $ninety = PointPack::where('name', 'Ninety Days')->firstOrFail();
        $this->assertSame(90, (int) $ninety->validity_days);
        $this->assertTrue($ninety->hasFeature('call_center'));

        $this->actingAs($this->admin)->post('/settings/packages', [
            'name' => 'Sneaky Monthly', 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'validity_days' => 365, 'features' => [],
        ])->assertSessionHas('success');
        $this->assertNull(PointPack::where('name', 'Sneaky Monthly')->firstOrFail()->validity_days);
    }

    public function test_no_surface_still_treats_custom_as_yearly(): void
    {
        $data = file_get_contents(resource_path('js/Landing/data/scalenowData.ts'));
        $this->assertStringNotContainsString("validity_type!=='monthly'", $data,
            'non-monthly must never mean yearly again');
        $this->assertStringContainsString("sp.validity_type==='yearly_wallet'", $data);
        $this->assertStringContainsString("sp.validity_type==='custom'", $data);
        $this->assertStringContainsString('Custom · ', $data);

        $section = file_get_contents(resource_path('js/Landing/components/PackagesSection.tsx'));
        $this->assertStringContainsString("p.validityType === 'custom'", $section,
            'custom packs render with the cycle cards, not the wallet card');
        $this->assertStringContainsString('wallet.hasCallCenter', $section,
            'the wallet caption follows the real pack, never hard-coded included');
        $this->assertStringContainsString('Call Center not included · 12-month validity', $section);
        $this->assertStringContainsString('feat.included ?', $section,
            'wallet feature lines respect included/not');

        // Every label surface has an explicit custom branch with days.
        foreach ([
            'js/Pages/Pricing.jsx',
            'js/Pages/Auth/Register.jsx',
            'js/Pages/Platform/Claims.jsx',
            'js/Pages/Platform/SellerDetail.jsx',
            'js/Pages/Billing/Index.jsx',
        ] as $file) {
            $src = file_get_contents(resource_path($file));
            $this->assertStringContainsString("validity_type === 'custom'", $src, $file);
            // The old unguarded form opened the expression with the
            // monthly check, so custom fell into the yearly else.
            $this->assertDoesNotMatchRegularExpression(
                "/\\{\\w+\\.validity_type === 'monthly' \\? t\\('Monthly'\\) : t\\('Yearly wallet'\\)\\}/", $src,
                $file.' still has the else-means-yearly ternary');
        }

        // Buying a custom pack replaces the balance, so the admin
        // confirm dialogs must warn for custom exactly like monthly.
        foreach (['js/Pages/Platform/Claims.jsx', 'js/Pages/Platform/SellerDetail.jsx'] as $file) {
            $this->assertStringContainsString(
                "validity_type === 'monthly' || c.validity_type === 'custom'",
                file_get_contents(resource_path($file)), $file);
        }
        $this->assertStringContainsString(
            "pack?.validity_type === 'monthly' || pack?.validity_type === 'custom'",
            file_get_contents(resource_path('js/Pages/Platform/SellerDetail.jsx')));
        // A seller ON a custom pack sees when the points reset.
        $this->assertStringContainsString(
            "(pack.validity_type === 'monthly' || pack.validity_type === 'custom') && pack.cycle_end",
            file_get_contents(resource_path('js/Pages/Billing/Index.jsx')));

        foreach (['en', 'bn'] as $locale) {
            $lang = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);
            foreach (['Custom', 'Points reset after', 'unused points do not carry over.'] as $key) {
                $this->assertArrayHasKey($key, $lang, "{$locale} missing {$key}");
            }
        }
    }
}
