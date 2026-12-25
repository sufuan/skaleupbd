<?php

namespace App\Services\Sms;

use App\Models\Order;
use App\Models\SmsAttribution;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Services\FinanceService;
use App\Services\PhoneNormalizer;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Honest Marketing SMS Attribution Engine (Marketing M12 Step 2).
 *
 * Strict rules:
 * 1. Exactly ONE attribution row per order (sms_attributions.order_id unique).
 * 2. Coupon priority: matching campaign coupon beats last-touch, even from a different phone number.
 * 3. Last-touch within editable window (default 7 days), matching BOTH 01 and 880 phone formats.
 * 4. Transactional SMS (thankyou, shipped, delivered, advance, test) NEVER receive credit.
 * 5. Only Delivered orders count in headline Delivered Sales & Orders; Pending/Processing/Shipped
 *    and Cancelled/Returned are tracked separately so sales are never inflated.
 * 6. If any item in a Delivered order lacks unit cost data (<= 0), profit is NOT guessed:
 *    has_complete_cost = false, profit = null, and the report shows "SMS খরচ বাদে বিক্রি".
 * 7. Changing the attribution window recomputes persisted sms_attributions rows immediately.
 */
class SmsAttributionService
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly SmsControlGroupService $control,
    ) {}

    public function windowDays(int $biz): int
    {
        return max(1, min(90, (int) $this->sms->setting($biz, 'attribution_days', 7)));
    }

    /** Compute and persist attribution for a single order (idempotent). */
    public function recomputeOrder(Order $order, ?int $windowOverride = null): ?SmsAttribution
    {
        if (! Schema::hasTable('sms_attributions')) {
            return null;
        }

        $biz = (int) $order->business_id;
        $window = $windowOverride ?? $this->windowDays($biz);
        $match = $this->matchOrder($order, $window);

        if ($match === null) {
            SmsAttribution::where('order_id', $order->id)->delete();

            return null;
        }

        $metrics = $this->orderFinancials($order);

        return SmsAttribution::updateOrCreate(
            ['order_id' => $order->id],
            [
                'business_id' => $biz,
                'outbox_id' => $match['outbox_id'],
                'sms_log_id' => $match['sms_log_id'],
                'campaign_id' => $match['campaign_id'],
                'flow_key' => $match['flow_key'],
                'source_type' => $match['source_type'],
                'source_key' => $match['source_key'],
                'source_label' => mb_substr($match['source_label'], 0, 120),
                'rule' => $match['rule'],
                'coupon_code' => $match['coupon_code'],
                'order_status' => (string) $order->status,
                'order_total_paisa' => $metrics['order_total_paisa'],
                'delivered_sales_paisa' => $metrics['delivered_sales_paisa'],
                'profit_paisa' => $metrics['profit_paisa'],
                'has_complete_cost' => $metrics['has_complete_cost'],
                'window_days' => $window,
                'attributed_at' => $order->created_at ?? now(),
            ],
        );
    }

    /** Recompute attribution across a shop's orders (e.g. when window_days changes). */
    public function recomputeBusiness(int $biz, ?Carbon $from = null, ?Carbon $to = null): int
    {
        if (! Schema::hasTable('sms_attributions')) {
            return 0;
        }

        $window = $this->windowDays($biz);
        $q = Order::where('business_id', $biz)->with('items.product');
        if ($from) {
            $q->where('created_at', '>=', $from);
        }
        if ($to) {
            $q->where('created_at', '<=', $to);
        }

        $count = 0;
        foreach ($q->orderBy('id')->cursor() as $order) {
            if ($this->recomputeOrder($order, $window)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Match an order against coupon campaigns first, then last-touch marketing SMS.
     *
     * @return array<string, mixed>|null
     */
    private function matchOrder(Order $order, int $window): ?array
    {
        $biz = (int) $order->business_id;
        $orderTime = $order->created_at ? Carbon::parse($order->created_at) : Carbon::now();

        // Priority 1: Coupon match beats last-touch, even from another phone number!
        $coupon = trim((string) ($order->coupon_code ?? ''));
        if ($coupon !== '') {
            $campaign = SmsCampaign::where('business_id', $biz)
                ->whereNotNull('coupon')
                ->whereRaw('LOWER(coupon) = ?', [mb_strtolower($coupon)])
                ->where('created_at', '<=', $orderTime)
                ->where('created_at', '>=', $orderTime->copy()->subDays(max($window, 90)))
                ->latest('created_at')
                ->first();

            if ($campaign) {
                return [
                    'outbox_id' => null,
                    'sms_log_id' => null,
                    'campaign_id' => $campaign->id,
                    'flow_key' => null,
                    'source_type' => 'campaign',
                    'source_key' => (string) $campaign->id,
                    'source_label' => $campaign->name,
                    'rule' => 'coupon',
                    'coupon_code' => $campaign->coupon,
                ];
            }
        }

        // Priority 2: Last-touch marketing SMS within window (dual phone format)
        $variants = PhoneNormalizer::variants((string) $order->customer_phone);
        if ($variants === []) {
            return null;
        }
        $windowStart = $orderTime->copy()->subDays($window);
        $marketingKeys = SmsService::MARKETING_FLOWS;

        $bestOutbox = null;
        if (Schema::hasTable('sms_outbox')) {
            $bestOutbox = SmsOutbox::where('business_id', $biz)
                ->where('status', 'sent')
                ->whereIn('phone', $variants)
                ->where(function ($q) use ($marketingKeys) {
                    $q->where('source_type', 'campaign')
                        ->orWhere(function ($q2) use ($marketingKeys) {
                            $q2->where('source_type', 'automation')->whereIn('flow_key', $marketingKeys);
                        });
                })
                ->whereRaw('COALESCE(sent_at, created_at) < ?', [$orderTime])
                ->whereRaw('COALESCE(sent_at, created_at) >= ?', [$windowStart])
                ->orderByRaw('COALESCE(sent_at, created_at) DESC')
                ->first();
        }

        $bestLog = SmsLog::where('business_id', $biz)
            ->where('status', 'sent')
            ->whereIn('phone', $variants)
            ->where(function ($q) use ($marketingKeys) {
                $q->where('source_type', 'campaign')
                    ->orWhere(function ($q2) use ($marketingKeys) {
                        $q2->where('source_type', 'automation')->whereIn('source_key', $marketingKeys);
                    });
            })
            ->where('created_at', '<', $orderTime)
            ->where('created_at', '>=', $windowStart)
            ->latest('created_at')
            ->first();

        $outboxTime = $bestOutbox ? Carbon::parse($bestOutbox->sent_at ?? $bestOutbox->created_at) : null;
        $logTime = $bestLog ? Carbon::parse($bestLog->created_at) : null;

        if ($bestOutbox && (! $logTime || $outboxTime->gte($logTime))) {
            $srcKey = $bestOutbox->campaign_id ? (string) $bestOutbox->campaign_id : (string) $bestOutbox->flow_key;

            return [
                'outbox_id' => $bestOutbox->id,
                'sms_log_id' => null,
                'campaign_id' => $bestOutbox->campaign_id,
                'flow_key' => $bestOutbox->flow_key,
                'source_type' => (string) $bestOutbox->source_type,
                'source_key' => $srcKey,
                'source_label' => (string) ($bestOutbox->source_label ?: $srcKey),
                'rule' => 'last_touch',
                'coupon_code' => null,
            ];
        }

        if ($bestLog) {
            $campaignId = $bestLog->source_type === 'campaign' && is_numeric($bestLog->source_key)
                ? (int) $bestLog->source_key
                : null;
            $flowKey = $bestLog->source_type === 'automation' ? (string) $bestLog->source_key : null;

            return [
                'outbox_id' => null,
                'sms_log_id' => $bestLog->id,
                'campaign_id' => $campaignId,
                'flow_key' => $flowKey,
                'source_type' => (string) $bestLog->source_type,
                'source_key' => (string) $bestLog->source_key,
                'source_label' => (string) ($bestLog->source_label ?: $bestLog->source_key),
                'rule' => 'last_touch',
                'coupon_code' => null,
            ];
        }

        return null;
    }

    /**
     * @return array{order_total_paisa: int, delivered_sales_paisa: int, profit_paisa: ?int, has_complete_cost: bool}
     */
    private function orderFinancials(Order $order): array
    {
        $totalPaisa = (int) round((float) $order->grand_total * 100);
        if ($order->status !== 'Delivered') {
            return [
                'order_total_paisa' => $totalPaisa,
                'delivered_sales_paisa' => 0,
                'profit_paisa' => 0,
                'has_complete_cost' => false,
            ];
        }

        $order->loadMissing('items.product');
        $fin = app(FinanceService::class);
        $hasAllCosts = $order->items->isNotEmpty();
        $itemCost = 0.0;
        foreach ($order->items as $item) {
            $unitCost = (float) $fin->itemUnitCost($item);
            if ($unitCost <= 0) {
                $hasAllCosts = false;
            }
            $itemCost += $unitCost * (int) $item->qty;
        }

        if (! $hasAllCosts) {
            return [
                'order_total_paisa' => $totalPaisa,
                'delivered_sales_paisa' => $totalPaisa,
                'profit_paisa' => null,
                'has_complete_cost' => false,
            ];
        }

        $delivery = (float) ($order->delivery_charge ?? 0);
        $profitBdt = (float) $order->grand_total - $itemCost - $delivery;

        return [
            'order_total_paisa' => $totalPaisa,
            'delivered_sales_paisa' => $totalPaisa,
            'profit_paisa' => (int) round($profitBdt * 100),
            'has_complete_cost' => true,
        ];
    }

    /**
     * Honest marketing report for orders placed in [$from, $to].
     * Ensures sms_outbox + legacy sms_logs are never double counted.
     */
    public function report(int $biz, Carbon $from, Carbon $to): array
    {
        $window = $this->windowDays($biz);
        $marketingKeys = SmsService::MARKETING_FLOWS;

        // Recompute any un-attributed orders in range cleanly so reports stay fresh
        $orders = Order::where('business_id', $biz)
            ->whereBetween('created_at', [$from, $to])
            ->with('items.product')
            ->get();
        foreach ($orders as $order) {
            $this->recomputeOrder($order, $window);
        }

        $sources = [];
        $ensure = function (string $type, string $key, string $label) use (&$sources) {
            $k = $type.':'.$key;
            if (! isset($sources[$k])) {
                $sources[$k] = [
                    'type' => $type,
                    'key' => $key,
                    'label' => $label,
                    'sent' => 0,
                    'orders' => 0, // Delivered orders only
                    'pending_orders' => 0,
                    'cancelled_returned_orders' => 0,
                    'coupon_orders' => 0,
                    'last_touch_orders' => 0,
                    'sales' => 0.0, // Delivered sales only
                    'sms_cost' => 0.0,
                    'sales_minus_sms' => 0.0,
                    'profit' => null, // null when cost incomplete
                    'has_complete_cost' => true,
                    '_profit_paisa' => 0,
                    '_delivered_paisa' => 0,
                    '_cost_paisa' => 0,
                    '_any_delivered' => false,
                    'control' => null,
                    'buyers' => [],
                    'audience_key' => null,
                    'send_url' => null,
                ];
            }

            return $k;
        };

        // Count sends & costs from sms_outbox first (deduplicated against mirrored sms_logs)
        $seenSendKeys = [];
        if (Schema::hasTable('sms_outbox')) {
            $outboxRows = SmsOutbox::where('business_id', $biz)
                ->where('status', 'sent')
                ->where(function ($q) use ($marketingKeys) {
                    $q->where('source_type', 'campaign')
                        ->orWhere(function ($q2) use ($marketingKeys) {
                            $q2->where('source_type', 'automation')->whereIn('flow_key', $marketingKeys);
                        });
                })
                ->whereBetween('created_at', [$from, $to])
                ->get();

            foreach ($outboxRows as $o) {
                $key = $o->campaign_id ? (string) $o->campaign_id : (string) $o->flow_key;
                $k = $ensure((string) $o->source_type, $key, (string) ($o->source_label ?: $key));
                $sources[$k]['sent']++;
                $sources[$k]['_cost_paisa'] += (int) $o->cost_paisa;
                $p880 = PhoneNormalizer::to880((string) $o->phone);
                $seenSendKeys["{$o->source_type}:{$key}:{$p880}:".md5((string) $o->final_text)] = true;
            }
        }

        // Add legacy sms_logs rows not already counted in sms_outbox
        $logRows = SmsLog::where('business_id', $biz)
            ->where('status', 'sent')
            ->where(function ($q) use ($marketingKeys) {
                $q->where('source_type', 'campaign')
                    ->orWhere(function ($q2) use ($marketingKeys) {
                        $q2->where('source_type', 'automation')->whereIn('source_key', $marketingKeys);
                    });
            })
            ->whereBetween('created_at', [$from, $to])
            ->get();

        foreach ($logRows as $l) {
            $p880 = PhoneNormalizer::to880((string) $l->phone);
            $sig = "{$l->source_type}:{$l->source_key}:{$p880}:".md5((string) $l->body);
            if (isset($seenSendKeys[$sig])) {
                continue;
            }
            $k = $ensure((string) $l->source_type, (string) $l->source_key, (string) ($l->source_label ?: $l->source_key));
            $sources[$k]['sent']++;
            $sources[$k]['_cost_paisa'] += (int) round((float) $l->cost * 100);
        }

        // Aggregate persisted attributions for orders in [$from, $to]
        if (Schema::hasTable('sms_attributions')) {
            $attrs = SmsAttribution::where('business_id', $biz)
                ->whereBetween('attributed_at', [$from, $to])
                ->with('order:id,invoice_no,customer_name,customer_phone,status,grand_total')
                ->get();

            foreach ($attrs as $a) {
                $k = $ensure((string) $a->source_type, (string) $a->source_key, (string) $a->source_label);
                if ($a->rule === 'coupon') {
                    $sources[$k]['coupon_orders']++;
                } else {
                    $sources[$k]['last_touch_orders']++;
                }

                if ($a->order && count($sources[$k]['buyers']) < 30) {
                    $sources[$k]['buyers'][] = [
                        'order_id' => (int) $a->order->id,
                        'invoice_no' => (string) $a->order->invoice_no,
                        'customer_name' => (string) ($a->order->customer_name ?: 'কাস্টমার'),
                        'phone' => PhoneNormalizer::to880((string) $a->order->customer_phone) ?: (string) $a->order->customer_phone,
                        'status' => (string) $a->order->status,
                        'total' => round((float) $a->order->grand_total, 2),
                        'rule' => (string) $a->rule,
                    ];
                }

                if ($a->order_status === 'Delivered') {
                    $sources[$k]['orders']++;
                    $sources[$k]['_delivered_paisa'] += (int) $a->delivered_sales_paisa;
                    $sources[$k]['_any_delivered'] = true;
                    if (! $a->has_complete_cost || $a->profit_paisa === null) {
                        $sources[$k]['has_complete_cost'] = false;
                    } else {
                        $sources[$k]['_profit_paisa'] += (int) $a->profit_paisa;
                    }
                } elseif (in_array($a->order_status, ['Cancelled', 'Returned'], true)) {
                    $sources[$k]['cancelled_returned_orders']++;
                } else {
                    $sources[$k]['pending_orders']++;
                }
            }
        }

        // Finalize money & attach control-group lift where enabled
        $campaignIds = [];
        foreach ($sources as $s) {
            if ($s['type'] === 'campaign' && is_numeric($s['key'])) {
                $campaignIds[] = (int) $s['key'];
            }
        }
        $campaigns = $campaignIds !== []
            ? SmsCampaign::where('business_id', $biz)->whereIn('id', $campaignIds)->get()->keyBy('id')
            : collect();

        foreach ($sources as &$s) {
            $salesBdt = round($s['_delivered_paisa'] / 100, 2);
            $costBdt = round($s['_cost_paisa'] / 100, 2);
            $s['sales'] = $salesBdt;
            $s['sms_cost'] = $costBdt;
            $s['sales_minus_sms'] = round($salesBdt - $costBdt, 2);

            if ($s['_any_delivered'] && $s['has_complete_cost']) {
                $s['profit'] = round(($s['_profit_paisa'] - $s['_cost_paisa']) / 100, 2);
            } elseif (! $s['_any_delivered']) {
                $s['profit'] = round(-$costBdt, 2);
                $s['has_complete_cost'] = true;
            } else {
                // Cost missing on at least one delivered order: never fake profit!
                $s['profit'] = null;
            }

            if ($s['type'] === 'campaign' && is_numeric($s['key'])) {
                $c = $campaigns->get((int) $s['key']);
                if ($c) {
                    $s['audience_key'] = (string) ($c->audience_key ?? '');
                    $s['send_url'] = $c->audience_key ? '/marketing/sms?audience='.urlencode((string) $c->audience_key) : '/marketing/sms';
                    if ($c->control_enabled) {
                        $s['control'] = $this->control->stats($c, $s['sent'], $s['orders'], $s['_delivered_paisa']);
                    }
                }
            } else {
                $audMap = [
                    'winback' => 'dormant_60d',
                    'post_return' => 'returned_before',
                    'reminder' => 'unconfirmed_today',
                ];
                $mapped = $audMap[$s['key']] ?? null;
                $s['audience_key'] = $mapped;
                $s['send_url'] = $mapped ? '/marketing/sms?audience='.$mapped : '/marketing/sms';
            }

            unset($s['_profit_paisa'], $s['_delivered_paisa'], $s['_cost_paisa'], $s['_any_delivered']);
        }

        return array_values($sources);
    }
}
