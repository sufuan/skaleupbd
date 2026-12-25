<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Customer;
use App\Models\CustomerLoyaltyLedger;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\SmsLog;
use App\Services\CustomerLoyaltyService;
use App\Services\PhoneNormalizer;
use App\Services\SettlementService;
use App\Services\SuccessRateService;
use App\Support\DhakaTime;
use App\Support\UserError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * M7 Customers (seller-facing): single Customer List & Full Details Report
 * (products/services taken, full financials, channel/source breakdown,
 * order status breakdown, expense/return loss impact, loyalty points ledger,
 * courier success rate, inbox chats & SMS summary).
 */
class CustomersController extends Controller
{
    public function __construct(
        private readonly CustomerLoyaltyService $loyalty,
        private readonly SuccessRateService $successRate,
        private readonly SettlementService $settlement,
    ) {}

    private function bizId(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * Order figures for MANY customers in ONE grouped query (N+1 free).
     *
     * @param  iterable<int>  $ids
     * @return array<int, array>
     */
    private function aggregatesFor(int $bizId, iterable $ids): array
    {
        $ids = collect($ids)->map(fn ($i) => (int) $i)->all();
        $blank = [
            'orders' => 0,
            'delivered' => 0,
            'returned' => 0,
            'cancelled' => 0,
            'pending' => 0,
            'success_rate' => null,
            'spent' => 0.0,
            'due' => 0.0,
            'last_order' => null,
        ];
        $out = array_fill_keys($ids, $blank);
        if ($ids === []) {
            return $out;
        }
        $rows = Order::where('business_id', $bizId)->whereIn('customer_id', $ids)
            ->groupBy('customer_id')
            ->selectRaw("customer_id, COUNT(*) as orders_c,
                SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) as delivered_c,
                SUM(CASE WHEN status = 'Returned' THEN 1 ELSE 0 END) as returned_c,
                SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) as cancelled_c,
                SUM(CASE WHEN status IN ('Pending', 'Processing', 'Shipped') THEN 1 ELSE 0 END) as pending_c,
                SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END) as spent_s,
                SUM(CASE WHEN status = 'Delivered' AND source = 'POS' AND grand_total > advance
                    THEN grand_total - advance ELSE 0 END) as due_s,
                MAX(created_at) as last_at")
            ->get();
        foreach ($rows as $r) {
            $delivered = (int) $r->delivered_c;
            $returned = (int) $r->returned_c;
            $outcomes = $delivered + $returned;
            $out[(int) $r->customer_id] = [
                'orders' => (int) $r->orders_c,
                'delivered' => $delivered,
                'returned' => $returned,
                'cancelled' => (int) $r->cancelled_c,
                'pending' => (int) $r->pending_c,
                'success_rate' => $outcomes > 0 ? (int) round($delivered / $outcomes * 100) : null,
                'spent' => round((float) $r->spent_s, 2),
                'due' => round((float) $r->due_s, 2),
                'last_order' => DhakaTime::fmt($r->last_at, 'd M Y'),
            ];
        }

