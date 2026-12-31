<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\KnowledgeEntry;
use App\Models\Product;
use App\Models\ShopPolicy;
use App\Services\Ai\SchemaGuard;

/**
 * Full-context Rural Bangladeshi AI Sales Assistant Brain.
 *
 * Designed specifically for rural TikTok / Facebook buyers who write in regional
 * Bangla, broken spellings, multi-part messages, Banglish, Bangla digits, or
 * voice transcripts.
 *
 * Architecture:
 *  1. Hard deterministic safety guards first (profanity/abuse -> silent human flag,
 *     explicit order confirmation of a live summary -> OrderService via RuleBrainService).
 *  2. Deterministic 5-field extraction & state merge (RuralAddressParser: real name,
 *     11-digit BD phone, village/area, thana/upazila, district + ambiguity detection).
 *  3. Full-context LLM JSON call on fast `light` model (reading conversation history,
 *     product details + ai_specs, shop settings & policies) returning:
 *     {"intents":[], "collected":{"name":"","phone":"","village":"","thana":"","district":""},
 *      "missing":[], "confidence":0.0, "needs_human":false, "send_product_photos":false, "reply":""}
 *  4. Code ALWAYS verifies every price, delivery charge, total, fixed-price/negotiation
 *     floor, and 5-field order gate — LLM can NEVER invent numbers or bypass rules.
 *  5. Instant deterministic Bangla fallback guarantees crisp, warm, accurate replies
 *     even when heavy/light LLM is unavailable or fails verification.
 */
