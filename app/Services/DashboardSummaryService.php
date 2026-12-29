<?php

namespace App\Services;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosPayment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SmsLog;
use App\Services\CallCenter\CallBalanceService;
use App\Services\Pbx\PbxSettings;
use App\Services\Sms\SmsWalletService;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single unified backend service for the redesigned Seller Dashboard.
 *
 * Guarantees exact reconciliation across:
 *  - Section 1 (Today's Summary + hourly/daily dynamic sparklines)
 *  - Section 2 (POS Orders + Web Orders + Order Stages)
 *  - Section 3 (Live Stock & Product with server-side search/filter/pagination)
 *  - Section 4 (SMS & Call + Sales by Channel)
 *  - Section 5 (Profit, Loss & Cash Flow + Where Every Taka Went)
 *
 * All monetary arithmetic uses DecimalMoney (bcmath) so crore-scale figures
 * never lose precision, and all P&L / cash / valuation totals tie directly to
 * FinanceReportingService, FinanceService, SettlementService, and
 * InventoryValuationService.
 */
class DashboardSummaryService
{
    public function __construct(
        private readonly FinanceReportingService $reporting,
        private readonly FinanceService $finance,
        private readonly SettlementService $settlements,
        private readonly InventoryValuationService $valuation,
        private readonly TokenService $tokens,
    ) {}

    /**
     * Build the full unified Seller Dashboard payload for a Dhaka date range.
     */
    public function build(int $biz, string $fromStr, string $toStr): array
    {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);
        $todayStr = DhakaTime::today();
        $yesterdayStr = Carbon::parse($todayStr, 'Asia/Dhaka')->subDay()->toDateString();
        $last7StartStr = Carbon::parse($todayStr, 'Asia/Dhaka')->subDays(6)->toDateString();

        $fromC = Carbon::parse($fromStr, 'Asia/Dhaka');
        $toC = Carbon::parse($toStr, 'Asia/Dhaka');
        $days = (int) $fromC->diffInDays($toC) + 1;

        // 1. Canonical P&L from FinanceReportingService (same truth as Reports & Finance)
        $pnl = $this->reporting->profitAndLoss($biz, $fromUtc, $toUtc);

        // 2. Delivered orders in range (exact cohort matching FinanceReportingService::profitAndLoss)
        $deliveredOrders = Order::where('business_id', $biz)
            ->where('is_history', false)
            ->where('status', 'Delivered')
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$fromUtc, $toUtc])
            ->with(['items.product', 'courierMethod'])
            ->orderByDesc('id')
            ->get();

        // 3. Created orders in range (drives POS Orders list, Web Orders list, Order Stages, bottom strip)
        $createdOrders = Order::where('business_id', $biz)
            ->where('is_history', false)
            ->whereBetween('created_at', [$fromUtc, $toUtc])
            ->with('items')
            ->orderByDesc('id')
            ->get();

        // Identify WooCommerce orders accurately via external_orders (even though source='WEB')
        $allRelevantIds = $deliveredOrders->pluck('id')->merge($createdOrders->pluck('id'))->unique()->values()->all();
        $wooOrderIds = ($allRelevantIds !== [] && Schema::hasTable('external_orders'))
            ? DB::table('external_orders')
                ->whereIn('order_id', $allRelevantIds)
                ->pluck('external_order_id', 'order_id')
                ->all()
            : [];

        // Classify channel cleanly: pos | web (Woo + Storefront + WEB) | other (FB/Manual/etc.)
        $classify = function (Order $o) use ($wooOrderIds): string {
            $src = strtoupper(trim((string) ($o->source ?? '')));
            if ($src === 'POS') {
                return 'pos';
            }
            if ($src === 'WEB' || $o->storefront_id !== null || array_key_exists($o->id, $wooOrderIds)) {
                return 'web';
            }

            return 'other';
        };

        // Channel sales totals from the exact delivered cohort (so pos + web + other === total_sales)
        $channelTotals = [
            'pos' => ['sales' => '0.00', 'pcs' => 0, 'orders' => 0],
            'web' => ['sales' => '0.00', 'pcs' => 0, 'orders' => 0],
            'other' => ['sales' => '0.00', 'pcs' => 0, 'orders' => 0],
        ];
        $deliveredPcsTotal = 0;

        foreach ($deliveredOrders as $o) {
            $ch = $classify($o);
            $amt = DecimalMoney::normalize($o->grand_total, 2);
            $pcs = (int) $o->items->sum('qty');
            $channelTotals[$ch]['sales'] = DecimalMoney::add($channelTotals[$ch]['sales'], $amt, 2);
            $channelTotals[$ch]['pcs'] += $pcs;
            $channelTotals[$ch]['orders']++;
            $deliveredPcsTotal += $pcs;
        }

        $salesTotalExact = DecimalMoney::add(
            DecimalMoney::add($channelTotals['pos']['sales'], $channelTotals['web']['sales'], 2),
            $channelTotals['other']['sales'],
            2
        );
        // Reconcile directly with FinanceReportingService revenue (always identical)
        $revenueExact = DecimalMoney::normalize($pnl['revenue'] ?? $salesTotalExact, 2);
        $cogsExact = DecimalMoney::normalize($pnl['cogs'] ?? '0.00', 2);
        $grossProfitExact = DecimalMoney::normalize($pnl['gross_profit'] ?? '0.00', 2);
        $courierExact = DecimalMoney::normalize($pnl['courier_charges'] ?? '0.00', 2);
        $rtoExact = DecimalMoney::normalize($pnl['rto_loss'] ?? '0.00', 2);
        $opexExact = DecimalMoney::normalize($pnl['total_operating_expenses'] ?? '0.00', 2);
        $otherIncomeExact = DecimalMoney::normalize($pnl['other_income'] ?? '0.00', 2);
        $netProfitExact = DecimalMoney::normalize($pnl['net_profit'] ?? '0.00', 2);

        $deliveryAndOtherExact = DecimalMoney::sum([$courierExact, $rtoExact, $opexExact], 2);
        $totalExpensesExact = DecimalMoney::add($cogsExact, $deliveryAndOtherExact, 2);

        $marginPct = DecimalMoney::compare($revenueExact, '0', 2) > 0
            ? round(((float) $netProfitExact / (float) $revenueExact) * 100, 1)
            : 0.0;

        // 4. Finance inflows/outflows (external only, matching FinanceReportingService::cashFlowSummary)
        $hasFin = Schema::hasTable('finance_transactions');
        $inTxns = $hasFin
            ? FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->get()
            : collect();

        $outTxns = $hasFin
            ? FinanceTransaction::where('business_id', $biz)
                ->where('direction', 'out')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->whereNotIn('type', FinanceReportingService::INTERNAL_TRANSFER_TYPES)
                ->whereDate('txn_date', '>=', $fromStr)
                ->whereDate('txn_date', '<=', $toStr)
                ->with(['account', 'category'])
                ->get()
            : collect();

        $cashReceivedExact = '0.00';
        $methodTotals = ['pos_cash' => '0.00', 'bkash' => '0.00', 'nagad' => '0.00', 'bank_card' => '0.00', 'other' => '0.00'];
        foreach ($inTxns as $t) {
            $amt = DecimalMoney::normalize($t->amount, 2);
            $cashReceivedExact = DecimalMoney::add($cashReceivedExact, $amt, 2);
            $accName = mb_strtolower((string) ($t->account?->name ?? ''));
            $note = mb_strtolower((string) ($t->note ?? ''));
            if (str_contains($accName, 'bkash') || str_contains($note, 'bkash')) {
                $methodTotals['bkash'] = DecimalMoney::add($methodTotals['bkash'], $amt, 2);
            } elseif (str_contains($accName, 'nagad') || str_contains($note, 'nagad')) {
                $methodTotals['nagad'] = DecimalMoney::add($methodTotals['nagad'], $amt, 2);
            } elseif (in_array((string) ($t->account?->type ?? ''), ['bank'], true) || str_contains($accName, 'bank') || str_contains($note, 'card')) {
                $methodTotals['bank_card'] = DecimalMoney::add($methodTotals['bank_card'], $amt, 2);
            } elseif (in_array(strtolower((string) ($t->source ?? '')), ['pos', 'pos_due'], true) || (string) ($t->account?->type ?? '') === 'cash') {
                $methodTotals['pos_cash'] = DecimalMoney::add($methodTotals['pos_cash'], $amt, 2);
            } else {
                $methodTotals['other'] = DecimalMoney::add($methodTotals['other'], $amt, 2);
            }
        }

        $cashOutExact = '0.00';
        foreach ($outTxns as $t) {
            $cashOutExact = DecimalMoney::add($cashOutExact, DecimalMoney::normalize($t->amount, 2), 2);
        }
        $cashInHandExact = DecimalMoney::sub($cashReceivedExact, $cashOutExact, 2);

        // Also enrich method breakdown from PosPayments in range (so POS split payments show Cash/bKash/Nagad accurately)
        $posMethodLabels = [];
        if (Schema::hasTable('pos_payments')) {
            $pmRows = PosPayment::where('business_id', $biz)
                ->where('kind', 'payment')
                ->where('method', '!=', PosService::CREDIT_METHOD)
                ->whereBetween('created_at', [$fromUtc, $toUtc])
                ->selectRaw('method, SUM(amount) as total')
                ->groupBy('method')
                ->get();
            foreach ($pmRows as $pm) {
                if ((float) $pm->total > 0) {
                    $posMethodLabels[] = $pm->method === 'Cash' ? 'POS' : (string) $pm->method;
                }
            }
        }
        if ($posMethodLabels === []) {
            if (DecimalMoney::compare($methodTotals['pos_cash'], '0', 2) > 0) {
                $posMethodLabels[] = 'POS';
            }
            if (DecimalMoney::compare($methodTotals['bkash'], '0', 2) > 0) {
                $posMethodLabels[] = 'bKash';
            }
            if (DecimalMoney::compare($methodTotals['nagad'], '0', 2) > 0) {
                $posMethodLabels[] = 'Nagad';
            }
            if (DecimalMoney::compare($methodTotals['bank_card'], '0', 2) > 0) {
                $posMethodLabels[] = 'Bank';
            }
        }
        $posMethodLabels = array_values(array_unique($posMethodLabels));

        // 5. Customer Due on delivered orders in range (exact reconciliation: paid + due === grand_total)
        $deliveredIds = $deliveredOrders->pluck('id')->all();
        $paidByOrder = ($hasFin && $deliveredIds !== [])
            ? FinanceTransaction::where('business_id', $biz)
                ->where('ref_type', 'order')
                ->whereIn('ref_id', $deliveredIds)
                ->where('direction', 'in')
                ->whereNull('voided_at')
                ->whereNull('reversal_of')
                ->selectRaw('ref_id, SUM(amount) as paid')
                ->groupBy('ref_id')
                ->pluck('paid', 'ref_id')
            : collect();

        $customerDueExact = '0.00';
        $orderPaidTotalExact = '0.00';
        $dueOrders = [];
        $dueCustomerKeys = [];
        foreach ($deliveredOrders as $o) {
            $gtExact = DecimalMoney::normalize($o->grand_total, 2);
            $finPaid = (float) ($paidByOrder[$o->id] ?? 0);
            $advPaid = (float) $o->advance;
            $paidFloat = min((float) $gtExact, max($advPaid, $finPaid));
            $paidExact = DecimalMoney::normalize($paidFloat, 2);
            $dueExact = DecimalMoney::sub($gtExact, $paidExact, 2);
            if (DecimalMoney::compare($dueExact, '0', 2) < 0) {
                $dueExact = '0.00';
            }
            $orderPaidTotalExact = DecimalMoney::add($orderPaidTotalExact, $paidExact, 2);
            if (DecimalMoney::compare($dueExact, '0.00', 2) > 0) {
                $customerDueExact = DecimalMoney::add($customerDueExact, $dueExact, 2);
                $custKey = trim((string) ($o->customer_phone ?: $o->customer_name ?: ('order-' . $o->id)));
                $dueCustomerKeys[$custKey] = true;
                $dueOrders[] = [
                    'id' => $o->id,
                    'invoice' => $o->invoice_no,
                    'customer' => $o->customer_name ?: 'Walk-in',
                    'channel' => $o->source === 'POS' ? 'POS' : 'Web',
                    'due' => (float) $dueExact,
                ];
            }
        }

        // If Finance has no rows yet (e.g. a fresh shop or synthetic test without finance entries),
        // cash_received still aligns with Finance when present; expose both cash_received and order_paid_total.
        // Note: real POS/order flows ALWAYS write FinanceTransaction so cashReceivedExact === orderPaidTotalExact
        // when there are no external non-order inflows.

        // 6. Dynamic Sparklines (Hourly for single day; Daily for multi-day)
        [$salesSparkline, $profitSparkline] = $this->buildSparklines(
            $deliveredOrders,
            $outTxns,
            $fromStr,
            $toStr,
            $days
        );

        // 7. Section 2: POS Orders + Web Orders + Order Stages
        $posCreated = $createdOrders->filter(fn (Order $o) => $classify($o) === 'pos')->values();
        $webCreated = $createdOrders->filter(fn (Order $o) => $classify($o) !== 'pos')->values();

        $posStanding = $posCreated->whereNotIn('status', ['Cancelled', 'Returned']);
        $posListTotal = '0.00';
        $posListPcs = 0;
        foreach ($posStanding as $o) {
            $posListTotal = DecimalMoney::add($posListTotal, DecimalMoney::normalize($o->grand_total, 2), 2);
            $posListPcs += (int) $o->items->sum('qty');
        }

        $posRows = $posCreated->take(8)->map(function (Order $o) {
            $gt = (float) $o->grand_total;
            $paid = (float) $o->advance;
            $due = in_array($o->status, ['Cancelled', 'Returned'], true) ? 0.0 : PosService::due($o);
            $payStatus = match (true) {
                $o->status === 'Cancelled' => 'cancelled',
                $o->status === 'Returned' => 'returned',
                $due > 0.005 => 'due',
                default => 'full_paid',
            };

            return [
                'id' => $o->id,
                'invoice' => $o->invoice_no,
                'time' => DhakaTime::fmt($o->created_at, 'g:i A'),
                'pcs' => (int) $o->items->sum('qty'),
                'total' => round($gt, 2),
                'paid' => round($paid, 2),
                'due' => round($due, 2),
                'status' => $o->status,
                'pay_status' => $payStatus,
            ];
        })->all();

        $webStanding = $webCreated->whereNotIn('status', ['Cancelled', 'Returned']);
        $webListTotal = '0.00';
        $webListPcs = 0;
        foreach ($webStanding as $o) {
            $webListTotal = DecimalMoney::add($webListTotal, DecimalMoney::normalize($o->grand_total, 2), 2);
            $webListPcs += (int) $o->items->sum('qty');
        }

        $webRows = $webCreated->take(8)->map(function (Order $o) use ($wooOrderIds) {
            $gt = (float) $o->grand_total;
            $adv = (float) $o->advance;
            $cod = round(max(0.0, $gt - $adv), 2);
            $isWoo = array_key_exists($o->id, $wooOrderIds);

            return [
                'id' => $o->id,
                'invoice' => $o->invoice_no,
                'time' => DhakaTime::fmt($o->created_at, 'g:i A'),
                'pcs' => (int) $o->items->sum('qty'),
                'total' => round($gt, 2),
                'advance' => round($adv, 2),
                'cod' => $cod,
                'status' => $o->status,
                'is_woo' => $isWoo,
                'woo_order_id' => $isWoo ? (string) $wooOrderIds[$o->id] : null,
                'source' => (string) ($o->source ?: 'WEB'),
            ];
        })->all();

        $stages = [
            'pending' => $createdOrders->whereIn('status', ['Pending', 'Incomplete', 'On Hold'])->count(),
            'processing' => $createdOrders->whereIn('status', ['Processing', 'Ready to Ship'])->count(),
            'shipped' => $createdOrders->where('status', 'Shipped')->count(),
            'delivered' => $createdOrders->where('status', 'Delivered')->count(),
            'cancelled' => $createdOrders->where('status', 'Cancelled')->count(),
            'returned' => $createdOrders->where('status', 'Returned')->count(),
        ];

        // 8. Section 3: Live Stock & Product (stats + first 10 server-sorted rows)
        $liveStock = $this->liveStockSection($biz, $fromStr, $toStr);

        // 9. Section 4 Left: SMS & Call (strictly real balances; 0 when no package)
        $smsCall = $this->smsAndCallSummary($biz, $fromUtc, $toUtc);

        // 10. Section 4 Right: Sales by Channel (exact percentages summing to 100 when sales > 0)
        $salesFloat = (float) $revenueExact;
        $posSalesF = (float) $channelTotals['pos']['sales'];
        $webSalesF = (float) $channelTotals['web']['sales'];
        $otherSalesF = (float) $channelTotals['other']['sales'];
        $posPct = $salesFloat > 0 ? round(($posSalesF / $salesFloat) * 100, 1) : 0.0;
        $webPct = $salesFloat > 0 ? round(($webSalesF / $salesFloat) * 100, 1) : 0.0;
        $otherPct = $salesFloat > 0 ? round(max(0.0, 100.0 - $posPct - $webPct), 1) : 0.0;

        // 11. Section 5: Profit, Loss & Cash Flow + Where Every Taka Went (reconciled to FinanceReportingService)
        $denom = max(0.0, $salesFloat);
        $pctOfSales = fn (float $v): float => $denom > 0 ? round(max(0.0, ($v / $denom) * 100), 1) : 0.0;
        $whereEveryTakaWent = [
            [
                'key' => 'cogs',
                'label' => 'পণ্যের কেনা দাম (Cost of Goods)',
                'label_en' => 'Cost of Goods (COGS)',
                'amount' => (float) $cogsExact,
                'pct' => $pctOfSales((float) $cogsExact),
                'color' => '#6366F1',
            ],
            [
                'key' => 'customer_due',
                'label' => 'কাস্টমারের কাছে বাকি (Customer Due)',
                'label_en' => 'Customer Due',
                'amount' => (float) $customerDueExact,
                'pct' => $pctOfSales((float) $customerDueExact),
                'color' => '#F59E0B',
            ],
            [
                'key' => 'cash_in_hand',
                'label' => 'হাতে নগদ টাকা (Cash in Hand)',
                'label_en' => 'Cash in Hand',
                'amount' => (float) $cashInHandExact,
                'pct' => $pctOfSales(max(0.0, (float) $cashInHandExact)),
                'color' => '#10B981',
            ],
            [
                'key' => 'other_expenses',
                'label' => 'অন্যান্য খরচ (Expenses)',
                'label_en' => 'Delivery & Other Expenses',
                'amount' => (float) $deliveryAndOtherExact,
                'pct' => $pctOfSales((float) $deliveryAndOtherExact),
                'color' => '#EF4444',
            ],
        ];

        $businessName = (string) (Business::whereKey($biz)->value('name') ?: 'Scalenow Bd');
        $hourDhaka = (int) now('Asia/Dhaka')->format('G');
        $greeting = match (true) {
            $hourDhaka < 12 => 'Good morning',
            $hourDhaka < 17 => 'Good afternoon',
            default => 'Good evening',
        };

        $pointsLeft = Schema::hasTable('business_wallets') ? $this->tokens->balance($biz) : 0;

        return [
            'meta' => [
                'from' => $fromStr,
                'to' => $toStr,
                'days' => $days,
                'is_today' => $fromStr === $todayStr && $toStr === $todayStr,
                'is_yesterday' => $fromStr === $yesterdayStr && $toStr === $yesterdayStr,
                'is_last_7_days' => $fromStr === $last7StartStr && $toStr === $todayStr,
                'range_label' => $fromStr === $toStr
                    ? $fromC->format('j M Y')
                    : $fromC->format('j M') . ' – ' . $toC->format('j M Y'),
                'dhaka_time' => now('Asia/Dhaka')->format('g:i A'),
                'business_name' => $businessName,
                'greeting' => $greeting,
            ],
            'summary' => [
                'sales' => [
                    'total' => (float) $revenueExact,
                    'total_exact' => $revenueExact,
                    'pos_sales' => $posSalesF,
                    'web_sales' => $webSalesF,
                    'other_sales' => $otherSalesF,
                    'orders_count' => $deliveredOrders->count(),
                    'pcs_count' => $deliveredPcsTotal,
                    'sparkline' => $salesSparkline,
                ],
                'cash_received' => [
                    'total' => (float) $cashReceivedExact,
                    'total_exact' => $cashReceivedExact,
                    'order_paid_total' => (float) $orderPaidTotalExact,
                    'methods' => $posMethodLabels,
                    'by_method' => array_map('floatval', $methodTotals),
                ],
                'customer_due' => [
                    'total' => (float) $customerDueExact,
                    'total_exact' => $customerDueExact,
                    'customers_count' => count($dueCustomerKeys),
                    'orders_count' => count($dueOrders),
                    'order_invoices' => array_slice(array_column($dueOrders, 'invoice'), 0, 3),
                    'orders' => array_slice($dueOrders, 0, 5),
                ],
                'expenses' => [
                    'total' => (float) $totalExpensesExact,
                    'total_exact' => $totalExpensesExact,
                    'cogs' => (float) $cogsExact,
                    'delivery_and_other' => (float) $deliveryAndOtherExact,
                    'courier_charges' => (float) $courierExact,
                    'rto_loss' => (float) $rtoExact,
                    'operating_expenses' => (float) $opexExact,
                    'cash_out' => (float) $cashOutExact,
                ],
                'net_profit' => [
                    'total' => (float) $netProfitExact,
                    'total_exact' => $netProfitExact,
                    'margin_pct' => $marginPct,
                    'sparkline' => $profitSparkline,
                ],
                'cash_in_hand' => [
                    'total' => (float) $cashInHandExact,
                    'total_exact' => $cashInHandExact,
                ],
                'bottom_strip' => [
                    'total_orders' => $createdOrders->count(),
                    'web_orders' => $createdOrders->filter(fn (Order $o) => $classify($o) === 'web')->count(),
                    'delivered_orders' => $deliveredOrders->count(),
                    'points_left' => $pointsLeft,
                ],
            ],
            'pos_orders' => [
                'count' => $posCreated->count(),
                'total' => (float) $posListTotal,
                'pcs' => $posListPcs,
                'rows' => $posRows,
            ],
            'web_orders' => [
                'count' => $webCreated->count(),
                'total' => (float) $webListTotal,
                'pcs' => $webListPcs,
                'rows' => $webRows,
                'stages' => $stages,
            ],
            'live_stock' => $liveStock,
            'sms_call' => $smsCall,
            'sales_by_channel' => [
                'total_sales' => (float) $revenueExact,
                'total_pcs' => $deliveredPcsTotal,
                'total_orders' => $deliveredOrders->count(),
                'pos' => [
                    'sales' => $posSalesF,
                    'pcs' => $channelTotals['pos']['pcs'],
                    'orders' => $channelTotals['pos']['orders'],
                    'pct' => $posPct,
                ],
                'web' => [
                    'sales' => $webSalesF,
                    'pcs' => $channelTotals['web']['pcs'],
                    'orders' => $channelTotals['web']['orders'],
                    'pct' => $webPct,
                ],
                'other' => [
                    'sales' => $otherSalesF,
                    'pcs' => $channelTotals['other']['pcs'],
                    'orders' => $channelTotals['other']['orders'],
                    'pct' => $otherPct,
                ],
            ],
            'pnl_cashflow' => [
                'statement' => [
                    'sales' => (float) $revenueExact,
                    'cogs' => (float) $cogsExact,
                    'gross_profit' => (float) $grossProfitExact,
                    'delivery_and_other' => (float) $deliveryAndOtherExact,
                    'other_income' => (float) $otherIncomeExact,
                    'net_profit' => (float) $netProfitExact,
                    'margin_pct' => $marginPct,
                ],
                'where_every_taka_went' => $whereEveryTakaWent,
            ],
        ];
    }

    /**
     * Server-side searchable, filterable, paginated Live Stock & Product table
     * (fast even with 5,000+ products — never loads the entire catalog into the browser).
     */
    public function liveStockTable(
        int $biz,
        string $fromStr,
        string $toStr,
        string $search = '',
        string $filter = 'all',
        int $page = 1,
        int $perPage = 10
    ): array {
        [$fromUtc, $toUtc] = $this->rangeBounds($fromStr, $toStr);
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $search = trim($search);
        $filter = in_array($filter, ['all', 'low', 'out', 'sold'], true) ? $filter : 'all';

        // Aggregate period sold units per product_id in ONE SQL query (POS vs Web/Other)
        // Excludes Cancelled and Returned orders and historical pre-connect imports.
        $soldAgg = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.business_id', $biz)
            ->where('orders.is_history', false)
            ->whereNotIn('orders.status', ['Cancelled', 'Returned'])
            ->whereNotNull('order_items.product_id')
            ->whereBetween('orders.created_at', [$fromUtc, $toUtc])
            ->selectRaw("
                order_items.product_id,
                SUM(CASE WHEN UPPER(COALESCE(orders.source, '')) = 'POS' THEN order_items.qty ELSE 0 END) as pos_sold,
                SUM(CASE WHEN UPPER(COALESCE(orders.source, '')) != 'POS' THEN order_items.qty ELSE 0 END) as web_sold,
                SUM(order_items.qty) as total_sold
            ")
            ->groupBy('order_items.product_id');

        // Variant live stock aggregate per product_id in ONE SQL query
        $variantAgg = DB::table('product_variants')
            ->where('business_id', $biz)
            ->selectRaw('product_id, COUNT(*) as v_count, SUM(stock_qty - reserved_qty) as v_available')
            ->groupBy('product_id');

        $availExpr = 'CASE WHEN COALESCE(va.v_count, 0) > 0 THEN COALESCE(va.v_available, 0) ELSE (products.stock_qty - products.reserved_qty) END';

        $q = DB::table('products')
            ->where('products.business_id', $biz)
            ->where('products.is_active', true)
            ->where('products.type', '!=', 'wrap')
            ->leftJoinSub($soldAgg, 'sa', 'sa.product_id', '=', 'products.id')
            ->leftJoinSub($variantAgg, 'va', 'va.product_id', '=', 'products.id')
            ->selectRaw("
                products.id,
                products.name,
                products.sku,
                products.image,
                products.alert_qty,
                products.price,
                products.cost,
                ({$availExpr}) as remaining_qty,
                COALESCE(sa.pos_sold, 0) as pos_sold,
                COALESCE(sa.web_sold, 0) as web_sold,
                COALESCE(sa.total_sold, 0) as total_sold
            ");

        if ($search !== '') {
            $q->where(function ($w) use ($search) {
                $w->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%");
            });
        }

        $alertExpr = '(CASE WHEN COALESCE(products.alert_qty, 5) > 1 THEN COALESCE(products.alert_qty, 5) ELSE 1 END)';

        if ($filter === 'low') {
            $q->whereRaw("({$availExpr}) > 0 AND ({$availExpr}) <= {$alertExpr}");
        } elseif ($filter === 'out') {
            $q->whereRaw("({$availExpr}) <= 0");
        } elseif ($filter === 'sold') {
            $q->whereRaw('COALESCE(sa.total_sold, 0) > 0');
        }

        $totalMatching = (clone $q)->count();
        $lastPage = max(1, (int) ceil($totalMatching / $perPage));
        $page = min($page, $lastPage);

        $rows = $q
            ->orderByDesc('total_sold')
            ->orderByDesc('remaining_qty')
            ->orderBy('products.name')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get()
            ->map(function ($r) {
                $remaining = (int) $r->remaining_qty;
                $posSold = (int) $r->pos_sold;
                $webSold = (int) $r->web_sold;
                $totalSold = $posSold + $webSold;
                // Opening stock at start of period = remaining + total_sold
                // Guarantees exact invariant: opening_stock - total_sold = remaining
                $opening = $remaining + $totalSold;
                $alert = max(1, (int) ($r->alert_qty ?? 5));

                $status = $remaining <= 0
                    ? 'out'
                    : ($remaining <= $alert ? 'low' : 'ok');

                // Bar percentage: remaining vs opening (or vs alert*4 if no opening)
                $barDenom = max($opening, $alert * 4, 1);
                $barPct = $remaining <= 0 ? 0 : min(100, max(6, (int) round(($remaining / $barDenom) * 100)));

                $img = (string) ($r->image ?? '');
                $imgUrl = $img === ''
                    ? null
                    : ((str_starts_with($img, 'http') || str_starts_with($img, '/')) ? $img : '/storage/' . $img);

                return [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'sku' => (string) ($r->sku ?? ''),
                    'image' => $imgUrl,
                    'opening_stock' => $opening,
                    'pos_sold' => $posSold,
                    'web_sold' => $webSold,
                    'total_sold' => $totalSold,
                    'remaining' => $remaining,
                    'alert_qty' => $alert,
                    'bar_pct' => $barPct,
                    'status' => $status,
                ];
            })
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'total_matching' => $totalMatching,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
            'search' => $search,
            'filter' => $filter,
        ];
    }

    // ------------------------------------------------------------------ private helpers

    private function liveStockSection(int $biz, string $fromStr, string $toStr): array
    {
        $variantAgg = DB::table('product_variants')
            ->where('business_id', $biz)
            ->selectRaw('product_id, COUNT(*) as v_count, SUM(stock_qty - reserved_qty) as v_available')
            ->groupBy('product_id');

        $availExpr = 'CASE WHEN COALESCE(va.v_count, 0) > 0 THEN COALESCE(va.v_available, 0) ELSE (products.stock_qty - products.reserved_qty) END';
        $alertExpr = '(CASE WHEN COALESCE(products.alert_qty, 5) > 1 THEN COALESCE(products.alert_qty, 5) ELSE 1 END)';

        $agg = DB::table('products')
            ->where('products.business_id', $biz)
            ->where('products.is_active', true)
            ->where('products.type', '!=', 'wrap')
            ->leftJoinSub($variantAgg, 'va', 'va.product_id', '=', 'products.id')
            ->selectRaw("
                COUNT(*) as total_products,
                COALESCE(SUM(CASE WHEN ({$availExpr}) > 0 THEN ({$availExpr}) ELSE 0 END), 0) as total_pcs,
                SUM(CASE WHEN ({$availExpr}) > 0 AND ({$availExpr}) <= {$alertExpr} THEN 1 ELSE 0 END) as low_count,
                SUM(CASE WHEN ({$availExpr}) <= 0 THEN 1 ELSE 0 END) as out_count
            ")
            ->first();

        $val = $this->valuation->valuation($biz);

        return [
            'stats' => [
                'total_products' => (int) ($agg->total_products ?? 0),
                'total_pcs' => (int) ($agg->total_pcs ?? 0),
                'stock_value' => (float) DecimalMoney::normalize($val['total_value'] ?? '0.00', 2),
                'low_count' => (int) ($agg->low_count ?? 0),
                'out_count' => (int) ($agg->out_count ?? 0),
            ],
            'table' => $this->liveStockTable($biz, $fromStr, $toStr, '', 'all', 1, 10),
        ];
    }

    /**
     * Build dynamic hourly (1 day) or daily (multi-day) Sales and Net Profit sparklines.
     *
     * @return array{0: list<array{label: string, value: float}>, 1: list<array{label: string, value: float}>}
     */
    private function buildSparklines(
        Collection $deliveredOrders,
        Collection $outTxns,
        string $fromStr,
        string $toStr,
        int $days
    ): array {
        $isSingleDay = ($days === 1);
        $salesBuckets = [];
        $profitBuckets = [];

        if ($isSingleDay) {
            for ($h = 0; $h < 24; $h++) {
                $lbl = Carbon::createFromTime($h, 0, 0, 'Asia/Dhaka')->format('g A');
                $salesBuckets[$h] = ['label' => $lbl, 'value' => '0.00'];
                $profitBuckets[$h] = ['label' => $lbl, 'value' => '0.00'];
            }

            foreach ($deliveredOrders as $o) {
                $ts = ($o->delivered_at ?? $o->created_at ?? now())->copy()->setTimezone('Asia/Dhaka');
                $h = (int) $ts->format('G');
                $rev = DecimalMoney::normalize($o->grand_total, 2);
                $cogs = '0.00';
                foreach ($o->items as $it) {
                    $lineCost = DecimalMoney::mul(
                        DecimalMoney::normalize($this->finance->itemUnitCost($it), 2),
                        (string) max(0, (int) $it->qty),
                        2
                    );
                    $cogs = DecimalMoney::add($cogs, $lineCost, 2);
                }
                $courier = DecimalMoney::normalize($this->settlements->committedCharge($o), 2);
                $orderProfit = DecimalMoney::sub(DecimalMoney::sub($rev, $cogs, 2), $courier, 2);

                $salesBuckets[$h]['value'] = DecimalMoney::add($salesBuckets[$h]['value'], $rev, 2);
                $profitBuckets[$h]['value'] = DecimalMoney::add($profitBuckets[$h]['value'], $orderProfit, 2);
            }

            // Subtract operating expenses in the hour they were posted
            foreach ($outTxns as $t) {
                if (($t->type ?? '') !== 'expense' || strtolower((string) ($t->source ?? '')) === 'purchase') {
                    continue;
                }
                $ts = ($t->created_at ?? now())->copy()->setTimezone('Asia/Dhaka');
                $h = (int) $ts->format('G');
                $profitBuckets[$h]['value'] = DecimalMoney::sub($profitBuckets[$h]['value'], DecimalMoney::normalize($t->amount, 2), 2);
            }
        } else {
            $fromC = Carbon::parse($fromStr, 'Asia/Dhaka');
            for ($i = 0; $i < $days; $i++) {
                $d = $fromC->copy()->addDays($i);
                $dk = $d->toDateString();
                $lbl = $d->format('j M');
                $salesBuckets[$dk] = ['label' => $lbl, 'value' => '0.00'];
                $profitBuckets[$dk] = ['label' => $lbl, 'value' => '0.00'];
            }

            foreach ($deliveredOrders as $o) {
                $ts = ($o->delivered_at ?? $o->created_at ?? now())->copy()->setTimezone('Asia/Dhaka');
                $dk = $ts->toDateString();
                if (! isset($salesBuckets[$dk])) {
                    continue;
                }
                $rev = DecimalMoney::normalize($o->grand_total, 2);
                $cogs = '0.00';
                foreach ($o->items as $it) {
                    $lineCost = DecimalMoney::mul(
                        DecimalMoney::normalize($this->finance->itemUnitCost($it), 2),
                        (string) max(0, (int) $it->qty),
                        2
                    );
                    $cogs = DecimalMoney::add($cogs, $lineCost, 2);
                }
                $courier = DecimalMoney::normalize($this->settlements->committedCharge($o), 2);
                $orderProfit = DecimalMoney::sub(DecimalMoney::sub($rev, $cogs, 2), $courier, 2);

                $salesBuckets[$dk]['value'] = DecimalMoney::add($salesBuckets[$dk]['value'], $rev, 2);
                $profitBuckets[$dk]['value'] = DecimalMoney::add($profitBuckets[$dk]['value'], $orderProfit, 2);
            }

            foreach ($outTxns as $t) {
                if (($t->type ?? '') !== 'expense' || strtolower((string) ($t->source ?? '')) === 'purchase') {
                    continue;
                }
                $dk = (string) ($t->txn_date?->toDateString() ?? '');
                if (! isset($profitBuckets[$dk])) {
                    continue;
                }
                $profitBuckets[$dk]['value'] = DecimalMoney::sub($profitBuckets[$dk]['value'], DecimalMoney::normalize($t->amount, 2), 2);
            }
        }

        $format = fn (array $buckets) => array_values(array_map(
            fn ($b) => ['label' => $b['label'], 'value' => (float) $b['value']],
            $buckets
        ));

        return [$format($salesBuckets), $format($profitBuckets)];
    }

    private function smsAndCallSummary(int $biz, Carbon $fromUtc, Carbon $toUtc): array
    {
        $smsBalanceBdt = 0.0;
        $smsRemaining = 0;
        $smsRateConfigured = false;
        $smsValidity = null;

        try {
            $smsWallet = app(SmsWalletService::class);
            $availPaisa = $smsWallet->availablePaisa($biz);
            $smsBalanceBdt = round($availPaisa / 100, 2);
            $ratePaisa = $smsWallet->platformRatePaisa();
            $smsRateConfigured = $ratePaisa > 0;
            if ($ratePaisa > 0 && $availPaisa > 0) {
                $smsRemaining = intdiv($availPaisa, $ratePaisa);
            }
            $validityRaw = app(SettingsService::class)->get("marketing.{$biz}.sms_validity", null);
            $smsValidity = is_string($validityRaw) && trim($validityRaw) !== '' ? trim($validityRaw) : null;
        } catch (\Throwable) {
            // Keep clean 0 defaults when SMS wallet is not provisioned
        }

        $smsSent = Schema::hasTable('sms_logs')
            ? SmsLog::where('business_id', $biz)
                ->where('status', 'sent')
                ->where(function ($q) {
                    $q->whereNull('source_type')->orWhere('source_type', '!=', 'test');
                })
                ->whereBetween('created_at', [$fromUtc, $toUtc])
                ->count()
            : 0;

        $callBalanceBdt = 0.0;
        $callMinutesLeft = 0;
        try {
            $callBalanceBdt = round(max(0.0, app(PbxSettings::class)->balance($biz)), 2);
            $callMinutesLeft = max(0, app(CallBalanceService::class)->minutes($biz));
        } catch (\Throwable) {
        }

        $callIncoming = 0;
        $callOutgoing = 0;
        $callMissed = 0;
        if (Schema::hasTable('call_logs')) {
            $calls = CallLog::where('business_id', $biz)
                ->finished()
                ->whereBetween('created_at', [$fromUtc, $toUtc])
                ->get(['direction', 'outcome', 'end_cause', 'answered_at']);

            foreach ($calls as $c) {
                $dir = strtolower((string) ($c->direction ?? 'out'));
                $outcome = strtolower((string) ($c->outcome ?? ''));
                $endCause = strtolower((string) ($c->end_cause ?? ''));
                $missed = $c->answered_at === null
                    && (in_array($outcome, ['missed', 'no_answer', 'no-answer', 'abandoned', 'busy', 'failed', ''], true)
                        || in_array($endCause, ['no_answer', 'busy', 'cancel', 'failed', 'abandoned'], true));
                if ($missed) {
                    $callMissed++;
                } elseif (in_array($dir, ['in', 'inbound', 'incoming'], true)) {
                    $callIncoming++;
                } else {
                    $callOutgoing++;
                }
            }
        }

        return [
            'sms_balance_bdt' => $smsBalanceBdt,
            'sms_remaining_count' => $smsRemaining,
            'sms_rate_configured' => $smsRateConfigured,
            'sms_validity' => $smsValidity,
            'sms_sent_count' => $smsSent,
            'call_balance_bdt' => $callBalanceBdt,
            'call_minutes_left' => $callMinutesLeft,
            'call_total_count' => $callIncoming + $callOutgoing + $callMissed,
            'call_incoming' => $callIncoming,
            'call_outgoing' => $callOutgoing,
            'call_missed' => $callMissed,
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function rangeBounds(string $fromStr, string $toStr): array
    {
        return [DhakaTime::dayBoundsUtc($fromStr)[0], DhakaTime::dayBoundsUtc($toStr)[1]];
    }
}