        return $out;
    }

    private function aggregates(int $bizId, Customer $c): array
    {
        return $this->aggregatesFor($bizId, [$c->id])[$c->id];
    }

    /** An active (unexpired) phone block. */
    private function phoneBlocked(int $bizId, string $phone): bool
    {
        $variants = PhoneNormalizer::variants($phone);
        if ($variants === []) {
            return false;
        }

        return IpPhoneBlock::where('business_id', $bizId)
            ->where('type', 'phone')
            ->whereIn('value', $variants)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
    }

    public function index(Request $request): Response
    {
        $bizId = $this->bizId($request);
        $q = trim((string) $request->query('q', ''));
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
        $digits = PhoneNormalizer::normalize($q);
        $digits880 = PhoneNormalizer::to880($q);

        $customers = Customer::where('business_id', $bizId)
            ->where('phone', '!=', '')
            ->when($q !== '', fn ($x) => $x->where(function ($w) use ($like, $digits, $digits880) {
                foreach (['name', 'phone', 'address', 'district'] as $col) {
                    $w->orWhereRaw("{$col} LIKE ? ESCAPE '!'", [$like]);
                }
                if (strlen($digits) >= 3) {
                    $w->orWhere('phone', 'like', '%'.$digits.'%');
                }
                if (strlen($digits880) >= 5 && $digits880 !== $digits) {
                    $w->orWhere('phone', 'like', '%'.$digits880.'%');
                }
            }))
            ->withSum(['orders as spent_live' => fn ($x) => $x->where('status', 'Delivered')], 'grand_total')
            ->orderByRaw('COALESCE(spent_live, 0) DESC')
            ->orderBy('phone')
            ->get();

        $agg = $this->aggregatesFor($bizId, $customers->pluck('id'));
        $hasLoyaltyCol = Schema::hasColumn('customers', 'loyalty_points');

        $rows = $customers->map(fn ($c) => array_merge([
            'id' => $c->id,
            'name' => $c->name,
            'phone' => $c->phone,
            'phone880' => PhoneNormalizer::to880($c->phone),
            'address' => $c->address,
            'district' => $c->district,
            'blacklisted' => (bool) $c->is_blacklisted,
            'loyalty_points' => $hasLoyaltyCol ? (int) $c->loyalty_points : 0,
        ], $agg[$c->id]))->all();

        $filteredOrders = Order::where('business_id', $bizId)
            ->whereIn('customer_id', $customers->pluck('id'))
            ->where('status', 'Delivered');
        $filteredCount = (clone $filteredOrders)->count();
        $filteredSum = (float) (clone $filteredOrders)->sum('grand_total');
        $totalPoints = $hasLoyaltyCol ? (int) $customers->sum('loyalty_points') : 0;

        return Inertia::render('Customers/Index', [
            'customers' => $rows,
            'q' => $q,
            'stats' => [
                'total' => $customers->count(),
                'aov' => $filteredCount > 0 ? (int) round($filteredSum / $filteredCount) : 0,
                'clv' => $customers->count() > 0 ? (int) round($filteredSum / $customers->count()) : 0,
                'loyaltyPoints' => $totalPoints,
            ],
        ]);
    }

    /** Full Customer Details Report (single batched query set, N+1 free). */
    public function show(Request $request, Customer $customer): Response
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $bizId = (int) $customer->business_id;
        $phoneVariants = PhoneNormalizer::variants($customer->phone);

        // 1. All non-history orders for this customer (eager-loaded items + product/variant + courierMethod for accurate financials)
        $allOrders = Order::where('business_id', $bizId)
            ->where('customer_id', $customer->id)
            ->where('is_history', false)
            ->with([
                'items:id,order_id,product_id,variant_id,name,sku,qty,price,cost,variant_name',
                'items.product',
                'items.variant',
                'courierMethod',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $ordersTotal = $allOrders->count();

        // Source label map (custom shop sources + canonical names)
        $customSources = OrderSource::where('business_id', $bizId)->pluck('label', 'code')->all();
        $sourceLabel = function (?string $code) use ($customSources): string {
            $raw = strtoupper(trim((string) $code));
            if ($raw === '') {
                return 'Direct / Manual';
            }
            if (isset($customSources[$raw])) {
                return (string) $customSources[$raw];
            }

            return match ($raw) {
                'FB', 'FACEBOOK', 'MESSENGER' => 'Messenger',
                'WA', 'WHATSAPP' => 'WhatsApp',
                'IG', 'INSTAGRAM' => 'Instagram',
                'TIKTOK' => 'TikTok',
                'WEB', 'STOREFRONT', 'WEBSITE' => 'Storefront / Web',
                'WOO', 'WOOCOMMERCE' => 'WooCommerce',
                'POS' => 'POS Counter',
                'CALL', 'PHONE', 'CALL_CENTER' => 'Call Center',
                'DIRECT', 'MANUAL' => 'Direct / Manual',
                default => ucfirst(strtolower($raw)),
            };
        };

        // 2. Full financial, status, channel & product/service breakdown
        $statusBuckets = [
            'Pending' => ['status' => 'Pending', 'count' => 0, 'amount' => 0.0],
            'Processing' => ['status' => 'Processing', 'count' => 0, 'amount' => 0.0],
            'Shipped' => ['status' => 'Shipped', 'count' => 0, 'amount' => 0.0],
            'Delivered' => ['status' => 'Delivered', 'count' => 0, 'amount' => 0.0],
            'Returned' => ['status' => 'Returned', 'count' => 0, 'amount' => 0.0],
            'Cancelled' => ['status' => 'Cancelled', 'count' => 0, 'amount' => 0.0],
        ];
        $channelMap = [];
        $productMap = [];

        $grossOrdered = 0.0;
        $deliveredRevenue = 0.0;
        $totalPaid = 0.0;
        $totalDue = 0.0;
        $pendingCod = 0.0;
        $totalDiscount = 0.0;
        $totalCogs = 0.0;
        $deliveryBilled = 0.0;
        $courierExpense = 0.0;
        $returnLoss = 0.0;

        foreach ($allOrders as $o) {
            $st = (string) $o->status;
            $grand = (float) $o->grand_total;
            $adv = (float) ($o->advance ?? 0);
            $disc = (float) ($o->discount ?? 0);
            $delChg = (float) ($o->delivery_charge ?? 0);

            if (! isset($statusBuckets[$st])) {
                $statusBuckets[$st] = ['status' => $st, 'count' => 0, 'amount' => 0.0];
            }
            $statusBuckets[$st]['count']++;
            $statusBuckets[$st]['amount'] += $grand;

            if ($st !== 'Cancelled') {
                $grossOrdered += $grand;
                $totalDiscount += $disc;
                $deliveryBilled += $delChg;
            }

            $srcName = $sourceLabel($o->source);
            if (! isset($channelMap[$srcName])) {
                $channelMap[$srcName] = [
                    'channel' => $srcName,
                    'orders' => 0,
                    'delivered' => 0,
                    'returned' => 0,
                    'cancelled' => 0,
                    'ordered_amount' => 0.0,
                    'delivered_amount' => 0.0,
                ];
            }
            $channelMap[$srcName]['orders']++;
            if ($st !== 'Cancelled') {
                $channelMap[$srcName]['ordered_amount'] += $grand;
            }

            if ($st === 'Delivered') {
                $deliveredRevenue += $grand;
                $channelMap[$srcName]['delivered']++;
                $channelMap[$srcName]['delivered_amount'] += $grand;
                if (strtoupper((string) $o->source) === 'POS') {
                    $paidHere = min($grand, max(0.0, $adv));
                    $totalPaid += $paidHere;
                    $totalDue += max(0.0, $grand - $paidHere);
                } else {
                    $totalPaid += $grand;
                }
                $committed = $this->settlement->committedCharge($o);
                $courierExpense += $committed;
            } elseif ($st === 'Returned') {
                $channelMap[$srcName]['returned']++;
                $committed = $this->settlement->committedCharge($o);
                $courierExpense += $committed;
                $returnLoss += $committed;
            } elseif ($st === 'Cancelled') {
                $channelMap[$srcName]['cancelled']++;
            } else {
                // Pending / Processing / Shipped
                $totalPaid += min($grand, max(0.0, $adv));
                $pendingCod += max(0.0, $grand - $adv);
            }

            // Product / service breakdown (skip zero-qty returned lines, apply pro-rata discount, use FinanceService::itemUnitCost)
            $finSvc = app(\App\Services\FinanceService::class);
            $orderGoods = $o->items->sum(fn ($it) => (float) $it->price * max(0, (int) $it->qty));
            $orderDisc = min(max(0.0, (float) $o->discount), $orderGoods);
            foreach ($o->items as $it) {
                $qty = (int) $it->qty;
                if ($qty <= 0) {
                    continue;
                }
                $pKey = $it->product_id ? 'p:'.$it->product_id : 'n:'.mb_strtolower(trim((string) $it->name));
                if (! isset($productMap[$pKey])) {
                    $productMap[$pKey] = [
                        'product_id' => $it->product_id ? (int) $it->product_id : null,
                        'name' => (string) $it->name,
                        'sku' => (string) ($it->sku ?? ''),
                        'orders' => 0,
                        'qty_ordered' => 0,
                        'qty_delivered' => 0,
                        'qty_returned' => 0,
                        'revenue' => 0.0,
                        'last_bought' => DhakaTime::fmt($o->created_at, 'd M Y'),
                    ];
                }
                $lineGross = (float) $it->price * $qty;
                $lineTotal = $lineGross - ($orderGoods > 0 ? ($orderDisc * $lineGross / $orderGoods) : 0.0);
                $lineCost = $finSvc->itemUnitCost($it) * $qty;
                if ($st !== 'Cancelled') {
                    $productMap[$pKey]['orders']++;
                    $productMap[$pKey]['qty_ordered'] += $qty;
                }
                if ($st === 'Delivered') {
                    $productMap[$pKey]['qty_delivered'] += $qty;
                    $productMap[$pKey]['revenue'] += $lineTotal;
                    $totalCogs += $lineCost;
                } elseif ($st === 'Returned') {
                    $productMap[$pKey]['qty_returned'] += $qty;
                }
            }
        }

        // Sort channels & products by revenue desc
        $channels = collect($channelMap)
            ->map(fn ($c) => [
                ...$c,
                'ordered_amount' => round($c['ordered_amount'], 2),
                'delivered_amount' => round($c['delivered_amount'], 2),
                'share_pct' => $ordersTotal > 0 ? (int) round($c['orders'] / $ordersTotal * 100) : 0,
            ])
            ->sortByDesc('orders')
            ->values()
            ->all();

        $products = collect($productMap)
            ->map(fn ($p) => [
                ...$p,
                'revenue' => round($p['revenue'], 2),
            ])
            ->sortByDesc('revenue')
            ->values()
            ->all();

        $statuses = collect($statusBuckets)
            ->map(fn ($s) => [...$s, 'amount' => round($s['amount'], 2)])
            ->values()
            ->all();

        $deliveredCount = $statusBuckets['Delivered']['count'];
        $returnedCount = $statusBuckets['Returned']['count'];
        $cancelledCount = $statusBuckets['Cancelled']['count'];
        $aov = $deliveredCount > 0 ? round($deliveredRevenue / $deliveredCount, 2) : 0.0;

        // 3. Courier Success Rate & Risk Profile (deferred network so page stays instant)
        $riskProfile = $this->successRate->forPhone($bizId, $customer->phone, true);

        // 4. SMS Summary & History (match both customer_id and all phone variants)
        $smsQuery = SmsLog::where('business_id', $bizId)
            ->where(function ($q) use ($customer, $phoneVariants) {
                $q->where('customer_id', $customer->id);
                if ($phoneVariants !== []) {
                    $q->orWhereIn('phone', $phoneVariants);
                }
            });
        $smsTotalSent = (clone $smsQuery)->where('status', 'sent')->count();
        $smsTotalFailed = (clone $smsQuery)->where('status', 'failed')->count();
        $smsTotalCost = round((float) (clone $smsQuery)->where('status', 'sent')->sum('cost'), 2);
        $smsHistory = (clone $smsQuery)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'source' => (string) ($s->source_label ?: $s->source_type ?: 'SMS'),
                'status' => (string) $s->status,
                'parts' => (int) $s->parts,
                'cost' => round((float) $s->cost, 2),
                'body' => mb_substr((string) $s->body, 0, 140),
                'date' => DhakaTime::fmt($s->created_at, 'd M Y, h:i A'),
            ])
            ->all();

        // 5. Conversations / Inbox Summary
        $conversations = Conversation::where('business_id', $bizId)
            ->where(function ($q) use ($customer, $phoneVariants) {
                $q->where('customer_id', $customer->id);
                if ($phoneVariants !== []) {
                    $q->orWhereIn('customer_phone', $phoneVariants);
                }
            })
            ->withCount('messages')
            ->orderByDesc('last_message_at')
            ->limit(10)
            ->get()
            ->map(fn ($cv) => [
                'id' => (int) $cv->id,
                'channel' => (string) ($cv->channel ?: 'messenger'),
                'status' => (string) ($cv->status ?: 'open'),
                'messages_count' => (int) ($cv->messages_count ?? 0),
                'unread' => (int) ($cv->unread_count ?? 0),
                'last_at' => DhakaTime::fmt($cv->last_message_at ?: $cv->updated_at, 'd M Y, h:i A'),
            ])
            ->all();

        // 6. Customer Loyalty Points Ledger
        $hasLoyaltyTable = Schema::hasTable('customer_loyalty_ledgers');
        $loyaltyPoints = Schema::hasColumn('customers', 'loyalty_points') ? (int) $customer->loyalty_points : 0;
        $loyaltyLedger = $hasLoyaltyTable
            ? CustomerLoyaltyLedger::where('business_id', $bizId)
                ->where('customer_id', $customer->id)
                ->with('actor:id,name')
                ->orderByDesc('id')
                ->limit(40)
                ->get()
                ->map(fn ($l) => [
                    'id' => (int) $l->id,
                    'type' => (string) $l->type,
                    'points' => (int) $l->points,
                    'balance_after' => (int) $l->balance_after,
                    'note' => (string) ($l->note ?? ''),
                    'actor' => (string) ($l->actor?->name ?? 'System'),
                    'order_id' => $l->order_id ? (int) $l->order_id : null,
                    'date' => DhakaTime::fmt($l->created_at, 'd M Y, h:i A'),
                ])
                ->all()
            : [];

        $loyaltyEarned = $hasLoyaltyTable
            ? (int) CustomerLoyaltyLedger::where('business_id', $bizId)->where('customer_id', $customer->id)->where('points', '>', 0)->sum('points')
            : 0;
        $loyaltyRedeemed = $hasLoyaltyTable
            ? abs((int) CustomerLoyaltyLedger::where('business_id', $bizId)->where('customer_id', $customer->id)->where('type', 'redeem')->sum('points'))
            : 0;

        // Total expenses attributable to this customer (COGS + courier/return + SMS)
        $totalExpense = round($totalCogs + $courierExpense + $smsTotalCost, 2);
        $netProfit = round($deliveredRevenue - $totalExpense, 2);

        // Loyalty tier classification
        $loyaltyTier = match (true) {
            (bool) $customer->is_blacklisted => 'Blocked',
            $returnedCount >= 2 && ($deliveredCount + $returnedCount) > 0 && ($returnedCount / ($deliveredCount + $returnedCount)) >= 0.4 => 'At-Risk',
            $deliveredRevenue >= 10000 || $deliveredCount >= 5 => 'VIP',
            $deliveredCount >= 2 => 'Repeat',
            $ordersTotal >= 1 => 'New',
            default => 'Lead',
        };

        // Latest 50 orders with full detail columns
        $orders = $allOrders->take(50)->map(fn ($o) => [
            'id' => (int) $o->id,
            'invoice' => (string) $o->invoice_no,
            'status' => (string) $o->status,
            'source' => $sourceLabel($o->source),
            'total' => round((float) $o->grand_total, 2),
            'paid' => round($o->status === 'Delivered' && strtoupper((string) $o->source) !== 'POS' ? (float) $o->grand_total : min((float) $o->grand_total, max(0.0, (float) ($o->advance ?? 0))), 2),
            'due' => round($o->status === 'Delivered' && strtoupper((string) $o->source) === 'POS' ? max(0.0, (float) $o->grand_total - (float) ($o->advance ?? 0)) : 0.0, 2),
            'items_count' => (int) $o->items->sum('qty'),
            'items_summary' => $o->items->take(2)->map(fn ($it) => $it->name.($it->qty > 1 ? ' x'.$it->qty : ''))->implode(', ')
                .($o->items->count() > 2 ? ' +'.($o->items->count() - 2).' more' : ''),
            'courier' => (string) ($o->courierMethod?->name ?? $o->courier ?? ''),
            'tracking' => (string) ($o->tracking_id ?? ''),
            'date' => DhakaTime::fmt($o->created_at, 'd M Y'),
        ])->values()->all();

        return Inertia::render('Customers/Show', [
            'customer' => array_merge([
                'id' => (int) $customer->id,
                'name' => (string) $customer->name,
                'phone' => (string) $customer->phone,
                'phone880' => PhoneNormalizer::to880($customer->phone),
                'email' => (string) ($customer->email ?? ''),
                'address' => (string) ($customer->address ?? ''),
                'district' => (string) ($customer->district ?? ''),
                'area' => (string) ($customer->area ?? ''),
                'blacklisted' => (bool) $customer->is_blacklisted,
                'since' => DhakaTime::fmt($customer->created_at, 'd M Y'),
                'loyalty_points' => $loyaltyPoints,
                'loyalty_tier' => $loyaltyTier,
            ], $this->aggregates($bizId, $customer)),
            'report' => [
                'gross_ordered' => round($grossOrdered, 2),
                'delivered_revenue' => round($deliveredRevenue, 2),
                'total_paid' => round($totalPaid, 2),
                'total_due' => round($totalDue, 2),
                'pending_cod' => round($pendingCod, 2),
                'total_discount' => round($totalDiscount, 2),
                'aov' => $aov,
                'total_cogs' => round($totalCogs, 2),
                'delivery_billed' => round($deliveryBilled, 2),
                'courier_expense' => round($courierExpense, 2),
                'return_loss' => round($returnLoss, 2),
                'sms_cost' => $smsTotalCost,
                'total_expense' => $totalExpense,
                'net_profit' => $netProfit,
                'cancelled_count' => $cancelledCount,
                'taka_per_point' => $this->loyalty->takaPerPoint($bizId),
                'loyalty_earned' => $loyaltyEarned,
                'loyalty_redeemed' => $loyaltyRedeemed,
            ],
            'statuses' => $statuses,
            'channels' => $channels,
            'products' => $products,
            'risk' => $riskProfile,
            'loyaltyLedger' => $loyaltyLedger,
            'conversations' => $conversations,
            'smsSummary' => [
                'sent' => $smsTotalSent,
                'failed' => $smsTotalFailed,
                'cost' => $smsTotalCost,
                'recent' => $smsHistory,
            ],
            'orders' => $orders,
            'ordersTotal' => $ordersTotal,
        ]);
    }

    /** Seller action: award bonus loyalty points or redeem points for a customer. */
    public function adjustLoyalty(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $data = $request->validate([
            'type' => ['required', 'string', 'in:earn,redeem,adjust'],
            'points' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->loyalty->adjust(
                $customer,
                $data['type'],
                (int) $data['points'],
                (string) ($data['note'] ?? ''),
                $request->user(),
            );
        } catch (RuntimeException $e) {
            return back()->with('error', UserError::report($e, 'customers.loyalty', $e->getMessage(), [
                'business_id' => $customer->business_id,
                'customer_id' => $customer->id,
            ]));
        }

        return back()->with('success', $data['type'] === 'redeem'
            ? __('Loyalty points redeemed.')
            : __('Loyalty points added.'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:400'],
            'district' => ['nullable', 'string', 'max:80'],
        ]);

        if (! PhoneNormalizer::isValid($data['phone'])) {
            $msg = __('Enter a valid mobile number (8801XXXXXXXXX or 01XXXXXXXXX)');

            return back()->withErrors(['phone' => $msg])->with('error', $msg)->withInput();
        }

        $canonical = PhoneNormalizer::normalize($data['phone']);
        $variants = PhoneNormalizer::variants($canonical);
        $exists = Customer::where('business_id', $this->bizId($request))
            ->whereIn('phone', $variants)
            ->exists();
        if ($exists) {
            $msg = __('A customer with this phone number already exists');

            return back()->withErrors(['phone' => $msg])->with('error', $msg)->withInput();
        }

        $data['phone'] = $canonical;
        Customer::create($data + [
            'business_id' => $this->bizId($request),
            'is_blacklisted' => $this->phoneBlocked($this->bizId($request), $canonical),
        ]);

        return back()->with('success', __('Customer added'));
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:400'],
            'district' => ['nullable', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
        ]);
        $customer->update($data);

        return back()->with('success', __('Customer saved'));
    }

    public function destroy(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        if (Order::where('customer_id', $customer->id)->exists()) {
            return back()->with('error', __('This customer has orders - they cannot be deleted'));
        }
        $customer->delete();

        return redirect()->route('customers.index')->with('success', __('Customer deleted'));
    }

    public function toggleBlacklist(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless($customer->business_id === $this->bizId($request), 404);
        $customer->update(['is_blacklisted' => ! $customer->is_blacklisted]);

        if ($customer->is_blacklisted) {
            $block = IpPhoneBlock::firstOrNew([
                'business_id' => $customer->business_id,
                'type' => 'phone',
                'value' => $customer->phone,
            ]);
            $block->reason = $block->reason ?: __('Blocked from the customer page');
            $block->added_by = $block->added_by ?: $request->user()->name;
            $block->expires_at = null;
            $block->save();
        } else {
            IpPhoneBlock::where('business_id', $customer->business_id)
                ->where('type', 'phone')
                ->whereIn('value', PhoneNormalizer::variants($customer->phone))
                ->delete();
        }

        return back()->with('success', $customer->is_blacklisted ? __('Customer blocked') : __('Customer unblocked'));
    }
}
