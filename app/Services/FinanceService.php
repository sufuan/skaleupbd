<?php

namespace App\Services;

use App\Models\ComboComponent;
use App\Models\FinanceAccount;
use App\Models\FinanceAdSpendSnapshot;
use App\Models\FinanceCategory;
use App\Models\FinanceSyncFailure;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderFinanceSnapshot;
use App\Models\PosPayment;
use App\Models\Product;
use App\Models\User;
use App\Models\WarrantyClaim;
use App\Models\WorkEvent;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * M14 Finance — one ledger, every figure from a single source.
 * Balances are arithmetic over ALL transaction rows: a void never deletes,
 * it posts an opposite reversal row, so the sums always reconcile.
 * Report totals (income/expense) count only live rows (not voided, not reversals).
 */
class FinanceService
{
    public const DEFAULT_CATEGORIES = [
        'income' => ['বিক্রি', 'অন্য আয়'],
        'expense' => ['Ad', 'Packaging', 'Courier', 'ভাড়া', 'Internet', 'বেতন', 'Return ক্ষতি', 'অন্যান্য'],
    ];

    public const DEFAULT_CATEGORY_KEYS = [
        'বিক্রি' => 'sales',
        'অন্য আয়' => 'other_income',
        'Ad' => 'ads',
        'Packaging' => 'packaging',
        'Courier' => 'courier',
        'ভাড়া' => 'rent',
        'Internet' => 'internet',
        'বেতন' => 'salary',
        'Return ক্ষতি' => 'return_loss',
        'অন্যান্য' => 'other',
    ];

    public function ensureCategories(int $businessId): void
    {
        // Platform admin without a shop (business_id 0/missing) has no
        // finance ledger to seed; inserting would FK-fail (live 500).
        if ($businessId <= 0 || ! DB::table('businesses')->where('id', $businessId)->exists()) {
            return;
        }
        if (FinanceCategory::where('business_id', $businessId)->exists()) {
            return;
        }
        $hasSysKey = Schema::hasColumn('finance_categories', 'system_key');
        foreach (self::DEFAULT_CATEGORIES as $kind => $names) {
            foreach ($names as $i => $name) {
                $attrs = [
                    'business_id' => $businessId, 'name' => $name, 'kind' => $kind,
                    'is_system' => $name === 'বিক্রি', 'sort' => $i,
                ];
                if ($hasSysKey) {
                    $attrs['system_key'] = self::DEFAULT_CATEGORY_KEYS[$name] ?? null;
                }
                FinanceCategory::create($attrs);
            }
        }
    }

    public function userMoneyPrecision(?User $user): string
    {
        if (! $user) {
            return MoneyFormatter::MODE_WHOLE;
        }
        $saved = app(SettingsService::class)->get('user.'.$user->id.'.money_precision', MoneyFormatter::MODE_WHOLE);

        return MoneyFormatter::normalizeMode(is_string($saved) ? $saved : null);
    }

    public function setUserMoneyPrecision(User $user, string $mode): string
    {
        $normalized = MoneyFormatter::normalizeMode($mode);
        app(SettingsService::class)->set('user.'.$user->id.'.money_precision', $normalized, $user->id);

        return $normalized;
    }

    /** Per-method default POS account ID configured in Finance settings (Step 1.5 / Decision 5). */
    public function posDefaultAccountId(int $businessId, string $method): ?int
    {
        $bucket = match (strtolower(trim($method))) {
            'cash' => 'cash',
            'bkash', 'nagad', 'rocket', 'mobile' => 'mobile',
            'bank', 'card' => 'bank',
            default => 'cash',
        };
        $id = (int) ($this->setting($businessId, 'pos_account_'.$bucket, 0) ?: 0);

        return $id > 0 ? $id : null;
    }

    public function canSeeBalances(User $user): bool
    {
        return ($user->finance_access ?? 'full') === 'full';
    }

    /** Settings are global key-value; finance prefs are namespaced per business. */
    private function skey(int $businessId, string $name): string
    {
        return 'finance.' . $businessId . '.' . $name;
    }

    public function setting(int $businessId, string $name, mixed $default = null): mixed
    {
        return app(SettingsService::class)->get($this->skey($businessId, $name), $default);
    }

    public function closedThrough(int $businessId): ?string
    {
        $v = $this->setting($businessId, 'closed_through');
        return $v ? (string) $v : null;
    }

    public function monthLocked(int $businessId, string $date): bool
    {
        $closed = $this->closedThrough($businessId);
        return $closed !== null && substr($date, 0, 7) <= $closed;
    }