class RuralAiReplyBrain
{
    /** Profanity / abuse lexicon — ZERO price pitch, silent human flag. */
    private const ABUSE_PATTERNS = [
        'গুয়া', 'গুয়া', 'গুয়ার', 'গুয়ার', 'শালা', 'শালার', 'হালার', 'হালা',
        'বালের', 'বাল ', 'মাদারচোদ', 'চোদা', 'চুদ', 'খানকি', 'মাগি', 'কুত্তার',
        'হারামজাদা', 'হারামি', 'শুয়োরের', 'শুয়োরের', 'লাথি', 'ব্লক মাইরা',
        'fuck', 'bitch', 'bastard', 'motherfucker', 'madarchod', 'haramjada', 'shala',
    ];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly NegotiationService $negotiation,
        private readonly AiTalkerService $talker,
        private readonly RuralAddressParser $addressParser,
    ) {}

    /**
     * Decide whether RuralAiReplyBrain should handle this incoming turn.
     * Always handles TikTok conversations (primary rural buyer channel), and also
     * handles rural/Bangla product-detail questions, profanity, impatience, emoji-only,
     * and messy/ambiguous rural addresses on any channel.
     */
    public function shouldHandle(Conversation $conversation, string $text): bool
    {
        if (strtolower((string) $conversation->channel) === 'tiktok') {
            return true;
        }
        if ($this->isEmojiOnly($text)) {
            return true;
        }
        if ($this->detectProductDetailQuestions($text) !== []) {
            return true;
        }
        if ($this->addressParser->isAmbiguousAddress($text)) {
            return true;
        }

        return false;
    }

    /**
     * Produce the AI reply (or null for silent abuse/off) for an incoming turn.
     *
     * @param  array<string, mixed>  $auto  Resolved autonomy array from RuleBrainService::autonomy()
     * @param  array<string, mixed>  $opts  Optional flags (e.g. 'incoming_id', 'disable_llm')
     */
    public function handle(
        Conversation $conversation,
        string $text,
        array $auto,
        RuleBrainService $brain,
        array $opts = [],
    ): ?ChatMessage {
        $startedAt = microtime(true);
        $biz = (int) $conversation->business_id;
        $channel = strtolower((string) ($conversation->channel ?: 'facebook'));
        $rawMode = (string) ($auto[$channel] ?? 'draft');
        if ($rawMode === 'off') {
            return null;
        }

        $trimmed = trim($text);
        $state = (array) ($conversation->state_data ?? []);

        // 1. HARD SAFETY: Profanity / abuse -> ZERO price pitch, flag human silently.
        // Once a thread is flagged for abuse while needs_human is still up, stay silent on follow-ups too!
        if ($this->isAbuse($trimmed) || (! empty($state['abuse_flagged']) && $conversation->needs_human)) {
            $state['abuse_flagged'] = true;
            $conversation->state_data = $state;
            $conversation->needs_human = true;
            $conversation->save();
            $this->logActivity($biz, $conversation, 'abuse_handover', 'Profanity/abuse detected — silent human flag, no pitch');

            return null;
        }

        // 1b. Per-seller v2 Commerce feature flag + active human takeover pause (Owner Revision #1 & #6)
        $v2Enabled = app(\App\Services\Ai\SellerAiSettingsService::class)->isV2CommerceEnabled($biz);
        $stateMachine = app(\App\Services\Ai\ConversationStateMachine::class);
        if ($v2Enabled) {
            $pauseMins = max(5, (int) config('ai_commerce.human_takeover.pause_minutes', 30));
            $recentSellerMsgs = $this->recentHumanMessages($conversation, $pauseMins);
            if ($recentSellerMsgs !== [] && ! $this->isBargainQuery($trimmed, null)) {
                $this->logActivity($biz, $conversation, 'human_takeover_paused', 'Seller replied recently — AI stayed paused');

                return null;
            }
        }

        // 1c. Pending image confirmation gate (Section 2): customer answering "এটাই কি চাচ্ছেন? (হ্যাঁ / না)"
        $imageConfirm = is_array($state['image_confirm'] ?? null) ? $state['image_confirm'] : null;
        if ($imageConfirm !== null && ! empty($imageConfirm['product_id'])) {
            $ynImg = $this->yesNo($trimmed);
            if ($ynImg === true) {
                $confirmedProd = Product::where('business_id', $biz)->find((int) $imageConfirm['product_id']);
                unset($state['image_confirm'], $state['last_image_verdict']);
                $conversation->state_data = $state;
                if ($confirmedProd) {
                    $conversation->product_id = $confirmedProd->id;
                    $conversation->focus_at = now();
                    $stateMachine->transition($conversation, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
                    $conversation->save();
                    [$inC, $outC] = $this->deliveryCharges($biz);
                    $breakdown = $this->formatPriceDeliveryBreakdown($confirmedProd->effectivePrice(), $inC, $outC, (string) (($state['rural_collected'] ?? [])['district'] ?? ''));

                    return $this->persistOutgoing(
                        $conversation,
                        "ধন্যবাদ! {$confirmedProd->name} — {$breakdown}। কতগুলো নিতে চাচ্ছেন এবং অর্ডার করতে আপনার নাম, মোবাইল নম্বর, গ্রাম, থানা ও জেলা জানালে অর্ডার তৈরি করে দিচ্ছি।",
                        $rawMode,
                        false,
                        ['kind' => 'image_confirmed_next_step', 'product_id' => $confirmedProd->id, 'brain' => 'rural_ai'],
                        $startedAt
                    );
                }
            } elseif ($ynImg === false) {
                unset($state['image_confirm']);
                $conversation->product_id = null;
                $conversation->state_data = $state;
                $stateMachine->transition($conversation, \App\Services\Ai\ConversationStateMachine::BROWSING, false);
                $conversation->save();

                return $this->persistOutgoing(
                    $conversation,
                    'ঠিক আছে, দুঃখিত! আপনি ঠিক কোন পণ্যটি খুঁজছেন নাম বা আরেকটি পরিষ্কার ছবি দিলে সাহায্য করতে পারব।',
                    $rawMode,
                    false,
                    ['kind' => 'image_confirm_rejected', 'brain' => 'rural_ai'],
                    $startedAt
                );
            }
        }

        // 1d. Recent unmatched image guard (Section 2): if customer just sent an unrelated photo (e.g. trousers)
        // and follows up with "এটা আছে?", NEVER auto-pick $products[0] and say "আছে"!
        $recentUnmatchedImage = ($state['last_image_verdict'] ?? null) === 'NOT_FOUND'
            && ! empty($state['last_image_at'])
            && (now()->timestamp - (int) $state['last_image_at']) <= 600;

        // 2. Resolve shop context, active product(s), exact delivery charges, and totals from DB.
        $business = Business::find($biz);
        $shopName = trim((string) ($business?->name ?: 'আমাদের দোকান'));
        $products = $this->activeProducts($biz);
        $product = $this->resolvePrimaryProduct($conversation, $trimmed, $products, $v2Enabled, $recentUnmatchedImage);

        if ($recentUnmatchedImage && $product === null) {
            $detectedBn = trim((string) ($state['last_image_detected_bn'] ?? ''));
            $altList = array_map(fn (Product $p) => $p->name.' ('.number_format($p->effectivePrice()).' টাকা)', array_slice($products, 0, 3));
            $notAvailText = 'দুঃখিত, ছবির পণ্যটি'.($detectedBn !== '' ? " ({$detectedBn})" : '').' আমাদের কাছে নেই।'
                .($altList !== [] ? ' আমাদের কাছে বর্তমানে আছে: '.implode(', ', $altList).' — এর কোনোটা নিতে চাইলে জানাবেন।' : '');

            return $this->persistOutgoing($conversation, $notAvailText, $rawMode, false, [
                'kind' => 'unmatched_image_followup',
                'brain' => 'rural_ai',
            ], $startedAt);
        }

        if ($product && (int) $conversation->product_id !== (int) $product->id) {
            $conversation->product_id = $product->id;
            $conversation->focus_at = now();
            $stateMachine->transition($conversation, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
            $conversation->save();
        }

        [$insideCharge, $outsideCharge] = $this->deliveryCharges($biz);

        // 2b. Dynamic Product-Aware Quantity Resolution (Section 3 + Owner Revisions #3 & #5)
        if ($product !== null) {
            $currentQty = isset($state['qty']) && is_numeric($state['qty']) ? (float) $state['qty'] : null;
            $qtyResult = app(\App\Services\Ai\QuantityResolverService::class)->resolve($trimmed, $product, $currentQty);
            if ($qtyResult['status'] === 'prompt_injection') {
                return $this->persistOutgoing($conversation, (string) $qtyResult['message_bn'], $rawMode, false, [
                    'kind' => 'prompt_injection_blocked',
                    'brain' => 'rural_ai',
                ], $startedAt);
            }
            if (in_array($qtyResult['status'], ['ambiguous_unit', 'ambiguous_pack_config', 'not_divisible', 'invalid_zero', 'invalid_fraction', 'below_min', 'invalid_step', 'too_large', 'exceeds_stock'], true)) {
                if (in_array($qtyResult['status'], ['ambiguous_pack_config', 'too_large'], true)) {
                    $conversation->needs_human = true;
                    $conversation->save();
                }

                return $this->persistOutgoing($conversation, (string) $qtyResult['message_bn'], $rawMode, false, [
                    'kind' => 'quantity_'.$qtyResult['status'],
                    'quantity_meta' => $qtyResult['meta'] ?? [],
                    'product_id' => $product->id,
                    'brain' => 'rural_ai',
                ], $startedAt);
            }
            if ($qtyResult['status'] === 'resolved' && $qtyResult['order_qty'] !== null && $qtyResult['order_qty'] > 0) {
                $state['qty'] = (int) round((float) $qtyResult['order_qty']);
                $state['qty_pieces'] = $qtyResult['requested_pieces'];
                if (! empty($qtyResult['variant_breakdown'])) {
                    $state['variant_breakdown'] = $qtyResult['variant_breakdown'];
                }
                $conversation->state_data = $state;
                $conversation->save();
            }
        }

        // 2c. Open order update / repeat "ok"/"জি" / courier-lock guard (Section 4)
        $lastOrderId = ! empty($state['last_order_id']) ? (int) $state['last_order_id'] : 0;
        if ($lastOrderId > 0 && empty($state['pending_summary'])) {
            $openOrder = \App\Models\Order::where('business_id', $biz)->find($lastOrderId);
            if ($openOrder && ! in_array($openOrder->status, ['Cancelled', 'Delivered', 'Returned'], true)) {
                $lowMsg = mb_strtolower($trimmed, 'UTF-8');
                // Repeated "ok", "জি", "আচ্ছা", "জি আচ্ছা", "হুম" must NEVER create a duplicate order!
                if (preg_match('/^(?:(?:ok|okay|ji|jee|hmm|hm|accha|thik\s*ache|thanks|thank\s*you|ওকে|জি|জ্বী|আচ্ছা|হুম|ঠিক\s*আছে|ধন্যবাদ)[\s,।!]*){1,3}$/iu', $lowMsg)) {
                    return $this->persistOutgoing(
                        $conversation,
                        "ধন্যবাদ! আপনার অর্ডার (#{$openOrder->invoice_no}) আমাদের কাছে আছে। কোনো পরিবর্তন বা নতুন অর্ডার দরকার হলে জানাবেন।",
                        $rawMode,
                        false,
                        ['kind' => 'post_order_ack', 'order_id' => $openOrder->id, 'brain' => 'rural_ai'],
                        $startedAt
                    );
                }
                // Customer explicitly wants to buy again while an unshipped order exists -> ask merge vs new!
                if (\App\Services\OrderService::isModifiableBeforeCourier($openOrder)
                    && preg_match('/আরেকটা|আরও\s*একটা|আরো\s*একটা|আবার\s*(?:নিব|অর্ডার)|নতুন\s*অর্ডার|another\s*order|buy\s*again/iu', $lowMsg)
                ) {
                    return $this->persistOutgoing(
                        $conversation,
                        "আপনার একটি অর্ডার (#{$openOrder->invoice_no}) এখনো ডেলিভারির জন্য প্রস্তুত হচ্ছে। নতুন পণ্যটি কি আগের অর্ডারে যোগ করব, নাকি আলাদা নতুন অর্ডার করব?",
                        $rawMode,
                        false,
                        ['kind' => 'ask_merge_or_new_order', 'order_id' => $openOrder->id, 'brain' => 'rural_ai'],
                        $startedAt
                    );
                }
                // If order is ALREADY booked with courier and customer tries to change details -> DO NOT modify, notify seller!
                if (! \App\Services\OrderService::isModifiableBeforeCourier($openOrder)
                    && ($this->addressParser->extractPhone($trimmed) !== null || $this->hasAddressKeywords($trimmed) || $this->isPostOrderIssue($lowMsg))
                ) {
                    $conversation->needs_human = true;
                    $conversation->save();

                    return $this->persistOutgoing(
                        $conversation,
                        "আপনার অর্ডারটি (#{$openOrder->invoice_no}) ইতিমধ্যে কুরিয়ারে বুক হয়ে গেছে, তাই এখন অটোমেটিক পরিবর্তন করা যাচ্ছে না। আমাদের প্রতিনিধি একটু পরেই আপনাকে দেখে জানাচ্ছেন।",
                        $rawMode,
                        false,
                        ['kind' => 'courier_locked_handoff', 'order_id' => $openOrder->id, 'needs_human' => true, 'brain' => 'rural_ai'],
                        $startedAt
                    );
                }
            }
        }

        // 3. Extract & merge 5 order fields (name, phone, village, thana, district) deterministically,
        // hydrating from full prior chat history whenever any field is missing or corrupted.
        $incomingId = (int) ($opts['incoming_id'] ?? 0);
        $extraction = $this->extractAndMergeFields($conversation, $trimmed, $incomingId);
        $collected = $extraction['collected'];
        $justReceived = $extraction['just_received'];
        $ambiguous = $extraction['ambiguous'];
        $missing = $this->computeMissingFields($collected, $ambiguous);

        // 3b. Confirmed-order & human-confirmation context memory (Defect 12):
        // Check BOTH DB orders (by last_order_id OR normalized phone) AND recent human staff
        // confirmation messages ("অর্ডার কনফার্ম করা হয়েছে" etc.) so AI NEVER forgets an
        // existing/confirmed order, NEVER asks "দাম জানতে চাচ্ছেন নাকি অর্ডার করতে চাচ্ছেন?",
        // and NEVER re-asks name/phone/address after order confirmation!
        $confirmedCtx = $this->detectConfirmedOrderContext($conversation, $collected);
        $hasConfirmedOrder = $confirmedCtx['confirmed'];
        $confirmedOrder = $confirmedCtx['order'];
        $wantsSecondOrder = (bool) preg_match('/আরেকটা|আরও\s*একটা|আরো\s*একটা|আবার\s*(?:নিব|অর্ডার)|নতুন\s*অর্ডার|another\s*order|buy\s*again/iu', $trimmed);
        if ($hasConfirmedOrder && empty($state['pending_summary']) && ! $wantsSecondOrder) {
            $lowPost = mb_strtolower($trimmed, 'UTF-8');
            $isPureAck = (bool) preg_match('/^(?:(?:ok|okay|ji|jee|hmm|hm|accha|thik\s*ache|thanks|thank\s*you|ওকে|জি|জ্বী|আচ্ছা|হুম|ঠিক\s*আছে|ধন্যবাদ)[\s,।!]*){1,3}$/iu', $lowPost);
            $isOrderConfusionOrCheck = (bool) preg_match('/অর্ডার\s*(?:তো\s*)?কই|কই\s*করলাম|অর্ডার\s*(?:হইছে|হয়েছে|হয়েছে|হয়নি|হয়নি|কি\s*হলো|কোথায়|কবে)|কনফার্ম\s*(?:হইছে|হয়েছে|হয়েছে|হয়নি|হয়নি)|কবে\s*পাব|পাবো\s*কবে|পার্সেল|order\s*(?:status|confirmed|where)/iu', $lowPost);
            $isSimpleQuestion = $this->hasDirectCustomerQuestion($trimmed) && ! $isOrderConfusionOrCheck;

            if ($isPureAck || $isOrderConfusionOrCheck || (! $isSimpleQuestion && ! $this->isBargainQuery($trimmed, $product) && $justReceived === [])) {
                if ($confirmedOrder !== null) {
                    $totStr = number_format((float) $confirmedOrder->grand_total);
                    $body = $isPureAck
                        ? "ধন্যবাদ! আপনার অর্ডার (#{$confirmedOrder->invoice_no}) ইতিমধ্যে কনফার্ম আছে। কোনো পরিবর্তন বা নতুন অর্ডার দরকার হলে জানাবেন।"
                        : "আপনার অর্ডারটি (#{$confirmedOrder->invoice_no}) ইতিমধ্যে কনফার্ম হয়ে গেছে (মোট {$totStr} টাকা, ক্যাশ অন ডেলিভারি)। কোনো তথ্য পরিবর্তন করতে চাইলে বা নতুন কিছু জানতে চাইলে জানাবেন।";

                    return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                        'kind' => $isPureAck ? 'post_order_ack' : 'post_order_reassurance',
                        'order_id' => $confirmedOrder->id,
                        'invoice' => $confirmedOrder->invoice_no,
                        'collected' => $collected,
                        'brain' => 'rural_ai',
                    ], $startedAt);
                }

                // Human confirmed in chat (no DB order linked yet)
                $needsCheck = $isOrderConfusionOrCheck;
                if ($needsCheck) {
                    $conversation->needs_human = true;
                    $conversation->save();
                }
                $body = $isPureAck
                    ? 'ধন্যবাদ! আমাদের প্রতিনিধি আপনার অর্ডারটি কনফার্ম করেছেন। কোনো পরিবর্তন বা নতুন অর্ডার দরকার হলে জানাবেন।'
                    : 'আমাদের প্রতিনিধি ইতিমধ্যে আপনার অর্ডারটি কনফার্ম করেছেন। অর্ডার নিয়ে কোনো সংশয় বা তথ্য পরিবর্তন করতে চাইলে জানান — আমাদের প্রতিনিধি দেখে আপনাকে এখনই নিশ্চিত করছেন।';

                return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                    'kind' => 'human_confirmed_order_memory',
                    'needs_human' => $needsCheck,
                    'collected' => $collected,
                    'brain' => 'rural_ai',
                ], $startedAt);
            }
        }

        // 4. Check explicit confirmation of a live pending order summary!
        $pendingSummary = is_array($state['pending_summary'] ?? null) ? $state['pending_summary'] : null;
        if ($pendingSummary !== null && ! empty($pendingSummary['message_id']) && $missing === [] && ! $ambiguous && ! $this->isBargainQuery($trimmed, $product)) {
            $yesNo = $this->yesNo($trimmed);
            if ($yesNo === true) {
                $summaryMsg = ChatMessage::find((int) $pendingSummary['message_id']);
                if ($summaryMsg) {
                    if ($summaryMsg->status === 'sent' || $rawMode === 'full_auto') {
                        try {
                            $order = $brain->createOrderFromSummary($conversation, $summaryMsg);
                            if ($order) {
                                $confirmText = "ধন্যবাদ! আপনার অর্ডার কনফার্ম হয়েছে (অর্ডার নম্বর: {$order->invoice_no})। "
                                    .'পার্সেল হাতে পেয়ে টাকা দিবেন (ক্যাশ অন ডেলিভারি)।';

                                return $this->persistOutgoing($conversation, $confirmText, $rawMode, false, [
                                    'kind' => 'order_confirmed',
                                    'order_id' => $order->id,
                                    'invoice' => $order->invoice_no,
                                    'brain' => 'rural_ai',
                                ], $startedAt);
                            }
                        } catch (\Throwable $e) {
                            $conversation->needs_human = true;
                            $conversation->save();
                            $holdText = 'আপনার অর্ডার তথ্য পেয়েছি। আমাদের প্রতিনিধি শীঘ্রই কনফার্ম করে জানাচ্ছেন।';

                            return $this->persistOutgoing($conversation, $holdText, $rawMode, false, [
                                'kind' => 'order_confirm_hold',
                                'brain' => 'rural_ai',
                            ], $startedAt);
                        }
                    } else {
                        $m = (array) ($summaryMsg->meta ?? []);
                        $m['customer_confirmed'] = true;
                        $summaryMsg->meta = $m;
                        $summaryMsg->save();
                        $conversation->needs_human = true;
                        $conversation->save();

                        return $this->persistOutgoing($conversation, 'ধন্যবাদ! আপনার কনফার্মেশন পেয়েছি, আমাদের প্রতিনিধি অর্ডারটা চূড়ান্ত করে জানাচ্ছেন।', $rawMode, false, [
                            'kind' => 'order_confirm_draft_ack',
                            'brain' => 'rural_ai',
                        ], $startedAt);
                    }
                }
            } elseif ($yesNo === false || $this->isCancelOrLater($trimmed)) {
                unset($state['pending_summary']);
                $conversation->state_data = $state;
                $conversation->save();

                return $this->persistOutgoing($conversation, 'ঠিক আছে, কোনো সমস্যা নেই। অর্ডারটা রাখা হলো না — পরে দরকার হলে মেসেজ দিয়েন, ধন্যবাদ।', $rawMode, false, [
                    'kind' => 'order_cancelled_polite',
                    'brain' => 'rural_ai',
                ], $startedAt);
            }
        }

        // 5. Hard deterministic cases where code guarantees exact behavior (never risks LLM form-dump):
        $history = $this->recentHistory($conversation, (int) ($opts['incoming_id'] ?? 0));

        // 5a. Impatience follow-up ("কি হলো বলুন", "উত্তর দেন না কেন"): apologize + immediately answer prior unanswered question!
        if ($this->isImpatienceFollowUp($trimmed)) {
            $priorQuestion = $this->findLastUnansweredCustomerQuestion($history, $trimmed);
            if ($priorQuestion !== null) {
                $followUp = $this->composeDeterministicReply(
                    conversation: $conversation,
                    text: $priorQuestion,
                    shopName: $shopName,
                    product: $product,
                    products: $products,
                    insideCharge: $insideCharge,
                    outsideCharge: $outsideCharge,
                    collected: $collected,
                    justReceived: [],
                    missing: $missing,
                    ambiguous: false,
                    history: $history,
                );
                $body = 'দেরি হওয়ায় দুঃখিত। '.$followUp['reply'];
                if ($followUp['needs_human']) {
                    $conversation->needs_human = true;
                    $conversation->save();
                }

                return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                    'kind' => 'impatience_followup',
                    'intents' => array_values(array_unique(array_merge(['impatience'], $followUp['intents']))),
                    'needs_human' => $followUp['needs_human'],
                    'brain' => 'rural_ai',
                ], $startedAt, $followUp['attachment'] ?? null);
            }
        }

        // 5b. Ambiguous / garbled rural address (e.g. "আলামিন গাজী খরা জেলা কয়রা থানা গ্রামের নাম বল...") -> NEVER create order card!
        if ($ambiguous) {
            $ack = $collected['phone'] !== '' ? "ফোন নম্বর পেয়েছি ({$collected['phone']})। " : '';
            $body = $ack."ঠিকানাটা একটু পরিষ্কার করে আলাদা করে দিন —\n"
                ."আপনার নাম:\nগ্রামের নাম:\nথানা:\nজেলা:\n"
                .'লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে।';

            return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                'kind' => 'address_clarify',
                'intents' => ['collect_info', 'address_clarify'],
                'collected' => $collected,
                'missing' => $missing,
                'brain' => 'rural_ai',
            ], $startedAt);
        }

        // 5c. Bargaining & customer price-offer confirmation -> runs BEFORE 5d so even when all 5 fields
        // are already collected, human discount refusal (Defect 8) and price-offer confirmation (Defect 9)
        // are ALWAYS respected cleanly!
        $recentHumanMsgs = $this->recentHumanMessages($conversation, 30);
        $isPriceOfferConfirm = $this->isPriceOfferWithConfirmation($trimmed, $product, $outsideCharge);
        if ($this->isBargainQuery($trimmed, $product) || $isPriceOfferConfirm) {
            if ($this->humanRefusedDiscount($recentHumanMsgs)) {
                $priceLine = $product !== null
                    ? $this->formatPriceDeliveryBreakdown($product->effectivePrice(), $insideCharge, $outsideCharge, $collected['district'])
                    : '';
                $missingNote = '';
                if ($missing !== []) {
                    $part = $this->buildPartialCollectionReply($conversation, $collected, [], $missing, $product, number_format($product?->effectivePrice() ?? 0), number_format($insideCharge), number_format($outsideCharge));
                    $missingNote = ' '.$part['reply'];
                }
                $body = 'দুঃখিত, আমাদের প্রতিনিধি যেমনটা জানিয়েছেন, এই দামের নিচে কমানো সম্ভব নয়। '
                    .($priceLine !== '' ? $priceLine.'।' : '')
                    .$missingNote;

                return $this->persistOutgoing($conversation, trim($body), 'draft', false, [
                    'kind' => 'human_price_respected',
                    'intents' => ['bargain'],
                    'collected' => $collected,
                    'missing' => $missing,
                    'needs_human' => true,
                    'product_id' => $product?->id,
                    'brain' => 'rural_ai',
                ], $startedAt);
            }

            $named = $this->extractNamedPrice($trimmed);
            if ($product !== null) {
                $asking = $product->effectivePrice();
                $floor = $this->negotiation->floor($product);
                $maxDisc = $this->negotiation->maxDiscount($product);
                $knownDist = trim((string) ($collected['district'] ?? ''));
                $isDhaka = $knownDist !== '' && in_array(mb_strtolower($knownDist), ['ঢাকা', 'dhaka'], true);
                $effectiveDelivery = $knownDist !== '' ? ($isDhaka ? $insideCharge : $outsideCharge) : $insideCharge;

                // Helper closure: advance directly to Order Summary (if all 5 fields exist) OR ask ONLY missing fields!
                $advanceAfterPrice = function (string $prefix, float $agreedUnit, string $kind, bool $committing) use ($conversation, $product, $collected, $missing, $insideCharge, $outsideCharge, $rawMode, $startedAt) {
                    if ($agreedUnit < $product->effectivePrice()) {
                        $conversation->neg_offer = $agreedUnit;
                        $conversation->save();
                    }
                    if ($missing === []) {
                        return $this->buildOrderSummaryReply($conversation, $product, $collected, $insideCharge, $outsideCharge, $rawMode, $startedAt);
                    }
                    $part = $this->buildPartialCollectionReply($conversation, $collected, [], $missing, $product, number_format($agreedUnit), number_format($insideCharge), number_format($outsideCharge));
                    $body = trim($prefix.' '.$part['reply']);

                    return $this->persistOutgoing($conversation, $body, $rawMode, $committing, [
                        'kind' => $kind,
                        'intents' => ['bargain', 'collect_info'],
                        'offer' => $agreedUnit,
                        'collected' => $collected,
                        'missing' => $missing,
                        'product_id' => $product->id,
                        'brain' => 'rural_ai',
                    ], $startedAt);
                };

                // Case A: Customer named a price at/above asking price with confirmation (e.g. "১,৩০০ টাকা হলে দেন" or "১,২০০ হলে নিব")
                if ($isPriceOfferConfirm && $named !== null && $named >= $asking) {
                    $matchesInsideTotal = ($knownDist === '' || $isDhaka) && abs($named - ($asking + $insideCharge)) < 0.01;
                    $matchesOutsideTotal = ($knownDist === '' || ! $isDhaka) && abs($named - ($asking + $outsideCharge)) < 0.01;
                    $matchesAsking = abs($named - $asking) < 0.01;

                    if ($matchesAsking || $matchesInsideTotal || $matchesOutsideTotal) {
                        $distForBreakdown = $knownDist !== '' ? $knownDist : ($matchesInsideTotal ? 'ঢাকা' : ($matchesOutsideTotal ? 'ঢাকার বাইরে' : ''));
                        $breakdown = $this->formatPriceDeliveryBreakdown($asking, $insideCharge, $outsideCharge, $distForBreakdown);

                        return $advanceAfterPrice("ঠিক আছে! {$product->name} — {$breakdown}।", $asking, 'price_confirmed_next_step', true);
                    }

                    // All-in total slightly below asking + outside delivery (e.g. "১,৩০০ টাকা হলে দেন" when asking=1200 + outside=150 = 1350)
                    $impliedUnit = round($named - ($knownDist !== '' ? $effectiveDelivery : $outsideCharge));
                    if ($maxDisc > 0 && $impliedUnit >= $floor && $impliedUnit <= $asking) {
                        $breakdown = $this->formatPriceDeliveryBreakdown($impliedUnit, $insideCharge, $outsideCharge, $knownDist);

                        return $advanceAfterPrice("ঠিক আছে, {$product->name} {$breakdown} — ফাইনাল।", $impliedUnit, 'price_confirmed_next_step', true);
                    }

                    // Outside allowed discount floor -> politely give final lowest price & directly ask missing details (NO "নিবেন? হ্যাঁ বলুন")
                    $finalUnit = $maxDisc <= 0 ? $asking : $floor;
                    $breakdown = $this->formatPriceDeliveryBreakdown($finalUnit, $insideCharge, $outsideCharge, $knownDist);
                    $prefix = $maxDisc <= 0
                        ? "দুঃখিত, {$product->name} ফিক্সড প্রাইস — {$breakdown}।"
                        : "দুঃখিত, সর্বশেষ {$breakdown} রাখা যাবে।";

                    return $advanceAfterPrice($prefix, $finalUnit, $maxDisc <= 0 ? 'fixed_price_refusal' : 'bargain_offer', $maxDisc > 0);
                }

                // Case B: Standard bargaining or below-asking price offer
                $quote = $this->negotiation->quote($conversation, $product, $named);
                $priceStr = number_format($asking);
                if ($quote !== null && $quote['kind'] === 'fixed_price') {
                    $breakdown = $this->formatPriceDeliveryBreakdown($asking, $insideCharge, $outsideCharge, $knownDist);
                    if ($isPriceOfferConfirm) {
                        return $advanceAfterPrice("দুঃখিত, {$product->name} ফিক্সড প্রাইস — {$priceStr} টাকার নিচে দেওয়া যাবে না। {$breakdown}।", $asking, 'fixed_price_refusal', false);
                    }
                    $body = "দুঃখিত, {$product->name} ফিক্সড প্রাইস — {$priceStr} টাকার নিচে দেওয়া যাবে না। {$breakdown}। নিতে চাইলে জানাবেন।";

                    return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                        'kind' => 'fixed_price_refusal',
                        'intents' => ['bargain'],
                        'product_id' => $product->id,
                        'brain' => 'rural_ai',
                    ], $startedAt);
                }
                if ($quote !== null) {
                    $offer = (float) $quote['offer'];
                    $offerStr = number_format($offer);
                    $breakdown = $this->formatPriceDeliveryBreakdown($offer, $insideCharge, $outsideCharge, $knownDist);
                    if ($quote['kind'] === 'accept' || $isPriceOfferConfirm) {
                        $prefix = $quote['kind'] === 'accept'
                            ? "ঠিক আছে, {$product->name} {$offerStr} টাকায় ফাইনাল। {$breakdown}।"
                            : "দুঃখিত, সর্বশেষ {$product->name} {$offerStr} টাকা রাখা যাবে। {$breakdown}।";

                        return $advanceAfterPrice($prefix, $offer, $quote['kind'] === 'accept' ? 'price_confirmed_next_step' : 'bargain_offer', true);
                    }
                    $part = $missing !== []
                        ? $this->buildPartialCollectionReply($conversation, $collected, [], $missing, $product, $offerStr, number_format($insideCharge), number_format($outsideCharge))
                        : null;
                    $body = "আপনার জন্য {$product->name} সর্বশেষ {$offerStr} টাকা রাখা যাবে। {$breakdown}।"
                        .($part ? ' '.$part['reply'] : '');

                    return $this->persistOutgoing($conversation, trim($body), $rawMode, true, [
                        'kind' => 'bargain_offer',
                        'intents' => ['bargain'],
                        'offer' => $offer,
                        'product_id' => $product->id,
                        'brain' => 'rural_ai',
                    ], $startedAt);
                }
                // Floor already reached and customer pushed again -> polite floor lock + human flag
                $floorStr = number_format($floor);
                $conversation->needs_human = true;
                $conversation->save();
                $body = "দুঃখিত, {$floorStr} টাকার নিচে কমানো সম্ভব নয়। বিশেষ অনুরোধ থাকলে আমাদের প্রতিনিধি একটু পরে কথা বলবেন।";

                return $this->persistOutgoing($conversation, $body, $rawMode, false, [
                    'kind' => 'bargain_floor_locked',
                    'intents' => ['bargain'],
                    'needs_human' => true,
                    'brain' => 'rural_ai',
                ], $startedAt);
            }
        }

        // 5d. Complete 5 fields collected (valid real name, 11-digit phone, village, thana, district):
        // Trigger purely on collected fields (not message intent!) unless customer is asking a pure
        // non-order question (e.g. delivery charge, fabric/color, photo request, payment/screenshot,
        // shop address, piece count, return policy), cancelling, or already has a confirmed order.
        $hasDirectQuestion = $this->hasDirectCustomerQuestion($trimmed);
        if ($missing === [] && ! $ambiguous && (! $hasConfirmedOrder || $wantsSecondOrder) && ! $this->isCancelOrLater(mb_strtolower($trimmed)) && ! $hasDirectQuestion) {
            if ($product !== null && $product->effectivePrice() > 0) {
                return $this->buildOrderSummaryReply($conversation, $product, $collected, $insideCharge, $outsideCharge, $rawMode, $startedAt);
            }

            $askProdBody = $this->avoidExactDuplicate(
                $conversation,
                'আপনার সব তথ্য পেয়েছি। শুধু কোন পণ্যটি অর্ডার করতে চাচ্ছেন নাম বা ছবি পাঠালে অর্ডারটা তৈরি করে দিচ্ছি।',
                ['product'],
                false
            );

            return $this->persistOutgoing(
                $conversation,
                $askProdBody,
                $rawMode,
                false,
                [
                    'kind' => 'ask_product_only',
                    'intents' => ['collect_info'],
                    'collected' => $collected,
                    'missing' => ['product'],
                    'brain' => 'rural_ai',
                ],
                $startedAt
            );
        }

        // 6. Compute deterministic baseline (also used as instant fallback + safety oracle for missing facts & attachments).
        $det = $this->composeDeterministicReply(
            conversation: $conversation,
            text: $trimmed,
            shopName: $shopName,
            product: $product,
            products: $products,
            insideCharge: $insideCharge,
            outsideCharge: $outsideCharge,
            collected: $collected,
            justReceived: $justReceived,
            missing: $missing,
            ambiguous: $ambiguous,
            history: $history,
        );

        $finalText = $det['reply'];
        $finalIntents = $det['intents'];
        $finalNeedsHuman = $det['needs_human'];
        $finalAttachment = $det['attachment'] ?? null;
        $llmMeta = [];

        // 7. Full-context LLM JSON brain (runs on fast `light` model when enabled & not disabled in test opts).
        // Skips LLM only for pure deterministic safety branches that must stay exact (e.g. explicit parcel/defect handoff).
        $allowLlm = empty($opts['disable_llm']) && empty($det['skip_llm']);
        if ($allowLlm) {
            $llmResult = $this->callStructuredLlm(
                biz: $biz,
                conversation: $conversation,
                shopName: $shopName,
                text: $trimmed,
                history: $history,
                product: $product,
                products: $products,
                insideCharge: $insideCharge,
                outsideCharge: $outsideCharge,
                collected: $collected,
                justReceived: $justReceived,
                missing: $missing,
            );
            if ($llmResult !== null) {
                $json = $llmResult['json'];
                // Merge any extra validated fields LLM caught (e.g., rural spelling name) without trusting bad phones/handles
                $llmCollected = is_array($json['collected'] ?? null) ? $json['collected'] : [];
                $this->mergeValidatedLlmFields($conversation, $collected, $llmCollected);
                $missing = $this->computeMissingFields($collected, false);

                // If LLM extraction completed the 5th field (e.g. real name) and product is known,
                // immediately generate the single Order Summary card instead of a plain text reply!
                if ($missing === [] && $product !== null && ! $hasDirectQuestion) {
                    return $this->buildOrderSummaryReply($conversation, $product, $collected, $insideCharge, $outsideCharge, $rawMode, $startedAt);
                }

                $candidateReply = trim((string) ($json['reply'] ?? ''));
                $candidateNeedsHuman = (bool) ($json['needs_human'] ?? false);
                $candidateSendPhotos = (bool) ($json['send_product_photos'] ?? false);

                if ($candidateSendPhotos && $product !== null && $finalAttachment === null) {
                    $photos = $product->originalPhotoUrls();
                    if ($photos !== []) {
                        $finalAttachment = [
                            'type' => 'image',
                            'meta' => [
                                'url' => $photos[0],
                                'name' => $product->name.' - Photo',
                                'all_urls' => array_slice($photos, 0, 3),
                            ],
                        ];
                    }
                }

                // STRICT CODE VERIFICATION: verify numbers, delivery charges, no hallucinated missing product facts,
                // no form-dump on unanswered product questions, and no exact duplicate of previous reply!
                $verified = $this->verifyLlmReply(
                    reply: $candidateReply,
                    text: $trimmed,
                    product: $product,
                    products: $products,
                    insideCharge: $insideCharge,
                    outsideCharge: $outsideCharge,
                    det: $det,
                    collected: $collected,
                    justReceived: $justReceived,
                    missing: $missing,
                    conversation: $conversation,
                );

                if ($verified) {
                    $finalText = $candidateReply;
                    if (! empty($json['intents']) && is_array($json['intents'])) {
                        $finalIntents = array_values(array_map('strval', $json['intents']));
                    }
                    $finalNeedsHuman = $finalNeedsHuman || $candidateNeedsHuman;
                    $llmMeta = [
                        'talker' => $llmResult['provider'],
                        'talker_model' => $llmResult['model'],
                        'fallback_used' => (bool) ($llmResult['fallback_used'] ?? false),
                        'input_tokens' => (int) ($llmResult['input_tokens'] ?? 0),
                        'output_tokens' => (int) ($llmResult['output_tokens'] ?? 0),
                        'total_tokens' => (int) ($llmResult['total_tokens'] ?? 0),
                        'cost_bdt' => (float) ($llmResult['cost_bdt'] ?? 0),
                        'talker_latency_ms' => (int) ($llmResult['latency_ms'] ?? 0),
                        'llm_confidence' => (float) ($json['confidence'] ?? 0.8),
                    ];
                }
            }
        }

        // Prevent sending the exact same message twice in a row
        $finalText = $this->avoidExactDuplicate($conversation, $finalText, $missing, $finalNeedsHuman);

        if ($finalNeedsHuman) {
            $conversation->needs_human = true;
            $conversation->save();
        }

        return $this->persistOutgoing($conversation, $finalText, $rawMode, false, array_merge([
            'kind' => $det['kind'],
            'intents' => $finalIntents,
            'collected' => $collected,
            'missing' => $missing,
            'needs_human' => $finalNeedsHuman,
            'product_id' => $product?->id,
            'brain' => 'rural_ai',
        ], $llmMeta), $startedAt, $finalAttachment);
    }

    // ------------------------------------------------------------------ Deterministic Extraction & State

    /**
     * Extract real name, 11-digit BD phone, village, thana, district and merge into
     * conversation state without ever losing a previously captured field or trusting a handle.
     * Hydrates from chronological prior inbound chat history whenever any field is missing
     * or a previously saved name looks synthetic/address-corrupted.
     *
     * @return array{collected: array{name:string,phone:string,village:string,thana:string,district:string}, just_received: list<string>, ambiguous: bool}
     */
    private function extractAndMergeFields(Conversation $conversation, string $text, int $excludeId = 0): array
    {
        $state = (array) ($conversation->state_data ?? []);
        $saved = is_array($state['rural_collected'] ?? null) ? $state['rural_collected'] : [];
        $savedAddr = is_array($state['rural_addr'] ?? null) ? $state['rural_addr'] : [];

        $existingName = trim((string) ($state['real_customer_name'] ?? $saved['name'] ?? ''));
        if ($existingName === '' && ! $this->addressParser->isSyntheticName($conversation->customer_name)) {
            // Only use conversation display name if explicitly marked fresh (customer stated it), NEVER TikTok profile name!
            if (! empty(($state['details_fresh'] ?? [])['name'])) {
                $existingName = trim((string) $conversation->customer_name);
            }
        }
        $existingPhone = trim((string) ($saved['phone'] ?? $conversation->customer_phone ?? ''));
        $existingVillage = trim((string) ($saved['village'] ?? $savedAddr['village'] ?? ''));
        $existingThana = trim((string) ($saved['thana'] ?? $savedAddr['thana'] ?? ''));
        $existingDistrict = trim((string) ($saved['district'] ?? $savedAddr['district'] ?? ''));

        // Defect 12: Hydrate missing fields (or repair an address-corrupted name) from full prior chat history
        $needsHydration = $existingName === ''
            || $existingPhone === ''
            || $existingVillage === ''
            || $existingThana === ''
            || $existingDistrict === ''
            || $this->addressParser->isSyntheticName($existingName)
            || ($existingVillage !== '' && str_contains(mb_strtolower($existingVillage), mb_strtolower($existingName)));

        if ($needsHydration) {
            $hydrated = $this->hydrateCollectedFromHistory($conversation, [
                'name' => $existingName,
                'phone' => $existingPhone,
                'village' => $existingVillage,
                'thana' => $existingThana,
                'district' => $existingDistrict,
            ], $excludeId);
            $existingName = $hydrated['name'];
            $existingPhone = $hydrated['phone'];
            $existingVillage = $hydrated['village'];
            $existingThana = $hydrated['thana'];
            $existingDistrict = $hydrated['district'];
        }

        $justReceived = [];
        $newPhone = $this->addressParser->extractPhone($text);
        if ($newPhone !== null) {
            if ($newPhone !== $existingPhone) {
                $justReceived[] = 'phone';
            } elseif ($existingPhone !== '') {
                $justReceived[] = 'phone';
            }
            $existingPhone = $newPhone;
            $conversation->customer_phone = $newPhone;
        }

        $newName = $this->addressParser->extractRealName($text);
        // If we specifically asked for ONLY the customer's name and they replied with a short clean name
        if ($newName === null && $existingName === '' && $newPhone === null && ! $this->hasAddressKeywords($text)) {
            $lastAsked = (string) ($state['rural_last_asked'] ?? '');
            if ($lastAsked === 'name' && $this->looksLikeBarePersonName($text)) {
                $newName = trim($text);
            }
        }
        if ($newName !== null && ! $this->addressParser->isSyntheticName($newName)) {
            $existingName = $newName;
            $justReceived[] = 'name';
            $conversation->customer_name = $newName;
            $state['real_customer_name'] = $newName;
            $fresh = (array) ($state['details_fresh'] ?? []);
            $fresh['name'] = true;
            $state['details_fresh'] = $fresh;
        } elseif ($existingName !== '' && $this->addressParser->isSyntheticName($existingName)) {
            // Purge corrupted/chat-fragment names (e.g. "দেকি কাপর ঘুলা আবিদ") so they NEVER persist!
            $existingName = '';
            unset($state['real_customer_name']);
        } elseif ($existingName !== '' && ! $this->addressParser->isSyntheticName($existingName)) {
            // Keep repaired real_customer_name synced on the conversation record
            $conversation->customer_name = $existingName;
            $state['real_customer_name'] = $existingName;
        }

        $parsed = $this->addressParser->parseAndMerge($text, [
            'village' => $existingVillage !== '' ? $existingVillage : null,
            'thana' => $existingThana !== '' ? $existingThana : null,
            'district' => $existingDistrict !== '' ? $existingDistrict : null,
        ], $newPhone, $newName);

        $newVillage = trim((string) ($parsed['village'] ?? ''));
        $newThana = trim((string) ($parsed['thana'] ?? ''));
        $newDistrict = trim((string) ($parsed['district'] ?? ''));

        if ($newVillage !== '' && $newVillage !== $existingVillage) {
            $justReceived[] = 'village';
        }
        if ($newThana !== '' && $newThana !== $existingThana) {
            $justReceived[] = 'thana';
        }
        if ($newDistrict !== '' && $newDistrict !== $existingDistrict) {
            $justReceived[] = 'district';
        }

        $collected = [
            'name' => $existingName,
            'phone' => $existingPhone,
            'village' => $newVillage,
            'thana' => $newThana,
            'district' => $newDistrict,
        ];

        $state['rural_collected'] = $collected;
        $state['rural_addr'] = [
            'village' => $newVillage !== '' ? $newVillage : null,
            'thana' => $newThana !== '' ? $newThana : null,
            'district' => $newDistrict !== '' ? $newDistrict : null,
        ];
        if (! $parsed['ambiguous']) {
            $formatted = $this->addressParser->formatAddress($state['rural_addr']);
            if ($formatted !== '') {
                $conversation->customer_address = $formatted;
            }
        }
        $conversation->state_data = $state;
        $conversation->save();

        return [
            'collected' => $collected,
            'just_received' => array_values(array_unique($justReceived)),
            'ambiguous' => (bool) $parsed['ambiguous'],
        ];
    }

    /**
     * Replay prior inbound customer messages chronologically to recover any previously
     * shared name, phone, village, thana, or district that was never saved or got overwritten.
     *
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $current
     * @return array{name:string,phone:string,village:string,thana:string,district:string}
     */
    private function hydrateCollectedFromHistory(Conversation $conversation, array $current, int $excludeId = 0): array
    {
        $priorInbound = ChatMessage::where('conversation_id', $conversation->id)
            ->where('direction', 'in')
            ->when($excludeId > 0, fn ($q) => $q->where('id', '<', $excludeId))
            ->orderByDesc('id')
            ->limit(30)
            ->pluck('body')
            ->reverse()
            ->values();

        if ($priorInbound->isEmpty()) {
            return $current;
        }

        $histName = '';
        $histPhone = '';
        $histAddr = ['village' => null, 'thana' => null, 'district' => null];

        foreach ($priorInbound as $rawBody) {
            $body = trim((string) $rawBody);
            if ($body === '') {
                continue;
            }
            $p = $this->addressParser->extractPhone($body);
            if ($p !== null) {
                $histPhone = $p;
            }
            $n = $this->addressParser->extractRealName($body);
            if ($n !== null && ! $this->addressParser->isSyntheticName($n)) {
                $histName = $n;
            }
            $addrRes = $this->addressParser->parseAndMerge($body, $histAddr, $p, $n);
            $histAddr = [
                'village' => $addrRes['village'],
                'thana' => $addrRes['thana'],
                'district' => $addrRes['district'],
            ];
        }

        $nameLooksCorrupted = $current['name'] === ''
            || $this->addressParser->isSyntheticName($current['name'])
            || ($histAddr['village'] !== null && str_contains(mb_strtolower((string) $histAddr['village']), mb_strtolower($current['name'])))
            || ($current['village'] !== '' && str_contains(mb_strtolower($current['village']), mb_strtolower($current['name'])));

        return [
            'name' => ($nameLooksCorrupted && $histName !== '') ? $histName : ($current['name'] !== '' ? $current['name'] : $histName),
            'phone' => $current['phone'] !== '' ? $current['phone'] : $histPhone,
            'village' => $current['village'] !== '' ? $current['village'] : trim((string) ($histAddr['village'] ?? '')),
            'thana' => $current['thana'] !== '' ? $current['thana'] : trim((string) ($histAddr['thana'] ?? '')),
            'district' => $current['district'] !== '' ? $current['district'] : trim((string) ($histAddr['district'] ?? '')),
        ];
    }

    /**
     * Detect whether this conversation already has an active/confirmed order — either
     * recorded in DB (via last_order_id or customer_phone) OR confirmed in chat by a human staff member.
     *
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @return array{confirmed: bool, order: ?\App\Models\Order, human_confirmed: bool}
     */
    private function detectConfirmedOrderContext(Conversation $conversation, array $collected): array
    {
        $biz = (int) $conversation->business_id;
        $state = (array) ($conversation->state_data ?? []);
        $order = null;

        $lastOrderId = ! empty($state['last_order_id']) ? (int) $state['last_order_id'] : 0;
        if ($lastOrderId > 0) {
            $cand = \App\Models\Order::where('business_id', $biz)->find($lastOrderId);
            if ($cand && ! in_array($cand->status, ['Cancelled', 'Returned'], true)) {
                $order = $cand;
            }
        }

        if ($order === null) {
            $phone = PhoneNormalizer::normalize((string) ($collected['phone'] ?: $conversation->customer_phone ?: ''));
            if ($phone !== '') {
                $cand = \App\Models\Order::where('business_id', $biz)
                    ->where('customer_phone', $phone)
                    ->whereNotIn('status', ['Cancelled', 'Returned'])
                    ->where('created_at', '>=', now()->subDays(14))
                    ->latest('id')
                    ->first();
                if ($cand) {
                    $order = $cand;
                }
            }
        }

        $humanConfirmed = false;
        $humanOut = ChatMessage::where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->whereIn('sender', ['staff', 'human', 'seller', 'agent', 'user'])
            ->where('created_at', '>=', now()->subDays(7))
            ->orderByDesc('id')
            ->limit(20)
            ->pluck('body');

        foreach ($humanOut as $body) {
            $low = mb_strtolower(trim((string) $body), 'UTF-8');
            if ($low !== '' && preg_match('/অর্ডার(?:টি)?\s*(?:কনফার্ম|নেওয়া|নেওয়া|প্লেস|হয়ে\s*গেছে|হয়ে\s*গেছে)|কনফার্ম\s*(?:করা\s*হয়েছে|করা\s*হয়েছে|হয়ে\s*গেছে|হয়ে\s*গেছে|হলো)|order\s*(?:confirmed|placed|taken)/iu', $low)) {
                $humanConfirmed = true;
                break;
            }
        }

        return [
            'confirmed' => ($order !== null) || $humanConfirmed,
            'order' => $order,
            'human_confirmed' => $humanConfirmed,
        ];
    }

    /**
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @return list<string>
     */
    private function computeMissingFields(array $collected, bool $ambiguous): array
    {
        $missing = [];
        if ($collected['name'] === '' || $this->addressParser->isSyntheticName($collected['name'])) {
            $missing[] = 'name';
        }
        if (! preg_match('/^01[3-9]\d{8}$/', $collected['phone'])) {
            $missing[] = 'phone';
        }
        if ($collected['village'] === '' || $ambiguous) {
            $missing[] = 'village';
        }
        if ($collected['thana'] === '') {
            $missing[] = 'thana';
        }
        if ($collected['district'] === '') {
            $missing[] = 'district';
        }

        return array_values(array_unique($missing));
    }

    // ------------------------------------------------------------------ Order Summary Builder

    /** @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected */
    private function buildOrderSummaryReply(
        Conversation $conversation,
        Product $product,
        array $collected,
        float $insideCharge,
        float $outsideCharge,
        string $rawMode,
        float $startedAt,
    ): ChatMessage {
        $qty = max(1, (int) (($conversation->state_data ?? [])['qty'] ?? 1));
        $unitPrice = $conversation->neg_offer !== null && (int) $conversation->product_id === (int) $product->id
            ? (float) $conversation->neg_offer
            : $product->effectiveUnitPriceForQty($qty);
        $unitsPerPack = $product->effectiveUnitsPerPack();
        $unitLabel = trim((string) ($product->unit_label ?: 'পিস'));
        $qtyDisplay = $unitsPerPack > 1
            ? " (×{$qty} কম্বো = মোট " . (int) round($qty * $unitsPerPack) . " {$unitLabel})"
            : ($qty > 1 ? " (×{$qty})" : '');
        $isDhaka = in_array(mb_strtolower($collected['district']), ['ঢাকা', 'dhaka'], true);
        $delivery = $isDhaka ? $insideCharge : $outsideCharge;
        $biz = (int) $conversation->business_id;
        $savedNeg = $this->settings->get("ai.{$biz}.negotiation", null);
        $freeMin = is_array($savedNeg) && isset($savedNeg['free_delivery_min']) ? (float) $savedNeg['free_delivery_min'] : 0.0;
        $subtotal = $unitPrice * $qty;
        if ($freeMin > 0 && $subtotal >= $freeMin) {
            $delivery = 0.0;
        }
        $total = $subtotal + $delivery;

        $addrLine = $this->addressParser->formatAddress([
            'village' => $collected['village'],
            'thana' => $collected['thana'],
            'district' => $collected['district'],
        ]);
        $conversation->customer_name = $collected['name'];
        $conversation->customer_phone = $collected['phone'];
        $conversation->customer_address = $addrLine;

        $body = "আপনার অর্ডারের তথ্য যাচাই করুন:\n"
            ."নাম: {$collected['name']}\n"
            ."মোবাইল: {$collected['phone']}\n"
            ."ঠিকানা: {$addrLine}\n"
            ."পণ্য: {$product->name}{$qtyDisplay}" . ' — পণ্যের দাম: ' . number_format($subtotal) . " টাকা\n"
            .'ডেলিভারি চার্জ: ' . number_format($delivery) . " টাকা\n"
            .'মোট: ' . number_format($total) . " টাকা (ক্যাশ অন ডেলিভারি)\n"
            ."সব ঠিক থাকলে 'হ্যাঁ' লিখুন, অর্ডার কনফার্ম করে দিচ্ছি।";

        app(\App\Services\Ai\ConversationStateMachine::class)->transition(
            $conversation,
            \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION,
            false
        );

        $orderFingerprint = md5(implode('|', [
            $product->id,
            $qty,
            number_format($unitPrice, 2, '.', ''),
            number_format($delivery, 2, '.', ''),
            mb_strtolower(trim($collected['name'])),
            $collected['phone'],
            mb_strtolower(trim($addrLine)),
        ]));

        $msg = $this->persistOutgoing($conversation, $body, $rawMode, true, [
            'kind' => 'order_summary',
            'order_fingerprint' => $orderFingerprint,
            'product_id' => $product->id,
            'unit_price' => $unitPrice,
            'qty' => $qty,
            'delivery' => $delivery,
            'total' => $total,
            'customer_name' => $collected['name'],
            'customer_phone' => $collected['phone'],
            'customer_address' => $addrLine,
            'thana' => $collected['thana'],
            'district' => $collected['district'],
            'collected' => $collected,
            'brain' => 'rural_ai',
        ], $startedAt);

        $state = (array) ($conversation->state_data ?? []);
        $state['pending_summary'] = [
            'message_id' => $msg->id,
            'product_id' => $product->id,
            'unit_price' => $unitPrice,
            'qty' => $qty,
            'delivery' => $delivery,
            'total' => $total,
        ];
        $conversation->state_data = $state;
        $conversation->save();

        return $msg;
    }

    // ------------------------------------------------------------------ Full-Context LLM JSON Call

    /**
     * @param  list<array{dir:string,body:string}>  $history
     * @param  array<int, Product>  $products
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @param  list<string>  $justReceived
     * @param  list<string>  $missing
     */
    private function callStructuredLlm(
        int $biz,
        Conversation $conversation,
        string $shopName,
        string $text,
        array $history,
        ?Product $product,
        array $products,
        float $insideCharge,
        float $outsideCharge,
        array $collected,
        array $justReceived,
        array $missing,
    ): ?array {
        $prodLines = [];
        foreach (array_slice($products, 0, 10) as $p) {
            $price = $p->effectivePrice();
            $inTot = $price + $insideCharge;
            $outTot = $price + $outsideCharge;
            $specs = $p->aiSpecsSummary();
            $desc = trim(strip_tags((string) ($p->short_description ?: $p->long_description ?: '')));
            $photos = count($p->originalPhotoUrls());
            $maxDisc = $this->negotiation->maxDiscount($p);
            $discNote = $maxDisc <= 0 ? 'ফিক্সড প্রাইস (কোনো ডিসকাউন্ট নেই)' : "সর্বোচ্চ {$maxDisc}% ছাড়";
            $prodLines[] = "- {$p->name} | দাম: {$price} টাকা | ঢাকার ভিতরে মোট: {$inTot} টাকা | ঢাকার বাইরে মোট: {$outTot} টাকা | স্টক: {$p->available()} | ছাড় নীতি: {$discNote} | গ্যালারি ছবি: {$photos}টি"
                .($specs !== '' ? " | বিবরণ: {$specs}" : '')
                .($desc !== '' ? ' | নোট: '.mb_substr($desc, 0, 220) : '');
        }

        $kbLines = $this->shopKnowledgeLines($biz);
        $histLines = [];
        foreach (array_slice($history, -20) as $h) {
            $who = match (true) {
                $h['dir'] === 'in' => 'Customer',
                in_array((string) ($h['sender'] ?? ''), ['staff', 'human', 'seller', 'agent', 'user'], true) => 'Seller (Human)',
                default => 'AI',
            };
            $histLines[] = "{$who}: ".mb_substr($h['body'], 0, 260);
        }

        $collectedJson = json_encode($collected, JSON_UNESCAPED_UNICODE);
        $missingJson = json_encode($missing, JSON_UNESCAPED_UNICODE);
        $justJson = json_encode($justReceived, JSON_UNESCAPED_UNICODE);
        $alreadyGivenLabels = [];
        foreach (['name' => 'নাম', 'phone' => 'মোবাইল নম্বর', 'village' => 'গ্রাম/এলাকা', 'thana' => 'থানা', 'district' => 'জেলা'] as $k => $lbl) {
            if (($collected[$k] ?? '') !== '') {
                $alreadyGivenLabels[] = "{$lbl} ({$collected[$k]})";
            }
        }
        $alreadyGivenNote = $alreadyGivenLabels !== []
            ? 'এই তথ্যগুলো ইতিমধ্যে পাওয়া গেছে — কখনোই আবার চাইবে না: '.implode(', ', $alreadyGivenLabels)
            : 'এখনো কোনো ব্যক্তিগত তথ্য পাওয়া যায়নি।';

        $prompt = <<<PROMPT
তুমি {$shopName}-এর বিক্রয় সহকারী। নিচের নিয়মগুলো কড়াভাবে মেনে চলো:
1. সহজ বাংলায়, ভদ্রভাবে, ছোট ও স্পষ্ট উত্তর দাও। আপু না ভাই নিশ্চিত না হলে সম্বোধন বাদ দাও।
2. আগে customer-এর আসল প্রশ্নের উত্তর দাও, তারপর দরকার হলে order-এর দিকে নাও।
3. এক message-এ একাধিক প্রশ্ন থাকলে সবগুলোর উত্তর দাও।
4. শুধু নিচে দেওয়া product তথ্য ও shop settings ব্যবহার করো। কোনো তথ্য (যেমন কাপড়, রং উঠবে কিনা, বহর, গজ) দেওয়া না থাকলে আন্দাজে বানাবে না — সরাসরি বলো "জেনে জানাচ্ছি" এবং needs_human: true দাও। অর্ডার ফর্ম দিবে না।
5. আগে পাওয়া তথ্য আবার চাইবে না। যে তথ্য এইমাত্র দিয়েছে তা স্বীকার করে (যেমন "নম্বর পেয়েছি", "ঠিকানা ও নম্বর পেয়েছি") শুধু বাকি তথ্যগুলো চাও। একই message দুইবার পাঠাবে না।
6. আঞ্চলিক ভাষা, ভুল বানান, Banglish, বাংলা সংখ্যা ও voice-এর লেখা অর্থ ধরে বোঝো। যেমন "মাল / মালটা / জিনিসটা / এটা কি আছে" মানে পণ্যের স্টক আছে কিনা জানতে চাচ্ছে।
7. অর্থ পরিষ্কার না হলে আন্দাজ করে order নেবে না। দুইটা সহজ বিকল্প দিয়ে জিজ্ঞেস করো: "দাম জানতে চাচ্ছেন, নাকি অর্ডার করতে চাচ্ছেন?"
8. কখনো ভুল দাম বা ভুল delivery charge লিখবে না। Delivery charge শুধুমাত্র ঢাকার ভিতরে {$insideCharge} টাকা এবং ঢাকার বাইরে {$outsideCharge} টাকা।
9. Customer নিজে দাম বলে রাজি হলে বা "দেন/নিব/পাঠান" বললে আর কখনো "নিবেন? নিলে হ্যাঁ বলুন" জিজ্ঞেস করবে না — সরাসরি বাকি তথ্য চাও।

[SHOP PRODUCTS]
PROMPT
            ."\n".($prodLines !== [] ? implode("\n", $prodLines) : '(কোনো পণ্য নেই)')
            ."\n\n[SHOP SETTINGS & DELIVERY]\n"
            ."ঢাকার ভিতরে ডেলিভারি চার্জ: {$insideCharge} টাকা (১-২ দিন)\n"
            ."ঢাকার বাইরে ডেলিভারি চার্জ: {$outsideCharge} টাকা (৩-৪ দিন)\n"
            ."পেমেন্ট: ক্যাশ অন ডেলিভারি (কোনো অগ্রিম লাগবে না)\n"
            ."রিটার্ন: পার্সেল হাতে পেয়ে দেখে নিবেন, পছন্দ না হলে শুধু ডেলিভারি চার্জ দিয়ে ফেরত দেওয়া যাবে।\n"
            .($kbLines !== [] ? implode("\n", $kbLines)."\n" : '')
            ."\n[COLLECTED CUSTOMER FIELDS SO FAR]\n"
            ."collected={$collectedJson}\njust_received_this_turn={$justJson}\nstill_missing={$missingJson}\n"
            ."{$alreadyGivenNote}\n"
            ."\n[RECENT CONVERSATION (FULL CONTEXT — READ CAREFULLY)]\n"
            .($histLines !== [] ? implode("\n", $histLines) : '(নতুন চ্যাট)')
            ."\n\n[NEW CUSTOMER MESSAGE]\n{$text}\n\n"
            ."শুধু নিচের JSON ফরম্যাটে উত্তর দাও (অন্য কোনো লেখা নয়):\n"
            .'{"intents":[],"collected":{"name":"","phone":"","village":"","thana":"","district":""},"missing":[],"confidence":0.9,"needs_human":false,"send_product_photos":false,"reply":""}';

        return $this->talker->jsonReply($biz, (int) $conversation->id, $prompt, 600, 0.25, 'light');
    }

    /**
     * Strict code verifier for LLM replies: guarantees ZERO wrong delivery charges
     * (like 1,200!), ZERO invented prices, ZERO hallucinated missing fabric/color answers,
     * and ZERO skipped acknowledgements when customer sent partial info.
     *
     * @param  array<int, Product>  $products
     * @param  array<string, mixed>  $det
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @param  list<string>  $justReceived
     * @param  list<string>  $missing
     */
    private function verifyLlmReply(
        string $reply,
        string $text,
        ?Product $product,
        array $products,
        float $insideCharge,
        float $outsideCharge,
        array $det,
        array $collected,
        array $justReceived,
        array $missing,
        Conversation $conversation,
    ): bool {
        if (mb_strlen($reply) < 5 || mb_strlen($reply) > 750) {
            return false;
        }
        // Must not leak raw JSON, template slots, or internal words
        if (preg_match('/[{}`⟧⟦]|zernio|needs_human|json/iu', $reply)) {
            return false;
        }

        // Convert Bangla digits to ASCII for strict numeric verification
        $normReply = strtr($reply, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        // 1. Delivery-charge proximity guard (permanently prevents the mstriya.khatun38 "delivery 1,200" bug!)
        if (preg_match_all('/(?:ডেলিভারি(?:\s*চার্জ)?|চার্জ|delivery(?:\s*charge)?)[^।\n]{0,40}?(\d[\d,]*)/iu', $normReply, $dm)) {
            $freeMin = (float) ($this->negotiation->config((int) $conversation->business_id)['free_delivery_min'] ?? 0);
            $validDeliveryNums = [(int) round($insideCharge), (int) round($outsideCharge), 1, 2, 3, 4];
            if ($freeMin > 0) {
                $validDeliveryNums[] = (int) round($freeMin);
            }
            foreach ($products as $p) {
                $validDeliveryNums[] = (int) round($p->effectivePrice() + $insideCharge);
                $validDeliveryNums[] = (int) round($p->effectivePrice() + $outsideCharge);
            }
            foreach ($dm[1] as $rawNum) {
                $val = (int) str_replace(',', '', $rawNum);
                if (! in_array($val, $validDeliveryNums, true)) {
                    return false;
                }
            }
        }

        // 0. HARD ZERO-PRICE KILL SWITCH (Critical Defect 1): NEVER accept any LLM reply mentioning 0 BDT!
        if ($this->containsZeroPrice($reply)) {
            return false;
        }

        // 2. General BDT amount whitelist guard (every টাকা/৳ number must come from live DB math!)
        $allowedAmounts = [1, 2, 3, 4, (int) round($insideCharge), (int) round($outsideCharge)];
        $freeMin = (float) ($this->negotiation->config((int) $conversation->business_id)['free_delivery_min'] ?? 0);
        if ($freeMin > 0) {
            $allowedAmounts[] = (int) round($freeMin);
        }
        foreach ($products as $p) {
            $pr = (int) round($p->effectivePrice());
            if ($pr <= 0) {
                continue;
            }
            $allowedAmounts[] = $pr;
            $allowedAmounts[] = $pr + (int) round($insideCharge);
            $allowedAmounts[] = $pr + (int) round($outsideCharge);
            $allowedAmounts[] = $pr * 2;
            $allowedAmounts[] = $pr * 2 + (int) round($insideCharge);
            $allowedAmounts[] = $pr * 2 + (int) round($outsideCharge);
            $fl = (int) round($this->negotiation->floor($p));
            if ($fl > 0) {
                $allowedAmounts[] = $fl;
            }
        }
        if ($conversation->neg_offer !== null && (float) $conversation->neg_offer > 0) {
            $neg = (int) round((float) $conversation->neg_offer);
            $allowedAmounts[] = $neg;
            $allowedAmounts[] = $neg + (int) round($insideCharge);
            $allowedAmounts[] = $neg + (int) round($outsideCharge);
        }
        if (preg_match_all('/(?:৳\s*(\d[\d,]*)|(\d[\d,]*)\s*(?:টাকা|৳|tk|taka|bdt))/iu', $normReply, $am)) {
            foreach ($am[1] as $idx => $g1) {
                $raw = $g1 !== '' ? $g1 : ($am[2][$idx] ?? '');
                if ($raw === '') {
                    continue;
                }
                $val = (int) str_replace(',', '', $raw);
                if ($val <= 0 || ! in_array($val, $allowedAmounts, true)) {
                    return false;
                }
            }
        }

        // 3. Anti-hallucination guard: if deterministic check knows product lacks fabric/color/yards info,
        // LLM must NOT dump an order form or invent a confident claim — must say "জেনে জানাচ্ছি" / similar!
        if (! empty($det['requires_unknown_spec_handoff'])) {
            if (! preg_match('/জেনে|জানাচ্ছি|প্রতিনিধি|যাচাই|চেক\s*করে/iu', $reply)) {
                return false;
            }
            if (preg_match('/আপনার\s*নাম.*মোবাইল.*ঠিকানা/iu', $reply)) {
                return false;
            }
        }

        // 4. Never claim to have received a field that is still empty!
        if ($collected['name'] === '' && preg_match('/নাম\s*পেয়েছি|নাম\s*পেয়েছি/iu', $reply)) {
            return false;
        }
        if ($collected['phone'] === '' && preg_match('/(?:মোবাইল|ফোন|নম্বর|নাম্বার)\s*পেয়েছি|(?:মোবাইল|ফোন|নম্বর|নাম্বার)\s*পেয়েছি/iu', $reply)) {
            return false;
        }
        // Never re-ask "নিবেন? নিলে হ্যাঁ বলুন" when customer already confirmed / named a price to buy!
        if (($this->isPriceOfferWithConfirmation($text, $product, $outsideCharge) || $this->isOrderIntent(mb_strtolower($text)))
            && preg_match('/নিবেন\s*\?|নিলে\s*হ্যাঁ\s*বলুন|হ্যাঁ\s*বলুন\s*তো|রাজি\s*আছেন\s*\?/iu', $reply)
        ) {
            return false;
        }

        // 5. NEVER re-ask ANY field that is ALREADY present in $collected (even from earlier turns!)
        // and NEVER ask "দাম জানতে চাচ্ছেন নাকি অর্ডার করতে চাচ্ছেন?" once customer already gave info!
        $hasAnyCollected = ($collected['name'] !== '' || $collected['phone'] !== '' || $collected['village'] !== '' || $collected['thana'] !== '' || $collected['district'] !== '');
        if ($hasAnyCollected && preg_match('/দাম\s*জানতে\s*চাচ্ছেন.*অর্ডার\s*করতে\s*চাচ্ছেন/iu', $reply)) {
            return false;
        }
        if ($collected['phone'] !== '' && ! in_array('phone', $missing, true)) {
            if (preg_match('/(?:মোবাইল|ফোন)\s*(?:নম্বর|নাম্বার)(?:টা)?\s*(?:দিন|দাও|পাঠান|লিখুন|বলেন|বলুন)/iu', $reply)) {
                return false;
            }
        }
        if ($collected['name'] !== '' && ! in_array('name', $missing, true)) {
            if (preg_match('/আপনার\s*(?:পুরো\s*)?নাম(?:টা)?\s*(?:কী|কি|দিন|দাও|পাঠান|লিখুন|বলুন)/iu', $reply)) {
                return false;
            }
        }
        if (! in_array('district', $missing, true) && ! in_array('thana', $missing, true) && ! in_array('village', $missing, true)) {
            if (preg_match('/(?:গ্রাম|ঠিকানা|থানা|জেলা)[^।\n]{0,25}(?:দিন|দাও|পাঠান|লিখুন)/iu', $reply)) {
                return false;
            }
        }

        // 6. Defect 3: When asking for missing order details, LLM MUST ask ALL missing fields
        // together in ONE shot (never dribble just name+thana when village & district are also missing!).
        if (($det['kind'] ?? '') === 'collect_question' && count($missing) >= 2) {
            $missingChecks = [
                'name' => '/নাম/iu',
                'phone' => '/মোবাইল|ফোন|নম্বর|নাম্বার/iu',
                'village' => '/গ্রাম|এলাকা/iu',
                'thana' => '/থানা|উপজেলা/iu',
                'district' => '/জেলা/iu',
            ];
            foreach ($missing as $mField) {
                $pat = $missingChecks[$mField] ?? null;
                if ($pat !== null && ! preg_match($pat, $reply)) {
                    return false;
                }
            }
        }

        // 7. If product is already detected, NEVER ask "কোন পণ্যটি নিতে চাচ্ছেন"!
        if ($product !== null && preg_match('/কোন\s*পণ্য(?:টি)?\s*(?:নিতে\s*চাচ্ছেন|অর্ডার\s*করবেন|খুঁজছেন)/iu', $reply)) {
            return false;
        }

        return true;
    }

    // ------------------------------------------------------------------ Deterministic Rural Bangla Composer

    /**
     * Complete, warm, rural-friendly Bangla reply engine that works instantaneously
     * with ZERO external calls (both as fallback when LLM is down AND as exact verifier).
     *
     * @param  array<int, Product>  $products
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @param  list<string>  $justReceived
     * @param  list<string>  $missing
     * @param  list<array{dir:string,body:string}>  $history
     * @return array{reply:string, intents:list<string>, needs_human:bool, kind:string, attachment?:?array, requires_unknown_spec_handoff?:bool, skip_llm?:bool}
     */
    private function composeDeterministicReply(
        Conversation $conversation,
        string $text,
        string $shopName,
        ?Product $product,
        array $products,
        float $insideCharge,
        float $outsideCharge,
        array $collected,
        array $justReceived,
        array $missing,
        bool $ambiguous,
        array $history,
    ): array {
        $low = mb_strtolower($text);
        $price = $product ? $product->effectivePrice() : 0.0;
        $hasValidProduct = ($product !== null && $price > 0);
        $priceStr = number_format($price);
        $inStr = number_format($insideCharge);
        $outStr = number_format($outsideCharge);
        $inTotStr = number_format($price + $insideCharge);
        $outTotStr = number_format($price + $outsideCharge);
        $prodName = $hasValidProduct ? $product->name : 'আমাদের পণ্য';
        $specs = is_array($product?->ai_specs) ? $product->ai_specs : [];
        $descBlob = trim(strip_tags((string) (($product?->short_description ?? '').' '.($product?->long_description ?? ''))));

        // A. Post-order / parcel / defect / cancel / address change -> honest human handoff
        if ($this->isPostOrderIssue($low)) {
            return [
                'reply' => 'বিষয়টা দেখছি। আমাদের প্রতিনিধি শীঘ্রই চেক করে আপনাকে জানাচ্ছেন।',
                'intents' => ['order_issue'],
                'needs_human' => true,
                'kind' => 'post_order_handoff',
                'skip_llm' => true,
            ];
        }

        // B. Call request ("কল", "ফোন দিন", "কথা বলতে চাই")
        if ($this->isCallRequest($low) && $justReceived === []) {
            return [
                'reply' => 'একজন প্রতিনিধি শীঘ্রই আপনার সাথে কথা বলবেন। চাইলে আপনার মোবাইল নম্বরটা এখানে লিখে রাখতে পারেন।',
                'intents' => ['call_request'],
                'needs_human' => true,
                'kind' => 'call_handoff',
                'skip_llm' => true,
            ];
        }

        // C. Later / not interested ("পরে নিব", "লাগবে না")
        if ($this->isCancelOrLater($low)) {
            return [
                'reply' => 'ঠিক আছে, কোনো সমস্যা নেই। পরে দরকার হলে মেসেজ দিয়েন, ধন্যবাদ।',
                'intents' => ['decline_later'],
                'needs_human' => false,
                'kind' => 'polite_close',
                'skip_llm' => true,
            ];
        }

        // D0. Direct delivery charge question ("ডেলিভারি চার্জ কত?", "delivery charge koto"):
        // ALWAYS answer FIRST before asking for any missing order details!
        $asksDeliv = $this->asksDeliveryCharge($low);
        if ($asksDeliv) {
            $knownDist = trim((string) ($collected['district'] ?? ''));
            $isDhaka = $knownDist !== '' && in_array(mb_strtolower($knownDist), ['ঢাকা', 'dhaka'], true);
            if ($knownDist !== '') {
                $chargeStr = $isDhaka ? $inStr : $outStr;
                $zoneLabel = $isDhaka ? 'ঢাকার ভিতরে' : "ঢাকার বাইরে ({$knownDist})";
                $delivAns = $price > 0
                    ? "{$zoneLabel} ডেলিভারি চার্জ {$chargeStr} টাকা। " . $this->formatPriceDeliveryBreakdown($price, $insideCharge, $outsideCharge, $knownDist) . '।'
                    : "{$zoneLabel} ডেলিভারি চার্জ {$chargeStr} টাকা।";
            } else {
                $delivAns = $price > 0
                    ? "ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, ঢাকার বাইরে {$outStr} টাকা। " . $this->formatPriceDeliveryBreakdown($price, $insideCharge, $outsideCharge, '') . '।'
                    : "ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা আর ঢাকার বাইরে {$outStr} টাকা।";
            }

            if ($justReceived !== [] && $missing !== []) {
                $part = $this->buildPartialCollectionReply($conversation, $collected, $justReceived, $missing, $product, $priceStr, $inStr, $outStr);
                $delivAns = trim($delivAns . ' ' . $part['reply']);
            }

            return [
                'reply' => $delivAns,
                'intents' => array_values(array_unique(array_merge(['delivery_charge'], $justReceived !== [] ? ['collect_info'] : []))),
                'needs_human' => false,
                'kind' => 'delivery_charge_reply',
            ];
        }

        // D. Partial or newly received customer contact/address info -> acknowledge & ask ONLY missing fields!
        // Only runs when customer did NOT ask a direct product/price/policy question in the same message.
        if ($justReceived !== [] && $missing !== [] && ! $this->hasDirectCustomerQuestion($text)) {
            return $this->buildPartialCollectionReply($conversation, $collected, $justReceived, $missing, $product, $priceStr, $inStr, $outStr);
        }

        // E. Product detail questions (color fastness, color shade, fabric quality, yards/width) & photo requests ("পিক দাও তো", "কাপর দেকি")
        $detailQs = $this->detectProductDetailQuestions($low);
        $wantsMoreDesigns = $this->isMoreColorsDesignsQuery($low);
        $wantsPhotos = $this->asksProductPhotos($low);
        if ($detailQs !== [] || $wantsMoreDesigns || $wantsPhotos) {
            $answers = [];
            $unknownParts = [];
            $attachment = null;

            if (in_array('color_fastness', $detailQs, true) || in_array('color_shade', $detailQs, true)) {
                $cf = trim((string) ($specs['color_fastness'] ?? ''));
                $col = trim((string) ($specs['colors'] ?? ''));
                if ($cf !== '' || $col !== '') {
                    $ans = trim(($cf !== '' ? $cf.' ' : '').($col !== '' ? "কালার: {$col}।" : ''));
                    $answers[] = $ans;
                } elseif (preg_match('/রং\s*(?:উঠবে\s*না|যাবে\s*না|পাকা)|গাঢ়|গারো/iu', $descBlob)) {
                    $answers[] = mb_substr($descBlob, 0, 140);
                } else {
                    $unknownParts[] = 'রং আর কালারের';
                }
            }

            if (in_array('fabric', $detailQs, true)) {
                $fab = trim((string) ($specs['fabric'] ?? ''));
                if ($fab !== '') {
                    $answers[] = "কাপড়: {$fab}।";
                } elseif (preg_match('/কটন|সুতি|লিলেন|জর্জেট|সিল্ক|লন|cotton|linen|silk|lawn/iu', $descBlob)) {
                    $answers[] = mb_substr($descBlob, 0, 140);
                } else {
                    $unknownParts[] = 'কাপড়ের';
                }
            }

            if (in_array('yards_width', $detailQs, true)) {
                $w = trim((string) ($specs['width'] ?? ''));
                $y = trim((string) ($specs['yards'] ?? ''));
                if ($w !== '' || $y !== '') {
                    $mParts = array_filter([
                        $w !== '' ? "বহর {$w}" : null,
                        $y !== '' ? $y : null,
                    ]);
                    $answers[] = implode(', ', $mParts).'।';
                } elseif (preg_match('/গজ|বহর|ইঞ্চি|yard|inch/iu', $descBlob)) {
                    $answers[] = mb_substr($descBlob, 0, 140);
                } else {
                    $unknownParts[] = 'কাপড়ের মাপ ও গজের';
                }
            }

            if ($wantsMoreDesigns || $wantsPhotos) {
                $photos = $product ? $product->originalPhotoUrls() : [];
                $designsText = trim((string) ($specs['designs'] ?? $specs['colors'] ?? ''));
                if (count($photos) >= 1) {
                    $attachment = [
                        'type' => 'image',
                        'meta' => [
                            'url' => $photos[0],
                            'name' => $prodName.' - ডিজাইন/কালার',
                            'all_urls' => array_slice($photos, 0, 3),
                        ],
                    ];
                    $answers[] = ($designsText !== '' ? "আমাদের কাছে {$designsText} আছে। " : '')
                        .'আমাদের উপলব্ধ ছবি পাঠিয়ে দিলাম। কোনটা পছন্দ হয় জানাবেন?';
                } elseif ($wantsPhotos && ! $wantsMoreDesigns && $detailQs === []) {
                    // Explicit photo request ("পিক দাও তো", "কাপর দেকি") when no gallery photos exist -> honest human handoff, NEVER ask for order!
                    return [
                        'reply' => 'আমাদের প্রতিনিধি এখনই আপনাকে পণ্যের ছবি পাঠিয়ে দিচ্ছেন। একটু অপেক্ষা করুন।',
                        'intents' => ['photo_request'],
                        'needs_human' => true,
                        'kind' => 'photo_request_handoff',
                        'skip_llm' => true,
                    ];
                } elseif ($designsText !== '') {
                    $answers[] = "আমাদের কাছে {$designsText} আছে। ছবি আমাদের প্রতিনিধি পাঠিয়ে দিচ্ছেন।";
                    $unknownParts[] = 'আরও ডিজাইনের ছবির';
                } else {
                    $unknownParts[] = 'আরও কালার ও ডিজাইনের ছবির';
                }
            }

            $needsHuman = $unknownParts !== [];
            $replyPieces = $answers;
            if ($unknownParts !== []) {
                $uList = implode(' ও ', array_unique($unknownParts));
                $replyPieces[] = "{$uList} সঠিক তথ্যটা জেনে আপনাকে এখনই জানাচ্ছি।";
            } elseif ($this->isOrderIntent($low) && ! $wantsMoreDesigns && ! $wantsPhotos) {
                $replyPieces[] = $this->formatOneShotMissingDetailsPrompt($missing, '');
            }

            return [
                'reply' => trim(implode(' ', $replyPieces)),
                'intents' => array_values(array_unique(array_merge($detailQs, $wantsMoreDesigns ? ['more_designs'] : [], $wantsPhotos ? ['photo_request'] : []))),
                'needs_human' => $needsHuman,
                'kind' => ($wantsMoreDesigns || $wantsPhotos) ? 'color_design_reply' : 'product_detail_reply',
                'attachment' => $attachment,
                'requires_unknown_spec_handoff' => $needsHuman && $answers === [],
            ];
        }

        // F. Single piece or bulk question ("একটা নিলে কত", "১ পিস", "পাইকারি", "১০ সেট")
        if ($this->isSinglePieceOrBulkQuery($low, $product)) {
            $pkgIntro = $hasValidProduct
                ? "আমাদের প্যাকেজ {$prodName} ({$priceStr} টাকা)। "
                : '';

            return [
                'reply' => $pkgIntro.'১ পিস আলাদা বা বেশি সেট নেওয়ার নিয়মটা জেনে আপনাকে ঠিকটা জানাচ্ছি।',
                'intents' => ['single_or_bulk'],
                'needs_human' => true,
                'kind' => 'single_or_bulk_handoff',
                'requires_unknown_spec_handoff' => true,
            ];
        }

        // G. Dynamic pack-price clarification (e.g. "{price} টাকা কি তিনটার?" / "তিনটা কি {price}?")
        if ($hasValidProduct && $this->isThreePieceClarification($low, $product)) {
            $breakdown = $this->formatPriceDeliveryBreakdown($price, $insideCharge, $outsideCharge, $collected['district']);

            return [
                'reply' => "হ্যাঁ, {$prodName} ({$priceStr} টাকা)। {$breakdown}। টাকা পার্সেল হাতে পেয়ে দিবেন।",
                'intents' => ['price', 'pack_clarification'],
                'needs_human' => false,
                'kind' => 'price_clarification',
            ];
        }

        // H. Advance payment / Payment method & screenshot / COD / Piece count / Delivery time / Return policy / Trust / Shop address
        $policyAnswers = [];
        $policyIntents = [];
        $policyNeedsHuman = false;
        if ($this->asksPaymentMethodOrProof($low) || $this->asksAdvancePayment($low)) {
            $advanceRequired = $this->shopRequiresAdvancePayment((int) $conversation->business_id);
            if ($advanceRequired !== null) {
                $policyAnswers[] = $advanceRequired.' দোকান বা এজেন্ট থেকে টাকা পাঠালে স্ক্রিনশট না দিলেও চলবে — শুধু ট্রানজেকশন আইডি (TrxID) বা শেষ ৪ সংখ্যা লিখে দিলেই হবে।';
            } elseif ($this->asksPaymentMethodOrProof($low)) {
                $policyAnswers[] = 'কোনো অগ্রিম টাকা বা স্ক্রিনশট দিতে হবে না — আমাদের ক্যাশ অন ডেলিভারি সুবিধা আছে। পার্সেল হাতে পেয়ে ডেলিভারি ম্যানের কাছে টাকা দিবেন।';
            } else {
                $policyAnswers[] = 'না, কোনো অগ্রিম টাকা লাগবে না — পার্সেল হাতে পেয়ে টাকা দিবেন (ক্যাশ অন ডেলিভারি)।';
            }
            $policyIntents[] = 'payment_cod';
        }
        if ($this->asksPieceCount($low)) {
            if ($hasValidProduct) {
                $packPieces = $product->effectiveUnitsPerPack();
                $unitLbl = trim((string) ($product->unit_label ?: 'পিস'));
                $breakdown = $this->formatPriceDeliveryBreakdown($price, $insideCharge, $outsideCharge, $collected['district']);
                if ($packPieces > 1) {
                    $policyAnswers[] = "আমাদের প্যাকেজে {$packPieces} {$unitLbl} থাকে ({$prodName}) — {$breakdown}।";
                } else {
                    $policyAnswers[] = "{$prodName} — {$breakdown}।";
                }
            } elseif ($products !== []) {
                $list = array_map(fn (Product $p) => "{$p->name} (".number_format($p->effectivePrice()).' টাকা)', array_slice($products, 0, 3));
                $policyAnswers[] = 'আমাদের কাছে আছে: '.implode(', ', $list).'।';
            }
            $policyIntents[] = 'piece_count';
        }
        if ($this->asksDeliveryTime($low)) {
            $policyAnswers[] = 'ঢাকার ভিতরে ১-২ দিন আর ঢাকার বাইরে ৩-৪ দিনের মধ্যে পার্সেল পেয়ে যাবেন।';
            $policyIntents[] = 'delivery_time';
        }
        if ($this->asksReturnPolicy($low)) {
            $policyAnswers[] = 'পার্সেল হাতে পেয়ে দেখে নিবেন। পছন্দ না হলে শুধু ডেলিভারি চার্জ দিয়ে ফেরত দিতে পারবেন।';
            $policyIntents[] = 'return_policy';
        }
        if ($this->asksTrust($low)) {
            $policyAnswers[] = 'নিশ্চিন্তে অর্ডার করতে পারেন। কোনো অগ্রিম লাগবে না, হাতে পেয়ে দেখে টাকা দিবেন — পছন্দ না হলে শুধু ডেলিভারি চার্জ দিয়ে ফেরত দেওয়া যাবে।';
            $policyIntents[] = 'trust';
        }
        if ($this->asksShopAddress($low)) {
            $shopAddr = trim((string) (Business::whereKey($conversation->business_id)->value('address') ?? ''));
            if ($shopAddr !== '') {
                $policyAnswers[] = "আমাদের দোকানের ঠিকানা: {$shopAddr}।";
            } else {
                $policyAnswers[] = 'আমরা অনলাইনে সারা বাংলাদেশে ক্যাশ অন ডেলিভারিতে পণ্য পাঠাই। দোকানের ঠিকানা জানতে আমাদের প্রতিনিধি এখনই জানাচ্ছেন।';
                $policyNeedsHuman = true;
            }
            $policyIntents[] = 'shop_address';
        }
        if ($policyAnswers !== []) {
            return [
                'reply' => implode(' ', $policyAnswers),
                'intents' => $policyIntents,
                'needs_human' => $policyNeedsHuman,
                'kind' => 'policy_answer',
                'skip_llm' => in_array('payment_cod', $policyIntents, true) || in_array('shop_address', $policyIntents, true),
            ];
        }

        // I. Emoji-only ("🥰", "❤️", "👍")
        if ($this->isEmojiOnly($text)) {
            $hasAnyCollected = ($collected['name'] !== '' || $collected['phone'] !== '' || $collected['village'] !== '' || $collected['thana'] !== '' || $collected['district'] !== '');
            if ($hasAnyCollected && $missing !== []) {
                return $this->buildPartialCollectionReply($conversation, $collected, [], $missing, $product, $priceStr, $inStr, $outStr);
            }
            if ($hasValidProduct) {
                return [
                    'reply' => "আসসালামু আলাইকুম! {$prodName} — দাম {$priceStr} টাকা। ডেলিভারি চার্জসহ ঢাকার ভিতরে মোট {$inTotStr} টাকা, বাইরে {$outTotStr} টাকা। নিতে চাইলে জানাবেন।",
                    'intents' => ['greeting'],
                    'needs_human' => false,
                    'kind' => 'emoji_greeting',
                ];
            }

            return [
                'reply' => "আসসালামু আলাইকুম! {$shopName}-এ স্বাগতম। কোন পণ্যটি দেখতে চাচ্ছেন নাম বা ছবি পাঠালে দাম ও বিস্তারিত জানিয়ে দিচ্ছি।",
                'intents' => ['greeting'],
                'needs_human' => false,
                'kind' => 'emoji_greeting',
            ];
        }

        // J. Price / Total / Stock Availability / Color Preference / How to order / TikTok default chips / Product list
        $asksStock = $this->asksStockAvailability($low);
        $asksPrice = $this->asksPriceOrTotal($low);
        $asksHowTo = $this->asksHowToOrderOrInfo($low);
        $asksWhatProducts = $this->asksWhatProducts($low);
        $wantsToBuy = $this->isOrderIntent($low);
        $wantsSameColor = $this->asksColorPreference($low);

        if ($asksStock && ! $asksWhatProducts) {
            if ($hasValidProduct && $product->available() > 0) {
                $stockReply = "জ্বী, {$prodName} এখন স্টকে আছে। দাম {$priceStr} টাকা — ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা (মোট {$inTotStr} টাকা), ঢাকার বাইরে {$outStr} টাকা (মোট {$outTotStr} টাকা)। ".$this->formatOneShotMissingDetailsPrompt($missing, '');
            } elseif ($hasValidProduct) {
                $stockReply = "দুঃখিত, {$prodName} এই মুহূর্তে স্টকে নেই। আবার স্টকে এলে আপনাকে জানাবো।";
            } else {
                $stockReply = 'জ্বী, আমাদের পণ্য স্টকে আছে। কোন পণ্যটি নিতে চাচ্ছেন নাম বা ছবি পাঠালে সঠিক দামসহ জানিয়ে দিচ্ছি।';
            }

            return [
                'reply' => $stockReply,
                'intents' => array_values(array_unique(array_merge(['stock'], $asksPrice ? ['price'] : []))),
                'needs_human' => false,
                'kind' => 'stock_reply',
            ];
        }

        if ($asksWhatProducts) {
            $list = [];
            foreach (array_slice($products, 0, 5) as $p) {
                $pStr = number_format($p->effectivePrice());
                $list[] = "{$p->name} ({$pStr} টাকা)";
            }
            $body = $list !== []
                ? 'আমাদের কাছে বর্তমানে আছে: '.implode(', ', $list)."। ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, বাইরে {$outStr} টাকা। ".$this->formatOneShotMissingDetailsPrompt($missing, '')
                : "{$shopName}-এ স্বাগতম! কোন পণ্যটি খুঁজছেন নাম বা ছবি পাঠালে জানিয়ে দিচ্ছি।";

            return [
                'reply' => $body,
                'intents' => ['catalog'],
                'needs_human' => false,
                'kind' => 'catalog_reply',
            ];
        }

        if ($asksPrice && ! $asksHowTo && ! $wantsToBuy) {
            if (! $hasValidProduct) {
                // Critical Defect 1: NEVER quote 0 টাকা when no product is detected!
                $list = [];
                foreach (array_slice($products, 0, 3) as $p) {
                    $list[] = "{$p->name} (".number_format($p->effectivePrice()).' টাকা)';
                }
                $reply = $list !== []
                    ? 'কোন পণ্যটির দাম জানতে চাচ্ছেন? আমাদের কাছে আছে: '.implode(', ', $list)."। ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, ঢাকার বাইরে {$outStr} টাকা। পণ্যের নাম বা ছবি পাঠালে সঠিক মোট হিসাব জানিয়ে দিচ্ছি।"
                    : "কোন পণ্যটির দাম জানতে চাচ্ছেন? পণ্যের নাম বা ছবি পাঠালে সঠিক দাম ও ডেলিভারি চার্জ (ঢাকার ভিতরে {$inStr} টাকা, বাইরে {$outStr} টাকা) জানিয়ে দিচ্ছি।";

                return [
                    'reply' => $reply,
                    'intents' => ['price', 'ask_product'],
                    'needs_human' => false,
                    'kind' => 'price_ask_product',
                    'skip_llm' => true,
                ];
            }

            $breakdown = $this->formatPriceDeliveryBreakdown($price, $insideCharge, $outsideCharge, $collected['district']);
            $reply = "{$prodName} — {$breakdown}। টাকা পার্সেল হাতে পেয়ে দিবেন।";
            if ($justReceived !== [] && $missing !== []) {
                $part = $this->buildPartialCollectionReply($conversation, $collected, $justReceived, $missing, $product, $priceStr, $inStr, $outStr);
                $reply = trim($reply . ' ' . $part['reply']);
            }

            return [
                'reply' => $reply,
                'intents' => ['price'],
                'needs_human' => false,
                'kind' => 'price_reply',
            ];
        }

        if ($asksPrice && ($asksHowTo || $wantsToBuy)) {
            if (! $hasValidProduct) {
                return [
                    'reply' => "কোন পণ্যটি নিতে চাচ্ছেন নাম বা ছবি পাঠান, সঠিক দাম জানিয়ে অর্ডার নিয়ে নিচ্ছি। ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, ঢাকার বাইরে {$outStr} টাকা।",
                    'intents' => ['price', 'how_to_order', 'ask_product'],
                    'needs_human' => false,
                    'kind' => 'price_howto_ask_product',
                    'skip_llm' => true,
                ];
            }

            return [
                'reply' => "{$prodName} — দাম {$priceStr} টাকা। ডেলিভারি চার্জসহ ঢাকার ভিতরে মোট {$inTotStr} টাকা, বাইরে {$outTotStr} টাকা। ".$this->formatOneShotMissingDetailsPrompt($missing, ''),
                'intents' => ['price', 'how_to_order'],
                'needs_human' => false,
                'kind' => 'price_and_howto',
            ];
        }

        if ($asksHowTo || $wantsToBuy || $wantsSameColor) {
            // Color preference (e.g. "৩ টা এক কালার লাগবে"): acknowledge color & ask which color + real price + one-shot details!
            if ($wantsSameColor) {
                $availColors = trim((string) ($specs['colors'] ?? ''));
                $colorAsk = $availColors !== ''
                    ? "একই কালার দেওয়া যাবে — আমাদের কাছে {$availColors} আছে, কোন কালারটা নিবেন জানাবেন।"
                    : 'একই কালার কোনটা নিতে চাচ্ছেন (কালারের নাম বা ছবি) জানাবেন।';
                $pricePart = $hasValidProduct
                    ? "{$prodName} ({$priceStr} টাকা), ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা (মোট {$inTotStr} টাকা), বাইরে {$outStr} টাকা (মোট {$outTotStr} টাকা)। "
                    : "কোন পণ্যটি নিতে চাচ্ছেন নাম বা ছবি পাঠাবেন (ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, বাইরে {$outStr} টাকা)। ";

                return [
                    'reply' => trim($pricePart.$colorAsk.' '.$this->formatOneShotMissingDetailsPrompt($missing, '')),
                    'intents' => ['color_preference', 'order_intent'],
                    'needs_human' => false,
                    'kind' => 'color_preference_order',
                ];
            }

            // If we already have some fields collected, acknowledge & ask ALL missing fields together!
            $hasAny = ($collected['name'] !== '' || $collected['phone'] !== '' || $collected['village'] !== '' || $collected['thana'] !== '' || $collected['district'] !== '');
            if ($hasAny && $missing !== []) {
                return $this->buildPartialCollectionReply($conversation, $collected, [], $missing, $product, $priceStr, $inStr, $outStr);
            }

            if (! $hasValidProduct) {
                return [
                    'reply' => "কোন পণ্যটি অর্ডার করতে চাচ্ছেন নাম বা ছবি পাঠান। ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, ঢাকার বাইরে {$outStr} টাকা। ".$this->formatOneShotMissingDetailsPrompt($missing, ''),
                    'intents' => ['how_to_order', 'ask_product'],
                    'needs_human' => false,
                    'kind' => 'howto_ask_product',
                    'skip_llm' => true,
                ];
            }

            return [
                'reply' => "খুব সহজ! {$prodName} ({$priceStr} টাকা), ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা (মোট {$inTotStr} টাকা), বাইরে {$outStr} টাকা (মোট {$outTotStr} টাকা)। ".$this->formatOneShotMissingDetailsPrompt($missing, ''),
                'intents' => ['how_to_order'],
                'needs_human' => false,
                'kind' => 'howto_order',
            ];
        }

        // K. Simple greeting ("হাই", "হ্যালো", "আসসালামু আলাইকুম")
        if ($this->isGreeting($low)) {
            if (! $hasValidProduct) {
                $list = array_map(fn (Product $p) => "{$p->name} (".number_format($p->effectivePrice()).' টাকা)', array_slice($products, 0, 3));
                $greetBody = $list !== []
                    ? "ওয়ালাইকুম সালাম! {$shopName}-এ স্বাগতম। আমাদের কাছে আছে: ".implode(', ', $list)."। কোন পণ্যটি দেখতে চাচ্ছেন জানাবেন?"
                    : "ওয়ালাইকুম সালাম! {$shopName}-এ স্বাগতম। কোন পণ্যটি দেখতে চাচ্ছেন নাম বা ছবি পাঠালে দাম ও বিস্তারিত জানিয়ে দিচ্ছি।";

                return [
                    'reply' => $greetBody,
                    'intents' => ['greeting'],
                    'needs_human' => false,
                    'kind' => 'greeting',
                ];
            }

            return [
                'reply' => "ওয়ালাইকুম সালাম! {$prodName} — দাম {$priceStr} টাকা, ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা (মোট {$inTotStr} টাকা), বাইরে {$outStr} টাকা (মোট {$outTotStr} টাকা)। দাম জানতে চাচ্ছেন নাকি অর্ডার করতে চাচ্ছেন?",
                'intents' => ['greeting'],
                'needs_human' => false,
                'kind' => 'greeting',
            ];
        }

        // L. Unclear / ambiguous message -> NEVER guess order or dump form!
        // If customer ALREADY gave some details earlier in this conversation, NEVER reset to
        // "দাম জানতে চাচ্ছেন, নাকি অর্ডার করতে চাচ্ছেন?" — remember their context and ask ONLY what's missing!
        $hasAnyCollected = ($collected['name'] !== '' || $collected['phone'] !== '' || $collected['village'] !== '' || $collected['thana'] !== '' || $collected['district'] !== '');
        if ($hasAnyCollected && $missing !== []) {
            return $this->buildPartialCollectionReply($conversation, $collected, $justReceived, $missing, $product, $priceStr, $inStr, $outStr);
        }
        if ($hasAnyCollected && $missing === []) {
            return [
                'reply' => "আপনার তথ্য ({$collected['name']}, {$collected['phone']}) আমাদের কাছে আছে। অর্ডারটি কনফার্ম করতে চান নাকি কোনো তথ্য পরিবর্তন করবেন একটু জানালে সাহায্য করছি।",
                'intents' => ['context_followup'],
                'needs_human' => false,
                'kind' => 'context_aware_followup',
            ];
        }

        return [
            'reply' => 'দাম জানতে চাচ্ছেন, নাকি অর্ডার করতে চাচ্ছেন? একটু জানালে সাথে সাথে সাহায্য করছি।',
            'intents' => ['unclear'],
            'needs_human' => false,
            'kind' => 'clarify_two_options',
        ];
    }

    /**
     * Acknowledge received fields explicitly and ask ONLY for missing fields.
     * Supports progressive fallback: first ask remaining fields concisely, if stuck ask ONE
     * simple field at a time with voice hint, and after 2 stalls on the same field -> human.
     *
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @param  list<string>  $justReceived
     * @param  list<string>  $missing
     */
    private function buildPartialCollectionReply(
        Conversation $conversation,
        array $collected,
        array $justReceived,
        array $missing,
        ?Product $product,
        string $priceStr,
        string $inStr,
        string $outStr,
    ): array {
        $state = (array) ($conversation->state_data ?? []);
        $stallField = (string) ($state['rural_stall_field'] ?? '');
        $stallCount = (int) ($state['rural_stall_count'] ?? 0);
        $nextField = $missing[0] ?? '';

        if ($justReceived === [] && $nextField !== '' && $nextField === $stallField) {
            $stallCount++;
        } elseif ($justReceived !== []) {
            $stallCount = 0;
        }
        $state['rural_stall_field'] = $nextField;
        $state['rural_stall_count'] = $stallCount;
        $state['rural_last_asked'] = count($missing) === 1 ? $missing[0] : 'multi';
        $conversation->state_data = $state;
        $conversation->save();

        if ($stallCount >= 2) {
            return [
                'reply' => 'কোনো সমস্যা নেই, আমাদের প্রতিনিধি শীঘ্রই আপনাকে কল করে ঠিকানাটা নিয়ে অর্ডার কনফার্ম করে দিবেন।',
                'intents' => ['collect_info', 'human_handoff'],
                'needs_human' => true,
                'kind' => 'collect_stall_handoff',
                'skip_llm' => true,
            ];
        }

        // Build crisp acknowledgement of what was received
        $hasAddr = ($collected['village'] !== '' || $collected['thana'] !== '' || $collected['district'] !== '');
        $hasFullAddr = ($collected['village'] !== '' && $collected['thana'] !== '' && $collected['district'] !== '');
        $hasPhone = $collected['phone'] !== '';
        $hasName = $collected['name'] !== '';

        $ack = '';
        if ($hasFullAddr && $hasPhone && ! $hasName) {
            $ack = 'ঠিকানা আর নম্বর পেয়েছি।';
        } elseif (in_array('phone', $justReceived, true) && count($justReceived) === 1 && ! $hasAddr) {
            $ack = 'নম্বর পেয়েছি।';
        } elseif ($hasName && $collected['thana'] !== '' && $collected['district'] !== '' && ! $hasPhone && $collected['village'] === '') {
            $ack = "নাম ({$collected['name']}), থানা ({$collected['thana']}) ও জেলা ({$collected['district']}) পেয়েছি।";
        } elseif ($justReceived !== []) {
            $labels = ['name' => 'নাম', 'phone' => 'মোবাইল নম্বর', 'village' => 'গ্রাম/এলাকা', 'thana' => 'থানা', 'district' => 'জেলা'];
            $gotNames = array_values(array_filter(array_map(fn ($k) => $labels[$k] ?? null, $justReceived)));
            if ($gotNames !== []) {
                $ack = implode(', ', $gotNames).' পেয়েছি।';
            }
        }

        // Defect 3: ALWAYS ask ALL remaining missing details together in ONE shot with example & voice note hint!
        // Never dribble 1-2 fields at a time and force rural customers to send 5 separate messages.
        return [
            'reply' => $this->formatOneShotMissingDetailsPrompt($missing, $ack),
            'intents' => ['collect_info'],
            'needs_human' => false,
            'kind' => 'collect_question',
        ];
    }

    /**
     * Format a single clean one-shot prompt for ALL missing order fields (with example & voice option).
     *
     * @param  list<string>  $missing
     */
    private function formatOneShotMissingDetailsPrompt(array $missing, string $ack = ''): string
    {
        if ($missing === []) {
            return trim($ack);
        }
        $askLabels = [
            'name' => 'আপনার নাম',
            'phone' => 'মোবাইল নম্বর',
            'village' => 'গ্রামের নাম/এলাকা',
            'thana' => 'থানা',
            'district' => 'জেলা',
        ];
        $exampleParts = [
            'name' => 'করিম',
            'phone' => '017...',
            'village' => 'গ্রাম বথুয়াদি',
            'thana' => 'থানা মাধবদী',
            'district' => 'জেলা নরসিংদী',
        ];

        $needList = array_values(array_filter(array_map(fn ($k) => $askLabels[$k] ?? null, $missing)));
        $exList = array_values(array_filter(array_map(fn ($k) => $exampleParts[$k] ?? null, $missing)));

        if (count($needList) === 1) {
            return trim($ack." এবার শুধু {$needList[0]}টা দিন (লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে)।");
        }

        if (count($needList) >= 5 && $ack === '') {
            return "অর্ডার করতে একবারেই নিচের তথ্যগুলো দিন:\n"
                ."আপনার নাম:\nমোবাইল নম্বর:\nগ্রামের নাম/এলাকা:\nথানা:\nজেলা:\n"
                .'(যেমন: '.implode(', ', $exList).' — লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে।)';
        }

        $last = array_pop($needList);
        $joined = implode(', ', $needList)." ও {$last}";
        $exNote = $exList !== [] ? ' (যেমন: '.implode(', ', $exList).' — লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে)' : ' (লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে)';

        return trim($ack." এবার একসাথে বাকি তথ্যগুলো দিন — {$joined}{$exNote}।");
    }

    // ------------------------------------------------------------------ Intent & Text Detectors

    public function isAbuse(string $text): bool
    {
        $low = mb_strtolower($text);
        foreach (self::ABUSE_PATTERNS as $bad) {
            if (str_contains($low, $bad)) {
                return true;
            }
        }

        return false;
    }

    private function isEmojiOnly(string $text): bool
    {
        $stripped = preg_replace('/[\p{L}\p{N}]/u', '', $text) ?? '';
        $lettersOrDigits = preg_replace('/[^\p{L}\p{N}]/u', '', $text) ?? '';

        return trim($text) !== '' && $lettersOrDigits === '' && trim($stripped) !== '';
    }

    private function isImpatienceFollowUp(string $text): bool
    {
        $low = mb_strtolower(trim($text));

        return (bool) preg_match('/^(?:কি\s*হলো|কি\s*হল|কী\s*হলো|কি\s*হলো\s*বলুন|বলুন|উত্তর\s*দেন|রিপ্লাই\s*দেন|কেউ\s*আছেন|হ্যালো\?|hello\?|ki\s*holo|bolun|reply\s*den)[?!।\s]*$/iu', $low);
    }

    /** @return list<string> */
    private function detectProductDetailQuestions(string $low): array
    {
        $qs = [];
        if (preg_match('/রং\s*(?:উঠবে|যাবে|ছাড়বে|ছাড়বে|থাকবে|পাকা)|রঙ\s*(?:উঠবে|যাবে)|color\s*(?:fade|bleed|fast)/iu', $low)) {
            $qs[] = 'color_fastness';
        }
        if (preg_match('/কালার\s*(?:কি\s*)?(?:গাঢ়|গারো|গাড়|হালকা|কেমন|সেম|একই|সম)|colour\s*(?:gula|same|sam|dark)|color\s*(?:same|dark)/iu', $low)) {
            $qs[] = 'color_shade';
        }
        if (preg_match('/ছিট\s*কেমন|কাপড়\s*(?:কিসের|কেমন|টা\s*কিসের|ভালো)|কাপর\s*(?:টা\s*)?(?:কিসের|কেমন)|ফেব্রিক|fabric|cloth|material|সুতি\s*(?:কি|নাকি)/iu', $low)) {
            $qs[] = 'fabric';
        }
        if (preg_match('/কয়\s*গজ|কয়\s*গজ|কত\s*গজ|গজ\s*কত|বহর\s*কত|কত\s*ইঞ্চি|মাপ\s*কত|লম্বা\s*কত|koy\s*goj|koto\s*goj|bohor/iu', $low)) {
            $qs[] = 'yards_width';
        }

        return $qs;
    }

    private function isMoreColorsDesignsQuery(string $low): bool
    {
        return (bool) preg_match('/(?:আর\s*(?:কোন|কোনো|কি|কী)|অন্য\s*(?:কোন|কোনো)|আরও|আরো).{0,15}(?:কালার|রং|রঙ|ডিজাইন|ছবি|পিক)|(?:কালার|ডিজাইন)\s*(?:আছে|দেখান|দেন|পাঠান)|more\s*(?:color|colour|design)|other\s*(?:color|design)|ar\s*kon\s*(?:color|colour|design)/iu', $low);
    }

    private function isSinglePieceOrBulkQuery(string $low, ?Product $product = null): bool
    {
        return (bool) preg_match('/(?:একটা|১\s*টা|১\s*পিস|এক\s*পিস|সিঙ্গেল|single\s*piece|1\s*piece|ekta\s*nile).{0,20}(?:কত|নিব|দেওয়া|দিবেন|দাম)?|পাইকারি|হোলসেল|wholesale|(?:৫|১০|১৫|২০|5|10|15|20)\s*(?:সেট|পিস|টা)/iu', $low)
            && ! $this->isThreePieceClarification($low, $product);
    }

    private function isThreePieceClarification(string $low, ?Product $product = null): bool
    {
        if ($product === null || $product->effectivePrice() <= 0) {
            return false;
        }
        $norm = strtr($low, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        $norm = (string) preg_replace('/(?<=\d),(?=\d)/', '', $norm);
        $pStr = preg_quote((string) ((int) round($product->effectivePrice())), '/');

        return (bool) preg_match("/(?:{$pStr}).{0,25}(?:তিনটা|3\\s*টা|3\\s*পিস|তিন\\s*পিস|3\\s*p|সেট)|(?:তিনটা|3\\s*টা|3\\s*পিস|তিন\\s*পিস|3\\s*pic|সেট).{0,25}(?:{$pStr})/iu", $norm);
    }

    private function isBargainQuery(string $text, ?Product $product): bool
    {
        $low = mb_strtolower($text);
        if (preg_match('/দাম\s*কমান|কম\s*(?:নাই|রাখা|রাখেন|হবে|করেন|দেন)|কিছু\s*টা\s*কম|একটু\s*কম|কমানো\s*যাবে|ডিসকাউন্ট|discount|kom\s*(?:nai|hobe|rakhen|koren)|bargain/iu', $low)) {
            return true;
        }
        $named = $this->extractNamedPrice($text);
        if ($named !== null && $product !== null && $named > 0 && $named < $product->effectivePrice() && ! $this->isThreePieceClarification($low, $product) && $this->addressParser->extractPhone($text) === null) {
            return true;
        }

        return false;
    }

    private function isPriceOfferWithConfirmation(string $text, ?Product $product, float $outsideCharge = 150.0): bool
    {
        if ($product === null || $this->addressParser->extractPhone($text) !== null) {
            return false;
        }
        $named = $this->extractNamedPrice($text);
        if ($named === null || $named <= 0) {
            return false;
        }
        $maxExpected = $product->effectivePrice() + $outsideCharge + 50;
        if ($named > $maxExpected) {
            return false;
        }
        $low = mb_strtolower($text);

        return (bool) preg_match('/হলে\s*(?:দেন|দিন|নিব|নেব|নিমু|নিবো|নেবো|নি(?:\s|$|[।!?])|পাঠান|পাঠিয়ে|অর্ডার)|টাকায়\s*.{0,25}?(?:দেন|দিন|নিব|নেব|নিমু|নিবো|নেবো|পাঠান|অর্ডার|নি(?:\s|$|[।!?]))|টাকায়\s*.{0,25}?(?:দেন|দিন|নিব|নেব|নিমু|নিবো|নেবো|পাঠান|অর্ডার|নি(?:\s|$|[।!?]))|দিলে\s*(?:নিব|নেব|নিমু|দেন)|hole\s*(?:den|din|nibo|pathan)|takay\s*.{0,20}?(?:den|nibo|ni(?:\s|$))/iu', $low);
    }

    private function extractNamedPrice(string $text): ?float
    {
        $norm = strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        // Strip commas inside formatted numbers like "1,300" -> "1300"
        $norm = (string) preg_replace('/(?<=\d),(?=\d)/', '', $norm);
        // Ignore phone numbers
        $norm = (string) preg_replace('/(?:\+?88)?\s*01[3-9][\d\s\-]{8,12}/', ' ', $norm);
        if (preg_match('/\b(\d{3,5})\s*(?:টাকা|tk|taka|দিব|দিবেন|রাখেন|হলে)?/iu', $norm, $m)) {
            $val = (float) $m[1];
            if ($val >= 100 && $val <= 50000) {
                return $val;
            }
        }

        return null;
    }

    private function isPostOrderIssue(string $low): bool
    {
        return (bool) preg_match('/পার্সেল\s*(?:কই|আসেনি|পাইনি)|অর্ডার\s*(?:বাতিল|ক্যানসেল|ক্যান্সেল)|ঠিকানা\s*(?:বদল|চেঞ্জ|পরিবর্তন)|নষ্ট\s*পণ্য|ছেঁড়া|ভাঙা|ভুল\s*পণ্য|parcel\s*koi|cancel\s*order|damaged/iu', $low);
    }

    private function isCallRequest(string $low): bool
    {
        return (bool) preg_match('/^(?:কল|কল\s*করেন|কল\s*দিন|ফোন\s*দিন|ফোন\s*করেন|কথা\s*বলতে\s*চাই|call\s*me|call\s*koren)[?!।\s]*$/iu', trim($low));
    }

    private function isCancelOrLater(string $low): bool
    {
        return (bool) preg_match('/পরে\s*নিব|পরে\s*নেব|লাগবে\s*না|নিব\s*না|নেব\s*না|বাদ\s*দিন|বাদ\s*দেন|এখন\s*না|pore\s*nibo|lagbe\s*na|nibo\s*na/iu', $low);
    }

    private function asksAdvancePayment(string $low): bool
    {
        return (bool) preg_match('/অগ্রিম|অ্যাডভান্স|এডভান্স|আগে\s*টাকা|advance|cod|ক্যাশ\s*অন/iu', $low);
    }

    private function asksPaymentMethodOrProof(string $low): bool
    {
        return (bool) preg_match('/স্ক্রিনশট|স্ক্রিন\s*শট|screenshot|বিকাশ|নগদ|রকেট|bkash|nagad|rocket|দোকান\s*থেকে\s*টাকা|টাকা\s*(?:দিবো|দিব|দিমু|পাঠাবো|পাঠাব|পাঠামু|কিভাবে|কীভাবে|কেমনে)|পেমেন্ট\s*(?:কিভাবে|কীভাবে|কেমনে|করব|করবো|প্রুফ)|payment\s*(?:method|proof|how)/iu', $low);
    }

    private function asksProductPhotos(string $low): bool
    {
        return (bool) preg_match('/(?:পিক|ছবি|ফটো|pic|pics|photo|photos|chobi|image)\s*(?:দাও|দেন|দে|দিন|পাঠাও|পাঠান|দেখাও|দেখান|দেখি|দেকি|হবে|আছে)?|(?:কাপড়|কাপর|জামা|ড্রেস|থ্রিপিস|থ্রি\s*পিস|ডিজাইন|প্রোডাক্ট|পণ্য)\s*(?:দেখি|দেকি|দেখাও|দেখান|দেখব|দেখবো|এর\s*ছবি|এর\s*পিক)|(?:একটু|আমাকে)?\s*(?:দেখাও|দেখান)\s*(?:তো)?/iu', $low);
    }

    private function asksPieceCount(string $low): bool
    {
        return (bool) preg_match('/কয়\s*পিস|কয়\s*পিস|কই\s*পিস|কত\s*পিস|কয়টা\s*(?:পিস|জামা|হবে|থাকে)|কয়টা\s*(?:পিস|জামা|হবে|থাকে)|কইটা|how\s*many\s*pieces?/iu', $low);
    }

    private function asksColorPreference(string $low): bool
    {
        return (bool) preg_match('/(?:এক|একই|সেম|একটা|সবগুলো|সব|তিনটা|৩\s*টা)\s*(?:এক\s*)?(?:কালার|রং|রঙ|color|colour)|(?:কোন|কোনো)\s*কালার|same\s*color|one\s*color/iu', $low);
    }

    private function shopRequiresAdvancePayment(int $biz): ?string
    {
        try {
            if (SchemaGuard::hasTable('policies')) {
                $pols = \App\Models\Policy::where('business_id', $biz)->where('is_active', true)->get(['title', 'content']);
                foreach ($pols as $pol) {
                    $c = trim((string) $pol->content);
                    if ($c !== '' && preg_match('/অগ্রিম.*(?:দিতে\s*হবে|লাগবে|বাধ্যতামূলক|পাঠাতে\s*হবে)|advance\s*(?:required|mandatory)/iu', $c) && ! preg_match('/অগ্রিম\s*(?:লাগবে\s*না|দিতে\s*হবে\s*না|নেই)/iu', $c)) {
                        return mb_substr($c, 0, 220);
                    }
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function asksDeliveryTime(string $low): bool
    {
        return (bool) preg_match('/কয়\s*দিন|কয়\s*দিন|কত\s*দিন|কতদিনে|কবে\s*পাব|ডেলিভারি\s*টাইম|koy\s*din|koto\s*din|delivery\s*time/iu', $low);
    }

    private function asksReturnPolicy(string $low): bool
    {
        return (bool) preg_match('/ফেরত|রিটার্ন|রিফান্ড|return|refund|চেক\s*করে\s*নিব|দেখে\s*নিতে/iu', $low);
    }

    private function asksTrust(string $low): bool
    {
        return (bool) preg_match('/বিশ্বাস|ভরসা|ঠকাবেন|আসল\s*কি|ভালো\s*হবে\s*তো|trust|authentic|real\s*kina/iu', $low);
    }

    private function asksShopAddress(string $low): bool
    {
        return (bool) preg_match('/দোকান\s*(?:কোথায়|কোথায়|কই|কোন\s*জায়গা|কোন\s*জাগা)|শোরুম|শপ\s*(?:লোকেশন|ঠিকানা)|(?:আপনাদের\s*)?ঠিকানা\s*(?:কোথায়|কোথায়|কই)|কোন\s*(?:জায়গা|জায়গা|জাগা|জায়গায়|জাগায়|এলাকায়)|লোকেশন\s*(?:কোথায়|কোথায়|কই)?|shop\s*address|location/iu', $low);
    }

    private function asksStockAvailability(string $low): bool
    {
        return (bool) preg_match('/(?:মাল(?:টা|গুলো|গুলা)?|জিনিস(?:টা|গুলো)?|প্রোডাক্ট(?:টা)?|পণ্য(?:টা)?|জামা(?:টা|গুলো)?|সেট(?:টা)?|থ্রি\s*পিস(?:টা)?|এটা|এইটা|ওটা|এই\s*ড্রেস|এই\s*জামা|ড্রেস(?:টা)?)\s*(?:কি\s*|এখন\s*|বর্তমানে\s*){0,2}(?:আছে|আছেনি|হবে|পাওয়া\s*যাবে|পাওয়া\s*যাবে|স্টকে\s*আছে)|স্টক(?:ে)?\s*(?:কি\s*)?(?:আছে|আছেনি|নাই)|পাওয়া\s*যাবে|পাওয়া\s*যাবে|(?:এখন|বর্তমানে)\s*আছে\s*(?:কি|কিনা|নি)|(?:mal|maal|jinish|eta|eita|product|dress|jama)(?:ta)?\s*(?:ki\s*)?(?:ache|ase|ace|available|pawa\s*jabe)|\b(?:available|in\s*stock|stock\s*ache)\b/iu', $low);
    }

    private function asksDeliveryCharge(string $low): bool
    {
        return (bool) preg_match('/ডেলিভারি\s*(?:চার্জ|ফি|খরচ|কত|টাকা)|ডেলিভারী\s*(?:চার্জ|ফি|খরচ|কত)|চার্জ\s*কত|delivery\s*(?:charge|cost|fee|koto)|charge\s*koto/iu', $low);
    }

    private function hasDirectCustomerQuestion(string $text): bool
    {
        $low = mb_strtolower($text);

        return $this->asksDeliveryCharge($low)
            || $this->detectProductDetailQuestions($low) !== []
            || $this->isMoreColorsDesignsQuery($low)
            || $this->asksProductPhotos($low)
            || $this->asksPaymentMethodOrProof($low)
            || $this->asksPieceCount($low)
            || $this->asksColorPreference($low)
            || $this->asksAdvancePayment($low)
            || $this->asksDeliveryTime($low)
            || $this->asksReturnPolicy($low)
            || $this->asksTrust($low)
            || $this->asksShopAddress($low)
            || $this->asksPriceOrTotal($low)
            || $this->asksStockAvailability($low);
    }

    private function formatPriceDeliveryBreakdown(
        float $price,
        float $insideCharge,
        float $outsideCharge,
        string $knownDistrict = '',
    ): string {
        $inStr = number_format($insideCharge);
        $outStr = number_format($outsideCharge);
        // Critical Defect 1 guard: NEVER format a 0 BDT product price!
        if ($price <= 0) {
            return "ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা, ঢাকার বাইরে {$outStr} টাকা";
        }
        $priceStr = number_format($price);
        $inTotStr = number_format($price + $insideCharge);
        $outTotStr = number_format($price + $outsideCharge);

        $dist = trim($knownDistrict);
        if ($dist !== '') {
            $isDhaka = in_array(mb_strtolower($dist), ['ঢাকা', 'dhaka'], true);
            $delivStr = $isDhaka ? $inStr : $outStr;
            $totStr = $isDhaka ? $inTotStr : $outTotStr;

            return "পণ্যের দাম {$priceStr} টাকা + ডেলিভারি চার্জ {$delivStr} টাকা = মোট {$totStr} টাকা";
        }

        return "পণ্যের দাম {$priceStr} টাকা + ডেলিভারি চার্জ ঢাকার ভিতরে {$inStr} টাকা = মোট {$inTotStr} টাকা, ঢাকার বাইরে {$outStr} টাকা = মোট {$outTotStr} টাকা";
    }

    /** @return list<string> */
    private function recentHumanMessages(Conversation $conversation, int $minutes = 30): array
    {
        return ChatMessage::where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->whereIn('sender', ['staff', 'human', 'seller', 'agent'])
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->orderByDesc('id')
            ->limit(6)
            ->pluck('body')
            ->map(fn ($b) => trim((string) $b))
            ->filter(fn ($b) => $b !== '')
            ->values()
            ->all();
    }

    /** @param  list<string>  $humanMsgs */
    private function humanRefusedDiscount(array $humanMsgs): bool
    {
        foreach ($humanMsgs as $msg) {
            $low = mb_strtolower($msg);
            if (preg_match('/জি\s*না|জ্বী\s*না|কম\s*হবে\s*না|কমানো\s*যাবে\s*না|কমানো\s*সম্ভব\s*নয়|কমানো\s*সম্ভব\s*না|ফিক্সড|এক\s*দাম|কোয়ালিটি\s*ভালো|কোয়ালিটি\s*ভালো|fixed\s*price|no\s*discount|kom\s*hobe\s*na/iu', $low)) {
                return true;
            }
        }

        return false;
    }

    private function asksPriceOrTotal(string $low): bool
    {
        return (bool) preg_match('/দাম|কত\s*(?:টাকা|টেকা|পড়বে|হবে|লাগবে)|মোট\s*(?:কত|খরচ)|খরচ\s*কত|ফি\s*কত|ডেলিভারি\s*শওকত|ডেলিভারি\s*সহ|price|dam\s*koto|koto\s*taka|total|^(?:কত|koto)[?!।\s]*$/iu', $low);
    }

    private function asksHowToOrderOrInfo(string $low): bool
    {
        return (bool) preg_match('/কিভাবে|কীভাবে|কেমনে|বুকিং|রেজিস্ট্রেশন|পরামর্শ|নির্দেশনা|বিশেষ\s*সেবা|আরও\s*তথ্য|আরো\s*তথ্য|সংশ্লিষ্ট\s*তথ্য|কোন\s*তথ্য|তথ্য\s*পাব|অ্যাকাউন্ট\s*খুলতে|প্রচার\s*কার্যক্রম|জানতে\s*চাই|নিব\s*কিভাবে|অর্ডার\s*(?:করব|করতে)|how\s*to/iu', $low);
    }

    private function asksWhatProducts(string $low): bool
    {
        return (bool) preg_match('/কোন\s*কোন\s*পণ্য|কী\s*কী\s*(?:পণ্য|আছে)|কি\s*কি\s*(?:পণ্য|আছে|পাওয়া\s*যায়)|পণ্য\s*ও\s*সেবা|what\s*products/iu', $low);
    }

    private function isOrderIntent(string $low): bool
    {
        return (bool) preg_match('/(?:থ্রিপিস|থ্রি\s*পিস|পিস|সেট|জামা|ড্রেস|কম্বো|টা|টাকায়|টাকায়)\s+নি(?:\s|$|[।!?,])|নিমু|নিবো|নেবো|নিতে\s*চাই|নিব|নেব|লাগবে|অর্ডার\s*(?:করব|করতে|দিব|কনফার্ম|নি)|পাঠিয়ে\s*দিন|পাঠান|কম্প্র|কম্বো|order\s*korbo|nite\s*chai/iu', $low);
    }

    private function isGreeting(string $low): bool
    {
        return (bool) preg_match('/^(?:হাই|হ্যালো|হেলো|সালাম|আসসালামু\s*আলাইকুম|hi|hello|hey|salam|assalamu\s*alaikum)[!।?\s]*$/iu', trim($low));
    }

    private function yesNo(string $text): ?bool
    {
        $t = trim(mb_strtolower($text));
        if (mb_strlen($t) > 25) {
            return null;
        }
        foreach (['না', 'ভুল', 'এটা না', 'no', 'na'] as $w) {
            if (str_contains($t, $w)) {
                return false;
            }
        }
        foreach (['হ্যাঁ', 'হ্যা', 'হাঁ', 'হুম', 'জি', 'জ্বী', 'ঠিক আছে', 'কনফার্ম', 'ওকে', 'yes', 'ok', 'confirm'] as $w) {
            if (str_contains($t, $w)) {
                return true;
            }
        }

        return null;
    }

    private function hasAddressKeywords(string $text): bool
    {
        return (bool) preg_match('/গ্রাম|থানা|তানা|উপজেলা|জেলা|বাজার|পাড়া|বাসা|রোড|কলোনি|village|thana|district|\d|০/iu', $text);
    }

    private function looksLikeBarePersonName(string $text): bool
    {
        $t = trim($text);
        if (mb_strlen($t) < 2 || mb_strlen($t) > 35) {
            return false;
        }
        $low = mb_strtolower($t);
        if (preg_match('/^(?:হুম|হু|ওকে|হুম\s*ওকে|ঠিক\s*আছে|আচ্ছা|জি|জ্বী|হ্যাঁ|হ্যা|হাঁ|না|ধন্যবাদ|ভাই|ভাইয়া|আপু|কনফার্ম|ok|okay|hmm|yes|no|thanks|thank\s*you|vai|apu)[!।?\s]*$/iu', $low)) {
            return false;
        }
        $words = preg_split('/\s+/u', $t) ?: [];
        if (count($words) > 3) {
            return false;
        }
        if ($this->addressParser->isSyntheticName($t)
            || $this->asksPriceOrTotal($low)
            || $this->asksHowToOrderOrInfo($low)
            || $this->asksProductPhotos($low)
            || $this->isOrderIntent($low)
            || $this->asksShopAddress($low)
            || $this->asksPaymentMethodOrProof($low)
            || $this->asksDeliveryCharge($low)
            || $this->asksStockAvailability($low)
        ) {
            return false;
        }

        return (bool) preg_match('/^[\p{L}\p{M}\s.\-:ঃ]+$/u', $t);
    }

    // ------------------------------------------------------------------ Helpers

    /** @return array<int, Product> */
    private function activeProducts(int $biz): array
    {
        return Product::where('business_id', $biz)
            ->when(SchemaGuard::hasColumn('products', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->filter(fn (Product $p) => (float) $p->effectivePrice() > 0)
            ->values()
            ->all();
    }

    /** @param  array<int, Product>  $products */
    private function resolvePrimaryProduct(
        Conversation $conversation,
        string $text,
        array $products,
        bool $strictMatch = false,
        bool $isUnmatchedImage = false,
    ): ?Product {
        if ($products === []) {
            return null;
        }
        $low = mb_strtolower($text);
        $matched = [];
        foreach ($products as $p) {
            if ($p->sku && str_contains($low, mb_strtolower((string) $p->sku))) {
                return $p;
            }
            if (mb_strlen($p->name) >= 3 && str_contains($low, mb_strtolower($p->name))) {
                $matched[] = $p;
                continue;
            }
            $aliases = array_filter(array_map('trim', explode(',', (string) ($p->aliases ?? ''))));
            foreach ($aliases as $al) {
                if (mb_strlen($al) >= 3 && str_contains($low, mb_strtolower($al))) {
                    $matched[] = $p;
                    break;
                }
            }
        }
        if (count($matched) === 1) {
            return $matched[0];
        }
        if (count($matched) > 1 && $strictMatch) {
            // Multiple products matched in strict mode -> let caller ask which one!
            return null;
        }
        if ($conversation->product_id) {
            foreach ($products as $p) {
                if ((int) $p->id === (int) $conversation->product_id) {
                    return $p;
                }
            }
        }
        // After an explicitly unmatched image (e.g. customer sent trousers photo), NEVER auto-pick a default product!
        if ($isUnmatchedImage) {
            return null;
        }

        // Seller-configurable default product rule:
        //  - 'specific': always use seller's chosen default_product_id when no product was named
        //  - 'auto_single' (default): automatically resolve the shop's ONLY active product (even in v2 mode!)
        //  - 'none': never auto-pick; always ask customer which product they want
        $biz = (int) $conversation->business_id;
        $dpMode = (string) $this->settings->get("ai.{$biz}.default_product_mode", 'auto_single');
        if ($dpMode === 'none') {
            return null;
        }
        if ($dpMode === 'specific') {
            $dpId = (int) ($this->settings->get("ai.{$biz}.default_product_id", 0) ?? 0);
            if ($dpId > 0) {
                foreach ($products as $p) {
                    if ((int) $p->id === $dpId) {
                        return $p;
                    }
                }
            }

            return null;
        }

        if (count($products) === 1) {
            return $products[0];
        }
        if ($strictMatch) {
            // Multi-product shop in strict v2 mode -> NEVER blindly guess $products[0]; ask which product!
            return null;
        }

        return $products[0];
    }

    /** @return array{0: float, 1: float} [inside, outside] */
    private function deliveryCharges(int $biz): array
    {
        $inside = (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $outside = (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        if ($inside <= 0) {
            $inside = 60.0;
        }
        if ($outside <= 0) {
            $outside = 120.0;
        }

        return [$inside, $outside];
    }

    /** @return list<string> */
    private function shopKnowledgeLines(int $biz): array
    {
        $lines = [];
        try {
            $rules = (array) (app(\App\Services\Ai\Pipeline\BrainRuleEngine::class)->loadTrainingProfile($biz)['shop_rules'] ?? []);
            foreach (array_slice($rules, 0, 8) as $r) {
                if (is_string($r) && trim($r) !== '') {
                    $lines[] = '- নিয়ম: '.trim($r);
                }
            }
            if (SchemaGuard::hasTable('policies')) {
                foreach (\App\Models\Policy::where('business_id', $biz)->where('is_active', true)->limit(6)->get() as $pol) {
                    $c = trim((string) $pol->content);
                    if ($c !== '') {
                        $lines[] = "- {$pol->title}: ".mb_substr($c, 0, 200);
                    }
                }
            }
            if (SchemaGuard::hasTable('knowledge_entries')) {
                foreach (KnowledgeEntry::where('business_id', $biz)->limit(6)->get() as $kb) {
                    $b = trim((string) $kb->body);
                    if ($b !== '') {
                        $lines[] = "- {$kb->title}: ".mb_substr($b, 0, 200);
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $lines;
    }

    /** @return list<array{dir:string,sender:string,body:string}> */
    private function recentHistory(Conversation $conversation, int $excludeId = 0): array
    {
        return ChatMessage::where('conversation_id', $conversation->id)
            ->when($excludeId > 0, fn ($q) => $q->where('id', '<', $excludeId))
            ->orderByDesc('id')
            ->limit(20)
            ->get(['direction', 'sender', 'body'])
            ->reverse()
            ->values()
            ->map(fn ($m) => [
                'dir' => (string) $m->direction,
                'sender' => (string) ($m->sender ?? ''),
                'body' => trim((string) $m->body),
            ])
            ->filter(fn ($m) => $m['body'] !== '')
            ->values()
            ->all();
    }

    /** @param  list<array{dir:string,body:string}>  $history */
    private function findLastUnansweredCustomerQuestion(array $history, string $currentText): ?string
    {
        for ($i = count($history) - 1; $i >= 0; $i--) {
            if ($history[$i]['dir'] === 'in') {
                $b = $history[$i]['body'];
                if ($b !== '' && $b !== $currentText && ! $this->isImpatienceFollowUp($b)) {
                    return $b;
                }
            }
        }

        return null;
    }

    /**
     * @param  array{name:string,phone:string,village:string,thana:string,district:string}  $collected
     * @param  array<string, mixed>  $llmCollected
     */
    private function mergeValidatedLlmFields(Conversation $conversation, array &$collected, array $llmCollected): void
    {
        $changed = false;
        if ($collected['name'] === '' && ! empty($llmCollected['name'])) {
            $cand = trim((string) $llmCollected['name']);
            if (mb_strlen($cand) >= 2 && mb_strlen($cand) <= 35 && ! $this->addressParser->isSyntheticName($cand)) {
                $collected['name'] = $cand;
                $conversation->customer_name = $cand;
                $state = (array) ($conversation->state_data ?? []);
                $state['real_customer_name'] = $cand;
                $conversation->state_data = $state;
                $changed = true;
            }
        }
        if ($collected['phone'] === '' && ! empty($llmCollected['phone'])) {
            $p = $this->addressParser->extractPhone((string) $llmCollected['phone']);
            if ($p !== null) {
                $collected['phone'] = $p;
                $conversation->customer_phone = $p;
                $changed = true;
            }
        }
        if ($changed) {
            $state = (array) ($conversation->state_data ?? []);
            $state['rural_collected'] = $collected;
            $conversation->state_data = $state;
            $conversation->save();
        }
    }

    /** @param  list<string>  $missing */
    private function avoidExactDuplicate(Conversation $conversation, string $text, array $missing, bool $needsHuman = false): string
    {
        $prevOut = ChatMessage::where('conversation_id', $conversation->id)
            ->where('direction', 'out')
            ->where('sender', 'ai')
            ->orderByDesc('id')
            ->value('body');
        if ($prevOut !== null && trim((string) $prevOut) === trim($text)) {
            if ($needsHuman) {
                return 'আমাদের প্রতিনিধি বিষয়টা দেখে একটু পরেই আপনাকে সঠিক উত্তর ও ছবি পাঠিয়ে দিচ্ছেন।';
            }
            if ($missing !== []) {
                $first = match ($missing[0]) {
                    'name' => 'আপনার পুরো নামটা কী?',
                    'phone' => 'আপনার ১১ সংখ্যার মোবাইল নম্বরটা দিন।',
                    'village' => 'আপনার গ্রামের নাম কী?',
                    'thana' => 'আপনাদের এলাকা কোন থানার মধ্যে পড়ে?',
                    'district' => 'আপনার জেলার নাম কী?',
                    default => 'বাকি তথ্যটা একটু জানাবেন।',
                };

                return "{$first} লিখতে অসুবিধা হলে ভয়েস মেসেজে বলে দিলেও হবে।";
            }

            return $text.' আর কিছু জানতে চাইলে বলুন।';
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array{type:string,meta:array<string,mixed>}|null  $attachment
     */
    private function persistOutgoing(
        Conversation $conversation,
        string $body,
        string $mode,
        bool $committing,
        array $meta,
        float $startedAt,
        ?array $attachment = null,
    ): ChatMessage {
        $biz = (int) $conversation->business_id;
        $status = ($mode === 'full_auto' || ($mode === 'auto' && ! $committing)) ? 'sent' : 'draft';

        // CRITICAL DEFECT 1 FINAL GATE: NEVER send any reply containing "0 টাকা" / "৳0" / 0 BDT!
        // Force draft + needs_human regardless of channel AI mode (even full_auto!).
        if ($this->containsZeroPrice($body)) {
            $status = 'draft';
            $meta['zero_price_blocked'] = true;
            $meta['needs_human'] = true;
            $meta['draft_reason'] = 'পণ্যের দাম ০ টাকা ধরা পড়ায় অটো-সেন্ড ব্লক করা হয়েছে — ম্যানুয়াল রিভিউ প্রয়োজন';
            $conversation->needs_human = true;
        } elseif ($status === 'sent' && ! $this->verifyOutboundMoneyAmounts($body, $conversation)) {
            // Final outbound money-figure gate (Defect 8): NEVER auto-send a reply whose BDT amounts
            // disagree with system product price + shop delivery charges — downgrade to draft instead!
            $status = 'draft';
            $meta['money_mismatch_downgraded'] = true;
            $meta['draft_reason'] = 'টাকার অঙ্ক সিস্টেমের দাম/ডেলিভারি চার্জের সাথে মেলেনি — রিভিউয়ের জন্য ড্রাফট রাখা হয়েছে';
        } elseif ($status === 'draft' && empty($meta['draft_reason'])) {
            $meta['draft_reason'] = ($committing && $mode === 'auto')
                ? 'Auto-safe মোডে দাম/অর্ডার কনফার্মেশন seller অনুমোদনের জন্য draft রাখা হয়'
                : 'Draft-only মোড চালু আছে';
        }

        $attrs = [
            'business_id' => $biz,
            'conversation_id' => $conversation->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => $body,
            'status' => $status,
            'meta' => $meta,
        ];
        if ($attachment !== null) {
            $attrs['attachment_type'] = $attachment['type'];
            $attrs['attachment_meta'] = $attachment['meta'];
        }

        // Single active order draft per conversation (idempotent update-in-place, NEVER duplicate cards!)
        $isOrderSummary = ($meta['kind'] ?? '') === 'order_summary';
        if ($isOrderSummary && $status === 'draft') {
            $existingDraft = ChatMessage::where('business_id', $biz)
                ->where('conversation_id', $conversation->id)
                ->where('direction', 'out')
                ->where('sender', 'ai')
                ->where('status', 'draft')
                ->orderByDesc('id')
                ->get()
                ->first(fn (ChatMessage $m) => (($m->meta ?? [])['kind'] ?? null) === 'order_summary');

            if ($existingDraft) {
                $existingDraft->body = $body;
                $existingDraft->meta = $meta;
                $existingDraft->save();
                $conversation->last_message_at = now();
                $conversation->save();

                return $existingDraft;
            }
        }

        $msg = ChatMessage::create($attrs);
        $conversation->last_message_at = now();
        $conversation->save();

        $this->logActivity(
            $biz,
            $conversation,
            $status === 'sent' ? 'auto_sent' : 'draft_created',
            $conversation->customer_name.' — '.($meta['kind'] ?? 'rural_ai'),
            (int) round((microtime(true) - $startedAt) * 1000)
        );

        return $msg;
    }

    /**
     * Hard kill-switch detector for any zero-price claim ("0 টাকা", "০ টাকা", "৳0", "দাম 0", "(0 টাকা)").
     */
    public function containsZeroPrice(string $body): bool
    {
        $norm = strtr($body, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        return (bool) preg_match('/(?:৳\s*0(?![\d.])|(?<![\d.,])0(?:\.0+)?\s*(?:টাকা|৳|tk|taka|bdt)|(?:পণ্যের\s*দাম|দাম|মোট|price|total)\s*[:：\-]?\s*0(?![\d.]))/iu', $norm);
    }

    /**
     * Final outbound money verification before auto-sending (Defect 8 & Critical Defect 1).
     * Ensures every BDT figure in an auto-sent reply is strictly > 0 and matches live product price,
     * agreed neg_offer, shop inside/outside delivery charges, or valid line totals.
     */
    private function verifyOutboundMoneyAmounts(string $body, Conversation $conversation): bool
    {
        if ($this->containsZeroPrice($body)) {
            return false;
        }
        $norm = strtr($body, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        if (! preg_match_all('/(?:৳\s*(\d[\d,]*)|(\d[\d,]*)\s*(?:টাকা|৳|tk|taka|bdt))/iu', $norm, $am)) {
            return true;
        }

        $biz = (int) $conversation->business_id;
        [$insideCharge, $outsideCharge] = $this->deliveryCharges($biz);
        $allowed = [(int) round($insideCharge), (int) round($outsideCharge)];
        $freeMin = (float) ($this->negotiation->config($biz)['free_delivery_min'] ?? 0);
        if ($freeMin > 0) {
            $allowed[] = (int) round($freeMin);
        }

        $qty = max(1, (int) (($conversation->state_data ?? [])['qty'] ?? 1));
        foreach ($this->activeProducts($biz) as $p) {
            $pr = (int) round($p->effectivePrice());
            if ($pr <= 0) {
                continue;
            }
            $fl = (int) round($this->negotiation->floor($p));
            $bases = $fl > 0 ? [$pr, $fl] : [$pr];
            foreach ($bases as $base) {
                $allowed[] = $base;
                $allowed[] = $base + (int) round($insideCharge);
                $allowed[] = $base + (int) round($outsideCharge);
                if ($qty > 1) {
                    $allowed[] = $base * $qty;
                    $allowed[] = $base * $qty + (int) round($insideCharge);
                    $allowed[] = $base * $qty + (int) round($outsideCharge);
                }
            }
            // Include every valid ladder rung
            foreach ($this->negotiation->ladder($p) as $rung) {
                $r = (int) round((float) $rung);
                if ($r <= 0) {
                    continue;
                }
                $allowed[] = $r;
                $allowed[] = $r + (int) round($insideCharge);
                $allowed[] = $r + (int) round($outsideCharge);
            }
        }
        if ($conversation->neg_offer !== null && (float) $conversation->neg_offer > 0) {
            $neg = (int) round((float) $conversation->neg_offer);
            $allowed[] = $neg;
            $allowed[] = $neg + (int) round($insideCharge);
            $allowed[] = $neg + (int) round($outsideCharge);
            if ($qty > 1) {
                $allowed[] = $neg * $qty;
                $allowed[] = $neg * $qty + (int) round($insideCharge);
                $allowed[] = $neg * $qty + (int) round($outsideCharge);
            }
        }
        $allowed = array_values(array_unique($allowed));

        foreach ($am[1] as $idx => $g1) {
            $raw = $g1 !== '' ? $g1 : ($am[2][$idx] ?? '');
            if ($raw === '') {
                continue;
            }
            $val = (int) str_replace(',', '', $raw);
            if ($val <= 0 || ! in_array($val, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function logActivity(int $biz, Conversation $conversation, string $action, string $detail, ?int $latencyMs = null): void
    {
        try {
            \App\Models\AiActivity::create([
                'business_id' => $biz,
                'conversation_id' => $conversation->id,
                'action' => $action,
                'detail' => mb_substr($detail, 0, 240),
                'source' => 'rural_ai',
                'latency_ms' => $latencyMs,
            ]);
        } catch (\Throwable) {
        }
    }
}
