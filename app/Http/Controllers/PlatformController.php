<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Package;
use App\Models\SellerPayment;
use App\Models\SellerSubscription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use App\Support\DhakaTime;

/**
 * Platform (Super Admin) — the sellers are the shops that buy SkaleUp's
 * service. Packages, subscriptions, payments received from sellers, and a
 * per-seller drill-down into the seller's own shop and customers.
 */
class PlatformController extends Controller
{
    public function __construct()
    {
        abort_unless((bool) (auth()->user()?->is_platform_admin), 403);
    }

    /** Point Packs live inside Settings (Seller Packages group); this route is the platform menu's way in. The constructor guard above makes it platform-only, like every other /admin page. */
    public function packages(): RedirectResponse
    {
        return redirect('/settings?group=packages');
    }

    /** The platform aggregates live in PlatformHomeService (ধাপ ৩) so /admin and the /dashboard platform face share one definition. */
    private function sellerRow(Business $b): array
    {
        return app(\App\Services\PlatformHomeService::class)->sellerRow($b);
    }

    public function dashboard(): Response
    {
        return Inertia::render('Platform/Dashboard', app(\App\Services\PlatformHomeService::class)->dashboardData());
    }

    public function sellers(Request $request): Response
    {
        // The redesign page counts its buckets and filters search +
        // tab client-side over the WHOLE list (finalStepModules), so
        // the server must not shrink it first: a server-side q made
        // the KPI cards recount the search result, and missed every
        // shop whose phone lives in a setting, or matched by email,
        // public id or pack. q / approval ride back as the page state.
        $sellers = Business::where('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP)->orderBy('name')
            ->get()->map(fn ($b) => $this->sellerRow($b));

        return Inertia::render('Platform/Sellers', [
            'sellers' => $sellers->all(),
            'q' => trim((string) $request->query('q', '')),
            'approval' => trim((string) $request->query('approval', '')) ?: null,
            'pendingApprovals' => $sellers->where('approval_status', 'pending')->count(),
        ]);
    }

    /** Refuse mutations/views targeting the platform admin's own internal workspace. */
    private function guardSellerBusiness(Business $business): void
    {
        abort_if(\App\Support\ShopContext::isAdminShop((int) $business->id), 404);
    }

    /** Approve a pending (or rejected) seller shop: full access opens. */
    public function approveSeller(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        // FIRST approval only: a shop approved before, suspended and
        // restored must not have a claim opened in between settled for
        // free - restore is not a payment approval. The decision log
        // is the record (reject clears approved_at); a shop rejected
        // before ever being approved still gets its one-click credit.
        $firstApproval = $business->status !== 'approved'
            && ! \App\Models\SellerDecisionLog::where('business_id', $business->id)
                ->where('action', 'approved')->exists();
        $business->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'status_note' => null,
        ]);
        // Audit trail (Hunt Y4 F10): the decision itself is history -
        // who decided and when stays on record even if the shop is
        // rejected and approved again later.
        \App\Models\SellerDecisionLog::record($business->id, $request->user()->id, 'approved');

        // Owner's one-click rule (2026-12-09): the FIRST account
        // approval also settles the registration pack claim, so the
        // pack's points land in the same click - no second approval.
        // Upgrades keep the separate claim approval path.
        if ($firstApproval) {
            try {
                $settled = app(\App\Services\PaymentClaimService::class)
                    ->settleFirstClaimOnApproval($business, $request->user()->id);
                if ($settled) {
                    return back()->with('success', __('Seller approved - :points points from the :pack pack have been added to their account.', [
                        'points' => number_format((int) $settled->pack_credits),
                        'pack' => $settled->pack_name,
                    ]));
                }
            } catch (\DomainException $e) {
                return back()->with('error', __('Seller approved, but the pack points could not be added: ').$e->getMessage());
            }
        }

