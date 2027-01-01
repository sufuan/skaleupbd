<?php

namespace App\Services\Ai;

use App\Models\ChatMessage;
use App\Models\Conversation;

/**
 * Deterministic Purchase Intent & Pure-Inquiry Guard (shared across ALL channels, text & voice).
 *
 * Enforces the core commerce rules:
 *  1. Information inquiry (price, delivery charge, delivery time, stock, COD, photo, authenticity)
 *     is NOT purchase intent — AI must NOT append unsolicited full address/phone requests.
 *  2. A bare address, area, or phone number WITHOUT prior/current customer purchase intent
 *     can NEVER authorize order creation (AI-generated questions cannot manufacture purchase intent).
 *  3. Explicit customer purchase intent ("দুই সেট নেব", "একটা পাঠিয়ে দেন", "অর্ডার করব") IS
 *     immediately recognized and proceeds smoothly without repetitive "আপনি কি নিবেন?" nagging.
 */
class PurchaseIntentClassifier
{
    /** @var list<string> */
    private const INQUIRY_ONLY_INTENTS = [
        'price',
        'stock',
        'size_color',
        'delivery',
        'delivery_time',
        'payment',
        'authenticity',
        'photo',
        'greeting',
        'general_question',
        'bargain',
        'discount',
        'return_refund',
        'order_status',
        'collect_info',
    ];

