<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallLog;
use App\Models\SellerPaymentClaim;
use App\Services\CallCenter\CallBlockReason;
use App\Services\Pbx\IncomingMatcher;
use App\Services\PaymentClaimService;
use App\Models\User;
use App\Services\CallCenter\CallConfigService;
use App\Services\CallCenter\CallPaymentService;
use App\Support\ShopContext;
use Database\Seeders\CallCenterSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Live-safety regressions found reviewing the seller Call Center push. */
class CallCenterLiveSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_fake_payment_numbers_and_submit_is_refused_until_configured(): void
    {
        $this->seed(CallCenterSeeder::class);

        $numbers = app(CallConfigService::class)->paymentNumbers();
        $this->assertSame('', $numbers['bKash']);
        $this->assertSame('', $numbers['Nagad']);

        $biz = Business::create(['name' => 'Safety Shop', 'public_id' => 'cc-safe-'.uniqid(), 'status' => 'approved']);
        $this->expectException(DomainException::class);
        app(CallPaymentService::class)->submitPayment($biz->id, 'package', [
            'method' => 'bKash',
            'from_number' => '01712345678',
            'trx_id' => 'ABC123456',
            'package_id' => 1,
        ]);
    }

    public function test_platform_admin_view_as_is_not_locked_out_by_incomplete_setup(): void
    {
        $biz = Business::create(['name' => 'Locked Shop', 'public_id' => 'cc-lock-'.uniqid(), 'status' => 'approved']);
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->withSession([
                ShopContext::SESSION_BUSINESS => $biz->id,
                ShopContext::SESSION_ADMIN => $admin->id,
                ShopContext::SESSION_STARTED => now()->timestamp,
            ])
            ->get('/call-center/dashboard')
            ->assertOk();
    }

    public function test_manual_log_does_not_hijack_incoming_matching(): void
    {
        $biz = Business::create(['name' => 'Manual Shop', 'public_id' => 'cc-man-'.uniqid(), 'status' => 'approved']);
        CallLog::create(['business_id' => $biz->id, 'phone' => '01712345678', 'direction' => 'out',
            'source' => 'manual', 'state' => 'done', 'outcome' => 'verified']);
        $this->assertNull(app(IncomingMatcher::class)->match('01712345678'));
    }

    public function test_expired_package_fee_blocks_calls(): void
    {
        $biz = Business::create(['name' => 'Expired Shop', 'public_id' => 'cc-exp-'.uniqid(), 'status' => 'approved']);
        CallAccount::create(['business_id' => $biz->id, 'fee_overdue' => false,
            'package_renews_at' => now()->subDay()]);
        $block = app(CallBlockReason::class)->forBusiness($biz->id);
        // setup incomplete fires first for a fresh shop; expiry must block post-setup
        $this->assertNotNull($block);
        $this->assertStringContainsString('overdue', app(CallBlockReason::class)->messageForPostSetup($biz->id));
    }

    public function test_trxid_cannot_be_reused_across_old_and_new_payment_systems(): void
    {
        $biz = Business::create(['name' => 'Trx Shop', 'public_id' => 'cc-trx-'.uniqid(), 'status' => 'approved']);
        SellerPaymentClaim::create(['business_id' => $biz->id, 'kind' => SellerPaymentClaim::KIND_PACK,
            'pack_name' => 'Test', 'pack_credits' => 0, 'amount_bdt' => 350, 'total_bdt' => 350,
            'status' => SellerPaymentClaim::PENDING_REVIEW, 'method' => 'bKash', 'trx_id' => 'ABC123456']);
        $claim2 = SellerPaymentClaim::create(['business_id' => $biz->id, 'kind' => SellerPaymentClaim::KIND_CALL_MINUTES,
            'pack_name' => 'Minutes', 'pack_credits' => 0, 'amount_bdt' => 350, 'total_bdt' => 350,
            'status' => SellerPaymentClaim::PENDING_PAYMENT]);
        $this->expectException(DomainException::class);
        app(PaymentClaimService::class)->submitPayment($claim2, 'bKash', '01712345678', 'abc-123 456');
    }
}
