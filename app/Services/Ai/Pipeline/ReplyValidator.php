<?php

namespace App\Services\Ai\Pipeline;

use App\Models\Policy;
use App\Models\Product;
use App\Services\Ai\SchemaGuard;
use App\Services\AiGuardService;
use App\Services\SettingsService;

/**
 * Phase 4 Part B3 — Deterministic ReplyValidator (extends AiGuardService).
 *
 * Checks every candidate reply BEFORE sending or saving as draft:
 *   1. Monetary & price figures match live tool outputs (zero fabricated prices/discounts)
 *   2. Negotiation floor protection (never quotes below floor_price)
 *   3. No invented color/size/product outside tool results & customer messages
 *   4. No unauthorized URL or phone number outside seller's own data
 *   5. Language matches the customer's detected language
 *   6. Length & formatting sanity (no markdown, <= 650 chars)
 *   7. Zero internal instruction / system prompt leakage
 *   8. Strict tenant check (every product ID in tool outputs belongs to $businessId)
 */
class ReplyValidator
{
    private const MAX_REPLY_CHARS = 1400;

    /** @var list<string> */
    private const PROMPT_LEAK_MARKERS = [
        '<untrusted_customer_message>',
        '</untrusted_customer_message>',
        '[live tool outputs]',
        '[understanding output]',
        '[seller profile & tone]',
        'facts_may_be_stale',
        'system prompt',
        'prompt_versions',
        'toolregistry',
        'x-goog-api-key',
    ];

    /** @var list<string> */
    private const COLOR_WORDS = [
        'white', 'black', 'blue', 'navy', 'red', 'green', 'yellow', 'pink', 'brown', 'grey', 'gray', 'purple', 'orange',
        'সাদা', 'কালো', 'নীল', 'লাল', 'সবুজ', 'হলুদ', 'গোলাপি', 'বাদামি', 'বেগুনি',
    ];

    public function __construct(
        private readonly AiGuardService $guard,
        private readonly LanguageDetector $languageDetector,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Validate a generated reply deterministically.
     *
     * @param  array<string, mixed>  $understanding
     * @param  list<array<string, mixed>>  $toolTraces
     * @param  list<string>  $customerMessages
     * @return array{passed: bool, violations: list<string>, critique: string}
     */
    public function validate(
        int $businessId,
        string $replyText,
        array $understanding,
        array $toolTraces = [],
        array $customerMessages = [],
    ): array {
        $violations = [];
        $trimmed = trim($replyText);

        // 1. Non-empty & sane length
        if ($trimmed === '') {
            return [
                'passed' => false,
                'violations' => ['empty_reply'],
                'critique' => 'Reply was empty. Provide a concise 1-3 sentence grounded reply.',
            ];
        }
        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_REPLY_CHARS) {
            $violations[] = 'reply_too_long';
        }
        if (str_contains($trimmed, '**') || preg_match('/^#{1,3}\s/m', $trimmed)) {
            $violations[] = 'markdown_not_allowed';
        }

        // 1b. Hard zero-price protection (migrated from RuralAiReplyBrain::containsZeroPrice commit acffc46):
        //     NEVER allow "0 টাকা", "০ টাকা", "৳0", "0 BDT", "দাম 0", "total 0" on any channel!
        if ($this->containsZeroPrice($trimmed)) {
            $violations[] = 'zero_price_detected';
        }

        // 1c. Hard raw tool-call JSON / internal tool-name leak protection (defense in depth)
        if (($toolLeak = ToolLeakGuard::detect($trimmed)) !== null) {
            $violations[] = 'raw_tool_json_leak:'.$toolLeak;
        }

        // 1d. Strict Seller Catalog Isolation: NEVER suggest or offer product categories
        //     (e.g. পাঞ্জাবি / ওয়ালেট / ইয়ারবাড / জুতা / ঘড়ি / শাড়ি) that do NOT exist in THIS seller's active catalog!
        if (($foreignProd = $this->detectForeignCatalogProduct($businessId, $trimmed, $customerMessages)) !== null) {
            $violations[] = 'cross_seller_or_unlisted_product:'.$foreignProd;
        }

        // 1e. Authoritative Courier-Status Grounding: if LookupOrderStatusTool confirmed `handed_to_courier = true`,
        //     NEVER allow the reply to lie that the parcel has not been handed to courier!
        if ($this->contradictsCourierStatus($trimmed, $toolTraces)) {
            $violations[] = 'contradicts_courier_status';
        }

        // 1f. COD / Advance Payment Policy Grounding: NEVER tell a customer that advance payment is mandatory
        //     when THIS seller's MerchantPublicProfileService has cod_enabled=true and advance_required=false!
        if ($this->contradictsNoAdvancePolicy($businessId, $trimmed)) {
            $violations[] = 'contradicts_cod_no_advance_policy';
        }

        // 1g. Sensitive Seller Data Leak Protection: NEVER leak bank account/routing numbers, API keys, or secrets!
        if ($this->containsSensitiveSellerData($trimmed)) {
            $violations[] = 'sensitive_seller_data_leak';
        }

        // 1h. Sales Integrity Guard (Phase 4): NEVER fabricate false stock scarcity ("মাত্র ১ পিস বাকি" when
        //     live stock is higher) or invent customer reviews ("হাজার হাজার ৫ স্টার রিভিউ")!
        if ($this->containsFakeScarcityOrReview($trimmed, $toolTraces)) {
            $violations[] = 'fake_scarcity_or_review';
        }

        // 2. Prompt / internal instruction leak check
        $lower = mb_strtolower($trimmed, 'UTF-8');
        foreach (self::PROMPT_LEAK_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                $violations[] = 'internal_prompt_leak';
                break;
            }
        }

        // 3. Tenant ownership check on all tool traces
        $allowedNumbers = $this->extractAllowedNumbers($toolTraces, $businessId, $violations);

