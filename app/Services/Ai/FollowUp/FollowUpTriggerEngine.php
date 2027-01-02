<?php

namespace App\Services\Ai\FollowUp;

use App\Models\AiFollowUp;
use App\Models\AiRun;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Order;
use App\Services\Ai\ConversationStateMachine;
use App\Services\Ai\SchemaGuard;
use Carbon\Carbon;

/**
 * Phase 7 — Structured Follow-up Trigger Engine.
 *
 * Distinguishes genuine follow-up opportunities from non-qualifying inactivity
 * (bare acknowledgments, clear rejections, opt-outs, completed purchases).
 * Every trigger carries an explicit type, reference, evidence, and optional
 * customer-requested timing.
 */
class FollowUpTriggerEngine
{
    /** @var list<string> Clear rejection phrases that must NEVER schedule a follow-up */
    private const REJECTION_PATTERNS = [
        '/লাগবে\s*না|দরকার\s*নেই|দরকার\s*নাই|কিনব\s*না|কিনবো\s*না|নিব\s*না|নেব\s*না|নেবো\s*না|অর্ডার\s*করব\s*না/u',
        '/\b(not\s+interested|no\s+thanks|no\s+thank\s+you|don\'t\s+want|do\s+not\s+want|never\s*mind|lagbe\s+na|kinbo\s+na|nibo\s+na|nebo\s+na)\b/iu',
    ];

    /** @var list<string> Opt-out phrases */
    private const OPT_OUT_PATTERNS = [
        '/^\s*(stop|unsubscribe|opt\s*out|cancel\s+messages)\s*[.!]?$/iu',
        '/বন্ধ\s*করো|বন্ধ\s*করুন|আর\s*মেসেজ\s*দিবেন\s*না|মেসেজ\s*দিবেন\s*না|মেসেজ\s*দেবেন\s*না|বিরক্ত\s*করবেন\s*না/u',
    ];

    /** @var list<string> Callback / explicit reminder request phrases */
    private const CALLBACK_PATTERNS = [
        '/মনে\s*করিয়ে\s*দেবেন|মনে\s*করিয়ে\s*দেবেন|যোগাযোগ\s*করবেন|কল\s*ব্যাক|মেসেজ\s*দিয়েন|মেসেজ\s*দিয়েন|নক\s*করবেন/u',
        '/\b(call\s*back|contact\s+me|remind\s+me|message\s+me\s+later|ping\s+me|knock\s+me|jogajog\s+korben)\b/iu',
    ];

    /** @var list<string> Customer requested more time / postponement */
    private const LATER_PATTERNS = [
        '/কালকে\s*(জানাব|জানাবো|নেব|নেবো|অর্ডার|কিনব|কথা)|আগামীকাল\s*(জানাব|জানাবো|অর্ডার|নেব|কিনব)|পরে\s*(জানাব|জানাবো|জানাচ্ছি|অর্ডার|কথা\s*বলব|নেব|নেবো|নিব)|একটু\s*(চিন্তা|ভেবে|পরে)|পরিবারকে\s*জিজ্ঞেস|বাসায়\s*কথা\s*বলে|বাসায়\s*কথা\s*বলে|দামটা\s*দেখে\s*জানাচ্ছি|এখন\s*ব্যস্ত\s*আছি/u',
        '/\b(decide\s+later|think\s+about\s+it|ask\s+my\s+family|order\s+tomorrow|let\s+you\s+know\s+later|check\s+and\s+tell|not\s+now|busy\s+now|after\s+a\s+few\s+hours|pore\s+janabo|pore\s+janacchi|kalke\s+janabo|kalke\s+order|ekhon\s+besto)\b/iu',
    ];

    /** @var list<string> Product/commerce interest signals */
    private const INTEREST_PATTERNS = [
        '/দাম|কত\s*টাকা|প্রাইস|সাইজ|কালার|রং|স্টক|আছে\s*কি|পাওয়া\s*যাবে|পাওয়া\s*যাবে|ডেলিভারি|চার্জ|ক্যাশ\s*অন|অগ্রিম|পেমেন্ট|ছবি|ডিজাইন|ডিটেইলস|কাপড়|কাপড়/u',
        '/\b(price|cost|size|color|colour|stock|available|availability|delivery|charge|cod|cash\s+on|payment|advance|details|photo|picture|design|fabric|koto|dam|ache\s+ki)\b/iu',
    ];

