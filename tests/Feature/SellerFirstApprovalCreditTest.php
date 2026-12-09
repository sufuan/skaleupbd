<?php

namespace Tests\Feature;

use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\PaymentClaimService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner's one-click rule (2026-12-09): approving a seller's account
 * for the first time also settles the pack they picked at
 * registration - the points land in the same click, no separate
 * claim approval. Upgrades keep the claim path untouched.
 */
class SellerFirstApprovalCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PointPack $pack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['business_id' => null, 'is_platform_admin' => true]);
        $this->pack = PointPack::create([
            'name' => 'Startup Lite', 'price_bdt' => 500, 'credits' => 330,
            'validity_type' => 'monthly', 'is_active' => true,
        ]);
    }

    private function pendingBusiness(int $id): void
    {
        DB::table('businesses')->insert([
            ['id' => $id, 'name' => 'Shop '.$id, 'public_id' => 'biz_public_'.$id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);
        User::factory()->create(['business_id' => $id, 'is_owner' => true]);
    }

    public function test_first_seller_approval_credits_the_registration_pack_in_the_same_click(): void
    {
        $this->pendingBusiness(1);
        $claim = app(PaymentClaimService::class)->createClaim(1, $this->pack);
        $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $claim->status);
        $this->assertSame(0, app(TokenService::class)->balance(1));

        $this->actingAs($this->admin)
            ->post('/admin/sellers/1/approve')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('approved', DB::table('businesses')->where('id', 1)->value('status'));
        $this->assertSame(SellerPaymentClaim::APPROVED, $claim->fresh()->status);
        $this->assertSame(330, app(TokenService::class)->balance(1));
        $this->assertNotNull(app(TokenService::class)->ensureWallet(1)->first_purchase_at);
    }

    public function test_approving_twice_never_credits_twice(): void
    {
        $this->pendingBusiness(1);
        app(PaymentClaimService::class)->createClaim(1, $this->pack);

        $this->actingAs($this->admin)->post('/admin/sellers/1/approve')->assertRedirect();
        $this->actingAs($this->admin)->post('/admin/sellers/1/approve')->assertRedirect();

        $this->assertSame(330, app(TokenService::class)->balance(1));
    }

    public function test_a_submitted_first_claim_is_also_settled_by_seller_approval(): void
    {
        $this->pendingBusiness(1);
        $claims = app(PaymentClaimService::class);
        $claim = $claims->createClaim(1, $this->pack);
        $claims->submitPayment($claim, 'bKash', '01700000000', 'TRX123456');

        $this->actingAs($this->admin)->post('/admin/sellers/1/approve')->assertRedirect();

        $this->assertSame(SellerPaymentClaim::APPROVED, $claim->fresh()->status);
        $this->assertSame(330, app(TokenService::class)->balance(1));
    }

    public function test_upgrades_are_not_settled_by_seller_approval(): void
    {
        $this->pendingBusiness(1);
        $tokens = app(TokenService::class);
        $tokens->purchase(1, $this->pack->id, 500, 'test', null, null);
        $this->assertSame(330, $tokens->balance(1));

        // The shop falls back to pending (e.g. rejected, then the
        // admin approves again) while an upgrade claim is open: the
        // upgrade must still wait for its own claim approval.
        DB::table('businesses')->where('id', 1)->update(['status' => 'pending']);
        $upgrade = app(PaymentClaimService::class)->createClaim(1, $this->pack);

        $settled = app(PaymentClaimService::class)->settleFirstClaimOnApproval(
            \App\Models\Business::find(1), $this->admin->id,
        );

        $this->assertNull($settled);
        $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $upgrade->fresh()->status);
        $this->assertSame(330, $tokens->balance(1));
    }

    public function test_seller_without_a_claim_just_gets_approved(): void
    {
        $this->pendingBusiness(1);

        $this->actingAs($this->admin)
            ->post('/admin/sellers/1/approve')
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('approved', DB::table('businesses')->where('id', 1)->value('status'));
        $this->assertSame(0, app(TokenService::class)->balance(1));
    }
}
