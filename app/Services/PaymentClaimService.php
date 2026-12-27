<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\Business;
use App\Models\PointPack;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * M19 purchase flow — the claim lifecycle behind the self-serve pack
 * purchase: a seller picks a pack (registration or Points & Billing),
 * pays offline, submits the payment details, and a platform admin
 * approves or rejects. Approval runs TokenService::purchase, so the
 * money rows and the points land exactly like an admin-recorded sale.
 *
 * One open claim per business: creating a claim while one is open
 * returns the open one (never a duplicate). Approval is guarded on the
 * claim status inside a locked transaction, so a double approve can
 * never credit twice.
 */
class PaymentClaimService
{
    /** Call-minutes packages (taka). Minutes = price / current rate. */
    public const CALL_PACKAGES = [
        'micro' => ['name' => 'Micro', 'price' => 350],
        'starter' => ['name' => 'Starter', 'price' => 500],
        'growth' => ['name' => 'Growth', 'price' => 1000],
        'business' => ['name' => 'Business', 'price' => 1500],
        'scale' => ['name' => 'Scale', 'price' => 2100],
    ];

    public function __construct(
        private readonly TokenService $tokens,
        private readonly PbxSettings $pbx,
    ) {}

    /** One open claim per kind: a pack claim never blocks minutes. */
    public function openClaim(int $businessId, string $kind = SellerPaymentClaim::KIND_PACK): ?SellerPaymentClaim
    {
        return SellerPaymentClaim::where('business_id', $businessId)
            ->where('kind', $kind)
            ->whereIn('status', [SellerPaymentClaim::PENDING_PAYMENT, SellerPaymentClaim::PENDING_REVIEW])
            ->latest('id')->first();
    }

    /** @return array<int, array{key:string,name:string,price:int,minutes:int}> */
    public function callPackages(): array
    {
        $rate = max(0.01, $this->pbx->rate());

        return collect(self::CALL_PACKAGES)->map(fn ($p, $key) => [
            'key' => $key, 'name' => $p['name'], 'price' => $p['price'],
            'minutes' => (int) floor($p['price'] / $rate),
        ])->values()->all();
    }

    /** Start a buy-call-minutes claim; admin approval credits balance. */
    public function createCallMinutesClaim(int $businessId, string $packageKey, ?User $actor = null): SellerPaymentClaim
    {
        $pkg = self::CALL_PACKAGES[$packageKey] ?? null;
        if (! $pkg) {
            throw new DomainException('Pick a call minutes package.');
        }
        // Admin is not pack-gated; the claim stays a real payable claim.
        if (! $actor?->isPlatformAdmin() && ! app(PlanFeatureService::class)->businessHas($businessId, 'call_center')) {
            throw new DomainException('Your pack does not include the Call Center. Upgrade your pack first.');
        }

        return DB::transaction(function () use ($businessId, $pkg) {
            $open = SellerPaymentClaim::where('business_id', $businessId)
                ->where('kind', SellerPaymentClaim::KIND_CALL_MINUTES)
                ->whereIn('status', [SellerPaymentClaim::PENDING_PAYMENT, SellerPaymentClaim::PENDING_REVIEW])
                ->lockForUpdate()->first();
            if ($open) {
                return $open;
            }
            $rate = max(0.01, $this->pbx->rate());

            return SellerPaymentClaim::create([
                'business_id' => $businessId,
                'kind' => SellerPaymentClaim::KIND_CALL_MINUTES,
                'pack_id' => null,
                'pack_name' => 'Call minutes - '.$pkg['name'],
                'pack_credits' => 0,
                'call_minutes' => (int) floor($pkg['price'] / $rate),
                'validity_type' => 'monthly',
                'amount_bdt' => (float) $pkg['price'],
                'onboarding_fee_bdt' => 0,
                'total_bdt' => (float) $pkg['price'],
                'status' => SellerPaymentClaim::PENDING_PAYMENT,
            ]);
        });
    }

