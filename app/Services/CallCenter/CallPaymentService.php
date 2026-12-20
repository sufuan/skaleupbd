<?php

namespace App\Services\CallCenter;

use App\Models\AppNotification;
use App\Models\CallAccount;
use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\CallPackageLead;
use App\Models\CallPayment;
use App\Models\User;
use App\Services\SettingsService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Unified manual payment lifecycle for Call Center (package, number, minutes, renewal).
 *
 * - Amounts are always computed on the server from DB/settings.
 * - `(method, trx_id)` is unique across all call payments.
 * - Own-number selection locks the row inside a transaction so two sellers can
 *   never claim the same number.
 * - `approvePayment()` is strictly idempotent: calling it twice never double-credits.
 */
class CallPaymentService
{
    public function __construct(
        private readonly CallConfigService $config,
        private readonly CallBalanceService $balance,
        private readonly SetupStateService $setup,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @param  array{method?: string, from_number?: string, trx_id?: string, package_id?: int, number_id?: int, minute_pack_id?: int}  $input
     */
    public function submitPayment(int $businessId, string $kind, array $input, ?User $actor = null): CallPayment
    {
        if (! in_array($kind, CallPayment::KINDS, true)) {
            throw new DomainException(__('Invalid payment type.'));
        }

        $method = trim((string) ($input['method'] ?? ''));
        if (! in_array($method, ['bKash', 'Nagad'], true)) {
            throw ValidationException::withMessages(['method' => __('Pick bKash or Nagad.')]);
        }

        if (trim((string) ($this->config->paymentNumbers()[$method] ?? '')) === '') {
            throw new DomainException(__('Payment number is not set yet. Please contact support.'));
        }

        $fromNumber = CallActor::normalizeBdMobile($input['from_number'] ?? '');
        $errors = [];
        if (! CallActor::isValidBdMobile($fromNumber)) {
            $errors['from_number'] = __('Enter a valid 11 digit number');
        }

        $trxId = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($input['trx_id'] ?? '')));
        if (mb_strlen($trxId) < 6 || mb_strlen($trxId) > 60) {
            $errors['trx_id'] = __('Enter the transaction ID');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Sequential wizard lock check before entering the transaction.
        // The platform admin is not step-locked; the payment itself
        // is still a real pending claim (amount, TrxID, approval) -
        // nothing is credited or fabricated here.
        $isAdmin = (bool) $actor?->isPlatformAdmin();
        if (! $isAdmin && $kind === 'number' && ! $this->setup->isStepUnlocked($businessId, 2)) {
            throw new DomainException(__('Opens after the previous step'));
        }
        if (! $isAdmin && $kind === 'minutes' && ! $this->setup->isStepUnlocked($businessId, 4)) {
            throw new DomainException(__('Opens after the previous step'));
        }

        return DB::transaction(function () use ($businessId, $kind, $method, $fromNumber, $trxId, $input) {
            CallAccount::forBusiness($businessId);
            $account = CallAccount::where('business_id', $businessId)->lockForUpdate()->firstOrFail();

            $hasPending = CallPayment::where('business_id', $businessId)
                ->where('kind', $kind)
                ->where('status', CallPayment::PENDING)
                ->lockForUpdate()
                ->exists();
            if ($hasPending) {
                throw new DomainException(__('Wait until your previous request is confirmed'));
            }

            $trxTaken = CallPayment::where('method', $method)
                ->where('trx_id', $trxId)
                ->lockForUpdate()
                ->exists()
                || \App\Models\SellerPaymentClaim::where('method', $method)
                    ->whereNotNull('trx_id')
                    ->whereRaw("REPLACE(REPLACE(REPLACE(UPPER(trx_id),' ',''),'-',''),'_','') = ?", [$trxId])
                    ->exists();
            if ($trxTaken) {
                throw ValidationException::withMessages([
                    'trx_id' => __('This transaction ID has already been submitted.'),
                ]);
            }

            [$amount, $meta] = match ($kind) {
                'package' => $this->preparePackage($input),
                'number' => $this->prepareNumber($businessId, $account, $input),
                'minutes' => $this->prepareMinutes($input),
                'renewal' => $this->prepareRenewal($account),
            };

            $payment = CallPayment::create([
                'business_id' => $businessId,
                'kind' => $kind,
                'amount' => $amount,
                'method' => $method,
                'from_number' => $fromNumber,
                'trx_id' => $trxId,
                'status' => CallPayment::PENDING,
                'meta' => $meta,
            ]);

            AppNotification::create([
                'kind' => 'payment',
                'title' => 'Call Center payment waiting for review',
                'body' => ($this->settings->shopName($businessId) ?: "Shop #{$businessId}")." paid ৳".number_format($amount)." ({$kind}) via {$method} (TrxID {$trxId})",
                'link' => '/admin/claims',
            ]);

            return $payment;
        });
    }

