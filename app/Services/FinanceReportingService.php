<?php

namespace App\Services;

use App\Http\Controllers\FinanceController;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 4.1: Single shared source of truth for Finance reporting & future Reports module.
 * Every numeric return exposes exact decimal strings (bcmath / DecimalMoney) alongside floats;
 * rounding/formatting is strictly a presentation-layer concern (Owner Decision 9).
 */
class FinanceReportingService
{
    public const INTERNAL_TRANSFER_TYPES = ['transfer', 'deposit', 'withdrawal'];

    public function __construct(
        private FinanceService $fin,
        private SettlementService $settlements,
        private InventoryValuationService $inventory,
    ) {}

    /**
     * Exact P&L statement for a Dhaka period (Delivery Date basis for sales/COGS/courier/RTO;
     * Transaction Date basis for operating expenses & other income).
     */
    public function profitAndLoss(int $businessId, Carbon $from, Carbon $to): array
    {
        $figs = $this->fin->figures($businessId, $from, $to);
        $fromDate = $from->copy()->setTimezone(DhakaTime::TZ)->toDateString();
        $toDate = $to->copy()->setTimezone(DhakaTime::TZ)->toDateString();

        $revenue = DecimalMoney::normalize($figs['revenue'] ?? 0, 2);
        $cogs = DecimalMoney::normalize($figs['productCost'] ?? 0, 2);
        $grossProfit = DecimalMoney::sub($revenue, $cogs, 2);
        $courierCharges = DecimalMoney::normalize($figs['courierCharges'] ?? 0, 2);
        $rtoLoss = DecimalMoney::normalize($figs['rtoLoss'] ?? 0, 2);
        $contributionMargin = DecimalMoney::sub(DecimalMoney::sub($grossProfit, $courierCharges, 2), $rtoLoss, 2);
        $otherIncome = DecimalMoney::normalize($figs['otherIncome'] ?? 0, 2);

        // Category-wise operating expenses (excludes supplier stock purchases)
        $opTxns = FinanceTransaction::where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereNull('voided_at')
            ->whereNull('reversal_of')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
            ->whereDate('txn_date', '>=', $fromDate)
            ->whereDate('txn_date', '<=', $toDate)
            ->with('category')
            ->get();

        $buckets = [
            'ads' => DecimalMoney::normalize($figs['metaAdSpend'] ?? 0, 2),
            'salary' => '0.00',
            'packaging' => '0.00',
            'rent' => '0.00',
            'sms' => DecimalMoney::normalize($figs['smsCost'] ?? 0, 2),
            'warranty' => '0.00',
            'damage' => DecimalMoney::normalize($figs['damageLoss'] ?? 0, 2),
            'platform_bills' => DecimalMoney::normalize($figs['platformBills'] ?? 0, 2),
            'other' => '0.00',
        ];

        $hasSysKey = Schema::hasColumn('finance_categories', 'system_key');
        foreach ($opTxns as $t) {
            $amt = DecimalMoney::normalize($t->amount, 2);
            $sysKey = $hasSysKey ? (string) ($t->category?->system_key ?? '') : '';
            $catName = mb_strtolower((string) ($t->category?->name ?? ''));
            $src = (string) ($t->source ?? '');

            $bucket = match (true) {
                $src === 'warranty' => 'warranty',
                $src === 'payroll' || $sysKey === 'salary' || str_contains($catName, 'salary') || str_contains($catName, 'বেতন') => 'salary',
                $src === 'ads' || $sysKey === 'ads' || $catName === 'ad' || str_contains($catName, 'বিজ্ঞাপন') => 'ads',
                $sysKey === 'packaging' || str_contains($catName, 'packag') || str_contains($catName, 'প্যাকেজ') => 'packaging',
                $sysKey === 'rent' || str_contains($catName, 'rent') || str_contains($catName, 'ভাড়া') || str_contains($catName, 'ভাড়া') => 'rent',
                $sysKey === 'courier' || $catName === 'কুরিয়ার' => null, // already captured in courierCharges
                default => 'other',
            };

            if ($bucket !== null) {
                $buckets[$bucket] = DecimalMoney::add($buckets[$bucket], $amt, 2);
            }
        }

        $totalOpEx = DecimalMoney::sum(array_values($buckets), 2);
        $netProfit = DecimalMoney::sub(DecimalMoney::add($contributionMargin, $otherIncome, 2), $totalOpEx, 2);

        return [
            'period' => ['from' => $fromDate, 'to' => $toDate, 'basis' => 'delivered_date'],
            'revenue' => $revenue,
            'cogs' => $cogs,
            'gross_profit' => $grossProfit,
            'courier_charges' => $courierCharges,
            'rto_loss' => $rtoLoss,
            'contribution_margin' => $contributionMargin,
            'other_income' => $otherIncome,
            'operating_expenses_by_category' => $buckets,
            'total_operating_expenses' => $totalOpEx,
            'net_profit' => $netProfit,
            'margin_pct' => DecimalMoney::compare($revenue, '0', 2) > 0
                ? (int) round(((float) $netProfit / (float) $revenue) * 100)
                : 0,
            'delivered_orders' => (int) ($figs['deliveredOrders'] ?? 0),
            'estimated_courier_orders' => (int) ($figs['estimatedCourierOrders'] ?? 0),
            'figures' => $figs,
        ];
    }

