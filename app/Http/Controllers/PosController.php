<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientTokensException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PosPayment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\PhoneNormalizer;
use App\Services\PosService;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * POS - the shop counter (owner order 2026-12-08; split payment,
 * due and return/exchange 2026-12-19).
 *
 * One inventory and one ledger for online AND offline sales: a
 * counter sale is an ordinary order (source POS) created through the
 * same OrderService pipeline as every other order - the point is
 * spent once, stock is reserved then shipped by the normal status
 * flow, and the money lands in the same reports. The order row is
 * the money truth (grand_total, advance = collected, due = the
 * rest); pos_payments is only the method detail behind advance.
 * Seller panel only - admin has no POS of its own.
 */
class PosController extends Controller
{
    public const PAYMENT_METHODS = PosService::METHODS;

    public function __construct(private readonly PosService $pos) {}


    /** The counter catalogue, one shape for POS and POS Orders (exchange). */
    public static function catalogueFor(int $biz): array
    {
        $categoryNames = ProductCategory::where('business_id', $biz)->pluck('name', 'id');

        return Product::where('business_id', $biz)
            ->where('is_active', true)
            ->orderBy('name')
            ->with(['variants' => fn ($q) => $q->orderBy('name')])
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'category_id' => $p->category_id ? (int) $p->category_id : null,
                'category' => $p->category_id ? ($categoryNames[$p->category_id] ?? null) : null,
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
    }

    public function index(Request $request): Response
    {
        $biz = (int) ShopContext::id($request);

        $categories = ProductCategory::where('business_id', $biz)->orderBy('name')->get();
        $products = self::catalogueFor($biz);

        $counts = collect($products)->countBy('category_id');

        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());
        // Today's counter figures count sales that stand: a POS sale
        // later Returned or Cancelled is not today's takings. A
        // partial return has already come off grand_total/advance.
        $today = Order::where('business_id', $biz)
            ->where('source', 'POS')
            ->whereNotIn('status', ['Returned', 'Cancelled'])
            ->whereBetween('created_at', [$dayStart, $dayEnd])
            ->orderByDesc('id');

        $recent = (clone $today)->limit(8)->get()->map(fn (Order $o) => [
            'id' => $o->id,
            'invoice' => $o->invoice_no,
            'total' => (float) $o->grand_total,
            'paid' => (float) $o->advance,
            'due' => PosService::due($o),
            'items' => (int) $o->items()->sum('qty'),
            'at' => DhakaTime::fmt($o->created_at, 'h:i A'),
        ])->all();

        // Money that moved through the till today, by method: fresh
        // payments and due collections in, refunds out. Exchange
        // credit is not till money and stays out.
        $byMethod = [];
        if (Schema::hasTable('pos_payments')) {
            $byMethod = PosPayment::where('business_id', $biz)
                ->where('method', '!=', PosService::CREDIT_METHOD)
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->get()
                ->groupBy('method')
                ->map(fn ($rows) => round($rows->sum(fn ($p) => $p->kind === 'refund' ? -(float) $p->amount : (float) $p->amount), 2))
                ->all();
        }

        $sale = null;
        if ($saleId = (int) $request->query('sale')) {
            $o = Order::where('business_id', $biz)->where('source', 'POS')->with('items')->find($saleId);
            if ($o) {
                // items stays the unit COUNT the live screen reads;
                // the lines themselves ride as line_items.
                $sale = PosService::saleArray($o);
                $sale['line_items'] = $sale['items'];
                $sale['items'] = (int) $o->items->sum('qty');
            }
        }

        return Inertia::render('Pos/Index', [
            'products' => $products,
            'categories' => $categories->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => $c->parent_id ? (int) $c->parent_id : null,
                'product_count' => (int) ($counts[$c->id] ?? 0),
            ])->all(),
            'paymentMethods' => self::PAYMENT_METHODS,
            'today' => [
                'count' => (clone $today)->count(),
                'total' => (float) (clone $today)->sum('grand_total'),
                'paid' => (float) (clone $today)->sum('advance'),
                'due' => round((float) (clone $today)->sum('grand_total') - (float) (clone $today)->sum('advance'), 2),
                'by_method' => $byMethod,
            ],
            'recent' => $recent,
            'sale' => $sale,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $biz = (int) ShopContext::id($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            // Old screens send one payment_method and pay in full;
            // new screens send payments[] (split, partial, or [] for
            // a full due with a phone number).
            'payment_method' => ['required_without:payments', 'nullable', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'payments' => ['sometimes', 'array', 'max:10'],
            'payments.*.method' => ['required', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_phone' => ['nullable', 'string', 'max:25'],
        ]);

        $items = $this->cartItems($data['items']);

        try {
            $order = DB::transaction(function () use ($request, $biz, $data, $items) {
                if ($request->has('payments')) {
                    $lines = $data['payments'] ?? [];
                } else {
                    [, , $total] = $this->pos->priceCart($biz, $items, (float) ($data['discount'] ?? 0));
                    $lines = $total > 0 ? [['method' => $data['payment_method'], 'amount' => $total]] : [];
                }

                return $this->pos->createSale(
                    $biz, $items, (float) ($data['discount'] ?? 0), $lines, 0,
                    $data['customer_name'] ?? null, $data['customer_phone'] ?? null, $request->user()
                );
            });
        } catch (InsufficientTokensException|ValidationException $e) {
            return $this->fail($request, $e);
        }

        if ($request->wantsJson()) {
            return response()->json(['sale' => PosService::saleArray($order)], 201);
        }

        return redirect('/pos?sale='.$order->id)->with('success', __('Sale completed'));
    }

