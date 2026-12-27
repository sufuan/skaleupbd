<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkTask;
use App\Support\DhakaTime;
use Carbon\Carbon;

/**
 * Every number on the M1 Dashboard is defined here, once. The controller
 * only passes these arrays to the page, so two blocks that show the same
 * figure always agree (the Sales Growth reconciliation standard).
 *
 * Shared definitions:
 *  - A "day" is a Dhaka calendar day; stored timestamps are UTC instants,
 *    so day windows use DhakaTime::dayBoundsUtc().
 *  - Revenue of a set of orders = Σ grand_total of the Delivered ones.
 *  - Profit of a set of orders = revenue − Σ(item cost × qty) − Σ the
 *    courier's committed (rate-card) charge of those same Delivered
 *    orders - never the delivery charge billed to the customer. A
 *    seller who charges 80 while the courier takes 60 earned the 20;
 *    subtracting the customer's 80 erased it and put this page 20
 *    behind Finance, whose Courier Cost card here already said 60
 *    (money cycle 2026-12-21). SettlementService::committedCharge is
 *    the one definition: hand delivery keeps its delivery charge,
 *    POS is 0.
 *  - A "cohort" is the set of orders counted on one date basis
 *    (approved_at / created_at / shipped_at) for one day.
 */
class DashboardStatsService
{
    /** Date-basis column for the My Dashboard counting-basis switch. */
    public const BASES = [
        'approved' => 'approved_at',
        'created' => 'created_at',
        'courier' => 'shipped_at',
    ];

    private function base(int $biz)
    {
        // Dashboard focus is everything AFTER connecting to Scalenow
        // Bd (owner order 2026-12-10). Pre-connect imported history
        // lives in historySummary() as one small card, never in the
        // main numbers.
        return Order::where('business_id', $biz)->where('is_history', false);
    }

    /** The pre-connect store history, as one small summary card. */
    public function historySummary(int $biz): ?array
    {
        $q = Order::where('business_id', $biz)->where('is_history', true);
        $orders = (clone $q)->count();
        if ($orders === 0) {
            return null;
        }

        return [
            'orders' => $orders,
            // Same booked-value definition as everywhere: grand_total
            // with Cancelled excluded.
            'booked_value' => (float) (clone $q)->where('status', '!=', 'Cancelled')->sum('grand_total'),
            'delivered' => (clone $q)->where('status', 'Delivered')->count(),
            'revenue' => (float) (clone $q)->where('status', 'Delivered')->sum('grand_total'),
            'returned' => (clone $q)->where('status', 'Returned')->count(),
            'cancelled' => (clone $q)->where('status', 'Cancelled')->count(),
        ];
    }

    private function onDay($q, string $col, string $dhakaDate)
    {
        return $q->whereBetween($col, DhakaTime::dayBoundsUtc($dhakaDate));
    }

    /** UTC bounds covering the whole Dhaka date range $fromStr..$toStr. */
    private function rangeBounds(string $fromStr, string $toStr): array
    {
        return [DhakaTime::dayBoundsUtc($fromStr)[0], DhakaTime::dayBoundsUtc($toStr)[1]];
    }

    private function inRange($q, string $col, string $fromStr, string $toStr)
    {
        return $q->whereBetween($col, $this->rangeBounds($fromStr, $toStr));
    }

    /**
     * The equal-length window immediately before $fromStr..$toStr —
     * the "Previous" every range figure is compared against.
     *
     * @return array{0: string, 1: string} [prevFrom, prevTo] as Y-m-d
     */
    private function prevRange(string $fromStr, string $toStr): array
    {
        $from = Carbon::parse($fromStr, 'Asia/Dhaka');
        $to = Carbon::parse($toStr, 'Asia/Dhaka');
        $len = (int) $from->diffInDays($to) + 1;
        $prevTo = $from->copy()->subDay();
        $prevFrom = $prevTo->copy()->subDays($len - 1);

        return [$prevFrom->toDateString(), $prevTo->toDateString()];
    }

    /** "1 Dec" for one day, "25 Nov – 1 Dec" for a range (short form). */
    private function rangeShort(string $fromStr, string $toStr): string
    {
        $from = Carbon::parse($fromStr, 'Asia/Dhaka');
        if ($fromStr === $toStr) {
            return $from->format('j M');
        }

        return $from->format('j M').' – '.Carbon::parse($toStr, 'Asia/Dhaka')->format('j M');
    }

    /** "1 Dec 2026" for one day, "25 Nov – 1 Dec 2026" for a range. */
    private function rangeLabel(string $fromStr, string $toStr): string
    {
        $from = Carbon::parse($fromStr, 'Asia/Dhaka');
        if ($fromStr === $toStr) {
            return $from->format('j M Y');
        }

        return $from->format('j M').' – '.Carbon::parse($toStr, 'Asia/Dhaka')->format('j M Y');
    }

    /** @return array{0: float, 1: float} [revenue, profit] of a loaded order collection. */
    private function money($orders): array
    {
        $fin = app(FinanceService::class);
        $settlements = app(SettlementService::class);
        $delivered = $orders->where('status', 'Delivered');
        $delivered->loadMissing('courierMethod');
        $revenue = (float) $delivered->sum('grand_total');
        $costs = (float) $delivered->sum(fn ($o) => $o->items->sum(fn ($i) => $fin->itemUnitCost($i) * $i->qty) + $settlements->committedCharge($o));

        return [$revenue, $revenue - $costs];
    }

    private function pct(float $cur, float $old): ?float
    {
        return $old == 0.0 ? null : round(($cur - $old) / abs($old) * 100, 1);
    }

    // ---------------------------------------------------------------- My Dashboard

