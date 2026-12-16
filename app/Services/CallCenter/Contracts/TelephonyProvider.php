<?php

namespace App\Services\CallCenter\Contracts;

use App\Models\User;

/**
 * Telephony adapter contract (Section 10).
 *
 * Isolates call transport (SipBridgeProvider in production when VPS bridge is configured,
 * MockTelephonyProvider in local/staging/testing) from all Call Center business rules.
 */
interface TelephonyProvider
{
    /** 'sip' (real production bridge) or 'mock' (dev/staging simulation). */
    public function mode(): string;

    /**
     * Originate an outbound call after all block/claim checks have passed.
     *
     * @param  array{order_id?: int|null, missed_callback_id?: int|null, customer_name?: string|null}  $context
     * @return array<string, mixed>
     */
    public function startOutboundCall(User $actor, int $businessId, string $toNumber, array $context = []): array;

    /**
     * Transition a ringing mock call to connected/talking (no-op for SIP where bridge events drive state).
     *
     * @return array<string, mixed>
     */
    public function markAnswered(int $businessId, int $callId): array;

    /**
     * Hang up or finish an active call (`no_answer` = true when customer didn't pick up).
     *
     * @param  array{no_answer?: bool}  $context
     * @return array<string, mixed>
     */
    public function hangup(int $businessId, int $callId, array $context = []): array;

    /** Register a callback invoked when an incoming call arrives. */
    public function onIncoming(callable $handler): void;

    /** Register a callback invoked on call lifecycle events (ringing, answered, ended). */
    public function onCallEvent(callable $handler): void;

    /** Step 5 test call: verifies transport without deducting balance. */
    public function testCall(int $businessId, User $actor): array;

    /**
     * Run auto-calls on a batch of waiting orders.
     *
     * @param  array<int, int>  $orderIds
     * @return array{queued: int, dialed: int}
     */
    public function runAutoBatch(int $businessId, array $orderIds, User $actor): array;
}
