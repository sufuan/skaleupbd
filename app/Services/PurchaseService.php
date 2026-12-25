<?php

namespace App\Services;

use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * M5 Purchase — the money + stock rules live here so the controller stays
 * thin and the engine checks can prove every figure:
 *
 *  - A credit purchase moves NO cash: creating one posts nothing to
 *    Finance. Its due is derived (total − allocated payments).
 *  - A payment posts exactly ONE Finance entry (direction out,
 *    ref_type purchase_payment) and allocates FIFO across the supplier's
 *    unpaid bills (or directly to one purchase).
 *  - Receiving posts stock ONLY through StockService::adjust() into
 *    stock_ledger; damaged/missing qty never enters stock.
 */
class PurchaseService
{
    public function __construct(
        private StockService $stock,
        private FinanceService $finance,
    ) {}

    // ---------- creation ----------

    /**
     * @param  array<int, array{product_id:int, qty:int, unit_cost:float}>  $lines
     */
    public function createBill(int $biz, array $data, array $lines, ?User $actor): Purchase
    {
        return DB::transaction(function () use ($biz, $data, $lines) {
            $total = 0.0;
            foreach ($lines as $l) {
                $total += (int) $l['qty'] * (float) $l['unit_cost'];
            }
            $purchase = Purchase::create([
                'business_id' => $biz,
                'supplier_id' => $data['supplier_id'],
                'date' => $data['date'],
                'note' => $data['note'] ?? null,
                'tags' => $data['tags'] ?? null,
                'total' => round($total, 2),
                'kind' => 'bill',
            ]);
            foreach ($lines as $l) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'business_id' => $biz,
                    'product_id' => (int) $l['product_id'],
                    'qty_ordered' => (int) $l['qty'],
                    'qty_received' => 0,
                    'qty_damaged' => 0,
                    'unit_cost' => round((float) $l['unit_cost'], 2),
                ]);
            }

            // Hunt G-4: money the supplier already holds for this shop
            // (unallocated overpayment credit) settles the new bill
            // first, so the due this bill presents is net of credit.
            $this->applySupplierCredit($biz, $purchase);

