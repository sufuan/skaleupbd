<?php

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\PaymentClaimService;
use App\Services\Pbx\PbxSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Buy call minutes: only a pack with call_center can buy, the claim
 * rides seller_payment_claims, and admin approval credits the call
 * balance exactly once. A pack claim and a minutes claim never
 * block each other.
 */
class CallMinutesClaimTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            ['id' => 1, 'name' => 'Shop One', 'public_id' => 'biz_public_1', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $pack = PointPack::create([
            'name' => 'Growth', 'price_bdt' => 2000, 'credits' => 1500,
            'validity_type' => 'monthly', 'is_active' => true, 'features' => ['call_center'],
        ]);
        BusinessWallet::create([
            'business_id' => 1, 'balance' => 100, 'pack_id' => $pack->id,
            'pack_snapshot' => ['features' => ['call_center']],
        ]);
    }

    public function test_buy_submit_approve_credits_call_balance_once(): void
    {
        $svc = app(PaymentClaimService::class);
        $claim = $svc->createCallMinutesClaim(1, 'starter');
        $this->assertSame(SellerPaymentClaim::KIND_CALL_MINUTES, $claim->kind);
        $this->assertNull($claim->pack_id);
        $this->assertSame(500.0, (float) $claim->total_bdt);
        $this->assertGreaterThan(0, $claim->call_minutes);
        // Second buy returns the same open claim, no duplicate.
        $this->assertSame($claim->id, $svc->createCallMinutesClaim(1, 'growth')->id);

        $svc->submitPayment($claim, 'bKash', '01700000000', 'TRX123');
        $before = app(PbxSettings::class)->balance(1);
        $svc->approve($claim, null);
        $svc->approve($claim, null); // idempotent
        $this->assertSame($before + 500.0, app(PbxSettings::class)->balance(1));
        $this->assertSame(SellerPaymentClaim::APPROVED, $claim->fresh()->status);
    }

    public function test_shop_without_call_center_cannot_buy(): void
    {
        BusinessWallet::where('business_id', 1)->update(['pack_snapshot' => json_encode(['features' => []])]);
        $this->expectException(\DomainException::class);
        app(PaymentClaimService::class)->createCallMinutesClaim(1, 'micro');
    }
}