    /**
     * Exact cash position per account and by type (all-time cash basis).
     */
    public function cashPosition(int $businessId): array
    {
        $accounts = FinanceAccount::where('business_id', $businessId)
            ->orderBy('sort')->orderBy('id')->get();

        $rows = [];
        $byType = ['cash' => '0.00', 'mobile' => '0.00', 'bank' => '0.00'];
        $totalActive = '0.00';

        $sums = FinanceTransaction::where('business_id', $businessId)
            ->selectRaw("account_id,
                SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END) as sum_in,
                SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END) as sum_out")
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        foreach ($accounts as $a) {
            $open = DecimalMoney::normalize($a->opening_balance, 2);
            $in = DecimalMoney::normalize($sums->get($a->id)?->sum_in ?? 0, 2);
            $out = DecimalMoney::normalize($sums->get($a->id)?->sum_out ?? 0, 2);
            $bal = DecimalMoney::sub(DecimalMoney::add($open, $in, 2), $out, 2);

            $rows[] = [
                'id' => $a->id,
                'name' => $a->name,
                'type' => $a->type,
                'active' => (bool) $a->active,
                'opening' => $open,
                'in' => $in,
                'out' => $out,
                'balance' => $bal,
                'balance_float' => (float) $bal,
            ];

            if ($a->active) {
                $totalActive = DecimalMoney::add($totalActive, $bal, 2);
                if (isset($byType[$a->type])) {
                    $byType[$a->type] = DecimalMoney::add($byType[$a->type], $bal, 2);
                }
            }
        }