            return $purchase;
        });
    }

    /**
     * Allocate the supplier's unallocated payments (overpayment credit)
     * against a purchase's due, oldest credit first - the same FIFO
     * allocation machinery paySupplier uses. A credit row larger than
     * the due is split: the applied part moves onto the purchase, the
     * remainder stays unallocated. No Finance entry is created or
     * changed: the cash already moved when the payment was made.
     */
    private function applySupplierCredit(int $biz, Purchase $purchase): void
    {
        if (! $purchase->supplier_id) {
            return;
        }
        $due = $purchase->due();
        if ($due <= 0) {
            return;
        }
        $creditRows = PurchasePayment::where('business_id', $biz)
            ->where('supplier_id', $purchase->supplier_id)->whereNull('purchase_id')
            ->orderBy('date')->orderBy('id')->get();
        foreach ($creditRows as $row) {
            if ($due <= 0) {
                break;
            }
            $amount = (float) $row->amount;
            if ($amount <= 0) {
                continue;
            }
            $apply = min($due, $amount);
            if ($apply >= $amount) {
                $row->update(['purchase_id' => $purchase->id]);
            } else {
                $row->update(['amount' => round($amount - $apply, 2)]);
                PurchasePayment::create([
                    'business_id' => $biz,
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'amount' => $apply,
                    'date' => $row->date,
                    'finance_entry_id' => $row->finance_entry_id,
                ]);
            }
            $due = round($due - $apply, 2);
        }
    }

    /**
     * Quick Stock: no supplier, no bill — instantly fully received, no due.
     *
     * @param  array<int, array{product_id:int, qty:int, unit_cost:float}>  $lines
     */
    public function createQuickStock(int $biz, array $data, array $lines, ?User $actor): Purchase
    {
        return DB::transaction(function () use ($biz, $data, $lines, $actor) {
            $total = 0.0;
            foreach ($lines as $l) {
                $uc = (float) ($l['unit_cost'] ?? -1);
                if ($uc < 0) {
                    throw new \RuntimeException('Quick Stock requires a non-negative unit cost for every item.');
                }
                $total += (int) $l['qty'] * $uc;
            }
            $accountId = ! empty($data['account_id']) ? (int) $data['account_id'] : null;
            $account = null;
            if ($accountId !== null) {
                $account = FinanceAccount::where('business_id', $biz)->where('active', true)->find($accountId);
                if (! $account) {
                    throw new \RuntimeException('Selected account is inactive or not found.');
                }
            }
            $baseNote = trim((string) ($data['note'] ?? ''));
            $trailTag = $account ? "[Paid via {$account->name}]" : '[Stock Adjustment · No Cash Outflow]';
            $auditNote = $baseNote !== '' ? "{$baseNote} {$trailTag}" : "Quick Stock {$trailTag}";

            $purchase = Purchase::create([
                'business_id' => $biz,
                'supplier_id' => null,
                'date' => $data['date'],
                'note' => $auditNote,
                'tags' => null,
                'total' => round($total, 2),
                'kind' => 'quick',
            ]);
            foreach ($lines as $l) {
                $item = PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'business_id' => $biz,
                    'product_id' => (int) $l['product_id'],
                    'qty_ordered' => (int) $l['qty'],
                    'qty_received' => (int) $l['qty'],
                    'qty_damaged' => 0,
                    'unit_cost' => round((float) $l['unit_cost'], 2),
                ]);
                $product = Product::where('business_id', $biz)->lockForUpdate()->findOrFail($item->product_id);
                $this->applyWeightedAverageCost($product, (int) $l['qty'], (float) $l['unit_cost']);
                $this->stock->adjust($product, (int) $l['qty'], 'Quick Stock', 'Quick Stock · Purchase #' . $purchase->id . ' ' . $trailTag, $actor, 'PUR-' . $purchase->id, (float) $l['unit_cost']);
            }
            if ($account && $total > 0) {
                $this->finance->ensureCategories($biz);
                $cat = FinanceCategory::where('business_id', $biz)
                    ->where(fn ($q) => $q->where('system_key', 'purchase')->orWhere('name', 'পণ্য ক্রয়'))
                    ->first();
                $this->finance->post($biz, [
                    'account_id' => $account->id,
                    'direction' => 'out',
                    'type' => 'expense',
                    'amount' => round($total, 2),
                    'category_id' => $cat?->id,
                    'note' => "Quick Stock Purchase #{$purchase->id}",
                    'source' => 'purchase',
                    'ref_type' => 'purchase_quick',
                    'ref_id' => $purchase->id,
                    'txn_date' => \App\Support\DhakaTime::date($data['date'] ?? null),
                    'idempotency_key' => "purchase-quick-{$purchase->id}",
                ], $actor);
            }

            return $purchase;
        });
    }

    /**
     * Money audit 14: receiving stock revalues the product at the
     * weighted average cost — (old qty x old cost + received qty x
     * unit cost) / new qty. The product cost used to stay at whatever
     * it was first set to, so inventory value and every margin report
     * drifted further from reality with each purchase at a new price.
     * Caller must hold the product row lock (both receive paths do),
     * and must call this BEFORE StockService::adjust() moves the qty.
     */
    private function applyWeightedAverageCost(Product $product, int $receivedQty, float $unitCost): void
    {
        if ($receivedQty <= 0 || $unitCost <= 0) { // 0 cost = unknown, never wipe known cost
            return;
        }
        $oldQty = max(0, (int) $product->stock_qty);
        $newQty = $oldQty + $receivedQty;
        $avg = $oldQty === 0
            ? $unitCost
            : (($oldQty * (float) $product->cost) + ($receivedQty * $unitCost)) / $newQty;
        $product->update(['cost' => round($avg, 2)]);
    }

    // ---------- receiving ----------

    /**
     * @param  array<int, array{received:int, damaged:int}>  $lines  keyed by purchase_item id
     */
    public function receive(Purchase $purchase, array $lines, ?User $actor, string $damageBearer = 'supplier'): void
    {
        DB::transaction(function () use ($purchase, $lines, $actor, $damageBearer) {
            $lockedPurchase = Purchase::where('business_id', $purchase->business_id)->lockForUpdate()->findOrFail($purchase->id);
            $damagedValue = '0.00';

            foreach ($lines as $itemId => $l) {
                $item = PurchaseItem::where('purchase_id', $lockedPurchase->id)->lockForUpdate()->find($itemId);
                if (! $item) {
                    continue;
                }
                $received = max(0, (int) ($l['received'] ?? 0));
                $damaged = max(0, (int) ($l['damaged'] ?? 0));
                if ($received + $damaged > $item->left()) {
                    throw new \RuntimeException('Received + damaged cannot be more than what is left.');
                }
                if ($received === 0 && $damaged === 0) {
                    continue;
                }
                $item->qty_received += $received;
                $item->qty_damaged += $damaged;
                $item->save();
                if ($received > 0) {
                    $product = Product::where('business_id', $lockedPurchase->business_id)
                        ->lockForUpdate()->findOrFail($item->product_id);
                    $this->applyWeightedAverageCost($product, $received, (float) $item->unit_cost);
                    $this->stock->adjust($product, $received, 'Purchase Receive', 'Purchase #' . $lockedPurchase->id . ' received', $actor, 'PUR-' . $lockedPurchase->id, (float) $item->unit_cost);
                }
                if ($damaged > 0) {
                    $lineDmg = \App\Support\DecimalMoney::mul((string) $item->unit_cost, (string) $damaged, 2);
                    $damagedValue = \App\Support\DecimalMoney::add($damagedValue, $lineDmg, 2);
                    if ($damageBearer === 'seller' && \Illuminate\Support\Facades\Schema::hasTable('stock_ledger')) {
                        \App\Models\StockLedger::create([
                            'business_id' => $lockedPurchase->business_id,
                            'product_id' => $item->product_id,
                            'type' => 'damage',
                            'qty_change' => 0,
                            'balance_after' => (int) Product::whereKey($item->product_id)->value('stock_qty'),
                            'unit_cost' => (float) $item->unit_cost,
                            'value_impact' => -(float) $lineDmg,
                            'reference' => 'PUR-DMG-'.$lockedPurchase->id.'-'.$item->id,
                            'note' => 'Damaged on receive (Purchase #'.$lockedPurchase->id.')',
                            'created_by' => $actor?->id,
                        ]);
                    }
                }
            }

            // Step 2.3 (P0-7): By default (supplier debit note), damaged-on-receive reduces supplier payable.
            if ($damageBearer !== 'seller' && \App\Support\DecimalMoney::compare($damagedValue, '0', 2) > 0 && $lockedPurchase->kind === 'bill') {
                $newTotal = \App\Support\DecimalMoney::sub($lockedPurchase->total, $damagedValue, 2);
                if (\App\Support\DecimalMoney::compare($newTotal, '0', 2) < 0) {
                    $newTotal = '0.00';
                }
                $lockedPurchase->update(['total' => $newTotal]);
            }
        });
    }

    // ---------- payments ----------

    /** The Finance expense category supplier payments post under (find-or-create). */
    public function paymentCategory(int $biz): FinanceCategory
    {
        $this->finance->ensureCategories($biz);

        return FinanceCategory::firstOrCreate(
            ['business_id' => $biz, 'name' => 'Supplier Payment', 'kind' => 'expense'],
            ['is_system' => false, 'sort' => 90]
        );
    }

    /**
     * Pay a supplier: ONE Finance entry, allocated FIFO (oldest bill
     * first) across that supplier's unpaid purchases.
     *
     * @return PurchasePayment[] the allocation rows created
     */
    public function paySupplier(int $biz, Supplier $supplier, float $amount, int $accountId, string $date, ?string $note, ?User $actor, ?string $idempotencyKey = null): array
    {
        return DB::transaction(function () use ($biz, $supplier, $amount, $accountId, $date, $note, $actor, $idempotencyKey) {
            $account = FinanceAccount::where('business_id', $biz)->where('active', true)->find($accountId);
            if (! $account) {
                throw new \RuntimeException(__('This account is switched off or unavailable - choose an active account.'));
            }
            $normalized = \App\Support\DecimalMoney::normalize($amount, 2);
            $key = ($idempotencyKey !== null && $idempotencyKey !== '')
                ? 'purpay-sup-'.$biz.'-'.$idempotencyKey
                : 'purpay-sup-'.$biz.'-'.$supplier->id.'-'.\Illuminate\Support\Str::uuid();

            $existing = \App\Models\FinanceTransaction::where('business_id', $biz)->where('idempotency_key', $key)->first();
            if ($existing) {
                return PurchasePayment::where('business_id', $biz)->where('finance_entry_id', $existing->id)->get()->all();
            }

            $entry = $this->finance->post($biz, [
                'account_id' => $account->id,
                'direction' => 'out',
                'type' => 'expense',
                'amount' => $normalized,
                'category_id' => $this->paymentCategory($biz)->id,
                'note' => $note ?: ('Supplier payment - ' . $supplier->name),
                'source' => 'purchase',
                'ref_type' => 'purchase_payment',
                'ref_id' => $supplier->id,
                'txn_date' => \App\Support\DhakaTime::date($date),
                'idempotency_key' => $key,
            ], $actor);

            $hasAccCols = \Illuminate\Support\Facades\Schema::hasColumn('purchase_payments', 'account_id');
            $rows = [];
            $remaining = $normalized;
            $bills = Purchase::where('business_id', $biz)->where('supplier_id', $supplier->id)
                ->where('kind', 'bill')->orderBy('date')->orderBy('id')->lockForUpdate()->get();
            foreach ($bills as $bill) {
                if (\App\Support\DecimalMoney::compare($remaining, '0', 2) <= 0) {
                    break;
                }
                $due = \App\Support\DecimalMoney::normalize($bill->due(), 2);
                if (\App\Support\DecimalMoney::compare($due, '0', 2) <= 0) {
                    continue;
                }
                $alloc = \App\Support\DecimalMoney::compare($due, $remaining, 2) <= 0 ? $due : $remaining;
                $attrs = [
                    'business_id' => $biz,
                    'supplier_id' => $supplier->id,
                    'purchase_id' => $bill->id,
                    'amount' => $alloc,
                    'date' => \App\Support\DhakaTime::date($date),
                    'finance_entry_id' => $entry->id,
                ];
                if ($hasAccCols) {
                    $attrs['account_id'] = $account->id;
                    $attrs['note'] = $note;
                }
                $rows[] = PurchasePayment::create($attrs);
                $remaining = \App\Support\DecimalMoney::sub($remaining, $alloc, 2);
            }
            if (\App\Support\DecimalMoney::compare($remaining, '0', 2) > 0) {
                $attrs = [
                    'business_id' => $biz,
                    'supplier_id' => $supplier->id,
                    'purchase_id' => null,
                    'amount' => $remaining,
                    'date' => \App\Support\DhakaTime::date($date),
                    'finance_entry_id' => $entry->id,
                ];
                if ($hasAccCols) {
                    $attrs['account_id'] = $account->id;
                    $attrs['note'] = $note;
                }
                $rows[] = PurchasePayment::create($attrs);
            }

            return $rows;
        });
    }

    /** Pay one purchase directly: row-locked, active-account enforced, idempotent. */
    public function payPurchase(int $biz, Purchase $purchase, float $amount, int $accountId, string $date, ?string $note, ?User $actor, ?string $idempotencyKey = null): PurchasePayment
    {
        return DB::transaction(function () use ($biz, $purchase, $amount, $accountId, $date, $note, $actor, $idempotencyKey) {
            $lockedPurchase = Purchase::where('business_id', $biz)->lockForUpdate()->findOrFail($purchase->id);
            $account = FinanceAccount::where('business_id', $biz)->where('active', true)->find($accountId);
            if (! $account) {
                throw new \RuntimeException(__('This account is switched off or unavailable - choose an active account.'));
            }
            $normalized = \App\Support\DecimalMoney::normalize($amount, 2);
            $due = \App\Support\DecimalMoney::normalize($lockedPurchase->due(), 2);
            if (\App\Support\DecimalMoney::compare($normalized, $due, 2) > 0) {
                throw new \RuntimeException(__('Payment cannot exceed the remaining due (৳:due).', ['due' => $due]));
            }
            $key = ($idempotencyKey !== null && $idempotencyKey !== '')
                ? 'purpay-bill-'.$biz.'-'.$lockedPurchase->id.'-'.$idempotencyKey
                : 'purpay-bill-'.$biz.'-'.$lockedPurchase->id.'-'.\Illuminate\Support\Str::uuid();

            $existing = \App\Models\FinanceTransaction::where('business_id', $biz)->where('idempotency_key', $key)->first();
            if ($existing) {
                return PurchasePayment::where('business_id', $biz)->where('finance_entry_id', $existing->id)->firstOrFail();
            }

            $entry = $this->finance->post($biz, [
                'account_id' => $account->id,
                'direction' => 'out',
                'type' => 'expense',
                'amount' => $normalized,
                'category_id' => $this->paymentCategory($biz)->id,
                'note' => $note ?: ('Supplier payment - ' . ($lockedPurchase->supplier?->name ?? '')),
                'source' => 'purchase',
                'ref_type' => 'purchase_payment',
                'ref_id' => $lockedPurchase->id,
                'txn_date' => \App\Support\DhakaTime::date($date),
                'idempotency_key' => $key,
            ], $actor);

            $attrs = [
                'business_id' => $biz,
                'supplier_id' => $lockedPurchase->supplier_id,
                'purchase_id' => $lockedPurchase->id,
                'amount' => $normalized,
                'date' => \App\Support\DhakaTime::date($date),
                'finance_entry_id' => $entry->id,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('purchase_payments', 'account_id')) {
                $attrs['account_id'] = $account->id;
                $attrs['note'] = $note;
            }

            return PurchasePayment::create($attrs);
        });
    }

    // ---------- aggregates (one dataset behind every page) ----------

    public function totalDue(int $biz): float
    {
        // Per-supplier net (Hunt G-4): credit held by supplier A must
        // never cancel what the shop owes supplier B, so the business
        // total is the sum of the per-supplier net dues.
        return round((float) collect($this->supplierSummaries($biz))->sum('due'), 2);
    }

    /** Purchases of this business with their derived due attached. */
    public function billsWithDue(int $biz)
    {
        $paidByPurchase = PurchasePayment::where('business_id', $biz)->whereNotNull('purchase_id')
            ->selectRaw('purchase_id, SUM(amount) as paid')->groupBy('purchase_id')
            ->pluck('paid', 'purchase_id');

        return Purchase::where('business_id', $biz)->where('kind', 'bill')
            ->with('supplier')->orderBy('date')->orderBy('id')->get()
            ->map(function (Purchase $p) use ($paidByPurchase) {
                $p->paid_amount = round((float) ($paidByPurchase[$p->id] ?? 0), 2);
                $p->due_amount = round(max(0, (float) $p->total - $p->paid_amount), 2);

                return $p;
            });
    }

    /** Per-supplier money summary: purchases, total purchased, due, overdue, oldest due date, last purchase/activity. */
    public function supplierSummaries(int $biz, ?string $today = null): array
    {
        $today = $today ?? now('Asia/Dhaka')->toDateString();
        $bills = $this->billsWithDue($biz);
        $lastActivity = PurchasePayment::where('business_id', $biz)
            ->selectRaw('supplier_id, MAX(date) as d')->groupBy('supplier_id')->pluck('d', 'supplier_id');
        $allocBySupplier = PurchasePayment::where('business_id', $biz)->whereNotNull('purchase_id')
            ->selectRaw('supplier_id, SUM(amount) as paid')->groupBy('supplier_id')->pluck('paid', 'supplier_id');
        $creditBySupplier = PurchasePayment::where('business_id', $biz)->whereNull('purchase_id')
            ->selectRaw('supplier_id, SUM(amount) as paid')->groupBy('supplier_id')->pluck('paid', 'supplier_id');

        $out = [];
        foreach (Supplier::where('business_id', $biz)->orderBy('name')->get() as $s) {
            $mine = $bills->where('supplier_id', $s->id);
            $paidAllocated = round((float) ($allocBySupplier[$s->id] ?? 0), 2);
            $credit = round((float) ($creditBySupplier[$s->id] ?? 0), 2);
            // One money definition everywhere (Hunt G-4):
            // due = bill - paid_allocated - credit_unallocated.
            $due = round(max(0, (float) $mine->sum('total') - $paidAllocated - $credit), 2);
            $overdueRows = $mine->filter(fn (Purchase $p) => $p->due_amount > 0
                && $p->date->copy()->addDays((int) $s->terms_days)->toDateString() < $today);
            $oldest = $overdueRows->isEmpty()
                ? ($mine->where('due_amount', '>', 0)->min('date'))
                : $overdueRows->min('date');
            $lastPurchase = $mine->max('date');
            $last = collect([$lastPurchase?->toDateString(), $lastActivity[$s->id] ?? null])->filter()->max();
            $out[] = [
                'supplier' => $s,
                'purchases_count' => $mine->count(),
                'total_purchased' => round((float) $mine->sum('total'), 2),
                'paid_allocated' => $paidAllocated,
                'credit' => $credit,
                'due' => $due,
                'bills_due' => $mine->where('due_amount', '>', 0)->count(),
                'overdue' => round((float) $overdueRows->sum('due_amount'), 2),
                'oldest_due_date' => $oldest ? \Carbon\Carbon::parse($oldest)->toDateString() : null,
                'last_purchase' => $lastPurchase?->toDateString(),
                'last_activity' => $last,
            ];
        }

        return $out;
    }

    public function overdueTotals(int $biz, ?string $today = null): array
    {
        $rows = collect($this->supplierSummaries($biz, $today))->filter(fn ($r) => $r['overdue'] > 0);

        return [
            'amount' => round((float) $rows->sum('overdue'), 2),
            'suppliers' => $rows->count(),
            'rows' => $rows->values()->all(),
        ];
    }

    /** Count of purchase LINES still waiting to be fully received (dashboard + Receive queue). */
    public function toReceiveLineCount(int $biz): int
    {
        return PurchaseItem::where('business_id', $biz)
            ->whereRaw('qty_received + qty_damaged < qty_ordered')->count();
    }

    public function toReceivePurchaseCount(int $biz): int
    {
        return Purchase::where('business_id', $biz)
            ->whereHas('items', fn ($q) => $q->whereRaw('qty_received + qty_damaged < qty_ordered'))
            ->count();
    }

    public function notReceivedValue(int $biz): float
    {
        return round((float) PurchaseItem::where('business_id', $biz)
            ->selectRaw('SUM((qty_ordered - qty_received - qty_damaged) * unit_cost) as v')->value('v'), 2);
    }

    /** Products at/below their reorder point (alert_qty) — one definition everywhere. */
    public function reorderProducts(int $biz)
    {
        return Product::where('business_id', $biz)->where('is_active', true)
            ->whereColumn('stock_qty', '<=', 'alert_qty')
            ->orderBy('stock_qty')->get();
    }
}
