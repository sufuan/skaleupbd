<?php

namespace Tests\Feature;

use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * C9 regression: the Billing page must present the same first-purchase
 * total the registration and pricing pages show — pack price plus the
 * one-time onboarding fee — for exactly as long as the fee still
 * applies to the shop (wallet first_purchase_at still null, the same
 * condition PaymentClaimService charges by).
 */
class BillingFirstPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private PointPack $pack;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
        $this->pack = PointPack::create([
            'name' => 'Startup Lite', 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'is_active' => true,
        ]);
    }

    public function test_billing_props_flag_a_first_purchase_shop_and_carry_the_fee(): void
    {
        $this->actingAs($this->seller)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                // firstPurchase=false is what makes the cards break out
                // "Total to pay: price + fee" under the headline price.
                ->where('firstPurchase', false)
                ->where('onboardingFee', 1000));
    }

    public function test_the_claim_a_first_purchase_shop_pays_includes_the_fee(): void
    {
        $this->actingAs($this->seller)
            ->post('/billing/claims', ['pack_id' => $this->pack->id])
            ->assertRedirect();

        $claim = SellerPaymentClaim::where('business_id', 1)->sole();
        $this->assertSame(500.0, (float) $claim->amount_bdt);
        $this->assertSame(1000.0, (float) $claim->onboarding_fee_bdt);
        $this->assertSame(1500.0, (float) $claim->total_bdt);
    }

    public function test_after_the_first_purchase_the_fee_no_longer_applies(): void
    {
        app(TokenService::class)->purchase(1, $this->pack->id, null, 'test', null, null);

        $this->actingAs($this->seller)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->where('firstPurchase', true));
    }
}