    public function myDashboard(int $biz, string $dayStr, string $basis, ?string $toStr = null): array
    {
        // The dashboard anchor is a Dhaka date RANGE (owner order
        // 2026-12-09: "ডেট রেঞ্জ হবে" — a range, not a single date).
        // $dayStr is the range start; $toStr its end (default: the same
        // day, which is exactly the old single-day behaviour and keeps
        // older callers working).
        $col = self::BASES[$basis] ?? 'approved_at';
        $fromStr = $dayStr;
        $toStr = $toStr ?? $dayStr;
        $from = Carbon::parse($fromStr, 'Asia/Dhaka');
        $to = Carbon::parse($toStr, 'Asia/Dhaka');
        $len = (int) $from->diffInDays($to) + 1;
        [$prevFromStr, $prevToStr] = $this->prevRange($fromStr, $toStr);
        $todayStr = DhakaTime::today();
        $todayD = Carbon::parse($todayStr, 'Asia/Dhaka');

        $cohort = fn (string $f, string $t) => $this->inRange($this->base($biz), $col, $f, $t)->with('items.product')->get();
        $kpiFor = function ($orders) {
            [$rev, $profit] = $this->money($orders);

            return ['orders' => $orders->count(), 'revenue' => $rev, 'profit' => $profit];
        };
        $curOrders = $cohort($fromStr, $toStr);
        $cur = $kpiFor($curOrders);
        $old = $kpiFor($cohort($prevFromStr, $prevToStr));
        $kpis = [];
        foreach (['orders', 'revenue', 'profit'] as $k) {
            $kpis[$k] = ['value' => $cur[$k], 'prev' => $old[$k], 'pct' => $this->pct((float) $cur[$k], (float) $old[$k])];
        }

        $sourceLabels = OrderSource::where('business_id', $biz)->pluck('label', 'code');
        // One "booked value" definition everywhere (Round 3 fix
        // batch): a source/channel row's value is the grand_total of
        // its orders with Cancelled EXCLUDED - the same definition
        // PlatformHomeService uses for the platform's Booked figure.
        // Counting Cancelled here made the seller's Orders by Source
        // total higher than the platform's number for the same shop.
        // The count stays the count of orders received.
        $bookedValue = fn ($g) => (float) $g->where('status', '!=', 'Cancelled')->sum('grand_total');
        $srcRows = $curOrders->groupBy('source')
            ->map(fn ($g, $code) => ['label' => $sourceLabels[$code] ?? $code, 'count' => $g->count(), 'value' => $bookedValue($g)])
            ->sortByDesc('count')->values();
        $channelOf = fn (string $code) => match (true) {
            in_array($code, ['FB', 'MESSENGER', 'INSTAGRAM', 'WHATSAPP', 'TIKTOK'], true) => 'Social',
            $code === 'WEB' => 'Website',
            $code === 'DIRECT' => 'Direct',
            default => 'Other',
        };
        $chanRows = $curOrders->groupBy(fn ($o) => $channelOf($o->source))
            ->map(fn ($g, $name) => ['label' => $name, 'count' => $g->count(), 'value' => $bookedValue($g)])
            ->sortByDesc('count')->values();

        // Inflow charts stay created-based by definition: one bar per
        // day across the selected range (single range query, zero N+1).
        $webRows = $this->inRange($this->base($biz), 'created_at', $fromStr, $toStr)
            ->whereIn('source', ['WEB', 'INCOMPLETE_ORDER'])
            ->get(['created_at', 'source']);
        $webByDay = [];
        foreach ($webRows as $r) {
            $dk = $r->created_at->copy()->setTimezone('Asia/Dhaka')->toDateString();
            $webByDay[$dk][$r->source] = ($webByDay[$dk][$r->source] ?? 0) + 1;
        }
        $webSeries = collect(range(0, $len - 1))->map(function ($i) use ($from, $webByDay) {
            $d = $from->copy()->addDays($i);
            $dk = $d->toDateString();

            return [
                'date' => $d->format('M j'),
                'web' => (int) ($webByDay[$dk]['WEB'] ?? 0),
                'inc' => (int) ($webByDay[$dk]['INCOMPLETE_ORDER'] ?? 0),
            ];
        })->all();

        // 30-day trend in ONE query instead of 60 per-day count queries.
        $start30Str = $todayD->copy()->subDays(29)->toDateString();
        $rows30 = $this->inRange($this->base($biz), 'created_at', $start30Str, $todayStr)
            ->get(['created_at', 'shipped_at']);
        $byDay30 = [];
        foreach ($rows30 as $r) {
            $dk = $r->created_at->copy()->setTimezone('Asia/Dhaka')->toDateString();
            $byDay30[$dk]['created'] = ($byDay30[$dk]['created'] ?? 0) + 1;
            if ($r->shipped_at !== null) {
                $byDay30[$dk]['sent'] = ($byDay30[$dk]['sent'] ?? 0) + 1;
            }
        }
        $counts30 = collect(range(29, 0))->map(function ($i) use ($todayD, $byDay30) {
            $d = $todayD->copy()->subDays($i);
            $dk = $d->toDateString();

            return [
                'date' => $d->format('M j'),
                'created' => (int) ($byDay30[$dk]['created'] ?? 0),
                'sent' => (int) ($byDay30[$dk]['sent'] ?? 0),
            ];
        })->all();

        $hourlyFor = function (string $f, string $t) use ($biz) {
            $rows = $this->inRange($this->base($biz), 'created_at', $f, $t)->get(['created_at', 'source', 'status']);
            $mk = fn (callable $fn) => collect(range(0, 23))
                ->map(fn ($h) => $rows->filter(fn ($o) => (int) $o->created_at->copy()->setTimezone('Asia/Dhaka')->format('G') === $h && $fn($o))->count())->all();

            return ['combined' => $mk(fn () => true), 'web' => $mk(fn ($o) => $o->source === 'WEB'), 'inc' => $mk(fn ($o) => $o->source === 'INCOMPLETE_ORDER')];
        };

        $cohortIds = $curOrders->pluck('id');
        $topRows = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.id', $cohortIds)
            ->selectRaw('order_items.name as name, order_items.sku as sku, sum(order_items.qty) as qty')
            ->groupBy('order_items.name', 'order_items.sku')->orderByDesc('qty')->limit(5)->get();
        $returnedQty = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('orders.id', $cohortIds)->where('orders.status', 'Returned')
            ->selectRaw('order_items.sku as sku, sum(order_items.qty) as qty')->groupBy('order_items.sku')->pluck('qty', 'sku');
        $topProducts = $topRows->map(fn ($r) => [
            'name' => $r->name, 'sku' => $r->sku, 'qty' => (int) $r->qty,
            'return_pct' => (float) $r->qty > 0 ? round(((float) ($returnedQty[$r->sku] ?? 0)) / (float) $r->qty * 100, 1) : 0.0,
        ])->all();

        return [
            // Range anchor (from/to are the source of truth; the day*
            // keys below keep their old names for the page's labels,
            // now describing the range / previous range).
            'from' => $fromStr,
            'to' => $toStr,
            'days' => $len,
            'range_label' => $this->rangeLabel($fromStr, $toStr),
            'range_short' => $this->rangeShort($fromStr, $toStr),
            'prev_from' => $prevFromStr,
            'prev_to' => $prevToStr,
            'prev_label' => $this->rangeLabel($prevFromStr, $prevToStr),
            'day' => $toStr,
            'is_today' => $fromStr === $todayStr && $toStr === $todayStr,
            'day_label' => $this->rangeLabel($fromStr, $toStr),
            'day_short' => $this->rangeShort($fromStr, $toStr),
            'prev_short' => $this->rangeShort($prevFromStr, $prevToStr),
            'prev_iso' => $prevToStr,
            'until_hour' => $toStr === $todayStr ? (int) now('Asia/Dhaka')->format('G') : 23,
            'basis' => $basis,
            'kpis' => $kpis,
            'pending_web' => $this->base($biz)->where('status', 'Pending')->where('source', 'WEB')->count(),
            // One cumulative figure (Round 2 finding 20): all-time
            // Delivered revenue, so the seller never has to add the
            // Today and Previous cards by hand. Same Delivered-only
            // definition as every other revenue figure.
            'revenue_all_time' => (float) $this->base($biz)->where('status', 'Delivered')->sum('grand_total'),
            'web_series' => $webSeries,
            'sources' => $srcRows,
            'channels' => $chanRows,
            'counts30' => $counts30,
            'hourly_day' => $hourlyFor($fromStr, $toStr),
            'hourly_prev' => $hourlyFor($prevFromStr, $prevToStr),
            'top_products' => $topProducts,
        ];
    }

