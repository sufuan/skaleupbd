<?php

namespace App\Services\CallCenter\Telephony;

use App\Models\CallAccount;
use App\Models\CallAttempt;
use App\Models\CallEvidence;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\User;
use App\Services\CallCenter\CallActor;
use App\Services\CallCenter\CallBlockReason;
use App\Services\CallCenter\Contracts\TelephonyProvider;
use App\Services\CallCenter\OrderCallService;
use App\Services\CallCenter\SetupStateService;
use DomainException;

/**
 * Dev / staging / test telephony adapter (never enabled in `production`).
 *
 * Simulates ringing -> talking -> hangup / no-answer while running every real
 * server rule (order claim, 3-try escalation, ceil(sec/60) billing, append-only
 * CallEvidence, and missed-callback resolution).
 */
class MockTelephonyProvider implements TelephonyProvider
{
    /** @var array<int, callable> */
    private array $incomingHandlers = [];

    /** @var array<int, callable> */
    private array $eventHandlers = [];

    public function __construct(
        private readonly CallBlockReason $blocker,
        private readonly OrderCallService $orderCalls,
        private readonly SetupStateService $setup,
    ) {}

    public function mode(): string
    {
        return 'mock';
    }

    public function onIncoming(callable $handler): void
    {
        $this->incomingHandlers[] = $handler;
    }

    public function onCallEvent(callable $handler): void
    {
        $this->eventHandlers[] = $handler;
    }

    public function startOutboundCall(User $actor, int $businessId, string $toNumber, array $context = []): array
    {
        $this->guardNotProduction();

        $block = $this->blocker->forBusiness($businessId, $actor);
        if ($block !== null) {
            throw new DomainException($block['message']);
        }

        $phone = CallActor::normalizeBdMobile($toNumber);
        if (! CallActor::isValidBdMobile($phone)) {
            throw new DomainException(__('Enter a valid number'));
        }

        $hasActive = CallLog::active()
            ->where('business_id', $businessId)
            ->where('staff_id', $actor->id)
            ->exists();
        if ($hasActive) {
            throw new DomainException(__('A call is in progress'));
        }

        $orderId = ! empty($context['order_id']) ? (int) $context['order_id'] : null;
        if ($orderId !== null) {
            $this->orderCalls->claimOrder($businessId, $orderId, $actor);
        }

        $log = CallLog::create([
            'business_id' => $businessId,
            'order_id' => $orderId,
            'phone' => $phone,
            'staff_id' => $actor->id,
            'staff_name' => $actor->name,
            'direction' => 'out',
            'source' => 'mock',
            'state' => 'ringing',
            'outcome' => 'no_answer',
            'minutes' => 0,
            'duration_sec' => 0,
            'started_at' => now(),
        ]);

        CallAttempt::create([
            'business_id' => $businessId,
            'call_log_id' => $log->id,
            'user_id' => $actor->id,
            'order_id' => $orderId,
            'missed_callback_id' => ! empty($context['missed_callback_id']) ? (int) $context['missed_callback_id'] : null,
            'created_at' => now(),
        ]);

        $this->emitEvent(['type' => 'ringing', 'call_id' => $log->id, 'business_id' => $businessId]);

        return [
            'mode' => 'mock',
            'call_id' => (int) $log->id,
            'state' => 'ringing',
            'phone' => $phone,
            'order_id' => $orderId,
        ];
    }

    public function markAnswered(int $businessId, int $callId): array
    {
        $this->guardNotProduction();

        $log = CallLog::where('business_id', $businessId)->findOrFail($callId);
        if ($log->state === 'ringing') {
            $log->forceFill([
                'state' => 'in_call',
                'answered_at' => now(),
            ])->save();
            $this->emitEvent(['type' => 'answered', 'call_id' => $log->id, 'business_id' => $businessId]);
        }

        return [
            'call_id' => (int) $log->id,
            'state' => (string) $log->state,
        ];
    }