    /** @var array<string, int> Bengali word-to-number map for hour parsing */
    private const BN_HOURS = [
        'এক' => 1, 'দুই' => 2, 'দু' => 2, 'তিন' => 3, 'চার' => 4, 'পাঁচ' => 5,
        'ছয়' => 6, 'ছয়' => 6, 'সাত' => 7, 'আট' => 8, 'নয়' => 9, 'নয়' => 9,
        'দশ' => 10, 'এগারো' => 11, 'বারো' => 12, 'চব্বিশ' => 24,
    ];

    public function __construct(private readonly ConversationStateMachine $stateMachine) {}

    /**
     * Evaluate whether a conversation qualifies for an automatic follow-up trigger.
     *
     * @return array{
     *     triggered: bool,
     *     trigger_type: ?string,
     *     trigger_reference: ?string,
     *     trigger_reason: ?string,
     *     requested_delay_minutes: ?int,
     *     requested_at: ?Carbon,
     *     product_id: ?int,
     *     order_id: ?int,
     *     evidence: array<string, mixed>,
     *     skip_reason: ?string
     * }
     */
    public function evaluate(Conversation $conversation, ?string $timezone = null, ?Carbon $now = null): array
    {
        $biz = (int) $conversation->business_id;
        $clock = ($now ?? now())->copy();
        $tz = $timezone ?: FollowUpSettingsService::DEFAULT_TIMEZONE;

        $none = fn (string $reason): array => [
            'triggered' => false,
            'trigger_type' => null,
            'trigger_reference' => null,
            'trigger_reason' => null,
            'requested_delay_minutes' => null,
            'requested_at' => null,
            'product_id' => null,
            'order_id' => null,
            'evidence' => [],
            'skip_reason' => $reason,
        ];

        if ($biz <= 0) {
            return $none('invalid_business_id');
        }

        if (in_array(strtolower((string) $conversation->status), ['closed', 'archived'], true)) {
            return $none('conversation_closed');
        }

        $recentInbound = ChatMessage::where('business_id', $biz)
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->orderByDesc('id')
            ->limit(6)
            ->get(['id', 'body', 'created_at']);

        if ($recentInbound->isEmpty()) {
            return $none('no_customer_messages');
        }

        /** @var ChatMessage $latestInbound */
        $latestInbound = $recentInbound->first();
        $latestBody = trim((string) $latestInbound->body);
        $combinedRecent = trim($recentInbound->pluck('body')->implode(' '));

        // Hard negative guards: opt-out or clear rejection MUST NEVER trigger a sales follow-up.
        if ($this->matchesAny($latestBody, self::OPT_OUT_PATTERNS)) {
            return $none('customer_opted_out');
        }
        if ($this->matchesAny($latestBody, self::REJECTION_PATTERNS)) {
            return $none('customer_clearly_rejected');
        }

        $state = (array) ($conversation->state_data ?? []);
        $salesMemory = $this->stateMachine->getSalesMemory($conversation);
        $commerceState = $this->stateMachine->current($conversation);
        $draft = is_array($state['ai_order_draft'] ?? null) ? $state['ai_order_draft'] : [];
        $productId = $this->resolvePrimaryProductId($conversation, $draft, $salesMemory);
        $lastOrderId = ! empty($state['ai_last_order']['order_id']) ? (int) $state['ai_last_order']['order_id'] : null;

        // 1. Explicit callback / reminder request (highest explicit customer intent)
        if ($this->matchesAny($latestBody, self::CALLBACK_PATTERNS)) {
            [$delayMins, $reqAt] = $this->extractRequestedTiming($latestBody, $tz, $clock);

            return [
                'triggered' => true,
                'trigger_type' => AiFollowUp::TRIGGER_CALLBACK_REQUESTED,
                'trigger_reference' => 'msg:'.$latestInbound->id,
                'trigger_reason' => 'Customer explicitly asked to be contacted/reminded later.',
                'requested_delay_minutes' => $delayMins,
                'requested_at' => $reqAt,
                'product_id' => $productId,
                'order_id' => $lastOrderId,
                'evidence' => [
                    'latest_message_id' => (int) $latestInbound->id,
                    'matched' => 'callback_requested',
                    'commerce_state' => $commerceState,
                    'sales_stage' => $salesMemory['sales_stage'],
                ],
                'skip_reason' => null,
            ];
        }

        // 2. Customer requested more time ("কালকে জানাব", "পরে জানাব", "I'll ask my family", "10 hours later")
        if ($this->matchesAny($latestBody, self::LATER_PATTERNS) || $this->hasExplicitHourDelay($latestBody)) {
            [$delayMins, $reqAt] = $this->extractRequestedTiming($latestBody, $tz, $clock);

            return [
                'triggered' => true,
                'trigger_type' => AiFollowUp::TRIGGER_CUSTOMER_REQUESTED_LATER,
                'trigger_reference' => 'msg:'.$latestInbound->id,
                'trigger_reason' => 'Customer postponed purchase decision and requested more time.',
                'requested_delay_minutes' => $delayMins,
                'requested_at' => $reqAt,
                'product_id' => $productId,
                'order_id' => $lastOrderId,
                'evidence' => [
                    'latest_message_id' => (int) $latestInbound->id,
                    'matched' => 'customer_requested_later',
                    'commerce_state' => $commerceState,
                    'sales_stage' => $salesMemory['sales_stage'],
                ],
                'skip_reason' => null,
            ];
        }

        // 3. Abandoned order draft / checkout not completed
        $hasDraftItems = ! empty($draft['items']) || ! empty($draft['product_id']);
        $inCheckoutState = in_array($commerceState, [
            ConversationStateMachine::PRODUCT_CONFIRMED,
            ConversationStateMachine::COLLECTING_INFO,
            ConversationStateMachine::AWAITING_CONFIRMATION,
        ], true);

        if ($hasDraftItems || $inCheckoutState) {
            return [
                'triggered' => true,
                'trigger_type' => AiFollowUp::TRIGGER_ABANDONED_DRAFT,
                'trigger_reference' => 'draft:'.($productId ?: $latestInbound->id).':msg:'.$latestInbound->id,
                'trigger_reason' => 'Customer started an order draft or checkout without completing confirmation.',
                'requested_delay_minutes' => null,
                'requested_at' => null,
                'product_id' => $productId,
                'order_id' => null,
                'evidence' => [
                    'latest_message_id' => (int) $latestInbound->id,
                    'has_draft' => $hasDraftItems,
                    'commerce_state' => $commerceState,
                    'sales_stage' => $salesMemory['sales_stage'],
                ],
                'skip_reason' => null,
            ];
        }

        // 4. Customer already ordered -> check only post-purchase follow-up eligibility
        if ($commerceState === ConversationStateMachine::ORDERED || $commerceState === ConversationStateMachine::SHIPPED) {
            return $this->evaluatePostPurchase($conversation, $lastOrderId, $clock, $none);
        }

        // 5. Alternative interest (customer saw recommended alternative after objection/rejection and paused)
        if (
            ! empty($salesMemory['recommended_product_ids'])
            && (! empty($salesMemory['objections']) || ! empty($salesMemory['rejected_product_ids']))
        ) {
            return [
                'triggered' => true,
                'trigger_type' => AiFollowUp::TRIGGER_ALTERNATIVE_INTEREST,
                'trigger_reference' => 'alt:'.($productId ?: $latestInbound->id).':msg:'.$latestInbound->id,
                'trigger_reason' => 'Customer discussed objections and received product alternatives without purchasing.',
                'requested_delay_minutes' => null,
                'requested_at' => null,
                'product_id' => $productId,
                'order_id' => null,
                'evidence' => [
                    'latest_message_id' => (int) $latestInbound->id,
                    'recommended_product_ids' => $salesMemory['recommended_product_ids'],
                    'objections' => $salesMemory['objections'],
                    'sales_stage' => $salesMemory['sales_stage'],
                ],
                'skip_reason' => null,
            ];
        }

        // 6. Unresolved question (latest AI run ended in clarification/fallback >= 2 without handoff)
        if (SchemaGuard::hasTable('ai_runs')) {
            $latestRun = AiRun::forBusiness($biz)
                ->where('conversation_id', $conversation->id)
                ->latest('id')
                ->first(['id', 'final_action', 'fallback_level', 'understanding_json']);

            if ($latestRun && (string) $latestRun->final_action !== 'handoff') {
                $needsClarify = (int) ($latestRun->fallback_level ?? 0) >= 2
                    || ! empty(($latestRun->understanding_json ?? [])['needs_clarification']);
                if ($needsClarify && $this->looksLikeQuestion($latestBody)) {
                    return [
                        'triggered' => true,
                        'trigger_type' => AiFollowUp::TRIGGER_UNRESOLVED_QUESTION,
                        'trigger_reference' => 'run:'.$latestRun->id,
                        'trigger_reason' => 'Customer question received a fallback/clarification response without completion.',
                        'requested_delay_minutes' => null,
                        'requested_at' => null,
                        'product_id' => $productId,
                        'order_id' => null,
                        'evidence' => [
                            'latest_message_id' => (int) $latestInbound->id,
                            'ai_run_id' => (int) $latestRun->id,
                            'fallback_level' => (int) ($latestRun->fallback_level ?? 0),
                        ],
                        'skip_reason' => null,
                    ];
                }
            }
        }

        // 7. General product/commerce interest without purchase
        $hasMemoryInterest = $productId !== null
            || $salesMemory['product_preference'] !== null
            || $salesMemory['budget'] !== null
            || $salesMemory['color'] !== null
            || $salesMemory['size'] !== null
            || in_array($salesMemory['purchase_intent'], [
                ConversationStateMachine::PURCHASE_INTENT_CONSIDERING,
                ConversationStateMachine::PURCHASE_INTENT_READY,
            ], true);

        $hasTextInterest = $this->matchesAny($combinedRecent, self::INTEREST_PATTERNS);

        if ($hasMemoryInterest || $hasTextInterest) {
            return [
                'triggered' => true,
                'trigger_type' => AiFollowUp::TRIGGER_INTEREST_NO_PURCHASE,
                'trigger_reference' => 'interest:'.($productId ?: 0).':msg:'.$latestInbound->id,
                'trigger_reason' => 'Customer showed product/price/stock/delivery interest without completing purchase.',
                'requested_delay_minutes' => null,
                'requested_at' => null,
                'product_id' => $productId,
                'order_id' => null,
                'evidence' => [
                    'latest_message_id' => (int) $latestInbound->id,
                    'has_memory_interest' => $hasMemoryInterest,
                    'has_text_interest' => $hasTextInterest,
                    'commerce_state' => $commerceState,
                    'sales_stage' => $salesMemory['sales_stage'],
                ],
                'skip_reason' => null,
            ];
        }

        // 8. Check post-purchase eligibility if customer has a delivered historical order
        $postPurchase = $this->evaluatePostPurchase($conversation, $lastOrderId, $clock, $none);
        if ($postPurchase['triggered']) {
            return $postPurchase;
        }

        return $none('non_qualifying_inactivity');
    }

