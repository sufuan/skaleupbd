<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\TokenLedger;
use App\Services\PaymentClaimService;
use App\Services\TokenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use App\Support\DhakaTime;

/**
 * M19 — the seller's Points & Billing page: balance, active pack,
 * usage ledger, how to pay, and the self-serve purchase flow (pick a
 * pack → pay offline → submit the payment → admin confirms → points).
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly PaymentClaimService $claims,
    ) {}

    private function claimView(SellerPaymentClaim $c): array
    {
        return [
            'id' => $c->id,
            'pack_id' => (int) $c->pack_id,
            'pack_name' => $c->pack_name,
            'pack_credits' => (int) $c->pack_credits,
            'validity_type' => $c->validity_type,
            'validity_days' => $c->validity_days ? (int) $c->validity_days : ($c->validity_type === 'yearly_wallet' ? 365 : 30),
            'amount_bdt' => (float) $c->amount_bdt,
            'onboarding_fee_bdt' => (float) $c->onboarding_fee_bdt,
            'total_bdt' => (float) $c->total_bdt,
            'status' => $c->status,
            'method' => $c->method,
            'sender_number' => $c->sender_number,
            'trx_id' => $c->trx_id,
            'admin_note' => $c->admin_note,
            'when' => DhakaTime::fmt($c->created_at, 'd M Y, h:i A'),
            'decided_at' => DhakaTime::fmt($c->decided_at, 'd M Y, h:i A'),
        ];
    }

    /** Shop in scope: own shop, or the viewed shop for a platform admin in view-as (full power). 0 = none. */
    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /** Audit a claim a platform admin acted on inside view-as; points still move only on claim approval. */
    private function auditViewAs(Request $request, int $biz, string $action, ?int $claimId = null): void
    {
        if (\App\Support\ShopContext::isViewMode($request)) {
            \App\Models\PlatformViewLog::record((int) $request->user()->id, $biz, $action, $request, ['claim_id' => $claimId]);
        }
    }

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $biz = $this->biz($request);
        if ($user?->isPlatformAdmin() && $biz === 0) {
            // No shop in scope: the admin's billing home is the claims queue.
            return redirect('/admin/claims');
        }
        abort_unless($user && $biz > 0, 403);
        $wallet = $this->tokens->ensureWallet($biz);

        $ledger = TokenLedger::where('business_id', $biz)->latest('id')->paginate(25);
        $orderInvoices = Order::where('business_id', $biz)
            ->whereIn('id', $ledger->getCollection()->pluck('order_id')->filter()->unique()->all())
            ->pluck('invoice_no', 'id');

        $openClaim = $this->claims->openClaim($biz);
        // The card lists the latest 5 decided claims; the true count
        // rides along so the page can say when it is partial (Hunt Z2-5).
        $pastClaimsTotal = SellerPaymentClaim::where('business_id', $biz)
            ->whereIn('status', [SellerPaymentClaim::APPROVED, SellerPaymentClaim::REJECTED])
            ->count();
        $pastClaims = SellerPaymentClaim::where('business_id', $biz)
            ->whereIn('status', [SellerPaymentClaim::APPROVED, SellerPaymentClaim::REJECTED])
            ->latest('id')->limit(5)->get();

        $preselected = null;
        $packParam = $request->query('pack');
        if ($packParam && is_numeric($packParam)) {
            $found = PointPack::where('id', (int) $packParam)->where('is_active', true)->first();
            $preselected = $found?->id;
        }

        $bizRow = Business::find($biz);
        $activePackRow = $wallet->pack_id ? PointPack::find($wallet->pack_id) : null;
        $hasCallCenter = app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center');
        $smsPaisa = 0;
        try {
            $smsPaisa = app(\App\Services\Sms\SmsWalletService::class)->availablePaisa($biz);
        } catch (\Throwable) {
            $smsPaisa = 0;
        }
        $callBalanceTaka = 0.0;
        $callMinutes = 0;
        try {
            $callBalanceTaka = round((float) app(\App\Services\Pbx\PbxSettings::class)->balance($biz), 2);
            $callMinutes = app(\App\Services\CallCenter\CallBalanceService::class)->minutes($biz);
        } catch (\Throwable) {
            $callBalanceTaka = 0.0;
            $callMinutes = 0;
        }

        return Inertia::render('Billing/Index', [
            'balance' => (int) $wallet->balance,
            'pointsPerOrder' => $this->tokens->pointsPerOrder(),
            'threshold' => $this->tokens->lowThreshold(),
            'blocked' => $this->tokens->blocked($biz),
            'low' => $this->tokens->isLow($biz),
            // A shop still waiting for platform approval (or rejected) is blocked by
            // its status, not by points - the page must say so instead
            // of blaming a finished balance it never had.
            'pendingApproval' => $bizRow?->status === 'pending',
            'rejectedApproval' => $bizRow?->status === 'rejected',
            'pack' => $wallet->pack_id ? [
                'id' => (int) $wallet->pack_id, // the design's Current tag compares pack.id
                'name' => $wallet->packName(),
                'feature_labels' => collect(app(\App\Services\PlanFeatureService::class)->featuresForBusiness($biz))
                    ->map(fn ($f) => \App\Models\PointPack::FEATURE_CATALOG[$f] ?? $f)->all(),
                'custom_features' => $activePackRow ? $activePackRow->customFeatureLines() : [],
                'validity_type' => $wallet->pack_snapshot['validity_type'] ?? null,
                'validity_days' => $wallet->pack_snapshot['validity_days'] ?? null,
                'cycle_start' => DhakaTime::fmt($wallet->cycle_start, 'd M Y'),
                'cycle_end' => DhakaTime::fmt($wallet->cycle_end, 'd M Y'),
                'wallet_expires_at' => DhakaTime::fmt($wallet->wallet_expires_at, 'd M Y'),
            ] : null,
            'packs' => PointPack::where('is_active', true)->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($p) => [
                    'id' => $p->id, 'name' => $p->name, 'price_bdt' => (float) $p->price_bdt,
                    'credits' => (int) $p->credits, 'validity_type' => $p->validity_type,
                    'validity_days' => $p->effectiveValidityDays(),
                    'rate' => round($p->rate(), 2), 'feature_labels' => $p->featureLabels(),
                    'custom_features' => $p->customFeatureLines(),
                ])->all(),
            'balancesOverview' => [
                'sms_bdt' => round($smsPaisa / 100, 2),
                'call_center_enabled' => $hasCallCenter,
                'call_balance_bdt' => $callBalanceTaka,
                'call_minutes' => $callMinutes,
            ],
            'onboardingFee' => $this->tokens->onboardingFee(),
            'firstPurchase' => $wallet->first_purchase_at !== null,
            'paymentInstructions' => $this->tokens->paymentInstructions(),
            // The PLATFORM's own payment numbers (Settings → Payment
            // Gateway, platform scope) — how this seller pays US.
            'platformPayment' => app(\App\Services\PaymentGatewayService::class)->enabledNumbers(null),
            'openClaim' => $openClaim ? $this->claimView($openClaim) : null,
            'pastClaims' => $pastClaims->map(fn ($c) => $this->claimView($c))->all(),
            'pastClaimsTotal' => $pastClaimsTotal,
            'preselectedPackId' => $preselected,
            'ledger' => [
                'data' => $ledger->getCollection()->map(fn ($r) => [
                    'id' => $r->id, 'kind' => $r->kind, 'amount' => (int) $r->amount,
                    'balance_after' => (int) $r->balance_after, 'note' => $r->note,
                    'invoice' => $r->order_id ? ($orderInvoices[$r->order_id] ?? null) : null,
                    'when' => DhakaTime::fmt($r->created_at, 'd M Y, h:i A'),
                ])->all(),
                'current_page' => $ledger->currentPage(),
                'last_page' => $ledger->lastPage(),
                'total' => $ledger->total(),
            ],
        ]);
    }

    /** Start a pack purchase: creates the pending payment claim. */
    public function storeClaim(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless($request->user() && $biz > 0, 403);
        $data = $request->validate([
            'pack_id' => ['required', 'exists:point_packs,id'],
        ]);
        $pack = PointPack::findOrFail((int) $data['pack_id']);
        try {
            $claim = $this->claims->createClaim($biz, $pack);
            $this->auditViewAs($request, $biz, 'billing.claim_created', $claim->id);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment request created - pay the total below and submit your payment details.'));
    }

    /**
     * Production-style payment simulation (owner order 2026-12-07):
     * until a real gateway is connected, "Pay Now" walks the seller
     * through a bKash-merchant-style checkout for the claim total.
     * Completing it submits the claim exactly like the manual form
     * (method bKash, the entered wallet number, a generated TrxID),
     * so the claim lands in the admin approval queue unchanged.
     */
    public function payPage(Request $request, SellerPaymentClaim $claim): Response|RedirectResponse
    {
        $user = $request->user();
        $biz = $this->biz($request);
        abort_unless($user && $biz > 0, 403);
        abort_unless((int) $claim->business_id === $biz, 404);
        if ($claim->status !== SellerPaymentClaim::PENDING_PAYMENT) {
            return redirect('/billing')->with('error', __('This payment is no longer waiting for payment.'));
        }

        return Inertia::render('Billing/PaySimulation', [
            'claim' => $this->claimView($claim),
            'shopName' => Business::find($biz)?->name,
        ]);
    }

    public function payComplete(Request $request, SellerPaymentClaim $claim): RedirectResponse
    {
        $user = $request->user();
        $biz = $this->biz($request);
        abort_unless($user && $biz > 0, 403);
        abort_unless((int) $claim->business_id === $biz, 404);
        $data = $request->validate([
            'wallet_number' => ['required', 'regex:/^01[3-9]\d{8}$/'],
        ], [
            'wallet_number.regex' => __('Enter a valid Bangladeshi mobile number (01XXXXXXXXX).'),
        ]);
        $trxId = 'SIM'.strtoupper(\Illuminate\Support\Str::random(7));
        try {
            $this->claims->submitPayment($claim, 'bKash', $data['wallet_number'], $trxId);
            $this->auditViewAs($request, $biz, 'billing.claim_paid', $claim->id);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect('/billing')->with('success', __('Payment successful - your points will appear as soon as the admin confirms. TrxID: '.$trxId));
    }

    /** Submit the offline payment details for the open claim. */
    public function submitClaim(Request $request, SellerPaymentClaim $claim): RedirectResponse
    {
        $user = $request->user();
        $biz = $this->biz($request);
        abort_unless($user && $biz > 0, 403);
        abort_unless((int) $claim->business_id === $biz, 404);
        $data = $request->validate([
            // The design's options come from platformPayment, whose
            // method keys are bkash/nagad/rocket - 'in:bKash,Nagad'
            // refused every manual claim once platform numbers were
            // set, and Rocket always.
            'method' => ['required', 'string', \Illuminate\Validation\Rule::in(['bKash', 'Nagad', 'Rocket', 'Bank', 'bkash', 'nagad', 'rocket', 'bank'])],
            'sender_number' => ['required', 'string', 'max:30'],
            'trx_id' => ['required', 'string', 'max:60'],
        ]);
        try {
            $method = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'bank' => 'Bank'][strtolower($data['method'])] ?? $data['method'];
            $this->claims->submitPayment($claim, $method, $data['sender_number'], $data['trx_id']);
            $this->auditViewAs($request, $biz, 'billing.claim_submitted', $claim->id);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment submitted - we will confirm it shortly.'));
    }
}
