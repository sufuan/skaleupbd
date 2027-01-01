<?php

namespace App\Services\Ai\Tools;

use App\Models\Conversation;
use App\Models\Order;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\SchemaGuard;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;

/**
 * Privacy-strict read-only order status & real courier tracking lookup.
 *
 * Scoped BOTH to $businessId AND strictly restricted to:
 *   1. Exact invoice_no(s) belonging to $businessId (cross-checked against verified phone when known), OR
 *   2. The current conversation's verified customer_phone (matching all BD phone format variants + alt_phone), OR
 *   3. The current conversation's linked customer_id / state_data.ai_last_order.order_id.
 *
 * Always exposes real courier fields (`courier_name`, `courier_status`, `booking_status`,
 * `consignment_id`, `tracking_id`, `handed_to_courier`, `status_summary_bn`, `order_date_bn`,
 * `estimated_delivery_window`) so AI NEVER contradicts the database or falsely claims
 * "আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি" when a parcel IS booked/in courier!
 */
class LookupOrderStatusTool implements AiTool
{
    public function name(): string
    {
        return 'LookupOrderStatusTool';
    }

    public function description(): string
    {
        return 'Look up order history, delivery estimate, and authoritative courier status scoped strictly to this business and the current customer.';
    }

    public function validateArgs(array $args): array
    {
        $hasInvoice = (isset($args['invoice_no']) && trim((string) $args['invoice_no']) !== '')
            || (! empty($args['invoice_nos']) && is_array($args['invoice_nos']));
        $hasConv = isset($args['conversation_id']) && is_numeric($args['conversation_id']) && (int) $args['conversation_id'] > 0;
        $hasPhone = isset($args['verified_phone']) && trim((string) $args['verified_phone']) !== '';

        if (! $hasInvoice && ! $hasConv && ! $hasPhone) {
            return ['Must supply invoice_no, invoice_nos, conversation_id, or verified_phone'];
        }

        return [];
    }

