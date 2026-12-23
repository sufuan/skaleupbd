<?php

namespace App\Services\Ai\Tools;

use App\Models\Conversation;
use App\Models\Order;
use App\Services\Ai\Contracts\AiTool;
use App\Services\PhoneNormalizer;

/**
 * Privacy-strict read-only order status lookup.
 *
 * Scoped BOTH to $businessId AND strictly restricted to either:
 *   1. An exact invoice_no belonging to $businessId (if verified against phone when
 *      a different phone is on the conversation, or explicitly matched by exact invoice_no), OR
 *   2. The current conversation's verified customer_phone.
 *
 * A customer in conversation A can NEVER query orders using another customer's phone.
 */
class LookupOrderStatusTool implements AiTool
{
    public function name(): string
    {
        return 'LookupOrderStatusTool';
    }

    public function description(): string
    {
        return 'Look up order status scoped strictly to this business and the current customer verified phone or exact invoice number.';
    }

    public function validateArgs(array $args): array
    {
        $hasInvoice = isset($args['invoice_no']) && trim((string) $args['invoice_no']) !== '';
        $hasConv = isset($args['conversation_id']) && is_numeric($args['conversation_id']) && (int) $args['conversation_id'] > 0;
        $hasPhone = isset($args['verified_phone']) && trim((string) $args['verified_phone']) !== '';

        if (! $hasInvoice && ! $hasConv && ! $hasPhone) {
            return ['Must supply invoice_no, conversation_id, or verified_phone'];
        }

        return [];
    }

    public function execute(int $businessId, array $args): array
    {
        $invoiceNo = trim((string) ($args['invoice_no'] ?? ''));
        $requestedPhone = PhoneNormalizer::normalize((string) ($args['phone'] ?? ''));

        $verifiedPhone = '';
        if (! empty($args['conversation_id'])) {
            $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
            if ($conv && ! empty($conv->customer_phone)) {
                $verifiedPhone = PhoneNormalizer::normalize((string) $conv->customer_phone);
            }
        }
        if ($verifiedPhone === '' && ! empty($args['verified_phone'])) {
            $verifiedPhone = PhoneNormalizer::normalize((string) $args['verified_phone']);
        }

        // Privacy rule: if caller passed an arbitrary `phone` that differs from the
        // conversation's verified phone, refuse to look up another customer's orders!
        if ($requestedPhone !== '' && $verifiedPhone !== '' && $requestedPhone !== $verifiedPhone) {
            return [
                'allowed' => false,
                'reason' => 'phone_mismatch_privacy_blocked',
                'orders' => [],
            ];
        }

        // If no verified phone AND no exact invoice_no, refuse broad lookups.
        if ($invoiceNo === '' && $verifiedPhone === '') {
            return [
                'allowed' => false,
                'reason' => 'verification_required',
                'orders' => [],
            ];
        }

        $query = Order::where('business_id', $businessId);

        if ($invoiceNo !== '') {
            $query->where('invoice_no', $invoiceNo);
        } else {
            $query->where('customer_phone', $verifiedPhone);
        }

        $rows = $query->with('items')->latest('id')->take(3)->get([
            'id', 'business_id', 'invoice_no', 'status', 'processing_status',
            'subtotal', 'discount', 'delivery_charge', 'grand_total', 'advance',
            'delivery_method', 'consignment_id', 'tracking_id', 'booking_status',
            'customer_phone', 'customer_address', 'delivery_note',
            'created_at', 'shipped_at', 'delivered_at',
        ]);

        // Extra defense-in-depth: if lookup was by invoice_no AND we have a verified phone
        // on the conversation, ensure the order belongs to the same customer phone.
        $filtered = $rows->filter(function (Order $o) use ($businessId, $verifiedPhone, $invoiceNo) {
            if ((int) $o->business_id !== $businessId) {
                return false;
            }
            if ($invoiceNo !== '' && $verifiedPhone !== '') {
                $orderPhone = PhoneNormalizer::normalize((string) ($o->customer_phone ?? ''));
                if ($orderPhone !== '' && $orderPhone !== $verifiedPhone) {
                    return false;
                }
            }

            return true;
        });

        $orders = $filtered->map(fn (Order $o) => [
            'invoice_no' => (string) $o->invoice_no,
            'status' => (string) $o->status,
            'processing_status' => $o->processing_status,
            'subtotal' => (float) $o->subtotal,
            'discount' => (float) $o->discount,
            'delivery_charge' => (float) $o->delivery_charge,
            'grand_total' => (float) $o->grand_total,
            'due_amount' => $o->codAmount(),
            'customer_address' => $o->customer_address,
            'delivery_note' => $o->delivery_note,
            'delivery_method' => $o->delivery_method,
            'tracking_id' => $o->tracking_id ?: $o->consignment_id,
            'modifiable_before_courier' => in_array($o->status, ['Pending', 'Processing'], true)
                && empty($o->consignment_id)
                && empty($o->tracking_id)
                && $o->booking_status !== 'booked'
                && $o->shipped_at === null,
            'items' => $o->items->map(fn ($it) => [
                'product_id' => $it->product_id ? (int) $it->product_id : null,
                'name' => (string) $it->name,
                'variant' => $it->variant_name,
                'qty' => (int) $it->qty,
                'unit_price' => (float) $it->price,
                'line_subtotal' => round((float) $it->price * (int) $it->qty, 2),
            ])->values()->all(),
            'created_at' => $o->created_at?->toDateString(),
            'shipped_at' => $o->shipped_at?->toDateString(),
            'delivered_at' => $o->delivered_at?->toDateString(),
        ])->values()->all();

        return [
            'allowed' => true,
            'count' => count($orders),
            'orders' => $orders,
        ];
    }
}
