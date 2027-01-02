<?php

namespace App\Services\Ai\Tools;

use App\Exceptions\InsufficientTokensException;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Product;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\Pipeline\HandoffService;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;

/**
 * Server-side Multi-Item Order Draft, Unshipped-Order Merge & Creation tool.
 *
 * Strictly reuses OrderService for ALL pricing, stock reservation, and 1-point
 * non-refundable deduction:
 *   1. Supports 1 or many items (`items[]`, `add_items[]`, `remove_product_id`, or single `product_id`).
 *   2. Delivery charge is ALWAYS counted ONCE per order regardless of item count (1 item or 5 items).
 *   3. Real-life warehouse rule:
 *      - If the customer already has a recent unshipped order (`Pending`/`Processing`, not booked/sent to courier),
 *        newly confirmed items are MERGED directly into that open order with ZERO extra delivery charge
 *        and ZERO extra point deduction!
 *      - If the previous order is ALREADY shipped/booked with courier, a NEW order is created with a fresh
 *        delivery charge and the tool returns `previous_order_already_shipped: true` so the AI explains why.
 *   4. Requires explicit customer confirmation (`confirmed: true`) on a server-priced summary.
 *   5. Idempotent via deterministic `idempotency_key` so duplicate webhooks/retries NEVER double-create or double-merge.
 *   6. Stock 0 / insufficient stock -> refuses order and returns live in-stock alternatives.
 *   7. Zero points (`InsufficientTokensException`) -> saves confirmed hold, opens Handoff (`zero_points`),
 *      and returns `status = 'held_zero_points'` so customer ALWAYS gets a polite holding reply.
 */
