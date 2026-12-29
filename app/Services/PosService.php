<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PosPayment;
use App\Models\PosReturn;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * POS money beyond one payment method (owner order 2026-12-19):
 * split payment, partial due, due collection, counter
 * return/exchange.
 *
 * The order row is the one money truth. grand_total = what the sale
 * is worth now, advance = what has actually been collected, due =
 * the difference. Finance already posts advance exactly once
 * (FinanceService::syncOrderAdvance voids and reposts when it
 * changes), so split lines in pos_payments are detail behind
 * advance, never a second income posting.
 */
class PosService
{
    public const METHODS = ['Cash', 'bKash', 'Nagad', 'Rocket', 'Bank', 'Card'];

    public const CREDIT_METHOD = 'Exchange Credit';

    public function __construct(
        private readonly OrderService $orders,
        private readonly FinanceService $finance,
    ) {}

    public static function due(Order $order): float
    {
        return round(max(0.0, (float) $order->grand_total - (float) $order->advance), 2);
    }

    /** Server-side total for cart lines; raw tampered `price` is never trusted, only explicit seller `custom_price`. */
    public function priceCart(int $biz, array $items, float $discount): array
    {
        $subtotal = 0.0;
        foreach ($items as $i) {
            // The catalogue only lists active products; a held bill or a
            // hand-made request must not sell one the shop switched off.
            $product = Product::where('business_id', $biz)->where('is_active', true)->find($i['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['items' => __('One of the products is no longer available.')]);
            }
            $variant = ! empty($i['variant_id']) ? $product->variants()->find($i['variant_id']) : null;
            if (! empty($i['variant_id']) && ! $variant) {
                throw ValidationException::withMessages(['items' => __('One of the products is no longer available.')]);
            }
            $unitPrice = (array_key_exists('custom_price', $i) && $i['custom_price'] !== null && is_numeric($i['custom_price']))
                ? max(0.0, round((float) $i['custom_price'], 2))
                : ($variant ? $variant->effectivePrice() : $product->effectivePrice());
            $subtotal += $unitPrice * (int) $i['qty'];
        }
        $discount = min(max(0.0, $discount), $subtotal);

        return [round($subtotal, 2), round($discount, 2), round(max(0.0, $subtotal - $discount), 2)];
    }

    /**
     * Clean payment lines and check them against what may still be
     * collected. The counter screen sends the CASH NOTE tendered
     * (a 2000 note for an 1800 bill, change shown on screen), so
     * cash above the bill is change handed back, never collected
     * money: the cash lines come down to what the bill can take.
     * Mobile money, bank and card have no change to give, so an
     * overpayment there is still refused outright.
     */
    public function cleanPayments(array $payments, float $collectable): array
    {
        $lines = [];
        foreach ($payments as $p) {
            $amount = round((float) ($p['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            if (! in_array($p['method'] ?? '', self::METHODS, true)) {
                throw ValidationException::withMessages(['payments' => __('That is not a payment method.')]);
            }
            $lines[] = [
                'method' => $p['method'],
                'amount' => $amount,
                'reference' => isset($p['reference']) ? trim((string) $p['reference']) ?: null : null,
            ];
        }
        $excess = round(array_sum(array_column($lines, 'amount')) - $collectable, 2);
        if ($excess > 0.005) {
            foreach ($lines as $k => $l) {
                if ($excess <= 0.005 || $l['method'] !== 'Cash') {
                    continue;
                }
                $cut = min($excess, $l['amount']);
                $lines[$k]['amount'] = round($l['amount'] - $cut, 2);
                $excess = round($excess - $cut, 2);
            }
            if ($excess > 0.005) {
                throw ValidationException::withMessages(['payments' => __('The payments add up to more than the bill.')]);
            }
            $lines = array_values(array_filter($lines, fn ($l) => $l['amount'] > 0));
        }

        return $lines;
    }

    public function recordPayments(Order $order, array $lines, ?User $actor, string $kind = 'payment', ?int $returnId = null, bool $isDue = false): array
    {
        $created = [];
        foreach ($lines as $l) {
            $pp = PosPayment::create([
                'business_id' => $order->business_id,
                'order_id' => $order->id,
                'pos_return_id' => $returnId,
                'kind' => $kind,
                'method' => $l['method'],
                'amount' => $l['amount'],
                'reference' => $l['reference'] ?? null,
                'note' => $l['note'] ?? null,
                'user_id' => $actor?->id,
            ]);
            $created[] = $pp;
            $this->finance->postPosPayment($pp, $order, $actor, $isDue);
        }

        return $created;
    }

    /** What the order's payment_method column should say for these lines. */
    public static function methodLabel(array $lines, float $paid): string
    {
        $methods = array_values(array_unique(array_column($lines, 'method')));

        return match (true) {
            count($methods) > 1 => 'Split',
            count($methods) === 1 => $methods[0],
            $paid > 0 => 'Cash',
            default => 'Due',
        };
    }

    /**
     * Create one completed counter sale. $credit is exchange value
     * carried in (already collected money, so it counts in advance);
     * $lines are fresh money. A due needs a real phone - a walk-in
     * with no number cannot be chased.
     */
    public function createSale(int $biz, array $items, float $discount, array $lines, float $credit, ?string $name, ?string $phone, User $actor, string $via = 'POS counter sale'): Order
    {
        [, $discount, $total] = $this->priceCart($biz, $items, $discount);
        $credit = round(min(max(0.0, $credit), $total), 2);
        $lines = $this->cleanPayments($lines, $total - $credit);
        $paid = round($credit + array_sum(array_column($lines, 'amount')), 2);
        if ($total - $paid > 0.005 && ! PhoneNormalizer::isValid((string) $phone)) {
            throw ValidationException::withMessages(['customer_phone' => __('A sale left on due needs the customer\'s mobile number.')]);
        }

        $allLines = $credit > 0
            ? [['method' => self::CREDIT_METHOD, 'amount' => $credit, 'reference' => null], ...$lines]
            : $lines;

        $orderItems = array_map(function ($i) {
            $row = [
                'product_id' => $i['product_id'],
                'variant_id' => $i['variant_id'] ?? null,
                'qty' => $i['qty'],
            ];
            if (array_key_exists('custom_price', $i) && $i['custom_price'] !== null && is_numeric($i['custom_price'])) {
                $row['price'] = max(0.0, round((float) $i['custom_price'], 2));
            }

            return $row;
        }, $items);

        $order = $this->orders->create($biz, [
            'customer_name' => trim((string) $name) ?: 'Walk-in Customer',
            'customer_phone' => trim((string) $phone),
            'customer_address' => null,
            'source' => 'POS',
            'status' => 'Processing',
            'items' => $orderItems,
            'discount' => $discount,
            'delivery_charge' => 0,
            'advance' => $paid,
            'payment_method' => $total <= 0 ? 'Cash' : self::methodLabel($allLines, $paid),
        ], $actor, $via);
        $this->recordPayments($order, $allLines, $actor);
        // Goods leave with the customer: same status flow as a
        // delivered online order (reservation -> shipped out).
        $this->orders->changeStatus($order, 'Delivered', $actor);

        return $order->fresh(['items']);
    }

    /** Collect money against a POS due (split lines allowed). */
    public function collectDue(Order $order, array $payments, User $actor): Order
    {
        return DB::transaction(function () use ($order, $payments, $actor) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->source !== 'POS' || $order->status !== 'Delivered') {
                throw ValidationException::withMessages(['order' => __('Only a delivered POS sale can take a due payment.')]);
            }
            $due = self::due($order);
            if ($due <= 0) {
                throw ValidationException::withMessages(['payments' => __('Nothing is due on this sale.')]);
            }
            $lines = $this->cleanPayments($payments, $due);
            if (! $lines) {
                throw ValidationException::withMessages(['payments' => __('Enter the amount collected.')]);
            }
            $this->recordPayments($order, $lines, $actor, 'payment', null, true);
            $order->advance = round((float) $order->advance + array_sum(array_column($lines, 'amount')), 2);
            $order->payment_method = self::methodLabel(
                PosPayment::where('order_id', $order->id)->where('kind', 'payment')->get()
                    ->map(fn ($p) => ['method' => $p->method])->all(),
                (float) $order->advance
            );
            $order->save();
            // Step 2.1 (P0-5): Due collection posts NEW incremental entries dated today via recordPayments();
            // NEVER call syncOrderAdvance() which would void & move earlier sale-day entries.
            $order->logActivity('payment', 'POS due collected: '.collect($lines)
                ->map(fn ($l) => $l['method'].' ৳'.number_format($l['amount'], 2))->implode(', ')
                .' - due now ৳'.number_format(self::due($order), 2), $actor);

            return $order->fresh(['items']);
        });
    }

    /**
     * Counter return, optionally with exchange goods.
     *
     * Returned lines come off the order itself (qty, subtotal,
     * discount share, grand_total), so Delivered revenue and COGS -
     * both read live from the order and its items - stay true
     * instead of carrying goods that are back on the shelf. The
     * return tables keep what was handed back. A return first clears
     * any due; only collected money above the new total is
     * refundable, and in an exchange that value is carried into the
     * new sale as credit before any cash goes back. The exchange
     * sale is a new unique order, so it spends its point like every
     * order (points are never given back).
     */
    public function returnOrExchange(Order $order, array $returnLines, ?string $reason, string $refundMethod, array $exchangeItems, float $exchangeDiscount, array $payments, User $actor, ?string $settleMethod = null): PosReturn
    {
        return DB::transaction(function () use ($order, $returnLines, $reason, $refundMethod, $exchangeItems, $exchangeDiscount, $payments, $actor, $settleMethod) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($order->source !== 'POS' || $order->status !== 'Delivered') {
                throw ValidationException::withMessages(['order' => __('Only a delivered POS sale can be returned at the counter.')]);
            }
            $items = $order->items()->lockForUpdate()->get()->keyBy('id');
            $lines = [];
            foreach ($returnLines as $l) {
                $item = $items->get((int) $l['order_item_id']);
                $qty = (int) $l['qty'];
                if (! $item || $qty < 1 || $qty > (int) $item->qty || isset($lines[$item->id])) {
                    throw ValidationException::withMessages(['items' => __('A return line does not match this sale.')]);
                }
                $lines[$item->id] = ['item' => $item, 'qty' => $qty, 'restock' => ($l['restock'] ?? true) !== false];
            }
            if (! $lines) {
                throw ValidationException::withMessages(['items' => __('Choose what is being returned.')]);
            }

            $subtotal = (float) $order->subtotal;
            $grand = (float) $order->grand_total;
            $gross = round(collect($lines)->sum(fn ($l) => (float) $l['item']->price * $l['qty']), 2);
            // The sale's discount was on the whole bill, so a line
            // handed back is worth its share of what was charged.
            $value = $subtotal > 0 ? round(min($grand, $gross * $grand / $subtotal), 2) : 0.0;

            $closedMonth = $this->finance->monthLocked(
                (int) $order->business_id,
                \App\Support\DhakaTime::date($order->delivered_at ?? $order->created_at)
            );

            // The modal's "Restock to inventory" tick: a defective unit
            // is refunded but never goes back on the shelf.
            $this->orders->restockReturnedLines($order, array_values(array_filter($lines, fn ($l) => $l['restock'])), $actor);

            $credit = 0.0;
            $exchange = null;
            if ($closedMonth) {
                // Step 2.1 (P0-5): Never retroactively mutate closed-month order totals/items;
                // post an open-period adjustment on pos_returns + pos_refund dated today instead.
                $refundable = round(min($value, (float) $order->advance), 2);
                if ($exchangeItems) {
                    [, , $exchangeTotal] = $this->priceCart((int) $order->business_id, $exchangeItems, $exchangeDiscount);
                    $credit = round(min($refundable, $exchangeTotal), 2);
                    if ($settleMethod !== null) {
                        $extra = round($exchangeTotal - $credit, 2);
                        $payments = $extra > 0 ? [['method' => $settleMethod, 'amount' => $extra]] : [];
                    }
                }
                $refund = round($refundable - $credit, 2);
            } else {
                foreach ($lines as $l) {
                    $l['item']->qty = (int) $l['item']->qty - $l['qty'];
                    $l['item']->save();
                }
                $order->subtotal = round(max(0.0, $subtotal - $gross), 2);
                $order->grand_total = round(max(0.0, $grand - $value), 2);
                $order->discount = round(max(0.0, (float) $order->subtotal - (float) $order->grand_total), 2);

                $refundable = round(max(0.0, (float) $order->advance - (float) $order->grand_total), 2);
                if ($exchangeItems) {
                    [, , $exchangeTotal] = $this->priceCart((int) $order->business_id, $exchangeItems, $exchangeDiscount);
                    $credit = round(min($refundable, $exchangeTotal), 2);
                    if ($settleMethod !== null) {
                        $extra = round($exchangeTotal - $credit, 2);
                        $payments = $extra > 0 ? [['method' => $settleMethod, 'amount' => $extra]] : [];
                    }
                }
                $refund = round($refundable - $credit, 2);
                $order->advance = round((float) $order->advance - $refundable, 2);
                $order->save();
            }

            $returnAttrs = [
                'business_id' => $order->business_id,
                'order_id' => $order->id,
                'type' => $exchangeItems ? 'exchange' : 'return',
                'returned_value' => $value,
                'refund_amount' => $refund,
                'credit_amount' => $credit,
                'reason' => $reason,
                'user_id' => $actor->id,
            ];
            if (\Illuminate\Support\Facades\Schema::hasColumn('pos_returns', 'closed_month_adjustment')) {
                $returnAttrs['closed_month_adjustment'] = $closedMonth;
            }
            $return = PosReturn::create($returnAttrs);

            $hasItemCostCols = \Illuminate\Support\Facades\Schema::hasColumn('pos_return_items', 'unit_cost');
            foreach ($lines as $l) {
                $itemAttrs = [
                    'order_item_id' => $l['item']->id,
                    'product_id' => $l['item']->product_id,
                    'variant_id' => $l['item']->variant_id,
                    'name' => $l['item']->name,
                    'variant_name' => $l['item']->variant_name,
                    'qty' => $l['qty'],
                    'unit_price' => $l['item']->price,
                ];
                if ($hasItemCostCols) {
                    $itemAttrs['unit_cost'] = $this->finance->itemUnitCost($l['item']);
                    $itemAttrs['restocked'] = (bool) $l['restock'];
                }
                $return->items()->create($itemAttrs);
            }
            if ($refund > 0) {
                $this->recordPayments($order, [['method' => $refundMethod, 'amount' => $refund, 'reference' => null]], $actor, 'refund', $return->id);
            }

            if (! $closedMonth && (int) $order->items()->sum('qty') === 0) {
                $this->orders->changeStatus($order, 'Returned', $actor, $reason ?: 'POS counter return');
            }

            if ($exchangeItems) {
                // After the restock, so exchanging for the same
                // product sees the unit back on the shelf.
                $exchange = $this->createSale(
                    (int) $order->business_id, $exchangeItems, $exchangeDiscount, $payments, $credit,
                    $order->customer_name, $order->customer_phone, $actor,
                    'POS exchange for '.$order->invoice_no
                );
                $return->exchange_order_id = $exchange->id;
                $return->save();
                PosPayment::where('order_id', $exchange->id)
                    ->where('method', self::CREDIT_METHOD)
                    ->update(['pos_return_id' => $return->id]);
            }
            $order->logActivity('return', ($exchange ? 'POS exchange' : 'POS return')
                .': goods ৳'.number_format($value, 2)
                .($credit > 0 ? ', credit ৳'.number_format($credit, 2) : '')
                .($refund > 0 ? ', refunded ৳'.number_format($refund, 2).' by '.$refundMethod : '')
                .($exchange ? ', new sale '.$exchange->invoice_no : ''), $actor);

            return $return->fresh(['items', 'order', 'exchangeOrder']);
        });
    }

