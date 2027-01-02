<?php

namespace App\Services\Ai\Tools;

use App\Models\Conversation;
use App\Models\Order;
use App\Services\Ai\AiLog;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\MerchantPublicProfileService;
use App\Services\Ai\SchemaGuard;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use Illuminate\Validation\ValidationException;

/**
 * Updates delivery address, phone number, and/or delivery note on an existing
 * unshipped (Pending/Processing, not yet booked/sent to courier) order belonging
 * strictly to this business and customer.
 *
 * Recomputes Inside/Outside Dhaka delivery charge & grand_total server-side
 * whenever the delivery address changes zone. Refuses updates if the order is
 * already shipped/booked with a courier.
 */
class UpdateOrderDetailsTool implements AiTool
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SettingsService $settings,
    ) {}

    public function name(): string
    {
        return 'UpdateOrderDetailsTool';
    }

    public function description(): string
    {
        return 'Update delivery address, phone number, quantity, variant, delivery note, OR cancel an existing unshipped (pre-courier) order without creating a duplicate order.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['conversation_id']) || ! is_numeric($args['conversation_id'])) {
            $errors[] = 'conversation_id is required';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
        if (! $conv || (int) $conv->business_id !== $businessId) {
            return ['status' => 'error', 'error' => 'conversation_not_found'];
        }

        $invoiceNo = trim((string) ($args['invoice_no'] ?? $args['order_id'] ?? ''));
        $newAddress = trim((string) ($args['customer_address'] ?? $args['address'] ?? $args['new_address'] ?? ''));
        $rawPhone = trim((string) ($args['customer_phone'] ?? $args['phone'] ?? $args['new_phone'] ?? ''));
        $deliveryNote = trim((string) ($args['delivery_note'] ?? $args['delivery_time'] ?? $args['note'] ?? ''));
        $newQty = isset($args['quantity']) && is_numeric($args['quantity']) && (int) $args['quantity'] >= 1 && (int) $args['quantity'] <= 50
            ? (int) $args['quantity']
            : (isset($args['qty']) && is_numeric($args['qty']) && (int) $args['qty'] >= 1 && (int) $args['qty'] <= 50 ? (int) $args['qty'] : null);
        $newVariant = trim((string) ($args['variant_name'] ?? $args['variant'] ?? ''));
        $wantsCancel = (bool) ($args['cancel'] ?? false) || strtolower(trim((string) ($args['action'] ?? ''))) === 'cancel';
        $cancelReason = trim((string) ($args['reason'] ?? 'Customer requested cancellation via AI Chat'));
        $newScheduleDate = trim((string) ($args['requested_dispatch_date'] ?? $args['notify_date'] ?? $args['scheduled_dispatch_date'] ?? $args['requested_delivery_date'] ?? ''));
        $convertToRegular = (bool) ($args['convert_to_regular'] ?? false);
        $stateMachine = app(\App\Services\Ai\ConversationStateMachine::class);

        $newPhone = '';
        if ($rawPhone !== '') {
            $norm = PhoneNormalizer::normalize($rawPhone);
            if (! preg_match('/^01[3-9]\d{8}$/', $norm)) {
                return [
                    'status' => 'invalid_phone',
                    'invalid_phone_provided' => $rawPhone,
                    'phone_error' => 'The provided phone number is not a valid 11-digit Bangladesh mobile number (must start with 013-019).',
                ];
            }
            $newPhone = $norm;
        }

        $state = (array) ($conv->state_data ?? []);
        $verifiedPhone = PhoneNormalizer::normalize((string) ($conv->customer_phone ?: ($state['parsed_customer']['phone'] ?? '')));
        $lastOrderId = (int) ($state['ai_last_order']['order_id'] ?? 0);
        $convCustomerId = SchemaGuard::hasColumn('conversations', 'customer_id') && ! empty($conv->customer_id)
            ? (int) $conv->customer_id
            : null;

        // If cancelling WITHOUT an explicit invoice_no and the customer has MULTIPLE open active orders,
        // ask them to pick the exact invoice so we NEVER cancel the wrong order!
        if ($wantsCancel && $invoiceNo === '' && $verifiedPhone !== '') {
            $activeMatches = Order::where('business_id', $businessId)
                ->whereIn('customer_phone', PhoneNormalizer::variants($verifiedPhone))
                ->whereNotIn('status', ['Cancelled', 'Delivered', 'Returned'])
                ->latest('id')
                ->take(5)
                ->get(['id', 'invoice_no', 'status', 'grand_total', 'created_at']);
            if ($activeMatches->count() > 1) {
                return [
                    'status' => 'multiple_orders_select',
                    'cancellation_allowed' => false,
                    'orders' => $activeMatches->map(fn (Order $o) => [
                        'invoice_no' => (string) $o->invoice_no,
                        'status' => (string) $o->status,
                        'grand_total' => (float) $o->grand_total,
                        'created_at' => $o->created_at?->toDateTimeString(),
                    ])->values()->all(),
                    'policy_message_bn' => 'আপনার একাধিক অর্ডার রয়েছে। কোন অর্ডারটি (ইনভয়েস নম্বর) ক্যানসেল করতে চান একটু জানাবেন?',
                ];
            }
        }

        $order = $this->findCustomerOrder($businessId, $invoiceNo, $verifiedPhone, $lastOrderId, $convCustomerId);

        // Pre-courier & 30-minute Seller Policy Order Cancellation Decision Engine
        if ($wantsCancel) {
            $merchantProfile = app(MerchantPublicProfileService::class)->forBusiness($businessId);
            $windowMinutes = (int) ($merchantProfile['cancellation_window_minutes'] ?? MerchantPublicProfileService::DEFAULT_CANCELLATION_WINDOW_MINUTES);

            if (! $order) {
                if (! empty($state['ai_order_draft'])) {
                    unset($state['ai_order_draft']);
                    $conv->state_data = $state;
                    $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::CANCELLED, true);
                    AiLog::info('order_draft_cancelled', [
                        'business_id' => $businessId,
                        'conversation_id' => $conv->id,
                    ]);

                    return [
                        'status' => 'draft_cancelled',
                        'cancellation_allowed' => true,
                        'message' => 'Unconfirmed order draft cancelled cleanly.',
                    ];
                }

                AiLog::info('order_cancellation_order_not_found', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'invoice_no' => $invoiceNo !== '' ? $invoiceNo : null,
                ]);

                return [
                    'status' => 'order_not_found',
                    'cancellation_allowed' => false,
                    'invoice_no' => $invoiceNo !== '' ? $invoiceNo : null,
                    'policy_message_bn' => 'দুঃখিত, এই নম্বরে কোনো অ্যাক্টিভ অর্ডার খুঁজে পাওয়া যায়নি। আপনার অর্ডার নম্বর (ইনভয়েস নম্বর) অথবা অর্ডারে দেওয়া মোবাইল নম্বরটি জানাবেন?',
                ];
            }

            if ($order->status === 'Cancelled') {
                return [
                    'status' => 'order_cancelled',
                    'cancellation_allowed' => true,
                    'already_cancelled' => true,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'order_status' => 'Cancelled',
                ];
            }

            // 1. Courier / Delivery Status Check (NEVER cancel if already handed to courier, delivered, or returned!)
            $handedToCourier = ! $this->orders->isModifiableBeforeCourier($order)
                || in_array((string) $order->status, ['Shipped', 'In Transit', 'Out for Delivery', 'Delivered', 'Returned'], true)
                || ! empty($order->consignment_id)
                || ! empty($order->tracking_id)
                || ! empty($order->courier_status)
                || in_array((string) ($order->booking_status ?? ''), ['booked', 'sending', 'queued'], true)
                || $order->shipped_at !== null;

            if ($handedToCourier) {
                AiLog::info('order_cancellation_denied', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'reason' => 'already_handed_to_courier',
                    'order_status' => (string) $order->status,
                ]);

                return [
                    'status' => 'already_shipped',
                    'cancellation_allowed' => false,
                    'reason_code' => 'already_handed_to_courier',
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'order_status' => (string) $order->status,
                    'courier_status' => $order->courier_status ?: null,
                    'tracking_id' => $order->tracking_id ?: $order->consignment_id,
                    'policy_message_bn' => 'ভাইয়া, আপনার অর্ডারটি ইতিমধ্যে কুরিয়ারে হস্তান্তর/প্রসেস হয়ে গেছে, তাই এখন সরাসরি ক্যানসেল করা সম্ভব হচ্ছে না। তবে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে পার্সেলটি রিটার্ন করতে পারবেন।',
                ];
            }

            // 2. Seller-Configurable Cancellation Time Window Check (default: 30 minutes from order creation)
            $elapsedSeconds = $order->created_at ? max(0, (int) $order->created_at->diffInSeconds(now(), false)) : 999999;
            $elapsedMinutes = (int) floor($elapsedSeconds / 60);
            if ($windowMinutes === 0 || $elapsedSeconds > ($windowMinutes * 60)) {
                AiLog::info('order_cancellation_denied', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'reason' => 'cancellation_window_expired',
                    'elapsed_minutes' => $elapsedMinutes,
                    'window_minutes' => $windowMinutes,
                ]);

                $winBn = strtr((string) $windowMinutes, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
                $msgBn = $windowMinutes > 0
                    ? "ভাইয়া, অর্ডার করার পর সর্বোচ্চ {$winBn} মিনিটের মধ্যে জানালে ক্যানসেল করার সুযোগ থাকে। আপনার অর্ডারের (ইনভয়েস: {$order->invoice_no}) সময়সীমা পার হয়ে যাওয়ায় এখন সরাসরি ক্যানসেল করা সম্ভব হচ্ছে না। তবে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে পার্সেলটি রিটার্ন করতে পারবেন।"
                    : "ভাইয়া, এই শপে অর্ডার কনফার্ম হওয়ার পর সরাসরি ক্যানসেল করা যায় না। তবে পার্সেল হাতে পৌঁছালে ডেলিভারি ম্যানকে প্রযোজ্য কুরিয়ার চার্জ দিয়ে পার্সেলটি রিটার্ন করতে পারবেন।";

                return [
                    'status' => 'cancellation_window_expired',
                    'cancellation_allowed' => false,
                    'reason_code' => 'cancellation_window_expired',
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'order_status' => (string) $order->status,
                    'window_minutes' => $windowMinutes,
                    'elapsed_minutes' => $elapsedMinutes,
                    'policy_message_bn' => $msgBn,
                ];
            }

            // 3. Eligible! Execute REAL Backend Cancellation Service & verify DB status
            try {
                $cancelled = $this->orders->cancelOrder($order, null, $cancelReason, 'ai');
            } catch (ValidationException $e) {
                AiLog::warning('order_cancellation_failed', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'order_id' => (int) $order->id,
                    'error' => implode('; ', array_merge(...array_values($e->errors()))),
                ]);

                return [
                    'status' => 'cancellation_failed',
                    'cancellation_allowed' => false,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'error' => implode('; ', array_merge(...array_values($e->errors()))),
                    'policy_message_bn' => 'ভাইয়া, এই মুহূর্তে অর্ডারটি ক্যানসেল করা সম্ভব হচ্ছে না।',
                ];
            } catch (\Throwable $e) {
                AiLog::error('order_cancellation_exception', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'order_id' => (int) $order->id,
                    'error_class' => get_class($e),
                ]);

                return [
                    'status' => 'cancellation_failed',
                    'cancellation_allowed' => false,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'error' => 'backend_cancellation_failed',
                    'policy_message_bn' => 'ভাইয়া, এই মুহূর্তে অর্ডারটি ক্যানসেল করা সম্ভব হচ্ছে না।',
                ];
            }

            // Authoritative DB verification: NEVER claim cancellation succeeded unless DB status is actually Cancelled.
            $verifiedCancelled = $cancelled->fresh();
            if (! $verifiedCancelled || (string) $verifiedCancelled->status !== 'Cancelled') {
                AiLog::error('order_cancellation_post_verify_failed', [
                    'business_id' => $businessId,
                    'conversation_id' => $conv->id,
                    'order_id' => (int) $order->id,
                    'observed_status' => $verifiedCancelled?->status,
                ]);

                return [
                    'status' => 'cancellation_failed',
                    'cancellation_allowed' => false,
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'error' => 'cancellation_not_persisted',
                    'policy_message_bn' => 'ভাইয়া, এই মুহূর্তে অর্ডারটি ক্যানসেল করা সম্ভব হচ্ছে না।',
                ];
            }

            unset($state['ai_order_draft'], $state['ai_order_hold']);
            $conv->state_data = $state;
            $stateMachine->transition($conv, \App\Services\Ai\ConversationStateMachine::CANCELLED, true);

            AiLog::info('order_cancellation_succeeded', [
                'business_id' => $businessId,
                'conversation_id' => $conv->id,
                'order_id' => (int) $verifiedCancelled->id,
                'invoice_no' => (string) $verifiedCancelled->invoice_no,
                'elapsed_minutes' => $elapsedMinutes,
            ]);

            return [
                'status' => 'order_cancelled',
                'cancellation_allowed' => true,
                'already_cancelled' => false,
                'order_id' => (int) $verifiedCancelled->id,
                'invoice_no' => (string) $verifiedCancelled->invoice_no,
                'order_status' => (string) $verifiedCancelled->status,
                'grand_total' => (float) $verifiedCancelled->grand_total,
                'reason' => (string) $verifiedCancelled->cancellation_reason,
            ];
        }

        if (! $order) {
            return [
                'status' => 'order_not_found',
                'invoice_no' => $invoiceNo !== '' ? $invoiceNo : null,
            ];
        }

        if (! $this->orders->isModifiableBeforeCourier($order)) {
            return [
                'status' => 'already_shipped',
                'order_id' => (int) $order->id,
                'invoice_no' => (string) $order->invoice_no,
                'order_status' => (string) $order->status,
                'tracking_id' => $order->consignment_id ?: $order->tracking_id,
            ];
        }

        if ($newAddress === '' && $newPhone === '' && $deliveryNote === '' && $newQty === null && $newVariant === '' && $newScheduleDate === '' && ! $convertToRegular) {
            return [
                'status' => 'need_details',
                'order_id' => (int) $order->id,
                'invoice_no' => (string) $order->invoice_no,
                'current_address' => (string) $order->customer_address,
                'current_phone' => (string) $order->customer_phone,
                'current_delivery_note' => $order->delivery_note,
                'is_preorder' => (bool) $order->is_preorder,
                'scheduled_dispatch_date' => $order->notify_date ? (string) $order->notify_date->toDateString() : null,
                'delivery_charge' => (float) $order->delivery_charge,
                'grand_total' => (float) $order->grand_total,
            ];
        }

        // Section 24.11 & 24.12: Validate new scheduled dispatch date (reject past date!)
        $validatedScheduleIso = null;
        if ($newScheduleDate !== '') {
            try {
                $dt = \Carbon\Carbon::parse($newScheduleDate, 'Asia/Dhaka')->startOfDay();
                if ($dt->lt(\Carbon\Carbon::now('Asia/Dhaka')->startOfDay())) {
                    return [
                        'status' => 'invalid_schedule_date',
                        'order_id' => (int) $order->id,
                        'invoice_no' => (string) $order->invoice_no,
                        'error' => "Requested date {$newScheduleDate} is in the past. Please ask for a valid future date.",
                    ];
                }
                $validatedScheduleIso = $dt->toDateString();
            } catch (\Throwable) {
                return [
                    'status' => 'invalid_schedule_date',
                    'order_id' => (int) $order->id,
                    'invoice_no' => (string) $order->invoice_no,
                    'error' => "Could not parse requested date: {$newScheduleDate}",
                ];
            }
        }

        $oldDelivery = (float) $order->delivery_charge;
        $computedDelivery = $newAddress !== ''
            ? $this->deliveryChargeFor($businessId, $newAddress)
            : $oldDelivery;

        // Section 25 Authoritative Server-Side Combo/Pack Quantity Validation on Order Update:
        // Prevents color-list messages ("গোলাপি, মেরুন, বেগুনি এই তিনটা") or piece counts ("৩ পিস")
        // from multiplying a 3-piece combo order from qty=1 (1200 BDT) into qty=3 (3600 BDT)!
        if ($newQty !== null) {
            $firstOrderItem = $order->items->first();
            $itemProd = ($firstOrderItem && $firstOrderItem->product_id)
                ? \App\Models\Product::where('business_id', $businessId)->find((int) $firstOrderItem->product_id)
                : null;
            if ($itemProd && $itemProd->effectiveUnitsPerPack() > 1.0 && in_array($itemProd->effectiveSaleType(), ['pack', 'combo', 'set'], true)) {
                $sanitized = app(\App\Services\Ai\QuantityResolverService::class)->resolveOrderQuantityForConversation(
                    product: $itemProd,
                    proposedQty: $newQty,
                    conversation: $conv,
                    existingDraftQty: (int) ($firstOrderItem->qty ?? 1),
                );
                if ($sanitized['status'] === 'clarification_needed') {
                    return [
                        'status' => 'quantity_clarification_needed',
                        'order_id' => (int) $order->id,
                        'invoice_no' => (string) $order->invoice_no,
                        'reason' => $sanitized['reason'],
                        'message_bn' => $sanitized['message_bn'],
                        'meta' => $sanitized['meta'] ?? [],
                    ];
                }
                if ($sanitized['status'] === 'resolved' && ! empty($sanitized['order_qty'])) {
                    $newQty = max(1, (int) $sanitized['order_qty']);
                }
            }
        }

        try {
            if ($newQty !== null || $newVariant !== '') {
                $updated = $this->orders->updateOrder($order, array_filter([
                    'customer_address' => $newAddress !== '' ? $newAddress : null,
                    'customer_phone' => $newPhone !== '' ? $newPhone : null,
                    'delivery_charge' => $computedDelivery,
                    'qty' => $newQty,
                    'variant_name' => $newVariant !== '' ? $newVariant : null,
                ], fn ($v) => $v !== null), null, 'ai', 'AI Chat updated order quantity/details before courier dispatch');
                if ($deliveryNote !== '') {
                    $updated->delivery_note = $deliveryNote;
                    $updated->save();
                }
            } elseif ($newAddress !== '' || $newPhone !== '' || $deliveryNote !== '') {
                $updated = $this->orders->updateUnshippedOrderDetails($order, [
                    'customer_address' => $newAddress !== '' ? $newAddress : null,
                    'customer_phone' => $newPhone !== '' ? $newPhone : null,
                    'delivery_note' => $deliveryNote !== '' ? $deliveryNote : null,
                    'delivery_charge' => $computedDelivery,
                ], null, 'AI Chat updated order before courier dispatch');
            } else {
                $updated = $order->fresh(['items']);
            }

            // Apply scheduled dispatch date change OR conversion back to regular order
            if ($convertToRegular) {
                $updated->is_preorder = false;
                $updated->preorder_reason = null;
                $updated->notify_date = null;
                if ($updated->status === 'Pending') {
                    $updated->status = 'Processing';
                }
                $updated->delivery_note = trim(($updated->delivery_note ? $updated->delivery_note."\n" : '').'AI Update: Customer requested immediate regular dispatch (schedule restriction removed).');
                $updated->save();
                $updated->logActivity('edited', 'AI Chat converted scheduled pre-order to regular immediate dispatch');
            } elseif ($validatedScheduleIso !== null) {
                $updated->is_preorder = true;
                $updated->preorder_reason = $updated->preorder_reason ?: 'scheduled_dispatch';
                $updated->notify_date = $validatedScheduleIso;
                $updated->delivery_note = "কাস্টমারের আপডেটকৃত অনুরোধ অনুযায়ী {$validatedScheduleIso} তারিখের আগে প্রোডাক্ট courier বা dispatch করবেন না।\nAI Scheduled Dispatch Updated — Do not dispatch before: {$validatedScheduleIso}.";
                $updated->save();
                $updated->logActivity('edited', "AI Chat updated scheduled dispatch date to {$validatedScheduleIso}");
            }
        } catch (ValidationException $e) {
            return [
                'status' => 'already_shipped',
                'order_id' => (int) $order->id,
                'invoice_no' => (string) $order->invoice_no,
                'error' => implode('; ', array_merge(...array_values($e->errors()))),
            ];
        }

        // Keep conversation contact profile synced with the customer's updated address/phone
        $convDirty = false;
        if ($newAddress !== '') {
            $conv->customer_address = $newAddress;
            $convDirty = true;
        }
        if ($newPhone !== '') {
            $conv->customer_phone = $newPhone;
            $convDirty = true;
        }
        if ($convDirty) {
            $conv->save();
        }

        $items = $updated->items->map(fn ($it) => [
            'product_id' => $it->product_id ? (int) $it->product_id : null,
            'product_name' => (string) $it->name,
            'variant' => $it->variant_name,
            'quantity' => (int) $it->qty,
            'unit_price' => (float) $it->price,
            'line_subtotal' => round((float) $it->price * (int) $it->qty, 2),
        ])->values()->all();

        return [
            'status' => 'order_updated',
            'order_id' => (int) $updated->id,
            'invoice_no' => (string) $updated->invoice_no,
            'customer_name' => (string) $updated->customer_name,
            'customer_phone' => (string) $updated->customer_phone,
            'customer_address' => (string) $updated->customer_address,
            'delivery_note' => $updated->delivery_note,
            'subtotal' => (float) $updated->subtotal,
            'discount' => (float) $updated->discount,
            'delivery_charge' => (float) $updated->delivery_charge,
            'delivery_charge_changed' => abs($oldDelivery - (float) $updated->delivery_charge) >= 0.01,
            'grand_total' => (float) $updated->grand_total,
            'is_preorder' => (bool) $updated->is_preorder,
            'preorder_reason' => $updated->preorder_reason,
            'scheduled_dispatch_date' => $updated->notify_date ? (string) $updated->notify_date->toDateString() : null,
            'items' => $items,
        ];
    }

    private function findCustomerOrder(int $businessId, string $invoiceNo, string $verifiedPhone, int $lastOrderId, ?int $customerId = null): ?Order
    {
        $phoneVariants = $verifiedPhone !== '' ? PhoneNormalizer::variants($verifiedPhone) : [];

        if ($invoiceNo !== '') {
            $order = Order::where('business_id', $businessId)
                ->where(function ($q) use ($invoiceNo) {
                    $q->where('invoice_no', $invoiceNo);
                    if (ctype_digit($invoiceNo)) {
                        $q->orWhere('id', (int) $invoiceNo);
                    }
                })
                ->with('items')
                ->first();
            if (! $order) {
                return null;
            }
            // Ownership check: if conversation has a verified phone, ensure order matches it or was created in this conversation
            if ($verifiedPhone !== '' && (int) $order->id !== $lastOrderId) {
                $ordPhone = PhoneNormalizer::normalize((string) ($order->customer_phone ?? ''));
                $altPhone = SchemaGuard::hasColumn('orders', 'alt_phone')
                    ? PhoneNormalizer::normalize((string) ($order->alt_phone ?? ''))
                    : '';
                $customerMatches = $customerId !== null && (int) ($order->customer_id ?? 0) === $customerId;
                if (! $customerMatches && $ordPhone !== '' && $ordPhone !== $verifiedPhone && $altPhone !== $verifiedPhone) {
                    return null;
                }
            }

            return $order;
        }

        if ($lastOrderId > 0) {
            $order = Order::where('business_id', $businessId)->with('items')->find($lastOrderId);
            if ($order) {
                return $order;
            }
        }

        if ($phoneVariants !== []) {
            $order = Order::where('business_id', $businessId)
                ->where(function ($q) use ($phoneVariants) {
                    $q->whereIn('customer_phone', $phoneVariants);
                    if (SchemaGuard::hasColumn('orders', 'alt_phone')) {
                        $q->orWhereIn('alt_phone', $phoneVariants);
                    }
                })
                ->whereNotIn('status', ['Cancelled', 'Returned'])
                ->with('items')
                ->latest('id')
                ->first();
            if ($order) {
                return $order;
            }
        }

        if ($customerId !== null && $customerId > 0) {
            return Order::where('business_id', $businessId)
                ->where('customer_id', $customerId)
                ->whereNotIn('status', ['Cancelled', 'Returned'])
                ->with('items')
                ->latest('id')
                ->first();
        }

        return null;
    }

    private function deliveryChargeFor(int $businessId, string $address): float
    {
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
}
