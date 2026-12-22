<?php

namespace App\Services\Zernio;

use App\Models\Conversation;
use Carbon\Carbon;

/**
 * Enforces Meta's strict 24-hour Messenger reply window measured from the
 * customer's last inbound message.
 *
 * HUMAN_AGENT (7-day extension for human-typed staff replies only) is
 * disabled by default behind config('services.zernio.human_agent_enabled', false)
 * and is NEVER permitted for automated AI replies.
 */
class WindowGuard
{
    public const CLOSED_WINDOW_MESSAGE_BN = '২৪ ঘণ্টার মেসেজিং উইন্ডো শেষ হয়ে গেছে — কাস্টমার নতুন মেসেজ দিলে আবার উত্তর পাঠানো যাবে।';

    public function check(Conversation $conversation, bool $isHumanReply = false, ?Carbon $now = null): WindowDecision
    {
        $clock = $now ?? now();

        $expiresAt = $this->resolveWindowExpiry($conversation);

        // Legacy compatibility: if a thread has neither last_inbound_at nor
        // window_expires_at stamped (e.g. pre-existing synthetic fixtures),
        // preserve legacy behavior unless an inbound timestamp proves expiry.
        if ($expiresAt === null) {
            return WindowDecision::allow('no_window_timestamp');
        }

        if ($clock->lt($expiresAt)) {
            return WindowDecision::allow('within_24h_window', null, $expiresAt);
        }

        // Strict 24h closed. Check optional HUMAN_AGENT flag (OFF by default,
        // strictly human-only, max 7 days from last inbound).
        $humanAgentEnabled = (bool) config('services.zernio.human_agent_enabled', false);
        if ($humanAgentEnabled && $isHumanReply) {
            $lastInbound = $conversation->last_inbound_at
                ? Carbon::parse($conversation->last_inbound_at)
                : $expiresAt->copy()->subHours(24);
            $sevenDayEnd = $lastInbound->copy()->addDays(7);
            if ($clock->lt($sevenDayEnd)) {
                return WindowDecision::allow('human_agent_7d_window', 'HUMAN_AGENT', $sevenDayEnd);
            }

            return WindowDecision::block('human_agent_7d_expired', $sevenDayEnd);
        }

        return WindowDecision::block('window_24h_expired', $expiresAt);
    }

    public function resolveWindowExpiry(Conversation $conversation): ?Carbon
    {
        if ($conversation->last_inbound_at) {
            return Carbon::parse($conversation->last_inbound_at)->addHours(24);
        }

        if ($conversation->window_expires_at) {
            return Carbon::parse($conversation->window_expires_at);
        }

        return null;
    }

    public function blockMessage(WindowDecision $decision): string
    {
        return self::CLOSED_WINDOW_MESSAGE_BN;
    }
}
