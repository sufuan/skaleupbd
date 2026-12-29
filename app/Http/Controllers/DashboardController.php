<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\DashboardStatsService;
use App\Services\DashboardSummaryService;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private DashboardStatsService $stats,
        private DashboardSummaryService $summary,
    ) {}

    /**
     * Every number comes from DashboardStatsService (one definition each).
     * The selected Dhaka date RANGE (?from=&to=) anchors every
     * date-sensitive block: the My Dashboard cohort, Overview, Products,
     * Marketing, Agent Performance and the Activity counts all read the
     * same range, and each "Previous" figure is the equal-length window
     * right before it. Decision and Operations are current-state views
     * (open work right now) and ignore the range. A lone ?day= still
     * works and means that single day. The counting basis
     * (?basis= approved|created|courier) applies to the My Dashboard
     * KPI row, Orders by Source and Top Selling Products.
     */
    public function index(Request $request): Response
    {
        // ধাপ ৩: one /dashboard, two faces. A platform admin who is
        // not viewing a shop gets Platform Home (the platform
        // aggregates, one definition in PlatformHomeService - the
        // same data /admin renders). Sellers, and an admin inside a
        // shop through view-as-seller, get the shop face for the
        // resolved shop.
        if (\App\Support\ShopContext::isPlatformContext($request)) {
            return Inertia::render('Platform/Dashboard', app(\App\Services\PlatformHomeService::class)->dashboardData());
        }

        $biz = \App\Support\ShopContext::id($request);
        $validDay = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $today = DhakaTime::today();
        $fromStr = $validDay($request->query('from'));
        $toStr = $validDay($request->query('to'));
        if ($fromStr === null && $toStr === null) {
            // Compat: a lone ?day= (old bookmarks) is a one-day range.
            $fromStr = $toStr = $validDay($request->query('day')) ?? $today;
        }
        $fromStr ??= $toStr;
        $toStr ??= $fromStr;
        if ($fromStr > $toStr) {
            [$fromStr, $toStr] = [$toStr, $fromStr];
        }
        if ($toStr > $today) {
            $toStr = $today;
        }
        if ($fromStr > $toStr) {
            $fromStr = $toStr;
        }
        // At most a quarter on one screen: a longer ask pulls the
        // start forward instead of failing.
        $fromC = Carbon::parse($fromStr, 'Asia/Dhaka');
        $toC = Carbon::parse($toStr, 'Asia/Dhaka');
        if ($fromC->diffInDays($toC) > 91) {
            $fromStr = $toC->copy()->subDays(91)->toDateString();
        }
        $basis = array_key_exists((string) $request->query('basis'), DashboardStatsService::BASES)
            ? (string) $request->query('basis') : 'approved';

        return Inertia::render('Dashboard', [
            'billing' => (function () use ($biz) {
                if (! $biz || ! \Illuminate\Support\Facades\Schema::hasTable('business_wallets')) {
                    return null;
                }
                $tokens = app(\App\Services\TokenService::class);
                $wallet = $tokens->wallet($biz);
                $endingSoon = ($wallet?->cycle_end && $wallet->cycle_end->isFuture() && $wallet->cycle_end->lte(now()->addDays(3)))
                    || ($wallet?->wallet_expires_at && $wallet->wallet_expires_at->isFuture() && $wallet->wallet_expires_at->lte(now()->addDays(3)));

                return [
                    'balance' => $tokens->balance($biz),
                    'points_per_order' => $tokens->pointsPerOrder(),
                    'blocked' => $tokens->blocked($biz),
                    'low' => $tokens->isLow($biz),
                    'ending_soon' => (bool) $endingSoon,
                    'cycle_end' => DhakaTime::fmt($wallet?->cycle_end, 'd M Y'),
                    'wallet_expires_at' => DhakaTime::fmt($wallet?->wallet_expires_at, 'd M Y'),
                ];
            })(),
            'my' => $this->stats->myDashboard($biz, $fromStr, $basis, $toStr),
            'summary' => $this->summary->build($biz, $fromStr, $toStr),
            'dailySummary' => $this->stats->dailySummary($biz, $fromStr, $toStr),
            'dashboardPnl' => $this->stats->dashboardPnlPair($biz),
            'history' => $this->stats->historySummary($biz),
            'ov' => $this->stats->overview($biz, $fromStr, $toStr),
            'dc' => $this->stats->decision($biz),
            'ops' => $this->stats->operations($biz),
            'prod' => $this->stats->products($biz, $fromStr, $toStr),
            'mkt' => $this->stats->marketing($biz, $fromStr, $toStr),
            'team' => $this->stats->team($biz, $fromStr, $toStr),
            'act' => $this->stats->activity($biz, $fromStr, $toStr),
        ]);
    }

    /** Server-side searchable, filterable, paginated Live Stock & Product endpoint. */
    public function stock(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = \App\Support\ShopContext::id($request);
        $today = DhakaTime::today();
        $validDay = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $fromStr = $validDay($request->query('from')) ?? $today;
        $toStr = $validDay($request->query('to')) ?? $fromStr;
        if ($fromStr > $toStr) {
            [$fromStr, $toStr] = [$toStr, $fromStr];
        }
        if ($toStr > $today) {
            $toStr = $today;
        }
        if ($fromStr > $toStr) {
            $fromStr = $toStr;
        }

        $search = trim((string) $request->query('search', ''));
        $filter = (string) $request->query('filter', 'all');
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(50, (int) $request->query('per_page', 10)));

        return response()->json(
            $this->summary->liveStockTable($biz, $fromStr, $toStr, $search, $filter, $page, $perPage)
        );
    }

    /** Earning Reports are loaded only when asked for (prototype behaviour). */
    public function earnings(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = \App\Support\ShopContext::id($request);
        // Months are Dhaka calendar months, like every other money figure:
        // whereYear/whereMonth on the stored UTC instants would put the
        // first six Dhaka hours of each month into the previous month.
        $year = (int) now('Asia/Dhaka')->format('Y');
        $from = Carbon::parse("{$year}-01-01", 'Asia/Dhaka')->startOfDay()->utc();
        $to = Carbon::parse("{$year}-12-31", 'Asia/Dhaka')->endOfDay()->utc();
        $orders = Order::where('business_id', $biz)->where('is_history', false)->where('status', 'Delivered')
            ->whereBetween('created_at', [$from, $to])->with(['items.product', 'courierMethod'])->get();
        $fin = app(\App\Services\FinanceService::class);
        // Courier rate-card charge, never the customer's delivery charge
        // (DashboardStatsService::money, money cycle 2026-12-21).
        $settlements = app(\App\Services\SettlementService::class);
        $months = collect(range(1, 12))->map(function ($m) use ($orders, $fin, $settlements) {
            $inMonth = $orders->filter(fn ($o) => (int) $o->created_at->copy()->setTimezone('Asia/Dhaka')->format('n') === $m);
            $revenue = (float) $inMonth->sum('grand_total');
            $costs = (float) $inMonth->sum(fn ($o) => $o->items->sum(fn ($i) => $fin->itemUnitCost($i) * $i->qty) + $settlements->committedCharge($o));

            return ['label' => date('M', mktime(0, 0, 0, $m, 1)), 'revenue' => $revenue, 'profit' => $revenue - $costs];
        })->all();

        return response()->json(['year' => $year, 'months' => $months]);
    }

    /**
     * Notes 26 & 27: Dedicated unlisted drill-down page opened when clicking any
     * card in "Today's Summary" or any Source link in Multi-tier Profit & Loss.
     */
    public function ledger(Request $request): Response
    {
        $biz = \App\Support\ShopContext::id($request);
        $today = DhakaTime::today();
        $nowDhaka = Carbon::parse($today, 'Asia/Dhaka');
        $validDay = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;

        $preset = (string) $request->query('preset', '');
        $fromStr = $validDay($request->query('from'));
        $toStr = $validDay($request->query('to'));

        if ($fromStr && $toStr && ! in_array($preset, ['today', 'yesterday', '7d', '30d', 'month'], true)) {
            if ($fromStr > $toStr) {
                [$fromStr, $toStr] = [$toStr, $fromStr];
            }
            $preset = 'custom';
        } else {
            if (! in_array($preset, ['today', 'yesterday', '7d', '30d', 'month'], true)) {
                $preset = 'today';
            }
            [$fromStr, $toStr] = match ($preset) {
                'yesterday' => [$nowDhaka->copy()->subDay()->toDateString(), $nowDhaka->copy()->subDay()->toDateString()],
                '7d' => [$nowDhaka->copy()->subDays(6)->toDateString(), $today],
                '30d' => [$nowDhaka->copy()->subDays(29)->toDateString(), $today],
                'month' => [$nowDhaka->copy()->startOfMonth()->toDateString(), $today],
                default => [$today, $today],
            };
        }

        $section = (string) $request->query('section', 'sales');
        $allowedSections = ['sales', 'cash_in', 'customer_due', 'expenses', 'profit', 'cash_hand', 'orders', 'courier'];
        if (! in_array($section, $allowedSections, true)) {
            $section = 'sales';
        }

        $channel = in_array($request->query('channel'), ['all', 'pos', 'web'], true)
            ? (string) $request->query('channel')
            : 'all';

        return Inertia::render('DashboardLedger', [
            'section' => $section,
            'preset' => $preset,
            'from' => $fromStr,
            'to' => $toStr,
            'channel' => $channel,
            'data' => $this->stats->ledgerDrilldown($biz, $fromStr, $toStr, $channel),
        ]);
    }
}