    /** The sale shape every POS JSON/prop surface shares. */
    public static function saleArray(Order $order): array
    {
        $payments = \Illuminate\Support\Facades\Schema::hasTable('pos_payments')
            ? PosPayment::where('order_id', $order->id)->orderBy('id')->get()
            : collect();

        return [
            'id' => $order->id,
            'invoice' => $order->invoice_no,
            'status' => $order->status,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount,
            'total' => (float) $order->grand_total,
            'paid' => (float) $order->advance,
            'due' => self::due($order),
            'payment_method' => $order->payment_method,
            'items' => $order->items->filter(fn ($i) => (int) $i->qty > 0)->map(fn ($i) => [
                'order_item_id' => $i->id,
                'product_id' => $i->product_id,
                'variant_id' => $i->variant_id,
                'name' => $i->name,
                'variant_name' => $i->variant_name,
                'sku' => $i->sku,
                'qty' => (int) $i->qty,
                'price' => (float) $i->price,
            ])->values()->all(),
            // The return/exchange modal reads its lines from items_detail.
            'items_detail' => $order->items->filter(fn ($i) => (int) $i->qty > 0)->map(fn ($i) => [
                'order_item_id' => $i->id, 'product_id' => $i->product_id, 'variant_id' => $i->variant_id,
                'name' => $i->name, 'variant_name' => $i->variant_name, 'sku' => $i->sku,
                'qty' => (int) $i->qty, 'price' => (float) $i->price,
            ])->values()->all(),
            'payments' => $payments->map(fn ($p) => [
                'id' => $p->id, 'kind' => $p->kind, 'method' => $p->method,
                'amount' => (float) $p->amount, 'reference' => $p->reference,
                'at' => \App\Support\DhakaTime::fmt($p->created_at, 'd M Y, h:i A'),
            ])->all(),
        ];
    }
}