    /**
     * Start a claim for a pack. The onboarding fee is part of the total
     * only when the business has never completed a purchase.
     */
    public function createClaim(int $businessId, PointPack $pack): SellerPaymentClaim
    {
        if (! $pack->is_active) {
            throw new DomainException('This pack is not active — pick another pack.');
        }

        return DB::transaction(function () use ($businessId, $pack) {
            $open = SellerPaymentClaim::where('business_id', $businessId)
                ->where('kind', SellerPaymentClaim::KIND_PACK)
                ->whereIn('status', [SellerPaymentClaim::PENDING_PAYMENT, SellerPaymentClaim::PENDING_REVIEW])
                ->lockForUpdate()->first();
            if ($open) {
                return $open;
            }

            $wallet = $this->tokens->ensureWallet($businessId);
            $hasApprovedPack = SellerPaymentClaim::where('business_id', $businessId)
                ->where('kind', SellerPaymentClaim::KIND_PACK)
                ->where('status', SellerPaymentClaim::APPROVED)
                ->exists();
            $fee = ($wallet->first_purchase_at === null && ! $hasApprovedPack)
                ? $this->tokens->onboardingFee()
                : 0.0;

            return SellerPaymentClaim::create([
                'business_id' => $businessId,
                'kind' => SellerPaymentClaim::KIND_PACK,
                'pack_id' => $pack->id,
                'pack_name' => $pack->name,
                'pack_credits' => (int) $pack->credits,
                // Freeze the pack's features with the rest of the
                // snapshot (money audit 4); guarded so code deployed
                // ahead of the migration still creates claims.
                ...(\Illuminate\Support\Facades\Schema::hasColumn('seller_payment_claims', 'pack_features')
                    ? ['pack_features' => json_encode(array_values($pack->features ?? []))]
                    : []),
                'validity_type' => $pack->validity_type,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('seller_payment_claims', 'validity_days')
                    ? ['validity_days' => $pack->validity_days]
                    : []),
                'amount_bdt' => (float) $pack->price_bdt,
                'onboarding_fee_bdt' => $fee,
                'total_bdt' => (float) $pack->price_bdt + $fee,
                'status' => SellerPaymentClaim::PENDING_PAYMENT,
            ]);
        });
    }

    /** The seller sends the offline payment details — now awaiting review. */
    public function submitPayment(SellerPaymentClaim $claim, string $method, string $senderNumber, string $trxId): SellerPaymentClaim
    {
        $trxId = preg_replace('/[^A-Z0-9]/', '', strtoupper($trxId));
        // Canonical method spelling, so 'bkash'/'BKASH' cannot dodge
        // the (method, trx_id) uniqueness check on case-sensitive DBs.
        $method = ['bkash' => 'bKash', 'nagad' => 'Nagad'][strtolower(trim($method))] ?? trim($method);
        if ($trxId === '') {
            throw new DomainException('Enter the transaction ID.');
        }

        // Money audit 2: the taken-check runs INSIDE the transaction
        // (it used to run before it, so two simultaneous submissions
        // of the same TrxID both passed), matching rows are locked,
        // and the unique (method, trx_id) index is the final guard —
        // its violation is translated back to the same refusal.
        return DB::transaction(function () use ($claim, $method, $senderNumber, $trxId) {
            $claim = SellerPaymentClaim::where('id', $claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status !== SellerPaymentClaim::PENDING_PAYMENT || ! empty($claim->trx_id)) {
                throw new DomainException('Payment details have already been submitted and cannot be edited.');
            }
            $taken = SellerPaymentClaim::where('method', $method)->where('trx_id', $trxId)
                ->where('id', '!=', $claim->id)->lockForUpdate()->exists()
                || (\Illuminate\Support\Facades\Schema::hasTable('call_payments')
                    && \App\Models\CallPayment::where('method', $method)->where('trx_id', $trxId)
                        ->lockForUpdate()->exists());
            if ($taken) {
                throw new DomainException('This transaction ID has already been submitted.');
            }
            try {
                $claim->update([
                    'method' => $method,
                    'sender_number' => $senderNumber,
                    'trx_id' => $trxId,
                    'status' => SellerPaymentClaim::PENDING_REVIEW,
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                if (str_contains(strtolower($e->getMessage()), 'unique')
                    || str_contains(strtolower($e->getMessage()), 'duplicate')) {
                    throw new DomainException('This transaction ID has already been submitted.');
                }
                throw $e;
            }

            $shop = $claim->business?->name ?? 'A seller';
            // Platform notice: business_id stays NULL on purpose, so
            // only platform admins ever see it (claims are reviewed on
            // /admin/claims). See AppNotification::visibleTo.
            AppNotification::create([
                'kind' => 'payment',
                'title' => 'Payment waiting for confirmation',
                'body' => "{$shop} paid ৳".number_format((float) $claim->total_bdt)." for {$claim->pack_name} via {$method} (TrxID {$trxId})",
                'link' => '/admin/claims',
            ]);

            return $claim;
        });
    }

    /**
     * The terms frozen on the claim at creation (money audit 4).
     * Approval must credit these, not whatever the live pack row says
     * by approval day.
     *
     * @return array{name:string,price_bdt:float,credits:int,validity_type:string,onboarding_fee_bdt:float,features?:array}
     */
    private function claimSnapshot(SellerPaymentClaim $claim): array
    {
        $snapshot = [
            'name' => (string) $claim->pack_name,
            'price_bdt' => (float) $claim->amount_bdt,
            'credits' => (int) $claim->pack_credits,
            'validity_type' => (string) $claim->validity_type,
            'validity_days' => $claim->validity_days ? (int) $claim->validity_days : null,
            'onboarding_fee_bdt' => (float) $claim->onboarding_fee_bdt,
        ];
        $features = $claim->pack_features ?? null;
        if (is_string($features)) {
            $features = json_decode($features, true);
        }
        if (is_array($features)) {
            $snapshot['features'] = array_values($features);
        }

        return $snapshot;
    }

    /**
     * Approve a submitted claim: the pack purchase runs through
     * TokenService (money rows + points + onboarding fee on a first
     * purchase) and the claim is marked approved — once only.
     */
    public function approve(SellerPaymentClaim $claim, ?int $adminId): SellerPaymentClaim
    {
        return DB::transaction(function () use ($claim, $adminId) {
            $claim = SellerPaymentClaim::where('id', $claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status === SellerPaymentClaim::APPROVED) {
                return $claim; // idempotent — a second approve credits nothing
            }
            if ($claim->status !== SellerPaymentClaim::PENDING_REVIEW) {
                throw new DomainException('Only a submitted payment can be approved.');
            }
            // One TrxID buys once, whatever method it is dressed as:
            // the unique index is (method, trx_id), so the same id
            // resubmitted as Nagad after a bKash approval reached
            // this door with only the design's disabled button in the
            // way. A REJECTED twin never blocks - nothing was credited.
            $this->refuseApprovedTrxTwin($claim);

            if ($claim->kind === SellerPaymentClaim::KIND_CALL_MINUTES) {
                // Credit the shop's call balance (taka); minutes
                // remaining derive from balance / rate on the dashboard.
                $biz = (int) $claim->business_id;
                \Illuminate\Support\Facades\Cache::lock('pbx-money', 15)->block(8, function () use ($biz, $claim) {
                    $this->pbx->setBalance($biz, $this->pbx->balance($biz) + (float) $claim->amount_bdt);
                });
                if (\Illuminate\Support\Facades\Schema::hasTable('call_accounts')) {
                    \App\Models\CallAccount::forBusiness($biz)->update(['ever_had_minutes' => true]);
                }
            } else {
                $this->tokens->purchase(
                    (int) $claim->business_id,
                    (int) $claim->pack_id,
                    (float) $claim->amount_bdt,
                    $claim->method ?: 'bKash',
                    "Payment claim #{$claim->id} approved (TrxID {$claim->trx_id})",
                    $adminId,
                    $this->claimSnapshot($claim),
                );
            }

            $claim->update([
                'status' => SellerPaymentClaim::APPROVED,
                'decided_by' => $adminId,
                'decided_at' => now(),
            ]);

            // Combined admin action (owner's workflow): the payment
            // approval IS the account approval. If this seller's
            // business is still pending, the same click activates
            // it — points credited above set first_purchase_at, so
            // the shop address unlocks at the same moment.
            $business = Business::find((int) $claim->business_id);
            if ($business && $business->status === 'pending') {
                $business->update([
                    'status' => 'approved',
                    'approved_by' => $adminId,
                    'approved_at' => now(),
                    'status_note' => null,
                ]);
                // Same audit trail as a direct approval (Hunt Y4 F10).
                \App\Models\SellerDecisionLog::record($business->id, $adminId, 'approved', 'Approved with payment claim #'.$claim->id);
            }

            return $claim;
        });
    }

    /**
     * Owner's one-click rule (2026-12-09): approving a seller's
     * account for the FIRST time also settles the pack they picked at
     * registration — no separate claim approval. There is no payment
     * gateway yet, so the admin's account approval is the payment
     * confirmation: the open first-purchase claim is approved and the
     * pack's points land in the same action. Later purchases
     * (upgrades) are NOT touched here — they keep the claim path:
     * seller submits payment, admin approves the claim.
     *
     * Returns the settled claim, or null when there is nothing to
     * settle (no open claim, or the shop already completed a purchase
     * before — first_purchase_at is the same marker createClaim
     * charges the onboarding fee by).
     */
    public function settleFirstClaimOnApproval(Business $business, ?int $adminId): ?SellerPaymentClaim
    {
        return DB::transaction(function () use ($business, $adminId) {
            $wallet = $this->tokens->ensureWallet((int) $business->id);
            if ($wallet->first_purchase_at !== null) {
                return null;
            }
            $claim = SellerPaymentClaim::where('business_id', $business->id)
                ->where('kind', SellerPaymentClaim::KIND_PACK)
                ->whereIn('status', [SellerPaymentClaim::PENDING_PAYMENT, SellerPaymentClaim::PENDING_REVIEW])
                ->oldest('id')->lockForUpdate()->first();
            if (! $claim) {
                return null;
            }
            $this->refuseApprovedTrxTwin($claim);

            $this->tokens->purchase(
                (int) $claim->business_id,
                (int) $claim->pack_id,
                (float) $claim->amount_bdt,
                $claim->method ?: 'Manual',
                "Payment claim #{$claim->id} approved with seller account approval",
                $adminId,
                $this->claimSnapshot($claim),
            );

            $claim->update([
                'status' => SellerPaymentClaim::APPROVED,
                'decided_by' => $adminId,
                'decided_at' => now(),
            ]);

            return $claim;
        });
    }

    /** One TrxID buys once, on the claim road and the one-click road alike. */
    private function refuseApprovedTrxTwin(SellerPaymentClaim $claim): void
    {
        $trx = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $claim->trx_id));
        if ($trx !== '' && SellerPaymentClaim::where('id', '!=', $claim->id)
            ->where('status', SellerPaymentClaim::APPROVED)
            ->whereNotNull('trx_id')->get(['trx_id'])
            ->contains(fn ($c) => preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $c->trx_id)) === $trx)) {
            throw new DomainException('This transaction ID was already approved on another claim. Reject this claim instead of crediting twice.');
        }
    }

    /** Reject an open claim with a note the seller will see. No credit. */
    public function reject(SellerPaymentClaim $claim, ?int $adminId, string $note): SellerPaymentClaim
    {
        return DB::transaction(function () use ($claim, $adminId, $note) {
            $claim = SellerPaymentClaim::where('id', $claim->id)->lockForUpdate()->firstOrFail();
            if ($claim->status === SellerPaymentClaim::REJECTED) {
                return $claim; // idempotent
            }
            if ($claim->status === SellerPaymentClaim::APPROVED) {
                throw new DomainException('An approved payment cannot be rejected.');
            }
            $claim->update([
                'status' => SellerPaymentClaim::REJECTED,
                'admin_note' => $note,
                'decided_by' => $adminId,
                'decided_at' => now(),
            ]);

            return $claim;
        });
    }
}
