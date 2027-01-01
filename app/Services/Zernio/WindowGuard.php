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

        if (strtolower((string) $conversation->channel) === 'tiktok') {
            return $this->checkTikTok($conversation, $isHumanReply, $clock);
        }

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
        if (in_array($decision->reason, [
            'no_customer_message',
            'window_expired',
            'send_cap_reached',
            'no_advanced_access',
            'wrong_connection_type',
            'billing_blocked',
            'allowance_exceeded',
        ], true)) {
            return TikTokErrorMapper::map($decision->reason)['seller_message_bn'];
        }

        return self::CLOSED_WINDOW_MESSAGE_BN;
    }

    /**
     * Step 4: TikTok Business Messaging backend guard.
     * Enforces: billing_blocked, connection type, access level, customer-first,
     * 48-hour window, and 10-message cap (8 AI + 2 human reserve) silently in backend.
     */
    private function checkTikTok(Conversation $conversation, bool $isHumanReply, Carbon $clock): WindowDecision
    {
        if (app(ZernioClient::class)->isBillingBlocked()) {
            return WindowDecision::block('billing_blocked');
        }

        $bizId = (int) $conversation->business_id;
        if ($conversation->channel_connection_id) {
            $conn = \App\Models\ChannelConnection::where('business_id', $bizId)->find($conversation->channel_connection_id);
            if ($conn) {
                $connType = strtolower((string) ($conn->tiktok_connection_type ?? ''));
                if ($connType === 'developer_app') {
                    return WindowDecision::block('wrong_connection_type');
                }
                $access = strtolower((string) ($conn->tiktok_access_level ?? ''));
                if (in_array($access, ['standard', 'personal_account'], true)) {
                    return WindowDecision::block('no_advanced_access');
                }
            }
        }

        // Customer-first check: resolve latest inbound anchor timestamp
        $anchor = $conversation->last_inbound_at
            ? Carbon::parse($conversation->last_inbound_at)
            : null;
        if ($anchor === null) {
            $lastIn = \App\Models\ChatMessage::where('business_id', $bizId)
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'in')
                ->latest('created_at')
                ->value('created_at');
            $anchor = $lastIn ? Carbon::parse($lastIn) : null;
        }
        if ($anchor === null) {
            return WindowDecision::block('no_customer_message');
        }

        $windowHours = max(1, (int) config('tiktok.window_hours', 48));
        $expiresAt = $anchor->copy()->addHours($windowHours);
        if ($clock->gte($expiresAt)) {
            return WindowDecision::block('window_expired', $expiresAt);
        }

        // Outbound cap since latest inbound anchor: 8 for AI (reserves 2 for humans), 10 total.
        $maxCap = $isHumanReply
            ? max(1, (int) config('tiktok.max_outbound_per_window', 10))
            : max(1, (int) config('tiktok.ai_max_outbound_per_window', 8));

        $sentCount = 0;
        if (\App\Services\Ai\SchemaGuard::hasTable('tiktok_send_log')) {
            $sentCount = \App\Models\TikTokSendLog::where('conversation_id', $conversation->id)
                ->where('direction', 'out')
                ->whereIn('outcome', ['sent', 'delivered', 'read'])
                ->where('sent_at', '>=', $anchor)
                ->count();
        }
        // Also take max with chat_messages count in case a send occurred without send_log row
        $msgCount = \App\Models\ChatMessage::where('business_id', $bizId)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->where('status', 'sent')
            ->whereIn('delivery_status', ['sent', 'delivered', 'read'])
            ->where('created_at', '>=', $anchor)
            ->count();
        $sentCount = max($sentCount, $msgCount);

        if ($sentCount >= $maxCap) {
            return WindowDecision::block('send_cap_reached', $expiresAt);
        }

        return WindowDecision::allow('within_tiktok_48h_window', null, $expiresAt);
    }
}