    /** Ad spend in a Dhaka date window: the Finance "Ad" expense rows (voided/reversals out). One definition for Overview and Marketing. */
    private function adSpend(int $biz, string $fromStr, string $toStr): float
    {
        return round((float) \App\Models\FinanceTransaction::where('business_id', $biz)->where('type', 'expense')
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereHas('category', fn ($q) => $q->where('name', 'Ad'))
            ->whereDate('txn_date', '>=', $fromStr)->whereDate('txn_date', '<=', $toStr)->sum('amount'), 2);
    }

    // ---------------------------------------------------------------- Overview

    /** The selected Dhaka date range (created_at cohort), compared with the equal-length window before it. */
    public function overview(int $biz, string $fromStr, string $toStr): array
    {
        $win = fn (string $f, string $t) => $this->inRange($this->base($biz), 'created_at', $f, $t);

        $orders = $win($fromStr, $toStr)->with(['items.product', 'courierMethod'])->get();
        [$prevFromStr, $prevToStr] = $this->prevRange($fromStr, $toStr);
        $prevOrders = $win($prevFromStr, $prevToStr)->with('items.product')->get();
        $byStatus = fn (string $s) => $orders->where('status', $s)->count();
        [$rev, $profit] = $this->money($orders);
        [$prevRev] = $this->money($prevOrders);
        $total = $orders->count();
        $cancelled = $byStatus('Cancelled');

        // Courier Cost sits among this tab's range figures, so it is
        // the same created cohort: the rate-card charges of the orders
        // delivered inside the window. (It used to read Finance figures
        // for a single day, so the card silently showed one day's cost
        // next to a whole window's revenue and profit.)
        $courierCost = round((float) $orders->where('status', 'Delivered')
            ->sum(fn (Order $o) => app(SettlementService::class)->committedCharge($o)), 2);
        // All-time, not the date cohort: shipped COD + delivered courier money still owed (SettlementService::pendingCod).
        $pendingCod = app(SettlementService::class)->pendingCod($biz);

        return [
            'received' => $total,
            // The one status this block never reported: a day of only
            // new Pending orders showed Received with every stage at
            // 0 and no number anywhere saying where they sat.
            'pending' => $byStatus('Pending'),
            'approved' => $byStatus('Processing') + $byStatus('Shipped') + $byStatus('Delivered'),
            'processing' => $byStatus('Processing'),
            'shipped' => $byStatus('Shipped'),
            'delivered' => $byStatus('Delivered'),
            'cancelled' => $cancelled,
            'cancelled_pct' => $total > 0 ? (int) round($cancelled / $total * 100) : 0,
            'returned' => $byStatus('Returned'),
            'incomplete' => $byStatus('Incomplete'),
            'web' => $orders->where('source', 'WEB')->count(),
            'revenue' => $rev,
            'revenue_prev' => $prevRev,
            'revenue_pct' => $this->pct($rev, $prevRev),
            'profit' => $profit,
            'ad_spend' => $this->adSpend($biz, $fromStr, $toStr),
            'courier_cost' => $courierCost,
            'pending_cod' => $pendingCod,
            'sent' => $orders->whereNotNull('shipped_at')->count(),
        ];
    }

    // ---------------------------------------------------------------- Decision

    /**
     * Work Inbox health. A "live rule" is a catalog rule that has an
     * evaluator method in WorkInboxService; confidence is the share of
     * live rules with no open task right now.
     */
    public function decision(int $biz): array
    {
        $svc = app(WorkInboxService::class);
        $live = collect(WorkInboxService::catalog())->keys()
            ->filter(fn ($key) => method_exists($svc, 'rule' . str_replace(' ', '', ucwords(str_replace('_', ' ', $key)))))
            ->values();
        $open = WorkTask::where('business_id', $biz)->whereIn('status', WorkTask::OPEN_STATUSES);
        $breaching = (clone $open)->whereIn('rule_key', $live)->distinct()->count('rule_key');
        $openTasks = (clone $open)->count();
        $critical = (clone $open)->where('priority', 'critical')->count();
        $liveCount = $live->count();

        return [
            'confidence' => $liveCount > 0 ? (int) round(($liveCount - $breaching) / $liveCount * 100) : 100,
            'live_rules' => $liveCount,
            'breaching' => $breaching,
            'open_tasks' => $openTasks,
            'critical_open' => $critical,
            'verdict' => $critical > 0 ? 'major' : ($breaching > 0 ? 'some' : 'none'),
        ];
    }

