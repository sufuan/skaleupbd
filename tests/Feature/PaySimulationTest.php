<?php

// Owner order 2026-12-07: production-style payment simulation.
// "Pay Now" walks the seller through a bKash-style checkout
// (number -> OTP -> PIN) and completing it submits the claim to
// the admin approval queue, exactly like the manual payment form.

namespace Tests\Feature;

use App\Models\IntegrationConnection;
use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\PaymentClaimService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PaySimulationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'Shop Two', 'public_id' => 'biz_public_2', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // A connected store keeps the StoreSetupGate open for both shops.
        foreach ([1, 2] as $biz) {
            IntegrationConnection::create([
                'business_id' => $biz,
                'platform' => 'woo',
                'site_url' => 'https://testshop.example',
                'status' => 'pending',
                'credentials_enc' => ['ck' => 'ck_test', 'cs' => 'cs_test'],
                'webhook_secret_enc' => 'whsec_test1234',
                'webhook_secret_last4' => '1234',
                'public_token' => 'tok_'.str_repeat($biz === 1 ? 'a' : 'b', 44),
                'failure_count' => 0,
            ]);
        }
    }

    private function seller(int $businessId = 1): User
    {
        return User::factory()->create(['business_id' => $businessId, 'is_owner' => true]);
    }

    private function claim(int $businessId = 1): SellerPaymentClaim
    {
        $pack = PointPack::create([
            'name' => 'Starter', 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'is_active' => true,
        ]);

        return app(PaymentClaimService::class)->createClaim($businessId, $pack);
    }

    public function test_pay_page_renders_for_the_claim_owner(): void
    {
        $claim = $this->claim();

        $this->actingAs($this->seller())
            ->get('/billing/pay/'.$claim->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Billing/PaySimulation')
                ->where('claim.total_bdt', 1500)); // 500 pack + 1000 onboarding fee
    }

    public function test_completing_the_simulation_submits_the_claim_for_review(): void
    {
        $claim = $this->claim();

        $this->actingAs($this->seller())
            ->post('/billing/pay/'.$claim->id.'/complete', ['wallet_number' => '01712345678'])
            ->assertRedirect('/billing');

        $claim->refresh();
        $this->assertSame(SellerPaymentClaim::PENDING_REVIEW, $claim->status);
        $this->assertSame('bKash', $claim->method);
        $this->assertSame('01712345678', $claim->sender_number);
        $this->assertStringStartsWith('SIM', (string) $claim->trx_id);
    }

    public function test_invalid_wallet_number_is_rejected(): void
    {
        $claim = $this->claim();

        $this->actingAs($this->seller())
            ->post('/billing/pay/'.$claim->id.'/complete', ['wallet_number' => '12345'])
            ->assertSessionHasErrors('wallet_number');

        $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $claim->refresh()->status);
    }

    public function test_another_shops_claim_is_not_reachable(): void
    {
        $claim = $this->claim(1);

        $this->actingAs($this->seller(2))
            ->get('/billing/pay/'.$claim->id)
            ->assertNotFound();
    }
}
