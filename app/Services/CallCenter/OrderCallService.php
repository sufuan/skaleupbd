<?php

namespace App\Services\CallCenter;

use App\Models\CallAccount;
use App\Models\CallBalanceHold;
use App\Models\CallEvidence;
use App\Models\CallReview;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\OrderCallState;
use App\Models\User;
use App\Services\OrderService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Core Call Center business rules (Section 9):
 *  1. Atomic order ownership (`claimOrder`) with row lock
 *  2. Up to 3 unanswered tries per staff, then automatic escalation to `'owner'` + claim release
 *  3. Customer no-answer tracked separately (never counted as staff fault)
 *  4. Unanswered/busy incoming calls added to `missed_callbacks`
 *  5. Late calculation (`first_call_delay_minutes` or `now - order.created_at > late_minutes`)
 *  6. Order UI state categories (`nocall`, `retry`, `owner`, `done`, plus `late` flag)
 *  7. Post-call order confirmation dialog (`Order confirmed` vs `Call again later`)
 *  8. Append-only `CallEvidence` creation (never editable)
 *  9. Exact `ceil(seconds / 60)` minute deduction once per call, clamped >= 0
 */
class OrderCallService
{
    public const MAX_TRIES = 3;

    public const REVIEW_TAGS = [
        'প্যাকেজ ঠিকমতো সামলেছে',
        'কথার সুর',
        'উন্নতি দরকার',
        'দোষ কুরিয়ারের',
    ];

    public function __construct(
        private readonly CallActor $actor,
        private readonly CallBalanceService $balance,
    ) {}

    /**
     * Compute the order's Call Center status badge, late flag and category,
     * matching `oinfo(s, o)` in `call-center-seller.html` exactly.
     *
     * @return array{tone: string, category: string, late: bool, age_minutes: int, first_call_delay: int|null, tries: int, state: string, claimed_by_user_id: int|null}
     */
    public function orderInfo(CallAccount $account, Order $order, ?OrderCallState $state, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $lateThreshold = max(5, (int) ($account->late_minutes ?: 30));
        $createdAt = $order->created_at ?? $now;
        $ageMinutes = max(0, (int) floor($createdAt->diffInSeconds($now, false) / 60));

        $st = $state?->state ?? 'wait';
        $tries = (int) ($state?->tries ?? 0);
        $delay = $state?->first_call_delay_minutes;

        if ($st === 'done') {
            return [
                'tone' => 'ok',
                'category' => 'done',
                'late' => $delay !== null && $delay > $lateThreshold,
                'age_minutes' => $ageMinutes,
                'first_call_delay' => $delay,
                'tries' => $tries,
                'state' => 'done',
                'claimed_by_user_id' => $state?->claimed_by_user_id ? (int) $state->claimed_by_user_id : null,
            ];
        }

        if ($st === 'owner') {
            return [
                'tone' => 'in',
                'category' => 'owner',
                'late' => false,
                'age_minutes' => $ageMinutes,
                'first_call_delay' => $delay,
                'tries' => $tries,
                'state' => 'owner',
                'claimed_by_user_id' => null,
            ];
        }

        if ($state === null || $state->first_call_at === null) {
            $late = $ageMinutes > $lateThreshold;

            return [
                'tone' => $late ? 'er' : 'wr',
                'category' => 'nocall',
                'late' => $late,
                'age_minutes' => $ageMinutes,
                'first_call_delay' => null,
                'tries' => $tries,
                'state' => 'wait',
                'claimed_by_user_id' => $state?->claimed_by_user_id ? (int) $state->claimed_by_user_id : null,
            ];
        }

        $late = $ageMinutes > $lateThreshold;

        return [
            'tone' => 'wr',
            'category' => 'retry',
            'late' => $late,
            'age_minutes' => $ageMinutes,
            'first_call_delay' => $delay,
            'tries' => $tries,
            'state' => 'retry',
            'claimed_by_user_id' => $state->claimed_by_user_id ? (int) $state->claimed_by_user_id : null,
        ];
    }