    // ---------------------------------------------------------------- Operations

    /** Open Work Task counts per prototype stuck box + the not-sent-to-courier table. */
    public function operations(int $biz): array
    {
        $open = WorkTask::where('business_id', $biz)->whereIn('status', WorkTask::OPEN_STATUSES);
        $byRules = fn (array $keys) => (clone $open)->whereIn('rule_key', $keys)->count();

        $stuck = [
            ['label' => 'Web orders stuck', 'count' => $byRules(['pending_stuck']), 'rules' => ['pending_stuck']],
            ['label' => 'RTS not sent', 'count' => $byRules(['ready_to_ship']), 'rules' => ['ready_to_ship']],
            ['label' => 'Courier hold', 'count' => $byRules(['courier_hold']), 'rules' => ['courier_hold']],
            ['label' => 'Pending return', 'count' => $byRules(['return_undecided']), 'rules' => ['return_undecided']],
            ['label' => 'Shipped too long', 'count' => $byRules(['shipped_stuck']), 'rules' => ['shipped_stuck']],
            ['label' => 'Callback missed', 'count' => $byRules(['callback_missed']), 'rules' => ['callback_missed']],
            ['label' => 'Unassigned work', 'count' => (clone $open)->where('assignee_mode', 'pool')->whereNull('assignee_user_id')->count(), 'assignee' => 'pool'],
            ['label' => 'Chat follow-up', 'count' => $byRules(['ai_handover', 'window_closing', 'ai_draft_stuck', 'comment_reply']), 'rules' => ['ai_handover', 'window_closing', 'ai_draft_stuck', 'comment_reply']],
            ['label' => 'Warranty overdue', 'count' => $byRules(['warranty_overdue']), 'rules' => ['warranty_overdue']],
            ['label' => 'Courier issue', 'count' => $byRules(['booking_failing', 'parcel_lost_damaged']), 'rules' => ['booking_failing', 'parcel_lost_damaged']],
        ];

        $notSentQ = $this->base($biz)->whereIn('status', ['Pending', 'Processing']);
        $notSentTotal = (clone $notSentQ)->count();
        $rows = (clone $notSentQ)->latest()->limit(5)->get()
            ->map(fn ($o) => ['invoice' => $o->invoice_no, 'name' => $o->customer_name,
                'courier' => $o->delivery_method ? strtolower(strtok($o->delivery_method, ' ')) : '-', 'status' => $o->status]);
        $couriers = (clone $notSentQ)->whereNotNull('delivery_method')->pluck('delivery_method')
            ->map(fn ($m) => strtolower(strtok($m, ' ')))->unique()->values();

        return ['stuck' => $stuck, 'not_sent_total' => $notSentTotal, 'courier_rows' => $rows, 'couriers' => $couriers];
    }

    // ---------------------------------------------------------------- Products

    public function products(int $biz, string $fromStr, string $toStr): array
    {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);

        $soldWin = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.business_id', $biz)->where('orders.is_history', false)->where('orders.status', '!=', 'Cancelled')
            ->whereBetween('orders.created_at', [$fromUtc, $toUtc])
            ->selectRaw('order_items.name as name, sum(order_items.qty) as qty')
            ->groupBy('order_items.name')->orderByDesc('qty')->limit(8)->get()
            ->map(fn ($r) => ['name' => $r->name, 'qty' => (int) $r->qty])->all();

        $soldAll = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.business_id', $biz)->where('orders.is_history', false)->where('orders.status', '!=', 'Cancelled')
            ->selectRaw('order_items.product_id as pid, sum(order_items.qty) as qty')
            ->groupBy('order_items.product_id')->pluck('qty', 'pid');

        $products = Product::where('business_id', $biz)->where('is_active', true)->get();
        $low = $products->filter(function ($p) use ($soldAll) {
            // The one availability definition (combo = components,
            // else own stock minus reservations).
            $available = $p->available();

            return $available <= (int) $p->alert_qty || (int) ($soldAll[$p->id] ?? 0) === 0;
        })->map(fn ($p) => [
            'name' => $p->name,
            'stock' => $p->available(),
            'sold' => (int) ($soldAll[$p->id] ?? 0),
        ])->sortBy('stock')->values()->take(10)->all();

