<?php

namespace App\Services;

use App\Models\CourierMethod;
use App\Models\CourierPayment;
use App\Models\CourierSettlement;
use App\Models\CourierSettlementAllocation;
use App\Models\Order;
use App\Models\User;
use App\Models\WorkEvent;
use App\Services\Couriers\DriverFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Courier money (§5.3c, §10.7c). ONE definition, shared by the Courier
 * Ledger, the Finance COD bridge, receivables and the dashboard's pending
 * COD (see courierTotals):
 *  - Collected by courier  = Σ COD of Delivered parcels actually booked with
 *    a courier (what the courier took from customers)
 *  - Expected per parcel   = COD − the courier's committed charge (Settings rate card, zone by district)
 *  - Settled to you        = Σ over allocations of the net amount actually paid to the seller
 *  - Courier charges       = Σ committed (rate-card) charges of those booked
 *    parcels — the same figure before and after settlement
 *  - Still with courier    = Collected − Settled − Charges
 *  - Manual (no courier)   = parcels delivered by hand: the COD is already with the
 *    seller, so Collected counts as Settled and nothing is still with a courier.
 * Settlement data is pulled via API or matched from an upload / one-line entry — never hand-typed per parcel.
 */
class SettlementService
{
    public function committedCharge(Order $order): float
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('order_finance_snapshots')) {
            $snap = $order->relationLoaded('financeSnapshot')
                ? $order->financeSnapshot
                : \App\Models\OrderFinanceSnapshot::where('order_id', $order->id)->first();
            if ($snap) {
                return (float) $snap->committed_courier_charge;
            }
        }
        if ($order->courierMethod) {
            return $order->courierMethod->chargeFor($order->effectiveDistrict());
        }
        // No courier booked: the delivery charge is only a real loss
        // (RTO) when the parcel actually went out - shipped by hand
        // (shipped_at / a tracking id / a booked status). An order
        // marked Returned without ever shipping lost nothing, and
        // counting its delivery charge invented an RTO loss.
        $wentOut = $order->shipped_at !== null
            || filled($order->tracking_id ?? null)
            || filled($order->consignment_id ?? null)
            || ($order->booking_status ?? null) === 'booked'
            || in_array($order->status, ['Shipped', 'Delivered'], true);

        return $wentOut ? max(0.0, (float) $order->delivery_charge) : 0.0;
    }

    /** What a parcel can still be allocated: expected net minus already settled, floored at 0. */
    private function allocatable(Order $order): float
    {
        return max(0.0, round($this->expectedNet($order) - $this->settledNet($order), 2));
    }

    public function expectedNet(Order $order): float
    {
        return round($order->codAmount() - $this->committedCharge($order), 2);
    }

    public function settledNet(Order $order): float
    {
        return (float) CourierSettlementAllocation::where('order_id', $order->id)->sum('amount');
    }

    /**
     * Delivered parcels actually booked with a courier. Manual deliveries
     * (no courier method) are cash in hand — the seller already holds the
     * money — so they never count as courier-held on any surface.
     */
    public function courierDelivered(int $businessId, ?int $methodId = null): Collection
    {
        return Order::with('courierMethod')
            ->where('business_id', $businessId)
            ->where('status', 'Delivered')->where('is_history', false)
            ->whereNotNull('courier_method_id')
            ->when($methodId, fn ($q) => $q->where('courier_method_id', $methodId))
            ->get();
    }

    /**
     * The one courier-money computation every surface reads:
     * Still = Collected − Settled − Charges, where Charges are the committed
     * rate-card charges of the booked parcels (recognised up front, not only
     * when a settlement lands).
     */
    public function courierTotals(int $businessId, ?int $methodId = null): array
    {
        $orders = $this->courierDelivered($businessId, $methodId);
        $collected = round($orders->sum(fn (Order $o) => $o->codAmount()), 2);
        $charges = round($orders->sum(fn (Order $o) => $this->committedCharge($o)), 2);
        $settled = round((float) CourierSettlementAllocation::whereIn('order_id', $orders->pluck('id'))->sum('amount'), 2);

        return ['collected' => $collected, 'settled' => $settled, 'charges' => $charges,
            'still' => round($collected - $settled - $charges, 2)];
    }

    /**
     * Dashboard Pending COD: money on parcels that has not reached the
     * seller yet. Two stages, never both for one parcel (statuses are
     * exclusive): Shipped parcels at the COD the customer still has to
     * pay (grand total - advance, courier-booked or by hand - the
     * charge is not deducted yet, it is only known/committed at
     * settlement), plus Delivered courier parcels' net still-with-
     * courier figure (courierTotals). Hand-delivered is cash in hand,
     * Pending/Processing has not gone out, Returned/Cancelled/
     * Pending Return will not be collected, history is pre-Scalenow.
     * This is wider than Finance's "Still with courier" (delivered
     * courier only) on purpose: a shipped ৳384 parcel showed ৳0 here.
     */
    public function pendingCod(int $businessId): float
    {
        $shipped = Order::where('business_id', $businessId)
            ->where('status', 'Shipped')->where('is_history', false)->get()
            ->sum(fn (Order $o) => $o->codAmount());

        return round($shipped + $this->courierTotals($businessId)['still'], 2);
    }

    /** Delivered parcels with a courier that still owe money (or were short-paid). */
    public function receivables(int $businessId, ?int $methodId = null): Collection
    {
        $orders = Order::with('courierMethod')
            ->where('business_id', $businessId)
            ->where('status', 'Delivered')->where('is_history', false)
            ->whereNotNull('courier_method_id')
            ->when($methodId, fn ($q) => $q->where('courier_method_id', $methodId))
            ->orderBy('delivered_at')
            ->get();

        return $orders->map(function (Order $o) {
            $expected = $this->expectedNet($o);
            $settled = $this->settledNet($o);
            $days = $o->delivered_at ? (int) $o->delivered_at->diffInDays(now()) : 0;

            return [
                'order' => $o,
                'cod' => $o->codAmount(),
                'committed_charge' => $this->committedCharge($o),
                'expected' => $expected,
                'settled' => $settled,
                'difference' => round($settled - $expected, 2),
                'days' => $days,
                'bucket' => $days <= 7 ? '0–7' : ($days <= 15 ? '8–15' : ($days <= 30 ? '16–30' : '31+')),
                'unsettled' => $settled < $expected - 0.01,
            ];
        })->filter(fn ($r) => $r['unsettled'] || abs($r['difference']) > 0.01)->values();
    }

    /** The ledger numbers, per method and combined, plus a manual (no-courier) group. */
    public function ledger(int $businessId): array
    {
        $methods = CourierMethod::where('business_id', $businessId)->orderBy('name')->get();
        $rows = [];
        $total = ['collected' => 0.0, 'settled' => 0.0, 'charges' => 0.0, 'still' => 0.0];
        foreach ($methods as $m) {
            $row = ['method' => $m, 'manual' => false] + $this->courierTotals($businessId, $m->id);
            $rows[] = $row;
            $total['collected'] += $row['collected'];
            $total['settled'] += $row['settled'];
            $total['charges'] += $row['charges'];
            $total['still'] += $row['still'];
        }

        // Parcels delivered by hand (no courier method) belong in the ledger
        // too: without this group the collected total cannot be reconciled
        // against delivered sales. The customer paid the seller directly, so
        // the money is already settled and no courier holds any of it.
        // Exclude POS counter sales: POS credit dues belong to POS Customer Dues, never Courier Ledger.
        $manualDelivered = Order::where('business_id', $businessId)->where('status', 'Delivered')
            ->where('is_history', false)->where('source', '!=', 'POS')->whereNull('courier_method_id')->get();
        if ($manualDelivered->isNotEmpty()) {
            $collected = round($manualDelivered->sum(fn (Order $o) => $o->codAmount()), 2);
            $row = ['method' => null, 'manual' => true, 'collected' => $collected, 'settled' => $collected,
                'charges' => 0.0, 'still' => 0.0];
            $rows[] = $row;
            $total['collected'] += $row['collected'];
            $total['settled'] += $row['settled'];
        }
        $total = array_map(fn ($v) => round($v, 2), $total);

        return ['rows' => $rows, 'total' => $total];
    }

    /** Oldest-first proposed allocation of a payment across unpaid delivered parcels. */
    public function proposeAllocation(CourierMethod $method, float $amount): array
    {
        $remaining = $amount;
        $proposal = [];
        foreach ($this->receivables($method->business_id, $method->id)->where('unsettled', true) as $r) {
            if ($remaining <= 0) {
                break;
            }
            $due = round($r['expected'] - $r['settled'], 2);
            $give = min($due, $remaining);
            if ($give > 0) {
                $proposal[] = ['order_id' => $r['order']->id, 'invoice' => $r['order']->invoice, 'amount' => round($give, 2), 'expected' => $r['expected']];
                $remaining = round($remaining - $give, 2);
            }
        }

        return ['allocations' => $proposal, 'leftover' => $remaining];
    }

    /** Record a one-line payment (Class B/C) with staff-confirmed allocations. */
    public function recordPayment(CourierMethod $method, float $amount, string $date, ?string $reference, ?string $depositAccount, array $allocations, User $actor): CourierPayment
    {
        $amount = max(0.0, round($amount, 2));

        // Allocation guards, judged before any row is written: only
        // Delivered parcels booked with THIS courier can be settled,
        // a parcel named twice is one allocation (merged, then
        // capped), no allocation passes what the parcel is still
        // owed (expected - already settled), and the allocations
        // together never pass the payment itself. Anything trimmed
        // by a guard surfaces as the payment's difference, below.
        $wanted = [];
        foreach ($allocations as $a) {
            $orderId = (int) ($a['order_id'] ?? 0);
            $give = (float) ($a['amount'] ?? 0);
            if ($orderId > 0 && $give > 0) {
                $wanted[$orderId] = round(($wanted[$orderId] ?? 0) + $give, 2);
            }
        }

        return DB::transaction(function () use ($method, $amount, $date, $reference, $depositAccount, $wanted) {
            $orders = Order::where('business_id', $method->business_id)
                ->whereIn('id', array_keys($wanted))
                ->with('courierMethod')->lockForUpdate()->get()->keyBy('id');

            $settlement = CourierSettlement::create([
                'business_id' => $method->business_id, 'courier_method_id' => $method->id,
                'amount' => $amount, 'reference' => $reference, 'source' => 'payment_entry',
                'status_label' => 'Recorded', 'paid_at' => $date,
            ]);
            $sum = 0.0;
            foreach ($wanted as $orderId => $give) {
                $order = $orders->get($orderId);
                if (! $order || $order->status !== 'Delivered'
                    || (int) $order->courier_method_id !== (int) $method->id) {
                    continue;
                }
                $give = min($give, $this->allocatable($order), round($amount - $sum, 2));
                if ($give <= 0) {
                    continue;
                }
                CourierSettlementAllocation::create(['settlement_id' => $settlement->id, 'order_id' => $order->id, 'amount' => $give]);
                $sum = round($sum + $give, 2);
            }
            $payment = CourierPayment::create([
                'business_id' => $method->business_id, 'courier_method_id' => $method->id,
                'amount' => $amount, 'date' => $date, 'reference' => $reference,
                'deposit_account' => $depositAccount,
                'status' => abs($sum - $amount) < 0.01 ? 'allocated' : 'difference',
                'settlement_id' => $settlement->id,
            ]);
            if (abs($sum - $amount) >= 0.01) {
                $this->raiseDifferenceEvent($method, 'A recorded payment of ৳' . number_format($amount) . ' could not be fully matched to delivered parcels (৳' . number_format(abs($sum - $amount)) . ' left over).');
            }
            $payment->setRelation('method', $method);
            app(FinanceService::class)->syncCourierPayment($payment);

            return $payment;
        });
    }

    /**
     * Match uploaded statement lines (invoice → paid net amount).
     * Preview mode returns matched/unmatched/duplicate without writing.
     * Only a Delivered, courier-booked parcel can be settled; a
     * negative paid amount is not a settlement; and an allocation is
     * capped at what the parcel is still owed (expected - settled),
     * so an over-paying statement line cannot settle a parcel twice.
     */
    public function matchUpload(int $businessId, array $lines, bool $commit, User $actor, string $source = 'upload', ?string $reference = null): array
    {
        $matched = [];
        $unmatched = [];
        $duplicates = [];
        $seen = [];
        foreach ($lines as $line) {
            $invoice = trim((string) ($line['invoice'] ?? ''));
            $paid = round((float) ($line['paid_amount'] ?? 0), 2);
            if ($invoice === '') {
                continue;
            }
            if (isset($seen[$invoice])) {
                $duplicates[] = ['invoice' => $invoice, 'paid_amount' => $paid, 'reason' => 'Same invoice twice in this file'];
                continue;
            }
            $seen[$invoice] = true;
            if ($paid < 0) {
                $unmatched[] = ['invoice' => $invoice, 'paid_amount' => $paid, 'reason' => 'Paid amount cannot be negative'];
                continue;
            }
            $order = Order::where('business_id', $businessId)->where('invoice_no', $invoice)->with('courierMethod')->first();
            if (! $order || ! $order->courier_method_id) {
                $unmatched[] = ['invoice' => $invoice, 'paid_amount' => $paid, 'reason' => 'No booked order with this invoice'];
                continue;
            }
            if ($order->status !== 'Delivered') {
                $unmatched[] = ['invoice' => $invoice, 'paid_amount' => $paid, 'reason' => 'This parcel is not delivered yet'];
                continue;
            }
            $due = $this->allocatable($order);
            if ($due <= 0.01) {
                $duplicates[] = ['invoice' => $invoice, 'paid_amount' => $paid, 'reason' => 'This parcel is already settled'];
                continue;
            }
            $matched[] = ['invoice' => $invoice, 'paid_amount' => $paid,
                'allocated_amount' => min($paid, $due),
                'order_id' => $order->id, 'method_id' => $order->courier_method_id, 'expected' => $due];
        }

        if ($commit && $matched) {
            DB::transaction(function () use ($businessId, $matched, $source, $reference) {
                // The deposit account rides in the reference the
                // upload screen builds ("Deposit: bKash"); Finance
                // mirrors the payout into that account by name.
                $depositAccount = null;
                if (is_string($reference) && str_starts_with($reference, 'Deposit: ')) {
                    $depositAccount = trim(substr($reference, strlen('Deposit: '))) ?: null;
                }
                foreach (collect($matched)->groupBy('method_id') as $methodId => $group) {
                    $method = CourierMethod::find($methodId);
                    $paidTotal = round($group->sum('paid_amount'), 2);
                    $settlement = CourierSettlement::create([
                        'business_id' => $businessId, 'courier_method_id' => $methodId,
                        'amount' => $paidTotal, 'source' => $source,
                        'reference' => $reference,
                        'status_label' => $source === 'manual' ? 'Manual entry' : 'Statement upload', 'paid_at' => now(),
                    ]);
                    $allocatedTotal = 0.0;
                    $newlyPaidTotal = 0.0;
                    foreach ($group as $m) {
                        // Re-judge at commit time (the preview may be
                        // stale, or this confirm may be a repeat): cap
                        // at what the parcel is still owed right now.
                        $order = Order::where('business_id', $businessId)->with('courierMethod')
                            ->lockForUpdate()->find($m['order_id']);
                        if (! $order || $order->status !== 'Delivered'
                            || (int) $order->courier_method_id !== (int) $methodId) {
                            continue;
                        }
                        $give = min((float) $m['paid_amount'], $this->allocatable($order));
                        if ($give > 0) {
                            CourierSettlementAllocation::create(['settlement_id' => $settlement->id, 'order_id' => $order->id, 'amount' => $give]);
                            $allocatedTotal = round($allocatedTotal + $give, 2);
                            $newlyPaidTotal = round($newlyPaidTotal + (float) $m['paid_amount'], 2);
                        }
                        if ($method && $m['paid_amount'] < $m['expected'] - 0.01) {
                            $this->raiseDifferenceEvent($method, 'Statement paid ৳' . number_format($m['paid_amount']) . ' for ' . $m['invoice'] . ' but ৳' . number_format($m['expected']) . ' was expected - short by ৳' . number_format($m['expected'] - $m['paid_amount']) . '.');
                        } elseif ($method && $m['paid_amount'] > $m['expected'] + 0.01) {
                            $this->raiseDifferenceEvent($method, 'Statement paid ৳' . number_format($m['paid_amount']) . ' for ' . $m['invoice'] . ' but only ৳' . number_format($m['expected']) . ' was still owed - the excess was not allocated.');
                        }
                    }
                    // Step 2.2 (P0-6): ONLY post to Finance for newly allocated unsettled parcels ($allocatedTotal > 0).
                    // Records actual arrived cash ($newlyPaidTotal) for newly settled parcels, while already-settled
                    // duplicate parcels contribute 0 (never double-posting!).
                    if ($allocatedTotal > 0) {
                        $settlement->update(['amount' => $newlyPaidTotal]);
                        $payment = CourierPayment::create([
                            'business_id' => $businessId, 'courier_method_id' => $methodId,
                            'amount' => $newlyPaidTotal, 'date' => \App\Support\DhakaTime::today(),
                            'reference' => $reference, 'deposit_account' => $depositAccount,
                            'status' => abs($allocatedTotal - $newlyPaidTotal) < 0.01 ? 'allocated' : 'difference',
                            'settlement_id' => $settlement->id,
                        ]);
                        if ($method) {
                            $payment->setRelation('method', $method);
                        }
                        app(FinanceService::class)->syncCourierPayment($payment);
                    } else {
                        $settlement->update(['amount' => 0, 'status_label' => 'Already settled (duplicate ignored)']);
                    }
                }
            });
        }
        if ($commit && $unmatched) {
            $this->raiseDifferenceEvent(null, count($unmatched) . ' statement line(s) could not be matched to any order.', $businessId);
        }

        return ['matched' => $matched, 'unmatched' => $unmatched, 'duplicates' => $duplicates];
    }

    /** Class A: pull Steadfast payouts and allocate parcel by parcel. */
    public function pullSettlements(CourierMethod $method, User $actor): array
    {
        $driver = DriverFactory::for($method);
        $created = 0;
        $allocated = 0;
        foreach ($driver->getPayments($method) as $p) {
            $label = mb_strtolower((string) ($p['status_label'] ?? ''));
            $paid = ! empty($p['paid_at']) || (str_contains($label, 'paid') && ! str_contains($label, 'unpaid'));

            $res = DB::transaction(function () use ($method, $driver, $p, $paid) {
                $existing = CourierSettlement::where('courier_method_id', $method->id)
                    ->where('payment_id', $p['payment_id'])
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    // Step 2.2 (P0-6): Handle Unpaid -> Paid transition without skipping forever!
                    $hasPayment = CourierPayment::where('settlement_id', $existing->id)->exists();
                    if ($paid && ! $hasPayment) {
                        $allocatedTotal = round((float) CourierSettlementAllocation::where('settlement_id', $existing->id)->sum('amount'), 2);
                        $existing->update([
                            'status_label' => $p['status_label'] ?? $existing->status_label,
                            'paid_at' => $p['paid_at'] ?? $existing->paid_at ?? now(),
                        ]);
                        if ($allocatedTotal > 0) {
                            $payment = CourierPayment::create([
                                'business_id' => $method->business_id, 'courier_method_id' => $method->id,
                                'amount' => $allocatedTotal,
                                'date' => ! empty($p['paid_at']) ? \App\Support\DhakaTime::date($p['paid_at']) : \App\Support\DhakaTime::today(),
                                'reference' => 'API payout ' . $p['payment_id'],
                                'deposit_account' => $p['method'] ?? null,
                                'status' => 'allocated', 'settlement_id' => $existing->id,
                            ]);
                            $payment->setRelation('method', $method);
                            app(FinanceService::class)->syncCourierPayment($payment);
                        }
                    }

                    return ['created' => 0, 'allocated' => 0];
                }

                $settlement = CourierSettlement::create([
                    'business_id' => $method->business_id, 'courier_method_id' => $method->id,
                    'payment_id' => $p['payment_id'], 'amount' => $p['amount'] ?? 0, 'method' => $p['method'] ?? null,
                    'due_bills' => $p['due_bills'] ?? null, 'paid_bills' => $p['paid_bills'] ?? null,
                    'charges' => $p['charges'] ?? null, 'total' => $p['total'] ?? null,
                    'status_label' => $p['status_label'] ?? null, 'source' => 'api',
                    'paid_at' => $p['paid_at'] ?? null, 'ready_at' => $p['ready_at'] ?? null,
                ]);
                $seenOrders = [];
                $allocatedTotal = 0.0;
                $allocCount = 0;
                foreach ($driver->getPaymentConsignments($method, $p['payment_id']) as $c) {
                    if (! isset($c['amount']) || ! is_numeric($c['amount']) || (float) $c['amount'] < 0) {
                        continue;
                    }
                    $order = Order::where('business_id', $method->business_id)->where('invoice_no', $c['invoice'])->with('courierMethod')->lockForUpdate()->first();
                    if (! $order || isset($seenOrders[$order->id])) {
                        continue;
                    }
                    $seenOrders[$order->id] = true;
                    if ($order->status !== 'Delivered' || (int) $order->courier_method_id !== (int) $method->id) {
                        continue;
                    }
                    $amount = min(round((float) $c['amount'], 2), $this->allocatable($order));
                    if ($amount <= 0) {
                        continue;
                    }
                    CourierSettlementAllocation::create([
                        'settlement_id' => $settlement->id, 'order_id' => $order->id,
                        'amount' => $amount,
                    ]);
                    $allocCount++;
                    $allocatedTotal = round($allocatedTotal + $amount, 2);
                    if ($amount < $this->expectedNet($order) - 0.01) {
                        $this->raiseDifferenceEvent($method, 'Payout ' . $p['payment_id'] . ' paid ৳' . number_format($amount) . ' for ' . $order->invoice . ' but ৳' . number_format($this->expectedNet($order)) . ' was expected.');
                    }
                }
                if ($paid && $allocatedTotal > 0) {
                    $payment = CourierPayment::create([
                        'business_id' => $method->business_id, 'courier_method_id' => $method->id,
                        'amount' => $allocatedTotal,
                        'date' => ! empty($p['paid_at']) ? \App\Support\DhakaTime::date($p['paid_at']) : \App\Support\DhakaTime::today(),
                        'reference' => 'API payout ' . $p['payment_id'],
                        'deposit_account' => $p['method'] ?? null,
                        'status' => 'allocated', 'settlement_id' => $settlement->id,
                    ]);
                    $payment->setRelation('method', $method);
                    app(FinanceService::class)->syncCourierPayment($payment);
                }

                return ['created' => 1, 'allocated' => $allocCount];
            });

            $created += $res['created'];
            $allocated += $res['allocated'];
        }

        return ['payments' => $created, 'parcels' => $allocated];
    }

    public function raiseDifferenceEvent(?CourierMethod $method, string $body, ?int $businessId = null): void
    {
        $resolvedBiz = $method?->business_id ?? $businessId ?? auth()->user()?->business_id;
        if (! $resolvedBiz) {
            return;
        }
        WorkEvent::create([
            'business_id' => $resolvedBiz,
            'kind' => 'settlement_difference',
            'title' => 'Courier money difference' . ($method ? ' - ' . $method->label() : ''),
            'body' => $body,
            'link' => '/delivery/invoice',
        ]);
    }
}
