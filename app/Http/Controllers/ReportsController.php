<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\OrderSource;
use App\Models\OrderStatusHistory;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\User;
use App\Services\FinanceReportingService;
use App\Services\FinanceService;
use App\Services\InventoryValuationService;
use App\Services\SettingsService;
use App\Services\SettlementService;
use App\Support\CsvSafe;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * M15 Reports — Powered by FinanceReportingService + InventoryValuationService
 * so Finance, Dashboard, and Reports share ONE exact source of truth.
 */
class ReportsController extends Controller
{
    public const PRESETS = ['today', 'yesterday', '7d', '30d', 'month', 'last_month', 'year', 'custom'];

    public function __construct(
        private readonly FinanceService $fin,
        private readonly FinanceReportingService $reporting,
        private readonly InventoryValuationService $inventory,
        private readonly SettlementService $settlements,
        private readonly SettingsService $settings,
    ) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * Resolve Dhaka-aligned period window + equal-length previous window for comparison.
     *
     * @return array{preset:string,from:Carbon,to:Carbon,from_date:string,to_date:string,prev_from:Carbon,prev_to:Carbon,days:int}
     */
    private function period(Request $request): array
    {
        $preset = (string) $request->query('preset', 'month');
        $now = DhakaTime::now();

        if ($request->filled('from') && $request->filled('to')) {
            $fromDate = DhakaTime::date($request->query('from'));
            $toDate = DhakaTime::date($request->query('to'));
            if ($fromDate > $toDate) {
                [$fromDate, $toDate] = [$toDate, $fromDate];
            }
            $preset = 'custom';
            $fromDhaka = Carbon::parse($fromDate, DhakaTime::TZ)->startOfDay();
            $toDhaka = Carbon::parse($toDate, DhakaTime::TZ)->endOfDay();
        } else {
            if (! in_array($preset, self::PRESETS, true) || $preset === 'custom') {
                $preset = 'month';
            }
            [$fromDhaka, $toDhaka] = match ($preset) {
                'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
                'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
                '7d' => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
                '30d' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay()],
                'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
                'year' => [$now->copy()->startOfYear(), $now->copy()->endOfDay()],
                default => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            };
            $fromDate = $fromDhaka->toDateString();
            $toDate = $toDhaka->toDateString();
        }

        $days = max(1, (int) $fromDhaka->copy()->startOfDay()->diffInDays($toDhaka->copy()->startOfDay()) + 1);
        $prevToDhaka = $fromDhaka->copy()->subDay()->endOfDay();
        $prevFromDhaka = $prevToDhaka->copy()->subDays($days - 1)->startOfDay();

