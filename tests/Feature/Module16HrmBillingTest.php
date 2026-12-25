<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\PointPack;
use App\Models\SellerPayment;
use App\Models\SellerPaymentClaim;
use App\Models\Storefront;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\SettingsService;
use App\Services\TokenService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Module16HrmBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', '2026-12-21 10:00', 'Asia/Dhaka'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Business, User} */
    private function makeShop(string $status = 'approved', int $balance = 200): array
    {
        $biz = Business::create([
            'name' => 'Test Shop '.uniqid(),
            'public_id' => 'sh_'.uniqid(),
            'status' => $status,
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => $balance,
            'first_purchase_at' => now(),
        ]);
        Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => 'shop-'.uniqid(),
            'status' => 'published',
        ]);
        $owner = User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => true,
            'role' => 'admin',
            'name' => 'Shop Owner',
        ]);

        return [$biz, $owner];
    }

    private function makePlatformAdmin(): User
    {
        return User::factory()->create([
            'business_id' => null,
            'is_platform_admin' => true,
            'role' => 'admin',
            'name' => 'Platform Admin',
        ]);
    }

    public function test_finance_overview_with_include_platform_bills_sums_paid_at_and_amount(): void
    {
        [$biz] = $this->makeShop();
        app(SettingsService::class)->set("finance.{$biz->id}.include_platform_bills", '1');
        SellerPayment::create([
            'business_id' => $biz->id,
            'amount' => 1500.00,
            'method' => 'bKash',
            'note' => 'Growth pack purchase',
            'paid_at' => now('Asia/Dhaka'),
        ]);

        $now = now('Asia/Dhaka');
        $figures = app(FinanceService::class)->figures($biz->id, $now->copy()->startOfDay(), $now->copy()->endOfDay());

        $this->assertSame(1500.0, (float) $figures['platformBills']);
        $this->assertGreaterThanOrEqual(1500.0, (float) $figures['expense']);
    }

    public function test_dashboard_carries_points_per_order_and_yearly_wallet_expiry(): void
    {
        [$biz, $owner] = $this->makeShop('approved', 0);
        $walletPack = PointPack::create([
            'name' => 'Yearly Gold',
            'price_bdt' => 5000,
            'credits' => 3000,
            'validity_type' => 'yearly_wallet',
            'validity_days' => 365,
            'is_active' => true,
        ]);
        app(SettingsService::class)->set('pricing.points_per_order', 2);
        app(TokenService::class)->purchase($biz->id, $walletPack->id, null, 'bKash', null, null);

        $this->actingAs($owner)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('billing.points_per_order', 2)
                ->where('billing.cycle_end', null)
                ->where('billing.wallet_expires_at', fn ($val) => is_string($val) && $val !== ''));
    }

    public function test_billing_exposes_custom_features_balances_overview_and_accepts_bank_claim(): void
    {
        [$biz, $owner] = $this->makeShop('approved', 250);
        $pack = PointPack::create([
            'name' => 'Growth Pro',
            'price_bdt' => 2500,
            'credits' => 2000,
            'validity_type' => 'monthly',
            'features' => ['call_center'],
            'custom_features' => "Priority Courier Support\nDedicated Manager",
            'is_active' => true,
        ]);
        app(\App\Services\Sms\SmsWalletService::class)->credit($biz->id, 12345, 'Test SMS topup', $owner);

        $this->actingAs($owner)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->where('rejectedApproval', false)
                ->where('packs', function ($packs) use ($pack) {
                    $found = collect($packs)->firstWhere('id', $pack->id);
                    return $found && $found['custom_features'] === ['Priority Courier Support', 'Dedicated Manager'];
                })
                ->where('balancesOverview.sms_bdt', 123.45)
                ->where('balancesOverview.call_center_enabled', false));

        $this->actingAs($owner)->post('/billing/claims', ['pack_id' => $pack->id])->assertRedirect();
        $claim = SellerPaymentClaim::where('business_id', $biz->id)->sole();

        $this->actingAs($owner)->post("/billing/claims/{$claim->id}/submit", [
            'method' => 'bank',
            'sender_number' => '01711223344',
            'trx_id' => 'BNK987654',
        ])->assertRedirect();

        $claim->refresh();
        $this->assertSame('Bank', $claim->method);
        $this->assertSame(SellerPaymentClaim::PENDING_REVIEW, $claim->status);
    }

    public function test_billing_shows_rejected_approval_when_business_is_rejected(): void
    {
        [$biz, $owner] = $this->makeShop('rejected', 0);

        $this->actingAs($owner)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Index')
                ->where('pendingApproval', false)
                ->where('rejectedApproval', true));
    }

    public function test_admin_direct_pack_subscribe_supersedes_open_pack_claim(): void
    {
        [$biz, $owner] = $this->makeShop('approved', 50);
        $admin = $this->makePlatformAdmin();
        $pack = PointPack::create([
            'name' => 'Starter',
            'price_bdt' => 1000,
            'credits' => 1000,
            'validity_type' => 'monthly',
            'is_active' => true,
        ]);

        $this->actingAs($owner)->post('/billing/claims', ['pack_id' => $pack->id])->assertRedirect();
        $claim = SellerPaymentClaim::where('business_id', $biz->id)->sole();
        $this->assertSame(SellerPaymentClaim::PENDING_PAYMENT, $claim->status);

        $this->actingAs($admin)->post("/admin/sellers/{$biz->id}/subscribe", [
            'package_id' => $pack->id,
            'amount' => 1000,
            'method' => 'bKash',
            'note' => 'Direct confirmation',
        ])->assertRedirect();

        $claim->refresh();
        $this->assertSame(SellerPaymentClaim::APPROVED, $claim->status);
        $this->assertSame('Settled via admin direct pack purchase', $claim->admin_note);

        // Open claim is gone on Billing page, so no second payment prompt remains
        $this->actingAs($owner)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('openClaim', null));
    }

    public function test_register_page_carries_custom_features_and_feature_labels(): void
    {
        $pack = PointPack::create([
            'name' => 'Enterprise Plus',
            'price_bdt' => 5000,
            'credits' => 5000,
            'validity_type' => 'monthly',
            'features' => ['call_center'],
            'custom_features' => "Dedicated Server\nPriority Support",
            'is_active' => true,
        ]);

        $this->get("/register?pack={$pack->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Register')
                ->where('pack.feature_labels', ['PBX Call Center'])
                ->where('pack.custom_features', ['Dedicated Server', 'Priority Support'])
                ->where('packs', function ($packs) use ($pack) {
                    $found = collect($packs)->firstWhere('id', $pack->id);
                    return $found
                        && $found['feature_labels'] === ['PBX Call Center']
                        && $found['custom_features'] === ['Dedicated Server', 'Priority Support'];
                }));
    }

    public function test_hrm_export_csv_has_utf8_bom_and_formula_injection_protection(): void
    {
        [$biz, $owner] = $this->makeShop();
        User::factory()->create([
            'business_id' => $biz->id,
            'is_owner' => false,
            'role' => 'staff',
            'staff_active' => true,
            'name' => '=SUM(A1:A2)',
        ]);

        $res = $this->actingAs($owner)->get('/hrm/attendance/export?month=2026-12');
        $res->assertOk();
        $content = $res->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString("'=SUM(A1:A2)", $content);
    }

    public function test_all_hrm_and_billing_routes_render_for_owner_and_view_as_admin(): void
    {
        [$biz, $owner] = $this->makeShop();
        $admin = $this->makePlatformAdmin();
        $pack = PointPack::create([
            'name' => 'Starter 2',
            'price_bdt' => 1000,
            'credits' => 1000,
            'validity_type' => 'monthly',
            'is_active' => true,
        ]);
        app(SettingsService::class)->set("hr.{$biz->id}.payroll_enabled", true);

        foreach ([$owner] as $actor) {
            $this->actingAs($actor)->get('/hrm')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Dashboard'));
            $this->actingAs($actor)->get('/hrm/attendance')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Attendance')->where('tab', 'today'));
            $this->actingAs($actor)->get('/hrm/attendance?tab=report')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Attendance')->where('tab', 'report'));
            $this->actingAs($actor)->get('/hrm/attendance?tab=shifts')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Attendance')->where('tab', 'shifts'));
            $this->actingAs($actor)->get('/hrm/departments')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Departments'));
            $this->actingAs($actor)->get('/hrm/payroll')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Payroll')->where('payroll_enabled', true));
            $this->actingAs($actor)->get('/hrm/settings')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Settings'));
            $this->actingAs($actor)->get('/billing')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Billing/Index'));
        }

        // View-as admin
        $viewAsSession = [
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ];
        $this->actingAs($admin)->withSession($viewAsSession)
            ->get('/hrm')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Dashboard'));
        $this->actingAs($admin)->withSession($viewAsSession)
            ->get('/hrm/payroll')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Hrm/Payroll'));
        $this->actingAs($admin)->withSession($viewAsSession)
            ->get('/billing')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Billing/Index'));

        // PaySimulation page when pending payment claim exists
        $this->actingAs($owner)->post('/billing/claims', ['pack_id' => $pack->id])->assertRedirect();
        $claim = SellerPaymentClaim::where('business_id', $biz->id)->sole();
        $this->actingAs($owner)->get("/billing/pay/{$claim->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Billing/PaySimulation'));
    }
}
