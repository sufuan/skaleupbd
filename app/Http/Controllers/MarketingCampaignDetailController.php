<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Order;
use App\Models\SmsAttribution;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Models\SmsPurchaseReason;
use App\Services\PhoneNormalizer;
use App\Services\Sms\SmsAttributionService;
use App\Services\Sms\SmsControlGroupService;
use App\Services\Sms\SmsOutboxEngine;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * Campaign Detail: "কে কিনল, কে কিনল না" (Marketing M12 Step 3).
 *
 * Strictly partitions EVERY sent recipient into 5 mutually exclusive buckets
 * whose counts SUM EXACTLY TO `sent`:
 *   bought + bought_other + pending + cancel_return + not_bought === sent
 *
 * Failed and skipped rows are kept separate so delivery gaps never hide inside
 * "not bought". Follow-up re-checks purchases right before queueing so anyone
 * who bought after opening the page is automatically excluded.
 */
class MarketingCampaignDetailController extends Controller
{
    public function __construct(
        private readonly SmsAttributionService $attr,
        private readonly SmsControlGroupService $control,
        private readonly SmsOutboxEngine $engine,
    ) {}

    private function biz(Request $request): int
    {
        return ShopContext::id($request);
    }

    public function show(Request $request, SmsCampaign $campaign): InertiaResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $campaign->business_id === $biz, 403);

        $data = $this->buildBreakdown($biz, $campaign);

        return Inertia::render('Marketing/CampaignShow', $data);
    }

    /**
     * Build the mathematically exact mutually exclusive recipient breakdown.
     *
     * @return array<string, mixed>
     */
    public function buildBreakdown(int $biz, SmsCampaign $campaign): array
    {
        $window = $this->attr->windowDays($biz);
        $start = $campaign->started_at ?? $campaign->created_at ?? Carbon::now();
        $end = $start->copy()->addDays($window);

        // Collect all outbox rows for this campaign (dedup by canonical 8801... phone)
        $sentByPhone = [];
        $failedRows = [];
        $skippedRows = [];

        if (Schema::hasTable('sms_outbox')) {
            $outboxRows = SmsOutbox::where('business_id', $biz)
                ->where('campaign_id', $campaign->id)
                ->orderBy('id')
                ->get();

            foreach ($outboxRows as $o) {
                $p880 = PhoneNormalizer::to880((string) $o->phone) ?: (string) $o->phone;
                $entry = [
                    'phone' => $p880,
                    'customer_id' => $o->customer_id,
                    'status' => $o->status,
                    'skip_reason' => $o->skip_reason,
                    'error' => $o->error_code,
                    'parts' => (int) $o->parts,
                    'cost_paisa' => (int) $o->cost_paisa,
                    'delivery_status' => $o->delivery_status,
                    'sent_at' => $o->sent_at ? DhakaTime::fmt($o->sent_at, 'd M, h:i A') : null,
                ];
                if ($o->status === 'sent' || $o->status === 'unknown') {
                    if ($o->status === 'sent') {
                        $sentByPhone[$p880] = $entry;
                    } else {
                        $failedRows[] = $entry;
                    }
                } elseif ($o->status === 'failed') {
                    $failedRows[] = $entry;
                } elseif (in_array($o->status, ['skipped', 'cancelled'], true)) {
                    $skippedRows[] = $entry;
                }
            }
        }

        // Legacy sms_logs fallback for campaigns sent before sms_outbox existed
        if ($sentByPhone === [] && $failedRows === [] && $skippedRows === []) {
            $logs = SmsLog::where('business_id', $biz)
                ->where('source_type', 'campaign')
                ->where('source_key', (string) $campaign->id)
                ->orderBy('id')
                ->get();
            foreach ($logs as $l) {
                $p880 = PhoneNormalizer::to880((string) $l->phone) ?: (string) $l->phone;
                $entry = [
                    'phone' => $p880,
                    'customer_id' => $l->customer_id,
                    'status' => $l->status,
                    'skip_reason' => match ($l->status) {
                        'skipped_dnd' => 'opt_out',
                        'skipped_cap' => 'cap',
                        default => null,
                    },
                    'error' => $l->error,
                    'parts' => (int) $l->parts,
                    'cost_paisa' => (int) round((float) $l->cost * 100),
                    'delivery_status' => $l->delivery_status,
                    'sent_at' => $l->created_at ? DhakaTime::fmt($l->created_at, 'd M, h:i A') : null,
                ];
                if ($l->status === 'sent') {
                    $sentByPhone[$p880] = $entry;
                } elseif ($l->status === 'failed') {
                    $failedRows[] = $entry;
                } else {
                    $skippedRows[] = $entry;
                }
            }
        }

        $allPhones = array_unique(array_merge(
            array_keys($sentByPhone),
            array_column($failedRows, 'phone'),
            array_column($skippedRows, 'phone'),
        ));
        $allVariants = [];
        foreach ($allPhones as $p) {
            foreach (PhoneNormalizer::variants($p) as $v) {
                $allVariants[] = $v;
            }
        }

        // Load customers & latest conversations for quick links
        $customersByPhone = [];
        if ($allVariants !== []) {
            $customers = Customer::where('business_id', $biz)
                ->whereIn('phone', array_unique($allVariants))
                ->get(['id', 'name', 'phone', 'loyalty_points']);
            foreach ($customers as $c) {
                $k = PhoneNormalizer::to880((string) $c->phone);
                if ($k !== '' && ! isset($customersByPhone[$k])) {
                    $customersByPhone[$k] = $c;
                }
            }
        }

        $convByCustomer = [];
        $custIds = array_values(array_unique(array_filter(array_map(fn ($c) => $c->id, $customersByPhone))));
        if ($custIds !== [] && Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'customer_id')) {
            $convs = Conversation::where('business_id', $biz)
                ->whereIn('customer_id', $custIds)
                ->latest('updated_at')
                ->get(['id', 'customer_id']);
            foreach ($convs as $cv) {
                if (! isset($convByCustomer[$cv->customer_id])) {
                    $convByCustomer[$cv->customer_id] = $cv->id;
                }
            }
        }

        // Refresh attribution for orders in [start, end] touching these customers
        $orders = $allVariants !== []
            ? Order::where('business_id', $biz)
                ->whereIn('customer_phone', array_unique($allVariants))
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->with('items.product')
                ->latest('created_at')
                ->get()
            : collect();

        foreach ($orders as $order) {
            $this->attr->recomputeOrder($order, $window);
        }

        // Also recompute any coupon-code orders placed from phones OUTSIDE the sent list
        if (! empty($campaign->coupon)) {
            $couponOrders = Order::where('business_id', $biz)
                ->whereNotNull('coupon_code')
                ->whereRaw('LOWER(coupon_code) = ?', [mb_strtolower((string) $campaign->coupon)])
                ->where('created_at', '>=', $start)
                ->where('created_at', '<=', $end)
                ->with('items.product')
                ->get();
            foreach ($couponOrders as $co) {
                $this->attr->recomputeOrder($co, $window);
            }
        }

        $attrsByOrder = Schema::hasTable('sms_attributions') && $orders->isNotEmpty()
            ? SmsAttribution::where('business_id', $biz)
                ->whereIn('order_id', $orders->pluck('id'))
                ->get()
                ->keyBy('order_id')
            : collect();

        // Also capture coupon orders placed from phones OUTSIDE the sent list
        $couponOrdersOutside = [];
        if (Schema::hasTable('sms_attributions')) {
            $outsideAttrs = SmsAttribution::where('business_id', $biz)
                ->where('campaign_id', $campaign->id)
                ->where('rule', 'coupon')
                ->with('order:id,invoice_no,customer_name,customer_phone,status,grand_total,created_at')
                ->get();
            foreach ($outsideAttrs as $oa) {
                if (! $oa->order) {
                    continue;
                }
                $p880 = PhoneNormalizer::to880((string) $oa->order->customer_phone);
                if (! isset($sentByPhone[$p880])) {
                    $couponOrdersOutside[] = [
                        'order_id' => $oa->order->id,
                        'invoice_no' => $oa->order->invoice_no,
                        'customer_name' => $oa->order->customer_name,
                        'phone' => $p880,
                        'status' => $oa->order->status,
                        'total' => round((float) $oa->order->grand_total, 2),
                    ];
                }
            }
        }

        // Index orders by canonical phone
        $ordersByPhone = [];
        foreach ($orders as $o) {
            $p880 = PhoneNormalizer::to880((string) $o->customer_phone);
            $ordersByPhone[$p880][] = [
                'order' => $o,
                'attr' => $attrsByOrder->get($o->id),
            ];
        }

        // Saved non-buyer reasons
        $reasonsByPhone = Schema::hasTable('sms_purchase_reasons')
            ? SmsPurchaseReason::where('business_id', $biz)
                ->where('campaign_id', $campaign->id)
                ->get()
                ->keyBy('phone')
            : collect();

        // Strictly partition every `sent` phone into ONE bucket (priority: bought > pending > bought_other > cancel_return > not_bought)
        $buckets = [
            'bought' => [],
            'bought_other' => [],
            'pending' => [],
            'cancel_return' => [],
            'not_bought' => [],
        ];
        $deliveredSalesPaisa = 0;

        foreach ($sentByPhone as $p880 => $entry) {
            $cust = $customersByPhone[$p880] ?? null;
            $phoneOrders = $ordersByPhone[$p880] ?? [];
            $reason = $reasonsByPhone->get($p880);

            $bucket = 'not_bought';
            $pickedOrder = null;
            $pickedRule = null;

            foreach ($phoneOrders as $po) {
                $o = $po['order'];
                $a = $po['attr'];
                if ($a && (int) $a->campaign_id === (int) $campaign->id && $o->status === 'Delivered') {
                    $bucket = 'bought';
                    $pickedOrder = $o;
                    $pickedRule = $a->rule;
                    $deliveredSalesPaisa += (int) round((float) $o->grand_total * 100);
                    break;
                }
            }

            if ($bucket === 'not_bought') {
                foreach ($phoneOrders as $po) {
                    $o = $po['order'];
                    $a = $po['attr'];
                    if ($a && (int) $a->campaign_id === (int) $campaign->id && ! in_array($o->status, ['Delivered', 'Cancelled', 'Returned'], true)) {
                        $bucket = 'pending';
                        $pickedOrder = $o;
                        $pickedRule = $a->rule;
                        break;
                    }
                }
            }

            if ($bucket === 'not_bought') {
                foreach ($phoneOrders as $po) {
                    $o = $po['order'];
                    $a = $po['attr'];
                    if ($a && (int) $a->campaign_id !== (int) $campaign->id && $o->status === 'Delivered') {
                        $bucket = 'bought_other';
                        $pickedOrder = $o;
                        $pickedRule = $a->rule;
                        break;
                    }
                }
            }

            if ($bucket === 'not_bought') {
                foreach ($phoneOrders as $po) {
                    $o = $po['order'];
                    $a = $po['attr'];
                    if ($a && (int) $a->campaign_id === (int) $campaign->id && in_array($o->status, ['Cancelled', 'Returned'], true)) {
                        $bucket = 'cancel_return';
                        $pickedOrder = $o;
                        $pickedRule = $a->rule;
                        break;
                    }
                }
            }

            $buckets[$bucket][] = [
                'phone' => $p880,
                'customer_id' => $cust?->id ?? $entry['customer_id'],
                'name' => $cust?->name ?: ($pickedOrder?->customer_name ?: 'Customer'),
                'conversation_id' => $cust ? ($convByCustomer[$cust->id] ?? null) : null,
                'sent_at' => $entry['sent_at'],
                'delivery_status' => $entry['delivery_status'],
                'order_id' => $pickedOrder?->id,
                'invoice_no' => $pickedOrder?->invoice_no,
                'order_status' => $pickedOrder?->status,
                'order_total' => $pickedOrder ? round((float) $pickedOrder->grand_total, 2) : null,
                'rule' => $pickedRule,
                'reason_code' => $reason?->reason_code,
                'reason_label' => $reason ? (SmsPurchaseReason::REASONS[$reason->reason_code] ?? $reason->reason_code) : null,
                'reason_note' => $reason?->note,
                'ai_suggested' => (bool) ($reason?->ai_suggested ?? false),
            ];
        }

        // Enrich failed & skipped rows with customer names
        $enrich = fn (array $rows) => array_map(function ($r) use ($customersByPhone) {
            $cust = $customersByPhone[$r['phone']] ?? null;

            return array_merge($r, [
                'customer_id' => $cust?->id ?? $r['customer_id'],
                'name' => $cust?->name ?: 'Customer',
            ]);
        }, $rows);

        $sentCount = count($sentByPhone);
        $controlStats = $this->control->stats(
            $campaign,
            $sentCount,
            count($buckets['bought']),
            $deliveredSalesPaisa,
        );

        return [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'audience_label' => $campaign->audience_label,
                'message' => $campaign->message,
                'coupon' => $campaign->coupon,
                'mode' => $campaign->mode ?? 'own',
                'status' => $campaign->status,
                'total_cost' => (float) $campaign->total_cost,
                'date' => DhakaTime::fmt($campaign->created_at, 'd M Y, h:i A'),
                'window_days' => $window,
            ],
            'summary' => [
                'sent' => $sentCount,
                'bought' => count($buckets['bought']),
                'bought_other' => count($buckets['bought_other']),
                'pending' => count($buckets['pending']),
                'cancel_return' => count($buckets['cancel_return']),
                'not_bought' => count($buckets['not_bought']),
                'failed' => count($failedRows),
                'skipped' => count($skippedRows),
                'delivered_sales' => round($deliveredSalesPaisa / 100, 2),
                'sum_matches_sent' => (count($buckets['bought']) + count($buckets['bought_other']) + count($buckets['pending']) + count($buckets['cancel_return']) + count($buckets['not_bought'])) === $sentCount,
            ],
            'buckets' => $buckets,
            'failed_rows' => $enrich($failedRows),
            'skipped_rows' => $enrich($skippedRows),
            'coupon_outside' => $couponOrdersOutside,
            'control' => $controlStats,
            'reasons' => SmsPurchaseReason::REASONS,
        ];
    }

    public function saveReason(Request $request, SmsCampaign $campaign): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $campaign->business_id === $biz, 403);

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'reason_code' => ['required', 'string', 'in:'.implode(',', array_keys(SmsPurchaseReason::REASONS))],
            'note' => ['nullable', 'string', 'max:300'],
            'ai_suggested' => ['nullable', 'boolean'],
        ]);

        $phone880 = PhoneNormalizer::to880($data['phone']);
        $cust = Customer::where('business_id', $biz)->whereIn('phone', PhoneNormalizer::variants($phone880))->first();

        SmsPurchaseReason::updateOrCreate(
            ['campaign_id' => $campaign->id, 'phone' => $phone880],
            [
                'business_id' => $biz,
                'customer_id' => $cust?->id,
                'reason_code' => $data['reason_code'],
                'note' => $data['note'] ?? null,
                'ai_suggested' => (bool) ($data['ai_suggested'] ?? false),
                'recorded_by' => $request->user()?->id,
            ],
        );

        return back()->with('success', __('Reason saved'));
    }

    /** Evidence-based reason suggestion from customer chat / order history (never invents facts). */
    public function suggestReason(Request $request, SmsCampaign $campaign): JsonResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $campaign->business_id === $biz, 403);

        $data = $request->validate(['phone' => ['required', 'string', 'max:30']]);
        $phone880 = PhoneNormalizer::to880($data['phone']);
        $variants = PhoneNormalizer::variants($phone880);
        $cust = Customer::where('business_id', $biz)->whereIn('phone', $variants)->first();

        $evidence = '';
        if ($cust && Schema::hasTable('conversations') && Schema::hasColumn('conversations', 'customer_id') && Schema::hasTable('chat_messages')) {
            $convIds = Conversation::where('business_id', $biz)->where('customer_id', $cust->id)->pluck('id');
            if ($convIds->isNotEmpty()) {
                $msgs = ChatMessage::whereIn('conversation_id', $convIds)
                    ->where('direction', 'in')
                    ->latest('id')
                    ->limit(8)
                    ->pluck('body')
                    ->implode(' ');
                $evidence = mb_strtolower($msgs);
            }
        }

        $code = 'other';
        $why = 'সাম্প্রতিক চ্যাটে নির্দিষ্ট কারণ পাওয়া যায়নি';
        if ($evidence !== '') {
            if (preg_match('/(dam beshi|দাম বেশি|expensive|koman|কমান|kom hobe)/u', $evidence)) {
                $code = 'price_high';
                $why = 'সাম্প্রতিক চ্যাটে দাম নিয়ে প্রশ্ন বা ছাড়ের অনুরোধ আছে';
            } elseif (preg_match('/(delivery|ডেলিভারি|charge|চার্জ|shipping)/u', $evidence)) {
                $code = 'delivery_charge';
                $why = 'সাম্প্রতিক চ্যাটে ডেলিভারি চার্জ নিয়ে কথা হয়েছে';
            } elseif (preg_match('/(stock|স্টক|size|সাইজ|nai|নেই)/u', $evidence)) {
                $code = 'stock_out';
                $why = 'সাম্প্রতিক চ্যাটে স্টক বা সাইজ না থাকার উল্লেখ আছে';
            } elseif (preg_match('/(pore|পরে|later|next week|salary|বেতন)/u', $evidence)) {
                $code = 'will_buy_later';
                $why = 'কাস্টমার পরে কিনবেন বলে জানিয়েছেন';
            }
        }

        // Check recent returned order if chat gave no strong signal
        if ($code === 'other') {
            $hasReturn = Order::where('business_id', $biz)
                ->whereIn('customer_phone', $variants)
                ->where('status', 'Returned')
                ->where('created_at', '>=', Carbon::now()->subDays(30))
                ->exists();
            if ($hasReturn) {
                $code = 'other';
                $why = 'গত ৩০ দিনে একটি রিটার্ন অর্ডার আছে, কল করে কারণ জানা ভালো';
            }
        }

        return response()->json([
            'reason_code' => $code,
            'reason_label' => SmsPurchaseReason::REASONS[$code],
            'evidence' => $why,
        ]);
    }

    /**
     * Send follow-up SMS ONLY to remaining verified non-buyers.
     * Re-checks orders right before queueing so anyone who just bought is excluded!
     */
    public function followUpNonBuyers(Request $request, SmsCampaign $campaign): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $campaign->business_id === $biz, 403);

        $data = $request->validate([
            'message' => ['required', 'string', 'max:1000'],
            'coupon' => ['nullable', 'string', 'max:40'],
        ]);

        $breakdown = $this->buildBreakdown($biz, $campaign);
        $notBought = $breakdown['buckets']['not_bought'] ?? [];
        if ($notBought === []) {
            return back()->with('error', __('No non-buyers remaining to follow up.'));
        }

        // Re-check fresh purchases right before launch (never follow up someone who just ordered!)
        $start = $campaign->started_at ?? $campaign->created_at ?? Carbon::now();
        $recipients = [];
        $excludedJustBought = 0;
        foreach ($notBought as $nb) {
            $variants = PhoneNormalizer::variants($nb['phone']);
            $justBought = Order::where('business_id', $biz)
                ->whereIn('customer_phone', $variants)
                ->where('created_at', '>=', $start)
                ->whereNotIn('status', ['Cancelled'])
                ->exists();
            if ($justBought) {
                $excludedJustBought++;
                continue;
            }
            $recipients[] = [
                'phone' => $nb['phone'],
                'name' => $nb['name'] ?? 'Customer',
                'customer_id' => $nb['customer_id'] ?? null,
            ];
        }

        if ($recipients === []) {
            return back()->with('error', __('Everyone in the non-buyer list has since placed an order.'));
        }

        $body = $data['message'];
        $globalVars = [];
        if (! empty($data['coupon'])) {
            $globalVars['coupon'] = $data['coupon'];
            if (! str_contains($body, $data['coupon']) && ! str_contains($body, '{coupon}')) {
                $body .= ' Code: '.$data['coupon'];
            }
        }

        $name = 'Follow-up: '.Str::limit($campaign->name, 30, '...');
        $followUp = SmsCampaign::create([
            'business_id' => $biz,
            'name' => $name,
            'audience_key' => 'followup_'.$campaign->id,
            'audience_label' => 'Non-buyers of #'.$campaign->id,
            'message' => $body,
            'coupon' => $data['coupon'] ?? null,
            'parts' => max(1, (int) $campaign->parts),
            'status' => 'queued',
            'sent_by' => $request->user()?->id,
        ]);

        try {
            $res = $this->engine->launchCampaign(
                $biz,
                $followUp,
                $recipients,
                $body,
                $globalVars,
                $request->user(),
                runSync: count($recipients) <= 10,
            );
        } catch (RuntimeException $e) {
            $followUp->update(['status' => 'not_sent', 'completed_at' => now()]);

            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Follow-up queued for :count non-buyers (:excluded excluded because they already ordered).', [
            'count' => $res['queued'],
            'excluded' => $excludedJustBought,
        ]));
    }
}