    /**
     * Evaluate whether the conversation currently has genuine customer purchase intent
     * OR is a pure information-inquiry turn.
     *
     * @param  array<string, mixed>|null  $understanding
     * @return array{
     *     is_pure_inquiry: bool,
     *     has_valid_purchase_intent: bool,
     *     is_explicit_non_purchase: bool,
     *     reason: string
     * }
     */
    public function evaluate(?Conversation $conversation, string $latestCustomerText, ?array $understanding = null): array
    {
        $text = trim($latestCustomerText);
        $lower = mb_strtolower($text, 'UTF-8');
        $intents = is_array($understanding) ? array_map('strtolower', (array) ($understanding['intents'] ?? [])) : [];
        $state = $conversation ? (array) ($conversation->state_data ?? []) : [];
        $convState = $conversation ? app(ConversationStateMachine::class)->current($conversation) : ConversationStateMachine::BROWSING;
        $hasActiveDraft = ! empty($state['ai_order_draft']['items']);

        // 1. Explicit non-purchase / refusal / deferral / meta-question ("আমি কিনব না", "পরে নেব", "অর্ডার করতে হলে কী কী লাগবে?")
        if ($this->isExplicitNonPurchase($lower)) {
            return [
                'is_pure_inquiry' => true,
                'has_valid_purchase_intent' => false,
                'is_explicit_non_purchase' => true,
                'reason' => 'explicit_non_purchase_or_meta_question',
            ];
        }

        // 2. Active verified order flow (already collecting details or awaiting confirmation from prior purchase intent)
        if ($hasActiveDraft || in_array($convState, [ConversationStateMachine::COLLECTING_INFO, ConversationStateMachine::AWAITING_CONFIRMATION], true)) {
            return [
                'is_pure_inquiry' => false,
                'has_valid_purchase_intent' => true,
                'is_explicit_non_purchase' => false,
                'reason' => 'active_order_flow',
            ];
        }

        // 3. Explicit purchase / order request in the CURRENT customer message
        if ($this->hasExplicitPurchasePhrase($lower)) {
            return [
                'is_pure_inquiry' => false,
                'has_valid_purchase_intent' => true,
                'is_explicit_non_purchase' => false,
                'reason' => 'explicit_purchase_in_current_turn',
            ];
        }

        // 3b. Complete checkout bundle alongside an active product focus:
        //     If the customer sends BOTH a valid 11-digit BD phone number AND an address/location
        //     (or already gave address earlier and now sends phone) while discussing a product,
        //     treat that as valid purchase intent (bare area-only without phone stays blocked!).
        $normDigits = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $hasValidPhoneNow = (bool) preg_match('/(?:\+?88)?01[3-9]\d{8}\b/', $normDigits);
        $hasAddressNowOrSaved = $this->looksLikeAddressFragment($lower)
            || ($conversation && (trim((string) ($conversation->customer_address ?? '')) !== '' || ! empty(($state['parsed_customer'] ?? [])['full_address'])));
        $hasProductFocus = ($conversation && ! empty($conversation->product_id))
            || ! empty($understanding['resolved_product_id']);
        if ($hasValidPhoneNow && $hasAddressNowOrSaved && $hasProductFocus && ! $this->looksLikePureQuestion($lower)) {
            return [
                'is_pure_inquiry' => false,
                'has_valid_purchase_intent' => true,
                'is_explicit_non_purchase' => false,
                'reason' => 'complete_checkout_details_with_product',
            ];
        }

        // 4. Check recent customer messages in this conversation (last 15 customer messages) for prior explicit purchase intent
        if ($conversation) {
            $recentCustomerBodies = ChatMessage::where('business_id', (int) $conversation->business_id)
                ->where('conversation_id', (int) $conversation->id)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->orderByDesc('id')
                ->limit(15)
                ->get(['body', 'meta']);

            foreach ($recentCustomerBodies as $m) {
                $body = trim((string) $m->body);
                if ($body === '' && ! empty(($m->meta ?? [])['transcript'])) {
                    $body = trim((string) $m->meta['transcript']);
                }
                if ($body === '') {
                    continue;
                }
                $bLower = mb_strtolower($body, 'UTF-8');
                if ($this->isExplicitNonPurchase($bLower)) {
                    break;
                }
                if ($this->hasExplicitPurchasePhrase($bLower)) {
                    return [
                        'is_pure_inquiry' => false,
                        'has_valid_purchase_intent' => true,
                        'is_explicit_non_purchase' => false,
                        'reason' => 'prior_customer_purchase_intent',
                    ];
                }
            }
        }

        // 5. Bare location/address/phone or short acknowledgement ("মিরপুর ১০, ঢাকা", "ঠিক আছে", "আচ্ছা") with NO prior purchase intent
        if ($this->looksLikeAddressOrAckOnly($lower)) {
            return [
                'is_pure_inquiry' => true,
                'has_valid_purchase_intent' => false,
                'is_explicit_non_purchase' => false,
                'reason' => 'address_or_ack_without_purchase_intent',
            ];
        }

        // 6. Pure inquiry intents (price, delivery, stock, size_color, payment, etc.) without place_order
        $hasPlaceOrder = in_array('place_order', $intents, true) || in_array('order_confirmation', $intents, true);
        if (! $hasPlaceOrder && ($intents === [] || array_diff($intents, self::INQUIRY_ONLY_INTENTS) === [])) {
            return [
                'is_pure_inquiry' => true,
                'has_valid_purchase_intent' => false,
                'is_explicit_non_purchase' => false,
                'reason' => 'pure_information_inquiry',
            ];
        }

        // 7. Even if LLM guessed `place_order`, require genuine evidence (never allow pure question/delivery/price query to pass as purchase intent!)
        if ($hasPlaceOrder && $this->looksLikePureQuestion($lower)) {
            return [
                'is_pure_inquiry' => true,
                'has_valid_purchase_intent' => false,
                'is_explicit_non_purchase' => false,
                'reason' => 'question_only_not_purchase_intent',
            ];
        }

        return [
            'is_pure_inquiry' => ! $hasPlaceOrder,
            'has_valid_purchase_intent' => $hasPlaceOrder,
            'is_explicit_non_purchase' => false,
            'reason' => $hasPlaceOrder ? 'llm_place_order_with_context' : 'no_purchase_intent',
        ];
    }

    /**
     * Quick check for ReplyValidator when Conversation model is not passed directly.
     *
     * @param  array<string, mixed>  $understanding
     */
    public function isPureInquiryMessage(array $understanding, string $latestCustomerText, bool $hasActiveOrderFlow = false): bool
    {
        if ($hasActiveOrderFlow) {
            return false;
        }
        $lower = mb_strtolower(trim($latestCustomerText), 'UTF-8');
        if ($lower === '') {
            return false;
        }
        if ($this->isExplicitNonPurchase($lower)) {
            return true;
        }
        if ($this->hasExplicitPurchasePhrase($lower)) {
            return false;
        }
        if ($this->looksLikePureQuestion($lower)) {
            return true;
        }
        $intents = array_map('strtolower', (array) ($understanding['intents'] ?? []));
        if (in_array('place_order', $intents, true) || in_array('order_confirmation', $intents, true)) {
            return false;
        }

        return $intents !== [] && array_diff($intents, self::INQUIRY_ONLY_INTENTS) === [];
    }