        return [
            'accounts' => $rows,
            'by_type' => $byType,
            'total_active' => $totalActive,
            'total_active_float' => (float) $totalActive,
        ];
    }

    /**
     * Cash flow reconciliation for an account or all active accounts,
     * keeping internal transfers separated from external Cash In / Cash Out.
     */
    public function cashFlowSummary(int $businessId, ?int $accountId = null, ?string $fromDate = null, ?string $toDate = null): array
    {
        $accQuery = FinanceAccount::where('business_id', $businessId);
        if ($accountId) {
            $accQuery->where('id', $accountId);
        } else {
            $accQuery->where('active', true);
        }
        $accs = $accQuery->get();
        $accIds = $accs->pluck('id')->all();

        $opening = DecimalMoney::sum($accs->pluck('opening_balance'), 2);
        if ($accIds === []) {
            return [
                'opening' => '0.00', 'total_in' => '0.00', 'total_out' => '0.00',
                'external_in' => '0.00', 'external_out' => '0.00',
                'internal_transfers' => '0.00', 'closing' => '0.00',
            ];
        }

        $q = FinanceTransaction::where('business_id', $businessId)->whereIn('account_id', $accIds);
        if ($fromDate) {
            $q->whereDate('txn_date', '>=', $fromDate);
        }
        if ($toDate) {
            $q->whereDate('txn_date', '<=', $toDate);
        }

        $totalIn = DecimalMoney::normalize((clone $q)->where('direction', 'in')->sum('amount'), 2);
        $totalOut = DecimalMoney::normalize((clone $q)->where('direction', 'out')->sum('amount'), 2);
        $closing = DecimalMoney::sub(DecimalMoney::add($opening, $totalIn, 2), $totalOut, 2);

        $liveExt = (clone $q)->whereNull('voided_at')->whereNull('reversal_of')->whereNotIn('type', self::INTERNAL_TRANSFER_TYPES);
        $extIn = DecimalMoney::normalize((clone $liveExt)->where('direction', 'in')->sum('amount'), 2);
        $extOut = DecimalMoney::normalize((clone $liveExt)->where('direction', 'out')->sum('amount'), 2);
        $internalXfer = DecimalMoney::normalize(
            (clone $q)->whereNull('voided_at')->whereNull('reversal_of')
                ->whereIn('type', self::INTERNAL_TRANSFER_TYPES)
                ->where('direction', 'out')
                ->sum('amount'),
            2,
        );

        return [
            'opening' => $opening,
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'external_in' => $extIn,
            'external_out' => $extOut,
            'internal_transfers' => $internalXfer,
            'closing' => $closing,
        ];
    }

    /**
     * Balance-sheet snapshot: inventory valuation, courier receivable, POS dues,
     * supplier payables, and active customer advances held.
     */
    public function balanceSheetSnap(int $businessId): array
    {
        $inv = $this->inventory->valuation($businessId);
        $courier = $this->settlements->courierTotals($businessId);
        $dues = $this->fin->dues($businessId);
        $supplierPayable = Schema::hasTable('purchases')
            ? DecimalMoney::normalize(app(PurchaseService::class)->totalDue($businessId), 2)
            : '0.00';

        // Active customer advances held for live non-POS undelivered orders
        $advancesHeld = DecimalMoney::normalize(
            Order::where('business_id', $businessId)
                ->where('is_history', false)
                ->where('source', '!=', 'POS')
                ->whereIn('status', ['Pending', 'Processing', 'Shipped'])
                ->sum('advance'),
            2,
        );

        return [
            'inventory_valuation' => $inv['total_value'],
            'inventory_zero_cost_count' => $inv['zero_cost_count'],
            'courier_receivable' => DecimalMoney::normalize($courier['still'], 2),
            'pos_dues' => DecimalMoney::normalize($dues['total'], 2),
            'pos_dues_count' => $dues['count'],
            'supplier_payables' => $supplierPayable,
            'customer_advances' => $advancesHeld,
        ];
    }

    /**
     * Q3-003 fix: Compute stale unsettled courier payouts in SQL (no full-table PHP load),
     * filtering is_history = false, using COALESCE(delivered_at, updated_at) in Asia/Dhaka,
     * and sharing the exact STALE_PAYOUT_DAYS constant with the UI.
     *
     * @return array{count: int, amount: string, amount_float: float, days: int}
     */
    public function staleUnsettledPayouts(int $businessId, int $days = FinanceController::STALE_PAYOUT_DAYS): array
    {
        $cutoffUtc = DhakaTime::now()->subDays($days)->setTimezone('UTC')->toDateTimeString();

        $allocSub = DB::table('courier_settlement_allocations')
            ->selectRaw('order_id, SUM(amount) as settled_sum')
            ->groupBy('order_id');

        $query = DB::table('orders as o')
            ->leftJoinSub($allocSub, 'a', fn ($j) => $j->on('a.order_id', '=', 'o.id'))
            ->leftJoin('courier_methods as cm', 'cm.id', '=', 'o.courier_method_id')
            ->where('o.business_id', $businessId)
            ->where('o.status', 'Delivered')
            ->where('o.is_history', false)
            ->whereNotNull('o.courier_method_id')
            ->whereRaw('COALESCE(o.delivered_at, o.updated_at) < ?', [$cutoffUtc]);

        $hasSnaps = Schema::hasTable('order_finance_snapshots');
        if ($hasSnaps) {
            $query->leftJoin('order_finance_snapshots as snap', 'snap.order_id', '=', 'o.id');
        }

        $select = [
            'o.id',
            'o.grand_total',
            'o.advance',
            'o.district',
            'o.delivery_method',
            'cm.charge_inside_dhaka',
            'cm.charge_outside_dhaka',
            DB::raw('COALESCE(a.settled_sum, 0) as settled_sum'),
        ];
        if ($hasSnaps) {
            $select[] = 'snap.committed_courier_charge';
        }

        $rows = $query->get($select);
        $count = 0;
        $totalExact = '0.00';

        // Pre-fetch refunded advance order IDs in one indexed query to match Order::codAmount()
        $orderIds = $rows->pluck('id')->all();
        $refundedKeys = $orderIds !== []
            ? FinanceTransaction::where('business_id', $businessId)
                ->whereIn('idempotency_key', array_map(fn ($id) => 'advance-refund:order:'.$id, $orderIds))
                ->pluck('idempotency_key')
                ->flip()
                ->all()
            : [];

        foreach ($rows as $r) {
            $adv = isset($refundedKeys['advance-refund:order:'.$r->id]) ? '0.00' : DecimalMoney::normalize($r->advance ?? 0, 2);
            $cod = DecimalMoney::sub(DecimalMoney::normalize($r->grand_total ?? 0, 2), $adv, 2);
            if (DecimalMoney::compare($cod, '0', 2) < 0) {
                $cod = '0.00';
            }

            if ($hasSnaps && $r->committed_courier_charge !== null) {
                $charge = DecimalMoney::normalize($r->committed_courier_charge, 2);
            } else {
                $effDistrict = $r->district ?: $r->delivery_method;
                $inside = \App\Models\CourierMethod::isInsideDhaka($effDistrict);
                $charge = DecimalMoney::normalize($inside ? ($r->charge_inside_dhaka ?? 0) : ($r->charge_outside_dhaka ?? 0), 2);
            }

            $expected = DecimalMoney::sub($cod, $charge, 2);
            $settled = DecimalMoney::normalize($r->settled_sum ?? 0, 2);
            $diff = DecimalMoney::sub($expected, $settled, 2);

            if (DecimalMoney::compare($diff, '0.01', 2) > 0) {
                $count++;
                $totalExact = DecimalMoney::add($totalExact, $diff, 2);
            }
        }

        return [
            'count' => $count,
            'amount' => $totalExact,
            'amount_float' => (float) $totalExact,
            'days' => $days,
        ];
    }
}