    /**
     * Atomically claim an order when starting a call.
     * If two staff click simultaneously, only one wins the row lock / conditional claim;
     * the second receives a DomainException ("Another staff took this order").
     */
    public function claimOrder(int $businessId, int $orderId, User $caller, ?CarbonInterface $now = null): OrderCallState
    {
        $now ??= now();
        $isOwner = $this->actor->isOwner($caller, $businessId);
        if (! $isOwner && ! $this->actor->isActiveCallStaff($caller, $businessId)) {
            throw new DomainException(__('You do not have permission to call on this order.'));
        }

        $order = Order::where('business_id', $businessId)->whereKey($orderId)->first();
        if (! $order) {
            throw new DomainException(__('Order not found.'));
        }

        $this->ensureOrderStateRow($businessId, $order->id);

        return DB::transaction(function () use ($businessId, $order, $caller, $isOwner, $now) {
            $state = OrderCallState::where('business_id', $businessId)
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($state->state === 'done') {
                throw new DomainException(__('Order confirmed'));
            }

            if ($state->state === 'owner' && ! $isOwner) {
                throw new DomainException(__('This order has been sent to the owner.'));
            }

            if (! $isOwner && $state->claimed_by_user_id !== null && (int) $state->claimed_by_user_id !== (int) $caller->id) {
                throw new DomainException(__('Another staff took this order'));
            }

            $updates = [];
            if (! $isOwner && $state->claimed_by_user_id === null) {
                $updates['claimed_by_user_id'] = $caller->id;
            }
            if ($state->first_call_at === null) {
                $createdAt = $order->created_at ?? $now;
                $updates['first_call_at'] = $now;
                $updates['first_call_delay_minutes'] = max(0, (int) floor($createdAt->diffInSeconds($now, false) / 60));
            }

            if ($updates !== []) {
                $state->update($updates);
            }

            return $state->fresh();
        });
    }