        return [
            'top' => $soldWin,
            'low_rows' => $low,
            'low_total_stock' => (int) $products->sum(fn ($p) => $p->available()),
            'low_count' => (int) $products->filter(fn ($p) => $p->available() <= (int) $p->alert_qty)->count(),
            'total_sold' => (int) $soldAll->sum(),
        ];
    }

    // ---------------------------------------------------------------- Marketing

    public function marketing(int $biz, string $fromStr, string $toStr): array
    {
        $from = Carbon::parse($fromStr, 'Asia/Dhaka');
        $to = Carbon::parse($toStr, 'Asia/Dhaka');
        $len = (int) $from->diffInDays($to) + 1;

        // Profit bars: one per day for ranges up to two weeks; longer
        // ranges bucket by week (label = the week's first day) so the
        // chart stays readable.
        if ($len <= 14) {
            $profitDays = collect(range(0, $len - 1))->map(function ($i) use ($biz, $from) {
                $d = $from->copy()->addDays($i);
                $orders = $this->onDay($this->base($biz), 'created_at', $d->toDateString())->with('items.product')->get();
                [, $profit] = $this->money($orders);

                return ['label' => $d->format('M j'), 'profit' => $profit];
            })->all();
        } else {
            $profitDays = collect(range(0, (int) ceil($len / 7) - 1))->map(function ($w) use ($biz, $from, $to) {
                $start = $from->copy()->addDays($w * 7);
                $end = $start->copy()->addDays(6);
                if ($end->gt($to)) {
                    $end = $to->copy();
                }
                $orders = $this->inRange($this->base($biz), 'created_at', $start->toDateString(), $end->toDateString())->with('items.product')->get();
                [, $profit] = $this->money($orders);

                return ['label' => $start->format('M j'), 'profit' => $profit];
            })->all();
        }

        $rows = $this->inRange($this->base($biz), 'created_at', $fromStr, $toStr)->get(['created_at']);
        $hours = collect(range(0, 23))
            ->map(fn ($h) => $rows->filter(fn ($o) => (int) $o->created_at->copy()->setTimezone('Asia/Dhaka')->format('G') === $h)->count())->all();

        return [
            'profit_days' => $profitDays,
            // Same Ad expense as Overview (a hard-coded 0 here made the
            // two tabs disagree), and revenue from ads under the Ads
            // module's own definition (MetaAdsService::adOrders):
            // Delivered, post-connect, an ad source / fbclid / ad utm -
            // bounded to the selected range instead of a fixed window.
            'ad_spend' => $this->adSpend($biz, $fromStr, $toStr),
            'ad_revenue' => round((float) $this->inRange($this->base($biz)->where('status', 'Delivered'), 'created_at', $fromStr, $toStr)
                ->where(function ($q) {
                    $q->whereIn('source', ['FB', 'INSTAGRAM', 'IG', 'TIKTOK'])
                        ->orWhere(fn ($w) => $w->whereNotNull('fbclid')->where('fbclid', '!=', ''))
                        ->orWhereRaw("lower(coalesce(utm_source, '')) in ('facebook','meta','instagram','tiktok','google')");
                })->sum('grand_total'), 2),
            'heatmap_hours' => $hours,
            'heatmap_weekday' => $len === 1 ? $from->format('l') : $this->rangeShort($fromStr, $toStr),
        ];
    }

    // ---------------------------------------------------------------- Customers & Team

    public function team(int $biz, string $fromStr, string $toStr): array
    {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);

        // Aligned with ReportsController::employeeData(): attribute processed
        // orders to when they were approved (COALESCE approved_at, created_at),
        // not updated_at (so courier webhooks never re-credit old orders today).
        $byAgent = $this->base($biz)->whereNotNull('processed_by')
            ->whereRaw('COALESCE(approved_at, created_at) BETWEEN ? AND ?', [$fromUtc, $toUtc])->get()
            ->groupBy('processed_by');
        $names = User::whereIn('id', $byAgent->keys())->pluck('name', 'id');
        $agents = $byAgent->map(function ($orders, $uid) use ($names) {
            $processed = $orders->count();
            $still = $orders->where('status', 'Processing')->count();

            return [
                'name' => $names[$uid] ?? '-',
                'processed' => $processed,
                'processing_pct' => $processed > 0 ? (int) round($still / $processed * 100) : 0,
                // Revenue is Delivered-only — the one definition used by
                // money(), Finance and every other "revenue" figure.
                'revenue' => (float) $orders->where('status', 'Delivered')->sum('grand_total'),
            ];
        })->sortByDesc('processed')->values()
            ->map(fn ($a, $i) => ['rank' => $i + 1] + $a)->all();

        $customers = Customer::where('business_id', $biz)->get();
        $orderCounts = $this->base($biz)->whereNotNull('customer_id')
            ->selectRaw('customer_id, count(*) as c')->groupBy('customer_id')->pluck('c', 'customer_id');
        $repeat = $customers->filter(fn ($c) => (int) ($orderCounts[$c->id] ?? 0) >= 2)->count();
        $one = $customers->filter(fn ($c) => (int) ($orderCounts[$c->id] ?? 0) === 1)->count();
        $none = $customers->count() - $repeat - $one;
        $districts = $customers->groupBy(fn ($c) => trim((string) $c->district) !== '' ? trim((string) $c->district) : 'Unknown')
            ->map->count()->sortDesc();
        $topDistrict = $districts->keys()->first() ?? 'Unknown';

        return [
            'agents' => $agents,
            'customers' => [
                'total' => $customers->count(),
                'repeat' => $repeat,
                'one' => $one,
                'none' => $none,
                'repeat_rate' => $customers->count() > 0 ? round($repeat / $customers->count() * 100, 1) : 0.0,
                'district_label' => $topDistrict,
                'district_count' => (int) ($districts[$topDistrict] ?? 0),
            ],
        ];
    }

    // ---------------------------------------------------------------- Activity

    public function activity(int $biz, string $fromStr, string $toStr): array
    {
        // Activities AND status history: approve / ship / deliver /
        // return write a history row only (one action, one timeline
        // entry on the order page), so an activities-only feed heard
        // about intake and then never moved again - the seller worked
        // all day and the dashboard's activity read stale.
        $activities = OrderActivity::query()
            ->join('orders', 'orders.id', '=', 'order_activities.order_id')
            ->where('orders.business_id', $biz)->where('orders.is_history', false)
            ->orderByDesc('order_activities.created_at')->orderByDesc('order_activities.id')->limit(12)
            ->get(['order_activities.text', 'order_activities.created_at', 'orders.invoice_no'])
            ->map(fn ($a) => ['text' => $a->text, 'invoice' => $a->invoice_no, 'at' => $a->created_at]);
        $moves = \App\Models\OrderStatusHistory::query()
            ->join('orders', 'orders.id', '=', 'order_status_history.order_id')
            ->where('orders.business_id', $biz)->where('orders.is_history', false)
            ->orderByDesc('order_status_history.created_at')->orderByDesc('order_status_history.id')->limit(12)
            ->get(['order_status_history.from_status', 'order_status_history.to_status',
                'order_status_history.note', 'order_status_history.created_at', 'orders.invoice_no'])
            ->map(fn ($h) => [
                'text' => ($h->from_status ? $h->from_status.' → '.$h->to_status : 'Order created · '.$h->to_status)
                    .($h->note ? ' · '.$h->note : ''),
                'invoice' => $h->invoice_no, 'at' => $h->created_at,
            ]);
        $feed = $activities->concat($moves)
            ->sortByDesc(fn ($r) => $r['at']?->timestamp ?? 0)->take(12)->values()
            ->map(fn ($r) => ['text' => $r['text'], 'invoice' => $r['invoice'],
                'when' => DhakaTime::fmt($r['at'], 'j M, g:i A')])->all();

        return [
            'feed' => $feed,
            'web_day' => $this->inRange($this->base($biz)->where('source', 'WEB'), 'created_at', $fromStr, $toStr)->count(),
            'inc_day' => $this->inRange($this->base($biz)->where('source', 'INCOMPLETE_ORDER'), 'created_at', $fromStr, $toStr)->count(),
            'created_day' => $this->inRange($this->base($biz), 'created_at', $fromStr, $toStr)->count(),
            // Same definition as Overview/counts30: orders created in
            // the period that were handed to a courier (shipped_at set).
            'sent_day' => $this->inRange($this->base($biz)->whereNotNull('shipped_at'), 'created_at', $fromStr, $toStr)->count(),
        ];
    }

    // ---------------------------------------------------------------- Note 26: Daily Accounting Summary ("আজকের হিসাব")

    /**
     * One-glance daily cash, sales, due, outflow, profit & net-cash-in-hand
     * summary for the selected Dhaka date range (Note 26), tied 100% to
     * Orders, FinanceTransactions, and FinanceReportingService.
     */
    public function dailySummary(int $biz, string $fromStr, string $toStr): array
    {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);
        $fin = app(FinanceService::class);
        $reporting = app(FinanceReportingService::class);
        $settlements = app(SettlementService::class);

        $delivered = $this->base($biz)
            ->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$fromUtc, $toUtc])
            ->with(['items.product', 'courierMethod'])
            ->orderByDesc('id')
            ->get();

        $salesTotal = round((float) $delivered->sum('grand_total'), 2);
        $salesOrdersCount = $delivered->count();
        $salesUnitsCount = (int) $delivered->sum(fn ($o) => (int) $o->items->sum('qty'));
        $posOrdersCount = $delivered->where('source', 'POS')->count();
        $webOrdersCount = $salesOrdersCount - $posOrdersCount;

        // Real money inflows & outflows from FinanceTransaction (excluding internal transfers/voided/reversals)
        $hasFin = \Illuminate\Support\Facades\Schema::hasTable('finance_transactions');
        $inTxns = $hasFin
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->orderByDesc('txn_date')->orderByDesc('id')
                ->get()
            : collect();

        $outTxns = $hasFin
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'out')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->orderByDesc('txn_date')->orderByDesc('id')
                ->get()
            : collect();

        $posReceived = 0.0;
        $webReceived = 0.0;
        $otherReceived = 0.0;
        foreach ($inTxns as $t) {
            $amt = (float) $t->amount;
            $src = strtolower((string) ($t->source ?? ''));
            $typ = strtolower((string) ($t->type ?? ''));
            if (in_array($src, ['pos', 'pos_due'], true) || in_array($typ, ['pos_sale', 'pos_due'], true)) {
                $posReceived += $amt;
            } elseif (
                in_array($src, ['order', 'order_advance', 'delivery', 'courier', 'courier_settlement', 'cod'], true)
                || in_array($typ, ['advance', 'cod_received', 'courier_payout'], true)
                || ($t->ref_type === 'order' && $t->ref_id)
            ) {
                $webReceived += $amt;
            } else {
                $otherReceived += $amt;
            }
        }
        $cashIn = round($posReceived + $webReceived + $otherReceived, 2);

        // Customer due on delivered orders in this period
        $orderIds = $delivered->pluck('id')->all();
        $paidByOrder = ($hasFin && $orderIds !== [])
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('ref_type', 'order')
                ->whereIn('ref_id', $orderIds)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->selectRaw('ref_id, SUM(amount) as paid')
                ->groupBy('ref_id')
                ->pluck('paid', 'ref_id')
            : collect();

        $dueOrders = [];
        $customerDue = 0.0;
        foreach ($delivered as $o) {
            $gt = (float) $o->grand_total;
            $paid = $o->source === 'POS'
                ? min($gt, max((float) $o->advance, (float) ($paidByOrder[$o->id] ?? 0)))
                : min($gt, max((float) ($paidByOrder[$o->id] ?? 0), (float) $o->advance));
            $due = round(max(0.0, $gt - $paid), 2);
            if ($due > 0.005) {
                $customerDue += $due;
                $dueOrders[] = [
                    'id' => $o->id,
                    'invoice' => $o->invoice_no,
                    'channel' => $o->source === 'POS' ? 'POS' : 'Web',
                    'customer' => $o->customer_name,
                    'due' => $due,
                ];
            }
        }
        $customerDue = round($customerDue, 2);

        // Outflows split: Supplier payments vs Operating expenses
        $supplierPaid = 0.0;
        $supplierAmounts = [];
        $opexPaid = 0.0;
        foreach ($outTxns as $t) {
            $amt = (float) $t->amount;
            $src = strtolower((string) ($t->source ?? ''));
            if ($src === 'purchase' || $src === 'supplier') {
                $supplierPaid += $amt;
                $supplierAmounts[] = round($amt, 2);
            } else {
                $opexPaid += $amt;
            }
        }
        $cashOut = round($supplierPaid + $opexPaid, 2);

        // Exact P&L tied to FinanceReportingService
        $pnl = $reporting->profitAndLoss($biz, $fromUtc, $toUtc);
        $profit = round((float) $pnl['net_profit'], 2);
        $cogs = round((float) $pnl['cogs'], 2);
        $courierCost = round((float) $pnl['courier_charges'], 2);
        $opexPnl = round((float) $pnl['total_operating_expenses'], 2);

        $netCashHand = round($cashIn - $cashOut, 2);
        $cashPos = $reporting->cashPosition($biz);

        return [
            'from' => $fromStr,
            'to' => $toStr,
            'is_today' => $fromStr === DhakaTime::today() && $toStr === DhakaTime::today(),
            'range_label' => $this->rangeLabel($fromStr, $toStr),
            'sales_total' => $salesTotal,
            'sales_orders_count' => $salesOrdersCount,
            'sales_units_count' => $salesUnitsCount,
            'pos_orders_count' => $posOrdersCount,
            'web_orders_count' => $webOrdersCount,
            'cash_in' => $cashIn,
            'pos_received' => round($posReceived, 2),
            'web_received' => round($webReceived, 2),
            'other_received' => round($otherReceived, 2),
            'customer_due' => $customerDue,
            'due_orders' => array_slice($dueOrders, 0, 5),
            'due_orders_count' => count($dueOrders),
            'cash_out' => $cashOut,
            'supplier_paid' => round($supplierPaid, 2),
            'supplier_amounts' => array_slice(array_reverse($supplierAmounts), 0, 6),
            'opex_paid' => round($opexPaid, 2),
            'profit' => $profit,
            'cogs' => $cogs,
            'courier_cost' => $courierCost,
            'opex_pnl' => $opexPnl,
            'net_cash_hand' => $netCashHand,
            'total_till_balance' => round((float) ($cashPos['total_active'] ?? 0), 2),
        ];
    }

    // ---------------------------------------------------------------- Note 27: Multi-tier P&L Statement (Today & Yesterday)

    /**
     * Multi-tier Profit & Loss card data for Seller Dashboard (Today + Yesterday),
     * enriched with exact quantity and unit price/cost breakdowns.
     */
    public function dashboardPnlPair(int $biz): array
    {
        $today = DhakaTime::today();
        $yesterday = Carbon::parse($today, 'Asia/Dhaka')->subDay()->toDateString();

        return [
            'today' => $this->buildSingleDayPnl($biz, $today, 'today'),
            'yesterday' => $this->buildSingleDayPnl($biz, $yesterday, 'yesterday'),
        ];
    }

    private function buildSingleDayPnl(int $biz, string $dayStr, string $preset): array
    {
        [$fromUtc, $toUtc] = DhakaTime::dayBoundsUtc($dayStr);
        $reporting = app(FinanceReportingService::class);
        $fin = app(FinanceService::class);
        $pnl = $reporting->profitAndLoss($biz, $fromUtc, $toUtc);
        $buckets = $pnl['operating_expenses_by_category'];

        $delivered = $this->base($biz)
            ->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$fromUtc, $toUtc])
            ->with('items.product')
            ->get();

        $ordersCount = $delivered->count();
        $unitsSold = 0;
        $byProduct = [];
        foreach ($delivered as $o) {
            foreach ($o->items as $it) {
                $qty = (int) $it->qty;
                $unitsSold += $qty;
                $key = ($it->product_id ?: $it->name);
                if (! isset($byProduct[$key])) {
                    $byProduct[$key] = [
                        'name' => $it->name,
                        'qty' => 0,
                        'revenue' => 0.0,
                        'cost' => 0.0,
                    ];
                }
                $byProduct[$key]['qty'] += $qty;
                $byProduct[$key]['revenue'] += (float) $it->price * $qty;
                $byProduct[$key]['cost'] += $fin->itemUnitCost($it) * $qty;
            }
        }
        $topItems = collect($byProduct)
            ->sortByDesc('revenue')
            ->take(4)
            ->map(fn ($r) => [
                'name' => $r['name'],
                'qty' => $r['qty'],
                'unit_price' => $r['qty'] > 0 ? round($r['revenue'] / $r['qty'], 2) : 0.0,
                'revenue' => round($r['revenue'], 2),
                'unit_cost' => $r['qty'] > 0 ? round($r['cost'] / $r['qty'], 2) : 0.0,
                'cost' => round($r['cost'], 2),
            ])
            ->values()->all();

        $courierParcels = $delivered->filter(fn ($o) => $o->source !== 'POS')->count();
        $rev = (float) $pnl['revenue'];
        $cogs = (float) $pnl['cogs'];

        $tiers = [
            [
                'key' => 'revenue',
                'label' => __('Delivered sales'),
                'amount' => $rev,
                'kind' => 'in',
                'orders_count' => $ordersCount,
                'units_count' => $unitsSold,
                'avg_unit_amount' => $unitsSold > 0 ? round($rev / $unitsSold, 2) : 0.0,
                'top_items' => $topItems,
                'ledger_section' => 'sales',
            ],
            [
                'key' => 'cogs',
                'label' => __('Product cost (COGS)'),
                'amount' => -$cogs,
                'kind' => 'out',
                'orders_count' => $ordersCount,
                'units_count' => $unitsSold,
                'avg_unit_amount' => $unitsSold > 0 ? round($cogs / $unitsSold, 2) : 0.0,
                'ledger_section' => 'profit',
            ],
            ['key' => 'gross_profit', 'label' => __('Gross profit'), 'amount' => (float) $pnl['gross_profit'], 'kind' => 'subtotal'],
            [
                'key' => 'courier',
                'label' => __('Courier charges'),
                'amount' => -(float) $pnl['courier_charges'],
                'kind' => 'out',
                'orders_count' => $courierParcels,
                'ledger_section' => 'courier',
            ],
            ['key' => 'rto', 'label' => __('Return loss (RTO)'), 'amount' => -(float) $pnl['rto_loss'], 'kind' => 'out', 'ledger_section' => 'orders'],
            ['key' => 'contribution', 'label' => __('Contribution margin'), 'amount' => (float) $pnl['contribution_margin'], 'kind' => 'subtotal'],
            ['key' => 'ads', 'label' => __('Ad cost'), 'amount' => -(float) $buckets['ads'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'salary', 'label' => __('Staff salary'), 'amount' => -(float) $buckets['salary'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'packaging', 'label' => __('Packaging'), 'amount' => -(float) $buckets['packaging'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'rent', 'label' => __('Rent & utilities'), 'amount' => -(float) $buckets['rent'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'sms', 'label' => __('SMS cost'), 'amount' => -(float) $buckets['sms'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'other_opex', 'label' => __('Other operating expenses'), 'amount' => -(float) $buckets['other'], 'kind' => 'opex', 'ledger_section' => 'expenses'],
            ['key' => 'other_income', 'label' => __('Other income'), 'amount' => (float) $pnl['other_income'], 'kind' => 'in', 'ledger_section' => 'cash_in'],
            ['key' => 'net_profit', 'label' => __('Net profit'), 'amount' => (float) $pnl['net_profit'], 'kind' => 'total'],
        ];

        return [
            'day' => $dayStr,
            'preset' => $preset,
            'label' => $this->rangeLabel($dayStr, $dayStr),
            'orders_count' => $ordersCount,
            'units_count' => $unitsSold,
            'revenue' => $rev,
            'net_profit' => (float) $pnl['net_profit'],
            'margin_pct' => (int) ($pnl['margin_pct'] ?? 0),
            'tiers' => $tiers,
        ];
    }

    // ---------------------------------------------------------------- Notes 26 & 27: Dedicated Ledger Drill-Down Data

    public function ledgerDrilldown(int $biz, string $fromStr, string $toStr, string $channel = 'all'): array
    {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);
        $fin = app(FinanceService::class);
        $settlements = app(SettlementService::class);
        $summary = $this->dailySummary($biz, $fromStr, $toStr);

        $ordersQuery = $this->base($biz)
            ->where(function ($q) use ($fromUtc, $toUtc) {
                $q->whereBetween('created_at', [$fromUtc, $toUtc])
                    ->orWhere(fn ($w) => $w->where('status', 'Delivered')->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$fromUtc, $toUtc]));
            })
            ->with(['items.product', 'courierMethod'])
            ->orderByDesc('id');

        if ($channel === 'pos') {
            $ordersQuery->where('source', 'POS');
        } elseif ($channel === 'web') {
            $ordersQuery->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'POS'));
        }

        $orders = $ordersQuery->limit(250)->get();
        $orderIds = $orders->pluck('id')->all();

        $hasFin = \Illuminate\Support\Facades\Schema::hasTable('finance_transactions');
        $paidByOrder = ($hasFin && $orderIds !== [])
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('ref_type', 'order')
                ->whereIn('ref_id', $orderIds)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->selectRaw('ref_id, SUM(amount) as paid')
                ->groupBy('ref_id')
                ->pluck('paid', 'ref_id')
            : collect();

        $orderRows = $orders->map(function (Order $o) use ($fin, $settlements, $paidByOrder) {
            $gt = (float) $o->grand_total;
            $paid = $o->source === 'POS'
                ? min($gt, max((float) $o->advance, (float) ($paidByOrder[$o->id] ?? 0)))
                : min($gt, max((float) ($paidByOrder[$o->id] ?? 0), (float) $o->advance));
            $due = round(max(0.0, $gt - $paid), 2);
            $cogs = round((float) $o->items->sum(fn ($i) => $fin->itemUnitCost($i) * (int) $i->qty), 2);
            $courier = round((float) $settlements->committedCharge($o), 2);
            $profit = $o->status === 'Delivered' ? round($gt - $cogs - $courier, 2) : 0.0;

            return [
                'id' => $o->id,
                'invoice' => $o->invoice_no,
                'date' => DhakaTime::fmt($o->delivered_at ?? $o->created_at, 'j M Y'),
                'time' => DhakaTime::fmt($o->delivered_at ?? $o->created_at, 'g:i A'),
                'channel' => $o->source === 'POS' ? 'POS' : 'Web',
                'source' => $o->source ?: 'DIRECT',
                'customer_name' => $o->customer_name ?: 'Walk-in',
                'customer_phone' => $o->customer_phone ?: '',
                'status' => $o->status,
                'total_qty' => (int) $o->items->sum('qty'),
                'items' => $o->items->map(fn ($i) => [
                    'name' => $i->name,
                    'sku' => $i->sku,
                    'qty' => (int) $i->qty,
                    'price' => round((float) $i->price, 2),
                    'cost' => round($fin->itemUnitCost($i), 2),
                    'line_total' => round((float) $i->price * (int) $i->qty, 2),
                    'line_cost' => round($fin->itemUnitCost($i) * (int) $i->qty, 2),
                ])->values()->all(),
                'grand_total' => round($gt, 2),
                'paid_amount' => round($paid, 2),
                'due_amount' => $due,
                'cogs' => $cogs,
                'courier_charge' => $courier,
                'profit' => $profit,
            ];
        })->values()->all();

        $inflows = $hasFin
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->orderByDesc('txn_date')->orderByDesc('id')
                ->limit(250)->get()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'date' => (string) $t->txn_date?->toDateString(),
                    'source' => $t->source ?: $t->type,
                    'category' => $t->category?->name ?? ucfirst((string) ($t->source ?: 'Income')),
                    'description' => $t->note ?: ($t->category?->name ?? 'Payment received'),
                    'account' => $t->account?->name ?? 'Cash',
                    'order_id' => $t->ref_type === 'order' ? $t->ref_id : null,
                    'amount' => round((float) $t->amount, 2),
                ])->values()->all()
            : [];

        $outflows = $hasFin
            ? \App\Models\FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'out')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->orderByDesc('txn_date')->orderByDesc('id')
                ->limit(250)->get()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'date' => (string) $t->txn_date?->toDateString(),
                    'kind' => in_array(strtolower((string) $t->source), ['purchase', 'supplier'], true) ? 'Supplier Payment' : 'Operating Expense',
                    'source' => $t->source ?: $t->type,
                    'category' => $t->category?->name ?? (in_array(strtolower((string) $t->source), ['purchase', 'supplier'], true) ? 'Supplier Payment' : 'Expense'),
                    'description' => $t->note ?: ($t->category?->name ?? 'Cash outflow'),
                    'account' => $t->account?->name ?? 'Cash',
                    'amount' => round((float) $t->amount, 2),
                ])->values()->all()
            : [];

        return [
            'summary' => $summary,
            'orders' => $orderRows,
            'inflows' => $inflows,
            'outflows' => $outflows,
        ];
    }
}
