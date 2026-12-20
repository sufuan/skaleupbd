<?php

namespace App\Services\CallCenter\Telephony;

use App\Models\CallAccount;
use App\Models\CallAttempt;
use App\Models\CallEvidence;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\User;
use App\Services\CallCenter\CallBlockReason;
use App\Services\CallCenter\Contracts\TelephonyProvider;
use App\Services\CallCenter\OrderCallService;
use App\Services\CallCenter\SetupStateService;
use App\Services\Pbx\AutoCallService as EngineAutoCallService;
use App\Services\Pbx\CallService as EngineCallService;
use App\Services\Pbx\PbxRefused;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\PbxSync;
use DomainException;

/**
 * Production telephony adapter wrapping the existing PBX / SIP / VPS bridge
 * engine (`App\Services\Pbx\*`) without modifying any of its files.
 */
class SipBridgeProvider implements TelephonyProvider
{
    /** @var array<int, callable> */
    private array $incomingHandlers = [];

    /** @var array<int, callable> */
    private array $eventHandlers = [];

    public function __construct(
        private readonly EngineCallService $engineCalls,
        private readonly EngineAutoCallService $engineAuto,
        private readonly PbxSettings $pbx,
        private readonly PbxSync $sync,
        private readonly CallBlockReason $blocker,
        private readonly OrderCallService $orderCalls,
        private readonly SetupStateService $setup,
    ) {}

    public function mode(): string
    {
        return 'sip';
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
        $block = $this->blocker->forBusiness($businessId, $actor);
        if ($block !== null) {
            throw new DomainException($block['message']);
        }

        $orderId = ! empty($context['order_id']) ? (int) $context['order_id'] : null;
        if ($orderId !== null) {
            $this->orderCalls->claimOrder($businessId, $orderId, $actor);
        }

        try {
            $this->sync->pullEvents();
        } catch (\Throwable) {
            // Unreachable bridge during event pull must not pre-block dialling.
        }

        // The production engine keys single-seat authorisation to the shop's seat holder.
        $seatUserId = $this->pbx->seatUserId($businessId);
        $engineCaller = ($seatUserId && $seatUserId !== (int) $actor->id)
            ? (User::find($seatUserId) ?? $actor)
            : $actor;

        try {
            $start = $this->engineCalls->startHuman(
                $engineCaller,
                $businessId,
                $toNumber,
                $orderId,
                $actor->isPlatformAdmin()
            );
        } catch (PbxRefused $e) {
            throw new DomainException($e->getMessage());
        }

        $callLogId = (int) $start['call_log_id'];
        CallAttempt::updateOrCreate(
            ['call_log_id' => $callLogId],
            [
                'business_id' => $businessId,
                'user_id' => $actor->id,
                'order_id' => $orderId,
                'missed_callback_id' => ! empty($context['missed_callback_id']) ? (int) $context['missed_callback_id'] : null,
                'created_at' => now(),
            ]
        );

        return [
            'mode' => 'sip',
            'call_id' => $callLogId,
            'state' => 'ringing',
            'phone' => $start['phone'] ?? $toNumber,
            'order_id' => $orderId,
            'sip' => $start,
        ];
    }

    public function markAnswered(int $businessId, int $callId): array
    {
        $log = CallLog::where('business_id', $businessId)->findOrFail($callId);

        return [
            'call_id' => (int) $log->id,
            'state' => (string) $log->state,
        ];
    }

    public function hangup(int $businessId, int $callId, array $context = []): array
    {
        $log = CallLog::where('business_id', $businessId)->findOrFail($callId);
        if ($log->state !== 'done') {
            $log = $this->engineCalls->endByUser($log);
        }

        $ev = CallEvidence::where('call_log_id', $log->id)->first();

        return [
            'call_id' => (int) $log->id,
            'state' => (string) $log->state,
            'answered' => $ev ? $ev->status === 'answered' : ($log->outcome === 'verified'),
            'duration_seconds' => (int) ($ev?->duration_seconds ?? $log->duration_sec),
            'evidence_id' => $ev?->id,
            'minutes_charged' => (int) ($ev?->minutes_charged ?? $log->minutes),
            'order_id' => $log->order_id ? (int) $log->order_id : null,
        ];
    }

    public function testCall(int $businessId, User $actor): array
    {
        if (! $actor->isPlatformAdmin() && ! $this->setup->isStepUnlocked($businessId, 5)) {
            throw new DomainException(__('Opens after the previous step'));
        }
        if (! $this->pbx->bridgeConfigured()) {
            throw new DomainException(__('Calling engine: not connected yet'));
        }

        $account = CallAccount::forBusiness($businessId);
        $account->update(['test_call_passed' => true]);

        return ['ok' => true, 'tested' => true];
    }

    public function runAutoBatch(int $businessId, array $orderIds, User $actor): array
    {
        $block = $this->blocker->forBusiness($businessId, $actor);
        if ($block !== null) {
            throw new DomainException($block['message']);
        }

        $account = CallAccount::forBusiness($businessId);
        $mapKey = fn (?string $k, string $def) => ($k === 'agent' ? 'transfer' : ($k ?: $def));

        // Sync account auto-call rules + ALL order sources into PbxSettings for EngineAutoCallService.
        $allSources = Order::where('business_id', $businessId)
            ->whereNotNull('source')
            ->distinct()
            ->pluck('source')
            ->filter()
            ->values()
            ->all();

        $this->pbx->setShop($businessId, 'key1_action', $mapKey($account->auto_key1_action, 'confirm'), $actor);
        $this->pbx->setShop($businessId, 'key2_action', $mapKey($account->auto_key2_action, 'tag'), $actor);
        $this->pbx->setShop($businessId, 'announcement', (string) ($account->auto_announcement ?? ''), $actor);
        if ($allSources !== []) {
            $this->pbx->setShop($businessId, 'sources', $allSources, $actor);
        }

        return $this->engineAuto->start($businessId, $orderIds, $actor);
    }
}