    /**
     * Finalize a finished call into append-only `call_evidence`, settle minutes once,
     * update order tries/escalation on no-answer, and manage missed callbacks.
     *
     * Idempotent by `call_log_id`: re-delivering the same finished call returns the
     * existing `CallEvidence` row without charging or incrementing tries twice.
     *
     * @param  array{
     *   business_id: int,
     *   call_log_id: int,
     *   user_id?: int|null,
     *   order_id?: int|null,
     *   missed_callback_id?: int|null,
     *   direction: string,
     *   customer_name?: string|null,
     *   customer_phone?: string|null,
     *   started_at?: CarbonInterface|null,
     *   ended_at?: CarbonInterface|null,
     *   duration_seconds: int,
     *   answered: bool,
     *   recording_url?: string|null,
     *   already_settled_by_engine?: bool,
   *   free_call?: bool,
     *   auto_confirm?: bool
     * }  $payload
     */
    public function recordCompletedCall(array $payload): CallEvidence
    {
        $businessId = (int) $payload['business_id'];
        $callLogId = (int) $payload['call_log_id'];

        $existing = CallEvidence::where('call_log_id', $callLogId)->first();
        if ($existing) {
            return $existing;
        }

        $direction = ($payload['direction'] ?? 'out') === 'in' ? 'in' : 'out';
        $answered = (bool) ($payload['answered'] ?? false);
        $durationSec = $answered ? max(0, (int) ($payload['duration_seconds'] ?? 0)) : 0;
        $status = $answered ? 'answered' : ($direction === 'in' ? 'missed' : 'no_answer');

        $billableMinutes = CallBalanceService::billableMinutes($durationSec, $answered, $direction);
        $alreadySettled = (bool) ($payload['already_settled_by_engine'] ?? false)
            || CallBalanceHold::where('call_log_id', $callLogId)->where('state', 'settled')->exists();

        // Owner rule 2026-12-20: a call the PLATFORM ADMIN placed
        // (or any outbound call in his own shop) is free - no hold
        // was taken, no minutes are debited, and the evidence says
        // 0 charged instead of inventing a charge. In view-as this
        // also means the seller never pays for the admin's calls.
        // Seller/staff/auto calls in a seller shop bill as before.
        $callerId = ! empty($payload['user_id']) ? (int) $payload['user_id'] : null;
        $freeCall = (bool) ($payload['free_call'] ?? false)
            || \App\Support\ShopContext::isAdminShop($businessId)
            || ($callerId !== null && (bool) User::whereKey($callerId)->value('is_platform_admin'));

        $chargedMinutes = 0;
        if ($billableMinutes > 0 && ! $freeCall) {
            $chargedMinutes = $alreadySettled
                ? $billableMinutes
                : $this->balance->debitMinutes($businessId, $billableMinutes);
        }

        return DB::transaction(function () use ($payload, $businessId, $callLogId, $direction, $answered, $durationSec, $status, $chargedMinutes) {
            $again = CallEvidence::where('call_log_id', $callLogId)->lockForUpdate()->first();
            if ($again) {
                return $again;
            }

            $orderId = ! empty($payload['order_id']) ? (int) $payload['order_id'] : null;
            $phone = trim((string) ($payload['customer_phone'] ?? ''));
            $name = trim((string) ($payload['customer_name'] ?? ''));

            if ($orderId) {
                $ord = Order::where('business_id', $businessId)->find($orderId);
                if ($ord) {
                    $name = $name !== '' ? $name : (string) $ord->customer_name;
                    $phone = $phone !== '' ? $phone : (string) $ord->customer_phone;
                } else {
                    $orderId = null;
                }
            } elseif ($phone !== '') {
                $ord = Order::where('business_id', $businessId)->where('customer_phone', $phone)->latest('id')->first();
                if ($ord && $name === '') {
                    $name = (string) $ord->customer_name;
                }
            }

            $evidence = CallEvidence::create([
                'business_id' => $businessId,
                'call_log_id' => $callLogId,
                'user_id' => ! empty($payload['user_id']) ? (int) $payload['user_id'] : null,
                'order_id' => $orderId,
                'direction' => $direction,
                'customer_name' => $name !== '' ? mb_substr($name, 0, 120) : null,
                'customer_phone' => $phone !== '' ? mb_substr($phone, 0, 30) : null,
                'started_at' => $payload['started_at'] ?? now()->subSeconds($durationSec),
                'ended_at' => $payload['ended_at'] ?? now(),
                'duration_seconds' => $durationSec,
                'status' => $status,
                'minutes_charged' => $chargedMinutes,
                'recording_url' => $payload['recording_url'] ?? null,
                'created_at' => now(),
            ]);

            // Outbound order call rules: first_call_delay, 3-try escalation on no_answer, or auto_confirm.
            if ($direction === 'out' && $orderId !== null) {
                $this->ensureOrderStateRow($businessId, $orderId);
                $state = OrderCallState::where('business_id', $businessId)
                    ->where('order_id', $orderId)
                    ->lockForUpdate()
                    ->first();

                if ($state && $state->state !== 'done') {
                    if ($state->first_call_at === null) {
                        $ord = Order::where('business_id', $businessId)->find($orderId);
                        $started = $evidence->started_at ?? now();
                        $state->first_call_at = $started;
                        $state->first_call_delay_minutes = $ord && $ord->created_at
                            ? max(0, (int) floor($ord->created_at->diffInSeconds($started, false) / 60))
                            : 0;
                    }

                    if (! $answered) {
                        $nextTries = (int) $state->tries + 1;
                        if ($nextTries >= self::MAX_TRIES) {
                            $state->tries = $nextTries;
                            $state->state = 'owner';
                            $state->claimed_by_user_id = null; // release staff claim
                            $state->escalated_to_owner_at = now();
                        } else {
                            $state->tries = $nextTries;
                            if ($state->state !== 'owner') {
                                $state->state = 'retry';
                            }
                        }
                    } elseif (! empty($payload['auto_confirm'])) {
                        $state->state = 'done';
                        $state->confirmed_at = now();
                        $state->confirmed_evidence_id = $evidence->id;
                    }
                    $state->save();
                }
            }

            // Missed callback rules:
            // 1) Incoming unanswered -> create or bump open MissedCallback.
            if ($direction === 'in' && ! $answered && $phone !== '') {
                $this->recordIncomingMissed($businessId, $phone, $name !== '' ? $name : null, $orderId);
            }

            // 2) Outbound call from Missed Callbacks list -> resolve on answer, or increment tries on no_answer.
            $callbackId = ! empty($payload['missed_callback_id']) ? (int) $payload['missed_callback_id'] : null;
            if ($direction === 'out' && $callbackId) {
                $cb = MissedCallback::where('business_id', $businessId)->whereNull('result')->lockForUpdate()->find($callbackId);
                if ($cb) {
                    if ($answered) {
                        $cb->update(['result' => 'done']);
                    } else {
                        $cb->update(['tries' => (int) $cb->tries + 1]);
                    }
                }
            } elseif ($answered && $phone !== '') {
                MissedCallback::where('business_id', $businessId)
                    ->where('customer_phone', $phone)
                    ->whereNull('result')
                    ->update(['result' => 'done']);
            }

            return $evidence;
        });
    }

    /** Record an unanswered/busy incoming call on the shop's callback queue. */
    public function recordIncomingMissed(int $businessId, string $phone, ?string $name = null, ?int $orderId = null): MissedCallback
    {
        return DB::transaction(function () use ($businessId, $phone, $name, $orderId) {
            $open = MissedCallback::where('business_id', $businessId)
                ->where('customer_phone', $phone)
                ->whereNull('result')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($orderId === null || $name === null) {
                $ord = Order::where('business_id', $businessId)->where('customer_phone', $phone)->latest('id')->first();
                if ($ord) {
                    $orderId ??= (int) $ord->id;
                    $name ??= (string) $ord->customer_name;
                }
            }

            if ($open) {
                $open->update([
                    'tries' => (int) $open->tries + 1,
                    'last_missed_at' => now(),
                    'name' => $open->name ?: $name,
                    'order_id' => $open->order_id ?: $orderId,
                ]);

                return $open->fresh();
            }

            return MissedCallback::create([
                'business_id' => $businessId,
                'customer_phone' => $phone,
                'name' => $name,
                'tries' => 1,
                'last_missed_at' => now(),
                'order_id' => $orderId,
                'result' => null,
            ]);
        });
    }