    public function isExplicitNonPurchase(string $lower): bool
    {
        // Conditional quality/completeness/date constraints are NOT purchase refusals!
        // e.g. "3 প্লিজ লাগবে আমার কম হলে কিন্তু আমি নেব না", "আগে আনলে নিতে পারব না", "ভালো না হলে নেব না"
        if (preg_match('/(?:কম\s*হলে|ভালো\s*না\s*হলে|খারাপ\s*হলে|পছন্দ\s*না\s*হলে|না\s*মিললে|আগে\s*আনলে|দেরি\s*হলে).{0,25}(?:নেব\s*না|নিব\s*না|নিতে\s*পারব\s*না)/iu', $lower)) {
            return false;
        }

        // Do NOT treat "জানতে চাচ্ছি" as non-purchase when the SAME message explicitly asks to order!
        if (preg_match('/অর্ডার\s*(?:করব|করতে\s*চাই|দিচ্ছি|করলাম|দিব)|বুক\s*(?:করুন|করেন)|পাঠিয়ে\s*(?:দেন|দিন)|পাঠিয়ে\s*(?:দেন|দিন)|\b(?:order\s+(?:korbo|dibo|korlam)|place\s+(?:an?\s+)?order)\b/iu', $lower)
            && ! preg_match('/অর্ডার\s*করব\s*না|কিনব\s*না|নেব\s*না|নিব\s*না/iu', $lower)) {
            return false;
        }

        return (bool) preg_match(
            '/কিনব\s*না|নেব\s*না|নিব\s*না|অর্ডার\s*করব\s*না|পরে\s*(?:নেব|নিব|কিনব|জানাব|বলব)|শুধু\s*(?:দাম|ডেলিভারি|চার্জ|তথ্য)?\s*জানতে\s*চাই|জানতে\s*চাচ্ছি|অর্ডার\s*করতে\s*হলে\s*কী\s*কী\s*লাগবে|অর্ডার\s*করার\s*নিয়ম|\b(don\'?t\s+want\s+to\s+(?:buy|order)|not\s+buying|just\s+asking|buy\s+later|pore\s+nibo|kinbo\s+na|nibo\s+na|shudhu\s+jante|how\s+to\s+order|order\s+korte\s+ki\s+ki\s+lagbe)\b/iu',
            $lower
        );
    }

    public function hasExplicitPurchasePhrase(string $lower): bool
    {
        if ($this->isExplicitNonPurchase($lower)) {
            return false;
        }
        // Exclude pure total-price questions ("দুই সেটের দাম কত?" / "ডেলিভারি চার্জসহ কত?")
        if (preg_match('/(?:দাম\s*কত|কত\s*টাকা|কত\s*পড়বে|কত\s*হবে|চার্জ\s*কত|how\s+much|what\s+is\s+the\s+(?:price|total))\s*\??$/iu', $lower)
            && ! preg_match('/অর্ডার|পাঠিয়ে|পাঠিয়ে|পাঠান|নিব|নিবো|নেব|নেবো|নিতে\s*চাই|বুক\s*কর|কনফার্ম|order|confirm|send\s+me|deliver\s+to/iu', $lower)) {
            return false;
        }

        return (bool) preg_match(
            '/অর্ডার\s*(?:করব|করবো|করলাম|দিচ্ছি|করতে\s*চাই|করতে\s*চাচ্ছি|দিতে\s*চাই|দিতে\s*চাচ্ছি|করে\s*দেন|করে\s*দিন|দেন|দিন|দিব|দিবো|নিব|নিবো|কনফার্ম)|বুক\s*(?:করুন|করেন|করে\s*দেন|করে\s*দিন)|ডেলিভারি\s*(?:দিন|দেন)|পাঠিয়ে\s*(?:দেন|দিন)|পাঠিয়ে\s*(?:দেন|দিন)|পাঠাইয়া\s*(?:দেন|দিন)|পাঠান|পাঠাবেন|আমি\s*.{0,30}(?:নিব|নিবো|নেব|নেবো|নিতে\s*চাই|নিতে\s*চাচ্ছি)|(?:এক|দুই|তিন|চার|পাঁচ|ছয়|ছয়|সাত|আট|নয়|নয়|দশ|\d+|[১-৯]+)\s*(?:টা|টি|পিস|পিছ|প্লিজ|সেট|কম্বো|প্যাকেট|জোড়া|জোড়া)\s*(?:দেন|দিন|নিব|নিবো|নেব|নেবো|নিতে\s*চাই|নিতে\s*চাচ্ছি|নিতাম|লাগবে|পাঠিয়ে|পাঠিয়ে|পাঠান)|কনফার্ম\s*(?:করেন|করুন|করে\s*দেন|করে\s*দিন)|(?:^|\s)(?:নিব|নিবো|নেব|নেবো)[!।.,\s]*$|\b(i\s+want\s+to\s+order|place\s+(?:an?\s+)?order|order\s+(?:korbo|korlam|dibo|korte\s+chai|dite\s+chai|kore\s+den|confirm|now)|confirm\s+(?:the\s+)?order|book\s+(?:koren|korun|now)|pathiye\s+den|pathan|ekta\s+nibo|duita\s+nibo|nibo|nebo|nite\s+chai|send\s+me)\b/iu',
            $lower
        );
    }