        return back()->with('success', __('Seller approved. Their full dashboard is now open.'));
    }

    /** Reject a seller shop; the note is shown to the seller. */
    public function rejectSeller(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        $data = $request->validate([
            'status_note' => ['required', 'string', 'max:500'],
        ]);
        $business->update([
            'status' => 'rejected',
            'status_note' => $data['status_note'],
            'approved_by' => null,
            'approved_at' => null,
        ]);
        // Audit trail (Hunt Y4 F10): the rejection's actor, time and
        // note live in the log, not only on the business row - a later
        // re-approval clears status_note but never this history.
        \App\Models\SellerDecisionLog::record($business->id, $request->user()->id, 'rejected', $data['status_note']);

        return back()->with('success', __('Seller rejected. They will see your note on their status page.'));
    }

    public function sellerShow(Business $business): Response
    {
        $this->guardSellerBusiness($business);
        $row = $this->sellerRow($business);
        $customerRows = Customer::where('business_id', $business->id)
            ->withSum(['orders as lifetime_value_live' => fn ($x) => $x->where('status', 'Delivered')], 'grand_total')
            ->orderByDesc('lifetime_value_live')->limit(50)->get();
        $custIds = $customerRows->pluck('id')->all();
        $custStats = $custIds !== []
            ? Order::where('business_id', $business->id)
                ->whereIn('customer_id', $custIds)
                ->selectRaw("customer_id, COUNT(*) as total_orders, SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) as delivered_orders, SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END) as delivered_sum, MAX(created_at) as last_order_at")
                ->groupBy('customer_id')
                ->get()
                ->keyBy('customer_id')
            : collect();
        $customers = $customerRows->map(function ($c) use ($custStats) {
            $st = $custStats->get($c->id);

            return [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'address' => $c->address,
                'orders' => (int) ($st->total_orders ?? 0),
                'delivered' => (int) ($st->delivered_orders ?? 0),
                'spent' => (float) ($st->delivered_sum ?? 0),
                'last_order' => DhakaTime::fmt($st->last_order_at ?? null, 'd M Y'),
            ];
        })->all();

        return Inertia::render('Platform/SellerDetail', [
            'seller' => $row,
            // M19: the "Package history" is the points purchase history —
            // pack purchases and the one-time onboarding fee (plus their
            // refunds), read from the SellerPayment money records.
            'purchaseHistory' => SellerPayment::where('business_id', $business->id)
                ->where(fn ($q) => $q->where('note', 'like', '%pack purchase%')
                    ->orWhere('note', 'like', 'Onboarding fee%')
                    ->orWhere('note', 'like', 'Refund — %'))
                ->latest('paid_at')->latest('id')->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'label' => $this->purchaseLabel($p),
                    'amount' => (float) $p->amount,
                    'method' => $p->method,
                    'when' => DhakaTime::fmt($p->paid_at, 'd M Y, h:i A'),
                ])->all(),
            'payments' => SellerPayment::where('business_id', $business->id)->latest('paid_at')->get()
                ->map(fn ($p) => ['id' => $p->id, 'amount' => (float) $p->amount, 'method' => $p->method, 'note' => $p->note, 'when' => DhakaTime::fmt($p->paid_at, 'd M Y, h:i A')])->all(),
            'packages' => \App\Models\PointPack::where('is_active', true)->orderBy('sort')->get()
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'price' => (float) $p->price_bdt, 'credits' => (int) $p->credits, 'validity_type' => $p->validity_type, 'validity_days' => $p->effectiveValidityDays()])->all(),
            'wallet' => (function () use ($business) {
                $w = \App\Models\BusinessWallet::where('business_id', $business->id)->first();
                if (! $w) {
                    return null;
                }

                return [
                    'balance' => (int) $w->balance, 'pack' => $w->packName(),
                    'cycle_end' => $w->cycle_end?->format('d M Y'), 'wallet_expires_at' => $w->wallet_expires_at?->format('d M Y'),
                    'first_purchase_at' => $w->first_purchase_at?->format('d M Y'),
                    'refunded_at' => $w->refunded_at?->format('d M Y'),
                    'refund_eligible' => app(\App\Services\TokenService::class)->refundEligible($business->id),
                ];
            })(),
            'tokenLedger' => (function () use ($business) {
                $rows = \App\Models\TokenLedger::where('business_id', $business->id)->latest('id')->limit(15)->get();
                // The design prints "Order <invoice>" for a deduction.
                $invoices = Order::where('business_id', $business->id)
                    ->whereIn('id', $rows->pluck('order_id')->filter()->unique()->all())
                    ->pluck('invoice_no', 'id');

                return $rows->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'amount' => (int) $r->amount, 'balance_after' => (int) $r->balance_after,
                    'note' => $r->note, 'invoice' => $r->order_id ? ($invoices[$r->order_id] ?? null) : null,
                    'when' => DhakaTime::fmt($r->created_at, 'd M Y, h:i A')])->all();
            })(),
            'claims' => (function () use ($business) {
                $bal = (int) (\App\Models\BusinessWallet::where('business_id', $business->id)->value('balance') ?? 0);
                $balMap = [(int) $business->id => $bal];

                return \App\Models\SellerPaymentClaim::with('business')
                    ->where('business_id', $business->id)
                    ->latest('id')->limit(10)->get()
                    ->map(fn ($c) => $this->claimRow($c, $balMap))->all();
            })(),
            'customers' => $customers,
        ]);
    }

    /** Display label for one purchase-history money row. */
    private function purchaseLabel(SellerPayment $p): string
    {
        $note = trim((string) $p->note);
        if (preg_match('/^(.+?)\s+pack purchase$/', $note, $m)) {
            return $m[1].' pack';
        }

        return $note !== '' ? $note : 'Pack purchase';
    }

    /** Record a point-pack purchase for a seller (M19 v1: paid offline). */
    public function subscribe(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        $data = $request->validate([
            'package_id' => ['required', 'exists:point_packs,id'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'method' => ['required', 'string', 'in:bKash,Nagad,Rocket,Bank,Bank Transfer,Cash,Manual'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        try {
            app(\App\Services\TokenService::class)->purchase(
                $business->id, (int) $data['package_id'], $data['amount'] ?? null,
                $data['method'], $data['note'] ?? null, $request->user()?->id,
            );
            // Supersede any open registration/pack claim so a later claim approval can never double-credit.
            \App\Models\SellerPaymentClaim::where('business_id', $business->id)
                ->where('kind', \App\Models\SellerPaymentClaim::KIND_PACK)
                ->whereIn('status', [\App\Models\SellerPaymentClaim::PENDING_PAYMENT, \App\Models\SellerPaymentClaim::PENDING_REVIEW])
                ->update([
                    'status' => \App\Models\SellerPaymentClaim::APPROVED,
                    'decided_by' => $request->user()?->id,
                    'decided_at' => now(),
                    'admin_note' => 'Settled via admin direct pack purchase',
                ]);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Purchase recorded - points credited'));
    }

    /** The 7-day refund of a seller's first purchase (M19, once only). */
    public function refundFirstPurchase(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        try {
            app(\App\Services\TokenService::class)->refundFirstPurchase($business->id, $request->user()?->id);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Refund done - points removed'));
    }

    // ---------- M19 purchase flow: seller payment claims ----------

    private function claimRow(\App\Models\SellerPaymentClaim $c, ?array $walletBalances = null): array
    {
        $bizId = (int) $c->business_id;
        $balance = $walletBalances !== null
            ? (int) ($walletBalances[$bizId] ?? 0)
            : (int) (\App\Models\BusinessWallet::where('business_id', $bizId)->value('balance') ?? 0);

        return [
            'id' => $c->id,
            'business_id' => $bizId,
            'shop' => $c->business?->name,
            'kind' => $c->kind ?? 'pack',
            'call_minutes' => (int) ($c->call_minutes ?? 0),
            'pack_name' => $c->pack_name,
            'pack_credits' => (int) $c->pack_credits,
            'validity_type' => $c->validity_type,
            'validity_days' => $c->validity_days ? (int) $c->validity_days : ($c->validity_type === 'yearly_wallet' ? 365 : 30),
            'amount_bdt' => (float) $c->amount_bdt,
            'onboarding_fee_bdt' => (float) $c->onboarding_fee_bdt,
            'total_bdt' => (float) $c->total_bdt,
            'method' => $c->method,
            'sender_number' => $c->sender_number,
            'trx_id' => $c->trx_id,
            'status' => $c->status,
            'admin_note' => $c->admin_note,
            'current_balance' => $balance,
            'seller_pending' => $c->business?->status === 'pending',
            'when' => DhakaTime::fmt($c->created_at, 'd M Y, h:i A'),
            'decided_at' => DhakaTime::fmt($c->decided_at, 'd M Y, h:i A'),
        ];
    }

    /**
     * Platform Audit Log — the view-as-seller trail (platform_view_logs,
     * ধাপ ৩). The table stores one row per event (enter / exit /
     * expired / write_blocked); this page pairs each enter with its
     * closing event per admin + shop so the admin reads SESSIONS:
     * who viewed which shop, when they went in, when they came out
     * (or that the 30-minute view auto-expired), and how long it
     * lasted. Read-only; platform context only (constructor guard).
     */
    public function auditLog(Request $request): Response
    {
        // Newest 1000 events are more than any real pairing window;
        // pairing walks them oldest first.
        $events = \App\Models\PlatformViewLog::with(['admin:id,name,email', 'business:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(1000)->get();

        $sessions = [];
        $open = [];
        $close = function (array $s, $exitedAt, string $state) use (&$sessions) {
            $s['exited_at'] = $exitedAt;
            $s['state'] = $state;
            $sessions[] = $s;
        };
        foreach ($events->reverse() as $e) {
            $key = $e->admin_id . ':' . $e->business_id;
            if ($e->action === 'enter') {
                if (isset($open[$key])) {
                    // A second enter with no closing event in between:
                    // the earlier view was superseded (its TTL had run
                    // out, or the admin re-entered from another tab).
                    $close($open[$key], $e->created_at, 'replaced');
                    unset($open[$key]);
                }
                $open[$key] = [
                    'admin_name' => $e->admin?->name ?? 'Unknown admin',
                    'admin_email' => $e->admin?->email ?? '',
                    'shop' => $e->detail['shop_name'] ?? $e->business?->name ?? 'Unknown shop',
                    'entered_at' => $e->created_at,
                    'exited_at' => null,
                    'state' => 'open',
                    'blocked' => 0,
                ];
            } elseif ($e->action === 'exit' || $e->action === 'expired') {
                $state = $e->action === 'expired' ? 'expired'
                    : ((($e->detail['reason'] ?? null) === 'replaced') ? 'replaced' : 'closed');
                if (isset($open[$key])) {
                    $close($open[$key], $e->created_at, $state);
                    unset($open[$key]);
                } else {
                    // A closing event whose enter fell outside the
                    // fetched window: still show the event itself.
                    $sessions[] = [
                        'admin_name' => $e->admin?->name ?? 'Unknown admin',
                        'admin_email' => $e->admin?->email ?? '',
                        'shop' => $e->detail['shop_name'] ?? $e->business?->name ?? 'Unknown shop',
                        'entered_at' => null,
                        'exited_at' => $e->created_at,
                        'state' => $state,
                        'blocked' => 0,
                    ];
                }
            } elseif ($e->action === 'write_blocked' && isset($open[$key])) {
                $open[$key]['blocked']++;
            }
        }
        $now = now();
        foreach ($open as $s) {
            // No closing event: still inside the 30-minute window, or
            // the window ran out and no later request recorded the
            // expiry - either way the view is over at entry + TTL.
            $s['state'] = $s['entered_at']->diffInSeconds($now) >= \App\Support\ShopContext::TTL ? 'expired' : 'open';
            $sessions[] = $s;
        }

        // Newest session first (by entry, falling back to exit).
        usort($sessions, fn ($a, $b) => ($b['entered_at'] ?? $b['exited_at']) <=> ($a['entered_at'] ?? $a['exited_at']));

        $total = count($sessions);
        $perPage = 25;
        $page = max(1, (int) $request->query('page', 1));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $rows = [];
        foreach (array_slice($sessions, ($page - 1) * $perPage, $perPage) as $s) {
            $end = $s['exited_at'] ?? ($s['state'] === 'expired' && $s['entered_at'] ? $s['entered_at']->copy()->addSeconds(\App\Support\ShopContext::TTL) : $now);
            // Carbon 3 diffs are signed (from $this towards the
            // argument), so the diff runs from entry to end.
            $seconds = $s['entered_at'] ? (int) max(0, $s['entered_at']->diffInSeconds($end)) : null;
            $rows[] = [
                'admin_name' => $s['admin_name'],
                'admin_email' => $s['admin_email'],
                'shop' => $s['shop'],
                'entered_at' => DhakaTime::fmt($s['entered_at'], 'd M Y, h:i A'),
                'exited_at' => DhakaTime::fmt($s['exited_at'], 'd M Y, h:i A'),
                'state' => $s['state'],
                'duration' => $seconds === null ? null : self::auditDuration($seconds),
                'blocked' => $s['blocked'],
            ];
        }

        // Seller decisions (Hunt Y4 F10): approvals and rejections of
        // shops, with the deciding admin, the time and the note. Kept
        // as its own list beside the view-as sessions - the log rows
        // are append-only, so a rejection stays visible after a later
        // re-approval.
        $decisions = \App\Models\SellerDecisionLog::with(['admin:id,name,email', 'business:id,name'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($d) => [
                'admin_name' => $d->admin?->name ?? 'Unknown admin',
                'admin_email' => $d->admin?->email ?? '',
                'shop' => $d->business?->name ?? 'Unknown shop',
                'action' => $d->action,
                'note' => $d->note,
                'when' => DhakaTime::fmt($d->created_at, 'd M Y, h:i A'),
            ])->all();

        return Inertia::render('Platform/AuditLog', [
            'rows' => $rows,
            'decisions' => $decisions,
            'pagination' => [
                'page' => $page,
                'last_page' => $lastPage,
                'total' => $total,
                'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to' => min($total, $page * $perPage),
            ],
        ]);
    }

    /** Human duration for an audit session: "38 sec", "12 min", "1 h 5 min". */
    private static function auditDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' sec';
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            return $minutes . ' min';
        }

        return intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min';
    }

    /** Payment claims inbox — submitted payments wait here for a decision. */
    public function claims(): Response
    {
        $claims = \App\Models\SellerPaymentClaim::with('business')
            ->orderByRaw("CASE WHEN status = 'pending_review' THEN 0 WHEN status = 'pending_payment' THEN 1 ELSE 2 END")
            ->orderByDesc('id')
            ->limit(300)
            ->get();
        $bizIds = $claims->pluck('business_id')->unique()->filter()->all();
        $walletBalances = $bizIds !== []
            ? \App\Models\BusinessWallet::whereIn('business_id', $bizIds)->pluck('balance', 'business_id')->all()
            : [];

        return Inertia::render('Platform/Claims', [
            'claims' => $claims->map(fn ($c) => $this->claimRow($c, $walletBalances))->all(),
            'counts' => [
                'pending_review' => $claims->where('status', 'pending_review')->count(),
                'pending_payment' => $claims->where('status', 'pending_payment')->count(),
                'approved' => $claims->where('status', 'approved')->count(),
                'rejected' => $claims->where('status', 'rejected')->count(),
            ],
        ]);
    }

    /**
     * Approve a submitted claim — credits the pack's points (once
     * only). When the seller's business is still pending, this one
     * action also activates the account (see PaymentClaimService).
     */
    public function approveClaim(Request $request, \App\Models\SellerPaymentClaim $claim): RedirectResponse
    {
        $activatesSeller = $claim->business?->status === 'pending';
        try {
            app(\App\Services\PaymentClaimService::class)->approve($claim, $request->user()?->id);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $activatesSeller
            ? __('Payment approved - points credited and the seller is now active')
            : __('Payment approved - points credited'));
    }

    /** Reject a claim with a note the seller will see. */
    public function rejectClaim(Request $request, \App\Models\SellerPaymentClaim $claim): RedirectResponse
    {
        $data = $request->validate([
            'admin_note' => ['required', 'string', 'max:300'],
        ]);
        try {
            app(\App\Services\PaymentClaimService::class)->reject($claim, $request->user()?->id, $data['admin_note']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment claim rejected'));
    }

    public function storePayment(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:10000000'],
            'method' => ['required', 'string', 'in:bKash,Nagad,Rocket,Bank,Bank Transfer,Cash,Manual'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        SellerPayment::create($data + ['business_id' => $business->id, 'paid_at' => now()]);

        return back()->with('success', __('Payment recorded'));
    }

    /**
     * Free-form manual points credit (M19): the platform admin tops a
     * seller up by an exact amount with a note. Goes through
     * TokenService::manualCredit, so the ledger kind is manual_credit,
     * the balance simply rises (no pack reset), no payment is booked,
     * and a zero-balance seller is unblocked by the same resume hooks
     * every other top-up path uses.
     */
    public function addPoints(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:1000000'],
            'note' => ['required', 'string', 'max:200'],
        ]);
        try {
            app(\App\Services\TokenService::class)->manualCredit(
                $business->id, (int) $data['amount'], $data['note'], $request->user()?->id,
            );
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Points added'));
    }

    /**
     * Platform Admin only: credit a seller's prepaid "Scalenow SMS" wallet
     * through the immutable integer-paisa ledger (audit logged).
     */
    public function creditSmsWallet(Request $request, Business $business): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $this->guardSellerBusiness($business);

        $data = $request->validate([
            'amount_bdt' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'note' => ['required', 'string', 'max:200'],
        ]);

        $amountPaisa = (int) round(((float) $data['amount_bdt']) * 100);
        if ($amountPaisa <= 0) {
            return back()->with('error', __('Credit amount must be greater than zero.'));
        }

        app(\App\Services\Sms\SmsWalletService::class)->credit(
            (int) $business->id,
            $amountPaisa,
            $data['note'],
            $request->user(),
        );

        return back()->with('success', __('SMS wallet credited'));
    }

    public function updateSeller(Request $request, Business $business): RedirectResponse
    {
        $this->guardSellerBusiness($business);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'owner_name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'string', 'email', 'max:120'],
            'address' => ['nullable', 'string', 'max:400'],
        ]);
        $business->update($data);

        return back()->with('success', __('Seller details saved'));
    }

    /**
     * Reset operational data for a specific seller shop (Full Reset or Selective Reset).
     * Never deletes the business, users, or wallets, and never touches any other shop.
     */
    public function resetShopData(Request $request, Business $business): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $this->guardSellerBusiness($business);

        if ($business->status === 'pending') {
            return back()->with('error', __('Only approved sellers can have shop data reset.'));
        }

        $data = $request->validate([
            'mode' => ['required', 'string', 'in:full,selective'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'in:orders,products,customers,messages,finance'],
            'confirm_text' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (strtoupper(trim((string) $value)) !== 'RESET') {
                    $fail(__('Please type RESET to confirm.'));
                }
            }],
        ]);

        $categories = $data['mode'] === 'full'
            ? ['orders', 'products', 'customers', 'messages', 'finance']
            : array_values(array_unique((array) ($data['categories'] ?? [])));

        if ($categories === []) {
            return back()->with('error', __('Select at least one data category to reset.'));
        }

        $bizId = (int) $business->id;
        $deleted = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($bizId, $categories, &$deleted) {
            $safeDelete = function (string $table, string $column = 'business_id', ?array $ids = null) use ($bizId): int {
                if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                    return 0;
                }
                if ($ids !== null) {
                    if ($ids === []) {
                        return 0;
                    }

                    return (int) \Illuminate\Support\Facades\DB::table($table)->whereIn($column, $ids)->delete();
                }
                if (! \Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                    return 0;
                }

                return (int) \Illuminate\Support\Facades\DB::table($table)->where($column, $bizId)->delete();
            };

            if (in_array('orders', $categories, true)) {
                $orderIds = \Illuminate\Support\Facades\Schema::hasTable('orders')
                    ? \Illuminate\Support\Facades\DB::table('orders')->where('business_id', $bizId)->pluck('id')->all()
                    : [];
                $safeDelete('order_items', 'order_id', $orderIds);
                $safeDelete('order_histories', 'order_id', $orderIds);
                $safeDelete('order_activities', 'order_id', $orderIds);
                $safeDelete('external_orders', 'order_id', $orderIds);
                $safeDelete('deletion_logs');
                $deleted['orders'] = $safeDelete('orders');
            }

            if (in_array('products', $categories, true)) {
                $prodIds = \Illuminate\Support\Facades\Schema::hasTable('products')
                    ? \Illuminate\Support\Facades\DB::table('products')->where('business_id', $bizId)->pluck('id')->all()
                    : [];
                $safeDelete('product_variants', 'product_id', $prodIds);
                $safeDelete('combo_components', 'business_id');
                $safeDelete('branch_stock', 'business_id');
                $safeDelete('branch_stocks', 'business_id');
                $safeDelete('stock_ledger', 'business_id');
                $safeDelete('stock_movements', 'business_id');
                $deleted['products'] = $safeDelete('products');
            }

            if (in_array('customers', $categories, true)) {
                $deleted['customers'] = $safeDelete('customers');
            }

            if (in_array('messages', $categories, true)) {
                $convIds = \Illuminate\Support\Facades\Schema::hasTable('conversations')
                    ? \Illuminate\Support\Facades\DB::table('conversations')->where('business_id', $bizId)->pluck('id')->all()
                    : [];
                $safeDelete('messages', 'conversation_id', $convIds);
                $safeDelete('ai_runs', 'business_id');
                $deleted['messages'] = $safeDelete('conversations');
            }

            if (in_array('finance', $categories, true)) {
                $safeDelete('daily_closings');
                $safeDelete('finance_sync_failures');
                $safeDelete('order_finance_snapshots');
                $safeDelete('finance_ad_spend_snapshots');
                $deleted['finance'] = $safeDelete('finance_transactions');
                if (\Illuminate\Support\Facades\Schema::hasTable('finance_accounts')) {
                    \Illuminate\Support\Facades\DB::table('finance_accounts')
                        ->where('business_id', $bizId)
                        ->update(['opening_balance' => 0]);
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
                    \Illuminate\Support\Facades\DB::table('settings')
                        ->where('key', 'finance.'.$bizId.'.closed_through')
                        ->delete();
                }
            }
        });

        try {
            app(\App\Services\Ai\AiAuditService::class)->record(
                action: 'reset_shop_data',
                actor: $request->user(),
                businessId: $bizId,
                targetType: 'business',
                targetId: $bizId,
                from: $data['mode'],
                to: implode(',', $categories),
            );
        } catch (\Throwable) {
            // Audit log must never block a completed reset.
        }

        return back()->with('success', $data['mode'] === 'full'
            ? __('Shop operational data has been fully reset.')
            : __('Selected shop data categories have been reset.'));
    }

    /**
     * Platform Admin password reset for a seller shop owner (Note 25).
     * Rotates the remember token and terminates active DB sessions so the
     * seller must sign in fresh with the new password.
     */
    public function resetSellerPassword(Request $request, Business $business): RedirectResponse
    {
        abort_unless((bool) ($request->user()?->is_platform_admin), 403);
        $this->guardSellerBusiness($business);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:128', 'confirmed'],
        ]);

        $owner = \App\Models\User::shopOwner((int) $business->id);
        if (! $owner) {
            return back()->with('error', __('No owner login account found for this seller.'));
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($owner, $data) {
            $owner->password = \Illuminate\Support\Facades\Hash::make($data['password']);
            $owner->setRememberToken(\Illuminate\Support\Str::random(60));
            $owner->save();

            if (\Illuminate\Support\Facades\Schema::hasTable('sessions')) {
                \Illuminate\Support\Facades\DB::table('sessions')
                    ->where('user_id', $owner->id)
                    ->delete();
            }
        });

        try {
            app(\App\Services\Ai\AiAuditService::class)->record(
                action: 'reset_seller_password',
                actor: $request->user(),
                businessId: (int) $business->id,
                targetType: 'user',
                targetId: (int) $owner->id,
                from: null,
                to: 'password_reset',
            );
        } catch (\Throwable) {
            // Audit log must never block a completed password reset.
        }

        return back()->with('success', __('Seller password has been reset. All active sessions for this seller were signed out.'));
    }
}
