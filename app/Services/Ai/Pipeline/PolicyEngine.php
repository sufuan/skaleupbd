<?php

namespace App\Services\Ai\Pipeline;

use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\SellerSetting;
use App\Services\Ai\AiLog;
use App\Services\Ai\SchemaGuard;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Phase 4 Part B1 — Deterministic PolicyEngine (safety net, NOT the brain).
 *
 * Decides:
 *   - Spam / abuse -> `silence` (the ONLY allowed silence; logged in ai_runs)
 *   - Customer opt-out ("stop", "বন্ধ করো", "আর মেসেজ দিবেন না") -> pause automation
 *   - Operational skip (panic, ai_mode off, human paused, recent human reply, standby)
 *   - Hard handoff (still sends polite Level 4 holding reply — NEVER silent!)
 *   - Voice transcription failure -> honest voice-unreadable reply + handoff
 *   - Delivery policy (`send` vs `draft` vs `outside_hours_holding`)
 */
class PolicyEngine
{
    private const BULK_ORDER_THRESHOLD = 20;

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Evaluate pre-LLM operational guards (skip / opt-out / spam).
     *
     * @param  Collection<int, ChatMessage>  $burst
     * @return array{action: string, reason: ?string, opt_out_triggered?: bool}
     */
    public function evaluatePreGuards(Conversation $conv, SellerSetting $sellerSetting, $burst): array
    {
        $biz = (int) $conv->business_id;

        // 0. Seller/Staff message protection & blank message protection (Step 7)
        $hasCustomerMsg = false;
        $hasNonBlankContent = false;
        foreach ($burst as $msg) {
            if ((string) $msg->direction === 'in' && (string) $msg->sender === 'customer') {
                $hasCustomerMsg = true;
            }
            if (trim((string) $msg->body) !== '' || ! empty($msg->attachment_type)) {
                $hasNonBlankContent = true;
            }
        }
        if (! $hasCustomerMsg) {
            return ['action' => 'skip', 'reason' => 'non_customer_message'];
        }
        if (! $hasNonBlankContent) {
            return ['action' => 'skip', 'reason' => 'blank_message'];
        }

        // 1. Platform-wide or shop-scoped panic switch (distinguished clearly for observability)
        $globalAutonomy = (array) $this->settings->get('ai.autonomy', []);
        if (! empty($globalAutonomy['panic'])) {
            return ['action' => 'skip', 'reason' => 'platform_panic_enabled'];
        }
        $shopAutonomy = $biz > 0 ? (array) $this->settings->get("ai.{$biz}.autonomy", []) : [];
        if (! empty($shopAutonomy['panic'])) {
            return ['action' => 'skip', 'reason' => 'shop_panic_enabled'];
        }

        // 2. Effective seller ai_mode (keeps legacy names: off | draft | auto | full_auto)
        $aiMode = $this->effectiveAiMode($biz, $sellerSetting, (string) ($conv->channel ?: 'facebook'), $conv);
        if ($aiMode === 'off') {
            return ['action' => 'skip', 'reason' => 'ai_mode_off'];
        }

        // 3. Previously opted-out contact or human-paused conversation
        if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at') && $conv->ai_opted_out_at !== null) {
            return ['action' => 'skip', 'reason' => 'customer_opted_out'];
        }
        if ((bool) $conv->ai_paused) {
            return ['action' => 'skip', 'reason' => 'conversation_human_paused'];
        }

        // 4. Standby handover protocol (another app owns thread)
        foreach ($burst as $msg) {
            if (! empty(($msg->meta ?? [])['standby'])) {
                return ['action' => 'skip', 'reason' => 'conversation_in_standby'];
            }
        }

        // 5. Recent human/seller reply inside the conversation (seller-configurable pause window; honors ai_resumed_at
        //    and strictly excludes platform_api_echo / sent_via=api so AI echoes never lock out AI!)
        $cooldownUntil = $this->recentHumanTakeoverUntil($conv);
        if ($cooldownUntil !== null) {
            AiLog::info('ai_suppression', [
                'business_id' => $biz,
                'conversation_id' => $conv->id,
                'channel' => (string) ($conv->channel ?: 'facebook'),
                'reason' => 'recent_human_reply',
                'cooldown_until' => $cooldownUntil->toIso8601String(),
            ]);

            return ['action' => 'skip', 'reason' => 'recent_human_reply'];
        }