    /**
     * Admin interface: approve a pending payment once and only once.
     * Calling approvePayment() a second time on an already-approved payment is a safe no-op.
     */
    public function approvePayment(int $paymentId, ?int $reviewerId = null, ?string $extension = null, int $bonusMinutes = 0): CallPayment
    {
        $minutesToCredit = 0;
        $businessId = 0;

        $payment = DB::transaction(function () use ($paymentId, $reviewerId, $extension, $bonusMinutes, &$minutesToCredit, &$businessId) {
            $payment = CallPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->status === CallPayment::APPROVED || $payment->applied_at !== null) {
                return $payment;
            }
            if ($payment->status !== CallPayment::PENDING) {
                throw new DomainException('Only a pending payment can be approved.');
            }

            $businessId = (int) $payment->business_id;
            CallAccount::forBusiness($businessId);
            $account = CallAccount::where('business_id', $businessId)->lockForUpdate()->firstOrFail();
            $meta = $payment->meta ?? [];

            if ($payment->kind === 'package') {
                $pkg = CallPackage::findOrFail((int) ($meta['package_id'] ?? 0));
                $account->update([
                    'call_package_id' => $pkg->id,
                    'fee_overdue' => false,
                    'package_renews_at' => now()->addMonth(),
                ]);
            } elseif ($payment->kind === 'number') {
                $number = CallNumber::whereKey((int) ($meta['number_id'] ?? 0))->lockForUpdate()->firstOrFail();
                if ((int) $number->business_id !== $businessId
                    && in_array($number->status, [CallNumber::ASSIGNED, CallNumber::REQUESTED], true)) {
                    throw new DomainException('This number is already assigned to another shop.');
                }
                $ext = $extension !== null && trim($extension) !== '' ? trim($extension) : $number->sip_extension;
                if ($ext !== null && $ext !== '') {
                    if (! preg_match('/^\d{3,6}$/', (string) $ext)) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['extension' => __('Enter a 3-6 digit extension')]);
                    }
                    $taken = CallNumber::where('sip_extension', $ext)->whereKeyNot($number->id)->lockForUpdate()->exists();
                    if ($taken) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['extension' => __('Extension already in use')]);
                    }
                }
                $number->update([
                    'status' => CallNumber::ASSIGNED,
                    'business_id' => $businessId,
                    'assigned_at' => now(),
                    'sip_extension' => $ext ?: null,
                ]);
                $account->update([
                    'number_mode' => 'own',
                    'call_number_id' => $number->id,
                ]);
                $this->settings->set("pbx.{$businessId}.number", $number->number, $reviewerId);
            } elseif ($payment->kind === 'minutes') {
                $minutesToCredit = max(1, (int) ($meta['minutes'] ?? 0)) + max(0, $bonusMinutes);
                $account->update(['ever_had_minutes' => true]);
            } elseif ($payment->kind === 'renewal') {
                $base = ($account->package_renews_at && $account->package_renews_at->isFuture())
                    ? $account->package_renews_at
                    : now();
                $account->update([
                    'fee_overdue' => false,
                    'package_renews_at' => $base->copy()->addMonth(),
                ]);
            }

            if ($minutesToCredit > 0) {
                $this->balance->creditAmount($businessId, (float) $payment->amount + max(0, $bonusMinutes) * $this->config->perMinuteRate());
                $minutesToCredit = 0;
            }

            $payment->update([
                'status' => CallPayment::APPROVED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'applied_at' => now(),
            ]);

            return $payment->fresh();
        });

        // Credit minutes right after marking applied_at inside the row lock:
        // a concurrent approvePayment() saw applied_at !== null and returned 0.
        if ($minutesToCredit > 0 && $businessId > 0) {
            $this->balance->creditAmount($businessId, (float) $payment->amount + max(0, $bonusMinutes) * $this->config->perMinuteRate());
        }

        return $payment;
    }

    /**
     * Admin interface: reject a pending payment with a reason shown to the seller.
     * Releases any requested own-number back to `available`.
     */
    public function rejectPayment(int $paymentId, string $reason, ?int $reviewerId = null): CallPayment
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainException('A reject reason is required.');
        }

        return DB::transaction(function () use ($paymentId, $cleanReason, $reviewerId) {
            $payment = CallPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($payment->status === CallPayment::REJECTED) {
                return $payment;
            }
            if ($payment->status === CallPayment::APPROVED) {
                throw new DomainException('An approved payment cannot be rejected.');
            }

            if ($payment->kind === 'number') {
                $nid = (int) (($payment->meta ?? [])['number_id'] ?? 0);
                if ($nid > 0) {
                    $num = CallNumber::whereKey($nid)->lockForUpdate()->first();
                    if ($num && $num->status === CallNumber::REQUESTED && (int) $num->business_id === (int) $payment->business_id) {
                        $num->update([
                            'status' => CallNumber::AVAILABLE,
                            'business_id' => null,
                            'requested_at' => null,
                        ]);
                    }
                }
                $account = CallAccount::where('business_id', $payment->business_id)->lockForUpdate()->first();
                if ($account && $account->number_mode === 'own' && $account->call_number_id === null) {
                    $account->update(['number_mode' => null]);
                }
            }

            $payment->update([
                'status' => CallPayment::REJECTED,
                'reject_reason' => mb_substr($cleanReason, 0, 300),
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
            ]);

            return $payment->fresh();
        });
    }

    /** Step 2 Option A: free shared number, active immediately. */
    public function useSharedNumber(int $businessId, ?User $actor = null): CallAccount
    {
        if (! $actor?->isPlatformAdmin() && ! $this->setup->isStepUnlocked($businessId, 2)) {
            throw new DomainException(__('Opens after the previous step'));
        }

        return DB::transaction(function () use ($businessId, $actor) {
            CallAccount::forBusiness($businessId);
            $account = CallAccount::where('business_id', $businessId)->lockForUpdate()->firstOrFail();

            if ($account->number_mode === 'own' && $account->call_number_id !== null) {
                throw new DomainException(__('Your own number is active'));
            }
            $hasPendingOwn = CallPayment::where('business_id', $businessId)
                ->where('kind', 'number')
                ->where('status', CallPayment::PENDING)
                ->lockForUpdate()
                ->exists();
            if ($hasPendingOwn) {
                throw new DomainException(__('Wait until your previous request is confirmed'));
            }

            $account->update([
                'number_mode' => 'shared',
                'call_number_id' => null,
            ]);
            $this->settings->setLogged("pbx.{$businessId}.number", $this->config->sharedNumber(), $actor);

            return $account->fresh();
        });
    }

    /** "Contact us" lead for >10 staff packages (does not purchase anything). */
    public function createContactLead(int $businessId, ?string $rawPhone): CallPackageLead
    {
        $phone = CallActor::normalizeBdMobile($rawPhone);
        if (! CallActor::isValidBdMobile($phone)) {
            throw ValidationException::withMessages(['phone' => __('Enter a valid 11 digit number')]);
        }

        return CallPackageLead::create([
            'business_id' => $businessId,
            'phone' => $phone,
            'status' => 'new',
        ]);
    }

    /** @return array{0: float, 1: array<string, mixed>} */
    private function preparePackage(array $input): array
    {
        $pkg = CallPackage::where('is_active', true)
            ->where('is_contact_only', false)
            ->find((int) ($input['package_id'] ?? 0));
        if (! $pkg || $pkg->price_monthly === null) {
            throw ValidationException::withMessages(['package_id' => __('Choose a call package')]);
        }

        return [
            (float) $pkg->price_monthly,
            ['package_id' => $pkg->id, 'package_key' => $pkg->key, 'title' => $pkg->name.' package'],
        ];
    }

    /** @return array{0: float, 1: array<string, mixed>} */
    private function prepareNumber(int $businessId, CallAccount $account, array $input): array
    {
        if ($account->call_number_id !== null) {
            throw new DomainException(__('Your own number is active'));
        }
        $alreadyRequested = CallNumber::where('business_id', $businessId)
            ->whereIn('status', [CallNumber::REQUESTED, CallNumber::ASSIGNED])
            ->lockForUpdate()
            ->exists();
        if ($alreadyRequested) {
            throw new DomainException(__('Wait until your previous request is confirmed'));
        }

        $number = CallNumber::whereKey((int) ($input['number_id'] ?? 0))->lockForUpdate()->first();
        if (! $number || $number->status !== CallNumber::AVAILABLE) {
            throw new DomainException(__('This number is no longer available'));
        }

        $installFee = $this->config->installFee();
        $total = (float) $number->fee + $installFee;

        $number->update([
            'status' => CallNumber::REQUESTED,
            'business_id' => $businessId,
            'requested_at' => now(),
        ]);
        $account->update(['number_mode' => 'own']);

        return [
            $total,
            [
                'number_id' => $number->id,
                'number' => $number->number,
                'number_fee' => (float) $number->fee,
                'install_fee' => $installFee,
                'title' => 'Own number '.$number->number,
            ],
        ];
    }

    /** @return array{0: float, 1: array<string, mixed>} */
    private function prepareMinutes(array $input): array
    {
        $pack = CallMinutePack::where('is_active', true)->find((int) ($input['minute_pack_id'] ?? 0));
        if (! $pack) {
            throw ValidationException::withMessages(['minute_pack_id' => __('Buy minutes')]);
        }
        $minutes = max(1, (int) floor($pack->amount / $this->config->perMinuteRate()));

        return [
            (float) $pack->amount,
            ['minute_pack_id' => $pack->id, 'pack_name' => $pack->name, 'minutes' => $minutes, 'title' => "{$pack->name} pack ({$minutes} min)"],
        ];
    }

    /** @return array{0: float, 1: array<string, mixed>} */
    private function prepareRenewal(CallAccount $account): array
    {
        $pkg = $account->package;
        if (! $pkg || $pkg->price_monthly === null) {
            throw new DomainException(__('Choose a call package'));
        }

        return [
            (float) $pkg->price_monthly,
            ['package_id' => $pkg->id, 'title' => 'Monthly fee ('.$pkg->name.')'],
        ];
    }
}