    /**
     * Talked order call result dialog:
     *  - `confirmed = true` ("অর্ডার কনফার্ম হয়েছে"): marks order_call_state `done` and
     *    approves Pending orders via OrderService (Pending -> Processing) cleanly.
     *  - `confirmed = false` ("পরে আবার কল করব"): leaves order in active call list.
     */
    public function recordOrderResult(int $businessId, int $orderId, int $evidenceId, bool $confirmed, User $actor): OrderCallState
    {
        $order = Order::where('business_id', $businessId)->whereKey($orderId)->firstOrFail();
        $evidence = CallEvidence::where('business_id', $businessId)->whereKey($evidenceId)->firstOrFail();
        if ($confirmed && ((int) $evidence->order_id !== (int) $order->id || $evidence->status !== 'answered')) {
            throw new DomainException(__('This call does not belong to this order.'));
        }
        if ($confirmed && $order->status === 'Pending') {
            app(OrderService::class)->approve($order, $actor);
            $order->refresh();
        }

        $this->ensureOrderStateRow($businessId, $order->id);

        $state = DB::transaction(function () use ($businessId, $order, $evidence, $confirmed, $actor) {
            $state = OrderCallState::where('business_id', $businessId)
                ->where('order_id', $order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->actor->isOwner($actor, $businessId)
                && $state->claimed_by_user_id !== null
                && (int) $state->claimed_by_user_id !== (int) $actor->id) {
                throw new DomainException(__('Another staff took this order'));
            }

            if ($confirmed) {
                $state->update([
                    'state' => 'done',
                    'confirmed_at' => now(),
                    'confirmed_evidence_id' => $evidence->id,
                ]);
            }

            return $state->fresh();
        });

        return $state;
    }

    /**
     * Missed callback "ফলাফল লিখুন" modal:
     *  - `done`, `not_interested`, `wrong_number` -> sets `result`, removing it from active list
     *  - `later` -> increments `tries`, keeps `result = null` so it stays in active list
     */
    public function recordMissedCallbackResult(int $businessId, int $callbackId, ?string $result): MissedCallback
    {
        $allowed = ['done', 'not_interested', 'later', 'wrong_number'];
        if (! in_array($result, $allowed, true)) {
            throw ValidationException::withMessages(['result' => __('Please pick one')]);
        }

        return DB::transaction(function () use ($businessId, $callbackId, $result) {
            $cb = MissedCallback::where('business_id', $businessId)
                ->whereNull('result')
                ->lockForUpdate()
                ->findOrFail($callbackId);

            if ($result === 'later') {
                $cb->update(['tries' => (int) $cb->tries + 1]);
            } else {
                $cb->update(['result' => $result]);
            }

            return $cb->fresh();
        });
    }

    /** Save manager feedback tags & note on an answered call (owner only). */
    public function saveReview(int $businessId, int $evidenceId, array $tags, ?string $note, User $reviewer): CallReview
    {
        $evidence = CallEvidence::where('business_id', $businessId)
            ->where('status', 'answered')
            ->find($evidenceId);
        if (! $evidence) {
            throw ValidationException::withMessages(['call_evidence_id' => __('Pick a call first')]);
        }

        $cleanTags = array_values(array_filter(
            array_map('strval', $tags),
            fn (string $t) => $t !== '' && mb_strlen($t) <= 80
        ));
        $cleanNote = trim((string) $note);

        if ($cleanTags === [] && $cleanNote === '') {
            throw ValidationException::withMessages(['note' => __('Add a tag or note')]);
        }

        return CallReview::create([
            'business_id' => $businessId,
            'call_evidence_id' => $evidence->id,
            'tags' => $cleanTags,
            'note' => $cleanNote !== '' ? mb_substr($cleanNote, 0, 1000) : null,
            'reviewed_by' => $reviewer->id,
            'created_at' => now(),
        ]);
    }

    public function ensureOrderStateRow(int $businessId, int $orderId): void
    {
        if (OrderCallState::where('order_id', $orderId)->exists()) {
            return;
        }
        try {
            OrderCallState::create([
                'business_id' => $businessId,
                'order_id' => $orderId,
                'state' => 'wait',
                'tries' => 0,
            ]);
        } catch (QueryException) {
            // Another concurrent request inserted the row first; lockForUpdate() will read it.
        }
    }
}
