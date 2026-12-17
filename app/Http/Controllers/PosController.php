<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientTokensException;
use App\Models\Order;
use App\Models\Product;
use App\Services\OrderService;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * POS - the shop counter (owner order 2026-12-08).
 *
 * One inventory and one ledger for online AND offline sales: a
 * counter sale is an ordinary order (source POS) created through the
 * same OrderService pipeline as every other order - the point is
 * spent once, stock is reserved then shipped by the normal status
 * flow, and the money lands in the same reports. The screen itself
 * is built for non-technical shop staff: big product cards, big
 * quantity buttons, one giant Complete Sale button, nothing else to
 * learn.
 */
class PosController extends Controller
{
    public const PAYMENT_METHODS = ['Cash', 'bKash', 'Nagad', 'Rocket', 'Bank', 'Card'];

    public function __construct(private readonly OrderService $orders) {}

    public function index(Request $request): Response
    {
        $biz = (int) ShopContext::id($request);

        $products = Product::where('business_id', $biz)
            ->where('is_active', true)
            ->orderBy('name')
            ->with(['variants' => fn ($q) => $q->orderBy('name')])
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'price' => $p->effectivePrice(),
                'image' => $p->imageUrl(),
                'available' => $p->available(),
                'variants' => $p->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'sku' => $v->sku,
                    'price' => $v->effectivePrice(),
                    'available' => $v->available(),
                ])->all(),
            ])->all();

        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());
        // Today's counter figures count sales that stand: a POS sale
        // later Returned or Cancelled is not today's takings.
        $today = Order::where('business_id', $biz)
            ->where('source', 'POS')
            ->whereNotIn('status', ['Returned', 'Cancelled'])
            ->whereBetween('created_at', [$dayStart, $dayEnd])
            ->orderByDesc('id');

        $recent = (clone $today)->limit(8)->get()->map(fn (Order $o) => [
            'id' => $o->id,
            'invoice' => $o->invoice_no,
            'total' => (float) $o->grand_total,
            'items' => (int) $o->items()->sum('qty'),
            'at' => DhakaTime::fmt($o->created_at, 'h:i A'),
        ])->all();

        $sale = null;
        if ($saleId = (int) $request->query('sale')) {
            $o = Order::where('business_id', $biz)->where('source', 'POS')->find($saleId);
            if ($o) {
                $sale = [
                    'id' => $o->id,
                    'invoice' => $o->invoice_no,
                    'total' => (float) $o->grand_total,
                    'items' => (int) $o->items()->sum('qty'),
                ];
            }
        }

        return Inertia::render('Pos/Index', [
            'products' => $products,
            'paymentMethods' => self::PAYMENT_METHODS,
            'today' => [
                'count' => (clone $today)->count(),
                'total' => (float) (clone $today)->sum('grand_total'),
            ],
            'recent' => $recent,
            'sale' => $sale,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $biz = (int) ShopContext::id($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['required', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:25'],
        ]);

        $items = collect($data['items'])->map(fn ($i) => [
            'product_id' => (int) $i['product_id'],
            'variant_id' => isset($i['variant_id']) ? (int) $i['variant_id'] : null,
            'qty' => (int) $i['qty'],
        ])->all();

        // The paid amount is recomputed server-side from live product
        // prices - the browser's arithmetic is never trusted.
        $subtotal = 0.0;
        foreach ($items as $i) {
            $product = Product::where('business_id', $biz)->find($i['product_id']);
            if (! $product) {
                return back()->with('error', __('One of the products is no longer available.'));
            }
            $variant = $i['variant_id'] ? $product->variants()->find($i['variant_id']) : null;
            $subtotal += ($variant ? $variant->effectivePrice() : $product->effectivePrice()) * $i['qty'];
        }
        $total = max(0.0, $subtotal - (float) ($data['discount'] ?? 0));

        try {
            $order = $this->orders->create($biz, [
                'customer_name' => trim((string) ($data['customer_name'] ?? '')) ?: 'Walk-in Customer',
                'customer_phone' => trim((string) ($data['customer_phone'] ?? '')),
                'customer_address' => null,
                'source' => 'POS',
                'status' => 'Processing',
                'items' => $items,
                'discount' => min(max(0.0, (float) ($data['discount'] ?? 0)), $subtotal),
                'delivery_charge' => 0,
                'advance' => $total,
                'payment_method' => $data['payment_method'],
            ], $request->user(), 'POS counter sale');
            // The goods leave with the customer and the money is in
            // the till: the sale completes through the same status
            // flow as a delivered online order (reservation -> shipped).
            $this->orders->changeStatus($order, 'Delivered', $request->user());
        } catch (InsufficientTokensException $e) {
            return back()->with('error', $e->getMessage());
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect('/pos?sale='.$order->id)->with('success', __('Sale completed'));
    }
}