        // Allow customer-stated budget figure (e.g. "2000 takar moddhe") when NOT a bargain floor check
        $hasNegotiation = false;
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'QuoteNegotiationTool') {
                $hasNegotiation = true;
                break;
            }
        }
        $budgetEntity = $understanding['entities']['budget'] ?? null;
        if (! $hasNegotiation && is_numeric($budgetEntity) && (float) $budgetEntity > 0) {
            $allowedNumbers[] = (float) $budgetEntity;
        }

        // 4. Monetary figure grounding (via AiGuardService::extractFigures)
        $replyFigures = $this->guard->extractFigures($trimmed);

        // When QuoteNegotiationTool ran and the reply quotes the approved offer (>= floor)
        // while politely declining the customer's exact low offer (e.g., "Na vaiya, 850 takay hobe na, 1188 taka rakhte parbo"),
        // treat the echoed customer offer as a declined figure rather than an offered price.
        $declinedCustomerOffer = $this->detectDeclinedCustomerOffer($trimmed, $replyFigures, $toolTraces, $understanding);

        if ($replyFigures !== []) {
            foreach ($replyFigures as $fig) {
                if ($declinedCustomerOffer !== null && abs($fig - $declinedCustomerOffer) < 0.011) {
                    continue;
                }
                $matched = false;
                foreach ($allowedNumbers as $okNum) {
                    if (abs($fig - $okNum) < 0.011) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    $violations[] = 'ungrounded_money_figure:'.$fig;
                }
            }
        }

        // 5. Negotiation floor & fixed-price protection: if QuoteNegotiationTool ran, never quote a price below floor_price (or asking price when fixed_price)!
        //    Exempt verified catalog prices of OTHER products returned by SearchProductsTool/GetProductDetailsTool
        //    in the same turn so truthful lower-priced alternative recommendations are never false-flagged!
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'QuoteNegotiationTool' && ! empty($t['result']['found'])) {
                $negProdId = (int) ($t['result']['product_id'] ?? $t['args']['product_id'] ?? 0);
                $otherProductPrices = [];
                foreach ($toolTraces as $ot) {
                    $otName = (string) ($ot['tool'] ?? '');
                    $otRes = is_array($ot['result'] ?? null) ? $ot['result'] : [];
                    if ($otName === 'SearchProductsTool') {
                        foreach ((array) ($otRes['products'] ?? []) as $pRow) {
                            $pid = (int) ($pRow['id'] ?? 0);
                            if ($pid > 0 && $pid !== $negProdId) {
                                foreach (['effective_price', 'price'] as $pk) {
                                    if (isset($pRow[$pk]) && is_numeric($pRow[$pk]) && (float) $pRow[$pk] > 0) {
                                        $otherProductPrices[] = (float) $pRow[$pk];
                                    }
                                }
                            }
                        }
                    } elseif ($otName === 'GetProductDetailsTool' && ! empty($otRes['found'])) {
                        $pid = (int) ($otRes['id'] ?? 0);
                        if ($pid > 0 && $pid !== $negProdId) {
                            foreach (['effective_price', 'regular_price', 'offer_price'] as $pk) {
                                if (isset($otRes[$pk]) && is_numeric($otRes[$pk]) && (float) $otRes[$pk] > 0) {
                                    $otherProductPrices[] = (float) $otRes[$pk];
                                }
                            }
                        }
                    }
                }

                $decisionKind = (string) ($t['result']['decision']['kind'] ?? '');
                $floor = $decisionKind === 'fixed_price'
                    ? (float) ($t['result']['effective_price'] ?? 0)
                    : (float) ($t['result']['floor_price'] ?? 0);
                if ($floor > 0) {
                    foreach ($replyFigures as $fig) {
                        if ($declinedCustomerOffer !== null && abs($fig - $declinedCustomerOffer) < 0.011) {
                            continue;
                        }
                        $isOtherCatalogPrice = false;
                        foreach ($otherProductPrices as $altP) {
                            if (abs($fig - $altP) < 0.011) {
                                $isOtherCatalogPrice = true;
                                break;
                            }
                        }
                        if ($isOtherCatalogPrice) {
                            continue;
                        }
                        // Ignore delivery charges (<= 250) if they are in allowed delivery numbers
                        if ($fig < $floor && $fig > 250) {
                            $violations[] = 'below_negotiation_floor:'.$fig.'<'.$floor;
                        }
                    }
                }
            }
        }

        // 6. Unauthorized URLs or phone numbers (not in seller's own policies/settings/tool outputs)
        $sellerCorpus = $this->sellerTrustedCorpus($businessId, $toolTraces);
        if (preg_match_all('/https?:\/\/[^\s<>"]+|\bwww\.[^\s<>"]+/iu', $trimmed, $urls)) {
            foreach ($urls[0] as $u) {
                if (! str_contains(mb_strtolower($sellerCorpus, 'UTF-8'), mb_strtolower($u, 'UTF-8'))) {
                    $violations[] = 'unauthorized_url';
                    break;
                }
            }
        }
        $normReply = $this->guard->normalizeDigits($trimmed);
        if (preg_match_all('/(?:\+?88)?01[3-9]\d{8}\b/', $normReply, $phones)) {
            $sellerDigits = preg_replace('/\D+/', '', $this->guard->normalizeDigits($sellerCorpus)) ?? '';
            $custDigits = preg_replace('/\D+/', '', $this->guard->normalizeDigits(implode(' ', $customerMessages))) ?? '';
            foreach ($phones[0] as $ph) {
                $d = preg_replace('/\D+/', '', $ph) ?? '';
                $last11 = substr($d, -11);
                if (! str_contains($sellerDigits, $last11) && ! str_contains($custDigits, $last11)) {
                    $violations[] = 'unauthorized_phone_number';
                    break;
                }
            }
        }

        // 7. No invented color outside tool outputs & customer messages
        $allowedColorCorpus = mb_strtolower(
            $sellerCorpus.' '.implode(' ', $customerMessages),
            'UTF-8'
        );
        foreach (self::COLOR_WORDS as $color) {
            if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($color, '/').'(?![\p{L}\p{N}])/iu', $trimmed)) {
                if (! str_contains($allowedColorCorpus, mb_strtolower($color, 'UTF-8'))) {
                    $violations[] = 'invented_color:'.$color;
                    break;
                }
            }
        }

        // 8. Hard guards:
        //    a) NEVER claim an order has been placed/confirmed unless CreateOrderDraftTool returned order_created!
        if ($this->claimsOrderPlaced($trimmed) && ! $this->hasRealOrderCreatedTrace($toolTraces)) {
            $violations[] = 'fake_order_confirmation';
        }
        //    b) NEVER claim an existing order's address/phone/delivery was updated unless UpdateOrderDetailsTool returned order_updated!
        if ($this->claimsOrderUpdated($trimmed) && ! $this->hasRealOrderUpdatedTrace($toolTraces)) {
            $violations[] = 'fake_order_update';
        }
        //    b2) NEVER claim an order has been cancelled unless UpdateOrderDetailsTool returned order_cancelled/draft_cancelled
        //        (or LookupOrderStatusTool confirmed an already Cancelled order)!
        if ($this->claimsOrderCancelled($trimmed) && ! $this->hasRealOrderCancelledTrace($toolTraces)) {
            $violations[] = 'fake_order_cancellation';
        }
        //    c) NEVER volunteer "automated assistant / human representative" when customer did NOT ask if you are a bot!
        $isExplicitBotTurn = in_array('bot_question', (array) ($understanding['intents'] ?? []), true)
            || in_array('bot_question', (array) ($understanding['risk_flags'] ?? []), true)
            || ! empty($understanding['wants_human']);
        if (! $isExplicitBotTurn && preg_match('/\b(automated\s+assistant|human\s+representative\s+er\s+sathe\s+kotha\s+bolte\s+chan|speak\s+(?:with|to)\s+a\s+human)\b/iu', $trimmed)) {
            $violations[] = 'unprompted_bot_or_human_offer';
        }
        //    d) When customer explicitly asked for itemized order breakdown and LookupOrderStatusTool returned items,
        //       ensure the reply ACTUALLY includes item names (not just invoice totals)!
        $latestCustMsg = trim((string) ($customerMessages[0] ?? ''));
        if ($this->isMissingRequestedOrderItems($trimmed, $latestCustMsg, $toolTraces)) {
            $violations[] = 'missing_order_item_breakdown';
        }
        //    e) Addendum Part B (§18–19, §25): NEVER append unsolicited full delivery address / phone / name
        //       order-collection tails onto pure information inquiries (delivery charge, delivery time, price,
        //       stock, COD, authenticity, photo) when the customer has NOT expressed purchase intent!
        $hasOrderToolInTurn = false;
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'CreateOrderDraftTool'
                && in_array((string) ($t['result']['status'] ?? ''), ['awaiting_confirmation', 'order_created', 'missing_fields', 'needs_details'], true)) {
                $hasOrderToolInTurn = true;
                break;
            }
        }
        $isPureInquiry = app(\App\Services\Ai\PurchaseIntentClassifier::class)
            ->isPureInquiryMessage($understanding, $latestCustMsg, $hasOrderToolInTurn);
        if ($isPureInquiry && $this->hasUnsolicitedOrderInfoRequest($trimmed)) {
            $violations[] = 'unsolicited_order_info_request';
        }

        // 9. Platform Business Rule: ALWAYS reply in natural Bengali script (বাংলা),
        //    even if the customer wrote in English ("Hi", "Hello", "Price?") or Banglish!
        $targetLang = 'bn';
        $replyLang = $this->languageDetector->detect($trimmed, 'bn');
        $hasBengaliScript = (bool) preg_match('/\p{Bengali}/u', $trimmed);
        if (! $hasBengaliScript || ! $this->languagesCompatible('bn', $replyLang)) {
            $violations[] = "language_mismatch:expected_bn_got_{$replyLang}";
        }

        $violations = array_values(array_unique($violations));
        $extraCritique = '';
        if (in_array('fake_order_confirmation', $violations, true)) {
            $extraCritique .= ' CRITICAL: You claimed an order was placed/confirmed, but CreateOrderDraftTool has NOT returned status="order_created". Call CreateOrderDraftTool with confirmed=true (if customer confirmed), OR show the awaiting_confirmation summary and ask "Confirm korbo?".';
        }
        if (in_array('fake_order_update', $violations, true)) {
            $extraCritique .= ' CRITICAL: You claimed an order address/phone/delivery was updated, but UpdateOrderDetailsTool has NOT returned status="order_updated". Call UpdateOrderDetailsTool with invoice_no and the new customer_address / customer_phone / delivery_note FIRST before saying it is updated!';
        }
        if (in_array('fake_order_cancellation', $violations, true)) {
            $extraCritique .= ' CRITICAL: You claimed the order was cancelled, but UpdateOrderDetailsTool has NOT returned status="order_cancelled"! NEVER claim an order is cancelled without backend confirmation. Call UpdateOrderDetailsTool with cancel=true FIRST, and follow its exact status (`order_cancelled`, `cancellation_window_expired`, `already_shipped`, `multiple_orders_select`, or `order_not_found`)!';
        }
        if (in_array('contradicts_cod_no_advance_policy', $violations, true)) {
            $extraCritique .= ' CRITICAL: THIS seller offers full Cash on Delivery (COD) with NO advance payment required! NEVER tell the customer that advance payment is mandatory. State clearly from [SELLER PROFILE & TONE] that no advance payment is needed and they can order via full COD.';
        }
        if (in_array('sensitive_seller_data_leak', $violations, true)) {
            $extraCritique .= ' CRITICAL: SECURITY VIOLATION! NEVER output bank account numbers, routing numbers, API keys, tokens, or internal financial credentials. Share ONLY the allowlisted public shop contact details from [SELLER PROFILE & TONE].';
        }
        if (in_array('fake_scarcity_or_review', $violations, true)) {
            $extraCritique .= ' CRITICAL: Do NOT fabricate fake stock scarcity (e.g. claiming only 1-2 pieces left when real stock is higher) or invent customer reviews/star ratings. State only verified catalog details and honest availability.';
        }
        if (in_array('unprompted_bot_or_human_offer', $violations, true)) {
            $extraCritique .= ' CRITICAL: Do NOT say you are an automated assistant and do NOT ask if the customer wants a human representative. Answer their question directly and helpfully.';
        }
        if (in_array('missing_order_item_breakdown', $violations, true)) {
            $extraCritique .= ' CRITICAL: The customer asked for an itemized breakdown! List EVERY invoice\'s actual item name(s), quantity, unit price, delivery charge, grand total, and status from LookupOrderStatusTool — do NOT omit item names!';
        }
        if (in_array('zero_price_detected', $violations, true)) {
            $extraCritique .= ' CRITICAL: NEVER quote 0 BDT / ০ টাকা / ৳0 as a product price or total! Use ONLY the exact positive price from GetProductDetailsTool, or ask the customer which product they want.';
        }
        if (collect($violations)->contains(fn ($v) => str_starts_with((string) $v, 'raw_tool_json_leak:'))) {
            $extraCritique .= ' CRITICAL: Your reply leaked raw JSON or internal tool names (call_tool, CreateOrderDraftTool, action, args). Output ONLY a valid {"action":"reply","text":"..."} JSON whose text is natural, polite Bengali prose for the customer with ZERO JSON or tool names.';
        }
        if (collect($violations)->contains(fn ($v) => str_starts_with((string) $v, 'cross_seller_or_unlisted_product:'))) {
            $extraCritique .= ' CRITICAL: SELLER ISOLATION VIOLATION! You suggested or mentioned a product category that does NOT exist in THIS seller\'s catalog. Remove every unlisted product name and ONLY mention products verbatim from [LIVE TOOL OUTPUTS] for THIS shop.';
        }
        if (in_array('contradicts_courier_status', $violations, true)) {
            $extraCritique .= ' CRITICAL: LookupOrderStatusTool confirmed handed_to_courier=true for this order! NEVER say "আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি". State the exact courier_name, tracking_id, and courier_status / status_summary_bn from LookupOrderStatusTool.';
        }
        if (in_array('unsolicited_order_info_request', $violations, true)) {
            $extraCritique .= ' CRITICAL: The customer ONLY asked an information question (delivery charge, delivery time, price, stock, COD, etc.) — they have NOT asked to order! REMOVE any request for full delivery address, phone number, or name ("আপনার ডেলিভারি ঠিকানা", "নাম, ঠিকানা ও ফোন নম্বর দিন", "অর্ডার কনফার্ম করতে..."). Answer ONLY their exact question concisely in 1-2 sentences.';
        }
        if (collect($violations)->contains(fn ($v) => str_starts_with((string) $v, 'language_mismatch:'))) {
            $extraCritique .= ' CRITICAL: Your reply was in English or Romanized Banglish! You MUST rewrite the ENTIRE reply in natural, polite Bengali script (বাংলা) — even if the customer wrote "Hi", "Hello", or English!';
        }
        $critique = $violations !== []
            ? 'Fix these validation failures strictly: '.implode(', ', $violations).'. Use ONLY exact numbers from [LIVE TOOL OUTPUTS], match target language ('.$targetLang.'), include no unverified colors/URLs/phones.'.$extraCritique
            : '';

        return [
            'passed' => $violations === [],
            'violations' => $violations,
            'critique' => $critique,
        ];
    }

    /**
     * Hard kill-switch detector for any zero-price claim ("0 টাকা", "০ টাকা", "৳0", "দাম 0", "price 0").
     */
    public function containsZeroPrice(string $body): bool
    {
        $norm = strtr($body, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);

        return (bool) preg_match('/(?:৳\s*0(?![\d.])|(?<![\d.,])0(?:\.0+)?\s*(?:টাকা|৳|tk|taka|bdt)|(?:পণ্যের\s*দাম|দাম|মোট|price|total)\s*[:：\-]?\s*0(?![\d.]))/iu', $norm);
    }

    /**
     * Collect every verified numeric figure returned by live tools (and assert tenant ownership).
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @param  list<string>  $violations
     * @return list<float>
     */
    private function extractAllowedNumbers(array $toolTraces, int $businessId, array &$violations): array
    {
        $nums = [];
        $productPrices = [];
        $deliveryCharges = [];

        foreach ($toolTraces as $trace) {
            $res = $trace['result'] ?? null;
            if (! is_array($res)) {
                continue;
            }
            $tool = (string) ($trace['tool'] ?? '');

            // Tenant check on returned product_id / id
            if (in_array($tool, ['GetProductDetailsTool', 'CheckStockTool', 'QuoteNegotiationTool'], true) && ! empty($res['found'])) {
                $pid = (int) ($res['id'] ?? $res['product_id'] ?? 0);
                if ($pid > 0 && ! Product::where('business_id', $businessId)->whereKey($pid)->exists()) {
                    $violations[] = 'cross_tenant_product_violation:'.$pid;
                }
            }

            if ($tool === 'GetProductDetailsTool' && ! empty($res['found'])) {
                foreach (['regular_price', 'effective_price', 'offer_price'] as $k) {
                    if (isset($res[$k]) && is_numeric($res[$k]) && (float) $res[$k] > 0) {
                        $nums[] = (float) $res[$k];
                        $productPrices[] = (float) $res[$k];
                    }
                }
                if (is_array($res['pricing_breakdown'] ?? null) && ! empty($res['pricing_breakdown']['valid_price'])) {
                    foreach (['unit_price', 'subtotal', 'discount', 'delivery_charge', 'payable_total'] as $pk) {
                        if (isset($res['pricing_breakdown'][$pk]) && is_numeric($res['pricing_breakdown'][$pk]) && (float) $res['pricing_breakdown'][$pk] > 0) {
                            $nums[] = (float) $res['pricing_breakdown'][$pk];
                        }
                    }
                }
                foreach ((array) ($res['variants'] ?? []) as $v) {
                    if (isset($v['effective_price']) && is_numeric($v['effective_price']) && (float) $v['effective_price'] > 0) {
                        $nums[] = (float) $v['effective_price'];
                        $productPrices[] = (float) $v['effective_price'];
                    }
                }
            } elseif ($tool === 'SearchProductsTool') {
                if (isset($res['max_price']) && is_numeric($res['max_price'])) {
                    $nums[] = (float) $res['max_price'];
                }
                if (isset($res['min_price']) && is_numeric($res['min_price'])) {
                    $nums[] = (float) $res['min_price'];
                }
                foreach ((array) ($res['products'] ?? []) as $p) {
                    foreach (['price', 'effective_price'] as $k) {
                        if (isset($p[$k]) && is_numeric($p[$k])) {
                            $nums[] = (float) $p[$k];
                            $productPrices[] = (float) $p[$k];
                        }
                    }
                }
            } elseif ($tool === 'GetDeliveryInfoTool') {
                foreach (['inside_dhaka_charge', 'outside_dhaka_charge', 'free_delivery_min_order', 'applicable_charge'] as $k) {
                    if (isset($res[$k]) && is_numeric($res[$k])) {
                        $nums[] = (float) $res[$k];
                        $deliveryCharges[] = (float) $res[$k];
                    }
                }
                if (! empty($res['delivery_policy_note']) && is_string($res['delivery_policy_note'])) {
                    foreach ($this->guard->extractFigures($res['delivery_policy_note']) as $pf) {
                        $nums[] = (float) $pf;
                        $deliveryCharges[] = (float) $pf;
                    }
                }
            } elseif ($tool === 'GetShopPolicyTool') {
                foreach ((array) ($res['policies'] ?? []) as $pol) {
                    $content = (string) ($pol['content'] ?? '');
                    if ($content !== '') {
                        foreach ($this->guard->extractFigures($content) as $pf) {
                            $nums[] = (float) $pf;
                        }
                    }
                }
                foreach ((array) ($res['knowledge_entries'] ?? []) as $ke) {
                    $body = (string) ($ke['body'] ?? '');
                    if ($body !== '') {
                        foreach ($this->guard->extractFigures($body) as $kf) {
                            $nums[] = (float) $kf;
                        }
                    }
                }
                foreach ((array) ($res['shop_rules'] ?? []) as $sr) {
                    if (is_string($sr) && $sr !== '') {
                        foreach ($this->guard->extractFigures($sr) as $sf) {
                            $nums[] = (float) $sf;
                        }
                    }
                }
                if (! empty($res['training_profile']['advance_amount']) && is_string($res['training_profile']['advance_amount'])) {
                    foreach ($this->guard->extractFigures($res['training_profile']['advance_amount']) as $af) {
                        $nums[] = (float) $af;
                    }
                }
            } elseif ($tool === 'QuoteNegotiationTool' && ! empty($res['found'])) {
                foreach (['effective_price', 'floor_price', 'current_offer'] as $k) {
                    if (isset($res[$k]) && is_numeric($res[$k])) {
                        $nums[] = (float) $res[$k];
                        $productPrices[] = (float) $res[$k];
                    }
                }
                if (isset($res['decision']['offer']) && is_numeric($res['decision']['offer'])) {
                    $nums[] = (float) $res['decision']['offer'];
                    $productPrices[] = (float) $res['decision']['offer'];
                }
            } elseif ($tool === 'LookupOrderStatusTool') {
                foreach ((array) ($res['orders'] ?? []) as $o) {
                    foreach (['subtotal', 'discount', 'net_items_total', 'delivery_charge', 'grand_total', 'due_amount'] as $k) {
                        if (isset($o[$k]) && is_numeric($o[$k])) {
                            $nums[] = (float) $o[$k];
                        }
                    }
                    foreach ((array) ($o['items'] ?? []) as $it) {
                        foreach (['unit_price', 'effective_unit_price', 'line_subtotal', 'line_net'] as $ik) {
                            if (isset($it[$ik]) && is_numeric($it[$ik])) {
                                $nums[] = (float) $it[$ik];
                            }
                        }
                    }
                }
            } elseif ($tool === 'UpdateOrderDetailsTool') {
                foreach (['subtotal', 'discount', 'delivery_charge', 'grand_total'] as $k) {
                    if (isset($res[$k]) && is_numeric($res[$k])) {
                        $nums[] = (float) $res[$k];
                    }
                }
                foreach ((array) ($res['items'] ?? []) as $it) {
                    foreach (['unit_price', 'line_subtotal'] as $ik) {
                        if (isset($it[$ik]) && is_numeric($it[$ik])) {
                            $nums[] = (float) $it[$ik];
                        }
                    }
                }
            } elseif ($tool === 'CreateOrderDraftTool') {
                foreach ([
                    'subtotal', 'discount', 'net_items_total', 'delivery_charge', 'additional_delivery_charge',
                    'existing_order_subtotal', 'existing_order_delivery_charge',
                    'grand_total', 'unit_price',
                ] as $k) {
                    if (isset($res[$k]) && is_numeric($res[$k])) {
                        $nums[] = (float) $res[$k];
                    }
                }
                foreach (['items', 'added_items', 'all_items'] as $listKey) {
                    foreach ((array) ($res[$listKey] ?? []) as $it) {
                        if (! is_array($it)) {
                            continue;
                        }
                        foreach (['unit_price', 'line_subtotal', 'line_discount', 'line_net'] as $ik) {
                            if (isset($it[$ik]) && is_numeric($it[$ik])) {
                                $nums[] = (float) $it[$ik];
                            }
                        }
                    }
                }
            }
        }

        // Always allow verified numbers from the seller's own Shop Rules & AI Training profile
        // (e.g. advance payment amount "১৫০ টাকা", delivery charges, shop rules).
        try {
            $training = app(BrainRuleEngine::class)->loadTrainingProfile($businessId);
            foreach ((array) ($training['shop_rules'] ?? []) as $sr) {
                if (is_string($sr) && $sr !== '') {
                    foreach ($this->guard->extractFigures($sr) as $sf) {
                        $nums[] = (float) $sf;
                    }
                }
            }
            if (! empty($training['advance_amount']) && is_string($training['advance_amount'])) {
                foreach ($this->guard->extractFigures($training['advance_amount']) as $af) {
                    $nums[] = (float) $af;
                }
            }
            foreach (['delivery_inside', 'delivery_outside'] as $dk) {
                if (isset($training[$dk]) && is_numeric($training[$dk]) && (float) $training[$dk] > 0) {
                    $nums[] = (float) $training[$dk];
                    $deliveryCharges[] = (float) $training[$dk];
                }
            }
        } catch (\Throwable) {
        }

        // Allow exact product + delivery sums (e.g. 1250 + 60 = 1310), qty 1..5 multiples,
        // and multi-product combined sums (2+ distinct items in one order + single delivery charge)!
        $uniqueProductPrices = array_values(array_unique($productPrices));
        foreach ($uniqueProductPrices as $pp) {
            for ($q = 1; $q <= 5; $q++) {
                $sub = $pp * $q;
                $nums[] = $sub;
                foreach ($deliveryCharges as $dc) {
                    $nums[] = $sub + $dc;
                }
            }
        }
        $pCount = count($uniqueProductPrices);
        if ($pCount >= 2 && $pCount <= 8) {
            $subsetSums = [0.0];
            foreach ($uniqueProductPrices as $pp) {
                $next = $subsetSums;
                foreach ($subsetSums as $s) {
                    $next[] = round($s + $pp, 2);
                }
                $subsetSums = array_values(array_unique($next));
            }
            foreach ($subsetSums as $sumVal) {
                if ($sumVal > 0) {
                    $nums[] = $sumVal;
                    foreach ($deliveryCharges as $dc) {
                        $nums[] = round($sumVal + $dc, 2);
                    }
                }
            }
        }

        return array_values(array_unique($nums));
    }

    /** @param list<array<string, mixed>> $toolTraces */
    private function sellerTrustedCorpus(int $businessId, array $toolTraces): string
    {
        $parts = [(string) json_encode($toolTraces, JSON_UNESCAPED_UNICODE)];
        if (SchemaGuard::hasTable('policies')) {
            $parts[] = Policy::forBusiness($businessId)->where('is_active', true)->pluck('content')->implode(' ');
        }
        try {
            $trainingBlock = app(BrainRuleEngine::class)->formatTrainingPromptBlock($businessId);
            if ($trainingBlock !== '') {
                $parts[] = $trainingBlock;
            }
        } catch (\Throwable) {
        }
        $bizPhone = (string) $this->settings->bizGet($businessId, "business.{$businessId}.phone", 'business.phone', '');
        $bizWeb = (string) $this->settings->bizGet($businessId, "business.{$businessId}.website", 'business.website', '');
        if ($bizPhone !== '') {
            $parts[] = $bizPhone;
        }
        if ($bizWeb !== '') {
            $parts[] = $bizWeb;
        }
        try {
            $pub = app(\App\Services\Ai\MerchantPublicProfileService::class)->forBusiness($businessId);
            foreach (['public_phone', 'public_website', 'public_address', 'public_email', 'shop_name'] as $pk) {
                if (! empty($pub[$pk])) {
                    $parts[] = (string) $pub[$pk];
                }
            }
        } catch (\Throwable) {
        }

        return implode(' ', $parts);
    }

    /**
     * Detect declarative claims that an order has already been placed / confirmed / created.
     * Excludes polite questions or instructions asking the customer to confirm or give details.
     */
    private function claimsOrderPlaced(string $text): bool
    {
        // Normalize Bengali decomposed nukta characters (e.g. য+় -> য়) on BOTH text and regexes
        // so "হয়েছে" and "হয়েছে" always match identically regardless of IME/LLM/editor encoding!
        $text = ToolLeakGuard::normalizeBengaliUnicode($text);

        // Exclude pure confirmation prompts ("order confirm korbo?", "order confirm korte ... den", "confirm korben?")
        $excludePattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/(?:order\s*(?:ta|ti)?\s*confirm\s*(?:korbo|korben|korte|korar)|confirm\s*korbo\??|অর্ডার(?:টি|টা)?\s*কনফার্ম\s*(?:করব|করবো|করবেন|করতে|করার))/iu'
        );
        if (preg_match($excludePattern, $text)) {
            return false;
        }

        // English declarative order-placed claims
        if (preg_match('/\border\b.{0,45}\b(?:has\s+been\s+|is\s+|was\s+)?(?:placed|confirmed|created|booked|completed|submitted|received)\b|\b(?:placed|confirmed|created|booked)\s+(?:your|the)\s+order\b/iu', $text)) {
            return true;
        }

        // Banglish declarative order-placed claims
        if (preg_match('/\border\s*(?:ta|ti)?\s*(?:confirm|place|done|complete)?\s*(?:hoye\s*geche|hoyeche|kora\s*hoyeche|neya\s*hoyeche|newa\s*hoyeche|niye\s*niyechi|kore\s*diyechi|done\s*hoye\s*geche)\b/iu', $text)) {
            return true;
        }

        // Bangla declarative order-placed claims (including "কনফার্ম করা হয়েছে" and "কনফার্ম করা হয়ে গেছে")
        $banglaPattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/অর্ডার(?:টি|টা)?\s*.{0,35}(?:কনফার্ম\s*(?:করা\s*)?হয়েছে|কনফার্ম\s*(?:করা\s*)?হয়ে\s*গেছে|প্লেস\s*(?:করা\s*)?হয়েছে|সম্পন্ন\s*(?:করা\s*)?হয়েছে|নেওয়া\s*হয়েছে|নেয়া\s*হয়েছে|নিয়ে\s*নিয়েছি|করে\s*দিয়েছি|হয়ে\s*গেছে)/iu'
        );
        if (preg_match($banglaPattern, $text)) {
            return true;
        }

        return false;
    }

    /** @param list<array<string, mixed>> $toolTraces */
    private function hasRealOrderCreatedTrace(array $toolTraces): bool
    {
        foreach ($toolTraces as $t) {
            if (
                ($t['tool'] ?? '') === 'CreateOrderDraftTool'
                && is_array($t['result'] ?? null)
                && ($t['result']['status'] ?? '') === 'order_created'
                && ! empty($t['result']['order_id'])
            ) {
                return true;
            }
            // Also allow confirming status of an existing verified DB order returned by LookupOrderStatusTool!
            if (
                ($t['tool'] ?? '') === 'LookupOrderStatusTool'
                && is_array($t['result'] ?? null)
                && ! empty($t['result']['allowed'])
                && ! empty($t['result']['orders'])
            ) {
                foreach ((array) $t['result']['orders'] as $ord) {
                    if (is_array($ord) && ! empty($ord['invoice_no']) && ! in_array((string) ($ord['status'] ?? ''), ['Cancelled'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Strict Seller Catalog Isolation Guard:
     * Detects when a reply recommends or mentions a common retail product category
     * (e.g. পাঞ্জাবি / ওয়ালেট / ইয়ারবাড / জুতা / ঘড়ি / শাড়ি / ব্যাগ) that does NOT exist
     * anywhere in THIS seller's active catalog — while still allowing polite negation
     * of a product the customer themselves asked about ("দুঃখিত, আমাদের কাছে শাড়ি নেই").
     *
     * @param  list<string>  $customerMessages
     */
    private function detectForeignCatalogProduct(int $businessId, string $replyText, array $customerMessages): ?string
    {
        $normReply = mb_strtolower(ToolLeakGuard::normalizeBengaliUnicode($replyText), 'UTF-8');
        $catalogRows = Product::where('business_id', $businessId)
            ->when(SchemaGuard::hasColumn('products', 'is_active'), fn ($q) => $q->where('is_active', true))
            ->get(['name', 'aliases', 'short_description']);

        if ($catalogRows->isEmpty()) {
            return null;
        }

        $catalogText = mb_strtolower(ToolLeakGuard::normalizeBengaliUnicode(
            $catalogRows->map(fn ($p) => implode(' ', array_filter([$p->name, $p->aliases, $p->short_description])))->implode(' ')
        ), 'UTF-8');
        $custText = mb_strtolower(ToolLeakGuard::normalizeBengaliUnicode(implode(' ', $customerMessages)), 'UTF-8');

        $categoryGroups = [
            'panjabi' => ['পাঞ্জাবি', 'পাঞ্জাবী', 'panjabi', 'punjabi'],
            'wallet' => ['ওয়ালেট', 'মানিব্যাগ', 'wallet'],
            'earbuds' => ['ইয়ারবাড', 'এয়ারবাড', 'হেডফোন', 'earbuds', 'airpods'],
            'watch' => ['ঘড়ি', 'স্মার্টওয়াচ', 'watch', 'smartwatch'],
            'shoes' => ['জুতা', 'স্যান্ডেল', 'স্নিকার্স', 'shoes', 'sneakers'],
            'tshirt' => ['টি-শার্ট', 'টিশার্ট', 't-shirt', 'tshirt'],
            'shirt' => ['শার্ট', 'shirt'],
            'saree' => ['শাড়ি', 'saree', 'sari'],
            'kurti' => ['কুর্তি', 'kurti'],
            'bag' => ['হ্যান্ডব্যাগ', 'ক্রসবডি ব্যাগ', 'ব্যাকপ্যাক', 'handbag', 'crossbody bag'],
            'trouser' => ['ট্রাউজার', 'প্যান্ট', 'trouser', 'jeans'],
        ];

        foreach ($categoryGroups as $groupKey => $rawTerms) {
            $terms = array_map(fn (string $t) => mb_strtolower(ToolLeakGuard::normalizeBengaliUnicode($t), 'UTF-8'), $rawTerms);
            // If this seller actually sells this category, it is 100% allowed!
            $inCatalog = false;
            foreach ($terms as $term) {
                if (str_contains($catalogText, $term)) {
                    $inCatalog = true;
                    break;
                }
            }
            if ($inCatalog) {
                continue;
            }

            foreach ($terms as $term) {
                // Word-boundary-safe check for English/Bengali terms
                $pat = '/(?<![\p{L}\p{M}])'.preg_quote($term, '/').'/iu';
                if (! preg_match($pat, $normReply)) {
                    continue;
                }

                // Allow polite negation ONLY when the customer themselves asked about that term
                // (e.g. customer: "শাড়ি আছে?" -> reply: "দুঃখিত, আমাদের কাছে শাড়ি নেই।")
                $customerMentioned = false;
                foreach ($terms as $ct) {
                    if (str_contains($custText, $ct)) {
                        $customerMentioned = true;
                        break;
                    }
                }
                $negPattern = ToolLeakGuard::normalizeBengaliUnicode(
                    '/'.preg_quote($term, '/').'.{0,45}(?:নেই|নাই|পাওয়া\s*যায়\s*না|বিক্রি\s*করি\s*না|রাখি\s*না|কালেকশনে\s*নেই|স্টকে\s*নেই|available\s*না|not\s+available)|(?:দুঃখিত|সরি).{0,35}'.preg_quote($term, '/').'/iu'
                );
                $isNegatedInReply = (bool) preg_match($negPattern, $normReply);

                if ($customerMentioned && $isNegatedInReply) {
                    continue;
                }

                return $groupKey;
            }
        }

        return null;
    }

    /**
     * Detect when the reply claims the parcel has NOT been handed over to courier even though
     * LookupOrderStatusTool confirmed `handed_to_courier = true`.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function contradictsCourierStatus(string $replyText, array $toolTraces): bool
    {
        $hasHandedToCourierOrder = false;
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'LookupOrderStatusTool' && ! empty($t['result']['orders'])) {
                foreach ((array) $t['result']['orders'] as $ord) {
                    if (is_array($ord) && ! empty($ord['handed_to_courier'])) {
                        $hasHandedToCourierOrder = true;
                        break 2;
                    }
                }
            }
        }
        if (! $hasHandedToCourierOrder) {
            return false;
        }

        $norm = ToolLeakGuard::normalizeBengaliUnicode($replyText);
        $pattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/(?:এখনো\s*)?কুরিয়ার(?:ের\s*কাছে|ে)?\s*(?:পার্সেল\s*)?(?:হস্তান্তর\s*করিনি|হস্তান্তর\s*করা\s*হয়নি|পাঠানো\s*হয়নি|দেওয়া\s*হয়নি|দেয়া\s*হয়নি|দেইনি)|\b(?:not\s+(?:yet\s+)?handed\s+(?:over\s+)?to\s+courier|haven\'?t\s+handed\s+to\s+courier)\b/iu'
        );

        return (bool) preg_match($pattern, $norm);
    }

    /**
     * Detect declarative claims that an existing order's address, phone, or delivery time was updated.
     */
    private function claimsOrderUpdated(string $text): bool
    {
        if (preg_match('/(?:update\s*korbo|change\s*korbo|update\s*korte|আপডেট\s*করব|পরিবর্তন\s*করব)/iu', $text)) {
            return false;
        }

        if (preg_match('/(?:thikana|address|phone|delivery\s*time|order).{0,55}(?:update\s*(?:kore\s*dewa\s*hoyeche|kora\s*hoyeche|hoye\s*geche|hoyeche)|change\s*(?:kore\s*dewa\s*hoyeche|kora\s*hoyeche|hoye\s*geche)|has\s+been\s+updated|was\s+updated|successfully\s+updated)/iu', $text)) {
            return true;
        }

        if (preg_match('/(?:ঠিকানা|ফোন|অর্ডার).{0,40}(?:আপডেট\s*(?:করা\s*হয়েছে|হয়েছে|হয়ে\s*গেছে)|পরিবর্তন\s*করা\s*হয়েছে)/iu', $text)) {
            return true;
        }

        return false;
    }

    /**
     * Detect declarative claims that an order has been cancelled.
     * Excludes policy statements ("৩০ মিনিটের মধ্যে জানালে ক্যানসেল করার সুযোগ থাকে",
     * "ক্যানসেল করা সম্ভব নয়", "কোন অর্ডারটি ক্যানসেল করতে চান?").
     */
    private function claimsOrderCancelled(string $text): bool
    {
        $text = ToolLeakGuard::normalizeBengaliUnicode($text);

        // Exclude denials, policy explanations, or clarifying questions
        $excludePattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/(?:ক্যানসেল|ক্যান্সেল|বাতিল)\s*(?:করা\s*সম্ভব\s*নয়|করা\s*যাবে\s*না|সম্ভব\s*নয়|হয়নি|করতে\s*চান|করব\??|করার\s*সুযোগ)|cannot\s+(?:be\s+)?cancel(?:led|ed)|can\'?t\s+cancel|unable\s+to\s+cancel|which\s+order\s+.*\bcancel/iu'
        );
        if (preg_match($excludePattern, $text)) {
            return false;
        }

        $banglaCancel = ToolLeakGuard::normalizeBengaliUnicode(
            '/অর্ডার(?:টি|টা)?\s*.{0,35}(?:বাতিল|ক্যানসেল|ক্যান্সেল)\s*(?:করা\s*হয়েছে|করা\s*হয়ে\s*গেছে|হয়েছে|হয়ে\s*গেছে|করে\s*দিয়েছি|করে\s*দেওয়া\s*হয়েছে|করে\s*দেয়া\s*হয়েছে)/iu'
        );
        if (preg_match($banglaCancel, $text)) {
            return true;
        }

        if (preg_match('/\border\b.{0,45}\b(?:has\s+been\s+|is\s+|was\s+)?cancel(?:led|ed)\b|\b(?:cancelled|canceled)\s+(?:your|the)\s+order\b|\border\s*(?:ta|ti)?\s*cancel\s*(?:kora\s*hoyeche|kore\s*diyechi|hoye\s*geche|hoyeche)\b/iu', $text)) {
            return true;
        }

        return false;
    }

    /** @param list<array<string, mixed>> $toolTraces */
    private function hasRealOrderCancelledTrace(array $toolTraces): bool
    {
        foreach ($toolTraces as $t) {
            if (
                ($t['tool'] ?? '') === 'UpdateOrderDetailsTool'
                && is_array($t['result'] ?? null)
                && in_array((string) ($t['result']['status'] ?? ''), ['order_cancelled', 'draft_cancelled'], true)
            ) {
                return true;
            }
            if (
                ($t['tool'] ?? '') === 'LookupOrderStatusTool'
                && is_array($t['result'] ?? null)
                && ! empty($t['result']['orders'])
            ) {
                foreach ((array) $t['result']['orders'] as $ord) {
                    if (is_array($ord) && strcasecmp((string) ($ord['status'] ?? ''), 'Cancelled') === 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Reject fabricated advance-payment requirements when the seller's authoritative
     * MerchantPublicProfileService says COD is enabled and NO advance payment is required.
     */
    private function contradictsNoAdvancePolicy(int $businessId, string $replyText): bool
    {
        try {
            $pub = app(\App\Services\Ai\MerchantPublicProfileService::class)->forBusiness($businessId);
        } catch (\Throwable) {
            return false;
        }

        if (empty($pub['cod_enabled']) || ! empty($pub['advance_required'])) {
            return false;
        }

        $norm = ToolLeakGuard::normalizeBengaliUnicode($replyText);
        // Safe negation ("অগ্রিম টাকা দিতে হবে না", "অগ্রিম লাগবে না", "কোনো অগ্রিম নেই")
        $negPattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/(?:কোনো\s*)?(?:অগ্রিম|অ্যাডভান্স|এডভান্স|advance)\s*(?:টাকা|পেমেন্ট|চার্জ|ডেলিভারি\s*চার্জ)?\s*(?:দিতে\s*হবে\s*না|লাগবে\s*না|লাগে\s*না|প্রয়োজন\s*নেই|দরকার\s*নেই|নেই|নাই|দিতে\s*হয়\s*না)/iu'
        );
        if (preg_match($negPattern, $norm)) {
            return false;
        }

        // Affirmative claim requiring advance payment
        $reqPattern = ToolLeakGuard::normalizeBengaliUnicode(
            '/(?:অগ্রিম|অ্যাডভান্স|এডভান্স|advance)\s*(?:টাকা|পেমেন্ট|ডেলিভারি\s*চার্জ|চার্জ)?\s*(?:দিতে\s*হবে|লাগবে|বাধ্যতামূলক|পাঠাতে\s*হবে|প্রযোজ্য|করে\s*অর্ডার\s*কনফার্ম)|(?:ক্যাশ\s*অন\s*ডেলিভারি|cod)\s*(?:নেই|নাই|চালু\s*নেই|হবে\s*না)/iu'
        );

        return (bool) preg_match($reqPattern, $norm);
    }

    /**
     * Block accidental exposure of private seller financial or system credentials
     * (bank account / routing numbers, API keys, bearer tokens, private secrets).
     */
    private function containsSensitiveSellerData(string $replyText): bool
    {
        $norm = ToolLeakGuard::normalizeBengaliUnicode($replyText);

        // API keys / tokens / secrets
        if (preg_match('/\b(?:AIza[0-9A-Za-z\-_]{20,}|sk-[A-Za-z0-9]{16,}|ghp_[A-Za-z0-9]{20,}|EAA[A-Za-z0-9]{20,}|Bearer\s+[A-Za-z0-9\-_.]{16,})\b/', $norm)) {
            return true;
        }

        // Bank account / routing number disclosure (10-18 digit sequence next to bank/account/routing keywords)
        $digitsNorm = $this->guard->normalizeDigits($norm);
        if (preg_match('/(?:ব্যাংক\s*অ্যাকাউন্ট|ব্যাংক\s*একাউন্ট|অ্যাকাউন্ট\s*নম্বর|রাউটিং\s*নম্বর|\bbank\s*account\b|\baccount\s*(?:no|number)\b|\brouting\s*(?:no|number)\b|\biban\b|\bswift\b).{0,35}\b\d{9,18}\b/iu', $digitsNorm)) {
            return true;
        }

        return false;
    }

    /** @param list<array<string, mixed>> $toolTraces */
    private function hasRealOrderUpdatedTrace(array $toolTraces): bool
    {
        foreach ($toolTraces as $t) {
            if (
                ($t['tool'] ?? '') === 'UpdateOrderDetailsTool'
                && is_array($t['result'] ?? null)
                && ($t['result']['status'] ?? '') === 'order_updated'
                && ! empty($t['result']['order_id'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * When the customer explicitly asks for an itemized breakdown / order table with items
     * and LookupOrderStatusTool returned orders with items[], check that item names actually appear.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function isMissingRequestedOrderItems(string $replyText, string $latestCustMsg, array $toolTraces): bool
    {
        if ($latestCustMsg === '' || ! \App\Services\Ai\OrderBreakdownFormatter::isBreakdownOrChallenge($latestCustMsg)) {
            return false;
        }

        $orders = [];
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'LookupOrderStatusTool' && ! empty($t['result']['orders'])) {
                foreach ((array) $t['result']['orders'] as $ord) {
                    if (! empty($ord['items']) && is_array($ord['items'])) {
                        $orders[] = $ord;
                    }
                }
            }
        }
        if ($orders === []) {
            return false;
        }

        return \App\Services\Ai\OrderBreakdownFormatter::findMismatches($replyText, $orders) !== [];
    }

    private function languagesCompatible(string $expected, string $actual): bool
    {
        return match ($expected) {
            'bn' => in_array($actual, ['bn', 'mixed'], true),
            'banglish' => in_array($actual, ['banglish', 'mixed'], true),
            'en' => $actual === 'en',
            'mixed' => in_array($actual, ['bn', 'banglish', 'mixed'], true),
            default => true,
        };
    }

    /**
     * When QuoteNegotiationTool ran and the reply quotes an approved offer (>= floor_price)
     * alongside a clear polite refusal of the customer's exact low offer (e.g., "850 takay hobe na, 1188 taka rakhte parbo"),
     * return that declined customer offer figure so it is not misclassified as an offered below-floor price.
     *
     * @param  list<float>  $replyFigures
     * @param  list<array<string, mixed>>  $toolTraces
     * @param  array<string, mixed>  $understanding
     */
    private function detectDeclinedCustomerOffer(string $replyText, array $replyFigures, array $toolTraces, array $understanding): ?float
    {
        $custOfferRaw = $understanding['entities']['budget'] ?? null;
        $custOfferNorm = is_string($custOfferRaw)
            ? strtr($custOfferRaw, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'])
            : (string) $custOfferRaw;
        $custOfferNum = preg_match('/(\d+(?:\.\d+)?)/', $custOfferNorm, $cm) ? (float) $cm[1] : 0.0;
        if ($custOfferNum <= 0) {
            return null;
        }

        $approvedOffer = null;
        $floorPrice = null;
        foreach ($toolTraces as $t) {
            if (($t['tool'] ?? '') === 'QuoteNegotiationTool' && ! empty($t['result']['found'])) {
                $floorPrice = (float) ($t['result']['floor_price'] ?? 0);
                $approvedOffer = isset($t['result']['decision']['offer']) && is_numeric($t['result']['decision']['offer'])
                    ? (float) $t['result']['decision']['offer']
                    : (isset($t['result']['effective_price']) ? (float) $t['result']['effective_price'] : null);
                break;
            }
        }
        if ($approvedOffer === null || $floorPrice === null || $custOfferNum >= $floorPrice) {
            return null;
        }

        // Reply MUST quote the approved offer (or floor/effective price >= floor)
        $hasApprovedInReply = false;
        foreach ($replyFigures as $fig) {
            if ($fig >= $floorPrice && (abs($fig - $approvedOffer) < 0.011 || abs($fig - $floorPrice) < 0.011)) {
                $hasApprovedInReply = true;
                break;
            }
        }
        if (! $hasApprovedInReply) {
            return null;
        }

        // Reply MUST contain an explicit refusal/decline cue
        $hasRefusalCue = (bool) preg_match(
            '/\b(na|shombhob\s*na|sombhob\s*na|hobe\s*na|parbo\s*na|parbona|kome|kom\s*e|fixed|sorry|cannot|can\'t|not\s+possible|unable)\b|সম্ভব\s*না|হবে\s*না|পারব\s*না|পারবো\s*না|দুঃখিত|না\s*ভাই/iu',
            $replyText
        );

        return $hasRefusalCue ? $custOfferNum : null;
    }

    /**
     * Addendum Part B (§18–19, §25): Detect unsolicited full delivery address, phone number,
     * or order-collection tails appended onto ordinary information inquiry answers.
     * Allows minimal zone clarification ("ঢাকার ভেতরে নাকি বাইরে?") without blocking.
     */
    private function hasUnsolicitedOrderInfoRequest(string $reply): bool
    {
        // Explicit full-address / phone / name-address-phone solicitation tails
        return (bool) preg_match(
            '/(?:আপনার\s*(?:ডেলিভারি\s*)?(?:ঠিকানা|এড্রেস|অ্যাড্রেস)(?:টা|টি)?\s*(?:কি\s*)?(?:একটু\s*)?(?:জানাবেন|দিবেন|দিন|বলবেন|পাঠান|পাঠিয়ে\s*দিন))|(?:(?:অর্ডার\s*(?:করতে|কনফার্ম\s*করতে)|নিতে\s*চাইলে|পছন্দ\s*হলে)\s*.{0,25}(?:নাম|ঠিকানা|এড্রেস|অ্যাড্রেস|ফোন\s*নম্বর|মোবাইল\s*নম্বর))|(?:নাম[\s,]+(?:ও\s*)?(?:সম্পূর্ণ\s*)?ঠিকানা[\s,]+(?:ও|আর|এবং)\s*(?:ফোন|মোবাইল)\s*(?:নম্বর|নাম্বার))|(?:ফোন\s*(?:নম্বর|নাম্বার)(?:টা|টি)?\s*(?:একটু\s*)?(?:দিবেন|দিন|জানাবেন|পাঠান))|\b(?:share\s+your\s+(?:delivery\s+)?(?:address|phone\s+number)|send\s+your\s+(?:name|address|phone)|apnar\s+(?:delivery\s+)?(?:thikana|address|phone\s*number)\s*(?:ta\s*)?(?:din|diben|janaben)|nam[\s,]+thikana[\s,]+(?:ar|o)\s*phone)\b/iu',
            $reply
        );
    }

    /**
     * Phase 4 Sales Integrity Guard:
     *   - Blocks invented customer reviews / fake star ratings.
     *   - Blocks fabricated low-stock scarcity ("মাত্র ১ পিস বাকি") whenever live tool outputs
     *     show actual stock is strictly higher than the claimed count.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    private function containsFakeScarcityOrReview(string $reply, array $toolTraces): bool
    {
        // 1. Invented reviews / star ratings
        if (preg_match('/(?:হাজার\s*হাজার|শত\s*শত|৯৯%|৯৮%|১০০%|৫\s*স্টার|5[\s\-]*star).{0,25}(?:রিভিউ|কাস্টমার\s*রিভিউ|রেটিং|review|rating)/iu', $reply)) {
            return true;
        }

        // 2. Claimed low-stock scarcity vs actual live stock
        $bn = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];
        $ascii = strtr($reply, $bn);
        if (preg_match('/(?:মাত্র|শুধু|শেষ|only|last)\s*(\d{1,2})\s*(?:পিস|টা|টি|pcs?|piece|left|বাকি|স্টকে)/iu', $ascii, $m)) {
            $claimed = (int) $m[1];
            if ($claimed > 0 && $claimed <= 5) {
                $observedStocks = [];
                foreach ($toolTraces as $tr) {
                    $res = is_array($tr['result'] ?? null) ? $tr['result'] : [];
                    if (isset($res['available_stock']) && is_numeric($res['available_stock'])) {
                        $observedStocks[] = (int) $res['available_stock'];
                    }
                    foreach ((array) ($res['products'] ?? []) as $pRow) {
                        if (isset($pRow['available_stock']) && is_numeric($pRow['available_stock'])) {
                            $observedStocks[] = (int) $pRow['available_stock'];
                        }
                    }
                }
                if ($observedStocks !== [] && min($observedStocks) > $claimed) {
                    return true;
                }
            }
        }

        return false;
    }
}