    public function looksLikePureQuestion(string $lower): bool
    {
        return (bool) preg_match(
            '/(?:ডেলিভারি|কুরিয়ার|চার্জ|খরচ|শখ|দাম|প্রাইস|কত\s*টাকা|কত\s*দিন|কবে\s*পাব|কতদিন|স্টক|আছে\s*কি|আছে\s*নাকি|সাইজ\s*আছে|কালার\s*আছে|ক্যাশ\s*অন|ফ্রি\s*নাকি|ডিসকাউন্ট|ছবি\s*দেন|পিক\s*দেন|সত্যি|কটনের|কাপড়|\b(delivery\s+charge|courier\s+charge|how\s+much|price|dam\s+koto|charge\s+koto|cod\s+ache|available|in\s+stock|how\s+many\s+days|koto\s+din)\b)/iu',
            $lower
        ) && ! $this->hasExplicitPurchasePhrase($lower);
    }

    private function looksLikeAddressOrAckOnly(string $lower): bool
    {
        if (preg_match('/^(?:আচ্ছা|ঠিক\s*আছে|ওকে|ধন্যবাদ|থ্যাংকস|হুম|জি|হ্যাঁ|ok|okay|accha|thik\s+ache|thanks|hm+|hmm+)[!।.,\s]*$/iu', $lower)) {
            return true;
        }
        // Short address/area reply without any purchase verb (e.g. "মিরপুর ১০, ঢাকা" or "ঢাকা, উত্তরা")
        if (mb_strlen($lower, 'UTF-8') <= 120
            && $this->looksLikeAddressFragment($lower)
            && ! $this->hasExplicitPurchasePhrase($lower)) {
            return true;
        }

        return false;
    }

    private function looksLikeAddressFragment(string $lower): bool
    {
        return (bool) preg_match('/ঢাকা|মিরপুর|উত্তরা|ধানমন্ডি|গুলশান|বনানী|বাড্ডা|রামপুরা|খিলগাঁও|যাত্রাবাড়ী|যাত্রাবাড়ী|বসুন্ধরা|চট্টগ্রাম|সিলেট|রাজশাহী|খুলনা|বরিশাল|রংপুর|ময়মনসিংহ|ময়মনসিংহ|গাজীপুর|নারায়ণগঞ্জ|নারায়ণগঞ্জ|কুমিল্লা|নোয়াখালী|নোয়াখালী|থানা|জেলা|গ্রাম|পোস্ট|রোড|বাসা|বাড়ি|বাড়ি|উপজেলা|বাজার|\b(dhaka|mirpur|uttara|dhanmondi|gulshan|banani|badda|rampura|chittagong|sylhet|rajshahi|khulna|gazipur|road|house|village|thana|district)\b/iu', $lower);
    }
}
