<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\FinanceService;
use App\Services\SettingsService;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * M15 Reports — every figure is computed live from the shop's own data.
 * P&L reuses FinanceService::figures so Reports and Finance never disagree.
 */
class ReportsController extends Controller
{
    public function __construct(private readonly FinanceService $fin, private readonly SettingsService $settings) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /** @return array{0:string,1:Carbon,2:Carbon} */
    private function period(Request $request): array
    {
        $preset = (string) $request->query('preset', 'month');
        // The design has exactly three presets; anything else is This
        // month, and must SAY so - a junk preset used to show month
        // figures with no button lit.
        if (! in_array($preset, ['today', '7d', 'month'], true)) {
            $preset = 'month';
        }
        // Asia/Dhaka, like Finance: the app default tz is UTC, so Carbon::now()
        // ends "this month" a day early in Dhaka terms and P&L disagreed with
        // the Finance dashboard by exactly the boundary day's expenses.
        $now = Carbon::now('Asia/Dhaka');
        $to = $now->copy()->endOfDay();

        // Convert to UTC before returning: these bounds are compared
        // against stored UTC instants, and Laravel formats a DateTime
        // binding in the object's own timezone — Dhaka bounds went in
        // as wall-clock strings and silently shifted every window +6h.
        return [$preset, (match ($preset) {
            'today' => $now->copy()->startOfDay(),
            '7d' => $now->copy()->subDays(6)->startOfDay(),
            default => $now->copy()->startOfMonth(),
        })->utc(), $to->utc()];
    }

    private function periodWord(string $preset): string
    {
        return match ($preset) { 'today' => __('Today'), '7d' => __('In the last 7 days'), default => __('This month') };
    }

    private function pct(int $part, int $whole): int
    {
        return $whole > 0 ? (int) round($part / $whole * 100) : 0;
    }

    // ---------- Profit & Loss ----------