        return [
            'preset' => $preset,
            'from' => $fromDhaka->copy()->utc(),
            'to' => $toDhaka->copy()->utc(),
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'prev_from' => $prevFromDhaka->utc(),
            'prev_to' => $prevToDhaka->utc(),
            'days' => $days,
        ];
    }

    private function commonProps(Request $request, array $p, string $dateBasis = 'delivered'): array
    {
        return [
            'preset' => $p['preset'],
            'from' => $p['from_date'],
            'to' => $p['to_date'],
            'dateBasis' => $dateBasis,
            'moneyPrecision' => $this->fin->userMoneyPrecision($request->user()),
        ];
    }

    private function periodWord(string $preset): string
    {
        return match ($preset) {
            'today' => __('Today'),
            'yesterday' => __('Yesterday'),
            '7d' => __('In the last 7 days'),
            '30d' => __('In the last 30 days'),
            'last_month' => __('Last month'),
            'year' => __('This year'),
            'custom' => __('In the selected range'),
            default => __('This month'),
        };
    }

    private function pct(int $part, int $whole): int
    {
        return $whole > 0 ? (int) round($part / $whole * 100) : 0;
    }

    private function deltaPct(float $current, float $previous): ?int
    {
        if (abs($previous) < 0.01) {
            return abs($current) < 0.01 ? 0 : null;
        }

        return (int) round((($current - $previous) / abs($previous)) * 100);
    }

    // ---------- 1. Profit & Loss (Shared FinanceReportingService Truth) ----------

    private function plData(int $biz, array $p): array
    {
        $pnl = $this->reporting->profitAndLoss($biz, $p['from'], $p['to']);
        $prevPnl = $this->reporting->profitAndLoss($biz, $p['prev_from'], $p['prev_to']);
        $f = $pnl['figures'];

        $buckets = $pnl['operating_expenses_by_category'];
        $adExpense = round((float) $buckets['ads'], 2);
        $totalOpEx = round((float) $pnl['total_operating_expenses'], 2);
        $otherCombined = round($totalOpEx - $adExpense, 2);
        $deliveredCount = (int) $pnl['delivered_orders'];

        // Classic flat rows preserved 100% for backward compatibility + exact footing
        $rows = [['label' => __('Total sales'), 'amount' => (float) $pnl['revenue']]];
        if ((float) $pnl['other_income'] > 0) {
            $rows[] = ['label' => __('Other income'), 'amount' => (float) $pnl['other_income']];
        }
        $rows[] = ['label' => __('Product cost'), 'amount' => -(float) $pnl['cogs']];
        $rows[] = ['label' => __('Delivery cost'), 'amount' => -(float) $pnl['courier_charges']];
        $rows[] = ['label' => __('Ad cost'), 'amount' => -$adExpense];
        $rows[] = ['label' => __('Other expenses (rent, packaging, SMS)'), 'amount' => -$otherCombined];
        if ((float) $pnl['rto_loss'] > 0) {
            $rows[] = ['label' => __('Return loss'), 'amount' => -(float) $pnl['rto_loss']];
        }
        $rows[] = ['label' => __('Net profit'), 'amount' => (float) $pnl['net_profit'], 'total' => true];

        // Note 27: Compute exact delivered unit quantity & courier parcel count so P&L shows qty + unit details
        $deliveredInPeriod = Order::where('business_id', $biz)
            ->where('is_history', false)
            ->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])
            ->with('items')
            ->get();
        $unitsSold = (int) $deliveredInPeriod->sum(fn ($o) => (int) $o->items->sum('qty'));
        $courierParcels = (int) $deliveredInPeriod->filter(fn ($o) => $o->source !== 'POS')->count();
        $avgUnitPrice = $unitsSold > 0 ? round((float) $pnl['revenue'] / $unitsSold, 2) : 0.0;
        $avgUnitCost = $unitsSold > 0 ? round((float) $pnl['cogs'] / $unitsSold, 2) : 0.0;

        // Multi-tier P&L breakdown (Revenue -> COGS -> Gross Profit -> Courier/RTO -> Contribution -> OpEx Categories -> Net Profit)
        $tiers = [
            [
                'key' => 'revenue',
                'label' => __('Delivered sales'),
                'amount' => (float) $pnl['revenue'],
                'kind' => 'in',
                'orders_count' => $deliveredCount,
                'units_count' => $unitsSold,
                'avg_unit_amount' => $avgUnitPrice,
            ],
            [
                'key' => 'cogs',
                'label' => __('Product cost (COGS)'),
                'amount' => -(float) $pnl['cogs'],
                'kind' => 'out',
                'orders_count' => $deliveredCount,
                'units_count' => $unitsSold,
                'avg_unit_amount' => $avgUnitCost,
            ],
            ['key' => 'gross_profit', 'label' => __('Gross profit'), 'amount' => (float) $pnl['gross_profit'], 'kind' => 'subtotal'],
            [
                'key' => 'courier',
                'label' => __('Courier charges'),
                'amount' => -(float) $pnl['courier_charges'],
                'kind' => 'out',
                'orders_count' => $courierParcels,
            ],
            ['key' => 'rto', 'label' => __('Return loss (RTO)'), 'amount' => -(float) $pnl['rto_loss'], 'kind' => 'out'],
            ['key' => 'contribution', 'label' => __('Contribution margin'), 'amount' => (float) $pnl['contribution_margin'], 'kind' => 'subtotal'],
            ['key' => 'ads', 'label' => __('Ad cost'), 'amount' => -(float) $buckets['ads'], 'kind' => 'opex'],
            ['key' => 'salary', 'label' => __('Staff salary'), 'amount' => -(float) $buckets['salary'], 'kind' => 'opex'],
            ['key' => 'packaging', 'label' => __('Packaging'), 'amount' => -(float) $buckets['packaging'], 'kind' => 'opex'],
            ['key' => 'rent', 'label' => __('Rent & utilities'), 'amount' => -(float) $buckets['rent'], 'kind' => 'opex'],
            ['key' => 'sms', 'label' => __('SMS cost'), 'amount' => -(float) $buckets['sms'], 'kind' => 'opex'],
            ['key' => 'warranty', 'label' => __('Warranty refund'), 'amount' => -(float) $buckets['warranty'], 'kind' => 'opex'],
            ['key' => 'damage', 'label' => __('Damage & wastage loss'), 'amount' => -(float) $buckets['damage'], 'kind' => 'opex'],
            ['key' => 'platform_bills', 'label' => __('Platform & call bills'), 'amount' => -(float) $buckets['platform_bills'], 'kind' => 'opex'],
            ['key' => 'other_opex', 'label' => __('Other operating expenses'), 'amount' => -(float) $buckets['other'], 'kind' => 'opex'],
            ['key' => 'other_income', 'label' => __('Other income'), 'amount' => (float) $pnl['other_income'], 'kind' => 'in'],
            ['key' => 'net_profit', 'label' => __('Net profit'), 'amount' => (float) $pnl['net_profit'], 'kind' => 'total'],
        ];

        // 6-month Dhaka trend (Revenue vs Net Profit)
        $trend = [];
        $nowDhaka = DhakaTime::now();
        for ($i = 5; $i >= 0; $i--) {
            $m = $nowDhaka->copy()->subMonthsNoOverflow($i);
            $mFrom = $m->copy()->startOfMonth()->utc();
            $mTo = ($i === 0 ? $nowDhaka->copy()->endOfDay() : $m->copy()->endOfMonth())->utc();
            $mf = $this->fin->figures($biz, $mFrom, $mTo);
            $trend[] = [
                'month' => $m->format('Y-m'),
                'label' => $m->format('M Y'),
                'revenue' => (float) $mf['revenue'],
                'profit' => (float) $mf['profit'],
                'orders' => (int) ($mf['deliveredOrders'] ?? 0),
            ];
        }

        $estimateEnabled = (bool) $this->settings->get("reports.{$biz}.estimate_enabled", false);
        $estimate = null;
        if ($estimateEnabled) {
            $base = Order::where('business_id', $biz)->where('is_history', false);
            $d = (clone $base)->where('status', 'Delivered')
                ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])->count();
            $r = (clone $base)->where('status', 'Returned')
                ->whereRaw('COALESCE(returned_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])->count();
            $rate = ($d + $r) > 0 ? $d / ($d + $r) : 0;
            $pending = Order::where('business_id', $biz)->where('is_history', false)->whereIn('status', ['Processing', 'Shipped'])
                ->with(['items.product', 'items.variant', 'courierMethod'])->get();
            $potential = $pending->sum(fn (Order $o) => (float) $o->grand_total
                - $o->items->sum(fn ($i) => $this->fin->itemUnitCost($i) * (int) $i->qty)
                - ($o->courier_method_id ? $this->settlements->committedCharge($o) : (float) $o->delivery_charge));
            $estimate = [
                'rate' => round($rate * 100, 1),
                'orders' => $pending->count(),
                'amount' => round($potential * $rate, 2),
                'delivery_rate' => round($rate * 100, 1),
                'pending_orders' => $pending->count(),
                'expected_profit' => round($potential * $rate, 2),
            ];
        }

        $rev = (float) $pnl['revenue'];
        $prof = (float) $pnl['net_profit'];
        $prevRev = (float) $prevPnl['revenue'];
        $prevProf = (float) $prevPnl['net_profit'];

        return [
            'kpis' => [
                'sales' => $rev,
                'profit' => $prof,
                'gross_profit' => (float) $pnl['gross_profit'],
                'contribution_margin' => (float) $pnl['contribution_margin'],
                'margin' => (int) $pnl['margin_pct'],
                'per_order' => $deliveredCount > 0 ? round($prof / $deliveredCount, 2) : 0,
                'avg_profit' => $deliveredCount > 0 ? round($prof / $deliveredCount, 2) : 0,
                'delivered_orders' => $deliveredCount,
                'estimated_courier_orders' => (int) $pnl['estimated_courier_orders'],
                'prev_sales' => $prevRev,
                'prev_profit' => $prevProf,
                'sales_delta_pct' => $this->deltaPct($rev, $prevRev),
                'profit_delta_pct' => $this->deltaPct($prof, $prevProf),
            ],
            'rows' => $rows,
            'tiers' => $tiers,
            'monthly_trend' => $trend,
            'estimate_enabled' => $estimateEnabled,
            'estimate' => $estimate,
        ];
    }

    public function pl(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/Pl', $this->commonProps($request, $p, 'delivered') + $this->plData($this->biz($request), $p));
    }

    public function saveEstimate(Request $request): \Illuminate\Http\RedirectResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->settings->set("reports.{$this->biz($request)}.estimate_enabled", (bool) $data['enabled']);

        return back()->with('success', __('P&L setting saved'));
    }

    // ---------- 2. Financial Position & Cash Flow Report ----------

    private function financialPositionData(int $biz, array $p): array
    {
        $cashPos = $this->reporting->cashPosition($biz);
        $snap = $this->reporting->balanceSheetSnap($biz);
        $periodCf = $this->reporting->cashFlowSummary($biz, null, $p['from_date'], $p['to_date']);
        $allTimeCf = $this->reporting->cashFlowSummary($biz, null);

        $assets = DecimalMoney::sum([
            $cashPos['total_active'],
            $snap['inventory_valuation'],
            $snap['courier_receivable'],
            $snap['pos_dues'],
        ], 2);
        $liabilities = DecimalMoney::sum([
            $snap['supplier_payables'],
            $snap['customer_advances'],
        ], 2);
        $netPosition = DecimalMoney::sub($assets, $liabilities, 2);

        return [
            'position' => [
                'cash_total' => (float) $cashPos['total_active'],
                'cash_by_type' => [
                    'cash' => (float) $cashPos['by_type']['cash'],
                    'mobile' => (float) $cashPos['by_type']['mobile'],
                    'bank' => (float) $cashPos['by_type']['bank'],
                ],
                'inventory_valuation' => (float) $snap['inventory_valuation'],
                'inventory_zero_cost_count' => (int) $snap['inventory_zero_cost_count'],
                'courier_receivable' => (float) $snap['courier_receivable'],
                'pos_dues' => (float) $snap['pos_dues'],
                'supplier_payables' => (float) $snap['supplier_payables'],
                'customer_advances' => (float) $snap['customer_advances'],
                'total_assets' => (float) $assets,
                'total_liabilities' => (float) $liabilities,
                'net_position' => (float) $netPosition,
            ],
            'accounts' => $cashPos['accounts'],
            'period_cashflow' => [
                'external_in' => (float) $periodCf['external_in'],
                'external_out' => (float) $periodCf['external_out'],
                'net' => (float) DecimalMoney::sub($periodCf['external_in'], $periodCf['external_out'], 2),
                'internal_transfers' => (float) $periodCf['internal_transfers'],
            ],
            'reconciliation' => [
                'opening' => (float) $allTimeCf['opening'],
                'total_in' => (float) $allTimeCf['total_in'],
                'total_out' => (float) $allTimeCf['total_out'],
                'closing' => (float) $allTimeCf['closing'],
            ],
        ];
    }

    public function financialPosition(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/FinancialPosition', $this->commonProps($request, $p, 'cash') + $this->financialPositionData($this->biz($request), $p));
    }

    // ---------- 3. Receivables & Payables Aging (Courier COD / Supplier / POS Dues) ----------

    private function agingData(int $biz): array
    {
        $today = DhakaTime::now();

        // A. Courier COD Receivables Aging (0-7, 8-15, 16-30, 31+)
        $courierRecs = $this->settlements->receivables($biz);
        $courierBuckets = ['0-7' => 0.0, '8-15' => 0.0, '16-30' => 0.0, '31+' => 0.0];
        $courierRows = [];
        foreach ($courierRecs as $r) {
            $owed = max(0.0, round((float) $r['expected'] - (float) $r['settled'], 2));
            if ($owed <= 0.01) {
                continue;
            }
            $days = (int) $r['days'];
            $bKey = $days <= 7 ? '0-7' : ($days <= 15 ? '8-15' : ($days <= 30 ? '16-30' : '31+'));
            $courierBuckets[$bKey] = round($courierBuckets[$bKey] + $owed, 2);
            $o = $r['order'];
            $courierRows[] = [
                'order_id' => $o->id,
                'invoice' => $o->invoice_no,
                'courier' => $o->courierMethod?->label() ?? __('Courier'),
                'delivered_date' => ($o->delivered_at ?? $o->updated_at)?->setTimezone(DhakaTime::TZ)->toDateString(),
                'days' => $days,
                'bucket' => $bKey,
                'expected' => (float) $r['expected'],
                'settled' => (float) $r['settled'],
                'owed' => $owed,
            ];
        }

        // B. Supplier Payable Aging (Current 0-30, 31-60, 60+) + Damaged-on-Receive summary
        $supplierBuckets = ['0-30' => 0.0, '31-60' => 0.0, '60+' => 0.0];
        $supplierRows = [];
        $damagedSummary = ['units' => 0, 'value' => 0.0, 'bills' => 0];
        if (Schema::hasTable('purchases')) {
            $bills = Purchase::where('business_id', $biz)->where('kind', 'bill')->with(['supplier', 'items'])->get();
            foreach ($bills as $b) {
                $due = $b->due();
                $billDmgUnits = (int) $b->items->sum('qty_damaged');
                if ($billDmgUnits > 0) {
                    $damagedSummary['bills']++;
                    $damagedSummary['units'] += $billDmgUnits;
                    $damagedSummary['value'] = round($damagedSummary['value'] + (float) $b->items->sum(fn (PurchaseItem $i) => (int) $i->qty_damaged * (float) $i->unit_cost), 2);
                }
                if ($due <= 0.01) {
                    continue;
                }
                $days = $b->date ? (int) Carbon::parse($b->date, DhakaTime::TZ)->diffInDays($today) : 0;
                $bKey = $days <= 30 ? '0-30' : ($days <= 60 ? '31-60' : '60+');
                $supplierBuckets[$bKey] = round($supplierBuckets[$bKey] + $due, 2);
                $supplierRows[] = [
                    'purchase_id' => $b->id,
                    'supplier' => $b->supplier?->name ?? __('Supplier'),
                    'date' => $b->date?->toDateString(),
                    'days' => $days,
                    'bucket' => $bKey,
                    'total' => (float) $b->total,
                    'due' => round($due, 2),
                ];
            }
            usort($supplierRows, fn ($a, $b) => $b['days'] <=> $a['days']);
        }

        // C. POS Customer Due Aging (strictly separated from Courier COD!)
        $posBuckets = ['0-7' => 0.0, '8-15' => 0.0, '16-30' => 0.0, '31+' => 0.0];
        $posRows = [];
        $posOrders = Order::where('business_id', $biz)->where('is_history', false)
            ->where('source', 'POS')->where('status', 'Delivered')->get();
        foreach ($posOrders as $o) {
            $due = round((float) $o->due, 2);
            if ($due <= 0.01) {
                continue;
            }
            $days = (int) $o->created_at->setTimezone(DhakaTime::TZ)->diffInDays($today);
            $bKey = $days <= 7 ? '0-7' : ($days <= 15 ? '8-15' : ($days <= 30 ? '16-30' : '31+'));
            $posBuckets[$bKey] = round($posBuckets[$bKey] + $due, 2);
            $posRows[] = [
                'order_id' => $o->id,
                'invoice' => $o->invoice_no,
                'customer' => $o->customer_name ?: __('Walk-in'),
                'phone' => $o->customer_phone,
                'date' => $o->created_at->setTimezone(DhakaTime::TZ)->toDateString(),
                'days' => $days,
                'bucket' => $bKey,
                'total' => (float) $o->grand_total,
                'paid' => (float) $o->advance,
                'due' => $due,
            ];
        }
        usort($posRows, fn ($a, $b) => $b['days'] <=> $a['days']);

        return [
            'courier' => [
                'total' => round(array_sum($courierBuckets), 2),
                'buckets' => $courierBuckets,
                'rows' => array_slice($courierRows, 0, 100),
            ],
            'supplier' => [
                'total' => round(array_sum($supplierBuckets), 2),
                'buckets' => $supplierBuckets,
                'rows' => array_slice($supplierRows, 0, 100),
                'damaged' => $damagedSummary,
            ],
            'pos' => [
                'total' => round(array_sum($posBuckets), 2),
                'buckets' => $posBuckets,
                'rows' => array_slice($posRows, 0, 100),
            ],
        ];
    }

    public function aging(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/Aging', $this->commonProps($request, $p, 'snapshot') + $this->agingData($this->biz($request)));
    }

    // ---------- 4. Inventory Valuation Report ----------

    public function valuation(Request $request): InertiaResponse
    {
        $p = $this->period($request);
        $val = $this->inventory->valuation($this->biz($request));

        return Inertia::render('Reports/Valuation', $this->commonProps($request, $p, 'snapshot') + [
            'valuation' => $val,
        ]);
    }

    // ---------- 5. Order Report (Order Date default + Delivered Date toggle) ----------

    private function orderData(int $biz, array $p, string $basis = 'created'): array
    {
        $query = Order::where('business_id', $biz)->where('is_history', false);
        if ($basis === 'delivered') {
            $query->where('status', 'Delivered')
                ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']]);
        } else {
            $query->whereBetween('created_at', [$p['from'], $p['to']]);
        }
        $orders = $query->get();

        $labels = OrderSource::where('business_id', $biz)->get()
            ->mapWithKeys(fn ($r) => [strtoupper(trim((string) $r->code)) => $r->label]);

        $rows = $orders->groupBy(function (Order $o) use ($labels) {
            $code = strtoupper(trim((string) $o->source));

            return $code === '' ? ($labels['UNKNOWN'] ?? __('Unknown')) : ($labels[$code] ?? trim((string) $o->source));
        })->map(function ($g, $code) {
            $total = $g->count();
            $del = $g->where('status', 'Delivered')->count();
            $ret = $g->where('status', 'Returned')->count();

            return [
                'source' => $code,
                'orders' => $total,
                'delivered' => $del,
                'returned' => $ret,
                'delivered_pct' => $this->pct($del, $total),
                'returned_pct' => $this->pct($ret, $total),
                'sales' => round((float) $g->where('status', 'Delivered')->sum('grand_total'), 2),
            ];
        })->sortByDesc('orders')->values()->all();

        $prevCount = Order::where('business_id', $biz)->where('is_history', false)
            ->when(
                $basis === 'delivered',
                fn ($q) => $q->where('status', 'Delivered')->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['prev_from'], $p['prev_to']]),
                fn ($q) => $q->whereBetween('created_at', [$p['prev_from'], $p['prev_to']])
            )->count();

        return [
            'kpis' => [
                'total' => $orders->count(),
                'delivered_pct' => $this->pct($orders->where('status', 'Delivered')->count(), $orders->count()),
                'returned_pct' => $this->pct($orders->where('status', 'Returned')->count(), $orders->count()),
                'cancelled_pct' => $this->pct($orders->where('status', 'Cancelled')->count(), $orders->count()),
            ],
            'comparison' => [
                'prev_total' => $prevCount,
                'total_delta_pct' => $this->deltaPct((float) $orders->count(), (float) $prevCount),
                'sales' => round((float) $orders->where('status', 'Delivered')->sum('grand_total'), 2),
            ],
            'rows' => $rows,
        ];
    }

    public function order(Request $request): InertiaResponse
    {
        $p = $this->period($request);
        $basis = $request->query('basis') === 'delivered' ? 'delivered' : 'created';

        return Inertia::render('Reports/Order', $this->commonProps($request, $p, $basis) + $this->orderData($this->biz($request), $p, $basis));
    }

    // ---------- 6. Courier Performance Report (Unified Web & CSV Success Rate) ----------

    private function courierBrand(string $method): string
    {
        $name = trim(explode(' - ', str_replace('—', '-', $method))[0]);
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
        foreach (CourierMethod::LABELS as $type => $label) {
            if ($type !== 'OTHERS' && $key === strtolower(preg_replace('/[^a-z0-9]/i', '', $label))) {
                return $label;
            }
        }

        return $name === '' ? __('Manual (Other)') : $name;
    }

    private function courierData(int $biz, array $p): array
    {
        $orders = Order::with('courierMethod')->where('business_id', $biz)->where('is_history', false)
            ->where(fn ($q) => $q->whereNotNull('courier_method_id')->orWhereNotNull('delivery_method'))
            ->whereIn('status', ['Shipped', 'Delivered', 'Returned'])
            ->whereRaw('COALESCE(shipped_at, delivered_at, returned_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])->get();
        $hist = OrderStatusHistory::whereIn('order_id', $orders->pluck('id'))
            ->whereIn('to_status', ['Shipped', 'Delivered'])->get()->groupBy('order_id');

        $rows = $orders->groupBy(fn (Order $o) => $o->courierMethod
            ? ($o->courierMethod->courier_type === 'OTHERS' ? $o->courierMethod->label() : (CourierMethod::LABELS[$o->courierMethod->courier_type] ?? $o->courierMethod->label()))
            : $this->courierBrand((string) $o->delivery_method))
            ->map(function ($g, $name) use ($hist) {
                $sent = $g->count();
                $del = $g->where('status', 'Delivered')->count();
                $ret = $g->where('status', 'Returned')->count();
                $resolved = $del + $ret;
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

                return [
                    'courier' => $name,
                    'sent' => $sent,
                    'delivered' => $del,
                    'returned' => $ret,
                    'resolved' => $resolved,
                    'delivered_pct' => $sent > 0 ? round($del / $sent * 100, 4) : 0,
                    'resolved_success_pct' => $resolved > 0 ? round($del / $resolved * 100, 1) : 0,
                    'return_pct' => $sent > 0 ? round($ret / $sent * 100, 4) : 0,
                    'resolved_return_pct' => $resolved > 0 ? round($ret / $resolved * 100, 1) : 0,
                    'avg_days' => $days ? round(array_sum($days) / count($days), 1) : null,
                ];
            })->sortByDesc('sent')->values()->all();

        $best = collect($rows)->filter(fn ($r) => $r['sent'] >= 3 && $r['delivered_pct'] > 0)
            ->sortBy([['resolved_success_pct', 'desc'], ['avg_days', 'asc']])->first();

        return ['rows' => $rows, 'best' => $best['courier'] ?? null];
    }

    public function courier(Request $request): InertiaResponse
    {
        $p = $this->period($request);
        $biz = $this->biz($request);

        return Inertia::render('Reports/Courier', $this->commonProps($request, $p, 'shipped') + [
            'word' => $this->periodWord($p['preset']),
            'connectedCouriers' => CourierMethod::where('business_id', $biz)->where('is_active', true)->get()
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'label' => $m->courier_type === 'OTHERS' ? $m->label() : (CourierMethod::LABELS[$m->courier_type] ?? $m->label()),
                    'courier_type' => $m->courier_type,
                    'is_active' => true,
                ])->all(),
        ] + $this->courierData($biz, $p));
    }

    // ---------- 7. Product Profitability Report (Variant-Aware COGS + Zero-Cost Warning) ----------

    private function productData(int $biz, array $p): array
    {
        $orders = Order::where('business_id', $biz)->where('is_history', false)->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])
            ->with(['items.product', 'items.variant'])->get();

        $returnedOrders = Order::where('business_id', $biz)->where('is_history', false)->where('status', 'Returned')
            ->whereRaw('COALESCE(returned_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])
            ->with('items')->get();

        $rtoQtyByProd = [];
        foreach ($returnedOrders as $ro) {
            foreach ($ro->items as $i) {
                $k = $i->product_id ? 'p'.$i->product_id : 'n'.$i->name;
                $rtoQtyByProd[$k] = ($rtoQtyByProd[$k] ?? 0) + max(0, (int) $i->qty);
            }
        }

        $byProduct = [];
        $zeroCostCount = 0;
        foreach ($orders as $o) {
            $goods = $o->items->sum(fn ($i) => (float) $i->price * max(0, (int) $i->qty));
            $discount = min(max(0.0, (float) $o->discount), $goods);
            foreach ($o->items as $i) {
                $qty = (int) $i->qty;
                if ($qty <= 0) {
                    continue;
                }
                $k = $i->product_id ? 'p'.$i->product_id : 'n'.$i->name;
                $byProduct[$k] ??= ['product' => $i->name, 'qty' => 0, 'returned_qty' => (int) ($rtoQtyByProd[$k] ?? 0), 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'missing_cost' => false];
                $line = (float) $i->price * $qty;
                $net = $line - ($goods > 0 ? $discount * $line / $goods : 0);
                $unitCost = $this->fin->itemUnitCost($i);
                if ($unitCost <= 0) {
                    $byProduct[$k]['missing_cost'] = true;
                }
                $lineCost = $unitCost * $qty;
                $byProduct[$k]['qty'] += $qty;
                $byProduct[$k]['revenue'] += $net;
                $byProduct[$k]['cost'] += $lineCost;
                $byProduct[$k]['profit'] += $net - $lineCost;
            }
        }
        $rows = collect($byProduct)->map(function ($r) use (&$zeroCostCount) {
            $r['revenue'] = round($r['revenue'], 2);
            $r['cost'] = round($r['cost'], 2);
            $r['profit'] = round($r['profit'], 2);
            $r['margin'] = $r['revenue'] > 0 ? (int) round($r['profit'] / $r['revenue'] * 100) : 0;
            if ($r['missing_cost']) {
                $zeroCostCount++;
            }

            return $r;
        })->sortByDesc('revenue')->values()->all();

        $worst = collect($rows)->filter(fn ($r) => $r['qty'] > 0)->sortBy('margin')->first();

        return [
            'rows' => $rows,
            'worst' => $worst && $worst['margin'] < 20 ? $worst['product'] : null,
            'zero_cost_count' => $zeroCostCount,
        ];
    }

    public function product(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/Product', $this->commonProps($request, $p, 'delivered') + $this->productData($this->biz($request), $p));
    }

    // ---------- 8. Employee / Team Report ----------

    private function employeeData(int $biz, array $p): array
    {
        $users = User::where('business_id', $biz)->where('staff_active', true)->where('role', '!=', 'admin')->orderBy('name')->get();
        $orders = Order::where('business_id', $biz)->where('is_history', false)->whereNotNull('processed_by')
            ->whereRaw('COALESCE(approved_at, created_at) BETWEEN ? AND ?', [$p['from'], $p['to']])->get()->groupBy('processed_by');
        $rows = $users->map(function (User $u) use ($orders) {
            $g = $orders->get($u->id, collect());
            $n = $g->count();

            return [
                'name' => $u->name,
                'processed' => $n,
                'delivered' => $g->where('status', 'Delivered')->count(),
                'returned' => $g->where('status', 'Returned')->count(),
                'delivered_pct' => $this->pct($g->where('status', 'Delivered')->count(), $n),
                'return_pct' => $this->pct($g->where('status', 'Returned')->count(), $n),
                'sales' => round((float) $g->where('status', 'Delivered')->sum('grand_total'), 2),
            ];
        })->sortByDesc('processed')->values()->all();

        return ['rows' => $rows];
    }

    public function employee(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/Employee', $this->commonProps($request, $p, 'approved') + $this->employeeData($this->biz($request), $p));
    }

    // ---------- 9. Call Center Report (Unified M8 call_evidence + Legacy call_logs) ----------

    private function callData(int $biz, array $p): array
    {
        $evidenceRows = Schema::hasTable('call_evidence')
            ? DB::table('call_evidence')
                ->where('business_id', $biz)
                ->whereRaw('COALESCE(started_at, created_at) BETWEEN ? AND ?', [$p['from'], $p['to']])
                ->get(['call_log_id', 'order_id', 'duration_seconds', 'status', 'started_at', 'created_at'])
            : collect();

        $coveredLogIds = $evidenceRows->pluck('call_log_id')->filter()->all();
        $mirroredLogs = $coveredLogIds !== []
            ? CallLog::whereIn('id', $coveredLogIds)->get()->keyBy('id')
            : collect();
        $legacyLogs = CallLog::where('business_id', $biz)->finished()
            ->when($coveredLogIds !== [], fn ($q) => $q->whereNotIn('id', $coveredLogIds))
            ->whereBetween('created_at', [$p['from'], $p['to']])
            ->get();

        $total = $evidenceRows->count() + $legacyLogs->count();
        $answeredSeconds = [];
        $confirmedOrderIds = [];
        $confirmedHours = [];
        $answeredCount = 0;

        foreach ($evidenceRows as $e) {
            if ($e->status === 'answered') {
                $answeredCount++;
                $sec = (int) $e->duration_seconds;
                if ($sec <= 0 && $e->call_log_id && ($ml = $mirroredLogs->get((int) $e->call_log_id))) {
                    $sec = (int) $ml->duration_sec > 0 ? (int) $ml->duration_sec : (int) $ml->minutes * 60;
                }
                $answeredSeconds[] = $sec;
                if ($e->order_id) {
                    $confirmedOrderIds[(int) $e->order_id] = true;
                    $ts = $e->started_at ?: $e->created_at;
                    if ($ts) {
                        $h = (int) DhakaTime::fmt(Carbon::parse($ts, 'UTC'), 'H');
                        $confirmedHours[$h] = ($confirmedHours[$h] ?? 0) + 1;
                    }
                }
            }
        }
        foreach ($legacyLogs as $l) {
            if ($l->outcome === 'verified') {
                $answeredCount++;
                $answeredSeconds[] = (int) $l->duration_sec > 0 ? (int) $l->duration_sec : (int) $l->minutes * 60;
                if ($l->order_id) {
                    $confirmedOrderIds[(int) $l->order_id] = true;
                    $h = (int) DhakaTime::fmt($l->created_at, 'H');
                    $confirmedHours[$h] = ($confirmedHours[$h] ?? 0) + 1;
                }
            }
        }

        $avgSeconds = $answeredSeconds !== [] ? (int) round(array_sum($answeredSeconds) / count($answeredSeconds)) : 0;
        $avgText = sprintf('%d:%02d', intdiv($avgSeconds, 60), $avgSeconds % 60);

        $bestSlot = null;
        if ($confirmedHours !== []) {
            arsort($confirmedHours);
            $h = (int) array_key_first($confirmedHours);
            $bestSlot = sprintf('%02d:00–%02d:00', $h, ($h + 2) % 24);
        }

        return [
            'kpis' => [
                'total' => $total,
                'answered_count' => $answeredCount,
                'answered_pct' => $this->pct($answeredCount, $total),
                'orders' => count($confirmedOrderIds),
                'avg' => $avgText,
            ],
            'best_slot' => $bestSlot,
        ];
    }

    public function call(Request $request): InertiaResponse
    {
        $p = $this->period($request);

        return Inertia::render('Reports/Call', $this->commonProps($request, $p, 'created') + $this->callData($this->biz($request), $p));
    }

    // ---------- 10. Customer Report (Order Date default + Delivered Date toggle) ----------

    private function customerData(int $biz, array $p, string $basis = 'created'): array
    {
        $real = fn () => Order::where('business_id', $biz)->where('is_history', false)->whereNotIn('status', ['Cancelled']);
        $periodOrders = $basis === 'delivered'
            ? $real()->where('status', 'Delivered')->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$p['from'], $p['to']])->orderBy('created_at')->get()
            : $real()->whereBetween('created_at', [$p['from'], $p['to']])->orderBy('created_at')->get();

        $earlier = $real()->where('created_at', '<', $p['from'])->distinct()->pluck('customer_phone')
            ->map(fn ($ph) => \App\Services\PhoneNormalizer::normalize($ph))->flip();
        $byBuyer = $periodOrders->groupBy(fn (Order $o) => \App\Services\PhoneNormalizer::normalize($o->customer_phone));
        $repeat = $byBuyer->keys()->filter(fn ($ph) => $earlier->has($ph))->count();

        $top = $byBuyer->map(function ($g) {
            $delOrders = $g->where('status', 'Delivered');

            return [
                'name' => $g->last()->customer_name,
                'phone' => $g->last()->customer_phone,
                'orders' => $g->count(),
                'delivered_orders' => $delOrders->count(),
                'spent' => round((float) $delOrders->sum('grand_total'), 2),
            ];
        })->sortByDesc('spent')->values()->all();

        $delivered = $periodOrders->where('status', 'Delivered');

        return [
            'kpis' => [
                'total' => $byBuyer->count(),
                'new' => $byBuyer->count() - $repeat,
                'repeat_pct' => $this->pct($repeat, $byBuyer->count()),
                'avg_value' => $delivered->count() ? round((float) $delivered->sum('grand_total') / $delivered->count(), 2) : 0,
            ],
            'rows' => $top,
        ];
    }

    public function customer(Request $request): InertiaResponse
    {
        $p = $this->period($request);
        $basis = $request->query('basis') === 'delivered' ? 'delivered' : 'created';

        return Inertia::render('Reports/Customer', $this->commonProps($request, $p, $basis) + $this->customerData($this->biz($request), $p, $basis));
    }

    // ---------- My Limits (parked) ----------

    public function limits(Request $request): InertiaResponse
    {
        return Inertia::render('Reports/Limits');
    }

    // ---------- Unified CSV (CsvSafe + BOM) & Excel (.xlsx via PhpSpreadsheet) Export ----------

    public function export(Request $request, string $key): \Symfony\Component\HttpFoundation\Response
    {
        $biz = $this->biz($request);
        if ($key === 'call' && ! $request->user()?->isPlatformAdmin()
            && ! app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center')) {
            abort(403, __('You do not have permission to see this page.'));
        }

        $p = $this->period($request);
        $basis = $request->query('basis') === 'delivered' ? 'delivered' : 'created';
        $format = strtolower((string) $request->query('format', 'csv')) === 'xlsx' ? 'xlsx' : 'csv';
        $mode = MoneyFormatter::normalizeMode($request->query('mode', $this->fin->userMoneyPrecision($request->user())));

        $lines = [];
        switch ($key) {
            case 'pl':
                $lines[] = [__('Sector'), __('Amount')];
                foreach ($this->plData($biz, $p)['rows'] as $r) {
                    $lines[] = [$r['label'], $r['amount']];
                }
                break;
            case 'financial-position':
                $fp = $this->financialPositionData($biz, $p);
                $lines[] = [__('Item'), __('Amount')];
                $lines[] = [__('Total Cash & Bank'), $fp['position']['cash_total']];
                $lines[] = [__('Inventory Valuation'), $fp['position']['inventory_valuation']];
                $lines[] = [__('Courier Receivable'), $fp['position']['courier_receivable']];
                $lines[] = [__('POS & Customer Dues'), $fp['position']['pos_dues']];
                $lines[] = [__('Supplier Payables'), -$fp['position']['supplier_payables']];
                $lines[] = [__('Customer Advances'), -$fp['position']['customer_advances']];
                $lines[] = [__('Estimated Net Position'), $fp['position']['net_position']];
                break;
            case 'aging':
                $ag = $this->agingData($biz);
                $lines[] = [__('Type'), __('Reference'), __('Party'), __('Date'), __('Days'), __('Bucket'), __('Amount Due')];
                foreach ($ag['courier']['rows'] as $r) {
                    $lines[] = ['Courier COD', $r['invoice'], $r['courier'], $r['delivered_date'] ?? '', $r['days'], $r['bucket'], $r['owed']];
                }
                foreach ($ag['supplier']['rows'] as $r) {
                    $lines[] = ['Supplier Payable', '#'.$r['purchase_id'], $r['supplier'], $r['date'] ?? '', $r['days'], $r['bucket'], $r['due']];
                }
                foreach ($ag['pos']['rows'] as $r) {
                    $lines[] = ['POS Due', $r['invoice'], $r['customer'], $r['date'] ?? '', $r['days'], $r['bucket'], $r['due']];
                }
                break;
            case 'valuation':
                $val = $this->inventory->valuation($biz);
                $lines[] = [__('Category'), __('Units'), __('Stock Value')];
                foreach ($val['by_category'] as $c) {
                    $lines[] = [$c['name'], $c['units'], $c['value']];
                }
                $lines[] = [__('Total'), $val['total_units'], $val['total_value']];
                break;
            case 'order':
                $lines[] = [__('Source'), 'Order', 'Delivered %', 'Returned %', __('Sales')];
                foreach ($this->orderData($biz, $p, $basis)['rows'] as $r) {
                    $lines[] = [$r['source'], $r['orders'], $r['delivered_pct'], $r['returned_pct'], $r['sales']];
                }
                break;
            case 'courier':
                $lines[] = ['Courier', __('Parcels sent'), __('Delivered'), __('Returned'), __('Resolved Success %'), 'Delivered % (of Sent)', 'Return %', __('Average time (days)')];
                foreach ($this->courierData($biz, $p)['rows'] as $r) {
                    $lines[] = [$r['courier'], $r['sent'], $r['delivered'], $r['returned'], $r['resolved_success_pct'], $r['delivered_pct'], $r['return_pct'], $r['avg_days'] ?? ''];
                }
                break;
            case 'product':
                $lines[] = ['Product', __('Sold'), __('Returned'), __('Income'), __('Cost'), __('Profit'), 'Margin %'];
                foreach ($this->productData($biz, $p)['rows'] as $r) {
                    $lines[] = [$r['product'], $r['qty'], $r['returned_qty'], $r['revenue'], $r['cost'], $r['profit'], $r['margin']];
                }
                break;
            case 'employee':
                $lines[] = [__('Name'), __('Orders processed'), 'Delivered %', 'Return %', __('Sales')];
                foreach ($this->employeeData($biz, $p)['rows'] as $r) {
                    $lines[] = [$r['name'], $r['processed'], $r['delivered_pct'], $r['return_pct'], $r['sales']];
                }
                break;
            case 'call':
                $k = $this->callData($biz, $p)['kpis'];
                $lines = [[__('Total calls'), $k['total']], [__('Calls answered %'), $k['answered_pct']], [__('Orders from calls'), $k['orders']], [__('Average talk time'), $k['avg']]];
                break;
            case 'customer':
                $lines[] = [__('Top customer'), 'Order', __('Total spent')];
                foreach ($this->customerData($biz, $p, $basis)['rows'] as $r) {
                    $lines[] = [$r['name'], $r['orders'], $r['spent']];
                }
                break;
            default:
                abort(404);
        }

        if ($format === 'xlsx') {
            return $this->streamXlsx($key, $mode, $lines);
        }

        $cell = function ($v) {
            if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', trim($v)))) {
                return '"'.str_replace('"', '""', (string) $v).'"';
            }
            $safe = CsvSafe::cell($v);

            return '"'.str_replace('"', '""', $safe).'"';
        };
        $csv = collect($lines)->map(fn ($l) => collect($l)->map($cell)->implode(','))->implode("\n");

        return Response::make("\xEF\xBB\xBF".$csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"report-{$key}.csv\"",
        ]);
    }

    private function streamXlsx(string $key, string $mode, array $lines): \Symfony\Component\HttpFoundation\Response
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 _-]/', '', strtoupper($key)) ?: 'REPORT', 0, 31));

        foreach ($lines as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            foreach ($row as $cIdx => $val) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cIdx + 1);
                $coord = $colLetter.$rowNum;
                if (is_int($val) || is_float($val) || (is_string($val) && preg_match('/^-?\d+(\.\d+)?$/', trim($val)))) {
                    $sheet->setCellValueExplicit($coord, (float) $val, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit($coord, CsvSafe::cell($val), DataType::TYPE_STRING);
                }
            }
        }

        if (! empty($lines[0])) {
            $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($lines[0]));
            $headerRange = "A1:{$lastCol}1";
            $sheet->getStyle($headerRange)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('411550');
            $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            for ($c = 1; $c <= count($lines[0]); $c++) {
                $sheet->getColumnDimension(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
            }
        }

        $tmp = fopen('php://temp', 'r+');
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmp);
        rewind($tmp);
        $binary = stream_get_contents($tmp);
        fclose($tmp);
        $spreadsheet->disconnectWorksheets();

        return Response::make($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"report-{$key}_{$mode}.xlsx\"",
        ]);
    }
}