    /** Post a transaction. Throws on locked month, non-positive amount, or invalid account. */
    public function post(int $businessId, array $data, ?User $actor = null): FinanceTransaction
    {
        $date = DhakaTime::date($data['txn_date'] ?? null);
        $amount = DecimalMoney::normalize($data['amount'] ?? 0, 2);
        if (DecimalMoney::compare($amount, '0', 2) <= 0) {
            throw new \RuntimeException(__('Amount must be greater than zero.'));
        }

        if (! empty($data['idempotency_key'])) {
            $existing = FinanceTransaction::where('business_id', $businessId)
                ->where('idempotency_key', (string) $data['idempotency_key'])
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        if ($this->monthLocked($businessId, $date)) {
            throw new \RuntimeException(__('This month is already closed - no entry can be added on this date.'));
        }

        $isReversal = ! empty($data['reversal_of']);
        $account = FinanceAccount::where('business_id', $businessId)->find((int) ($data['account_id'] ?? 0));
        if (! $account) {
            throw new \RuntimeException(__('Account not found for this shop.'));
        }
        if (! $isReversal && ! $account->active) {
            throw new \RuntimeException(__('This account is switched off - switch it on first.'));
        }

        return FinanceTransaction::create([
            'business_id' => $businessId,
            'account_id' => $account->id,
            'direction' => $data['direction'],
            'type' => $data['type'],
            'amount' => $amount,
            'category_id' => $data['category_id'] ?? null,
            'note' => $data['note'] ?? null,
            'source' => $data['source'] ?? 'manual',
            'ref_type' => $data['ref_type'] ?? null,
            'ref_id' => $data['ref_id'] ?? null,
            'transfer_pair_id' => $data['transfer_pair_id'] ?? null,
            'reversal_of' => $data['reversal_of'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'txn_date' => $date,
            'created_by' => $actor?->id,
        ]);
    }

    /** Transfer between two active accounts of the same shop: two linked rows, never income/expense. */
    public function transfer(
        int $businessId,
        int $fromId,
        int $toId,
        float|string $amount,
        ?string $note,
        ?User $actor = null,
        ?string $date = null,
        string $type = 'transfer',
        ?string $idempotencyKey = null,
    ): void {
        if ($fromId === $toId) {
            throw new \RuntimeException(__('Transfer within the same account is not possible.'));
        }
        $normalized = DecimalMoney::normalize($amount, 2);
        if (DecimalMoney::compare($normalized, '0', 2) <= 0) {
            throw new \RuntimeException(__('Amount must be greater than zero.'));
        }

        DB::transaction(function () use ($businessId, $fromId, $toId, $normalized, $note, $actor, $date, $type, $idempotencyKey) {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existingOut = FinanceTransaction::where('business_id', $businessId)
                    ->where('idempotency_key', $idempotencyKey.':out')
                    ->first();
                if ($existingOut) {
                    return;
                }
            }
            $out = $this->post($businessId, [
                'account_id' => $fromId, 'direction' => 'out', 'type' => $type, 'amount' => $normalized,
                'note' => $note, 'txn_date' => $date,
                'idempotency_key' => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey.':out' : null,
            ], $actor);
            $in = $this->post($businessId, [
                'account_id' => $toId, 'direction' => 'in', 'type' => $type, 'amount' => $normalized,
                'note' => $note, 'txn_date' => $date,
                'idempotency_key' => ($idempotencyKey !== null && $idempotencyKey !== '') ? $idempotencyKey.':in' : null,
            ], $actor);
            $out->update(['transfer_pair_id' => $in->id]);
            $in->update(['transfer_pair_id' => $out->id]);
        });
    }

    /**
     * Void a transaction (and its same-business transfer pair) by posting reversal rows.
     * Enforces row-level lock, month lock, system-source protection, and business-scoped pairing.
     */
    public function void(FinanceTransaction $txn, ?User $actor = null, bool $allowSystem = false): void
    {
        DB::transaction(function () use ($txn, $actor, $allowSystem) {
            $biz = (int) $txn->business_id;
            $locked = FinanceTransaction::where('business_id', $biz)
                ->whereKey($txn->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->voided_at !== null || $locked->reversal_of !== null) {
                return;
            }

            if (! $allowSystem && $locked->source && $locked->source !== 'manual') {
                throw new \RuntimeException(__('This entry was created by another part of the shop (payroll, purchase, courier or an order) and is locked here - change it from there.'));
            }

            if ($this->monthLocked($biz, $locked->txn_date->toDateString())) {
                throw new \RuntimeException(__('This month is closed - it cannot be voided.'));
            }

            $targets = [$locked];
            if ($locked->transfer_pair_id) {
                $pair = FinanceTransaction::where('business_id', $biz)
                    ->whereKey($locked->transfer_pair_id)
                    ->lockForUpdate()
                    ->first();
                if ($pair && $pair->voided_at === null && $pair->reversal_of === null) {
                    if ($this->monthLocked($biz, $pair->txn_date->toDateString())) {
                        throw new \RuntimeException(__('This month is closed - it cannot be voided.'));
                    }
                    $targets[] = $pair;
                }
            }

            $today = DhakaTime::today();
            foreach ($targets as $t) {
                $t->update(['voided_at' => now()]);
                $this->post($biz, [
                    'account_id' => $t->account_id,
                    'direction' => $t->direction === 'in' ? 'out' : 'in',
                    'type' => $t->type,
                    'amount' => $t->amount,
                    'category_id' => $t->category_id,
                    'note' => __('Reversal of voided entry (original entry #:id)', ['id' => $t->id]),
                    'source' => 'system',
                    'reversal_of' => $t->id,
                    'idempotency_key' => 'reversal:txn:'.$t->id,
                    'txn_date' => $today,
                ], $actor);
            }
        });
    }

    public function accountBalanceExact(FinanceAccount $account): string
    {
        $in = FinanceTransaction::where('account_id', $account->id)->where('direction', 'in')->sum('amount');
        $out = FinanceTransaction::where('account_id', $account->id)->where('direction', 'out')->sum('amount');

        return DecimalMoney::sub(DecimalMoney::add($account->opening_balance, $in, 2), $out, 2);
    }

    public function accountBalance(FinanceAccount $account): float
    {
        return (float) $this->accountBalanceExact($account);
    }

    public function totalCashExact(int $businessId): string
    {
        $accounts = FinanceAccount::where('business_id', $businessId)->where('active', true)->get();

        return DecimalMoney::sum($accounts->map(fn (FinanceAccount $a) => $this->accountBalanceExact($a)), 2);
    }

    public function totalCash(int $businessId): float
    {
        return (float) $this->totalCashExact($businessId);
    }

    /** Live (report) rows: not voided, not reversals. */
    private function liveTxns(int $businessId)
    {
        return FinanceTransaction::where('business_id', $businessId)->whereNull('voided_at')->whereNull('reversal_of');
    }

    /**
     * Step 2.4 (P0-8): What one sold unit really cost.
     * Priority: (1) order_items.cost snapshot > 0, (2) variant.cost > 0,
     * (3) product.cost > 0, (4) sum of combo component costs if combo product.
     */
    public function itemUnitCost(\App\Models\OrderItem $item): float
    {
        if ((float) $item->cost > 0) {
            return (float) $item->cost;
        }
        if ($item->variant_id) {
            $variant = $item->relationLoaded('variant') ? $item->variant : \App\Models\ProductVariant::find($item->variant_id);
            if ($variant && (float) $variant->cost > 0) {
                return (float) $variant->cost;
            }
        }
        $product = $item->relationLoaded('product') ? $item->product : ($item->product_id ? Product::find($item->product_id) : null);
        if ($product && (float) $product->cost > 0 && $product->type !== 'combo') {
            return (float) $product->cost;
        }
        if ($product && $product->type === 'combo' && Schema::hasTable('combo_components')) {
            $components = ComboComponent::where('combo_product_id', $product->id)->with('componentProduct')->get();
            $sum = '0.00';
            foreach ($components as $comp) {
                $cCost = DecimalMoney::normalize($comp->componentProduct?->cost ?? 0, 2);
                $sum = DecimalMoney::add($sum, DecimalMoney::mul($cCost, (string) max(1, (int) ($comp->qty ?? 1)), 2), 2);
            }
            if (DecimalMoney::compare($sum, '0', 2) > 0) {
                return (float) $sum;
            }
        }

        return max(0.0, (float) ($product?->cost ?? 0));
    }

    /**
     * Step 2.2 (P0-6): Persist immutable per-order courier charge snapshot in `order_finance_snapshots`.
     * Hand-delivered orders (`courier_method_id IS NULL`) record 0.00 courier charge.
     */
    public function recordOrderCourierSnapshot(
        Order $order,
        string $source = 'delivery',
        ?float $overrideCharge = null,
        ?float $overrideReturn = null,
    ): ?OrderFinanceSnapshot {
        if (! Schema::hasTable('order_finance_snapshots')) {
            return null;
        }
        if ($order->is_history || $order->source === 'POS') {
            return null;
        }
        $existing = OrderFinanceSnapshot::where('order_id', $order->id)->first();
        if ($existing && $source !== 'settlement') {
            // Never overwrite an existing snapshot from a closed month
            $snapDate = DhakaTime::date($existing->snapshot_at ?? $existing->created_at);
            if ($this->monthLocked((int) $order->business_id, $snapDate)) {
                return $existing;
            }
        }

        $settlements = app(SettlementService::class);
        $charge = $order->courier_method_id
            ? ($overrideCharge !== null ? DecimalMoney::normalize($overrideCharge, 2) : DecimalMoney::normalize($settlements->committedCharge($order), 2))
            : '0.00';
        $returnCharge = $order->courier_method_id
            ? ($overrideReturn !== null ? DecimalMoney::normalize($overrideReturn, 2) : $charge)
            : '0.00';
        $courierName = $order->courierMethod?->name;

        return OrderFinanceSnapshot::updateOrCreate(
            ['order_id' => $order->id],
            [
                'business_id' => $order->business_id,
                'courier_method_id' => $order->courier_method_id,
                'courier' => $courierName,
                'committed_courier_charge' => $charge,
                'committed_return_charge' => $returnCharge,
                'snapshot_at' => now(),
                'source' => $source,
            ]
        );
    }

    /**
     * Step 2.1 (P0-5 / Decision 5): Resolve active FinanceAccount for a POS payment method.
     * Priority: per-method configured default -> active account of matching type -> active Cash ->
     * any active account -> auto-create default Cash account only if shop has none (never blocks POS).
     *
     * @return array{account: FinanceAccount, needs_setup: bool}
     */
    public function resolvePosAccount(int $businessId, string $method): array
    {
        $bucket = match (strtolower(trim($method))) {
            'cash' => 'cash',
            'bkash', 'nagad', 'rocket', 'mobile' => 'mobile',
            'bank', 'card' => 'bank',
            default => 'cash',
        };

        $configuredId = $this->posDefaultAccountId($businessId, $method);
        if ($configuredId) {
            $acc = FinanceAccount::where('business_id', $businessId)->where('id', $configuredId)->where('active', true)->first();
            if ($acc) {
                return ['account' => $acc, 'needs_setup' => false];
            }
        }

        $byType = FinanceAccount::where('business_id', $businessId)->where('type', $bucket)->where('active', true)
            ->orderBy('sort')->orderBy('id')->first();
        if ($byType) {
            return ['account' => $byType, 'needs_setup' => false];
        }

        // Fallback to Cash (or any active account) + flag needs_setup
        $cash = FinanceAccount::where('business_id', $businessId)->where('type', 'cash')->where('active', true)
            ->orderBy('sort')->orderBy('id')->first()
            ?? FinanceAccount::where('business_id', $businessId)->where('active', true)->orderBy('sort')->orderBy('id')->first();

        if ($cash) {
            return ['account' => $cash, 'needs_setup' => $bucket !== 'cash'];
        }

        // Shop has zero finance accounts: create default Cash account so POS sale is NEVER blocked
        $created = FinanceAccount::create([
            'business_id' => $businessId,
            'name' => 'Shop Cash Drawer',
            'type' => 'cash',
            'opening_balance' => '0.00',
            'active' => true,
            'sort' => 0,
        ]);

        return ['account' => $created, 'needs_setup' => true];
    }

    /**
     * Step 2.1 (P0-5): Post one POS payment/due/refund leg idempotently to its method-matched account.
     * Never voids earlier sale-day entries. Never blocks POS (logs to finance_sync_failures on error).
     */
    public function postPosPayment(PosPayment $payment, Order $order, ?User $actor = null, bool $isDue = false): ?FinanceTransaction
    {
        if (strtolower(trim((string) $payment->method)) === strtolower(PosService::CREDIT_METHOD)) {
            return null;
        }
        $amount = DecimalMoney::normalize($payment->amount, 2);
        if (DecimalMoney::compare($amount, '0', 2) <= 0) {
            return null;
        }

        $isRefund = $payment->kind === 'refund';
        $key = ($isRefund ? 'pos-refund-' : 'pos-pay-').$payment->id;

        try {
            $existing = FinanceTransaction::where('business_id', $order->business_id)
                ->where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            $resolved = $this->resolvePosAccount((int) $order->business_id, (string) $payment->method);
            $account = $resolved['account'];

            return $this->post((int) $order->business_id, [
                'account_id' => $account->id,
                'direction' => $isRefund ? 'out' : 'in',
                'type' => $isRefund ? 'pos_refund' : ($isDue ? 'pos_due' : 'pos_sale'),
                'amount' => $amount,
                'source' => 'pos',
                'ref_type' => 'order',
                'ref_id' => $order->id,
                'note' => $isRefund
                    ? __('POS return refund - :invoice (:method)', ['invoice' => $order->invoice_no, 'method' => $payment->method])
                    : ($isDue
                        ? __('POS due collected - :invoice (:method)', ['invoice' => $order->invoice_no, 'method' => $payment->method])
                        : __('POS sale - :invoice (:method)', ['invoice' => $order->invoice_no, 'method' => $payment->method])),
                'idempotency_key' => $key,
                'txn_date' => DhakaTime::today(),
            ], $actor);
        } catch (\Throwable $e) {
            $this->recordSyncFailure((int) $order->business_id, $isRefund ? 'pos_refund' : 'pos_sale', 'pos_payment', (int) $payment->id, $e);

            return null;
        }
    }

    /**
     * Period money figures (Delivery Date basis for P&L).
     */
    public function figures(int $businessId, Carbon $from, Carbon $to): array
    {
        $settlements = app(SettlementService::class);
        $fromDate = $from->copy()->setTimezone(DhakaTime::TZ)->toDateString();
        $toDate = $to->copy()->setTimezone(DhakaTime::TZ)->toDateString();
        [$utcFrom] = DhakaTime::dayBoundsUtc($fromDate);
        [, $utcTo] = DhakaTime::dayBoundsUtc($toDate);

        $delivered = Order::where('business_id', $businessId)->where('status', 'Delivered')
            ->where('is_history', false)
            ->whereRaw('COALESCE(delivered_at, updated_at) BETWEEN ? AND ?', [$utcFrom, $utcTo])
            ->with(['items.product', 'items.variant', 'courierMethod'])->get();

        $returned = Order::where('business_id', $businessId)->where('status', 'Returned')
            ->where('is_history', false)
            ->whereRaw('COALESCE(returned_at, updated_at) BETWEEN ? AND ?', [$utcFrom, $utcTo])
            ->with('courierMethod')->get();

        $allOrderIds = $delivered->pluck('id')->merge($returned->pluck('id'))->unique()->all();
        $snapshots = (Schema::hasTable('order_finance_snapshots') && $allOrderIds !== [])
            ? OrderFinanceSnapshot::where('business_id', $businessId)->whereIn('order_id', $allOrderIds)->get()->keyBy('order_id')
            : collect();

        $revenueExact = DecimalMoney::sum($delivered->pluck('grand_total'), 2);
        // Deduct closed-month POS return adjustments posted into this open period
        if (Schema::hasTable('pos_returns') && Schema::hasColumn('pos_returns', 'closed_month_adjustment')) {
            $closedAdjRev = DB::table('pos_returns')
                ->where('business_id', $businessId)
                ->where('closed_month_adjustment', true)
                ->whereBetween('created_at', [$utcFrom, $utcTo])
                ->sum('returned_value');
            $revenueExact = DecimalMoney::sub($revenueExact, $closedAdjRev, 2);
        }
        $revenue = (float) $revenueExact;

        $productCostExact = '0.00';
        foreach ($delivered as $o) {
            foreach ($o->items as $i) {
                $lineCost = DecimalMoney::mul((string) $this->itemUnitCost($i), (string) ((int) $i->qty), 2);
                $productCostExact = DecimalMoney::add($productCostExact, $lineCost, 2);
            }
        }
        $productCost = (float) $productCostExact;

        // Courier delivery charge: ONLY for courier-booked orders (0 for hand-delivery!).
        // Reads immutable snapshot first; falls back to current rate-card and counts estimated orders.
        $courierChargesExact = '0.00';
        $estimatedCourierOrders = 0;
        foreach ($delivered as $o) {
            if (! $o->courier_method_id) {
                continue; // Hand delivery & POS carry ZERO courier cost
            }
            $snap = $snapshots->get($o->id);
            if ($snap) {
                $courierChargesExact = DecimalMoney::add($courierChargesExact, $snap->committed_courier_charge, 2);
            } else {
                $estimatedCourierOrders++;
                $courierChargesExact = DecimalMoney::add($courierChargesExact, (string) $settlements->committedCharge($o), 2);
            }
        }

        $rtoLossExact = '0.00';
        foreach ($returned as $o) {
            if (! $o->courier_method_id) {
                continue;
            }
            $snap = $snapshots->get($o->id);
            if ($snap) {
                $rtoLossExact = DecimalMoney::add($rtoLossExact, $snap->committed_return_charge ?? $snap->committed_courier_charge, 2);
            } else {
                $estimatedCourierOrders++;
                $rtoLossExact = DecimalMoney::add($rtoLossExact, (string) $settlements->committedCharge($o), 2);
            }
        }

        $hasSysKey = Schema::hasColumn('finance_categories', 'system_key');
        $manualCourier = DecimalMoney::normalize($this->liveTxns($businessId)->where('type', 'expense')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
            ->whereHas('category', fn ($q) => $q->whereIn('name', ['Courier', 'কুরিয়ার'])
                ->when($hasSysKey, fn ($sq) => $sq->orWhere('system_key', 'courier')))
            ->whereDate('txn_date', '>=', $fromDate)->whereDate('txn_date', '<=', $toDate)->sum('amount'), 2);
        $manualRto = DecimalMoney::normalize($this->liveTxns($businessId)->where('type', 'expense')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
            ->whereHas('category', fn ($q) => $q->whereIn('name', ['Return ক্ষতি', 'Return Loss'])
                ->when($hasSysKey, fn ($sq) => $sq->orWhere('system_key', 'return_loss')))
            ->whereDate('txn_date', '>=', $fromDate)->whereDate('txn_date', '<=', $toDate)->sum('amount'), 2);

        $courierCharges = (float) (DecimalMoney::compare($courierChargesExact, $manualCourier, 2) >= 0 ? $courierChargesExact : $manualCourier);
        $rtoLoss = (float) (DecimalMoney::compare($rtoLossExact, $manualRto, 2) >= 0 ? $rtoLossExact : $manualRto);

        $expenseExact = DecimalMoney::normalize($this->liveTxns($businessId)->where('type', 'expense')
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
            ->whereDoesntHave('category', fn ($q) => $q->whereIn('name', ['Courier', 'কুরিয়ার', 'Return ক্ষতি', 'Return Loss'])
                ->when($hasSysKey, fn ($sq) => $sq->orWhereIn('system_key', ['courier', 'return_loss'])))
            ->whereDate('txn_date', '>=', $fromDate)->whereDate('txn_date', '<=', $toDate)->sum('amount'), 2);

        // Step 2.6: Synced Meta ad spend using locked daily snapshots + anti-double-count
        $syncedMeta = (new MetaAdsService(app(SettingsService::class), $this))
            ->syncedSpendBetween($businessId, $fromDate, $toDate);
        $metaAdSpendExact = '0.00';
        if ($syncedMeta > 0) {
            $manualMeta = DecimalMoney::normalize($this->liveTxns($businessId)->where('type', 'expense')
                ->where(function ($q) use ($hasSysKey) {
                    $q->where('ref_type', 'ad_spend:meta')
                        ->orWhereHas('category', fn ($cq) => $cq->where('name', 'Ad')
                            ->when($hasSysKey, fn ($sq) => $sq->orWhere('system_key', 'ads')));
                })
                ->whereDate('txn_date', '>=', $fromDate)->whereDate('txn_date', '<=', $toDate)->sum('amount'), 2);
            $diffMeta = DecimalMoney::sub((string) $syncedMeta, $manualMeta, 2);
            if (DecimalMoney::compare($diffMeta, '0', 2) > 0) {
                $metaAdSpendExact = $diffMeta;
                $expenseExact = DecimalMoney::add($expenseExact, $metaAdSpendExact, 2);
            }
        }
        $metaAdSpend = (float) $metaAdSpendExact;

        // Step 2.7 (Decision 4): SMS consumption cost (capture - refund) from activation date only
        $smsCostExact = '0.00';
        $smsFrom = $this->setting($businessId, 'sms_pnl_from');
        if ($smsFrom && Schema::hasTable('sms_wallet_ledger')) {
            $effFrom = max($fromDate, (string) $smsFrom);
            if ($effFrom <= $toDate) {
                [$smsUtcFrom, $smsUtcTo] = DhakaTime::rangeBoundsUtc($effFrom, $toDate);
                $capPaisa = (int) DB::table('sms_wallet_ledger')
                    ->where('business_id', $businessId)->where('type', 'capture')
                    ->whereBetween('created_at', [$smsUtcFrom, $smsUtcTo])->sum('amount_paisa');
                $refPaisa = (int) DB::table('sms_wallet_ledger')
                    ->where('business_id', $businessId)->where('type', 'refund')
                    ->whereBetween('created_at', [$smsUtcFrom, $smsUtcTo])->sum('amount_paisa');
                $netPaisa = max(0, $capPaisa - $refPaisa);
                if ($netPaisa > 0) {
                    $smsCostExact = DecimalMoney::fromPaisa($netPaisa);
                    $expenseExact = DecimalMoney::add($expenseExact, $smsCostExact, 2);
                }
            }
        }
        $smsCost = (float) $smsCostExact;

        // Step 2.7 & 2.1: Inventory Damage / Wastage (from activation date) + Non-restocked POS returns loss
        $damageLossExact = '0.00';
        $dmgFrom = $this->setting($businessId, 'damage_pnl_from');
        if ($dmgFrom && Schema::hasTable('stock_ledger')) {
            $effFrom = max($fromDate, (string) $dmgFrom);
            if ($effFrom <= $toDate) {
                [$dmgUtcFrom, $dmgUtcTo] = DhakaTime::rangeBoundsUtc($effFrom, $toDate);
                $stockDmg = DB::table('stock_ledger')
                    ->where('business_id', $businessId)->where('type', 'damage')
                    ->whereBetween('created_at', [$dmgUtcFrom, $dmgUtcTo])
                    ->selectRaw('SUM(ABS(value_impact)) as v')->value('v');
                $damageLossExact = DecimalMoney::add($damageLossExact, $stockDmg ?? 0, 2);
            }
        }
        if (Schema::hasTable('pos_return_items') && Schema::hasColumn('pos_return_items', 'restocked')) {
            $posDmg = DB::table('pos_return_items as pri')
                ->join('pos_returns as pr', 'pr.id', '=', 'pri.pos_return_id')
                ->where('pr.business_id', $businessId)
                ->where('pri.restocked', false)
                ->whereBetween('pr.created_at', [$utcFrom, $utcTo])
                ->selectRaw('SUM(pri.qty * pri.unit_cost) as v')->value('v');
            $damageLossExact = DecimalMoney::add($damageLossExact, $posDmg ?? 0, 2);
        }
        if (DecimalMoney::compare($damageLossExact, '0', 2) > 0) {
            $expenseExact = DecimalMoney::add($expenseExact, $damageLossExact, 2);
        }
        $damageLoss = (float) $damageLossExact;

        // Step 2.7 (Decision 4): Platform Points & Call Center bills (OPT-IN, default OFF)
        $platformBillsExact = '0.00';
        $includePlatform = (bool) $this->setting($businessId, 'include_platform_bills', false);
        if ($includePlatform) {
            $platFrom = (string) ($this->setting($businessId, 'platform_bills_from') ?: $fromDate);
            $effFrom = max($fromDate, $platFrom);
            if ($effFrom <= $toDate && Schema::hasTable('seller_payments')) {
                [$pUtcFrom, $pUtcTo] = DhakaTime::rangeBoundsUtc($effFrom, $toDate);
                $platPaid = DB::table('seller_payments')
                    ->where('business_id', $businessId)
                    ->whereBetween('created_at', [$pUtcFrom, $pUtcTo])
                    ->sum('amount_bdt');
                $platformBillsExact = DecimalMoney::add($platformBillsExact, $platPaid ?? 0, 2);
            }
            if (DecimalMoney::compare($platformBillsExact, '0', 2) > 0) {
                $expenseExact = DecimalMoney::add($expenseExact, $platformBillsExact, 2);
            }
        }
        $platformBills = (float) $platformBillsExact;

        $expense = (float) $expenseExact;

        $otherIncomeExact = DecimalMoney::normalize($this->liveTxns($businessId)->where('type', 'income')
            ->whereDoesntHave('category', fn ($q) => $q->whereIn('name', ['বিক্রি', 'Sales', 'Sale'])
                ->when($hasSysKey, fn ($sq) => $sq->orWhere('system_key', 'sales')))
            ->whereDate('txn_date', '>=', $fromDate)->whereDate('txn_date', '<=', $toDate)->sum('amount'), 2);
        $otherIncome = (float) $otherIncomeExact;

        $profitExact = DecimalMoney::sub(
            DecimalMoney::add($revenueExact, $otherIncomeExact, 2),
            DecimalMoney::sum([$productCostExact, (string) $courierCharges, (string) $rtoLoss, $expenseExact], 2),
            2
        );
        $profit = (float) $profitExact;

        return compact('revenue', 'productCost', 'courierCharges', 'rtoLoss', 'expense', 'otherIncome', 'profit') + [
            'sales' => $revenue,
            'expenses' => $expense,
            'returnLoss' => $rtoLoss,
            'deliveredOrders' => $delivered->count(),
            'margin' => $revenue > 0 ? (int) round($profit / $revenue * 100) : 0,
            'metaAdSpend' => $metaAdSpend,
            'smsCost' => $smsCost,
            'damageLoss' => $damageLoss,
            'platformBills' => $platformBills,
            'estimatedCourierOrders' => $estimatedCourierOrders,
        ];
    }

    /**
     * COD money bridge: where the courier-held money is stuck right now
     * (all-time). Reads SettlementService::courierTotals — the same numbers
     * as the Courier Ledger and receivables. Only parcels actually booked
     * with a courier count: a manual delivery is cash in hand, never
     * courier-held, and its delivery charge is not a courier charge.
     * ('sales' is the COD those booked parcels collected.)
     */
    public function bridge(int $businessId): array
    {
        $settlements = app(SettlementService::class);
        $totals = $settlements->courierTotals($businessId);
        $sales = $totals['collected'];
        $charges = $totals['charges'];
        $received = $totals['settled'];
        $still = $totals['still'];

        // Pathao has no payment API: if any still-owed parcel rides Pathao, the figure is an estimate.
        $estimate = $settlements->courierDelivered($businessId)->contains(function (Order $o) use ($settlements) {
            $driver = $o->courierMethod?->driver;
            return $driver === 'pathao' && $settlements->settledNet($o) < $settlements->expectedNet($o) - 0.01;
        });

        return compact('sales', 'charges', 'received', 'still', 'estimate');
    }

    /** Customer dues: money customers still owe on live orders AND delivered POS credit sales. */
    public function dues(int $businessId): array
    {
        $orders = Order::where('business_id', $businessId)->where('is_history', false)
            ->where(fn ($q) => $q->whereIn('status', ['Pending', 'Processing', 'Shipped'])
                ->orWhere(fn ($p) => $p->where('source', 'POS')->where('status', 'Delivered')))
            ->get()
            ->filter(fn (Order $o) => $o->due > 0.01);
        return ['total' => round($orders->sum(fn (Order $o) => $o->due), 2), 'count' => $orders->count()];
    }

    /** Order advance → money into the chosen finance account (idempotent per order). */
    public function syncOrderAdvance(Order $order, ?User $actor = null): void
    {
        if ($order->source === 'POS') {
            return; // POS posts each payment leg individually to its method-matched account via postPosPayment()
        }
        try {
            $businessId = $order->business_id;
            $key = 'advance-order-' . $order->id;
            // The key family: the base key plus -v{n} reposts (the base key is unique per business,
            // so a repost after a void needs a fresh key while staying in the same family).
            $family = FinanceTransaction::where('business_id', $businessId)
                ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
                ->get();
            $existing = $family->whereNull('voided_at')->whereNull('reversal_of')->first();
            $amount = round((float) $order->advance, 2);

            if ($amount <= 0) {
                if ($existing) {
                    $this->void($existing, $actor, allowSystem: true);
                }
                return;
            }
            if ($existing && abs((float) $existing->amount - $amount) < 0.01) {
                return; // unchanged
            }
            if ($existing) {
                $this->void($existing, $actor, allowSystem: true); // amount changed: reverse, then repost below
            }
            $postKey = $family->isEmpty() ? $key : $key . '-v' . ($family->count() + 1);
            $accountId = (int) ($this->setting($businessId, 'advance_account_id', 0) ?: 0);
            $account = $accountId
                ? FinanceAccount::where('business_id', $businessId)->where('id', $accountId)->where('active', true)->first()
                : null;
            $account ??= FinanceAccount::where('business_id', $businessId)->where('active', true)
                ->orderByRaw("CASE type WHEN 'mobile' THEN 0 WHEN 'cash' THEN 1 ELSE 2 END")->first();
            if (! $account) {
                return; // finance not set up yet — nothing to post into
            }
            $this->post($businessId, [
                'account_id' => $account->id, 'direction' => 'in', 'type' => 'advance',
                'amount' => $amount, 'source' => 'order', 'ref_type' => 'order', 'ref_id' => $order->id,
                'note' => __('Order :invoice - advance', ['invoice' => $order->invoice_no]),
                'idempotency_key' => $postKey, 'txn_date' => DhakaTime::today(),
            ], $actor);
        } catch (\Throwable $e) {
            $this->recordSyncFailure($order->business_id, 'order_advance', 'order', $order->id, $e);
        }
    }

    /** The live advance row collected for an order (not voided, not a reversal), if any. */
    public function orderAdvanceTxn(Order $order): ?FinanceTransaction
    {
        $key = 'advance-order-' . $order->id;

        return FinanceTransaction::where('business_id', $order->business_id)
            ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->latest('id')->first();
    }

    /** Whether an order's collected advance has already been refunded. */
    public function advanceRefunded(Order $order): bool
    {
        return FinanceTransaction::where('business_id', $order->business_id)
            ->where('idempotency_key', 'advance-refund:order:' . $order->id)->exists();
    }

    /**
     * Refund a cancelled order's collected advance: exactly one entry out
     * of the account that holds the advance, keyed
     * advance-refund:order:{id} so it can never post twice (a repeat call
     * returns the existing row). The money stays untouched until the seller
     * runs this; the order's points stay deducted (owner rule).
     *
     * The entry posts as type 'advance_refund', NOT 'expense': the advance
     * itself posts as type 'advance' and is never counted as income, so
     * handing it back settles a liability and must not reduce profit
     * either. Cash balances are unaffected by the label — balances sum
     * every row; only the P&L classification changes.
     */
    public function refundOrderAdvance(Order $order, ?User $actor = null): FinanceTransaction
    {
        $key = 'advance-refund:order:' . $order->id;
        $existing = FinanceTransaction::where('business_id', $order->business_id)->where('idempotency_key', $key)->first();
        if ($existing) {
            return $existing;
        }
        $advanceTxn = $this->orderAdvanceTxn($order);
        $amount = round((float) ($advanceTxn?->amount ?? $order->advance), 2);
        if ($amount <= 0) {
            throw new \DomainException(__('This order has no collected advance to refund.'));
        }
        $account = $advanceTxn?->account;
        if (! $account) {
            $accountId = (int) ($this->setting($order->business_id, 'advance_account_id', 0) ?: 0);
            $account = $accountId
                ? FinanceAccount::where('business_id', $order->business_id)->where('id', $accountId)->where('active', true)->first()
                : null;
            $account ??= FinanceAccount::where('business_id', $order->business_id)->where('active', true)
                ->orderByRaw("CASE type WHEN 'mobile' THEN 0 WHEN 'cash' THEN 1 ELSE 2 END")->first();
        }
        if (! $account) {
            throw new \DomainException(__('No finance account is set up to refund from.'));
        }

        return $this->post($order->business_id, [
            'account_id' => $account->id, 'direction' => 'out', 'type' => 'advance_refund',
            'amount' => $amount, 'source' => 'order', 'ref_type' => 'order', 'ref_id' => $order->id,
            'note' => __('Advance refund - order :invoice', ['invoice' => $order->invoice_no]),
            'idempotency_key' => $key, 'txn_date' => now('Asia/Dhaka')->toDateString(),
        ], $actor);
    }

    /**
     * Y3-F8: closing a warranty claim as "Refunded" posts the money
     * back out - until now the refund existed only as a word on the
     * claim and neither P&L nor cash ever saw it. The claim row holds
     * NO amount of its own, so the amount is the price the customer
     * actually paid for the claimed item: the linked order line's
     * snapshot price (via the claim's order_id, or its invoice_no),
     * falling back to the claimed product's current price when the
     * claim is not tied to an order line. The entry posts as a plain
     * 'expense' (the type P&L and Cash Flow sum) with the claim as its
     * reference, and is idempotent per claim.
     */
    public function refundWarrantyClaim(WarrantyClaim $claim, ?User $actor = null): FinanceTransaction
    {
        $key = 'warranty-refund:claim:' . $claim->id;
        $existing = FinanceTransaction::where('business_id', $claim->business_id)
            ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
            ->whereNull('voided_at')->whereNull('reversal_of')->first();
        if ($existing) {
            return $existing;
        }
        $familyCount = FinanceTransaction::where('business_id', $claim->business_id)
            ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
            ->count();
        $postKey = $familyCount === 0 ? $key : $key . '-v' . ($familyCount + 1);

        $amount = '0.00';
        $qty = max(1, (int) ($claim->qty ?? 1));
        $order = null;
        if ($claim->order_id) {
            $order = Order::where('business_id', $claim->business_id)->find($claim->order_id);
        }
        if (! $order && $claim->invoice_no) {
            $order = Order::where('business_id', $claim->business_id)->where('invoice_no', $claim->invoice_no)->first();
        }
        if ($order && $claim->product_id) {
            $item = $order->items()->where('product_id', $claim->product_id)
                ->when(! empty($claim->variant_id), fn ($q) => $q->where('variant_id', $claim->variant_id))
                ->first() ?? $order->items()->where('product_id', $claim->product_id)->first();
            if ($item) {
                $grossLine = DecimalMoney::mul((string) $item->price, (string) $qty, 2);
                $subtotal = DecimalMoney::normalize($order->subtotal, 2);
                $discount = DecimalMoney::normalize($order->discount, 2);
                // Pro-rata order discount share so we refund what customer actually paid
                if (DecimalMoney::compare($subtotal, '0', 2) > 0 && DecimalMoney::compare($discount, '0', 2) > 0) {
                    $discountShare = DecimalMoney::div(DecimalMoney::mul($grossLine, $discount, 4), $subtotal, 2);
                    $amount = DecimalMoney::sub($grossLine, $discountShare, 2);
                } else {
                    $amount = $grossLine;
                }
            }
        }
        if (DecimalMoney::compare($amount, '0', 2) <= 0 && $claim->product_id) {
            $product = Product::where('business_id', $claim->business_id)->find($claim->product_id);
            if ($product) {
                $amount = DecimalMoney::mul((string) $product->price, (string) $qty, 2);
            }
        }
        if (DecimalMoney::compare($amount, '0', 2) <= 0) {
            throw new \DomainException(__('No refundable amount could be worked out for this claim.'));
        }
        $account = FinanceAccount::where('business_id', $claim->business_id)->where('active', true)
            ->orderByRaw("CASE type WHEN 'cash' THEN 0 WHEN 'mobile' THEN 1 ELSE 2 END")->first();
        if (! $account) {
            throw new \DomainException(__('No finance account is set up to refund from.'));
        }

        return $this->post($claim->business_id, [
            'account_id' => $account->id, 'direction' => 'out', 'type' => 'expense',
            'amount' => $amount, 'source' => 'warranty', 'ref_type' => 'warranty_claim', 'ref_id' => $claim->id,
            'note' => __('Warranty refund - claim :claim', ['claim' => $claim->claim_no]),
            'idempotency_key' => $postKey, 'txn_date' => DhakaTime::today(),
        ], $actor);
    }

    /** Step 2.8: Void warranty refund expense when a refunded claim is reopened or changed. */
    public function voidWarrantyRefund(WarrantyClaim $claim, ?User $actor = null): void
    {
        $key = 'warranty-refund:claim:' . $claim->id;
        $live = FinanceTransaction::where('business_id', $claim->business_id)
            ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->get();
        foreach ($live as $txn) {
            $this->void($txn, $actor, allowSystem: true);
        }
    }

    /**
     * Where received money lives when nobody named an account: the
     * shop's Cash account. A shop provisioned before Cash existed (or
     * one that never set Finance up) gets it here, at the moment real
     * money arrives - received money must never vanish for want of a
     * drawer to put it in. If the seller switched their cash account
     * off, any account they still use is better than a switched-off one.
     */
    public function defaultCashAccount(int $businessId): ?FinanceAccount
    {
        if ($businessId <= 0 || ! DB::table('businesses')->where('id', $businessId)->exists()) {
            return null;
        }
        $cash = FinanceAccount::where('business_id', $businessId)->where('type', 'cash')->where('active', true)
            ->orderBy('sort')->orderBy('id')->first();
        if ($cash) {
            return $cash;
        }
        if (! FinanceAccount::where('business_id', $businessId)->where('type', 'cash')->exists()) {
            return FinanceAccount::create(['business_id' => $businessId, 'name' => 'Cash', 'type' => 'cash', 'opening_balance' => 0, 'sort' => 0]);
        }

        return FinanceAccount::where('business_id', $businessId)->where('active', true)->orderBy('sort')->orderBy('id')->first()
            ?? FinanceAccount::where('business_id', $businessId)->orderBy('id')->first();
    }

    /**
     * The account a courier deposit name means. The delivery design
     * never sends an account id: its manual-settlement select offers
     * only the hard-coded names "Main Cash" / "bKash Merchant" /
     * "DBBL Business", its one-line payment is a free-text box the
     * seller may leave blank, and a statement upload sends no name at
     * all. Matching the name exactly against a shop whose only account
     * is "Cash" therefore dropped every one of those payouts on the
     * floor - the courier ledger said settled, Finance showed nothing
     * (browser QA 2026-12-20). So: an exact account wins, a known kind
     * of account finds the shop's account of that kind (creating the
     * wallet or bank the seller just told us the money went into), and
     * anything else - blank included - lands in Cash, where the seller
     * can see it and transfer it on.
     */
    public function resolveDepositAccount(int $businessId, ?string $name): ?FinanceAccount
    {
        $name = trim((string) $name);
        if ($name === '') {
            return $this->defaultCashAccount($businessId);
        }
        $exact = FinanceAccount::where('business_id', $businessId)->where('active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($exact) {
            return $exact;
        }
        $lower = mb_strtolower($name);
        $type = match (true) {
            str_contains($lower, 'bkash') || str_contains($lower, 'nagad') || str_contains($lower, 'rocket')
                || str_contains($lower, 'upay') || str_contains($lower, 'mobile') => 'mobile',
            str_contains($lower, 'bank') || str_contains($lower, 'dbbl') || str_contains($lower, 'dutch') => 'bank',
            str_contains($lower, 'cash') => 'cash',
            default => null,
        };
        if ($type === 'cash') {
            return $this->defaultCashAccount($businessId);
        }
        if ($type) {
            $ofKind = FinanceAccount::where('business_id', $businessId)->where('type', $type)->where('active', true)
                ->orderBy('sort')->orderBy('id')->first();
            if ($ofKind) {
                return $ofKind;
            }
            // A generic word ("Bank", as an API payout reports its method)
            // is not an account the seller named; a real name is.
            if (! in_array($lower, ['bank', 'mobile'], true)
                && $businessId > 0 && DB::table('businesses')->where('id', $businessId)->exists()) {
                return FinanceAccount::create(['business_id' => $businessId, 'name' => $name, 'type' => $type, 'opening_balance' => 0]);
            }
        }

        return $this->defaultCashAccount($businessId);
    }

    /**
     * Money for a parcel delivered by hand. No courier booked means the
     * customer paid the seller directly - SettlementService has always
     * called that cash in hand, but no ledger row was ever written, so
     * Finance Cash stayed at 0 entries however much was delivered
     * (browser QA 2026-12-20). The COD (grand total minus the advance,
     * which posts as its own row) lands in Cash exactly once, keyed per
     * order, and leaves again if the order stops being Delivered.
     *
     * Deliberately NOT here: a courier-booked parcel (the courier holds
     * the money until a settlement - syncCourierPayment posts it then,
     * and posting it on delivery too would count it twice), a POS sale
     * (its paid part is the advance row; the rest is a due, not cash),
     * and imported history (old money, never this ledger's). The type
     * is its own, never 'income': P&L already counts the delivered
     * order as revenue, so an income row would double the profit.
     */
    public function syncOrderDeliveryMoney(Order $order, ?User $actor = null): void
    {
        try {
            $key = 'cod-order-' . $order->id;
            $family = FinanceTransaction::where('business_id', $order->business_id)
                ->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key . '-v%'))
                ->get();
            $existing = $family->whereNull('voided_at')->whereNull('reversal_of')->first();

            $received = $order->status === 'Delivered' && ! $order->courier_method_id
                && $order->source !== 'POS' && ! $order->is_history;
            $amount = $received ? round($order->codAmount(), 2) : 0.0;
            if ($amount <= 0) {
                if ($existing) {
                    $this->void($existing, $actor, allowSystem: true); // returned / no longer delivered: the cash went back
                }

                return;
            }
            if ($existing && abs((float) $existing->amount - $amount) < 0.01) {
                return;
            }
            if ($existing) {
                $this->void($existing, $actor, allowSystem: true);
            }
            $account = $this->defaultCashAccount($order->business_id);
            if (! $account) {
                return;
            }
            // The advance may have been skipped when the shop had no
            // account at all; it has one now, and the two rows together
            // are the whole order, never more.
            $this->syncOrderAdvance($order, $actor);
            $this->post($order->business_id, [
                'account_id' => $account->id, 'direction' => 'in', 'type' => 'cod_received',
                'amount' => $amount, 'source' => 'order', 'ref_type' => 'order', 'ref_id' => $order->id,
                'note' => __('Order :invoice - cash received on delivery', ['invoice' => $order->invoice_no]),
                'idempotency_key' => $family->isEmpty() ? $key : $key . '-v' . ($family->count() + 1),
                'txn_date' => DhakaTime::today(),
            ], $actor);
        } catch (\Throwable $e) {
            $this->recordSyncFailure($order->business_id, 'order_cod', 'order', $order->id, $e);
        }
    }

    /** Courier payout recorded in Delivery → mirror it into Finance (idempotent). */
    public function syncCourierPayment(\App\Models\CourierPayment $payment): void
    {
        $businessId = (int) ($payment->business_id ?: $payment->method?->business_id);
        try {
            if (! $businessId || (float) $payment->amount <= 0) {
                return;
            }
            // A blank or unrecognised deposit name is not a reason to
            // lose received money: resolveDepositAccount always finds
            // the drawer it belongs in, Cash if nothing was named.
            $account = $this->resolveDepositAccount($businessId, $payment->deposit_account);
            if (! $account) {
                return;
            }
            $key = 'courier-payment-' . $payment->id;
            if (FinanceTransaction::where('business_id', $businessId)->where('idempotency_key', $key)->exists()) {
                return;
            }
            $this->post($businessId, [
                'account_id' => $account->id, 'direction' => 'in', 'type' => 'courier_payout',
                'amount' => (float) $payment->amount, 'source' => 'courier',
                'ref_type' => 'courier_payment', 'ref_id' => $payment->id,
                'note' => __('Courier payout - :name', ['name' => $payment->method?->name ?? '']),
                'idempotency_key' => $key,
                'txn_date' => $payment->date ? DhakaTime::date($payment->date) : DhakaTime::today(),
            ]);
        } catch (\Throwable $e) {
            if ($businessId > 0) {
                $this->recordSyncFailure($businessId, 'courier_payment', 'courier_payment', (int) $payment->id, $e);
            } else {
                report($e);
            }
        }
    }

    /**
     * P0-9: Record a non-blocking, visible, retryable finance sync failure.
     * Masks phone numbers and strips secrets before writing to DB or logs.
     */
    public function recordSyncFailure(
        int $businessId,
        string $eventType,
        string $referenceType,
        int $referenceId,
        \Throwable $e,
    ): void {
        $raw = $e->getMessage();
        $reason = 'db_error';
        if (str_contains(strtolower($raw), 'closed') || str_contains(strtolower($raw), 'lock')) {
            $reason = 'month_locked';
        } elseif (str_contains(strtolower($raw), 'switched off') || str_contains(strtolower($raw), 'inactive')) {
            $reason = 'account_inactive';
        }

        // Mask any 8+ digit phone-like sequences and cap excerpt length
        $safeExcerpt = preg_replace('/\b(?:\+?880|0)?1\d{8,10}\b/', '***MASKED***', $raw) ?? $raw;
        $safeExcerpt = mb_substr($safeExcerpt, 0, 480);

        Log::warning('finance.sync_failure', [
            'business_id' => $businessId,
            'event_type' => $eventType,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'excerpt' => $safeExcerpt,
        ]);

        if (! Schema::hasTable('finance_sync_failures')) {
            return;
        }

        try {
            $existing = FinanceSyncFailure::where('business_id', $businessId)
                ->where('event_type', $eventType)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->whereNull('resolved_at')
                ->first();

            if ($existing) {
                $existing->update([
                    'reason' => $reason,
                    'error_excerpt' => $safeExcerpt,
                    'attempts' => $existing->attempts + 1,
                    'last_retried_at' => now(),
                ]);
            } else {
                FinanceSyncFailure::create([
                    'business_id' => $businessId,
                    'event_type' => $eventType,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'reason' => $reason,
                    'error_excerpt' => $safeExcerpt,
                    'attempts' => 1,
                ]);
            }
        } catch (\Throwable $inner) {
            Log::error('finance.sync_failure_persist_failed', ['error' => mb_substr($inner->getMessage(), 0, 200)]);
        }
    }

    public function unresolvedSyncFailuresCount(int $businessId): int
    {
        if (! Schema::hasTable('finance_sync_failures')) {
            return 0;
        }

        return FinanceSyncFailure::where('business_id', $businessId)->whereNull('resolved_at')->count();
    }

    /** Replay one unresolved sync failure idempotently. Returns true if resolved. */
    public function retrySyncFailure(FinanceSyncFailure $failure): bool
    {
        $beforeAttempts = (int) $failure->attempts;
        $failure->update(['last_retried_at' => now()]);

        if ($failure->event_type === 'order_advance' && $failure->reference_type === 'order') {
            $order = Order::where('business_id', $failure->business_id)->find($failure->reference_id);
            if (! $order) {
                $failure->update(['resolved_at' => now()]);

                return true;
            }
            $this->syncOrderAdvance($order);
        } elseif ($failure->event_type === 'order_cod' && $failure->reference_type === 'order') {
            $order = Order::where('business_id', $failure->business_id)->find($failure->reference_id);
            if (! $order) {
                $failure->update(['resolved_at' => now()]);

                return true;
            }
            $this->syncOrderDeliveryMoney($order);
        } elseif ($failure->event_type === 'courier_payment' && $failure->reference_type === 'courier_payment') {
            $payment = \App\Models\CourierPayment::where('business_id', $failure->business_id)->find($failure->reference_id);
            if (! $payment) {
                $failure->update(['resolved_at' => now()]);

                return true;
            }
            $this->syncCourierPayment($payment);
        } else {
            return false;
        }

        $fresh = $failure->fresh();
        if ($fresh && (int) $fresh->attempts === $beforeAttempts) {
            $fresh->update(['resolved_at' => now()]);

            return true;
        }

        return false;
    }

    public function raiseMismatchEvent(int $businessId, string $body): void
    {
        WorkEvent::create([
            'business_id' => $businessId, 'kind' => 'finance_mismatch',
            'title' => __('Finance accounts did not match'), 'body' => $body, 'link' => '/finance',
        ]);
    }
}