    private function plData(int $biz, Carbon $from, Carbon $to): array
    {
        $f = $this->fin->figures($biz, $from, $to);
        // whereDate, not whereBetween on the raw column: txn_date can carry
        // a time part in storage ('2026-11-24 00:00:00'), and a plain string
        // between then drops the window's last day — today's Ad spend fell
        // into "Other expenses" every single day. Same rule as figures().
        $adExpense = round((float) FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            // figures() keeps supplier payments out of P&L expense; an
            // Ad-filed purchase here swallowed the whole expense line
            // into "Ad cost" and zeroed rent/packaging.
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
            ->whereDate('txn_date', '>=', $from->copy()->setTimezone('Asia/Dhaka')->toDateString())
            ->whereDate('txn_date', '<=', $to->copy()->setTimezone('Asia/Dhaka')->toDateString())
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))->sum('amount'), 2);
        // figures() counts live rows only; mirror its rule via the service totals.
        // Synced Meta spend the seller opted into Finance is Ad cost too.
        $adExpense = min(round($adExpense + (float) ($f['metaAdSpend'] ?? 0), 2), (float) $f['expense']);
        $otherExpense = round((float) $f['expense'] - $adExpense, 2);
        // Same delivered set figures() priced (COALESCE delivered_at,
        // Dhaka bounds) - recounting on raw updated_at made profit per
        // order divide by a different number of orders.
        $deliveredCount = (int) ($f['deliveredOrders'] ?? 0);

        $rows = [['label' => __('Total sales'), 'amount' => (float) $f['revenue']]];
        if ((float) $f['otherIncome'] > 0) {
            $rows[] = ['label' => __('Other income'), 'amount' => (float) $f['otherIncome']];
        }
        $rows[] = ['label' => __('Product cost'), 'amount' => -(float) $f['productCost']];
        $rows[] = ['label' => __('Delivery cost'), 'amount' => -(float) $f['courierCharges']];
        $rows[] = ['label' => __('Ad cost'), 'amount' => -$adExpense];
        $rows[] = ['label' => __('Other expenses (rent, packaging, SMS)'), 'amount' => -$otherExpense];
        if ((float) $f['rtoLoss'] > 0) {
            $rows[] = ['label' => __('Return loss'), 'amount' => -(float) $f['rtoLoss']];
        }
        $rows[] = ['label' => __('Net profit'), 'amount' => (float) $f['profit'], 'total' => true];

        $estimateEnabled = (bool) $this->settings->get("reports.{$biz}.estimate_enabled", false);
        $estimate = null;
        if ($estimateEnabled) {
            // Resolved when they actually resolved (the figures() rule),
            // never when a webhook or note last touched the row.
            $base = Order::where('business_id', $biz)->where('is_history', false);
            $d = (clone $base)->where('status', 'Delivered')
                ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$from, $to])->count();
            $r = (clone $base)->where('status', 'Returned')
                ->whereRaw('COALESCE(returned_at, updated_at) BETWEEN ? AND ?', [$from, $to])->count();
            $rate = ($d + $r) > 0 ? $d / ($d + $r) : 0;
            // In flight NOW, whenever the order came in: a parcel shipped
            // last month and still on the road is exactly what this card
            // is about, and windowing on created_at dropped it.
            $pending = Order::where('business_id', $biz)->where('is_history', false)->whereIn('status', ['Processing', 'Shipped'])
                ->with(['items.product', 'courierMethod'])->get();
            // A booked parcel will cost the courier's rate-card charge,
            // not the delivery billed to the customer (150 charged, 120
            // rate: the 30 is the seller's - money cycle 2026-12-21).
            // An unbooked order has no rate yet, so its charged delivery
            // stays the honest estimate of what delivering it will cost.
            $settlements = app(\App\Services\SettlementService::class);
            $potential = $pending->sum(fn (Order $o) => (float) $o->grand_total
                - $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty)
                - ($o->courier_method_id ? $settlements->committedCharge($o) : (float) $o->delivery_charge));
            $estimate = ['rate' => round($rate * 100, 1), 'orders' => $pending->count(),
                'amount' => round($potential * $rate, 2),
                // the design's names for the same three numbers
                'delivery_rate' => round($rate * 100, 1), 'pending_orders' => $pending->count(),
                'expected_profit' => round($potential * $rate, 2)];
        }

        return [
            'kpis' => [
                'sales' => (float) $f['revenue'], 'profit' => (float) $f['profit'],
                'margin' => (float) $f['revenue'] > 0 ? (int) round((float) $f['profit'] / (float) $f['revenue'] * 100) : 0,
                'per_order' => $deliveredCount > 0 ? round((float) $f['profit'] / $deliveredCount, 2) : 0,
                'avg_profit' => $deliveredCount > 0 ? round((float) $f['profit'] / $deliveredCount, 2) : 0,
            ],
            'rows' => $rows,
            'estimate_enabled' => $estimateEnabled,
            'estimate' => $estimate,
        ];
    }

    public function pl(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Pl', ['preset' => $preset] + $this->plData($this->biz($request), $from, $to));
    }

    public function saveEstimate(Request $request): \Illuminate\Http\RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->settings->set("reports.{$this->biz($request)}.estimate_enabled", (bool) $data['enabled']);

        return back()->with('success', __('P&L setting saved'));
    }

    // ---------- Order Report ----------

    private function orderData(int $biz, Carbon $from, Carbon $to): array
    {
        $orders = Order::where('business_id', $biz)->where('is_history', false)->whereBetween('created_at', [$from, $to])->get();
        $labels = OrderSource::where('business_id', $biz)->get()
            ->mapWithKeys(fn ($r) => [strtoupper(trim((string) $r->code)) => $r->label]);
        // Group by the channel the seller reads, not the raw stored
        // string: intake paths write FB and fb, an order with no source
        // at all showed as a blank row, and two codes renamed to one
        // label printed twice. One row per channel, rows always sum to
        // the total above them.
        $rows = $orders->groupBy(function (Order $o) use ($labels) {
            $code = strtoupper(trim((string) $o->source));

            return $code === '' ? ($labels['UNKNOWN'] ?? __('Unknown')) : ($labels[$code] ?? trim((string) $o->source));
        })->map(function ($g, $code) {
            $total = $g->count();
            $del = $g->where('status', 'Delivered')->count();
            $ret = $g->where('status', 'Returned')->count();

            return ['source' => $code, 'orders' => $total,
                'delivered_pct' => $this->pct($del, $total), 'returned_pct' => $this->pct($ret, $total),
                // "Sales" is the settled definition used by Finance and the
                // Dashboard: Delivered orders only. Returned and in-flight
                // orders are not sales yet (Returned may never be).
                'sales' => round($g->where('status', 'Delivered')->sum('grand_total'), 2)];
        })->sortByDesc('orders')->values()->all();

        return [
            'kpis' => ['total' => $orders->count(),
                'delivered_pct' => $this->pct($orders->where('status', 'Delivered')->count(), $orders->count()),
                'returned_pct' => $this->pct($orders->where('status', 'Returned')->count(), $orders->count()),
                'cancelled_pct' => $this->pct($orders->where('status', 'Cancelled')->count(), $orders->count())],
            'rows' => $rows,
        ];
    }

    public function order(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Order', ['preset' => $preset] + $this->orderData($this->biz($request), $from, $to));
    }

    // ---------- Courier Report (performance only — money lives in Delivery → Courier Ledger) ----------

    /**
     * The brand a hand-booked parcel names. delivery_method is stored
     * as "Label - Zone" (older rows with an em dash), so only the spaced
     * separator splits - a bare hyphen chopped "E-Courier" to "E". A
     * known courier typed in any case is that courier: "pathao" by hand
     * next to a connected Pathao printed two Pathao rows, and the
     * design then kept only the first row's parcels.
     */
    private function courierBrand(string $method): string
    {
        $name = trim(explode(' - ', str_replace('—', '-', $method))[0]);
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
        foreach (\App\Models\CourierMethod::LABELS as $type => $label) {
            if ($type !== 'OTHERS' && $key === strtolower(preg_replace('/[^a-z0-9]/i', '', $label))) {
                return $label;
            }
        }

        return $name === '' ? __('Manual (Other)') : $name;
    }

    private function courierData(int $biz, Carbon $from, Carbon $to): array
    {
        $orders = Order::with('courierMethod')->where('business_id', $biz)->where('is_history', false)
            ->where(fn ($q) => $q->whereNotNull('courier_method_id')->orWhereNotNull('delivery_method'))
            ->whereIn('status', ['Shipped', 'Delivered', 'Returned'])
            // "Parcels sent" is the shipped cohort: windowing on
            // updated_at pulled last month's parcel into this month the
            // moment anything touched it, and lost it from its own.
            ->whereRaw('COALESCE(shipped_at, delivered_at, returned_at, updated_at) BETWEEN ? AND ?', [$from, $to])->get();
        $hist = OrderStatusHistory::whereIn('order_id', $orders->pluck('id'))
            ->whereIn('to_status', ['Shipped', 'Delivered'])->get()->groupBy('order_id');

        // delivery_method is stored as "Label - Zone"; older rows used an
        // em-dash separator, so normalize before splitting on the hyphen.
        // Group by the booked connection when there is one, under the
        // courier's real name (a renamed Pathao connection is still
        // Pathao, and the design matches rows to connected couriers
        // and logos by that name); manual couriers keep their own.
        $rows = $orders->groupBy(fn (Order $o) => $o->courierMethod
                ? ($o->courierMethod->courier_type === 'OTHERS' ? $o->courierMethod->label() : (\App\Models\CourierMethod::LABELS[$o->courierMethod->courier_type] ?? $o->courierMethod->label()))
                : $this->courierBrand((string) $o->delivery_method))
            ->map(function ($g, $name) use ($hist) {
                $sent = $g->count();
                $del = $g->where('status', 'Delivered')->count();
                $ret = $g->where('status', 'Returned')->count();
                $days = [];
                foreach ($g->where('status', 'Delivered') as $o) {
                    $h = $hist->get($o->id);
                    if (! $h) {
                        continue;
                    }
                    $ship = $h->firstWhere('to_status', 'Shipped')?->created_at;
                    $done = $h->firstWhere('to_status', 'Delivered')?->created_at;
                    if ($ship && $done) {
                        $days[] = $ship->diffInMinutes($done) / 1440;
                    }
                }

                return ['courier' => $name, 'sent' => $sent, 'delivered' => $del, 'returned' => $ret,
                    // Exact, not whole percent: the design rebuilds the
                    // parcel counts (and so the success rate) from these,
                    // and 33% of 1000 parcels silently loses three.
                    'delivered_pct' => $sent > 0 ? round($del / $sent * 100, 4) : 0,
                    'return_pct' => $sent > 0 ? round($ret / $sent * 100, 4) : 0,
                    'avg_days' => $days ? round(array_sum($days) / count($days), 1) : null];
            })->sortByDesc('sent')->values()->all();

        // No "best" courier while nothing has been delivered yet — the old
        // rule crowned the only courier at 0% delivered.
        $best = collect($rows)->filter(fn ($r) => $r['sent'] >= 3 && $r['delivered_pct'] > 0)
            ->sortBy([['delivered_pct', 'desc'], ['avg_days', 'asc']])->first();

        return ['rows' => $rows, 'best' => $best['courier'] ?? null];
    }

    public function courier(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        $biz = $this->biz($request);

        return Inertia::render('Reports/Courier', ['preset' => $preset, 'word' => $this->periodWord($preset),
            // The design shows only this shop's active connected
            // couriers; it was never handed the list.
            'connectedCouriers' => \App\Models\CourierMethod::where('business_id', $biz)->where('is_active', true)->get()
                ->map(fn ($m) => ['id' => $m->id, 'label' => $m->courier_type === 'OTHERS' ? $m->label() : (\App\Models\CourierMethod::LABELS[$m->courier_type] ?? $m->label()), 'courier_type' => $m->courier_type, 'is_active' => true])->all()]
            + $this->courierData($biz, $from, $to));
    }

    // ---------- Product Report ----------

    private function productData(int $biz, Carbon $from, Carbon $to): array
    {
        // The exact delivered set P&L priced (COALESCE delivered_at):
        // on raw updated_at an old order someone edited today sold
        // itself again here while P&L never saw it.
        $orders = Order::where('business_id', $biz)->where('is_history', false)->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$from, $to])->with('items.product')->get();
        $byProduct = [];
        foreach ($orders as $o) {
            // The order discount comes off the goods, shared by line
            // value; delivery charged to the customer is never product
            // revenue. So product revenue + delivery = P&L sales, a
            // bridge the seller can check - full list price here read
            // as more sales than P&L ever showed.
            $goods = $o->items->sum(fn ($i) => (float) $i->price * (int) $i->qty);
            $discount = min(max(0.0, (float) $o->discount), $goods);
            foreach ($o->items as $i) {
                $k = $i->product_id ? 'p'.$i->product_id : 'n'.$i->name;
                $byProduct[$k] ??= ['product' => $i->name, 'qty' => 0, 'revenue' => 0.0, 'profit' => 0.0];
                $line = (float) $i->price * (int) $i->qty;
                $net = $line - ($goods > 0 ? $discount * $line / $goods : 0);
                $byProduct[$k]['qty'] += (int) $i->qty;
                $byProduct[$k]['revenue'] += $net;
                $byProduct[$k]['profit'] += $net - $this->fin->itemUnitCost($i) * (int) $i->qty;
            }
        }
        $rows = collect($byProduct)->map(function ($r) {
            $r['revenue'] = round($r['revenue'], 2);
            $r['profit'] = round($r['profit'], 2);
            $r['margin'] = $r['revenue'] > 0 ? (int) round($r['profit'] / $r['revenue'] * 100) : 0;

            return $r;
        })->sortByDesc('revenue')->values()->all();
        $worst = collect($rows)->filter(fn ($r) => $r['qty'] > 0)->sortBy('margin')->first();

        return ['rows' => $rows, 'worst' => $worst && $worst['margin'] < 20 ? $worst['product'] : null];
    }

    public function product(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Product', ['preset' => $preset] + $this->productData($this->biz($request), $from, $to));
    }

    // ---------- Employee Report ----------

    private function employeeData(int $biz, Carbon $from, Carbon $to): array
    {
        // One staff universe everywhere (the HRM definition): active staff
        // accounts, Admin-role logins excluded. This report used to list
        // every login — including the owner — as an "employee", which
        // contradicted HRM's Total staff of 0 for the same shop.
        $users = User::where('business_id', $biz)->where('staff_active', true)->where('role', '!=', 'admin')->orderBy('name')->get();
        // Processed when they approved it (processed_by and approved_at
        // are stamped together), not when a courier webhook last
        // touched the row - yesterday's webhook re-credited November's
        // work to this month.
        $orders = Order::where('business_id', $biz)->where('is_history', false)->whereNotNull('processed_by')
            ->whereRaw('COALESCE(approved_at, created_at) BETWEEN ? AND ?', [$from, $to])->get()->groupBy('processed_by');
        $rows = $users->map(function (User $u) use ($orders) {
            $g = $orders->get($u->id, collect());
            $n = $g->count();

            return ['name' => $u->name, 'processed' => $n,
                // 0, never null: the design prints these raw ("null%").
                'delivered_pct' => $this->pct($g->where('status', 'Delivered')->count(), $n),
                'return_pct' => $this->pct($g->where('status', 'Returned')->count(), $n)];
        })->sortByDesc('processed')->values()->all();

        return ['rows' => $rows];
    }

    public function employee(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Employee', ['preset' => $preset] + $this->employeeData($this->biz($request), $from, $to));
    }

    // ---------- Call Center Report ----------

    private function callData(int $biz, Carbon $from, Carbon $to): array
    {
        // Finished calls only (the CallLog rule): a call still ringing
        // carries a placeholder outcome and is not a statistic yet.
        $logs = CallLog::where('business_id', $biz)->finished()->whereBetween('created_at', [$from, $to])->get();
        $total = $logs->count();
        $answered = $logs->where('outcome', 'verified');
        // "Per connected call", as the card says, from real seconds when
        // the PBX recorded them (minutes is a rounded-up display value;
        // a manual log has only minutes). Averaging in every unanswered
        // 0 halved the talk time of a shop that was talking fine.
        $seconds = $answered->map(fn ($l) => (int) $l->duration_sec > 0 ? (int) $l->duration_sec : (int) $l->minutes * 60);
        $avgSeconds = $seconds->isNotEmpty() ? (int) round($seconds->avg()) : 0;
        $avgText = sprintf('%d:%02d', intdiv($avgSeconds, 60), $avgSeconds % 60);
        // Distinct orders a connected call confirmed. Counting every
        // call that merely named an order - repeats and unanswered
        // alike - pushed "conversion on answered" past 100%.
        $confirmed = $answered->whereNotNull('order_id');
        $bestSlot = null;
        if ($confirmed->isNotEmpty()) {
            // Sellers read the slot in Dhaka time, like every other
            // human-facing time in the app - bucketing the stored UTC
            // hour showed a slot six hours off the working day.
            $byHour = $confirmed->groupBy(fn ($l) => (int) DhakaTime::fmt($l->created_at, 'H'))
                ->map->count()->sortDesc();
            $h = (int) $byHour->keys()->first();
            $bestSlot = sprintf('%02d:00–%02d:00', $h, ($h + 2) % 24);
        }

        return ['kpis' => ['total' => $total,
            'answered_pct' => $this->pct($answered->count(), $total),
            'orders' => $confirmed->pluck('order_id')->unique()->count(), 'avg' => $avgText], 'best_slot' => $bestSlot];
    }

    public function call(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Call', ['preset' => $preset] + $this->callData($this->biz($request), $from, $to));
    }

    // ---------- Customer Report ----------

    private function customerData(int $biz, Carbon $from, Carbon $to): array
    {
        // One buyer universe, the one the cards name: unique buyers IN
        // THE PERIOD, by normalised phone (017.. and +88017.. are one
        // man). Total used to count customer-table rows all-time, new
        // counted rows created, and repeat divided a third set - the
        // three cards could not be true at once. Now a period buyer is
        // new when no earlier real order exists and repeat otherwise,
        // so new + repeat is always the total.
        $real = fn () => Order::where('business_id', $biz)->where('is_history', false)->whereNotIn('status', ['Cancelled']);
        $periodOrders = $real()->whereBetween('created_at', [$from, $to])->orderBy('created_at')->get();
        $earlier = $real()->where('created_at', '<', $from)->distinct()->pluck('customer_phone')
            ->map(fn ($ph) => \App\Services\PhoneNormalizer::normalize($ph))->flip();
        $byBuyer = $periodOrders->groupBy(fn (Order $o) => \App\Services\PhoneNormalizer::normalize($o->customer_phone));
        $repeat = $byBuyer->keys()->filter(fn ($ph) => $earlier->has($ph))->count();
        // All customers with orders in the period, best first — the list
        // silently stopped at 5, which read as "only 5 customers exist".
        $top = $byBuyer->map(function ($g) {
            return ['name' => $g->last()->customer_name, 'orders' => $g->count(),
                // "Total spent" is the settled definition used by Finance:
                // Delivered orders only — a Returned order's money came
                // back, and an undelivered order has not been paid yet.
                'spent' => round($g->where('status', 'Delivered')->sum('grand_total'), 2)];
        })->sortByDesc('spent')->values()->all();
        $delivered = $periodOrders->where('status', 'Delivered');

        return ['kpis' => [
            'total' => $byBuyer->count(),
            'new' => $byBuyer->count() - $repeat,
            'repeat_pct' => $this->pct($repeat, $byBuyer->count()),
            // Delivered money per delivered order: pending and returned
            // grand totals are not order value anyone received.
            'avg_value' => $delivered->count() ? round($delivered->sum('grand_total') / $delivered->count(), 2) : 0,
        ], 'rows' => $top];
    }

    public function customer(Request $request): InertiaResponse
    {
        [$preset, $from, $to] = $this->period($request);

        return Inertia::render('Reports/Customer', ['preset' => $preset] + $this->customerData($this->biz($request), $from, $to));
    }

    // ---------- My Limits (parked) ----------

    public function limits(Request $request): InertiaResponse
    {
        return Inertia::render('Reports/Limits');
    }

    // ---------- CSV export (the Print / Download button) ----------

    public function export(Request $request, string $key): \Symfony\Component\HttpFoundation\Response
    {
        $biz = $this->biz($request);
        // The Call page is pack-gated in the registry; its CSV must not
        // be the open back door to the same numbers. Admins pass, as on
        // the page itself.
        if ($key === 'call' && ! $request->user()?->isPlatformAdmin()
            && ! app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center')) {
            abort(403, __('You do not have permission to see this page.'));
        }
        [, $from, $to] = $this->period($request);
        $lines = [];
        switch ($key) {
            case 'pl':
                $lines[] = [__('Sector'), __('Amount')];
                foreach ($this->plData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['label'], $r['amount']];
                }
                break;
            case 'order':
                $lines[] = [__('Source'), 'Order', 'Delivered %', 'Returned %', __('Sales')];
                foreach ($this->orderData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['source'], $r['orders'], $r['delivered_pct'], $r['returned_pct'], $r['sales']];
                }
                break;
            case 'courier':
                $lines[] = ['Courier', __('Parcels sent'), 'Delivered %', 'Return %', __('Average time (days)')];
                foreach ($this->courierData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['courier'], $r['sent'], $r['delivered_pct'], $r['return_pct'], $r['avg_days'] ?? ''];
                }
                break;
            case 'product':
                $lines[] = ['Product', __('Sold'), __('Income'), __('Profit'), 'Margin %'];
                foreach ($this->productData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['product'], $r['qty'], $r['revenue'], $r['profit'], $r['margin']];
                }
                break;
            case 'employee':
                $lines[] = [__('Name'), __('Orders processed'), 'Delivered %', 'Return %'];
                foreach ($this->employeeData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['name'], $r['processed'], $r['delivered_pct'] ?? '', $r['return_pct'] ?? ''];
                }
                break;
            case 'call':
                $k = $this->callData($biz, $from, $to)['kpis'];
                $lines = [[__('Total calls'), $k['total']], [__('Calls answered %'), $k['answered_pct']], [__('Orders from calls'), $k['orders']], [__('Average talk time'), $k['avg']]];
                break;
            case 'customer':
                $lines[] = [__('Top customer'), 'Order', __('Total spent')];
                foreach ($this->customerData($biz, $from, $to)['rows'] as $r) {
                    $lines[] = [$r['name'], $r['orders'], $r['spent']];
                }
                break;
            default:
                abort(404);
        }
        // A product or customer name starting with = + - @ is text,
        // never a spreadsheet formula on the seller's computer.
        $cell = function ($v) {
            $v = (string) $v;
            if ($v !== '' && str_contains('=+@', $v[0])) {
                $v = "'".$v;
            }

            return '"'.str_replace('"', '""', $v).'"';
        };
        $csv = collect($lines)->map(fn ($l) => collect($l)->map($cell)->implode(','))->implode("\n");

        return Response::make("\xEF\xBB\xBF".$csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"report-{$key}.csv\"",
        ]);
    }
}