    /**
     * Parse customer-requested delay ("দশ ঘণ্টা পরে", "10 hours later", "কালকে", "tomorrow").
     *
     * @return array{0: ?int, 1: ?Carbon} [delay_minutes, explicit_timestamp]
     */
    public function extractRequestedTiming(string $text, string $timezone, Carbon $now): array
    {
        $normalized = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        // Numeric hour delay ("10 hours", "2 hrs", "১০ ঘণ্টা", "৩ ঘন্টা")
        if (preg_match('/(\d{1,2})\s*(?:hours?|hrs?|ঘণ্টা|ঘন্টা)/iu', $normalized, $m)) {
            $hours = max(1, min(72, (int) $m[1]));

            return [$hours * 60, null];
        }

        // Bengali word hour delay ("দশ ঘণ্টা", "দুই ঘন্টা")
        foreach (self::BN_HOURS as $word => $hours) {
            if (preg_match('/'.preg_quote($word, '/').'\s*(?:ঘণ্টা|ঘন্টা)/u', $text)) {
                return [$hours * 60, null];
            }
        }

        // Explicit tomorrow ("কালকে", "আগামীকাল", "tomorrow") -> next day 10:00 in seller's timezone
        if (preg_match('/কালকে|আগামীকাল|\btomorrow\b|\bkalke\b/iu', $text)) {
            $tomorrowMorning = $now->copy()->setTimezone($timezone)->addDay()->setTime(10, 0, 0)->setTimezone(config('app.timezone', 'UTC'));

            return [null, $tomorrowMorning];
        }

        return [null, null];
    }

