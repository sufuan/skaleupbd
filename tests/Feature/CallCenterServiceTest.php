<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallEvidence;
use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\User;
use App\Services\CallCenter\CallBalanceService;
use App\Services\CallCenter\CallBlockReason;
use App\Services\CallCenter\CallPaymentService;
use App\Services\CallCenter\CallReportService;
use App\Services\CallCenter\CallStaffService;
use App\Services\CallCenter\OrderCallService;
use App\Services\CallCenter\SetupStateService;
use Database\Seeders\CallCenterSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Step C verification: setup state, callBlockReason, idempotent payment approval,
 * number lock, staff limit + soft delete, atomic order claim, 3-try escalation,
 * non-fault no_answer reporting, late calculation, and ceil(sec/60) billing.
 */
class CallCenterServiceTest extends TestCase
{
    use RefreshDatabase;

    private Business $shopA;

    private Business $shopB;

    private User $ownerA;

    private User $ownerB;

    private User $staff1;

    private User $staff2;

    private User $staff3;

    private User $staff4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CallCenterSeeder::class);
        \App\Models\Setting::create(['key' => 'callcenter.pay.bkash', 'value' => '01712345678', 'type' => 'string', 'group' => 'callcenter']);
        \App\Models\Setting::create(['key' => 'callcenter.pay.nagad', 'value' => '01912345678', 'type' => 'string', 'group' => 'callcenter']);

        $this->shopA = Business::create(['name' => 'Karim Traders', 'public_id' => 'cc-a-'.uniqid(), 'status' => 'approved']);
        $this->shopB = Business::create(['name' => 'Nusrat Fashion', 'public_id' => 'cc-b-'.uniqid(), 'status' => 'approved']);

        $this->ownerA = $this->makeUser($this->shopA->id, 'Owner A', true);
        $this->ownerB = $this->makeUser($this->shopB->id, 'Owner B', true);

        $this->staff1 = $this->makeUser($this->shopA->id, 'Arif', false);
        $this->staff2 = $this->makeUser($this->shopA->id, 'Imran', false);
        $this->staff3 = $this->makeUser($this->shopA->id, 'Nabila', false);
        $this->staff4 = $this->makeUser($this->shopA->id, 'Riya', false);
    }

    private function makeUser(int $bizId, string $name, bool $owner): User
    {
        return User::create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '', $name)).'-'.uniqid().'@example.com',
            'password' => bcrypt('password123'),
            'role' => $owner ? 'admin' : 'staff',
            'business_id' => $bizId,
            'is_owner' => $owner,
            'staff_active' => true,
        ]);
    }

    private function makeOrder(int $bizId, string $invoice, int $ageMinutes): Order
    {
        $order = Order::create([
            'business_id' => $bizId,
            'invoice_no' => $invoice,
            'customer_name' => 'Customer '.$invoice,
            'customer_phone' => '01711000999',
            'status' => 'Pending',
            'source' => 'WEB',
            'grand_total' => 500,
        ]);
        Order::whereKey($order->id)->update(['created_at' => now()->subMinutes($ageMinutes)]);

        return $order->fresh();
    }

    private function completeSetupForShopA(int $minutes = 350): CallAccount
    {
        $payments = app(CallPaymentService::class);
        $staffSvc = app(CallStaffService::class);

        $small = CallPackage::where('key', 'small')->firstOrFail();
        $p1 = $payments->submitPayment($this->shopA->id, 'package', [
            'package_id' => $small->id, 'method' => 'bKash', 'from_number' => '01711111111', 'trx_id' => 'PKG'.uniqid(),
        ]);
        $payments->approvePayment($p1->id);

        $payments->useSharedNumber($this->shopA->id, $this->ownerA);
        $staffSvc->addStaff($this->shopA->id, $this->staff1->id, '01711000001', $this->ownerA);
        $staffSvc->addStaff($this->shopA->id, $this->staff2->id, '01711000002', $this->ownerA);

        $pack = CallMinutePack::where('name', 'Micro')->firstOrFail();
        $p4 = $payments->submitPayment($this->shopA->id, 'minutes', [
            'minute_pack_id' => $pack->id, 'method' => 'bKash', 'from_number' => '01711111111', 'trx_id' => 'MIN'.uniqid(),
        ]);
        $payments->approvePayment($p4->id);

        // Adjust balance if caller asked for a specific test balance.
        $current = app(CallBalanceService::class)->minutes($this->shopA->id);
        if ($minutes < $current) {
            app(CallBalanceService::class)->debitMinutes($this->shopA->id, $current - $minutes);
        }

        $account = CallAccount::forBusiness($this->shopA->id);
        $account->update(['test_call_passed' => true]);

        return $account->fresh();
    }

    public function test_setup_gating_requires_all_five_steps_and_stays_unlocked_when_balance_reaches_zero(): void
    {
        $setup = app(SetupStateService::class);
        $this->assertFalse($setup->isComplete($this->shopA->id));
        $this->assertCount(1, $setup->sidebarChildren($this->ownerA, $this->shopA->id));
        $this->assertSame([], $setup->sidebarChildren($this->staff1, $this->shopA->id));

        $this->completeSetupForShopA(10);
        $this->assertTrue($setup->isComplete($this->shopA->id));
        $this->assertCount(6, $setup->sidebarChildren($this->ownerA, $this->shopA->id));
        $this->assertCount(4, $setup->sidebarChildren($this->staff1, $this->shopA->id));

        // Balance drops to 0: menus stay unlocked because ever_had_minutes is permanent!
        app(CallBalanceService::class)->debitMinutes($this->shopA->id, 10);
        $this->assertSame(0, app(CallBalanceService::class)->minutes($this->shopA->id));
        $this->assertTrue($setup->isComplete($this->shopA->id));
        $this->assertCount(6, $setup->sidebarChildren($this->ownerA, $this->shopA->id));
        $this->assertSame('no_balance', app(CallBlockReason::class)->forBusiness($this->shopA->id)['code']);
    }

    public function test_payment_approval_is_strictly_idempotent_and_duplicate_trx_is_blocked(): void
    {
        $this->completeSetupForShopA(100);
        $payments = app(CallPaymentService::class);
        $balance = app(CallBalanceService::class);

        $pack = CallMinutePack::where('name', 'Starter')->firstOrFail(); // 500
        $pay = $payments->submitPayment($this->shopA->id, 'minutes', [
            'minute_pack_id' => $pack->id,
            'method' => 'bKash',
            'from_number' => '০১৭১১-২২৩৩৪৪', // Bengali digits + dash normalized
            'trx_id' => 'IDEM998877',
        ]);
        $this->assertSame('01711223344', $pay->from_number);

        // Pending top-up blocks a second top-up.
        try {
            $payments->submitPayment($this->shopA->id, 'minutes', [
                'minute_pack_id' => $pack->id, 'method' => 'Nagad', 'from_number' => '01711223344', 'trx_id' => 'OTHER998877',
            ]);
            $this->fail('Expected pending top-up to block second submission');
        } catch (DomainException) {
        }

        // Approve TWICE: minutes must only be added ONCE (100 + 500 = 600, never 1100).
        $payments->approvePayment($pay->id);
        $payments->approvePayment($pay->id);
        $this->assertSame(600, $balance->minutes($this->shopA->id));

        // Reusing the same (method, trx_id) is rejected with an inline error on trx_id.
        try {
            $payments->submitPayment($this->shopA->id, 'minutes', [
                'minute_pack_id' => $pack->id, 'method' => 'bKash', 'from_number' => '01711223344', 'trx_id' => 'idem998877',
            ]);
            $this->fail('Duplicate TrxID must fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('trx_id', $e->errors());
        }
    }

    public function test_own_number_cannot_be_claimed_by_two_sellers_and_rejection_releases_it(): void
    {
        $payments = app(CallPaymentService::class);
        $small = CallPackage::where('key', 'small')->firstOrFail();

        // Unlock Step 2 for both shops.
        foreach ([[$this->shopA, 'PKGA1111'], [$this->shopB, 'PKGB2222']] as [$shop, $trx]) {
            $p = $payments->submitPayment($shop->id, 'package', [
                'package_id' => $small->id, 'method' => 'bKash', 'from_number' => '01711223344', 'trx_id' => $trx,
            ]);
            $payments->approvePayment($p->id);
        }

        $num = CallNumber::available()->firstOrFail();
        $reqA = $payments->submitPayment($this->shopA->id, 'number', [
            'number_id' => $num->id, 'method' => 'bKash', 'from_number' => '01711223344', 'trx_id' => 'NUMA1111',
        ]);
        $this->assertSame(CallNumber::REQUESTED, $num->fresh()->status);

        // Shop B tries to take the same number -> blocked!
        try {
            $payments->submitPayment($this->shopB->id, 'number', [
                'number_id' => $num->id, 'method' => 'Nagad', 'from_number' => '01811223344', 'trx_id' => 'NUMB2222',
            ]);
            $this->fail('Second seller must not claim an already requested number');
        } catch (DomainException) {
        }

        // Admin rejects Shop A's payment -> number returns to available so Shop B can request it.
        $payments->rejectPayment($reqA->id, 'Wrong TrxID');
        $this->assertSame(CallNumber::AVAILABLE, $num->fresh()->status);

        $reqB = $payments->submitPayment($this->shopB->id, 'number', [
            'number_id' => $num->id, 'method' => 'Nagad', 'from_number' => '01811223344', 'trx_id' => 'NUMB3333',
        ]);
        $payments->approvePayment($reqB->id);
        $this->assertSame(CallNumber::ASSIGNED, $num->fresh()->status);
        $this->assertSame($this->shopB->id, (int) $num->fresh()->business_id);
    }

    public function test_staff_limit_is_enforced_and_soft_delete_preserves_call_history(): void
    {
        $this->completeSetupForShopA(200); // Small package = limit 3, already has staff1 & staff2
        $staffSvc = app(CallStaffService::class);

        $s3 = $staffSvc->addStaff($this->shopA->id, $this->staff3->id, '01711000003', $this->ownerA);

        try {
            $staffSvc->addStaff($this->shopA->id, $this->staff4->id, '01711000004', $this->ownerA);
            $this->fail('4th staff must be blocked on a 3-staff package');
        } catch (DomainException) {
        }

        // Record an answered call by staff3, then remove staff3: report still preserves their call!
        app(OrderCallService::class)->recordCompletedCall([
            'business_id' => $this->shopA->id,
            'call_log_id' => 9001,
            'user_id' => $this->staff3->id,
            'direction' => 'out',
            'customer_name' => 'Buyer',
            'customer_phone' => '01799998888',
            'duration_seconds' => 45,
            'answered' => true,
        ]);

        $staffSvc->removeStaff($this->shopA->id, $s3->id, $this->ownerA);
        $report = app(CallReportService::class)->staffReport($this->shopA->id, $this->ownerA);
        $this->assertSame(1, $report['summary']['total_calls']);
        $this->assertSame('Nabila', $report['rows'][0]['staff_name']);
    }

    public function test_order_claim_three_tries_escalation_late_math_and_minute_deduction(): void
    {
        $account = $this->completeSetupForShopA(3); // 3 minutes total balance
        $orders = app(OrderCallService::class);
        $reports = app(CallReportService::class);
        $balance = app(CallBalanceService::class);

        $order = $this->makeOrder($this->shopA->id, '#OB501', 45); // 45 min old (> default 30 late_minutes)

        // Late before any call; raising late_minutes to 60 flips late -> false!
        $this->assertTrue($orders->orderInfo($account, $order, null)['late']);
        $account->update(['late_minutes' => 60]);
        $this->assertFalse($orders->orderInfo($account->fresh(), $order, null)['late']);
        $account->update(['late_minutes' => 30]);

        // Staff 1 claims the order; Staff 2 cannot claim it!
        $claimed = $orders->claimOrder($this->shopA->id, $order->id, $this->staff1);
        $this->assertSame($this->staff1->id, (int) $claimed->claimed_by_user_id);
        $this->assertGreaterThanOrEqual(44, (int) $claimed->first_call_delay_minutes);

        try {
            $orders->claimOrder($this->shopA->id, $order->id, $this->staff2);
            $this->fail('Second staff must not take a claimed order');
        } catch (DomainException) {
        }

        // 3 unanswered tries -> escalates to 'owner', releases claim, hidden from staff, counted as no_answer (not fault).
        for ($i = 1; $i <= 3; $i++) {
            $orders->recordCompletedCall([
                'business_id' => $this->shopA->id,
                'call_log_id' => 9100 + $i,
                'user_id' => $this->staff1->id,
                'order_id' => $order->id,
                'direction' => 'out',
                'duration_seconds' => 0,
                'answered' => false,
            ]);
        }

        $escalated = $claimed->fresh();
        $this->assertSame('owner', $escalated->state);
        $this->assertNull($escalated->claimed_by_user_id);
        $this->assertCount(0, $reports->orderCallRows($this->shopA->id, $this->staff1));
        $this->assertCount(1, $reports->orderCallRows($this->shopA->id, $this->ownerA));

        // Balance is still 3 (no_answer costs 0). Now test ceil(sec/60) & non-negative clamp!
        $this->assertSame(3, $balance->minutes($this->shopA->id));

        // 61 seconds = ceil(61/60) = 2 minutes charged -> 1 minute remaining.
        $ev1 = $orders->recordCompletedCall([
            'business_id' => $this->shopA->id,
            'call_log_id' => 9201,
            'user_id' => $this->ownerA->id,
            'order_id' => $order->id,
            'direction' => 'out',
            'duration_seconds' => 61,
            'answered' => true,
        ]);
        // Re-delivering the exact same call_log_id charges nothing twice.
        $orders->recordCompletedCall([
            'business_id' => $this->shopA->id,
            'call_log_id' => 9201,
            'user_id' => $this->ownerA->id,
            'order_id' => $order->id,
            'direction' => 'out',
            'duration_seconds' => 61,
            'answered' => true,
        ]);
        $this->assertSame(2, $ev1->minutes_charged);
        $this->assertSame(1, $balance->minutes($this->shopA->id));

        // 240 seconds (4 min) when only 1 min remains -> charges 1, balance clamped at 0 (never negative!).
        $ev2 = $orders->recordCompletedCall([
            'business_id' => $this->shopA->id,
            'call_log_id' => 9202,
            'user_id' => $this->ownerA->id,
            'direction' => 'out',
            'customer_phone' => '01812345678',
            'duration_seconds' => 240,
            'answered' => true,
        ]);
        $this->assertSame(1, $ev2->minutes_charged);
        $this->assertSame(0, $balance->minutes($this->shopA->id));

        // Incoming missed call lands in missed_callbacks; 'later' keeps it, 'done' removes it.
        $orders->recordCompletedCall([
            'business_id' => $this->shopA->id,
            'call_log_id' => 9301,
            'direction' => 'in',
            'customer_name' => 'Missed Caller',
            'customer_phone' => '01911223344',
            'duration_seconds' => 0,
            'answered' => false,
        ]);
        $cb = MissedCallback::where('business_id', $this->shopA->id)->whereNull('result')->firstOrFail();
        $orders->recordMissedCallbackResult($this->shopA->id, $cb->id, 'later');
        $this->assertSame(2, $cb->fresh()->tries);
        $this->assertNull($cb->fresh()->result);

        $orders->recordMissedCallbackResult($this->shopA->id, $cb->id, 'done');
        $this->assertSame('done', $cb->fresh()->result);
        $this->assertCount(0, $reports->missedCallbackRows($this->shopA->id));
    }

    public function test_fee_overdue_blocks_calls_and_staff_report_is_strictly_self_scoped(): void
    {
        $account = $this->completeSetupForShopA(100);
        $account->update(['fee_overdue' => true]);
        $this->assertSame('fee_overdue', app(CallBlockReason::class)->forBusiness($this->shopA->id)['code']);

        $orders = app(OrderCallService::class);
        $orders->recordCompletedCall([
            'business_id' => $this->shopA->id, 'call_log_id' => 9401, 'user_id' => $this->staff1->id,
            'direction' => 'out', 'customer_phone' => '01711112222', 'duration_seconds' => 30, 'answered' => true,
        ]);
        $orders->recordCompletedCall([
            'business_id' => $this->shopA->id, 'call_log_id' => 9402, 'user_id' => $this->staff2->id,
            'direction' => 'out', 'customer_phone' => '01711113333', 'duration_seconds' => 30, 'answered' => true,
        ]);

        // Staff 1 sees only their 1 call; Owner sees all 2 calls; Shop B sees 0 calls.
        $repStaff1 = app(CallReportService::class)->staffReport($this->shopA->id, $this->staff1);
        $repOwnerA = app(CallReportService::class)->staffReport($this->shopA->id, $this->ownerA);
        $repOwnerB = app(CallReportService::class)->staffReport($this->shopB->id, $this->ownerB);

        $this->assertSame(1, $repStaff1['summary']['total_calls']);
        $this->assertSame(2, $repOwnerA['summary']['total_calls']);
        $this->assertNull($repOwnerB['summary']);
        $this->assertSame(2, CallEvidence::where('business_id', $this->shopA->id)->count());
    }
}