    /**
     * Old due by mobile number. POS Delivered sales only: an online
     * COD order's money is collected by the courier, not sitting as
     * advance, so counting it here would invent a due.
     */
    public function customer(Request $request): JsonResponse
    {
        $biz = (int) ShopContext::id($request);
        $phone = PhoneNormalizer::normalize((string) $request->query('phone', ''));
        if (! PhoneNormalizer::isValid($phone)) {
            return response()->json(['found' => false, 'due_total' => 0, 'orders' => []]);
        }
        $customer = Customer::where('business_id', $biz)->where('phone', $phone)->first();
        $orders = Order::where('business_id', $biz)->where('source', 'POS')
            ->where('status', 'Delivered')->where('customer_phone', $phone)
            ->whereColumn('grand_total', '>', 'advance')
            ->orderByDesc('id')->get();

        return response()->json([
            'found' => (bool) $customer,
            'customer' => $customer ? [
                'id' => $customer->id, 'name' => $customer->name,
                'phone' => $customer->phone, 'address' => $customer->address,
            ] : null,
            'due_total' => round($orders->sum(fn ($o) => PosService::due($o)), 2),
            'orders' => $orders->map(fn ($o) => [
                'id' => $o->id, 'invoice' => $o->invoice_no,
                'total' => (float) $o->grand_total, 'paid' => (float) $o->advance,
                'due' => PosService::due($o),
                'at' => DhakaTime::fmt($o->created_at, 'd M Y'),
            ])->all(),
            'previous_pos_orders' => Order::where('business_id', $biz)->where('source', 'POS')
                ->where('customer_phone', $phone)->count(),
        ]);
    }

    /** Find a counter sale for return/exchange, by invoice or id. */
    public function lookup(Request $request): JsonResponse
    {
        $biz = (int) ShopContext::id($request);
        $term = trim((string) $request->query('invoice', $request->query('q', '')));
        $order = Order::where('business_id', $biz)->where('source', 'POS')->with('items')
            ->where(fn ($q) => $q->where('invoice_no', $term)
                ->when(ctype_digit($term), fn ($w) => $w->orWhere('id', (int) $term)))
            ->first();
        if (! $order) {
            return response()->json(['found' => false], 404);
        }

        return response()->json(['found' => true, 'sale' => PosService::saleArray($order)]);
    }

    public function collectDue(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $this->ownPos($request, $order);
        $data = $request->validate([
            'payments' => ['sometimes', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'method' => ['required_without:payments', 'nullable', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'amount' => ['required_without:payments', 'nullable', 'numeric', 'min:0.01'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);
        $lines = $data['payments'] ?? [['method' => $data['method'], 'amount' => $data['amount'], 'reference' => $data['reference'] ?? null]];

        try {
            $order = $this->pos->collectDue($order, $lines, $request->user());
        } catch (ValidationException $e) {
            return $this->fail($request, $e);
        }

        return $request->wantsJson()
            ? response()->json(['sale' => PosService::saleArray($order)])
            : back()->with('success', __('Due payment taken'));
    }

    public function returnSale(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $this->ownPos($request, $order);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:255'],
            'refund_method' => ['nullable', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'exchange_items' => ['sometimes', 'array'],
            'exchange_items.*.product_id' => ['required', 'integer'],
            'exchange_items.*.variant_id' => ['nullable', 'integer'],
            'exchange_items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'exchange_discount' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['sometimes', 'array', 'max:10'],
            'payments.*.method' => ['required', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $return = $this->pos->returnOrExchange(
                $order, $data['items'], $data['reason'] ?? null,
                $data['refund_method'] ?? 'Cash',
                $this->cartItems($data['exchange_items'] ?? []),
                (float) ($data['exchange_discount'] ?? 0),
                $data['payments'] ?? [], $request->user()
            );
        } catch (InsufficientTokensException|ValidationException $e) {
            return $this->fail($request, $e);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'return' => [
                    'id' => $return->id, 'type' => $return->type,
                    'returned_value' => (float) $return->returned_value,
                    'refund_amount' => (float) $return->refund_amount,
                    'credit_amount' => (float) $return->credit_amount,
                    'items' => $return->items->map(fn ($i) => [
                        'order_item_id' => $i->order_item_id, 'name' => $i->name,
                        'variant_name' => $i->variant_name, 'qty' => (int) $i->qty,
                        'unit_price' => (float) $i->unit_price,
                    ])->all(),
                ],
                'sale' => PosService::saleArray($return->order->load('items')),
                'exchange_sale' => $return->exchangeOrder
                    ? PosService::saleArray($return->exchangeOrder->load('items')) : null,
            ], 201);
        }

        return redirect('/pos?sale='.($return->exchange_order_id ?: $order->id))
            ->with('success', $return->type === 'exchange' ? __('Exchange completed') : __('Return completed'));
    }

    private function cartItems(array $items): array
    {
        return collect($items)->map(fn ($i) => [
            'product_id' => (int) $i['product_id'],
            'variant_id' => isset($i['variant_id']) ? (int) $i['variant_id'] : null,
            'qty' => (int) $i['qty'],
        ])->all();
    }

    private function ownPos(Request $request, Order $order): void
    {
        abort_unless((int) $order->business_id === (int) ShopContext::id($request) && $order->source === 'POS', 404);
    }

    private function fail(Request $request, InsufficientTokensException|ValidationException $e): RedirectResponse|JsonResponse
    {
        $message = $e instanceof ValidationException
            ? collect($e->errors())->flatten()->first()
            : $e->getMessage();

        return $request->wantsJson()
            ? response()->json(['message' => $message, 'errors' => $e instanceof ValidationException ? $e->errors() : []], 422)
            : back()->with('error', $message);
    }
}