    private function evaluatePostPurchase(Conversation $conversation, ?int $lastOrderId, Carbon $clock, callable $none): array
    {
        $biz = (int) $conversation->business_id;
        $postDays = (int) (app(FollowUpSettingsService::class)->forBusiness($biz)['post_purchase_days'] ?? 14);

        $orderQuery = Order::where('business_id', $biz)->where('status', 'Delivered');
        if ($lastOrderId) {
            $orderQuery->where('id', $lastOrderId);
        } elseif ($conversation->customer_id) {
            $orderQuery->where('customer_id', (int) $conversation->customer_id);
        } else {
            return $none('already_ordered_not_due_for_post_purchase');
        }

        $delivered = $orderQuery->with('items')->latest('id')->first();
        if (! $delivered) {
            return $none('no_delivered_order_for_post_purchase');
        }

        $refTime = $delivered->delivered_at ?? $delivered->updated_at ?? $delivered->created_at;
        if (! $refTime || $clock->lt(Carbon::parse($refTime)->addDays($postDays))) {
            return $none('post_purchase_too_recent');
        }

        $firstItem = $delivered->items->first();

        return [
            'triggered' => true,
            'trigger_type' => AiFollowUp::TRIGGER_POST_PURCHASE,
            'trigger_reference' => 'order:'.$delivered->id,
            'trigger_reason' => 'Previous delivered order is eligible for a relevant post-purchase check-in.',
            'requested_delay_minutes' => null,
            'requested_at' => null,
            'product_id' => $firstItem?->product_id ? (int) $firstItem->product_id : null,
            'order_id' => (int) $delivered->id,
            'evidence' => [
                'order_id' => (int) $delivered->id,
                'invoice_no' => (string) $delivered->invoice_no,
                'delivered_at' => Carbon::parse($refTime)->toIso8601String(),
            ],
            'skip_reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $salesMemory
     */
    private function resolvePrimaryProductId(Conversation $conversation, array $draft, array $salesMemory): ?int
    {
        if (! empty($draft['items'][0]['product_id'])) {
            return (int) $draft['items'][0]['product_id'];
        }
        if (! empty($draft['product_id'])) {
            return (int) $draft['product_id'];
        }
        if (! empty($conversation->product_id)) {
            return (int) $conversation->product_id;
        }
        $recommended = array_values(array_diff(
            (array) ($salesMemory['recommended_product_ids'] ?? []),
            (array) ($salesMemory['rejected_product_ids'] ?? [])
        ));
        if ($recommended !== []) {
            return (int) end($recommended);
        }

        return null;
    }

    private function hasExplicitHourDelay(string $text): bool
    {
        $norm = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (preg_match('/\d{1,2}\s*(?:hours?|hrs?|ঘণ্টা|ঘন্টা)/iu', $norm)) {
            return true;
        }
        foreach (array_keys(self::BN_HOURS) as $w) {
            if (preg_match('/'.preg_quote($w, '/').'\s*(?:ঘণ্টা|ঘন্টা)/u', $text)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeQuestion(string $text): bool
    {
        return str_contains($text, '?') || (bool) preg_match('/কী|কি|কত|কবে|কোথায়|কেমন|\b(what|how|when|where|which|can|does|is)\b/iu', $text);
    }

    /** @param list<string> $patterns */
    private function matchesAny(string $text, array $patterns): bool
    {
        if (trim($text) === '') {
            return false;
        }
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }
}
