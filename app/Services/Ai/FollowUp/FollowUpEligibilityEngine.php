<?php

namespace App\Services\Ai\FollowUp;

use App\Models\AiFollowUp;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Handoff;
use App\Models\Order;
use App\Models\SellerSetting;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\InboxQueryService;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\Zernio\WindowGuard;
use App\Services\ZernioService;
use Carbon\Carbon;

/**
 * Phase 7 — Authoritative Tenant-Safe Follow-up Eligibility & Anti-Spam Engine.
 *
 * Evaluated BOTH at scheduling time and immediately prior to delivery inside
 * ProcessAiFollowUpJob. Enforces:
 *   - Strict multi-tenant ownership (business_id on conversation, customer, follow-up)
 *   - Seller follow-up enabled switch, allowed triggers & channels
 *   - Customer opt-out & blacklist suppression
 *   - Active human handoff & staff takeover suppression
 *   - Completed purchase & cancelled-order conflict suppression
 *   - Anti-spam caps (per-conversation, per-customer 7d, per-seller daily, min interval)
 *   - Genuine channel connection availability & platform messaging window (WindowGuard)
 *   - Seller timezone quiet hours (with clean deferral timestamp)
 */
class FollowUpEligibilityEngine
{
    public function __construct(
        private readonly FollowUpSettingsService $followUpSettings,
        private readonly SellerAiSettingsService $sellerAiSettings,
        private readonly PolicyEngine $policyEngine,
        private readonly WindowGuard $windowGuard,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Evaluate full eligibility for scheduling or executing a follow-up.
     *
     * @param  bool  $checkChannelForDelivery  When true (delivery time), requires a live connected channel & open messaging window.
     * @return array{
     *     eligible: bool,
     *     status: string,
     *     reason: ?string,
     *     defer_until: ?Carbon,
     *     checks: array<string, bool>
     * }
     */
    public function evaluate(
        int $businessId,
        Conversation $conversation,
        string $triggerType,
        ?AiFollowUp $followUp = null,
        ?Carbon $now = null,
        bool $checkChannelForDelivery = true,
        ?int $productId = null,
        ?int $orderId = null,
        ?Carbon $triggerSince = null,
    ): array {
        $clock = ($now ?? now())->copy();
        $checks = [];

        $deny = fn (string $status, string $reason, ?Carbon $deferUntil = null): array => [
            'eligible' => false,
            'status' => $status,
            'reason' => $reason,
            'defer_until' => $deferUntil,
            'checks' => $checks,
        ];

        // 1. Strict tenant ownership
        if ($businessId <= 0 || (int) $conversation->business_id !== $businessId) {
            $checks['tenant_ownership'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'tenant_mismatch');
        }
        if ($followUp !== null && (int) $followUp->business_id !== $businessId) {
            $checks['tenant_ownership'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'tenant_mismatch');
        }
        $linkedCustomerId = $followUp?->customer_id ?: ($conversation->customer_id ? (int) $conversation->customer_id : null);
        if ($linkedCustomerId !== null) {
            $custExists = Customer::where('business_id', $businessId)->whereKey($linkedCustomerId)->exists();
            if (! $custExists) {
                $checks['tenant_ownership'] = false;

                return $deny(AiFollowUp::STATUS_SUPPRESSED, 'foreign_customer_mismatch');
            }
        }
        $checks['tenant_ownership'] = true;

        // 2. Seller follow-up settings enabled + trigger/channel allowlists
        $cfg = $this->followUpSettings->forBusiness($businessId);
        if (! ($cfg['enabled'] ?? false)) {
            $checks['seller_followup_enabled'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'seller_followup_disabled');
        }
        $checks['seller_followup_enabled'] = true;

        if (! in_array($triggerType, (array) ($cfg['allowed_triggers'] ?? []), true)) {
            $checks['trigger_allowed'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'trigger_type_disabled');
        }
        $checks['trigger_allowed'] = true;

        $channel = InboxQueryService::normalizeChannel($conversation->channel);
        if (! in_array($channel, (array) ($cfg['allowed_channels'] ?? []), true)) {
            $checks['channel_allowed_by_seller'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'channel_disabled_by_seller');
        }
        $checks['channel_allowed_by_seller'] = true;

        // 3. Conversation open check
        if (in_array(strtolower((string) $conversation->status), ['closed', 'archived'], true)) {
            $checks['conversation_open'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'conversation_closed');
        }
        $checks['conversation_open'] = true;

        // 4. Global/shop panic & AI mode check
        $globalAuto = (array) $this->settings->get('ai.autonomy', []);
        $shopAuto = (array) $this->settings->get("ai.{$businessId}.autonomy", []);
        if (! empty($globalAuto['panic']) || ! empty($shopAuto['panic']) || $this->sellerAiSettings->isForceLegacyAll()) {
            $checks['panic_switches_clear'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'ai_panic_or_emergency_stop');
        }
        $sellerSetting = $this->sellerAiSettings->forBusiness($businessId);
        $effectiveMode = $this->policyEngine->effectiveAiMode($businessId, $sellerSetting, $channel, $conversation);
        if ($effectiveMode === 'off') {
            $checks['panic_switches_clear'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'ai_mode_off');
        }
        $checks['panic_switches_clear'] = true;

        // 5. Customer opt-out check (column + latest inbound message scan)
        if (SchemaGuard::hasColumn('conversations', 'ai_opted_out_at') && $conversation->ai_opted_out_at !== null) {
            $checks['customer_not_opted_out'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'customer_opted_out');
        }
        $latestInboundText = (string) (ChatMessage::where('business_id', $businessId)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->latest('id')
            ->value('body') ?? '');
        if ($latestInboundText !== '' && preg_match('/^\s*(stop|unsubscribe|opt\s*out)\s*[.!]?$|বন্ধ\s*করো|বন্ধ\s*করুন|আর\s*মেসেজ\s*দিবেন\s*না|মেসেজ\s*দিবেন\s*না/iu', $latestInboundText)) {
            $checks['customer_not_opted_out'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'customer_opted_out');
        }
        $checks['customer_not_opted_out'] = true;

        // 6. Customer blacklist / block check
        $normPhone = PhoneNormalizer::normalize((string) ($conversation->customer_phone ?? ''));
        $isBlacklisted = false;
        if ($linkedCustomerId !== null) {
            $isBlacklisted = Customer::where('business_id', $businessId)->whereKey($linkedCustomerId)->where('is_blacklisted', true)->exists();
        }
        if (! $isBlacklisted && $normPhone !== '') {
            $isBlacklisted = Customer::where('business_id', $businessId)
                ->whereIn('phone', PhoneNormalizer::variants($normPhone))
                ->where('is_blacklisted', true)
                ->exists();
        }
        if ($isBlacklisted) {
            $checks['customer_not_blocked'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'customer_blacklisted');
        }
        $checks['customer_not_blocked'] = true;

        // 7. Human handoff & staff takeover protection
        if ((bool) $conversation->ai_paused) {
            $checks['no_human_takeover'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'conversation_human_paused');
        }
        if ($this->policyEngine->recentHumanTakeoverUntil($conversation) !== null) {
            $checks['no_human_takeover'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, 'recent_human_takeover');
        }
        if (! empty($cfg['pause_on_handoff'])) {
            $hasOpenHandoff = SchemaGuard::hasTable('handoffs')
                && Handoff::forBusiness($businessId)
                    ->where('conversation_id', $conversation->id)
                    ->whereIn('status', ['open', 'claimed'])
                    ->exists();
            if ((bool) $conversation->needs_human || $hasOpenHandoff) {
                $checks['no_human_takeover'] = false;

                return $deny(AiFollowUp::STATUS_SUPPRESSED, 'human_handoff_active');
            }
        }
        $checks['no_human_takeover'] = true;

        // 8. Completed purchase / cancelled order conflict check
        $orderCheck = $this->checkOrderConflict($businessId, $conversation, $triggerType, $followUp, $productId, $orderId, $triggerSince);
        if (! $orderCheck['ok']) {
            $checks['no_order_conflict'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, (string) $orderCheck['reason']);
        }
        $checks['no_order_conflict'] = true;

        // 9. Frequency & anti-spam limits (per-conversation, per-customer 7d, per-seller daily, min interval)
        $spamCheck = $this->checkAntiSpamLimits($businessId, $conversation, $cfg, $clock, $followUp?->id, $linkedCustomerId, $normPhone);
        if (! $spamCheck['ok']) {
            $checks['anti_spam_limits'] = false;

            return $deny(AiFollowUp::STATUS_SUPPRESSED, (string) $spamCheck['reason']);
        }
        $checks['anti_spam_limits'] = true;

        // 10. Channel connection & messaging window enforcement
        $channelCheck = $this->checkChannelPolicy($businessId, $conversation, $channel, $clock, $checkChannelForDelivery);
        if (! $channelCheck['ok']) {
            $checks['channel_policy'] = false;

            return $deny(AiFollowUp::STATUS_BLOCKED, (string) $channelCheck['reason']);
        }
        $checks['channel_policy'] = true;

        // 11. Seller quiet hours check (defers rather than hard-suppressing!)
        if ($checkChannelForDelivery && $this->isInQuietHours($clock, $cfg)) {
            $checks['outside_quiet_hours'] = false;

            return $deny(AiFollowUp::STATUS_PENDING, 'deferred_quiet_hours', $this->nextAllowedTime($clock, $cfg));
        }
        $checks['outside_quiet_hours'] = true;

        return [
            'eligible' => true,
            'status' => 'eligible',
            'reason' => null,
            'defer_until' => null,
            'checks' => $checks,
        ];
    }

    /**
     * Check whether a given Carbon time falls inside seller's configured quiet hours.
     *
     * @param  array<string, mixed>  $cfg
     */
    public function isInQuietHours(Carbon $time, array $cfg): bool
    {
        $qh = (array) ($cfg['quiet_hours'] ?? []);
        if (empty($qh['enabled'])) {
            return false;
        }
        $tz = (string) ($cfg['timezone'] ?? FollowUpSettingsService::DEFAULT_TIMEZONE);
        $local = $time->copy()->setTimezone($tz);
        $nowHm = $local->format('H:i');
        $start = (string) ($qh['start'] ?? '22:00');
        $end = (string) ($qh['end'] ?? '09:00');

        if ($start === $end) {
            return false;
        }
        if ($start < $end) {
            return $nowHm >= $start && $nowHm < $end;
        }

        // Overnight quiet window (e.g., 22:00 -> 09:00)
        return $nowHm >= $start || $nowHm < $end;
    }

    /**
     * Adjust a target scheduled timestamp forward to the end of quiet hours if it lands inside quiet hours.
     *
     * @param  array<string, mixed>  $cfg
     */
    public function nextAllowedTime(Carbon $candidate, array $cfg): Carbon
    {
        if (! $this->isInQuietHours($candidate, $cfg)) {
            return $candidate->copy();
        }
        $tz = (string) ($cfg['timezone'] ?? FollowUpSettingsService::DEFAULT_TIMEZONE);
        $qh = (array) ($cfg['quiet_hours'] ?? []);
        $start = (string) ($qh['start'] ?? '22:00');
        $end = (string) ($qh['end'] ?? '09:00');
        [$endH, $endM] = array_map('intval', explode(':', $end));

        $local = $candidate->copy()->setTimezone($tz);
        $nowHm = $local->format('H:i');
        if ($start > $end && $nowHm >= $start) {
            $local->addDay();
        }
        $local->setTime($endH, $endM, 0);

        return $local->setTimezone(config('app.timezone', 'UTC'));
    }

    /** @return array{ok: bool, reason: ?string} */
    private function checkOrderConflict(
        int $businessId,
        Conversation $conversation,
        string $triggerType,
        ?AiFollowUp $followUp,
        ?int $productId,
        ?int $orderId,
        ?Carbon $triggerSince,
    ): array {
        $prePurchaseTriggers = [
            AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE,
            AiFollowUp::TRIGGER_ABANDONED_DRAFT,
            AiFollowUp::TRIGGER_CUSTOMER_REQUESTED_LATER,
            AiFollowUp::TRIGGER_ALTERNATIVE_INTEREST,
            AiFollowUp::TRIGGER_UNRESOLVED_QUESTION,
        ];

        $state = (array) ($conversation->state_data ?? []);
        $effectiveOrderId = $orderId ?? $followUp?->order_id ?? (! empty($state['ai_last_order']['order_id']) ? (int) $state['ai_last_order']['order_id'] : null);
        $effectiveProductId = $productId ?? $followUp?->product_id;

        if ($triggerType === AiFollowUp::TRIGGER_POST_PURCHASE) {
            if ($effectiveOrderId) {
                $ord = Order::where('business_id', $businessId)->find($effectiveOrderId);
                if (! $ord || in_array((string) $ord->status, ['Cancelled', 'Returned'], true)) {
                    return ['ok' => false, 'reason' => 'order_cancelled_or_returned'];
                }
            }

            return ['ok' => true, 'reason' => null];
        }

        // If a follow-up explicitly targeted an order that has since been cancelled/returned, suppress it.
        if ($followUp?->order_id) {
            $linked = Order::where('business_id', $businessId)->find((int) $followUp->order_id);
            if ($linked && in_array((string) $linked->status, ['Cancelled', 'Returned'], true)) {
                return ['ok' => false, 'reason' => 'order_cancelled_irrelevant'];
            }
        }

        if (! in_array($triggerType, $prePurchaseTriggers, true)) {
            return ['ok' => true, 'reason' => null];
        }

        $since = $triggerSince ?? $followUp?->created_at ?? $conversation->first_inbound_at ?? $conversation->created_at;
        $normPhone = PhoneNormalizer::normalize((string) ($conversation->customer_phone ?? ''));

        $orderQuery = Order::where('business_id', $businessId)
            ->whereNotIn('status', ['Cancelled', 'Returned']);

        if ($since) {
            $orderQuery->where('created_at', '>=', Carbon::parse($since)->subMinutes(1));
        }

        $matchedCustomerScope = false;
        $orderQuery->where(function ($q) use ($conversation, $normPhone, $effectiveOrderId, &$matchedCustomerScope) {
            if ($conversation->customer_id) {
                $q->orWhere('customer_id', (int) $conversation->customer_id);
                $matchedCustomerScope = true;
            }
            if ($normPhone !== '') {
                $q->orWhereIn('customer_phone', PhoneNormalizer::variants($normPhone));
                $matchedCustomerScope = true;
            }
            if ($effectiveOrderId) {
                $q->orWhere('id', $effectiveOrderId);
                $matchedCustomerScope = true;
            }
        });

        if (! $matchedCustomerScope) {
            return ['ok' => true, 'reason' => null];
        }

        $recentOrders = $orderQuery->with('items')->latest('id')->limit(5)->get();
        if ($recentOrders->isEmpty()) {
            return ['ok' => true, 'reason' => null];
        }

        // If a specific product was discussed, suppress if that product (or any order after draft) was ordered.
        foreach ($recentOrders as $ord) {
            if ($triggerType === AiFollowUp::TRIGGER_ABANDONED_DRAFT || $effectiveProductId === null) {
                return ['ok' => false, 'reason' => 'already_purchased'];
            }
            $boughtProduct = $ord->items->contains(fn ($it) => (int) $it->product_id === (int) $effectiveProductId);
            if ($boughtProduct) {
                return ['ok' => false, 'reason' => 'already_purchased'];
            }
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array{ok: bool, reason: ?string}
     */
    private function checkAntiSpamLimits(
        int $businessId,
        Conversation $conversation,
        array $cfg,
        Carbon $clock,
        ?int $excludeFollowUpId,
        ?int $customerId,
        string $normPhone,
    ): array {
        if (! SchemaGuard::hasTable('ai_follow_ups')) {
            return ['ok' => true, 'reason' => null];
        }

        $sentStatuses = [AiFollowUp::STATUS_SENT, AiFollowUp::STATUS_DELIVERED];

        // 1. Per-conversation limit
        $convSent = AiFollowUp::forBusiness($businessId)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', $sentStatuses)
            ->when($excludeFollowUpId, fn ($q) => $q->where('id', '!=', $excludeFollowUpId))
            ->count();
        if ($convSent >= (int) ($cfg['max_per_conversation'] ?? 2)) {
            return ['ok' => false, 'reason' => 'max_per_conversation_reached'];
        }

        // 2. Minimum interval between follow-ups on this conversation
        $minMins = (int) ($cfg['min_interval_minutes'] ?? 30);
        $lastSent = AiFollowUp::forBusiness($businessId)
            ->where('conversation_id', $conversation->id)
            ->whereIn('status', $sentStatuses)
            ->when($excludeFollowUpId, fn ($q) => $q->where('id', '!=', $excludeFollowUpId))
            ->latest('sent_at')
            ->first(['sent_at']);
        if ($lastSent?->sent_at && $clock->lt(Carbon::parse($lastSent->sent_at)->addMinutes($minMins))) {
            return ['ok' => false, 'reason' => 'min_interval_not_elapsed'];
        }

        // 3. Per-customer 7-day limit (scoped strictly to $businessId!)
        $custLimit = (int) ($cfg['max_per_customer_7d'] ?? 4);
        $custConvIds = [$conversation->id];
        if ($customerId !== null) {
            $more = Conversation::where('business_id', $businessId)->where('customer_id', $customerId)->pluck('id')->all();
            $custConvIds = array_values(array_unique(array_merge($custConvIds, $more)));
        } elseif ($normPhone !== '') {
            $more = Conversation::where('business_id', $businessId)
                ->whereIn('customer_phone', PhoneNormalizer::variants($normPhone))
                ->pluck('id')->all();
            $custConvIds = array_values(array_unique(array_merge($custConvIds, $more)));
        }

        $custSent7d = AiFollowUp::forBusiness($businessId)
            ->whereIn('conversation_id', $custConvIds)
            ->whereIn('status', $sentStatuses)
            ->where('sent_at', '>=', $clock->copy()->subDays(7))
            ->when($excludeFollowUpId, fn ($q) => $q->where('id', '!=', $excludeFollowUpId))
            ->count();
        if ($custSent7d >= $custLimit) {
            return ['ok' => false, 'reason' => 'max_per_customer_limit_reached'];
        }

        // 4. Per-seller daily limit (in seller's timezone!)
        $tz = (string) ($cfg['timezone'] ?? FollowUpSettingsService::DEFAULT_TIMEZONE);
        $dayStartUtc = $clock->copy()->setTimezone($tz)->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
        $dailySent = AiFollowUp::forBusiness($businessId)
            ->whereIn('status', $sentStatuses)
            ->where('sent_at', '>=', $dayStartUtc)
            ->when($excludeFollowUpId, fn ($q) => $q->where('id', '!=', $excludeFollowUpId))
            ->count();
        if ($dailySent >= (int) ($cfg['daily_seller_limit'] ?? 50)) {
            return ['ok' => false, 'reason' => 'daily_seller_limit_reached'];
        }

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Enforce genuine channel connection & platform messaging window restrictions.
     * Never invents or assumes a channel connection exists.
     *
     * @return array{ok: bool, reason: ?string}
     */
    private function checkChannelPolicy(
        int $businessId,
        Conversation $conversation,
        string $channel,
        Carbon $clock,
        bool $requireConnected,
    ): array {
        // 1. Messaging window enforcement (strict 24h Meta/WA, 48h + 8-msg cap TikTok)
        $windowDecision = $this->windowGuard->check($conversation, false, $clock);
        if (! $windowDecision->allowed) {
            return ['ok' => false, 'reason' => 'channel_window_closed:'.$windowDecision->reason];
        }

        if (! $requireConnected) {
            return ['ok' => true, 'reason' => null];
        }

        // 2. Genuine channel connection verification (never attempt delivery without a live connected row!)
        $isLiveConnected = fn (?ChannelConnection $c): bool => $c !== null
            && $c->isLive()
            && ! in_array((string) $c->status, ['disconnected', 'error', 'unsupported'], true);

        if ($channel === 'whatsapp') {
            $hasWaDirect = app(WhatsAppSender::class)->hasActiveAccount($businessId);
            $hasWaConn = SchemaGuard::hasTable('channel_connections')
                && $isLiveConnected(ChannelConnection::forBusiness($businessId, 'whatsapp'));
            if (! $hasWaDirect && ! $hasWaConn) {
                return ['ok' => false, 'reason' => 'channel_not_connected'];
            }

            return ['ok' => true, 'reason' => null];
        }

        if ($channel === 'tiktok') {
            $ttEnabled = SchemaGuard::hasTable('seller_settings')
                && SchemaGuard::hasColumn('seller_settings', 'tiktok_enabled')
                && (bool) (SellerSetting::forBusiness($businessId)->value('tiktok_enabled') ?? false);
            if (! $ttEnabled) {
                return ['ok' => false, 'reason' => 'tiktok_disabled_for_seller'];
            }
            if (app(\App\Services\Zernio\ZernioClient::class)->isBillingBlocked()) {
                return ['ok' => false, 'reason' => 'billing_blocked'];
            }
            $hasTtConn = $this->hasLiveZernioPlatform($businessId, 'tiktok');
            if (! $hasTtConn) {
                return ['ok' => false, 'reason' => 'channel_not_connected'];
            }

            return ['ok' => true, 'reason' => null];
        }

        if ($channel === 'instagram') {
            $hasIgDirect = SchemaGuard::hasTable('channel_connections')
                && $isLiveConnected(ChannelConnection::forBusiness($businessId, 'instagram'));
            $hasIgZernio = ! app(\App\Services\Zernio\ZernioClient::class)->isBillingBlocked()
                && $this->hasLiveZernioPlatform($businessId, 'instagram');
            if (! $hasIgDirect && ! $hasIgZernio) {
                return ['ok' => false, 'reason' => 'channel_unsupported_or_not_connected'];
            }

            return ['ok' => true, 'reason' => null];
        }

        // Facebook Messenger (direct Meta connection OR Zernio Messenger connection)
        $hasFbDirect = SchemaGuard::hasTable('channel_connections')
            && $isLiveConnected(ChannelConnection::forBusiness($businessId, 'facebook'));
        $hasFbZernio = ! app(\App\Services\Zernio\ZernioClient::class)->isBillingBlocked()
            && $this->hasLiveZernioPlatform($businessId, 'facebook');
        if (! $hasFbDirect && ! $hasFbZernio) {
            return ['ok' => false, 'reason' => 'channel_not_connected'];
        }

        return ['ok' => true, 'reason' => null];
    }

    private function hasLiveZernioPlatform(int $businessId, string $platform): bool
    {
        if (! SchemaGuard::hasTable('channel_connections')) {
            return false;
        }

        return ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->where('status', '!=', 'disconnected')
            ->get()
            ->contains(function (ChannelConnection $c) use ($platform) {
                if (! $c->isLive() || in_array((string) $c->status, ['error', 'unsupported'], true)) {
                    return false;
                }
                $p = strtolower(trim((string) (($c->meta ?? [])['platform'] ?? 'facebook')));

                return $p === $platform;
            });
    }
}