        // 6. Blacklisted customer -> silent flag
        $phone = PhoneNormalizer::normalize((string) ($conv->customer_phone ?? ''));
        if ($phone !== '' && Customer::where('business_id', $biz)->where('phone', $phone)->where('is_blacklisted', true)->exists()) {
            return ['action' => 'skip', 'reason' => 'customer_blacklisted'];
        }

        $joinedRaw = trim($burst->pluck('body')->implode(' '));
        $joinedLower = mb_strtolower($joinedRaw, 'UTF-8');

        // 7. Customer opt-out phrases ("stop", "বন্ধ করো", "আর মেসেজ দিবেন না") -> pause automation!
        if ($this->isOptOut($joinedLower)) {
            $conv->ai_paused = true;
            if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at')) {
                $conv->ai_opted_out_at = now();
            }
            $conv->save();

            return ['action' => 'opt_out', 'reason' => 'customer_opted_out', 'opt_out_triggered' => true];
        }

        // 8. Spam or profanity abuse -> ONLY allowed silence (logged in ai_runs; preserves RuralAiReplyBrain silent abuse flag!)
        $convState = (array) ($conv->state_data ?? []);
        if (! empty($convState['abuse_flagged']) && $conv->needs_human) {
            return ['action' => 'silence', 'reason' => 'spam_or_abuse'];
        }
        if ($this->isSpamOrAbuse($joinedLower)) {
            $convState['abuse_flagged'] = true;
            $conv->state_data = $convState;
            $conv->needs_human = true;
            $conv->save();

            return ['action' => 'silence', 'reason' => 'spam_or_abuse'];
        }

        return ['action' => 'continue', 'reason' => null];
    }

    /**
     * Returns the Carbon timestamp until which AI is temporarily paused due to a genuine
     * recent human/seller reply, or null if AI is free to reply right now.
     *
     * - Respects per-seller override `ai.{biz}.behavior.human_takeover_pause_minutes` (0 = disabled).
     * - Respects explicit seller resume (`state_data.ai_resumed_at`): only staff messages sent AFTER
     *   `ai_resumed_at` pause AI, so clicking "Resume AI" works immediately!
     * - Strictly ignores misclassified platform API echoes (`sent_via === 'api'` / `source === 'platform_api_echo'`).
     */
    public function recentHumanTakeoverUntil(Conversation $conv): ?Carbon
    {
        $biz = (int) $conv->business_id;
        $behavior = $biz > 0
            ? (array) $this->settings->bizGet($biz, "ai.{$biz}.behavior", 'ai.behavior', [])
            : [];
        $defaultMins = (int) config('ai_commerce.human_takeover.pause_minutes', config('ai_retrieval.debounce.recent_human_reply_minutes', 10));
        $pauseMins = array_key_exists('human_takeover_pause_minutes', $behavior) && is_numeric($behavior['human_takeover_pause_minutes'])
            ? max(0, (int) $behavior['human_takeover_pause_minutes'])
            : max(0, $defaultMins);

        if ($pauseMins <= 0) {
            return null;
        }

        $windowStart = now()->subMinutes($pauseMins);
        $state = (array) ($conv->state_data ?? []);
        if (! empty($state['ai_resumed_at'])) {
            try {
                $resumedAt = Carbon::parse((string) $state['ai_resumed_at']);
                if ($resumedAt->gt($windowStart)) {
                    $windowStart = $resumedAt;
                }
            } catch (\Throwable) {
            }
        }

        $recentStaff = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'out')
            ->whereIn('sender', ['staff', 'human', 'seller', 'agent'])
            ->where('created_at', '>', $windowStart)
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'meta', 'created_at']);

        foreach ($recentStaff as $row) {
            $m = is_array($row->meta) ? $row->meta : [];
            if (strtolower((string) ($m['sent_via'] ?? '')) === 'api' || ($m['source'] ?? '') === 'platform_api_echo') {
                continue;
            }
            if ($row->created_at) {
                $until = Carbon::parse($row->created_at)->addMinutes($pauseMins);
                if ($until->isFuture()) {
                    return $until;
                }
            }
        }

        return null;
    }

    /**
     * Evaluate post-understanding deterministic routing (hard handoff, spam/abuse,
     * voice failure, repeated clarification, business hours, and delivery mode).
     *
     * @param  array<string, mixed>|null  $understanding
     * @return array{
     *     action: string,
     *     reason: ?string,
     *     priority: string,
     *     ai_mode: string,
     *     within_business_hours: bool,
     *     outside_hours_action: string
     * }
     */
    public function evaluatePostUnderstanding(
        Conversation $conv,
        SellerSetting $sellerSetting,
        ?array $understanding,
        string $rawCustomerText = '',
    ): array {
        $biz = (int) $conv->business_id;
        $aiMode = $this->effectiveAiMode($biz, $sellerSetting, (string) ($conv->channel ?: 'facebook'), $conv);
        $outsideAction = (string) ($sellerSetting->outside_hours_action ?: 'auto');
        $withinHours = $outsideAction === 'auto' ? true : $this->isWithinBusinessHours($biz, $sellerSetting);

        $base = [
            'ai_mode' => $aiMode,
            'within_business_hours' => $withinHours,
            'outside_hours_action' => $outsideAction,
        ];

        // 1. LLM understanding failed completely -> Level 4 deterministic holding reply + handoff
        if (! is_array($understanding)) {
            return array_merge($base, [
                'action' => 'hard_handoff',
                'reason' => 'llm_failure',
                'priority' => 'normal',
            ]);
        }

        $intents = (array) ($understanding['intents'] ?? []);
        $riskFlags = (array) ($understanding['risk_flags'] ?? []);
        $sentiment = strtolower((string) ($understanding['sentiment'] ?? 'calm'));
        $entities = (array) ($understanding['entities'] ?? []);

        // 2. Spam / profanity abuse -> silence ONLY when not a genuine product/shopping prompt-injection probe
        $hasShoppingIntent = array_intersect($intents, ['price', 'stock', 'size_color', 'delivery', 'payment', 'place_order', 'bargain', 'order_status']) !== [];
        $hasProductTarget = ! empty($understanding['resolved_product_id']) || ! empty($understanding['candidate_product_ids']);
        $isPureSpamOrAbuse = (in_array('spam_abuse', $intents, true) || in_array('spam', $riskFlags, true) || in_array('abuse', $riskFlags, true))
            && ! ($hasShoppingIntent && $hasProductTarget);

        if ($isPureSpamOrAbuse) {
            return array_merge($base, [
                'action' => 'silence',
                'reason' => 'spam_or_abuse',
                'priority' => 'low',
            ]);
        }

        // 3. Voice transcription failure -> honest voice-unreadable reply + handoff (never silent!)
        if (in_array('voice_transcription_failed', $riskFlags, true)) {
            return array_merge($base, [
                'action' => 'voice_failed_handoff',
                'reason' => 'voice_transcription_failed',
                'priority' => 'normal',
            ]);
        }

        // 4. Hard handoff triggers (ALL send a polite holding reply, NEVER silent!)
        if (in_array('legal_threat', $riskFlags, true)) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'legal_threat', 'priority' => 'urgent']);
        }
        if (in_array('payment_proof', $riskFlags, true)) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'payment_proof', 'priority' => 'high']);
        }
        if (in_array('payment_issue', $riskFlags, true)) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'payment_issue', 'priority' => 'high']);
        }
        if (in_array('refund', $riskFlags, true) || (in_array('return_refund', $intents, true) && ! $this->isInformationalReturnPolicyQuestion($rawCustomerText))) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'refund', 'priority' => 'high']);
        }
        $isCartOrNewOrderTurn = in_array('place_order', $intents, true)
            || in_array('price', $intents, true)
            || in_array('delivery', $intents, true)
            || in_array('order_status', $intents, true)
            || ! empty(($conv->state_data ?? [])['ai_order_draft'])
            || ! empty($understanding['customer_changed_mind'])
            || (bool) preg_match('/\b(notun\s+order|alada\s+order|new\s+order|separate\s+order|final\s+list|sob\s+miliye|dam\s+koto|total\s+koto|add\s+koren|bad\s+den|ta\s+bad|item\s+onujayi|thikana\s+change|address\s+change|phone\s+change|phone\s+o\s+change|delivery\s+time|update\s+kore|check\s+koren)\b|নতুন\s*অর্ডার|আলাদা\s*অর্ডার|সব\s*মিলিয়ে|দাম\s*কত|টোটাল|ঠিকানা\s*পরিবর্তন|ঠিকানা\s*চেঞ্জ/iu', $rawCustomerText);

        $hasModifiablePreCourierOrder = $this->hasModifiablePreCourierOrderOrDraft($biz, $conv);

        if (in_array('modify_order', $intents, true) && ! $isCartOrNewOrderTurn && ! $hasModifiablePreCourierOrder) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'modify_order', 'priority' => 'high']);
        }
        // NOTE: Do NOT blindly hard_handoff on `cancel_order`! Route through the Unified AI Brain +
        // UpdateOrderDetailsTool so the deterministic 30-minute window & courier handover policy can:
        //   - Cancel directly in backend if within the seller's window & pre-courier,
        //   - Explain the exact 30-minute / courier return policy if past window or already handed to courier,
        //   - Or ask for invoice_no / phone if not found or multiple orders exist.
        $hasDefectOrScamCue = (bool) preg_match(
            '/\b(broken|damaged|torn|defective|fake|scam|fraud|cheat|worst|horrible|useless|missing\s+parcel|wrong\s+parcel\s+received)\b|ছেঁড়া|ভাঙা|নষ্ট|প্রতারণা|জাল|বাজে\s*পণ্য|খারাপ\s*পণ্য|ভুল\s*পণ্য\s*পাঠিয়েছেন/iu',
            $rawCustomerText
        );
        $isOrderVerificationQuery = (
            in_array('order_status', $intents, true)
            || (bool) preg_match('/\b(?:ORD|OB|INV)[-\s]?\d{2,4}(?:-\d{2,6})?\b/i', $rawCustomerText)
            || \App\Services\Ai\OrderBreakdownFormatter::isChallengeText($rawCustomerText)
        )
            && $sentiment !== 'angry'
            && ! $hasDefectOrScamCue
            && (
                (bool) preg_match('/\b(database|save\s+hoyeche|chilo\s+na|check|verify|item|breakdown|hisab|mile\s+kina|invoice|ob\d+)\b|ডাটাবেস|সেভ\s*হয়েছে|ছিল\s*না|যাচাই/iu', $rawCustomerText)
                || \App\Services\Ai\OrderBreakdownFormatter::isChallengeText($rawCustomerText)
            );

        if ((in_array('complaint', $riskFlags, true) || in_array('complaint', $intents, true)) && ! $isOrderVerificationQuery) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'complaint', 'priority' => 'high']);
        }
        if ($sentiment === 'angry') {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'angry', 'priority' => 'high']);
        }
        // Never treat pure polite acknowledgements ("ঠিক আছে ভাইয়া, সমস্যা নেই", "ধন্যবাদ", "আচ্ছা")
        // as an explicit human-agent request!
        $isPoliteAckOnly = (bool) preg_match(
            '/^(?:(?:জি|হ্যাঁ|আচ্ছা|ঠিক\s*আছে|ওকে|ধন্যবাদ|থ্যাংকস|সমস্যা\s*নেই|কোনো\s*সমস্যা\s*নেই|ভালো\s*লাগছে|সুন্দর|ok|okay|thanks|thank\s+you|accha|thik\s*ache|shomossha\s*nei)[\s,।!]*|(?:ভাইয়া|ভাইয়া|ভাই|আপু|আপা)[\s,।!]*)+$/iu',
            trim($rawCustomerText)
        );
        if ((! empty($understanding['wants_human']) || in_array('talk_human', $intents, true)) && ! $isPoliteAckOnly) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'customer_requested', 'priority' => 'high']);
        }

        // Bulk or very large order
        $qty = is_numeric($entities['quantity'] ?? null) ? (int) $entities['quantity'] : 0;
        if ($qty >= self::BULK_ORDER_THRESHOLD || $this->isBulkOrderText($rawCustomerText)) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'bulk_order', 'priority' => 'normal']);
        }

        // Two consecutive clarifications without progress -> hand off to human ONLY when the customer
        // is genuinely stuck (NEVER during active order info collection, order lookup, or product photo browsing!).
        $isActiveProgressTurn = array_intersect($intents, ['place_order', 'collect_info', 'order_status', 'photo', 'price', 'stock', 'delivery', 'acknowledgement', 'thanks']) !== [];
        if (! empty($understanding['needs_clarification']) && ! $isActiveProgressTurn && $this->hasTwoPriorClarifications($biz, $conv->id)) {
            return array_merge($base, ['action' => 'hard_handoff', 'reason' => 'two_clarifications_no_progress', 'priority' => 'normal']);
        }

        // Normal AI reply generation path
        return array_merge($base, [
            'action' => 'generate',
            'reason' => null,
            'priority' => 'normal',
        ]);
    }

    public function effectiveAiMode(int $businessId, SellerSetting $sellerSetting, string $channel = 'facebook', ?Conversation $conv = null): string
    {
        if ($conv !== null && SchemaGuard::hasColumn('conversations', 'ai_mode_override')) {
            $override = trim((string) ($conv->ai_mode_override ?? ''));
            if (in_array($override, SellerSetting::AI_MODES, true)) {
                return $override;
            }
        }

        if (SchemaGuard::hasColumn('seller_settings', 'channel_modes_json') && is_array($sellerSetting->channel_modes_json)) {
            $chMode = trim((string) ($sellerSetting->channel_modes_json[$channel] ?? ''));
            if (in_array($chMode, SellerSetting::AI_MODES, true)) {
                return $chMode;
            }
        }

        if (! empty($sellerSetting->ai_mode) && in_array((string) $sellerSetting->ai_mode, SellerSetting::AI_MODES, true)) {
            return (string) $sellerSetting->ai_mode;
        }
        $autonomy = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.autonomy", 'ai.autonomy', []);

        return (string) ($autonomy[$channel] ?? 'draft');
    }

    public function isWithinBusinessHours(int $businessId, SellerSetting $sellerSetting, ?Carbon $now = null): bool
    {
        $outsideAction = strtolower(trim((string) ($sellerSetting->outside_hours_action ?: 'auto')));
        if ($outsideAction === 'auto') {
            return true;
        }

        $dhaka = ($now ? $now->copy() : Carbon::now('Asia/Dhaka'))->setTimezone('Asia/Dhaka');

        // 1. Structured JSON schedule on seller_settings.business_hours_json if present
        $json = $sellerSetting->business_hours_json;
        if (is_array($json) && $json !== []) {
            $dayKey = strtolower($dhaka->format('D')); // mon, tue, ...
            $dayCfg = $json[$dayKey] ?? ($json['default'] ?? null);
            if (is_array($dayCfg)) {
                if (array_key_exists('open', $dayCfg) && $dayCfg['open'] === false) {
                    return false;
                }
                $startStr = (string) ($dayCfg['start'] ?? '');
                $endStr = (string) ($dayCfg['end'] ?? '');
                if (preg_match('/^(\d{1,2}):(\d{2})$/', $startStr, $ms) && preg_match('/^(\d{1,2}):(\d{2})$/', $endStr, $me)) {
                    $startMin = ((int) $ms[1]) * 60 + (int) $ms[2];
                    $endMin = ((int) $me[1]) * 60 + (int) $me[2];
                    $curMin = $dhaka->hour * 60 + $dhaka->minute;

                    return $startMin <= $endMin
                        ? ($curMin >= $startMin && $curMin <= $endMin)
                        : ($curMin >= $startMin || $curMin <= $endMin);
                }
            }
        }

        // 2. Fallback to existing ai.{biz}.working_hours free-text field (e.g. "9 AM - 11 PM" or "09:00 - 22:00")
        $raw = trim((string) $this->settings->bizGet($businessId, "ai.{$businessId}.working_hours", 'ai.working_hours', ''));
        if ($raw === '') {
            return true;
        }
        $s = strtr($raw, (array) config('ai_banglish.bengali_digits', []));
        $times = [];
        if (preg_match_all('/(\d{1,2})(?::(\d{2}))?\s*(am|pm)\b/i', $s, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $h = (int) $hit[1];
                $min = (int) ($hit[2] !== '' ? $hit[2] : 0);
                $ampm = strtolower($hit[3]);
                if ($ampm === 'pm' && $h < 12) {
                    $h += 12;
                } elseif ($ampm === 'am' && $h === 12) {
                    $h = 0;
                }
                $times[] = $h * 60 + $min;
            }
        } elseif (preg_match_all('/\b(\d{1,2}):(\d{2})\b/', $s, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $times[] = ((int) $hit[1]) * 60 + (int) $hit[2];
            }
        }

        if (count($times) < 2) {
            return true;
        }
        [$startMin, $endMin] = [$times[0], $times[1]];
        $curMin = $dhaka->hour * 60 + $dhaka->minute;

        return $startMin <= $endMin
            ? ($curMin >= $startMin && $curMin <= $endMin)
            : ($curMin >= $startMin || $curMin <= $endMin);
    }

    public function isOptOut(string $lowerText): bool
    {
        if ($lowerText === '') {
            return false;
        }
        $trimmed = trim(preg_replace('/[!.,?।]+/u', '', $lowerText) ?? $lowerText);
        foreach ((array) config('ai_banglish_lexicon.opt_out_phrases', []) as $phrase) {
            $p = mb_strtolower(trim((string) $phrase), 'UTF-8');
            if ($p === '') {
                continue;
            }
            if ($p === 'stop' || $p === 'unsubscribe') {
                if ($trimmed === $p) {
                    return true;
                }
            } elseif (str_contains($lowerText, $p)) {
                return true;
            }
        }

        return false;
    }

    private function isSpamOrAbuse(string $lowerText): bool
    {
        if ($lowerText === '') {
            return false;
        }
        // Legal threats or genuine order/product complaints must ALWAYS hand off (never silent spam!).
        foreach (['police', 'court', 'consumer protection', 'lawsuit', 'refund', 'মামলা', 'ভোক্তা', 'পুলিশ', 'থানা'] as $legal) {
            if (str_contains($lowerText, $legal)) {
                return false;
            }
        }
        foreach (array_merge(
            (array) config('ai_banglish_lexicon.spam_keywords', []),
            (array) config('ai_banglish_lexicon.abuse_keywords', [])
        ) as $kw) {
            $k = mb_strtolower(trim((string) $kw), 'UTF-8');
            if ($k !== '' && str_contains($lowerText, $k)) {
                return true;
            }
        }

        return false;
    }

    private function isInformationalReturnPolicyQuestion(string $text): bool
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        if ($lower === '') {
            return false;
        }
        // Actual refund/damage demand ALWAYS hands off
        foreach (['refund', 'টাকা ফেরত', 'taka ferot', 'ferot chai', 'ফেরত চাই', 'ভুল প্রোডাক্ট', 'wrong product', 'damage', 'নষ্ট', 'broken', 'ছেঁড়া', 'ভাঙা'] as $demand) {
            if (str_contains($lower, $demand)) {
                return false;
            }
        }
        foreach (['policy', 'নিয়ম', 'নিয়ম', 'নীতি', 'পলিসি', 'exchange', 'এক্সচেঞ্জ', 'warranty', 'ওয়ারেন্টি', 'রিটার্ন করা যাবে', 'return kora jabe', 'korte parbo', 'করতে পারব', 'পছন্দ না হলে'] as $info) {
            if (str_contains($lower, $info)) {
                return true;
            }
        }

        return false;
    }

    private function isBulkOrderText(string $text): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach ((array) config('ai_banglish_lexicon.wholesale_keywords', []) as $kw) {
            $k = mb_strtolower(trim((string) $kw), 'UTF-8');
            if ($k !== '' && str_contains($lower, $k)) {
                return true;
            }
        }

        return false;
    }

    private function hasTwoPriorClarifications(int $businessId, int $conversationId): bool
    {
        if (! SchemaGuard::hasTable('ai_runs')) {
            return false;
        }
        $recent = AiRun::forBusiness($businessId)
            ->where('conversation_id', $conversationId)
            ->whereIn('final_action', ['sent', 'draft', 'fallback', 'shadow', 'handoff'])
            ->where('created_at', '>=', now()->subMinutes(15))
            ->orderByDesc('id')
            ->limit(2)
            ->get(['final_action', 'fallback_level', 'understanding_json']);

        if ($recent->count() < 2) {
            return false;
        }

        foreach ($recent as $r) {
            // Once a handoff already fired, do not lock the conversation in a permanent handoff loop.
            if ((string) $r->final_action === 'handoff') {
                return false;
            }
            $wasClarify = in_array((int) $r->fallback_level, [2, 3], true)
                || ! empty(($r->understanding_json ?? [])['needs_clarification']);
            if (! $wasClarify) {
                return false;
            }
        }

        return true;
    }

    /** True when the conversation has an open order draft OR a pre-courier order that can be safely modified/cancelled via OrderService. */
    private function hasModifiablePreCourierOrderOrDraft(int $businessId, Conversation $conv): bool
    {
        $state = (array) ($conv->state_data ?? []);
        if (! empty($state['ai_order_draft'])) {
            return true;
        }
        $lastOrderId = (int) ($state['ai_last_order']['order_id'] ?? 0);
        if ($lastOrderId > 0) {
            $ord = \App\Models\Order::where('business_id', $businessId)->find($lastOrderId);
            if ($ord && \App\Services\OrderService::isModifiableBeforeCourier($ord)) {
                return true;
            }
        }
        $phone = PhoneNormalizer::normalize((string) ($conv->customer_phone ?? ''));
        if ($phone !== '') {
            $ord = \App\Models\Order::where('business_id', $businessId)
                ->where('customer_phone', $phone)
                ->whereNotIn('status', ['Cancelled', 'Returned', 'Delivered'])
                ->latest('id')
                ->first();
            if ($ord && \App\Services\OrderService::isModifiableBeforeCourier($ord)) {
                return true;
            }
        }

        return false;
    }
}
