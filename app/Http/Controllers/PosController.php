<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientTokensException;
use App\Models\Customer;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\PosPayment;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\SmsLog;
use App\Services\AutomationService;
use App\Services\PhoneNormalizer;
use App\Services\PosService;
use App\Services\SettingsService;
use App\Services\SmsService;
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
        $brandNames = Schema::hasTable('product_brands')
            ? ProductBrand::where('business_id', $biz)->pluck('name', 'id')
            : collect();
        // Stock management switched off in Settings: OrderService sells
        // without a shelf check, so the tile must not sit disabled at 0.
        // The screen reads `true` as "in stock, quantity unknown".
        $stockOff = (bool) app(\App\Services\SettingsService::class)
            ->bizGet($biz, "inventory.{$biz}.stock_management_disabled", 'inventory.stock_management_disabled', false);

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
                'brand' => $p->brand_id ? ($brandNames[$p->brand_id] ?? null) : null,
                'aliases' => $p->aliases,
                'short_description' => $p->short_description ? mb_substr(strip_tags((string) $p->short_description), 0, 140) : null,
                'featured' => (bool) $p->featured,
                'price' => $p->effectivePrice(),
                'image' => $p->imageUrl(),
                'available' => $stockOff ? true : $p->available(),
                'variants' => $p->variants->map(fn ($v) => [
                    'id' => $v->id,
                    'name' => $v->name,
                    'sku' => $v->sku,
                    'price' => $v->effectivePrice(),
                    'available' => $stockOff ? true : $v->available(),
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

        $recent = (clone $today)->with('items')->limit(8)->get()->map(fn (Order $o) => [
            'id' => $o->id,
            'invoice' => $o->invoice_no,
            'total' => (float) $o->grand_total,
            'paid' => (float) $o->advance,
            'due' => PosService::due($o),
            'items' => (int) $o->items->sum('qty'),
            'at' => DhakaTime::fmt($o->created_at, 'h:i A'),
            // The recent row draws the method tag, and its Return &
            // Exchange button opens the modal on these very lines -
            // without items_detail the modal invented a fake line.
            'payment_method' => $o->payment_method,
            'status' => $o->status,
            'customer' => $o->customer_name,
            'phone' => $o->customer_phone,
            'items_detail' => PosService::saleArray($o)['items_detail'],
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
            'items.*.custom_price' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            // Old screens send one payment_method and pay in full;
            // new screens send payments[] (split, partial, or [] for
            // a full due with a phone number).
            // The redesign always sends payments[] AND a primary label,
            // which is 'Split' for two lines and 'Due' for none - the old
            // in: list refused every split and full-due sale it drew.
            'payment_method' => ['required_without:payments', 'nullable', 'string', 'in:'.implode(',', [...self::PAYMENT_METHODS, 'Split', 'Due'])],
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
                $discount = (float) ($data['discount'] ?? 0);

                // Direct selling price option alongside discount (owner rule 2026-12-29):
                // if the seller enters a target selling_price directly (e.g. 450 on a 500
                // product), translate it cleanly into discount (when <= subtotal) or
                // proportional item custom_price (when > subtotal).
                if (array_key_exists('selling_price', $data) && $data['selling_price'] !== null && $data['selling_price'] !== '') {
                    [$baseSubtotal] = $this->pos->priceCart($biz, $items, 0);
                    $target = max(0.0, round((float) $data['selling_price'], 2));
                    if ($target <= $baseSubtotal) {
                        $discount = round($baseSubtotal - $target, 2);
                    } else {
                        $discount = 0.0;
                        $totalQty = max(1, (int) collect($items)->sum('qty'));
                        if (count($items) === 1) {
                            $items[0]['custom_price'] = round($target / max(1, (int) $items[0]['qty']), 2);
                        } elseif ($baseSubtotal > 0) {
                            $ratio = $target / $baseSubtotal;
                            $running = 0.0;
                            $lastIdx = count($items) - 1;
                            foreach ($items as $idx => $it) {
                                $prod = Product::where('business_id', $biz)->find($it['product_id']);
                                $var = ! empty($it['variant_id']) && $prod ? $prod->variants()->find($it['variant_id']) : null;
                                $origUnit = array_key_exists('custom_price', $it) && $it['custom_price'] !== null
                                    ? (float) $it['custom_price']
                                    : ($var ? $var->effectivePrice() : ($prod ? $prod->effectivePrice() : 0.0));
                                $q = max(1, (int) $it['qty']);
                                if ($idx === $lastIdx) {
                                    $items[$idx]['custom_price'] = max(0.0, round(($target - $running) / $q, 2));
                                } else {
                                    $newUnit = round($origUnit * $ratio, 2);
                                    $items[$idx]['custom_price'] = $newUnit;
                                    $running += $newUnit * $q;
                                }
                            }
                        } else {
                            $items[0]['custom_price'] = round($target / $totalQty, 2);
                        }
                    }
                }

                if ($request->has('payments')) {
                    $lines = $data['payments'] ?? [];
                } else {
                    [, , $total] = $this->pos->priceCart($biz, $items, $discount);
                    $method = in_array($data['payment_method'] ?? '', self::PAYMENT_METHODS, true) ? $data['payment_method'] : 'Cash';
                    $lines = $total > 0 && ($data['payment_method'] ?? '') !== 'Due'
                        ? [['method' => $method, 'amount' => $total]] : [];
                }

                return $this->pos->createSale(
                    $biz, $items, $discount, $lines, 0,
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
        $raw = (string) $request->query('phone', '');
        $phone = PhoneNormalizer::normalize($raw);
        // The counter starts searching at 6 digits and draws a match
        // dropdown; only a full valid number used to answer, so the
        // dropdown never appeared while typing.
        if (! PhoneNormalizer::isValid($phone)) {
            $digits = preg_replace('/\D+/', '', $raw);
            if (str_starts_with($digits, '880')) {
                $digits = '0'.substr($digits, 3);
            }
            $matches = strlen($digits) >= 6
                ? Customer::where('business_id', $biz)->where('phone', 'like', "%{$digits}%")
                    ->orderBy('name')->limit(6)->get()
                : collect();

            return response()->json([
                'found' => $matches->isNotEmpty(), 'due_total' => 0, 'orders' => [],
                'customers' => $matches->map(fn ($c) => $this->customerCard($biz, $c))->all(),
            ]);
        }
        $customer = Customer::where('business_id', $biz)->where('phone', $phone)->first();
        $orders = Order::where('business_id', $biz)->where('source', 'POS')
            ->where('status', 'Delivered')->where('customer_phone', $phone)
            ->whereColumn('grand_total', '>', 'advance')
            ->orderByDesc('id')->get();

        return response()->json([
            'found' => (bool) $customer,
            'customer' => $customer ? $this->customerCard($biz, $customer) : null,
            'customers' => $customer ? [$this->customerCard($biz, $customer)] : [],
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

    /**
     * One customer as the counter card draws him: old due, order count,
     * spent and the history list. Counter sales only - an online COD
     * order's money is the courier's to collect, never a till due, and
     * "spent" is money actually collected (advance), not billed.
     */
    private function customerCard(int $biz, Customer $c): array
    {
        $sales = Order::where('business_id', $biz)->where('source', 'POS')
            ->where('customer_phone', $c->phone)->with('items')->orderByDesc('id')->get();
        $standing = $sales->where('status', 'Delivered');

        return [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'address' => $c->address,
            'previous_due' => round($standing->sum(fn ($o) => PosService::due($o)), 2),
            'total_orders' => $sales->count(),
            'total_spent' => round((float) $sales->sum('advance'), 2),
            'recent_orders' => $sales->take(5)->map(fn ($o) => [
                'id' => $o->id, 'invoice' => $o->invoice_no,
                'date' => DhakaTime::fmt($o->created_at, 'd M Y'),
                'total' => (float) $o->grand_total, 'due' => PosService::due($o),
                'items_summary' => $o->items->filter(fn ($i) => (int) $i->qty > 0)
                    ->map(fn ($i) => $i->name.($i->variant_name ? " ({$i->variant_name})" : '').' x'.(int) $i->qty)
                    ->implode(', '),
            ])->all(),
        ];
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

        $sale = PosService::saleArray($order);
        // PosIndex reads payload.order and hands it straight to the
        // return modal (customer / phone / items_detail); 'sale' alone
        // made every real receipt answer "Receipt not found".
        return response()->json(['found' => true, 'sale' => $sale, 'order' => [
            ...$sale, 'customer' => $order->customer_name, 'phone' => $order->customer_phone,
            'items' => (int) $order->items->sum('qty'),
        ]]);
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

    /** Send a single POS due reminder SMS using the shop's editable pos_due_reminder template. */
    public function sendDueSms(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $this->ownPos($request, $order);
        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $due = PosService::due($order);
        if ($due <= 0 || in_array($order->status, ['Returned', 'Cancelled'], true)) {
            return $this->failMsg($request, __('This POS order has no remaining due balance.'));
        }
        if (! PhoneNormalizer::isValid((string) $order->customer_phone)) {
            return $this->failMsg($request, __('No valid customer mobile number is saved on this order.'));
        }

        $biz = (int) $order->business_id;
        $body = $this->renderDueSmsBody($biz, $order, $data['message'] ?? null);
        $log = app(SmsService::class)->send($biz, $order->customer_phone, $body, [
            'type' => 'automation',
            'key' => 'pos_due_reminder',
            'label' => 'POS Due Reminder SMS',
            'ref' => $order->invoice_no,
        ], $order->customer_id);

        if ($log->status === 'sent') {
            $order->logActivity('sms', "POS Due Reminder SMS sent - \"{$body}\"", $request->user());

            return $request->wantsJson()
                ? response()->json(['ok' => true, 'invoice' => $order->invoice_no, 'status' => 'sent'])
                : back()->with('success', __('Due reminder SMS sent for :invoice', ['invoice' => $order->invoice_no]));
        }

        $reason = match ($log->status) {
            'skipped_dnd' => __('Customer is on the do-not-send list.'),
            'skipped_cap' => __('SMS frequency limit reached for this customer.'),
            default => $log->error ?: __('SMS could not be sent.'),
        };
        $order->logActivity('sms', "POS Due Reminder SMS not sent - {$reason}", $request->user());

        return $this->failMsg($request, $reason);
    }

    /** Bulk POS due reminder SMS for standing due orders (with 24-hour duplicate protection). */
    public function sendBulkDueSms(Request $request): RedirectResponse|JsonResponse
    {
        $biz = (int) ShopContext::id($request);
        $data = $request->validate([
            'ids' => ['sometimes', 'array', 'max:100'],
            'ids.*' => ['integer'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $query = Order::where('business_id', $biz)
            ->where('source', 'POS')
            ->where('status', 'Delivered')
            ->whereRaw('grand_total > advance')
            ->orderByDesc('id');

        if (! empty($data['ids'])) {
            $query->whereIn('id', $data['ids']);
        }

        $orders = $query->limit(100)->get();
        if ($orders->isEmpty()) {
            return $this->failMsg($request, __('No due POS orders found to remind.'));
        }

        $recentRefs = SmsLog::where('business_id', $biz)
            ->where('source_key', 'pos_due_reminder')
            ->where('status', 'sent')
            ->where('created_at', '>=', now()->subHours(24))
            ->pluck('ref')
            ->filter()
            ->all();
        $recentLookup = array_flip($recentRefs);

        $sms = app(SmsService::class);
        $sent = 0;
        $skippedRecent = 0;
        $skippedPhone = 0;
        $failed = 0;

        foreach ($orders as $order) {
            if (PosService::due($order) <= 0) {
                continue;
            }
            if (isset($recentLookup[$order->invoice_no])) {
                $skippedRecent++;
                continue;
            }
            if (! PhoneNormalizer::isValid((string) $order->customer_phone)) {
                $skippedPhone++;
                continue;
            }

            $body = $this->renderDueSmsBody($biz, $order, $data['message'] ?? null);
            $log = $sms->send($biz, $order->customer_phone, $body, [
                'type' => 'automation',
                'key' => 'pos_due_reminder',
                'label' => 'POS Due Reminder SMS',
                'ref' => $order->invoice_no,
            ], $order->customer_id);

            if ($log->status === 'sent') {
                $sent++;
                $recentLookup[$order->invoice_no] = true;
                $order->logActivity('sms', "POS Due Reminder SMS sent (bulk) - \"{$body}\"", $request->user());
            } else {
                $failed++;
            }
        }

        $summary = [
            'sent' => $sent,
            'skipped_recent' => $skippedRecent,
            'skipped_phone' => $skippedPhone,
            'failed' => $failed,
        ];

        if ($request->wantsJson()) {
            return response()->json(['ok' => $sent > 0, ...$summary]);
        }

        if ($sent === 0) {
            $msg = $skippedRecent > 0
                ? __('All due customers were already reminded within the last 24 hours.')
                : __('No due reminder SMS could be sent. Check customer phone numbers and SMS balance.');

            return back()->with('error', $msg);
        }

        $parts = [__(':count due reminder SMS sent', ['count' => $sent])];
        if ($skippedRecent > 0) {
            $parts[] = __(':count already reminded in 24h', ['count' => $skippedRecent]);
        }
        if ($skippedPhone > 0) {
            $parts[] = __(':count missing phone', ['count' => $skippedPhone]);
        }
        if ($failed > 0) {
            $parts[] = __(':count failed', ['count' => $failed]);
        }

        return back()->with('success', implode(' · ', $parts));
    }

    private function renderDueSmsBody(int $biz, Order $order, ?string $customMessage = null): string
    {
        $template = trim((string) ($customMessage ?? ''));
        if ($template === '') {
            $saved = MessageTemplate::where('business_id', $biz)->where('key', 'pos_due_reminder')->value('body');
            $template = trim((string) $saved) !== ''
                ? (string) $saved
                : AutomationService::DEFAULT_BODIES['pos_due_reminder'];
        }
        $settings = app(SettingsService::class);
        $contact = $settings->shopContact($biz, 'mobile');
        $due = PosService::due($order);

        return strtr($template, [
            '{name}' => $order->customer_name ?: 'Customer',
            '{invoice}' => $order->invoice_no,
            '{due}' => number_format($due, 0),
            '{paid}' => number_format((float) $order->advance, 0),
            '{total}' => number_format((float) $order->grand_total, 0),
            '{amount}' => number_format($due, 0),
            '{shop}' => $settings->shopName($biz) ?: 'Scalenow Bd',
            '{phone}' => $contact,
            '{number}' => $contact,
        ]);
    }

    private function failMsg(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->wantsJson()
            ? response()->json(['ok' => false, 'message' => $message], 422)
            : back()->with('error', $message);
    }

    public function returnSale(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $this->ownPos($request, $order);
        // The redesign modal speaks its own shape (return_items by
        // product/variant, settlement_method, its own money totals).
        // Translate it onto the existing service here: lines are matched
        // to THIS sale's rows, and every taka is recalculated server-side
        // - the client's settlement_amount is never read.
        $design = $request->has('return_items');
        $settleMethod = null;
        if ($design) {
            $d = $request->validate([
                'return_items' => ['required', 'array', 'min:1', 'max:100'],
                'return_items.*.product_id' => ['nullable', 'integer'],
                'return_items.*.variant_id' => ['nullable', 'integer'],
                'return_items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
                'return_items.*.restock' => ['nullable', 'boolean'],
                'exchange_items' => ['sometimes', 'array', 'max:100'],
                'exchange_items.*.product_id' => ['required', 'integer'],
                'exchange_items.*.variant_id' => ['nullable', 'integer'],
                'exchange_items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
                'mode' => ['nullable', 'string', 'in:return,exchange'],
                'reason' => ['nullable', 'string', 'max:160'],
                'note' => ['nullable', 'string', 'max:160'],
                'settlement_method' => ['nullable', 'string', 'in:'.implode(',', self::PAYMENT_METHODS)],
            ]);
            $sold = $order->items()->get();
            $items = [];
            foreach ($d['return_items'] as $l) {
                $row = $sold->first(fn ($i) => (int) $i->qty > 0
                    && (int) $i->product_id === (int) ($l['product_id'] ?? 0)
                    && (int) ($i->variant_id ?? 0) === (int) ($l['variant_id'] ?? 0));
                if (! $row) {
                    return $this->fail($request, ValidationException::withMessages(
                        ['items' => __('A return line does not match this sale.')]));
                }
                $items[] = ['order_item_id' => $row->id, 'qty' => (int) $l['qty'],
                    'restock' => ($l['restock'] ?? true) !== false];
            }
            $settleMethod = $d['settlement_method'] ?? 'Cash';
            $reason = trim(($d['reason'] ?? '').(! empty($d['note']) ? ' - '.$d['note'] : ''));
            $data = [
                'items' => $items,
                'reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null,
                'refund_method' => $settleMethod,
                'exchange_items' => ($d['mode'] ?? 'return') === 'exchange' ? ($d['exchange_items'] ?? []) : [],
                'exchange_discount' => 0,
                'payments' => [],
            ];
        } else {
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
            'items.*.restock' => ['nullable', 'boolean'],
        ]);
        }

        try {
            $return = $this->pos->returnOrExchange(
                $order, $data['items'], $data['reason'] ?? null,
                $data['refund_method'] ?? 'Cash',
                $this->cartItems($data['exchange_items'] ?? []),
                (float) ($data['exchange_discount'] ?? 0),
                $data['payments'] ?? [], $request->user(), $settleMethod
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

        $done = $return->type === 'exchange' ? __('Exchange completed') : __('Return completed');
        // The modal keeps the seller on the page he opened it from
        // (preserveScroll + its own notice); the old screen lands on
        // the sale banner with the new receipt.
        return $design ? back()->with('success', $done)
            : redirect('/pos?sale='.($return->exchange_order_id ?: $order->id))->with('success', $done);
    }

    private function cartItems(array $items): array
    {
        return collect($items)->map(function ($i) {
            $row = [
                'product_id' => (int) $i['product_id'],
                'variant_id' => isset($i['variant_id']) ? (int) $i['variant_id'] : null,
                'qty' => (int) $i['qty'],
            ];
            if (array_key_exists('custom_price', $i) && $i['custom_price'] !== null && $i['custom_price'] !== '' && is_numeric($i['custom_price'])) {
                $row['custom_price'] = max(0.0, round((float) $i['custom_price'], 2));
            }

            return $row;
        })->all();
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