    public function hangup(int $businessId, int $callId, array $context = []): array
    {
        $this->guardNotProduction();

        $log = CallLog::where('business_id', $businessId)->findOrFail($callId);
        if ($log->state === 'done') {
            $ev = CallEvidence::where('call_log_id', $log->id)->first();

            return [
                'call_id' => (int) $log->id,
                'state' => 'done',
                'answered' => $ev?->status === 'answered',
                'evidence_id' => $ev?->id,
                'minutes_charged' => (int) ($ev?->minutes_charged ?? 0),
                'order_id' => $log->order_id ? (int) $log->order_id : null,
            ];
        }

        $noAnswer = ! empty($context['no_answer']);
        $answered = ! $noAnswer && ($log->state === 'in_call' || $log->answered_at !== null);
        $durationSec = 0;

        if ($answered) {
            $from = $log->answered_at ?? $log->started_at ?? now()->subSecond();
            $elapsed = max(1, (int) $from->diffInSeconds(now()));
            $hint = isset($context['elapsed_hint_sec']) ? max(1, min(3600, (int) $context['elapsed_hint_sec'])) : $elapsed;
            // Server clock wins; allow up to +3s drift for fast local UI timers.
            $durationSec = min($hint, $elapsed + 3);
        }

        $log->forceFill([
            'state' => 'done',
            'ended_at' => now(),
            'duration_sec' => $durationSec,
            'minutes' => $answered ? max(1, (int) ceil($durationSec / 60)) : 0,
            'outcome' => $answered ? 'verified' : 'no_answer',
        ])->save();

        // CallLogEvidenceObserver writes CallEvidence on save(); fetch (or create if observer wasn't triggered).
        $attempt = CallAttempt::where('call_log_id', $log->id)->first();
        $evidence = $this->orderCalls->recordCompletedCall([
            'business_id' => $businessId,
            'call_log_id' => $log->id,
            'user_id' => $attempt?->user_id ?? $log->staff_id,
            'order_id' => $attempt?->order_id ?? $log->order_id,
            'missed_callback_id' => $attempt?->missed_callback_id,
            'direction' => (string) ($log->direction ?: 'out'),
            'customer_phone' => (string) $log->phone,
            'started_at' => $log->started_at ?? now(),
            'ended_at' => $log->ended_at ?? now(),
            'duration_seconds' => $durationSec,
            'answered' => $answered,
            'already_settled_by_engine' => false,
        ]);

        $this->emitEvent(['type' => 'ended', 'call_id' => $log->id, 'business_id' => $businessId, 'evidence_id' => $evidence->id]);

        return [
            'call_id' => (int) $log->id,
            'state' => 'done',
            'answered' => $answered,
            'duration_seconds' => $durationSec,
            'evidence_id' => (int) $evidence->id,
            'minutes_charged' => (int) $evidence->minutes_charged,
            'order_id' => $log->order_id ? (int) $log->order_id : null,
        ];
    }

    public function testCall(int $businessId, User $actor): array
    {
        $this->guardNotProduction();

        if (! $actor->isPlatformAdmin() && ! $this->setup->isStepUnlocked($businessId, 5)) {
            throw new DomainException(__('Opens after the previous step'));
        }

        $account = CallAccount::forBusiness($businessId);
        $account->update(['test_call_passed' => true]);

        return ['ok' => true, 'tested' => true];
    }

    public function runAutoBatch(int $businessId, array $orderIds, User $actor): array
    {
        $this->guardNotProduction();

        $block = $this->blocker->forBusiness($businessId, $actor);
        if ($block !== null) {
            throw new DomainException($block['message']);
        }

        $orders = Order::where('business_id', $businessId)
            ->whereIn('id', $orderIds)
            ->orderBy('id')
            ->get();

        if ($orders->isEmpty()) {
            return ['queued' => 0, 'dialed' => 0];
        }

        $account = CallAccount::forBusiness($businessId);
        $key1Confirm = ($account->auto_key1_action ?: 'confirm') === 'confirm';
        $dialed = 0;

        foreach ($orders as $idx => $order) {
            if ($this->blocker->forBusiness($businessId, $actor) !== null) {
                break;
            }
            $answered = ($idx % 3) !== 2; // deterministic dev simulation (2 answered, 1 no-answer)
            $dur = $answered ? 45 : 0;

            $log = CallLog::create([
                'business_id' => $businessId,
                'order_id' => $order->id,
                'phone' => (string) $order->customer_phone,
                'staff_id' => $actor->isPlatformAdmin() ? $actor->id : null,
                'staff_name' => 'Auto Call',
                'direction' => 'out',
                'source' => 'auto',
                'state' => 'done',
                'outcome' => $answered ? 'verified' : 'no_answer',
                'dtmf_digit' => $answered && $key1Confirm ? '1' : null,
                'minutes' => $answered ? 1 : 0,
                'duration_sec' => $dur,
                'started_at' => now(),
                'answered_at' => $answered ? now() : null,
                'ended_at' => now(),
            ]);

            $ev = $this->orderCalls->recordCompletedCall([
                'business_id' => $businessId,
                'call_log_id' => $log->id,
                'user_id' => null,
                'order_id' => $order->id,
                'direction' => 'out',
                'customer_name' => (string) $order->customer_name,
                'customer_phone' => (string) $order->customer_phone,
                'started_at' => $log->started_at,
                'ended_at' => $log->ended_at,
                'duration_seconds' => $dur,
                'answered' => $answered,
                'already_settled_by_engine' => false,
                'free_call' => $actor->isPlatformAdmin(),
                'auto_confirm' => $answered && $key1Confirm,
            ]);

            if ($answered && $key1Confirm) {
                $this->orderCalls->recordOrderResult($businessId, $order->id, $ev->id, true, $actor);
            }

            $dialed++;
        }

        return ['queued' => $orders->count(), 'dialed' => $dialed];
    }

    private function emitEvent(array $event): void
    {
        foreach ($this->eventHandlers as $fn) {
            $fn($event);
        }
    }

    private function guardNotProduction(): void
    {
        if (app()->environment('production')) {
            throw new DomainException(__('Calling engine: not connected yet'));
        }
    }
}