    public function execute(int $businessId, array $args): array
    {
        $invoiceNo = trim((string) ($args['invoice_no'] ?? ''));
        $invoiceNos = array_values(array_filter(array_map(
            fn ($v) => trim((string) $v),
            is_array($args['invoice_nos'] ?? null) ? $args['invoice_nos'] : []
        )));
        if ($invoiceNo !== '' && ! in_array($invoiceNo, $invoiceNos, true)) {
            $invoiceNos[] = $invoiceNo;
        }
        $requestedPhone = PhoneNormalizer::normalize((string) ($args['phone'] ?? ''));

        $verifiedPhone = '';
        $convCustomerId = null;
        $lastOrderId = null;
        if (! empty($args['conversation_id'])) {
            $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
            if ($conv) {
                $state = (array) ($conv->state_data ?? []);
                $rawPhone = trim((string) ($conv->customer_phone ?: ($state['parsed_customer']['phone'] ?? '')));
                if ($rawPhone !== '') {
                    $verifiedPhone = PhoneNormalizer::normalize($rawPhone);
                }
                if (SchemaGuard::hasColumn('conversations', 'customer_id') && ! empty($conv->customer_id)) {
                    $convCustomerId = (int) $conv->customer_id;
                }
                if (! empty($state['ai_last_order']['order_id'])) {
                    $lastOrderId = (int) $state['ai_last_order']['order_id'];
                }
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

        // If no verified phone, no invoice, no customer_id, and no lastOrderId, refuse broad lookups.
        if ($invoiceNos === [] && $verifiedPhone === '' && $convCustomerId === null && $lastOrderId === null) {
            return [
                'allowed' => false,
                'reason' => 'verification_required',
                'orders' => [],
            ];
        }

        $query = Order::where('business_id', $businessId);

        if ($invoiceNos !== []) {
            $query->whereIn('invoice_no', array_slice($invoiceNos, 0, 10));
        } elseif ($verifiedPhone !== '') {
            $variants = PhoneNormalizer::variants($verifiedPhone);
            $hasAltPhone = SchemaGuard::hasColumn('orders', 'alt_phone');
            $query->where(function ($q) use ($variants, $hasAltPhone, $convCustomerId, $lastOrderId) {
                $q->whereIn('customer_phone', $variants);
                if ($hasAltPhone) {
                    $q->orWhereIn('alt_phone', $variants);
                }
                if ($convCustomerId !== null) {
                    $q->orWhere('customer_id', $convCustomerId);
                }
                if ($lastOrderId !== null) {
                    $q->orWhere('id', $lastOrderId);
                }
            });
        } elseif ($convCustomerId !== null) {
            $query->where(function ($q) use ($convCustomerId, $lastOrderId) {
                $q->where('customer_id', $convCustomerId);
                if ($lastOrderId !== null) {
                    $q->orWhere('id', $lastOrderId);
                }
            });
        } else {
            $query->where('id', $lastOrderId);
        }

        $selectCols = [
            'id', 'business_id', 'invoice_no', 'status', 'processing_status',
            'subtotal', 'discount', 'delivery_charge', 'grand_total', 'advance',
            'delivery_method', 'consignment_id', 'tracking_id', 'booking_status',
            'customer_name', 'customer_phone', 'customer_address', 'delivery_note',
            'created_at', 'shipped_at', 'delivered_at',
        ];
        foreach (['courier_method_id', 'courier_status', 'courier_checked_at', 'returned_at'] as $optCol) {
            if (SchemaGuard::hasColumn('orders', $optCol)) {
                $selectCols[] = $optCol;
            }
        }

        $with = ['items'];
        if (method_exists(Order::class, 'courierMethod') && in_array('courier_method_id', $selectCols, true)) {
            $with[] = 'courierMethod:id,name,courier_type';
        }

        $rows = $query->with($with)->latest('id')->take(5)->get($selectCols);

        // Extra defense-in-depth: if lookup was by invoice_no AND we have a verified phone
        // on the conversation, ensure the order belongs to the same customer phone.
        $filtered = $rows->filter(function (Order $o) use ($businessId, $verifiedPhone, $invoiceNos) {
            if ((int) $o->business_id !== $businessId) {
                return false;
            }
            if ($invoiceNos !== [] && $verifiedPhone !== '') {
                $orderPhone = PhoneNormalizer::normalize((string) ($o->customer_phone ?? ''));
                if ($orderPhone !== '' && $orderPhone !== $verifiedPhone) {
                    return false;
                }
            }

            return true;
        });

        // Resolve seller-specific delivery timeline (fallback to standard 3-5 days)
        $training = (array) app(SettingsService::class)->bizGet($businessId, "ai.{$businessId}.training", 'ai.training', []);
        $estWindow = trim((string) ($training['delivery_time'] ?? $training['delivery_days'] ?? ''));
        if ($estWindow === '') {
            $estWindow = '৩–৫ দিন';
        }

        $orders = $filtered->map(function (Order $o) use ($estWindow) {
            $sub = (float) $o->subtotal;
            $disc = (float) $o->discount;
            $netItemsTotal = max(0.0, round($sub - $disc, 2));
            $courierName = trim((string) ($o->courierMethod?->name ?? $o->delivery_method ?? ''));
            $courierStatus = trim((string) ($o->courier_status ?? ''));
            $bookingStatus = trim((string) ($o->booking_status ?? ''));
            $consignmentId = trim((string) ($o->consignment_id ?? ''));
            $trackingId = trim((string) ($o->tracking_id ?? ''));
            $trackingCode = $trackingId !== '' ? $trackingId : ($consignmentId !== '' ? $consignmentId : null);

            $handedToCourier = in_array((string) $o->status, ['Shipped', 'In Transit', 'Out for Delivery', 'Delivered', 'Returned'], true)
                || $consignmentId !== ''
                || $trackingId !== ''
                || in_array($bookingStatus, ['booked', 'sending', 'queued'], true)
                || $courierStatus !== ''
                || $o->shipped_at !== null;

            $modifiableBeforeCourier = in_array((string) $o->status, ['Pending', 'Processing', 'Ready to Ship'], true)
                && ! $handedToCourier;

            $statusSummaryBn = $this->buildBengaliStatusSummary(
                (string) $o->status,
                $courierName,
                $courierStatus,
                $bookingStatus,
                $trackingCode,
                $handedToCourier,
            );

            return [
                'order_id' => (int) $o->id,
                'invoice_no' => (string) $o->invoice_no,
                'status' => (string) $o->status,
                'processing_status' => $o->processing_status,
                'courier_name' => $courierName !== '' ? $courierName : null,
                'courier_status' => $courierStatus !== '' ? $courierStatus : null,
                'booking_status' => $bookingStatus !== '' ? $bookingStatus : null,
                'consignment_id' => $consignmentId !== '' ? $consignmentId : null,
                'tracking_id' => $trackingCode,
                'handed_to_courier' => $handedToCourier,
                'status_summary_bn' => $statusSummaryBn,
                'estimated_delivery_window' => $estWindow,
                'order_date_bn' => $this->formatBengaliDate($o->created_at),
                'subtotal' => $sub,
                'discount' => $disc,
                'net_items_total' => $netItemsTotal,
                'delivery_charge' => (float) $o->delivery_charge,
                'grand_total' => (float) $o->grand_total,
                'due_amount' => $o->codAmount(),
                'customer_name' => (string) ($o->customer_name ?? ''),
                'customer_phone' => (string) ($o->customer_phone ?? ''),
                'customer_address' => (string) ($o->customer_address ?? ''),
                'delivery_note' => $o->delivery_note,
                'delivery_method' => $o->delivery_method,
                'modifiable_before_courier' => $modifiableBeforeCourier,
                'items' => $o->items->map(function ($it) use ($sub, $disc) {
                    $qty = max(1, (int) $it->qty);
                    $unit = (float) $it->price;
                    $lineSub = round($unit * $qty, 2);
                    $effUnit = ($disc > 0 && $sub > 0)
                        ? round(max(0.0, $unit - (($disc * ($lineSub / $sub)) / $qty)), 2)
                        : $unit;

                    return [
                        'product_id' => $it->product_id ? (int) $it->product_id : null,
                        'name' => (string) $it->name,
                        'variant' => $it->variant_name,
                        'qty' => $qty,
                        'unit_price' => $unit,
                        'effective_unit_price' => $effUnit,
                        'line_subtotal' => $lineSub,
                        'line_net' => round($effUnit * $qty, 2),
                    ];
                })->values()->all(),
                'created_at' => $o->created_at?->toDateString(),
                'shipped_at' => $o->shipped_at?->toDateString(),
                'delivered_at' => $o->delivered_at?->toDateString(),
                'returned_at' => $o->returned_at?->toDateString(),
                'courier_checked_at' => $o->courier_checked_at?->toDateTimeString(),
            ];
        })->values()->all();

        return [
            'allowed' => true,
            'count' => count($orders),
            'orders' => $orders,
        ];
    }

    private function buildBengaliStatusSummary(
        string $status,
        string $courierName,
        string $courierStatus,
        string $bookingStatus,
        ?string $trackingCode,
        bool $handedToCourier,
    ): string {
        $courierLabel = $courierName !== '' ? "{$courierName} কুরিয়ারে" : 'কুরিয়ারে';
        $trackPart = $trackingCode ? " (ট্র্যাকিং/কনসাইনমেন্ট: {$trackingCode})" : '';

        if ($status === 'Delivered' || strcasecmp($courierStatus, 'delivered') === 0) {
            return "অর্ডারটি সফলভাবে ডেলিভারি সম্পন্ন হয়েছে{$trackPart}।";
        }
        if ($status === 'Cancelled') {
            return 'অর্ডারটি বাতিল (Cancelled) অবস্থায় রয়েছে।';
        }
        if ($status === 'Returned' || stripos($courierStatus, 'return') !== false) {
            return "অর্ডারটি রিটার্ন প্রক্রিয়ায় রয়েছে{$trackPart}।";
        }
        if ($handedToCourier) {
            $cStat = $courierStatus !== '' ? " — কুরিয়ারের বর্তমান অবস্থা: {$courierStatus}" : '';

            return "অর্ডারটি ইতিমধ্যে {$courierLabel} হস্তান্তর/বুকিং করা হয়েছে{$trackPart}{$cStat}।";
        }
        if ($status === 'Processing' || $status === 'Ready to Ship') {
            return 'অর্ডারটি কনফার্ম হয়ে বর্তমানে প্যাকিং ও প্রসেসিং পর্যায়ে রয়েছে।';
        }

        return 'অর্ডারটি বর্তমানে পেন্ডিং (Pending) অবস্থায় রয়েছে।';
    }

    private function formatBengaliDate(?\Carbon\CarbonInterface $dt): ?string
    {
        if (! $dt) {
            return null;
        }
        $months = [
            1 => 'জানুয়ারি', 2 => 'ফেব্রুয়ারি', 3 => 'মার্চ', 4 => 'এপ্রিল',
            5 => 'মে', 6 => 'জুন', 7 => 'জুলাই', 8 => 'আগস্ট',
            9 => 'সেপ্টেম্বর', 10 => 'অক্টোবর', 11 => 'নভেম্বর', 12 => 'ডিসেম্বর',
        ];
        $day = strtr((string) $dt->day, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
        $month = $months[(int) $dt->month] ?? $dt->format('M');

        return "{$day} {$month}";
    }
}