class CreateOrderDraftTool implements AiTool
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SettingsService $settings,
        private readonly HandoffService $handoffs,
    ) {}

    public function name(): string
    {
        return 'CreateOrderDraftTool';
    }

    public function description(): string
    {
        return 'Validate single or multi-item order cart, compute server-side summary with one delivery charge, merge into unshipped Processing order when applicable, check live stock, and create/update one idempotent order upon confirmation.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['conversation_id']) || ! is_numeric($args['conversation_id'])) {
            $errors[] = 'conversation_id is required';
        }
        if (isset($args['quantity']) && (! is_numeric($args['quantity']) || (int) $args['quantity'] < 1 || (int) $args['quantity'] > 50)) {
            $errors[] = 'quantity must be between 1 and 50';
        }
        foreach (['items', 'add_items'] as $listKey) {
            if (isset($args[$listKey]) && is_array($args[$listKey])) {
                foreach ($args[$listKey] as $idx => $item) {
                    if (! is_array($item)) {
                        $errors[] = "{$listKey}[{$idx}] must be an object";

                        continue;
                    }
                    $q = $item['quantity'] ?? $item['qty'] ?? 1;
                    if (! is_numeric($q) || (int) $q < 1 || (int) $q > 50) {
                        $errors[] = "{$listKey}[{$idx}].quantity must be between 1 and 50";
                    }
                }
            }
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
        if (! $conv || (int) $conv->business_id !== $businessId) {
            return ['status' => 'error', 'error' => 'conversation_not_found'];
        }

        $state = (array) ($conv->state_data ?? []);
        $draft = is_array($state['ai_order_draft'] ?? null) ? $state['ai_order_draft'] : [];

        // Addendum Part B (§16–17): Deterministic Purchase Intent Gate BEFORE any draft/order mutation!
        // Address/phone/delivery-charge inquiry alone MUST NEVER create an order or start checkout!
        $latestInboundMsg = \App\Models\ChatMessage::where('business_id', $businessId)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->orderByDesc('id')
            ->first(['body', 'meta']);
        $latestInboundText = trim((string) ($latestInboundMsg?->body ?? ''));
        if ($latestInboundText === '' && ! empty(($latestInboundMsg?->meta ?? [])['transcript'])) {
            $latestInboundText = trim((string) $latestInboundMsg->meta['transcript']);
        }
        if ($latestInboundText !== '') {
            $intentGate = app(\App\Services\Ai\PurchaseIntentClassifier::class)->evaluate($conv, $latestInboundText, null);
            if (! $intentGate['has_valid_purchase_intent']) {
                return [
                    'status' => 'no_purchase_intent',
                    'reason' => $intentGate['reason'],
                    'error' => 'Customer has NOT expressed purchase intent (information inquiry or bare address without order request). Answer their question ONLY — do NOT create an order or draft, and do NOT ask for full delivery address or phone number.',
                ];
            }
        }

        // Build/merge cart items cleanly (supports multi-item `items[]`, incremental `add_items[]`, `remove_product_id`, and single `product_id`).
        $cartItems = $this->mergeCartItems($draft, $conv, $args);

        $ruralParser = app(\App\Services\RuralAddressParser::class);
        $parsedCust = is_array($state['parsed_customer'] ?? null) ? $state['parsed_customer'] : [];
        $stateMachine = app(\App\Services\Ai\ConversationStateMachine::class);

        $name = trim((string) ($args['customer_name'] ?? $args['name'] ?? $draft['customer_name'] ?? $parsedCust['name'] ?? $conv->customer_name ?? ''));
        if ($ruralParser->isSyntheticName($name) || $ruralParser->isLocationToken($name)) {
            $name = '';
        }
        $rawPhone = trim((string) ($args['customer_phone'] ?? $args['phone'] ?? $args['mobile'] ?? $draft['customer_phone'] ?? $parsedCust['phone'] ?? $conv->customer_phone ?? ''));
        $phone = PhoneNormalizer::normalize($rawPhone);
        $invalidPhoneProvided = null;
        if (! preg_match('/^01[3-9]\d{8}$/', $phone)) {
            if ($rawPhone !== '') {
                $invalidPhoneProvided = $rawPhone;
            }
            $phone = '';
        }
        $address = trim((string) ($args['customer_address'] ?? $args['address'] ?? $args['delivery_address'] ?? $draft['customer_address'] ?? $parsedCust['full_address'] ?? $conv->customer_address ?? ''));
        $paymentMethod = strtoupper(trim((string) ($args['payment_method'] ?? $draft['payment_method'] ?? 'COD')));
        $confirmed = (bool) ($args['confirmed'] ?? $args['confirm'] ?? false);

        // Section 24: Pre-Order & Scheduled Future Dispatch Intelligence (args + deterministic conversation date scan)
        $schedParser = app(\App\Services\Ai\ScheduledDispatchDateParser::class);
        $argDispatchDate = trim((string) ($args['requested_dispatch_date'] ?? $args['notify_date'] ?? $args['scheduled_dispatch_date'] ?? ''));
        $argDeliveryDate = trim((string) ($args['requested_delivery_date'] ?? ''));
        $argIsPreorder = (bool) ($args['is_preorder'] ?? $draft['is_preorder'] ?? false);
        $argPreorderReason = trim((string) ($args['preorder_reason'] ?? $draft['preorder_reason'] ?? ''));
        $argDeliveryNote = trim((string) ($args['delivery_note'] ?? $draft['delivery_note'] ?? ''));

        // Only scan the last 3 recent inbound messages for scheduled future dispatch dates so an
        // old date mentioned days earlier never blocks a brand-new order with `invalid_schedule_date`!
        $recentCustText = \App\Models\ChatMessage::where('business_id', $businessId)
            ->where('conversation_id', $conv->id)
            ->where('direction', 'in')
            ->where('sender', 'customer')
            ->orderByDesc('id')
            ->limit(3)
            ->pluck('body')
            ->reverse()
            ->implode("\n");
        $parsedSched = $schedParser->parse($recentCustText);
        if ($parsedSched['detected'] && $parsedSched['is_past_date'] && $argDispatchDate === '' && $argDeliveryDate === '') {
            return [
                'status' => 'invalid_schedule_date',
                'error' => 'The requested dispatch/delivery date is in the past. Please ask the customer for a valid future date.',
            ];
        }

        $notifyDate = $argDispatchDate !== '' ? $argDispatchDate : ($argDeliveryDate !== '' ? $argDeliveryDate : ($draft['notify_date'] ?? null));
        if (empty($notifyDate) && $parsedSched['detected'] && ! $parsedSched['convert_to_regular'] && ! empty($parsedSched['dispatch_date'])) {
            $notifyDate = (string) $parsedSched['dispatch_date'];
        }
        if ($parsedSched['detected'] && $parsedSched['convert_to_regular'] && $argDispatchDate === '' && ! $argIsPreorder) {
            $notifyDate = null;
            $argIsPreorder = false;
            $argPreorderReason = '';
        }

        $isPreorder = $argIsPreorder || (! empty($notifyDate));
        if ($isPreorder && $argPreorderReason === '') {
            $argPreorderReason = (string) ($parsedSched['preorder_reason'] ?? 'scheduled_dispatch');
        }
        if ($isPreorder && ! empty($notifyDate)) {
            try {
                $dtCheck = \Carbon\Carbon::parse((string) $notifyDate, 'Asia/Dhaka')->startOfDay();
                if ($dtCheck->lt(\Carbon\Carbon::now('Asia/Dhaka')->startOfDay())) {
                    return [
                        'status' => 'invalid_schedule_date',
                        'error' => "Requested date {$notifyDate} is in the past. Ask customer for a valid future date.",
                    ];
                }
                $notifyDate = $dtCheck->toDateString();
            } catch (\Throwable) {
                $notifyDate = null;
            }
        }
        $scheduledNote = $argDeliveryNote;
        if ($isPreorder && ! empty($notifyDate)) {
            $autoNote = $parsedSched['combined_note']
                ?: ("কাস্টমার {$notifyDate} তারিখের আগে প্রোডাক্ট নিতে পারবেন না। {$notifyDate} তারিখের আগে courier বা dispatch করবেন না।\nAI Scheduled Dispatch — Do not dispatch before: {$notifyDate}.");
            if ($scheduledNote === '' || ! str_contains($scheduledNote, (string) $notifyDate)) {
                $scheduledNote = trim($scheduledNote !== '' ? $scheduledNote."\n".$autoNote : $autoNote);
            }
        }
        $separateNewOrder = array_key_exists('separate_new_order', $args)
            || array_key_exists('new_order', $args)
            || array_key_exists('force_new_order', $args)
            || array_key_exists('separate_order', $args)
            ? (bool) ($args['separate_new_order'] ?? $args['new_order'] ?? $args['force_new_order'] ?? $args['separate_order'] ?? false)
            : (bool) ($draft['separate_new_order'] ?? false);

        if ($cartItems === []) {
            return [
                'status' => 'collect_more',
                'missing_fields' => ['product'],
                'next_field' => 'product',
            ];
        }

        // Step 0.5: Duplicate-confirmation guard BEFORE stock check!
        // If this conversation ALREADY created an order within the last 120 seconds for the
        // exact same product(s) & quantities (e.g. customer sent "final: confirm koren" right as
        // the previous burst already created OB327 and reserved the last units), NEVER fail with
        // `out_of_stock` and NEVER create a duplicate — return the already-created order cleanly!
        $recentSameOrder = $this->findRecentDuplicateConfirmedOrder($businessId, $state, $cartItems);
        if ($recentSameOrder !== null) {
            $recentItems = $recentSameOrder->items->map(fn ($it) => [
                'product_id' => $it->product_id ? (int) $it->product_id : null,
                'product_name' => (string) $it->name,
                'variant' => $it->variant_name,
                'quantity' => (int) $it->qty,
                'unit_price' => (float) $it->price,
                'line_subtotal' => round((float) $it->price * (int) $it->qty, 2),
            ])->values()->all();

            return array_merge(
                $this->buildOrderResponse(
                    order: $recentSameOrder,
                    idempotentReplay: true,
                    merged: false,
                    addedItems: $recentItems,
                    previousShippedInvoice: null,
                ),
                ['already_confirmed_recently' => true]
            );
        }

        // Step 1 & 2 & 3: Verify EVERY item's tenant ownership, deterministic combo/pack quantity, variant, and live stock availability.
        $resolvedLines = [];
        $missingVariantFor = null;
        $missingVariantProduct = null;
        $qtyResolver = app(\App\Services\Ai\QuantityResolverService::class);
        $draftQtyByPid = [];
        foreach ((array) ($draft['items'] ?? []) as $di) {
            if (is_array($di) && ! empty($di['product_id']) && ! empty($di['quantity'])) {
                $draftQtyByPid[(int) $di['product_id']] = (int) $di['quantity'];
            }
        }

        foreach ($cartItems as $idx => $entry) {
            $pid = (int) ($entry['product_id'] ?? 0);
            $product = $pid > 0
                ? Product::where('business_id', $businessId)->with('variants')->find($pid)
                : null;

            if (! $product) {
                return [
                    'status' => 'collect_more',
                    'missing_fields' => ['product'],
                    'next_field' => 'product',
                ];
            }

            if (isset($product->is_active) && ! (bool) $product->is_active) {
                $alternatives = $this->findActiveAlternatives($businessId, (int) $product->id);

                return [
                    'status' => 'out_of_stock',
                    'reason' => 'product_inactive',
                    'product_id' => (int) $product->id,
                    'product_name' => (string) $product->name,
                    'requested_qty' => max(1, (int) ($entry['quantity'] ?? 1)),
                    'available_stock' => 0,
                    'in_stock_variants' => [],
                    'alternatives' => $alternatives,
                ];
            }

            $variantName = trim((string) ($entry['variant'] ?? ''));
            $qty = max(1, (int) ($entry['quantity'] ?? 1));

            // Section 25 Authoritative Server-Side Combo/Pack Quantity Validation:
            // NEVER trust LLM-supplied quantity on multi-unit combos/packs (prevents 3-piece combo -> qty=3 -> 3600 BDT!).
            // Works dynamically for ANY seller & ANY confirmed units_per_pack (2, 3, 5, 6, etc.).
            if ($product->effectiveUnitsPerPack() > 1.0 && in_array($product->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                $sanitized = $qtyResolver->resolveOrderQuantityForConversation(
                    product: $product,
                    proposedQty: $qty,
                    conversation: $conv,
                    existingDraftQty: $draftQtyByPid[$pid] ?? null,
                    rawCurrentTurnText: $latestInboundText !== '' ? $latestInboundText : null,
                    isMultiItemCart: count($cartItems) > 1,
                );
                if ($sanitized['status'] === 'clarification_needed') {
                    return [
                        'status' => 'quantity_clarification_needed',
                        'product_id' => (int) $product->id,
                        'product_name' => (string) $product->name,
                        'reason' => $sanitized['reason'],
                        'message_bn' => $sanitized['message_bn'],
                        'meta' => $sanitized['meta'] ?? [],
                    ];
                }
                if ($sanitized['status'] === 'resolved' && ! empty($sanitized['order_qty'])) {
                    $qty = max(1, (int) $sanitized['order_qty']);
                }
            }

            $matchedVariant = null;

            if ($product->variants->isNotEmpty()) {
                if ($variantName !== '') {
                    $matchedVariant = $this->matchVariant($product, $variantName);
                }
                if (! $matchedVariant && $missingVariantFor === null) {
                    $missingVariantFor = $idx;
                    $missingVariantProduct = $product;
                }
            }

            // Live stock availability check (NEVER take an out-of-stock order! Respects stock_unit_mode.)
            if ($matchedVariant || $product->variants->isEmpty()) {
                $available = $matchedVariant
                    ? $matchedVariant->available()
                    : max(0, $product->availableOrderUnits());

                if ((bool) $product->manage_stock && $available < $qty) {
                    $inStockVariants = $product->variants
                        ->filter(fn ($v) => $v->available() >= $qty)
                        ->map(fn ($v) => [
                            'id' => (int) $v->id,
                            'name' => (string) $v->name,
                            'effective_price' => $v->effectivePrice(),
                            'available_stock' => $v->available(),
                        ])
                        ->values()
                        ->all();

                    $alternatives = $this->findActiveAlternatives($businessId, (int) $product->id);

                    return [
                        'status' => 'out_of_stock',
                        'product_id' => (int) $product->id,
                        'product_name' => (string) $product->name,
                        'requested_variant' => $matchedVariant?->name,
                        'requested_qty' => $qty,
                        'available_stock' => $available,
                        'in_stock_variants' => $inStockVariants,
                        'alternatives' => $alternatives,
                    ];
                }
            }

            // Authoritative structured selling price including seller-configured volume_discounts tiers
            $regularUnit = $matchedVariant ? $matchedVariant->effectivePrice() : $product->effectiveUnitPriceForQty((float) $qty);
            $lineDiscount = 0.0;
            if ($conv->neg_offer !== null && (int) $conv->product_id === (int) $product->id && (float) $conv->neg_offer < $regularUnit) {
                $lineDiscount = round(($regularUnit - (float) $conv->neg_offer) * $qty, 2);
            }

            $resolvedLines[] = [
                'product' => $product,
                'variant' => $matchedVariant,
                'product_id' => (int) $product->id,
                'product_name' => (string) $product->name,
                'variant_id' => $matchedVariant?->id,
                'variant_name' => $matchedVariant?->name ?? ($variantName !== '' ? $variantName : null),
                'sku' => $matchedVariant?->sku ?: $product->sku,
                'quantity' => $qty,
                'unit_price' => $regularUnit,
                'line_subtotal' => round($regularUnit * $qty, 2),
                'line_discount' => $lineDiscount,
                'line_net' => max(0.0, round(($regularUnit * $qty) - $lineDiscount, 2)),
            ];
        }

        // Persist normalized cart items in draft state
        $normalizedCart = array_map(fn ($l) => [
            'product_id' => $l['product_id'],
            'variant' => (string) ($l['variant_name'] ?? ''),
            'quantity' => $l['quantity'],
        ], $resolvedLines);

        if ($missingVariantProduct !== null) {
            $this->saveDraft($conv, $state, $draft, $normalizedCart, $name, $phone, $address, $paymentMethod, $separateNewOrder);

            return [
                'status' => 'collect_more',
                'missing_fields' => ['variant'],
                'next_field' => 'variant',
                'product_id' => (int) $missingVariantProduct->id,
                'product_name' => (string) $missingVariantProduct->name,
                'available_variants' => $missingVariantProduct->variants->map(fn ($v) => [
                    'name' => (string) $v->name,
                    'available' => $v->available(),
                    'effective_price' => $v->effectivePrice(),
                ])->values()->all(),
            ];
        }

        // Check if this customer already has a recent unshipped order (Pending/Processing, not yet sent to courier),
        // UNLESS the customer explicitly requested a separate/new order ("notun order, ager ta na").
        [$openUnshippedOrder, $lastShippedOrder] = $separateNewOrder
            ? [null, null]
            : $this->findRecentCustomerOrders($businessId, $conv, $state, $phone);

        // If merging into an existing unshipped order and name/phone/address are already on that order, inherit them automatically!
        if ($openUnshippedOrder) {
            if ($name === '' && filled($openUnshippedOrder->customer_name)) {
                $name = (string) $openUnshippedOrder->customer_name;
            }
            if ($phone === '' && filled($openUnshippedOrder->customer_phone)) {
                $phone = PhoneNormalizer::normalize((string) $openUnshippedOrder->customer_phone);
            }
            if ($address === '' && filled($openUnshippedOrder->customer_address)) {
                $address = (string) $openUnshippedOrder->customer_address;
            }
        }

        // Step 4: Check required customer fields (Mandatory 5-field Checklist: Name, Phone, Village/Area, Thana/Upazila, District)
        $parsedAddr = $address !== ''
            ? $ruralParser->parseAndMerge($address, $parsedCust, $phone !== '' ? $phone : null, $name !== '' ? $name : null)
            : ['village' => $parsedCust['village'] ?? null, 'thana' => $parsedCust['thana'] ?? null, 'district' => $parsedCust['district'] ?? null, 'urban_complete' => false, 'ambiguous' => false];
        if ($address === '' && (! empty($parsedAddr['village']) || ! empty($parsedAddr['thana']) || ! empty($parsedAddr['district']))) {
            $formattedFromParsed = trim($ruralParser->formatAddress($parsedAddr));
            if ($formattedFromParsed !== '') {
                $address = $formattedFromParsed;
            }
        }
        $missingAddrParts = $address === ''
            ? ['village', 'thana', 'district']
            : $ruralParser->missingAddressParts($parsedAddr, $address);
        // Recognized Dhaka/city urban zone + district with a zone/road/sector number (e.g. "মিরপুর ১০, ঢাকা", "Mirpur 10, Dhaka")
        // already specifies area + thana + district and must not block urban checkout on rural "village".
        if (
            $missingAddrParts === ['village']
            && ! empty($parsedAddr['thana'])
            && ! empty($parsedAddr['district'])
            && preg_match('/[\d০-৯]/u', $address)
        ) {
            $missingAddrParts = [];
        }

        $missing = [];
        if ($name === '') {
            $missing[] = 'name';
        }
        if ($phone === '') {
            $missing[] = 'phone';
        }
        if ($address === '') {
            $missing[] = 'address';
        } elseif ($missingAddrParts !== []) {
            foreach ($missingAddrParts as $partKey) {
                $missing[] = $partKey;
            }
        }

        $checklist = [
            'name' => $name !== '' ? 'PROVIDED' : 'MISSING',
            'phone' => $phone !== '' ? 'PROVIDED' : 'MISSING',
            'village' => ! in_array('village', $missingAddrParts, true) ? 'PROVIDED' : 'MISSING',
            'thana' => ! in_array('thana', $missingAddrParts, true) ? 'PROVIDED' : 'MISSING',
            'district' => ! in_array('district', $missingAddrParts, true) ? 'PROVIDED' : 'MISSING',
        ];
        $fieldLabelsBn = [
            'name' => 'নাম',
            'phone' => '১১ ডিজিটের মোবাইল নম্বর',
            'village' => 'গ্রাম/এলাকা',
            'thana' => 'থানা/উপজেলা',
            'district' => 'জেলা',
        ];
        $missingLabelsBn = [];
        foreach ($checklist as $ck => $cv) {
            if ($cv === 'MISSING') {
                $missingLabelsBn[] = $fieldLabelsBn[$ck];
            }
        }
        $askAllMissingBn = $missingLabelsBn !== []
            ? ('অর্ডারটি কনফার্ম করতে অনুগ্রহ করে আপনার '.implode(', ', $missingLabelsBn).' একসাথে জানাবেন।')
            : null;

        $draftSaved = $this->saveDraft($conv, $state, $draft, $normalizedCart, $name, $phone, $address, $paymentMethod, $separateNewOrder);

        // Server-side authoritative totals across ALL items (delivery charge counted ONCE!)
        $subtotal = round(array_sum(array_column($resolvedLines, 'line_subtotal')), 2);
        $discount = round(array_sum(array_column($resolvedLines, 'line_discount')), 2);
        $singleDelivery = $openUnshippedOrder
            ? (float) $openUnshippedOrder->delivery_charge
            : $this->deliveryChargeFor($businessId, $address, $resolvedLines);
        $additionalDelivery = $openUnshippedOrder ? 0.0 : $singleDelivery;

        $existingSubtotal = $openUnshippedOrder ? (float) $openUnshippedOrder->subtotal : 0.0;
        $existingDiscount = $openUnshippedOrder ? (float) $openUnshippedOrder->discount : 0.0;
        $grandTotal = $openUnshippedOrder
            ? max(0.0, round(($existingSubtotal + $subtotal) - ($existingDiscount + $discount) + $singleDelivery, 2))
            : max(0.0, round($subtotal - $discount + $singleDelivery, 2));

        $publicItems = array_map(function ($l) use ($businessId) {
            $pModel = Product::where('business_id', $businessId)->find((int) $l['product_id']);
            $upp = max(1.0, (float) ($pModel?->units_per_pack ?: 1));

            return [
                'product_id' => $l['product_id'],
                'product_name' => $l['product_name'],
                'variant' => $l['variant_name'],
                'quantity' => $l['quantity'],
                'sale_type' => (string) ($pModel?->sale_type ?: 'single'),
                'unit_label' => (string) ($pModel?->unit_label ?: 'পিস'),
                'pieces_per_unit' => $upp,
                'total_physical_items' => (int) round($l['quantity'] * $upp),
                'unit_price' => $l['unit_price'],
                'line_subtotal' => $l['line_subtotal'],
                'line_discount' => $l['line_discount'],
                'line_net' => $l['line_net'],
            ];
        }, $resolvedLines);

        $primary = $resolvedLines[0];

        if ($missing !== []) {
            if ($stateMachine->current($conv) === \App\Services\Ai\ConversationStateMachine::BROWSING) {
                $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
            }
            $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::COLLECTING_INFO, true);

            return [
                'status' => 'collect_more',
                'missing_fields' => $missing,
                'missing_address_parts' => $missingAddrParts,
                'mandatory_checklist' => $checklist,
                'missing_labels_bn' => $missingLabelsBn,
                'ask_all_missing_bn' => $askAllMissingBn,
                'next_field' => $missing[0],
                'invalid_phone_provided' => $invalidPhoneProvided,
                'phone_error' => $invalidPhoneProvided !== null
                    ? 'The provided phone number is not a valid 11-digit Bangladesh mobile number (must start with 013-019). Politely ask the customer for a valid 11-digit BD mobile number.'
                    : null,
                'collected' => [
                    'product_id' => $primary['product_id'],
                    'product_name' => $primary['product_name'],
                    'variant' => $primary['variant_name'],
                    'quantity' => $primary['quantity'],
                    'items' => $publicItems,
                    'item_count' => count($publicItems),
                    'customer_name' => $name !== '' ? $name : null,
                    'customer_phone' => $phone !== '' ? $phone : null,
                    'customer_address' => $address !== '' ? $address : null,
                    'payment_method' => $paymentMethod,
                ],
                'items' => $publicItems,
                'unit_price' => $primary['unit_price'],
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $singleDelivery,
                'additional_delivery_charge' => $additionalDelivery,
                'separate_new_order' => $separateNewOrder,
                'will_merge_into_open_order' => $openUnshippedOrder !== null,
                'merge_into_invoice_no' => $openUnshippedOrder?->invoice_no,
                'previous_order_already_shipped' => $openUnshippedOrder === null && $lastShippedOrder !== null,
                'previous_invoice_no' => $lastShippedOrder?->invoice_no,
                'grand_total' => $grandTotal,
                'is_preorder' => $isPreorder,
                'preorder_reason' => $isPreorder ? $argPreorderReason : null,
                'scheduled_dispatch_date' => $isPreorder ? $notifyDate : null,
                'do_not_dispatch_before' => $isPreorder ? $notifyDate : null,
                'delivery_note' => $scheduledNote !== '' ? $scheduledNote : null,
            ];
        }

        $summaryVersion = (int) ($draftSaved['version'] ?? 1);

        // Step 4.9: Two-step explicit confirmation safeguard.
        // Never allow the LLM to jump straight to `confirmed: true` on the very turn the customer
        // first submits their phone/address (while state is NOT yet AWAITING_CONFIRMATION) unless
        // the customer's latest incoming message explicitly requests confirmation.
        if ($confirmed && $stateMachine->current($conv) !== \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION) {
            $latestIn = \App\Models\ChatMessage::where('business_id', $businessId)
                ->where('conversation_id', $conv->id)
                ->where('direction', 'in')
                ->where('sender', 'customer')
                ->latest('id')
                ->first(['body']);
            if ($latestIn !== null) {
                $inBody = mb_strtolower(trim((string) $latestIn->body), 'UTF-8');
                $hasExplicitConfirm = (bool) preg_match(
                    '/(?:কনফার্ম|confirm|অর্ডার\s*(?:করুন|করে\s*দিন|করে\s*দাও|দিন|দাও|নিন|ফাইনাল)|order\s*(?:confirm|place|kor|din|dao)|ফাইনাল\s*অর্ডার|পাকা\s*অর্ডার)/iu',
                    $inBody
                );
                if (! $hasExplicitConfirm) {
                    $confirmed = false;
                }
            }
        }

        // Step 5: Require explicit summary confirmation before creating/merging order!
        if (! $confirmed) {
            if ($stateMachine->current($conv) === \App\Services\Ai\ConversationStateMachine::BROWSING) {
                $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::PRODUCT_CONFIRMED, false);
            }
            $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION, true);
            $sellerProfile = app(\App\Services\Ai\MerchantPublicProfileService::class)->forBusiness($businessId);

            return [
                'status' => 'awaiting_confirmation',
                'summary_version' => $summaryVersion,
                'product_id' => $primary['product_id'],
                'product_name' => $primary['product_name'],
                'variant' => $primary['variant_name'],
                'quantity' => $primary['quantity'],
                'items' => $publicItems,
                'item_count' => count($publicItems),
                'customer_name' => $name,
                'customer_phone' => $phone,
                'customer_address' => $address,
                'payment_method' => $paymentMethod,
                'payment_policy' => [
                    'cod_enabled' => (bool) $sellerProfile['cod_enabled'],
                    'advance_required' => (bool) $sellerProfile['advance_required'],
                    'advance_amount' => (string) $sellerProfile['advance_amount'],
                    'payment_policy_bn' => (string) $sellerProfile['payment_policy_bn'],
                ],
                'unit_price' => $primary['unit_price'],
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $singleDelivery,
                'additional_delivery_charge' => $additionalDelivery,
                'separate_new_order' => $separateNewOrder,
                'will_merge_into_open_order' => $openUnshippedOrder !== null,
                'merge_into_order_id' => $openUnshippedOrder?->id,
                'merge_into_invoice_no' => $openUnshippedOrder?->invoice_no,
                'existing_order_subtotal' => $openUnshippedOrder ? $existingSubtotal : null,
                'existing_order_delivery_charge' => $openUnshippedOrder ? (float) $openUnshippedOrder->delivery_charge : null,
                'previous_order_already_shipped' => $openUnshippedOrder === null && $lastShippedOrder !== null,
                'previous_invoice_no' => $lastShippedOrder?->invoice_no,
                'grand_total' => $grandTotal,
                'is_preorder' => $isPreorder,
                'preorder_reason' => $isPreorder ? $argPreorderReason : null,
                'scheduled_dispatch_date' => $isPreorder ? $notifyDate : null,
                'do_not_dispatch_before' => $isPreorder ? $notifyDate : null,
                'delivery_note' => $scheduledNote !== '' ? $scheduledNote : null,
            ];
        }

        // Step 6.0: Idempotency check FIRST so duplicate webhook/retry of the SAME summaryVersion
        // NEVER creates a second order AND NEVER double-merges into the existing order!
        $idempotencyKey = "ai-conv-{$conv->id}-v{$summaryVersion}";
        $existingOrder = Order::where('business_id', $businessId)
            ->where('idempotency_key', $idempotencyKey)
            ->with('items')
            ->first();

        if ($existingOrder) {
            return $this->buildOrderResponse(
                order: $existingOrder,
                idempotentReplay: true,
                merged: false,
                addedItems: $publicItems,
                previousShippedInvoice: $lastShippedOrder?->invoice_no,
            );
        }

        // Step 6A: Merge into existing unshipped (Pending/Processing, not sent to courier) order with ZERO extra delivery charge!
        if ($openUnshippedOrder !== null) {
            $mergeKey = "ai-conv-{$conv->id}-merge-{$openUnshippedOrder->id}-v{$summaryVersion}";
            $mergedKeys = (array) ($state['ai_merged_keys'] ?? []);
            if (in_array($mergeKey, $mergedKeys, true)) {
                $openUnshippedOrder->refresh()->load('items');

                return $this->buildOrderResponse(
                    order: $openUnshippedOrder,
                    idempotentReplay: true,
                    merged: true,
                    addedItems: $publicItems,
                    previousShippedInvoice: null,
                );
            }

            try {
                $updated = $this->orders->appendItemsToUnshippedOrder(
                    order: $openUnshippedOrder,
                    extraItems: array_map(fn ($l) => [
                        'product_id' => $l['product_id'],
                        'variant_id' => $l['variant_id'],
                        'variant_name' => $l['variant_name'],
                        'name' => $l['product_name'],
                        'sku' => $l['sku'],
                        'qty' => $l['quantity'],
                        'price' => $l['unit_price'],
                    ], $resolvedLines),
                    extraDiscount: $discount,
                    actor: null,
                    note: 'AI Chat added item(s) before courier dispatch',
                );
            } catch (ValidationException $e) {
                return [
                    'status' => 'out_of_stock',
                    'product_id' => $primary['product_id'],
                    'product_name' => $primary['product_name'],
                    'error' => implode('; ', array_merge(...array_values($e->errors()))),
                    'alternatives' => [],
                ];
            }

            unset($state['ai_order_draft'], $state['ai_order_hold']);
            $mergedKeys[] = $mergeKey;
            $state['ai_merged_keys'] = array_slice(array_values(array_unique($mergedKeys)), -20);
            $state['ai_last_order'] = [
                'order_id' => $updated->id,
                'invoice_no' => $updated->invoice_no,
                'confirmed_at' => now()->toIso8601String(),
                'confirmed_cart' => array_map(fn ($l) => $l['product_id'].':'.$l['quantity'], $resolvedLines),
            ];
            $state['ai_order_next_version'] = $summaryVersion + 1;
            $conv->state_data = $state;
            $conv->customer_phone = $phone;
            $conv->customer_address = $address;
            $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION, false);
            $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::ORDERED, true);

            return $this->buildOrderResponse(
                order: $updated,
                idempotentReplay: false,
                merged: true,
                addedItems: $publicItems,
                previousShippedInvoice: null,
            );
        }

        $ruralParser = app(\App\Services\RuralAddressParser::class);
        $parsedDistrictBn = $ruralParser->extractDistrict($address);
        $parsedDistrict = $parsedDistrictBn !== null ? ($ruralParser->districtToEnglish($parsedDistrictBn) ?? $parsedDistrictBn) : OrderService::deriveDistrict($address);
        $parsedArea = $ruralParser->extractThana($address);
        $channelSource = ['facebook' => 'FB', 'whatsapp' => 'WA', 'instagram' => 'IG', 'tiktok' => 'TIKTOK'][strtolower((string) $conv->channel)] ?? ucfirst((string) ($conv->channel ?: 'Facebook'));

        // Step 7: Create ONE combined order via OrderService::create() (ONE delivery charge, ONE point!)
        $orderTags = [];
        if ($isPreorder) {
            $orderTags[] = ! empty($notifyDate) ? 'Scheduled Dispatch' : 'Pre-Order';
        }
        try {
            $order = $this->orders->create($businessId, [
                'customer_name' => $name,
                'customer_phone' => $phone,
                'customer_address' => $address,
                'district' => $parsedDistrict,
                'area' => $parsedArea,
                'source' => $channelSource,
                'status' => $isPreorder ? 'Pending' : 'Processing',
                'payment_method' => $paymentMethod,
                'discount' => $discount,
                'delivery_charge' => $singleDelivery,
                'delivery_note' => $scheduledNote !== '' ? $scheduledNote : null,
                'tags' => $orderTags,
                'is_preorder' => $isPreorder,
                'preorder_reason' => $isPreorder ? ($argPreorderReason ?: 'scheduled_dispatch') : null,
                'notify_date' => $isPreorder ? $notifyDate : null,
                'idempotency_key' => $idempotencyKey,
                'items' => array_map(fn ($l) => [
                    'product_id' => $l['product_id'],
                    'variant_id' => $l['variant_id'],
                    'variant_name' => $l['variant_name'],
                    'name' => $l['product_name'],
                    'sku' => $l['sku'],
                    'qty' => $l['quantity'],
                    'price' => $l['unit_price'],
                ], $resolvedLines),
            ], null, 'AI Chat');
        } catch (InsufficientTokensException $e) {
            $state['ai_order_hold'] = [
                'reason' => 'zero_points',
                'detail' => $e->getMessage(),
                'held_at' => now()->toIso8601String(),
                'draft' => $draftSaved,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $singleDelivery,
                'grand_total' => $grandTotal,
            ];
            $conv->state_data = $state;
            $conv->save();

            $this->handoffs->openOrTouch($conv, 'zero_points', 'high', null, 'Confirmed AI order held because shop points balance is 0.');

            return [
                'status' => 'held_zero_points',
                'hold_reason' => 'zero_points',
                'subtotal' => $subtotal,
                'discount' => $discount,
                'delivery_charge' => $singleDelivery,
                'grand_total' => $grandTotal,
            ];
        } catch (ValidationException $e) {
            return [
                'status' => 'out_of_stock',
                'product_id' => $primary['product_id'],
                'product_name' => $primary['product_name'],
                'error' => implode('; ', array_merge(...array_values($e->errors()))),
                'alternatives' => [],
            ];
        }

        unset($state['ai_order_draft'], $state['ai_order_hold']);
        $state['ai_last_order'] = [
            'order_id' => $order->id,
            'invoice_no' => $order->invoice_no,
            'confirmed_at' => now()->toIso8601String(),
            'confirmed_cart' => array_map(fn ($l) => $l['product_id'].':'.$l['quantity'], $resolvedLines),
        ];

        // Phase 7: cancel any pending pre-purchase follow-ups now that the order is created.
        try {
            app(\App\Services\Ai\FollowUp\FollowUpSchedulerService::class)
                ->cancelPendingForConversation($businessId, $conv->id, 'order_completed');
        } catch (\Throwable) {
        }
        $state['ai_order_next_version'] = $summaryVersion + 1;
        $conv->state_data = $state;
        $conv->customer_phone = $phone;
        $conv->customer_address = $address;
        $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::AWAITING_CONFIRMATION, false);
        $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::ORDERED, true);

        return $this->buildOrderResponse(
            order: $order->load('items'),
            idempotentReplay: false,
            merged: false,
            addedItems: $publicItems,
            previousShippedInvoice: $lastShippedOrder?->invoice_no,
        );
    }

    /**
     * Merge incoming item arguments (`items`, `add_items`, `remove_product_id`, or single `product_id`)
     * with any existing cart stored in `ai_order_draft`.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $args
     * @return list<array{product_id: int, variant: string, quantity: int}>
     */
    private function mergeCartItems(array $draft, Conversation $conv, array $args): array
    {
        $cart = [];
        if (! empty($draft['items']) && is_array($draft['items'])) {
            foreach ($draft['items'] as $di) {
                if (is_array($di) && ! empty($di['product_id'])) {
                    $cart[] = [
                        'product_id' => (int) $di['product_id'],
                        'variant' => trim((string) ($di['variant'] ?? '')),
                        'quantity' => max(1, (int) ($di['quantity'] ?? 1)),
                    ];
                }
            }
        } elseif (! empty($draft['product_id'])) {
            $cart[] = [
                'product_id' => (int) $draft['product_id'],
                'variant' => trim((string) ($draft['variant'] ?? '')),
                'quantity' => max(1, (int) ($draft['quantity'] ?? 1)),
            ];
        }

        // Explicit full item list replaces the draft cart cleanly
        if (! empty($args['items']) && is_array($args['items'])) {
            $cart = [];
            foreach ($args['items'] as $raw) {
                if (! is_array($raw) || empty($raw['product_id'])) {
                    continue;
                }
                $this->upsertCartItem(
                    $cart,
                    (int) $raw['product_id'],
                    trim((string) ($raw['variant'] ?? $raw['variant_name'] ?? $raw['size'] ?? '')),
                    max(1, (int) ($raw['quantity'] ?? $raw['qty'] ?? 1)),
                    accumulateQty: true,
                );
            }
        }

        // Incremental additions (`add_items: [...]`)
        if (! empty($args['add_items']) && is_array($args['add_items'])) {
            foreach ($args['add_items'] as $raw) {
                if (! is_array($raw) || empty($raw['product_id'])) {
                    continue;
                }
                $this->upsertCartItem(
                    $cart,
                    (int) $raw['product_id'],
                    trim((string) ($raw['variant'] ?? $raw['variant_name'] ?? $raw['size'] ?? '')),
                    max(1, (int) ($raw['quantity'] ?? $raw['qty'] ?? 1)),
                    accumulateQty: true,
                );
            }
        }

        // Single-product argument (backward-compatible + supports `add_to_cart: true`)
        $singlePid = ! empty($args['product_id']) ? (int) $args['product_id'] : 0;
        if ($singlePid > 0 && empty($args['items'])) {
            $singleVar = trim((string) ($args['variant'] ?? $args['variant_name'] ?? $args['size'] ?? ''));
            $singleQty = isset($args['quantity']) || isset($args['qty'])
                ? max(1, (int) ($args['quantity'] ?? $args['qty']))
                : null;
            $addToCart = (bool) ($args['add_to_cart'] ?? false);

            if ($addToCart) {
                $this->upsertCartItem($cart, $singlePid, $singleVar, $singleQty ?? 1, accumulateQty: true);
            } elseif (count($cart) <= 1) {
                // Single-item draft update: preserve existing variant/qty if omitted on confirmation turn
                $prev = $cart[0] ?? null;
                $sameProd = $prev !== null && (int) $prev['product_id'] === $singlePid;
                $cart = [[
                    'product_id' => $singlePid,
                    'variant' => $singleVar !== '' ? $singleVar : ($sameProd ? (string) $prev['variant'] : ''),
                    'quantity' => $singleQty ?? ($sameProd ? (int) $prev['quantity'] : 1),
                ]];
            } else {
                // Cart already has multiple items -> upsert this product without wiping the other items!
                $this->upsertCartItem($cart, $singlePid, $singleVar, $singleQty ?? 1, accumulateQty: false);
            }
        } elseif ($cart === [] && ! empty($conv->product_id)) {
            $cart[] = [
                'product_id' => (int) $conv->product_id,
                'variant' => trim((string) ($args['variant'] ?? $args['variant_name'] ?? $args['size'] ?? '')),
                'quantity' => max(1, (int) ($args['quantity'] ?? $args['qty'] ?? 1)),
            ];
        }

        // Remove product from cart if requested
        if (! empty($args['remove_product_id'])) {
            $remId = (int) $args['remove_product_id'];
            $cart = array_values(array_filter($cart, fn ($it) => (int) $it['product_id'] !== $remId));
        }

        return $cart;
    }

    /** @param list<array{product_id: int, variant: string, quantity: int}> $cart */
    private function upsertCartItem(array &$cart, int $productId, string $variant, int $qty, bool $accumulateQty): void
    {
        $varLower = mb_strtolower($variant, 'UTF-8');
        foreach ($cart as &$existing) {
            if ((int) $existing['product_id'] === $productId
                && ($varLower === '' || mb_strtolower((string) $existing['variant'], 'UTF-8') === $varLower)) {
                if ($variant !== '') {
                    $existing['variant'] = $variant;
                }
                $existing['quantity'] = $accumulateQty ? min(50, (int) $existing['quantity'] + $qty) : $qty;

                return;
            }
        }
        unset($existing);

        $cart[] = [
            'product_id' => $productId,
            'variant' => $variant,
            'quantity' => $qty,
        ];
    }

    /**
     * Match a product variant including Bangladeshi chest-size equivalence (38=S, 40=M, 42=L, 44=XL, 46=XXL, 48=3XL).
     */
    private function matchVariant(Product $product, string $variantName): mixed
    {
        $lowerV = mb_strtolower(trim($variantName), 'UTF-8');
        $matched = $product->variants->first(
            fn ($v) => str_contains(mb_strtolower((string) $v->name, 'UTF-8'), $lowerV)
        );
        if ($matched) {
            return $matched;
        }

        $chestToLetter = ['38' => 's', '40' => 'm', '42' => 'l', '44' => 'xl', '46' => 'xxl', '48' => '3xl'];
        $letterToChest = array_flip($chestToLetter);
        $alias = $chestToLetter[$lowerV] ?? $letterToChest[$lowerV] ?? null;
        if ($alias !== null) {
            return $product->variants->first(
                fn ($v) => mb_strtolower(trim((string) $v->name), 'UTF-8') === $alias
                    || str_contains(mb_strtolower((string) $v->name, 'UTF-8'), $alias)
            );
        }

        return null;
    }

    /**
     * Detect when the conversation just created an order within the last 120 seconds
     * for the exact same product(s) and quantities (overlapping burst / confirmation
     * sent right after auto-confirm) so we never trigger a false `out_of_stock` or
     * duplicate order on the units that order itself just reserved.
     *
     * @param  array<string, mixed>  $state
     * @param  list<array{product_id: int, variant: string, quantity: int}>  $cartItems
     */
    private function findRecentDuplicateConfirmedOrder(int $businessId, array $state, array $cartItems): ?Order
    {
        $lastOrderId = (int) ($state['ai_last_order']['order_id'] ?? 0);
        if ($lastOrderId <= 0 || $cartItems === []) {
            return null;
        }

        $order = Order::where('business_id', $businessId)
            ->whereKey($lastOrderId)
            ->where(function ($q) {
                $q->where('created_at', '>=', now()->subSeconds(120))
                    ->orWhere('updated_at', '>=', now()->subSeconds(120));
            })
            ->whereNotIn('status', ['Cancelled', 'Returned'])
            ->with('items')
            ->first();

        if (! $order) {
            return null;
        }

        $normCart = [];
        foreach ($cartItems as $ci) {
            $normCart[] = ((int) $ci['product_id']).':'.max(1, (int) $ci['quantity']);
        }
        sort($normCart);

        // Match either exact confirmed_cart from the last 120s (handles merged orders too!) or exact order items
        $lastConfirmedCart = is_array($state['ai_last_order']['confirmed_cart'] ?? null) ? $state['ai_last_order']['confirmed_cart'] : [];
        if ($lastConfirmedCart !== []) {
            $sortedLast = $lastConfirmedCart;
            sort($sortedLast);
            if ($sortedLast === $normCart) {
                return $order;
            }
        }

        if ($order->items->count() !== count($cartItems)) {
            return null;
        }

        $normOrder = [];
        foreach ($order->items as $oi) {
            $normOrder[] = ((int) $oi->product_id).':'.max(1, (int) $oi->qty);
        }
        sort($normOrder);

        return $normCart === $normOrder ? $order : null;
    }

    /**
     * Look up recent orders for this customer in this business (last 72h):
     *   - returns [$openUnshippedOrder, $lastShippedOrder]
     *   - $openUnshippedOrder is ONLY set when status is Pending/Processing AND NOT booked/sent to courier!
     *   - $lastShippedOrder is set when the most recent order was already shipped/booked to courier.
     *
     * @param  array<string, mixed>  $state
     * @return array{0: ?Order, 1: ?Order}
     */
    private function findRecentCustomerOrders(int $businessId, Conversation $conv, array $state, string $phone): array
    {
        $candidateIds = [];
        if (! empty($state['ai_last_order']['order_id'])) {
            $candidateIds[] = (int) $state['ai_last_order']['order_id'];
        }

        $query = Order::where('business_id', $businessId)
            ->where('created_at', '>=', now()->subHours(72))
            ->whereNotIn('status', ['Cancelled', 'Returned'])
            ->where(function ($q) use ($phone, $candidateIds) {
                if ($phone !== '') {
                    $q->where('customer_phone', $phone);
                    if ($candidateIds !== []) {
                        $q->orWhereIn('id', $candidateIds);
                    }
                } elseif ($candidateIds !== []) {
                    $q->whereIn('id', $candidateIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
            })
            ->with('items')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        if ($query->isEmpty()) {
            return [null, null];
        }

        $openUnshipped = null;
        $shipped = null;
        foreach ($query as $ord) {
            if ($this->orders->isModifiableBeforeCourier($ord)) {
                $openUnshipped = $ord;
                break;
            }
            if ($shipped === null && ($ord->status === 'Shipped' || $ord->status === 'Delivered' || filled($ord->consignment_id) || filled($ord->tracking_id) || $ord->booking_status === 'booked')) {
                $shipped = $ord;
            }
        }

        return [$openUnshipped, $shipped];
    }

    /**
     * @param  list<array<string, mixed>>  $addedItems
     * @return array<string, mixed>
     */
    private function buildOrderResponse(
        Order $order,
        bool $idempotentReplay,
        bool $merged,
        array $addedItems,
        ?string $previousShippedInvoice,
    ): array {
        $allItems = $order->items->map(function ($it) use ($order) {
            $pModel = $it->product_id ? Product::where('business_id', $order->business_id)->find((int) $it->product_id) : null;
            $upp = max(1.0, (float) ($pModel?->units_per_pack ?: 1));

            return [
                'product_id' => $it->product_id ? (int) $it->product_id : null,
                'product_name' => (string) $it->name,
                'variant' => $it->variant_name,
                'quantity' => (int) $it->qty,
                'pieces_per_unit' => $upp,
                'total_physical_items' => (int) round((int) $it->qty * $upp),
                'unit_price' => (float) $it->price,
                'line_subtotal' => round((float) $it->price * (int) $it->qty, 2),
            ];
        })->values()->all();

        $first = $addedItems[0] ?? ($allItems[0] ?? null);

        $subtotal = (float) $order->subtotal;
        $discount = (float) $order->discount;
        $netItemsTotal = max(0.0, round($subtotal - $discount, 2));

        return [
            'status' => 'order_created',
            'idempotent_replay' => $idempotentReplay,
            'merged_into_existing_order' => $merged,
            'previous_order_already_shipped' => ! $merged && $previousShippedInvoice !== null,
            'previous_invoice_no' => $previousShippedInvoice,
            'order_id' => (int) $order->id,
            'invoice_no' => (string) $order->invoice_no,
            'order_status' => (string) $order->status,
            'product_id' => $first['product_id'] ?? null,
            'product_name' => $first['product_name'] ?? null,
            'variant' => $first['variant'] ?? null,
            'quantity' => $first['quantity'] ?? 1,
            'added_items' => $addedItems,
            'all_items' => $allItems,
            'item_count' => count($allItems),
            'customer_name' => (string) $order->customer_name,
            'customer_phone' => (string) $order->customer_phone,
            'customer_address' => (string) $order->customer_address,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'net_items_total' => $netItemsTotal,
            'delivery_charge' => (float) $order->delivery_charge,
            'additional_delivery_charge' => $merged ? 0.0 : (float) $order->delivery_charge,
            'grand_total' => (float) $order->grand_total,
            'is_preorder' => (bool) $order->is_preorder,
            'preorder_reason' => $order->preorder_reason,
            'scheduled_dispatch_date' => $order->notify_date ? (string) $order->notify_date->toDateString() : null,
            'delivery_note' => $order->delivery_note,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $existingDraft
     * @param  list<array{product_id: int, variant: string, quantity: int}>  $cartItems
     * @return array<string, mixed>
     */
    private function saveDraft(
        Conversation $conv,
        array &$state,
        array $existingDraft,
        array $cartItems,
        string $name,
        string $phone,
        string $address,
        string $paymentMethod,
        bool $separateNewOrder = false,
    ): array {
        $version = (int) ($existingDraft['version'] ?? $state['ai_order_next_version'] ?? 1);
        $first = $cartItems[0] ?? ['product_id' => 0, 'variant' => '', 'quantity' => 1];
        $draft = [
            'version' => $version,
            'product_id' => (int) $first['product_id'],
            'variant' => (string) $first['variant'],
            'quantity' => (int) $first['quantity'],
            'items' => $cartItems,
            'separate_new_order' => $separateNewOrder,
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_address' => $address,
            'payment_method' => $paymentMethod,
            'updated_at' => now()->toIso8601String(),
        ];
        $state['ai_order_draft'] = $draft;
        $conv->state_data = $state;
        if ($phone !== '' && empty($conv->customer_phone)) {
            $conv->customer_phone = $phone;
        }
        if ($address !== '' && empty($conv->customer_address)) {
            $conv->customer_address = $address;
        }
        $conv->save();

        return $draft;
    }

    /** @param list<array<string, mixed>> $resolvedLines */
    private function deliveryChargeFor(int $businessId, string $address, array $resolvedLines = []): float
    {
        // Product-specific delivery rule in shipping_note (strictly tenant-scoped) takes highest precedence
        foreach ($resolvedLines as $line) {
            $pid = (int) ($line['product_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $prod = Product::where('business_id', $businessId)->find($pid);
            $shipNote = trim((string) ($prod?->shipping_note ?? ''));
            if ($shipNote !== '') {
                $normShip = strtr($shipNote, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
                if (preg_match('/(?:free\s*delivery|ডেলিভারি\s*(?:চার্জ\s*)?ফ্রি|ফ্রি\s*ডেলিভারি)/iu', $normShip)) {
                    return 0.0;
                }
                if (preg_match('/(?:delivery|ডেলিভারি)[^\d]{0,20}(\d{2,4})/iu', $normShip, $pm)) {
                    $c = (float) $pm[1];
                    if ($c > 0 && $c <= 2000) {
                        return $c;
                    }
                }
            }
        }

        $inside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost", 'business.default_delivery_cost', 60);
        $outside = (float) $this->settings->bizGet($businessId, "business.{$businessId}.default_delivery_cost_outside", 'business.default_delivery_cost_outside', 120);
        $lower = mb_strtolower($address, 'UTF-8');
        $isExplicitOutside = (bool) preg_match('/(?:ঢাকার\s*বাইরে|ঢাকা(?:র|এর)?\s*বাইরে|outside\s*dhaka|dhaka(?:r|er)?\s*(?:baire|bahire|outside)|^বাইরে$|\boutside\b)/iu', $lower);
        $isDhaka = ! $isExplicitOutside && (
            str_contains($lower, 'dhaka') || str_contains($lower, 'ঢাকা')
            || str_contains($lower, 'mirpur') || str_contains($lower, 'uttara')
            || str_contains($lower, 'dhanmondi') || str_contains($lower, 'gulshan')
            || str_contains($lower, 'banani') || str_contains($lower, 'mohammadpur')
        );

        return $isDhaka ? $inside : $outside;
    }

    /**
     * Fetch verified active, in-stock alternative products strictly scoped to $businessId.
     *
     * @return list<array{id: int, name: string, effective_price: float, available_stock: int}>
     */
    private function findActiveAlternatives(int $businessId, int $excludeProductId): array
    {
        return Product::where('business_id', $businessId)
            ->where('is_active', true)
            ->where('id', '!=', $excludeProductId)
            ->with('variants')
            ->get(['id', 'business_id', 'name', 'price', 'offer_price', 'offer_starts_at', 'offer_ends_at', 'stock_qty', 'reserved_qty', 'manage_stock', 'units_per_pack', 'stock_unit_mode'])
            ->map(function (Product $p): array {
                $avail = $p->variants->isNotEmpty()
                    ? (int) $p->variants->sum(fn ($v) => $v->available())
                    : max(0, $p->availableOrderUnits());

                return [
                    'product' => $p,
                    'available' => $avail,
                ];
            })
            ->filter(fn (array $row) => ! (bool) $row['product']->manage_stock || $row['available'] > 0)
            ->take(3)
            ->map(fn (array $row) => [
                'id' => (int) $row['product']->id,
                'name' => (string) $row['product']->name,
                'effective_price' => (float) $row['product']->effectivePrice(),
                'available_stock' => (int) $row['available'],
            ])
            ->values()
            ->all();
    }
}
