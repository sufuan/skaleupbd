<?php

namespace App\Observers;

use App\Models\CallAttempt;
use App\Models\CallEvidence;
use App\Models\CallLog;
use App\Services\CallCenter\OrderCallService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Bridges the untouched production telephony engine (`CallLog`) into the new
 * seller-side Call Center domain (`CallEvidence`, `OrderCallState`, `MissedCallback`).
 *
 * Whenever a `CallLog` row settles to `state = 'done'`, this observer creates the
 * immutable `CallEvidence` record once and runs the order/missed-callback rules.
 */
class CallLogEvidenceObserver
{
    public function saved(CallLog $log): void
    {
        if ($log->state !== 'done' || (int) $log->business_id <= 0) {
            return;
        }
        try {
            if (! Schema::hasTable('call_evidence')) {
                return;
            }
            if (CallEvidence::where('call_log_id', $log->id)->exists()) {
                return;
            }
            $attempt = Schema::hasTable('call_attempts')
                ? CallAttempt::where('call_log_id', $log->id)->first()
                : null;
        } catch (\Throwable $e) {
            Log::warning('Call evidence lookup failed', ['call_log_id' => $log->id, 'error' => $e->getMessage()]);

            return;
        }

        $answered = $log->outcome === 'verified';
        $direction = $log->direction === 'in' ? 'in' : 'out';
        $userId = $attempt?->user_id ?? ($log->source === 'auto' ? null : $log->staff_id);
        $orderId = $attempt?->order_id ?? $log->order_id;

        // Real engine calls carry a hold_id (or source != 'mock') and already settled money in CallService::finalize().
        $alreadySettledByEngine = $log->source !== 'mock';
        $keyAction = $log->dtmf_digit === '1'
            ? app(\App\Services\SettingsService::class)->bizGet((int) $log->business_id, "autocall.{$log->business_id}.key1_action", 'autocall.key1_action', 'confirm')
            : ($log->dtmf_digit === '2'
                ? app(\App\Services\SettingsService::class)->bizGet((int) $log->business_id, "autocall.{$log->business_id}.key2_action", 'autocall.key2_action', 'none')
                : 'none');
        $autoConfirm = $log->source === 'auto' && $answered && $keyAction === 'confirm';

        try {
            app(OrderCallService::class)->recordCompletedCall([
            'business_id' => (int) $log->business_id,
            'call_log_id' => (int) $log->id,
            'user_id' => $userId ? (int) $userId : null,
            'order_id' => $orderId ? (int) $orderId : null,
            'missed_callback_id' => $attempt?->missed_callback_id,
            'direction' => $direction,
            'customer_phone' => (string) ($log->phone ?? ''),
            'started_at' => $log->answered_at ?? $log->started_at ?? $log->created_at ?? now(),
            'ended_at' => $log->ended_at ?? now(),
            'duration_seconds' => $answered ? max(0, (int) $log->duration_sec) : 0,
            'answered' => $answered,
            'recording_url' => $log->recording_path ? "/call-center/call/{$log->id}/recording" : null,
            'already_settled_by_engine' => $alreadySettledByEngine,
            // Admin-placed engine calls take no balance hold (a
            // seller human/auto call always has one, and reaches
            // Asterisk); admin auto calls also stamp the admin as
            // staff_id. Either way the evidence must charge 0.
            'free_call' => $direction === 'out' && (
                (! $log->hold_id && $log->asterisk_id && in_array($log->source, ['human', 'auto'], true))
                || ($log->staff_id && (bool) \App\Models\User::whereKey($log->staff_id)->value('is_platform_admin'))
            ),
            'auto_confirm' => $autoConfirm,
            ]);
        } catch (\Throwable $e) {
            // Evidence bookkeeping must never break the production call engine.
            Log::warning('Call evidence recording failed', ['call_log_id' => $log->id, 'error' => $e->getMessage()]);
        }
    }
}
