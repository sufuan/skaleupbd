<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use App\Models\CallLog;
use App\Models\DeletionLog;
use App\Models\MessageTemplate;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Models\OrderItem;
use App\Models\OrderSource;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Support\CsvSafe;
use App\Support\DhakaTime;
use App\Services\SettingsService;
use App\Services\SuccessRateService;
use App\Services\SuggestCourierService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SettingsService $settings,
        private readonly SuccessRateService $fraud,
        private readonly SuggestCourierService $suggester,
    ) {}

    private function businessId(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function own(Request $request, Order $order): Order
    {
        abort_unless($order->business_id === $this->businessId($request), 404);

        return $order;
    }

    /**
     * The redesign source selects send the LABEL ("Facebook"), while
     * orders store the code ("FB") and every count/filter/report keys
     * on the code. Resolve a label (or a code, any case) inside this
     * shop back to its code; an unknown value is kept verbatim so a
     * custom source the shop has not seeded still round-trips.
     */
    private function sourceCode(int $biz, ?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $row = OrderSource::where('business_id', $biz)
            ->where(fn ($q) => $q->whereRaw('LOWER(code) = ?', [mb_strtolower($value)])
                ->orWhereRaw('LOWER(label) = ?', [mb_strtolower($value)]))
            ->first();

        return $row?->code ?? $value;
    }

    /** A Dhaka calendar date from a query string, or null when it is not one. */
    private function dhakaDate(mixed $value, bool $end = false): ?\Carbon\Carbon
    {
        $value = trim((string) $value);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            $d = \Carbon\Carbon::createFromFormat('Y-m-d', $value, 'Asia/Dhaka');
        } catch (\Throwable) {
            return null;
        }
        // createFromFormat rolls 2026-02-31 into March; that is not a date the seller typed.
        if (! $d || $d->format('Y-m-d') !== $value) {
            return null;
        }

        return ($end ? $d->endOfDay() : $d->startOfDay())->utc();
    }

    /**
     * The product picker list, ONE shape for every order screen
     * (Hunt Z4-M2): the New Order form and the order-detail Add
     * Product picker used to compute stock differently - the detail
     * picker read the parent pool, so a variant product showed
     * "Stock: 0" there while New Order showed the sellable sum.
     * Here, a variant product's stock is the sum of its variants'
     * available pools (Y3-F2); anything else is Product::available().
     */
    private function catalogue(int $biz): array
    {
        return Product::where('business_id', $biz)->where('is_active', true)->orderBy('name')
            ->get()->map(function ($p) {
                // Variant picker (K-H2): the form lets the seller pick
                // which variant leaves; the line stores the variant id
                // + name and stock moves on the variant's own pool.
                $variants = $p->activeVariants()->map(fn ($v) => ['id' => $v->id, 'name' => $v->name,
                    'price' => (float) $v->effectivePrice(), 'stock' => $v->available()])->all();

                return ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku,
                    'price' => (float) $p->price, 'image' => $p->imageUrl(),
                    'stock' => $variants !== [] ? collect($variants)->sum('stock') : $p->available(),
                    'variants' => $variants];
            })->all();
    }

    private function row(Order $o, ?array $liveFraud = null, ?array $sourceLabels = null, ?array $fraudCounts = null, ?array $callState = null, ?string $noteText = null, ?string $wooRawStatus = null, ?string $wooOrderId = null): array
    {
        $fraud = $liveFraud ?? ['rate' => $o->fraud_rate, 'verdict' => $o->fraud_verdict, 'note' => $o->fraud_note];
        // The Success cell prints "delivered / orders" for the phone — the
        // stored snapshot never carried those counts, so every row used to
        // render 0/0. The list passes one grouped count per page; the
        // detail page's live check already includes them.
        if ($fraudCounts !== null) {
            $fraud['orders'] = $fraudCounts['orders'];
            $fraud['delivered'] = $fraudCounts['delivered'];
            // Orders that never went through a check (Woo imports) carry
            // no snapshot, so the list said "Not checked" forever even
            // when this shop's own history gives a rate - the detail
            // page showed 100% while the list showed "-". Derive the
            // own-history rate from the grouped counts, same rules as
            // SuccessRateService.
            if (($fraud['rate'] ?? null) === null) {
                $outcomes = $fraudCounts['delivered'] + ($fraudCounts['returned'] ?? 0);
                if ($outcomes > 0) {
                    $fraud['rate'] = (int) round($fraudCounts['delivered'] / $outcomes * 100);
                    $fraud['verdict'] = $fraud['rate'] >= 60 ? 'safe' : ($outcomes < 3 ? 'low_sample' : 'risky');
                }
            }
        }
        $sourceLabel = $sourceLabels[$o->source] ?? $o->source;
        return [
            'id' => $o->id,
            'invoice' => $o->invoice_no,
            'created' => DhakaTime::fmt($o->created_at, 'd M Y'),
            'created_time' => DhakaTime::fmt($o->created_at, 'h:i A'),
            'name' => $o->customer_name,
            'phone' => $o->customer_phone,
            'address' => $o->customer_address,
            // Y3-F3: the sold variant is part of the item's name everywhere
            // the item is shown (order page, invoice, lists) - the same
            // "Product (Variant)" label the stock messages use. Without it
            // the person packing the parcel cannot tell Red from Blue.
            'items' => $o->items->map(fn ($i) => ['id' => $i->id, 'name' => $i->variant_name ? "{$i->name} ({$i->variant_name})" : $i->name,
                'variant_name' => $i->variant_name, 'sku' => $i->sku, 'qty' => $i->qty, 'price' => (float) $i->price,
                'image' => $i->relationLoaded('product') ? $i->product?->imageUrl() : null,
                // Stock is detail-page data (the live-fraud call marks a
                // detail render); the list never pays for pool math.
                'stock' => $liveFraud !== null && $i->relationLoaded('product') && $i->product ? $i->product->available() : null])->values(),
            'items_text' => $o->items->map(fn ($i) => ($i->variant_name ? "{$i->name} ({$i->variant_name})" : $i->name).($i->qty > 1 ? " ×{$i->qty}" : ''))->implode(', '),
            'total' => (float) $o->grand_total,
            'fraud' => $fraud,
            'tags' => $o->tags ?? [],
            'site' => $o->site,
            'site_label' => $o->site ?: $sourceLabel,
            'source' => $o->source,
            'source_label' => $sourceLabel,
            'status' => $o->status,
            // WooCommerce origin identity + status mark: external_orders row
            // is the canonical source of truth for whether an order came from
            // WooCommerce (even when source is 'WEB' and raw status matches our
            // status, e.g. cancelled -> Cancelled or pending -> Pending).
            'is_woo' => $wooOrderId !== null && trim($wooOrderId) !== '',
            'woo_order_id' => ($wooOrderId !== null && trim($wooOrderId) !== '') ? trim($wooOrderId) : null,
            'woo_status' => ($badge = \App\Services\Integrations\WooStatusMappingService::originBadge($wooRawStatus, $o->status)) ? $badge['slug'] : null,
            'woo_status_label' => $badge['label'] ?? null,
            // The list's Status/Courier columns: where the order stands
            // right now (sub-status, booking state, courier + tracking).
            'processing_status' => $o->processing_status,
            'booking_status' => $o->booking_status,
            'tracking_id' => $o->tracking_id,
            // Courier name for the status sub-label: the booked method,
            // else the delivery method written on the order (Woo-shipped
            // orders carry "Paperfly - Outside Dhaka" with no method id).
            'courier_name' => ($o->relationLoaded('courierMethod') ? $o->courierMethod?->name : null)
                ?: (filled($o->delivery_method) ? trim(explode(' - ', (string) $o->delivery_method)[0]) : null),
            'advance' => (float) $o->advance,
            'cod' => $o->codAmount(),
            'delivery_method' => $o->delivery_method,
            'zone' => \App\Models\CourierMethod::isInsideDhaka($o->effectiveDistrict()) ? 'Inside Dhaka' : 'Outside Dhaka',
            'auto_call' => $o->auto_call_status,
            'pbx_calls' => (int) ($o->pbx_calls_count ?? 0),
            // Call Center cell state (M8): how many PBX calls this order
            // has, how many were missed, and whether the customer is
            // still waiting for a call back after the latest attempt.
            'call_state' => $callState ?? ['calls' => (int) ($o->pbx_calls_count ?? 0), 'missed' => 0, 'last_outcome' => null, 'pending_callback' => false],
            // The Note column: the newest staff note when one exists,
            // else the note the order itself carries.
            'note' => $noteText ?? $o->shipping_note ?? $o->delivery_note,
            'updated_ago' => $o->updated_at?->diffForHumans(),
            'processed_by' => $o->processor?->name,
            'is_preorder' => (bool) $o->is_preorder,
            'preorder_reason' => $o->preorder_reason,
            'notify_date' => $o->notify_date ? (string) $o->notify_date->toDateString() : null,
            // The detail page toggle reads this; without it the saved
            // value never came back and reload always showed off.
            'cross_sale' => (bool) $o->cross_sale,
            'archived' => $o->archived_at !== null,
            // The redesign action helper asks the server; without these
            // it guessed (Archive on every status, no delete for an
            // unbooked Processing order the backend does allow).
            'can_archive' => $o->archived_at === null && $o->status === 'Delivered',
            'can_delete' => $o->archived_at === null
                && in_array($o->status, ['Pending', 'Incomplete', 'Processing', 'Cancelled'], true)
                && ! in_array($o->booking_status, ['booked', 'sending', 'queued'], true),
        ];
    }

    public function index(Request $request): Response
    {
        $biz = $this->businessId($request);
        $status = $request->query('status', 'All');
        $search = trim((string) $request->query('search', ''));
        $perPage = in_array((int) $request->query('per_page', 20), [20, 50, 100], true) ? (int) $request->query('per_page', 20) : 20;

        // POS counter sales live on their own page (/orders/pos)
        // with their own accounts (seller feedback via Tamim,
        // 2026-12-10) - this list and its counts cover the rest.
        $base = Order::where('business_id', $biz)
            ->where(fn ($q) => $q->where('source', '!=', 'POS')->orWhereNull('source'));
        // Archive (owner 2026-12-17): archived Delivered orders leave
        // the default list and its counts; the Archived tab is their
        // home. Visibility only - no money/report query reads this.
        $hasArchive = \Illuminate\Support\Facades\Schema::hasColumn('orders', 'archived_at');
        $live = $hasArchive ? (clone $base)->whereNull('archived_at') : clone $base;
        $statusCounts = (clone $live)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');
        $counts = ['All' => (int) $statusCounts->sum()];
        foreach (array_merge(Order::STATUSES, Order::EXTRA_STATUSES) as $s) {
            $counts[$s] = (int) ($statusCounts[$s] ?? 0);
        }
        $counts['Archived'] = $hasArchive ? (clone $base)->whereNotNull('archived_at')->count() : 0;

        $query = (clone $base)->with(['items', 'items.product', 'processor', 'courierMethod'])->latest();
        if ($hasArchive) {
            $status === 'Archived'
                ? $query->whereNotNull('archived_at')
                : $query->whereNull('archived_at');
        }
        $this->applyListFilters($query, $request, $status, $search);
        $page = $query->paginate($perPage)->withQueryString();

        // The list must never block on live courier APIs: rows render the
        // fraud snapshot stored on each order (refreshed at intake, on the
        // detail page and at approve). A live network check per phone made
        // this page time out whenever a courier API answered slowly.
        $callCounts = CallLog::where('business_id', $biz)
            ->whereIn('order_id', collect($page->items())->pluck('id'))
            ->selectRaw('order_id, count(*) as c')->groupBy('order_id')->pluck('c', 'order_id');
        foreach ($page->items() as $o) {
            $o->pbx_calls_count = (int) ($callCounts[$o->id] ?? 0);
        }

        // One grouped query for the whole page: each phone's order history
        // (the Success cell's delivered/total), mirroring SuccessRateService.
        $pagePhones = collect($page->items())->pluck('customer_phone')->filter()->unique()->values();
        $fraudCounts = [];
        if ($pagePhones->isNotEmpty()) {
            $fc = Order::where('business_id', $biz)->whereIn('customer_phone', $pagePhones)
                ->selectRaw("customer_phone, count(*) as total, sum(case when status = 'Delivered' then 1 else 0 end) as delivered, sum(case when status = 'Returned' then 1 else 0 end) as returned")
                ->groupBy('customer_phone')->get();
            foreach ($fc as $r) {
                $fraudCounts[$r->customer_phone] = ['orders' => (int) $r->total, 'delivered' => (int) $r->delivered, 'returned' => (int) $r->returned];
            }
        }
        $sourceLabels = OrderSource::where('business_id', $biz)->pluck('label', 'code')->all();
        // Raw WooCommerce external order ID + status per order on this page
        // (one grouped query, Woo orders only). Presence of an external_orders
        // row identifies a Woo order regardless of source ('WEB') or status.
        $wooExternalRows = \Illuminate\Support\Facades\DB::table('external_orders')
            ->whereIn('order_id', collect($page->items())->pluck('id')->all())
            ->get(['order_id', 'external_order_id', 'last_seen_status'])
            ->keyBy('order_id');

        // Call Center: per-order PBX call state for the PBX Calls cell,
        // plus each order's newest staff note for the Note column - one
        // grouped query each for the whole page.
        $pageIds = collect($page->items())->pluck('id')->all();
        $callStates = CallCenterController::orderCallStates($biz, $pageIds);
        $noteTexts = OrderActivity::whereIn('order_id', $pageIds)->where('kind', 'note')
            ->latest('created_at')->get(['order_id', 'text'])
            ->groupBy('order_id')->map(fn ($g) => $g->first()->text);

        // The Send to Courier button under the status dropdown (owner
        // order 2026-12-10) opens the same modal as Ready to Ship, so
        // Processing rows carry their suggested courier and the page
        // carries the shop's courier list.
        $activeMethods = \App\Models\CourierMethod::activeFor($biz);
        $rows = collect($page->items())->map(function ($o) use ($sourceLabels, $fraudCounts, $callStates, $noteTexts, $activeMethods, $wooExternalRows) {
            $wooExt = $wooExternalRows->get($o->id);
            $row = $this->row(
                $o,
                null,
                $sourceLabels,
                $fraudCounts[$o->customer_phone] ?? ['orders' => 0, 'delivered' => 0],
                $callStates[$o->id] ?? null,
                $noteTexts[$o->id] ?? null,
                $wooExt?->last_seen_status !== null ? (string) $wooExt->last_seen_status : null,
                $wooExt?->external_order_id !== null ? (string) $wooExt->external_order_id : null,
            );
            if (in_array($o->status, ['Processing', 'Ready to Ship'], true)) {
                $suggestion = $this->suggester->suggest($o, $activeMethods) ?? ['method' => null, 'reason' => null];
                $row['suggested_method_id'] = $suggestion['method']->id ?? null;
                $row['suggested_reason'] = $suggestion['reason'] ?? null;
            }

            return $row;
        });

        return Inertia::render('Orders/Index', [
            'orders' => $page->items(),
            'rows' => $rows,
            'courierMethods' => \App\Models\CourierMethod::optionsFor($biz),
            'unconnectedCouriers' => \App\Models\CourierMethod::unconnectedImplemented($biz),
            'pbx' => [
                'configured' => CallCenterController::pbxConfigured($this->settings, $biz),
                'has_pack' => $request->user()->isPlatformAdmin()
                    || app(\App\Services\PlanFeatureService::class)->businessHas($biz, 'call_center'),
            ],
            'counts' => $counts,
            'filters' => ['status' => $status, 'search' => $search, 'per_page' => $perPage,
                'call' => (string) $request->query('call', ''),
                'from' => $request->query('from', ''), 'to' => $request->query('to', ''),
                'source' => $request->query('source', ''), 'processed_by' => $request->query('processed_by', ''),
                'product_code' => $request->query('product_code', ''), 'tag' => $request->query('tag', '')],
            'filterOptions' => [
                'sources' => OrderSource::where('business_id', $biz)->where('is_visible', true)->where('code', '!=', 'POS')->orderBy('sort')->get(['code', 'label']),
                'staff' => User::where('business_id', $biz)->orderBy('name')->get(['id', 'name']),
            ],
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
            'pendingCount' => $counts['Pending'] ?? 0,
        ]);
    }

    /**
     * POS Orders (seller feedback via Tamim, 2026-12-10): counter
     * sales get their own list under Orders, with their own accounts.
     * The summary cards count POS sales only (today / this month /
     * the selected range), and the main Orders list no longer mixes
     * counter sales into the online orders or their counts.
     */
    public function posOrders(Request $request): Response
    {
        $biz = $this->businessId($request);
        $search = trim((string) $request->query('search', ''));
        $from = (string) $request->query('from', '');
        $to = (string) $request->query('to', '');
        $perPage = in_array((int) $request->query('per_page', 20), [20, 50, 100], true) ? (int) $request->query('per_page', 20) : 20;
        // The redesign toolbar sends these two; they must narrow the
        // SERVER query, not only the 20 rows already on screen.
        $paymentMethod = trim((string) $request->query('payment_method', ''));
        $statusFilter = trim((string) $request->query('status', ''));

        $base = Order::where('business_id', $biz)->where('source', 'POS');

        $fromAt = $this->dhakaDate($from);
        $toAt = $this->dhakaDate($to, end: true);
        $filtered = function () use ($base, $search, $fromAt, $toAt, $paymentMethod, $statusFilter) {
            $q = (clone $base);
            if ($fromAt) {
                $q->where('created_at', '>=', $fromAt);
            }
            if ($toAt) {
                $q->where('created_at', '<=', $toAt);
            }
            if ($paymentMethod !== '') {
                // A split sale says "Split" on the order but its lines
                // name the real methods, so a bKash filter must find it.
                $q->where(fn ($w) => $w->where('payment_method', $paymentMethod)
                    ->orWhereIn('id', \App\Models\PosPayment::where('kind', 'payment')
                        ->where('method', $paymentMethod)->select('order_id')));
            }
            if ($statusFilter === 'due') {
                // A cancelled/returned sale owes nothing at the counter.
                $q->where('status', 'Delivered')->whereRaw('grand_total > advance');
            } elseif ($statusFilter === 'full_paid') {
                $q->where('status', 'Delivered')->whereRaw('advance >= grand_total');
            } elseif ($statusFilter === 'partially_paid') {
                $q->where('status', 'Delivered')->whereRaw('advance > 0 AND grand_total > advance');
            } elseif ($statusFilter === 'unpaid') {
                $q->where('status', 'Delivered')->whereRaw('advance <= 0 AND grand_total > 0');
            } elseif ($statusFilter === 'Exchanged') {
                $q->whereIn('id', \App\Models\PosReturn::where('type', 'exchange')->select('order_id'));
            } elseif ($statusFilter !== '') {
                $q->where('status', $statusFilter);
                if ($statusFilter === 'Delivered') {
                    // An exchanged sale is presented as Exchanged below.
                    $q->whereNotIn('id', \App\Models\PosReturn::where('type', 'exchange')->select('order_id'));
                }
            }
            if ($search !== '') {
                $q->where(fn ($w) => $w->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%")
                    ->orWhere('taken_by', 'like', "%{$search}%")
                    ->orWhereHas('items', fn ($i) => $i->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")));
            }

            return $q;
        };

        $dhaka = \Carbon\Carbon::now('Asia/Dhaka');
        $todayWindow = [$dhaka->copy()->startOfDay()->utc(), $dhaka->copy()->endOfDay()->utc()];
        $monthWindow = [$dhaka->copy()->startOfMonth()->utc(), $dhaka->copy()->endOfMonth()->utc()];
        // Same rule as the terminal's today strip: a sale later Returned
        // or Cancelled is not takings, so the two screens agree.
        $standing = (clone $base)->whereNotIn('status', ['Returned', 'Cancelled']);
        $summary = [
            'today_sales' => (float) (clone $standing)->whereBetween('created_at', $todayWindow)->sum('grand_total'),
            'today_orders' => (clone $standing)->whereBetween('created_at', $todayWindow)->count(),
            'month_sales' => (float) (clone $standing)->whereBetween('created_at', $monthWindow)->sum('grand_total'),
            'month_orders' => (clone $standing)->whereBetween('created_at', $monthWindow)->count(),
            'range_sales' => (float) $filtered()->sum('grand_total'),
            'range_orders' => $filtered()->count(),
        ];
        // The KPI strip the redesign draws: real money by method for
        // TODAY (Dhaka), the open counter dues, and today's refunds.
        // Without these the page printed range sales as "Cash in hand"
        // and a permanent 0 for dues. Payment lines are the truth
        // (a due collected today counts today); a legacy sale with no
        // lines falls back to its own advance + method. Refunds leave
        // the till, so they come off their method.
        $byMethod = [];
        $refundsToday = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasTable('pos_payments')) {
            foreach (\App\Models\PosPayment::where('business_id', $biz)
                ->whereBetween('created_at', $todayWindow)->get() as $line) {
                $sign = $line->kind === 'refund' ? -1 : 1;
                $byMethod[$line->method] = ($byMethod[$line->method] ?? 0.0) + $sign * (float) $line->amount;
                if ($line->kind === 'refund') {
                    $refundsToday += (float) $line->amount;
                }
            }
            $lined = \App\Models\PosPayment::where('business_id', $biz)->pluck('order_id')->unique();
            foreach ((clone $base)->whereBetween('created_at', $todayWindow)
                ->whereNotIn('id', $lined)->get() as $legacy) {
                $m = $legacy->payment_method ?: 'Cash';
                $byMethod[$m] = ($byMethod[$m] ?? 0.0) + (float) $legacy->advance;
            }
        }
        $summary['cash_in_hand'] = round((float) ($byMethod['Cash'] ?? 0), 2);
        $summary['bkash_sales'] = round((float) ($byMethod['bKash'] ?? 0), 2);
        $summary['nagad_sales'] = round((float) ($byMethod['Nagad'] ?? 0), 2);
        $summary['total_due'] = round((float) (clone $base)->where('status', 'Delivered')
            ->whereRaw('grand_total > advance')->sum(\Illuminate\Support\Facades\DB::raw('grand_total - advance')), 2);
        $summary['due_orders_count'] = (clone $base)->where('status', 'Delivered')
            ->whereRaw('grand_total > advance')->count();
        $summary['partially_paid_count'] = (clone $base)->where('status', 'Delivered')
            ->whereRaw('advance > 0 AND grand_total > advance')->count();
        $summary['unpaid_count'] = (clone $base)->where('status', 'Delivered')
            ->whereRaw('advance <= 0 AND grand_total > 0')->count();
        $summary['refunds_today'] = round($refundsToday, 2);

        $page = $filtered()->with('items')->latest()->paginate($perPage)->withQueryString();
        $pageIds = collect($page->items())->pluck('id');
        $posPayments = \Illuminate\Support\Facades\Schema::hasTable('pos_payments')
            ? \App\Models\PosPayment::whereIn('order_id', $pageIds)->where('kind', 'payment')
                ->orderBy('id')->get()->groupBy('order_id')
            : collect();
        $exchangedIds = \Illuminate\Support\Facades\Schema::hasTable('pos_returns')
            ? \App\Models\PosReturn::whereIn('order_id', $pageIds)->where('type', 'exchange')->pluck('order_id')->all()
            : [];

        return Inertia::render('Orders/PosIndex', [
            'rows' => collect($page->items())->map(function ($o) use ($posPayments, $exchangedIds) {
                $due = \App\Services\PosService::due($o);
                $paid = (float) $o->advance;
                $payStatus = $due <= 0.005 ? 'full_paid' : ($paid > 0.005 ? 'partially_paid' : 'unpaid');

                return [
                    'id' => $o->id,
                    'invoice' => $o->invoice,
                    'when' => DhakaTime::fmt($o->created_at, 'd M Y, h:i A'),
                    'customer' => $o->customer_name,
                    'phone' => $o->customer_phone,
                    'items' => $o->items->filter(fn ($i) => (int) $i->qty > 0)->map(fn ($i) => $i->name . ' x' . (int) $i->qty)->implode(', '),
                    'total' => (float) $o->grand_total,
                    'paid' => $paid,
                    'due' => $due,
                    'payment_status' => $payStatus,
                    'payment_method' => $o->payment_method,
                    'payments' => ($posPayments[$o->id] ?? collect())->groupBy('method')
                        ->map(fn ($lines, $m) => ['method' => $m, 'amount' => round((float) $lines->sum('amount'), 2),
                            'reference' => $lines->pluck('reference')->filter()->implode(', ') ?: null])
                        ->values()->all(),
                    'items_detail' => \App\Services\PosService::saleArray($o)['items_detail'],
                    'staff_name' => $o->taken_by,
                    'status' => in_array($o->id, $exchangedIds, true) ? 'Exchanged' : $o->status,
                ];
            }),
            'dueSmsTemplate' => (string) (MessageTemplate::where('business_id', $biz)->where('key', 'pos_due_reminder')->value('body')
                ?: \App\Services\AutomationService::DEFAULT_BODIES['pos_due_reminder']),
            'summary' => $summary,
            // Exchange/return and due collection on this page need the
            // shop's real catalogue and the real till methods.
            'products' => \App\Http\Controllers\PosController::catalogueFor($biz),
            'paymentMethods' => \App\Http\Controllers\PosController::PAYMENT_METHODS,
            'filters' => ['search' => $search, 'from' => $from, 'to' => $to, 'per_page' => $perPage, 'payment_method' => $paymentMethod, 'status' => $statusFilter],
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function applyListFilters($query, Request $request, string $status, string $search): void
    {
        if ($status === 'Archived') {
            // Export follows the tab: archived orders only. Every
            // other export is unchanged (archived included), because
            // export is a money record, not the working list.
            if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'archived_at')) {
                $query->whereNotNull('archived_at');
            }
        } elseif ($status !== 'All') {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $digits = preg_replace('/\D+/', '', $search);
            // Phone matching only for phone-like queries (digits, +, spaces, dashes).
            // An invoice term like "OB312" must not match orders whose phone merely
            // contains those digits (e.g. 01312349876 contains "312").
            $phoneLike = (bool) preg_match('/^[\d+\s-]+$/', $search);
            $query->where(function ($q) use ($search, $digits, $phoneLike) {
                // Everything the list's own search box promises on
                // screen: invoice, customer, address, tracking and
                // the products on the order - the server used to know
                // only invoice/name/phone, so a tracking search came
                // back empty however well the page filtered locally.
                $q->where('invoice_no', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_address', 'like', "%{$search}%")
                    ->orWhere('tracking_id', 'like', "%{$search}%")
                    ->orWhere('consignment_id', 'like', "%{$search}%")
                    ->orWhereHas('items', fn ($i) => $i->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%"));
                if ($phoneLike && strlen($digits) >= 3) {
                    $q->orWhere('customer_phone', 'like', "%{$digits}%");
                }
            });
        }
        // Dhaka calendar days (stored UTC), and a typed non-date is
        // ignored instead of erroring the whole list.
        if ($from = $this->dhakaDate($request->query('from'))) {
            $query->where('created_at', '>=', $from);
        }
        if ($to = $this->dhakaDate($request->query('to'), end: true)) {
            $query->where('created_at', '<=', $to);
        }
        if ($source = trim((string) $request->query('source', ''))) {
            // The select sends the label; orders store the code (a few
            // legacy rows may hold the label, so both match).
            $code = $this->sourceCode($this->businessId($request), $source);
            $query->whereIn('source', array_values(array_unique([$code, $source])));
        }
        if ($by = trim((string) $request->query('processed_by', ''))) {
            // The redesign select sends the staff NAME; older links send
            // the id. A name resolves only inside this shop (exact match,
            // case-insensitive); an unknown name matches nothing, never
            // everything.
            if (ctype_digit($by)) {
                $query->where('processed_by', (int) $by);
            } else {
                $ids = User::where('business_id', $this->businessId($request))
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($by)])->pluck('id');
                $query->whereIn('processed_by', $ids->all() ?: [0]);
            }
        }
        if ($code = trim((string) $request->query('product_code', ''))) {
            $query->whereHas('items', fn ($q) => $q->where('sku', 'like', "%{$code}%")->orWhere('name', 'like', "%{$code}%"));
        }
        if ($tag = trim((string) $request->query('tag', ''))) {
            $query->where('tags', 'like', '%'.$tag.'%');
        }
        // Call Center chips: Not Called / Tried 1x / Tried 2x /
        // Tried 3+ / Talked - counted on this order's own PBX call logs.
        // Redesign chips: tried_1/tried_2/tried_3p; old links tried1/2/3.
        $call = ['tried_1' => 'tried1', 'tried_2' => 'tried2', 'tried_3p' => 'tried3'][(string) $request->query('call', '')]
            ?? (string) $request->query('call', '');
        $countSub = '(select count(*) from call_logs where call_logs.order_id = orders.id)';
        if ($call === 'not_called') {
            $query->whereRaw("{$countSub} = 0");
        } elseif ($call === 'tried1') {
            $query->whereRaw("{$countSub} = 1");
        } elseif ($call === 'tried2') {
            $query->whereRaw("{$countSub} = 2");
        } elseif ($call === 'tried3') {
            $query->whereRaw("{$countSub} >= 3");
        } elseif ($call === 'talked') {
            $query->whereRaw("exists (select 1 from call_logs where call_logs.order_id = orders.id and call_logs.outcome = 'verified')");
        }
    }

    public function export(Request $request)
    {
        $biz = $this->businessId($request);
        $status = $request->query('status', 'All');
        $search = trim((string) $request->query('search', ''));
        $query = Order::where('business_id', $biz)->with(['items', 'processor'])->latest();
        // Export Selected (ids=1,2,3 or ids[]=): exactly those orders of
        // THIS shop, capped; list filters do not silently widen or drop
        // the selection. No ids = the filtered list, as before.
        $rawIds = $request->query('ids');
        $ids = collect(is_array($rawIds) ? $rawIds : explode(',', (string) $rawIds))
            ->map(fn ($i) => (int) trim((string) $i))->filter()->unique()->take(5000)->values();
        if ($ids->isNotEmpty()) {
            $query->whereIn('id', $ids->all());
        } else {
            $this->applyListFilters($query, $request, is_string($status) ? $status : 'All', $search);
        }
        $orders = $query->limit(5000)->get();

        return response()->streamDownload(function () use ($orders) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Invoice', 'Date', 'Customer', 'Phone', 'Address', 'District', 'Source', 'Status', 'Items', 'Subtotal', 'Discount', 'Delivery Charge', 'Advance', 'Due', 'Grand Total', 'Processed By']);
            foreach ($orders as $o) {
                $itemsText = $o->items->map(fn ($i) => ($i->variant_name ? "{$i->name} ({$i->variant_name})" : $i->name).($i->qty > 1 ? " x{$i->qty}" : ''))->implode(', ');
                fputcsv($out, [
                    CsvSafe::cell($o->invoice_no),
                    DhakaTime::fmt($o->created_at, 'd M Y h:i A'),
                    CsvSafe::cell($o->customer_name),
                    CsvSafe::cell($o->customer_phone),
                    CsvSafe::cell($o->customer_address),
                    CsvSafe::cell($o->district),
                    CsvSafe::cell($o->source),
                    CsvSafe::cell($o->status),
                    CsvSafe::cell($itemsText),
                    $o->subtotal,
                    $o->discount,
                    $o->delivery_charge,
                    $o->advance,
                    $o->due,
                    $o->grand_total,
                    CsvSafe::cell($o->processor?->name),
                ]);
            }
            fclose($out);
        }, 'orders-export.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function next(Request $request): RedirectResponse
    {
        // ?from=<status> (redesign tab): oldest working order in that
        // status. Unknown/All/Archived falls back to Pending; POS counter
        // sales and archived orders are never the next working order.
        $from = (string) $request->query('from', 'Pending');
        if (! in_array($from, array_merge(Order::STATUSES, Order::EXTRA_STATUSES), true)) {
            $from = 'Pending';
        }
        $q = Order::where('business_id', $this->businessId($request))
            ->where('status', $from)
            ->where(fn ($w) => $w->where('source', '!=', 'POS')->orWhereNull('source'));
        if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'archived_at')) {
            $q->whereNull('archived_at');
        }
        $next = $q->oldest()->first();
        if (! $next) {
            return redirect()->route('orders.index')->with('success', __('No pending orders left'));
        }

        return redirect()->route('orders.show', $next);
    }

    public function create(Request $request): Response
    {
        $biz = $this->businessId($request);

        // Y1-F3: arriving from the inbox "Create Order" action, the
        // conversation's context rides along as query params - the
        // customer name, phone and address the customer already gave
        // in chat, plus the product the conversation is about. The
        // form opens prefilled (everything still editable); the
        // product id is re-checked against this shop's own active
        // catalogue, never trusted blindly.
        $prefillProductId = null;
        if ($request->query('product_id')) {
            $prefillProductId = Product::where('business_id', $biz)->where('is_active', true)
                ->find((int) $request->query('product_id'))?->id;
        }

        $prefillAddress = mb_substr(trim((string) $request->query('customer_address', '')), 0, 500);
        $rawSource = trim((string) $request->query('source', ''));
        $rawChannel = strtolower(trim((string) $request->query('channel', '')));
        if ($rawSource === '' && $rawChannel !== '') {
            $rawSource = match (\App\Services\InboxQueryService::normalizeChannel($rawChannel)) {
                'whatsapp' => 'WhatsApp',
                'instagram' => 'Instagram',
                'tiktok' => 'TikTok',
                default => 'Facebook',
            };
        }
        $sourcesList = OrderSource::where('business_id', $biz)->where('is_visible', true)->orderBy('sort')
            ->get(['code', 'label']);
        $prefillSource = null;
        if ($rawSource !== '') {
            $low = mb_strtolower($rawSource, 'UTF-8');
            $matched = $sourcesList->first(fn ($s) => mb_strtolower((string) $s->label, 'UTF-8') === $low
                || mb_strtolower((string) $s->code, 'UTF-8') === $low
                || ($low === 'facebook' && strtoupper((string) $s->code) === 'FB')
                || ($low === 'whatsapp' && in_array(strtoupper((string) $s->code), ['WA', 'WHATSAPP'], true))
                || ($low === 'instagram' && in_array(strtoupper((string) $s->code), ['IG', 'INSTAGRAM'], true))
                || ($low === 'tiktok' && in_array(strtoupper((string) $s->code), ['TT', 'TIKTOK'], true)));
            $prefillSource = $matched ? (string) $matched->label : $rawSource;
        }

        $hasPrefillQuery = $request->hasAny(['customer_name', 'customer_phone', 'customer_address', 'product_id', 'source', 'channel', 'delivery_charge', 'district', 'area', 'thana']);
        $rawDistrict = mb_substr(trim((string) $request->query('district', '')), 0, 80);
        $prefillDistrict = $rawDistrict !== ''
            ? $rawDistrict
            : ($prefillAddress !== '' ? \App\Services\InboxQueryService::extractDistrict($prefillAddress) : '');

        $rawArea = mb_substr(trim((string) ($request->query('area') ?? $request->query('thana') ?? '')), 0, 80);
        $prefillArea = $rawArea !== ''
            ? $rawArea
            : ($prefillAddress !== '' ? (string) (app(\App\Services\RuralAddressParser::class)->extractThana($prefillAddress) ?? '') : '');

        $prefillDelivery = null;
        if (is_numeric($request->query('delivery_charge'))) {
            $prefillDelivery = max(0, (float) $request->query('delivery_charge'));
        } elseif ($hasPrefillQuery && $prefillDistrict !== '') {
            $delivInfo = app(\App\Services\InboxQueryService::class)->deliveryCharges($biz, $prefillAddress ?: $prefillDistrict);
            $prefillDelivery = (float) $delivInfo['effective'];
        }

        $agreedPrice = is_numeric($request->query('agreed_price')) ? max(0, (float) $request->query('agreed_price')) : null;
        if ($agreedPrice !== null && $prefillProductId !== null) {
            $prefillProdModel = Product::where('business_id', $biz)->find($prefillProductId);
            if ($prefillProdModel && $agreedPrice > $prefillProdModel->effectivePrice()) {
                // Never inflate product unit price with delivery charge (e.g. 1350 instead of 1200 + 150)
                $agreedPrice = $prefillProdModel->effectivePrice();
            }
        }

        $prefill = [
            'has_prefill' => $hasPrefillQuery,
            'customer_name' => mb_substr(trim((string) $request->query('customer_name', '')), 0, 120),
            'customer_phone' => mb_substr(trim((string) $request->query('customer_phone', '')), 0, 25),
            'customer_address' => $prefillAddress,
            'district' => $prefillDistrict,
            'area' => $prefillArea,
            'source' => $prefillSource,
            'product_id' => $prefillProductId,
            'delivery_charge' => $prefillDelivery,
            'agreed_price' => $agreedPrice,
        ];

        return Inertia::render('Orders/Create', [
            'prefill' => $prefill,
            'sources' => $sourcesList,
            'products' => $this->catalogue($biz),
            'couriers' => app(\App\Services\DeliveryMethodList::class)->forBusiness($biz),
            'allTags' => Order::where('business_id', $biz)->pluck('tags')->filter()
                ->flatMap(fn ($t) => is_array($t) ? $t : [])->unique()->values(),
            'paymentMethods' => ['Cash on Delivery', 'bKash', 'Nagad', 'Rocket', 'Bank'],
            'defaults' => [
                'source' => (string) $this->settings->bizGet($biz, "orders.{$biz}.default_source", 'orders.default_source', ''),
                'delivery_charge' => (float) $this->settings->bizGet($biz, "business.{$biz}.default_delivery_cost", 'business.default_delivery_cost', 60),
                'invoice_slug' => (string) $this->settings->bizGet($biz, "business.{$biz}.invoice_slug", 'business.invoice_slug', 'OB'),
            ],
            'toggles' => [
                'show_email' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.show_email", 'orders.show_email', true),
                'show_alt_number' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.show_alt_number", 'orders.show_alt_number', false),
                'mandatory_source' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_source", 'orders.mandatory_source', true),
                'mandatory_shipping_note' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_shipping_note", 'orders.mandatory_shipping_note', false),
                'mandatory_advance_txn' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.mandatory_advance_txn", 'orders.mandatory_advance_txn', true),
                'cross_sale' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.cross_sale", 'orders.cross_sale', true),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $storeBiz = $this->businessId($request);
        $mandatorySource = (bool) $this->settings->bizGet($storeBiz, "orders.{$storeBiz}.mandatory_source", 'orders.mandatory_source', true);
        $mandatoryNote = (bool) $this->settings->bizGet($storeBiz, "orders.{$storeBiz}.mandatory_shipping_note", 'orders.mandatory_shipping_note', false);
        $mandatoryTxn = (bool) $this->settings->bizGet($storeBiz, "orders.{$storeBiz}.mandatory_advance_txn", 'orders.mandatory_advance_txn', true);
        // Z4-L3: a transaction id only exists when the advance arrived
        // through a digital method. The form labels Payment Method
        // OPTIONAL and a cash advance has no TrxId, yet the old rule
        // demanded one for ANY advance and bounced the order with only
        // "The txn id field is required." Cash (or no method chosen)
        // never requires one; a digital method does, and the form now
        // marks the field required exactly then.
        $digitalMethod = in_array((string) $request->input('payment_method', ''), ['bKash', 'Nagad', 'Rocket', 'Bank'], true);
        $txnRequired = $mandatoryTxn && $digitalMethod && (float) $request->input('advance', 0) > 0;

        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:25'],
            'customer_email' => ['nullable', 'string', 'max:120'],
            'alt_phone' => ['nullable', 'string', 'max:25'],
            'customer_address' => ['required', 'string', 'max:500'],
            'district' => ['nullable', 'string', 'max:80'],
            'area' => ['nullable', 'string', 'max:80'],
            'source' => [$mandatorySource ? 'required' : 'nullable', 'string', 'max:40'],
            'delivery_method' => ['nullable', 'string', 'max:120'],
            'shipping_note' => [$mandatoryNote ? 'required' : 'nullable', 'string', 'max:350'],
            'delivery_note' => ['nullable', 'string', 'max:500'],
            'mode' => ['nullable', 'in:manual,approved,preorder'],
            'approve_now' => ['nullable', 'boolean'],
            'preorder_reason' => ['nullable', 'string', 'max:80'],
            'notify_date' => ['nullable', 'date'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'advance' => ['nullable', 'numeric', 'min:0'],
            'txn_id' => [$txnRequired ? 'required' : 'nullable', 'string', 'max:80'],
            'tags' => ['nullable', 'array'],
            'payment_method' => ['nullable', 'string', 'max:60'],
            'reference_link' => ['nullable', 'string', 'max:255'],
            'cross_sale' => ['nullable', 'boolean'],
            'invoice_prefix' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.name' => ['required', 'string', 'max:160'],
            'items.*.sku' => ['nullable', 'string', 'max:60'],
            'items.*.variant_id' => ['nullable', 'integer'],
            'items.*.variant_name' => ['nullable', 'string', 'max:160'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'attachment' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp,gif,pdf'],
            // Z1-3: one token per form mount, minted by the form -
            // a resubmission of the same form instance is the same act.
            'submit_token' => ['nullable', 'string', 'max:64'],
        ]);

        // The redesign New Order form keeps its mode switcher in page
        // state and never sends it, so a required mode bounced EVERY
        // order the seller typed. No mode = the manual order the form
        // opens on; the preorder-only fields (reason / notify date,
        // shown only in Pre-Order mode) still land as a preorder.
        // Approved mode cannot be inferred from the payload - the
        // design has to send mode for that button to mean anything.
        $data['mode'] = $data['mode'] ?? ((filled($data['preorder_reason'] ?? null) || filled($data['notify_date'] ?? null)) ? 'preorder' : 'manual');
        $data['source'] = $this->sourceCode($storeBiz, $data['source'] ?? null);
        // Manual/web orders created through /orders must never spoof source=POS
        // to bypass point deduction; genuine POS sales enter through PosService.
        if (strtoupper(trim((string) ($data['source'] ?? ''))) === 'POS') {
            $data['source'] = 'DIRECT';
        }

        if (! PhoneNormalizer::isValid($data['customer_phone'])) {
            return back()->withErrors(['customer_phone' => 'Enter a valid mobile number (01XXXXXXXXX)'])->withInput();
        }

        // Z1-3: a duplicate submission (double-click, browser retry,
        // two tabs of the same mounted form) returns the order the
        // first submission created - never a second order, never a
        // second, non-refundable point. The unique (business_id,
        // submit_token) index backs this check against the race where
        // both submissions arrive at once (see the QueryException
        // catch around the create below). Clients that send no token
        // keep the old behaviour exactly.
        $submitToken = $data['submit_token'] ?? null;
        if ($submitToken) {
            $existing = Order::where('business_id', $storeBiz)->where('submit_token', $submitToken)->first();
            if ($existing) {
                return redirect()->route('orders.show', $existing)->with('success', __('Order :invoice created', ['invoice' => $existing->invoice_no]));
            }
        }

        // Z1-10: manual line prices are server-authoritative. The
        // form's per-line price is whatever the product cost when the
        // page loaded (or whatever a tampered request claims - a
        // ৳1,200 product booked at ৳1 verbatim), so for every line
        // that names a catalogue product the price is re-read from
        // the catalogue NOW: the variant's effective price for a
        // variant line, the product's effective (offer) price
        // otherwise. Free-text
        // lines (no product) keep the typed price - there is no
        // catalogue price for them. The caps below and the service
        // both compute from these resolved prices.
        $data['items'] = collect($data['items'])->map(function ($i) use ($storeBiz) {
            if (empty($i['product_id'])) {
                return $i;
            }
            $product = Product::where('business_id', $storeBiz)->find($i['product_id']);
            if (! $product) {
                // Another shop's (or a deleted) product id links to
                // nothing here: the line stands as free text only.
                $i['product_id'] = null;
                $i['variant_id'] = null;

                return $i;
            }
            $variant = null;
            if (! empty($i['variant_id'])) {
                $variant = $product->variants()->find($i['variant_id']);
            }
            if (! $variant && ! empty($i['variant_name'])) {
                $variant = $product->variants()->where('name', $i['variant_name'])->first();
            }
            $i['price'] = $variant ? (float) $variant->effectivePrice() : (float) $product->effectivePrice();
            // Name/SKU are the catalogue's too: the variant picker
            // sends "Product (Red)" as the name and every screen then
            // appended the variant again - "Product (Red) (Red)".
            $i['name'] = $product->name;
            $i['sku'] = $product->sku;
            $i['variant_id'] = $variant?->id;
            $i['variant_name'] = $variant?->name;

            return $i;
        })->all();

        // S-F3/S-F4: the discount and the advance are capped by the bill
        // itself. A discount past subtotal + delivery made grand_total
        // negative (a ৳5,000 discount on a ৳710 bill booked -৳4,290),
        // and an advance past the total posted phantom collected income
        // into Finance (৳99,999 on a ৳710 order). The service computes
        // the same subtotal from these very items, so the caps judged
        // here are the caps the stored row will carry.
        $subtotal = collect($data['items'])->sum(fn ($i) => (float) $i['price'] * (int) $i['qty']);
        $discount = (float) ($data['discount'] ?? 0);
        $deliveryCharge = (float) ($data['delivery_charge'] ?? 0);
        if ($discount > $subtotal) {
            return back()->withErrors(['discount' => __('The discount cannot be more than the subtotal.')])->withInput();
        }
        if ((float) ($data['advance'] ?? 0) > $subtotal - $discount + $deliveryCharge) {
            return back()->withErrors(['advance' => __('The advance cannot be more than the order total.')])->withInput();
        }

        $attachments = [];
        if ($request->hasFile('attachment')) {
            $path = $request->file('attachment')->store('order-attachments', 'public');
            $attachments[] = ['name' => $request->file('attachment')->getClientOriginalName(), 'path' => $path, 'url' => Storage::disk('public')->url($path)];
        }

        $approveNow = ($data['mode'] ?? null) === 'approved' || ! empty($data['approve_now']);
        if ($approveNow) {
            // Owner rule: creating straight into Approved must respect stock too.
            $short = $this->orders->shortagesForItems($this->businessId($request), $data['items']);
            if ($short) {
                return back()->with('error', __('Not enough stock - :detail', ['detail' => implode('; ', $short)]))->withInput();
            }
        }

        try {
            $order = $this->orders->create($this->businessId($request), [
                ...$data,
                'status' => $approveNow ? 'Processing' : 'Pending',
                'is_preorder' => ($data['mode'] ?? null) === 'preorder',
                'attachments' => $attachments,
                'ip' => $request->ip(),
            ], $request->user(), 'New Order form');
        } catch (\App\Exceptions\InsufficientTokensException $e) {
            return back()->with('error', $e->getMessage())->withInput();
        } catch (\Illuminate\Database\QueryException $e) {
            // Z1-3, the racing twin: both submissions passed the
            // pre-check above and the unique submit_token index
            // stopped this one at the insert. The first submission's
            // order is the answer - send the user to it, exactly as
            // if their own click had landed once.
            if ($submitToken) {
                $existing = Order::where('business_id', $storeBiz)->where('submit_token', $submitToken)->first();
                if ($existing) {
                    return redirect()->route('orders.show', $existing)->with('success', __('Order :invoice created', ['invoice' => $existing->invoice_no]));
                }
            }
            throw $e;
        }

        if ($approveNow) {
            // Created in Approved mode. Stock was already reserved exactly
            // once inside OrderService::create() (the order is created in
            // Processing) - this branch must NOT reserve again (Round 3,
            // H1: the old inline loop here double-reserved every Approved
            // form order and leaked a phantom unit on cancel).
            $order->processed_by = $request->user()->id;
            $order->approved_at = now();
            $order->processing_status = 'Processing';
            $order->save();
            $order->logHistory('Pending', 'Processing', $request->user(), 'Created as approved');
        }

        AppNotification::firstOrCreate(
            ['business_id' => $order->business_id, 'kind' => 'order', 'link' => "/orders/{$order->id}"],
            ['title' => "New order {$order->invoice_no}", 'body' => "{$order->customer_name} · ৳".number_format((float) $order->grand_total)]
        );

        return redirect()->route('orders.show', $order)->with('success', __('Order :invoice created', ['invoice' => $order->invoice_no]));
    }

    public function show(Request $request, Order $order): Response
    {
        $this->own($request, $order);
        $order->load(['items', 'items.product', 'processor', 'history', 'activities', 'courierMethod', 'pickupStore']);
        $biz = $this->businessId($request);
        // Cache-only network figures: the detail page renders the stored
        // snapshot plus whatever is already cached and queues the live
        // refresh — it never waits on a courier API either.
        $rate = $this->fraud->forPhone($biz, $order->customer_phone, deferNetwork: true);
        if ($rate['network_pending'] ?? false) {
            \App\Jobs\RefreshFraudCheckJob::dispatch($order->id);
        }

        $suggestion = app(\App\Services\SuggestCourierService::class)->suggest($order);

        // The raw WooCommerce status the store currently reports for
        // this order (external_orders.last_seen_status), shown on the
        // detail page only when it says something the local status does
        // not — e.g. a custom store status like "call-confirmed" behind
        // our Pending. A plain 'pending' behind our Pending adds
        // nothing and stays hidden.
        $wooExtRow = \Illuminate\Support\Facades\DB::table('external_orders')
            ->where('order_id', $order->id)
            ->first(['external_order_id', 'last_seen_status']);
        $wooOrderId = ($wooExtRow && trim((string) ($wooExtRow->external_order_id ?? '')) !== '')
            ? trim((string) $wooExtRow->external_order_id)
            : null;
        $wooRawStatus = ($wooExtRow && trim((string) ($wooExtRow->last_seen_status ?? '')) !== '')
            ? (string) $wooExtRow->last_seen_status
            : null;
        $wooBadge = \App\Services\Integrations\WooStatusMappingService::originBadge($wooRawStatus, $order->status);
        $wooStatus = $wooBadge['slug'] ?? null;
        $wooStatusLabel = $wooBadge['label'] ?? null;

        // Delivery Method presentation for the Process Order panel
        // (Round 2 follow-up 7b): the value its select can truthfully
        // hold from the shop's own name list, plus the recorded
        // courier line for when no list name fits — so a courier
        // booking is never hidden behind a "-" select.
        $deliveryPresentation = $order->deliveryMethodPresentation(app(\App\Services\DeliveryMethodList::class)->forBusiness($biz));

        // Collected-advance state: on a cancelled or returned order the
        // advance money is still sitting in Finance until the seller
        // refunds it from here.
        $finService = app(\App\Services\FinanceService::class);
        $advanceTxn = $finService->orderAdvanceTxn($order);

        // Courier cards (2026-12-20): the redesign design reads ONLY
        // customer.per_courier, while main showed the real fraud
        // checker (SuccessRateService network figures from the shop's
        // OWN connected couriers) in a separate list - so the cards
        // silently lost the courier-network data. Feed the existing
        // backend into the design: a connected courier that answered
        // the fraud check wins its card; otherwise the card keeps this
        // shop's own history for that courier (matched by the booked
        // courier connection, not only by a delivery-method name that
        // breaks the day a seller renames the connection).
        $perCourier = [];
        $networkByType = collect($rate['network'] ?? [])->keyBy('type');
        foreach (['STEADFAST' => 'Steadfast', 'PATHAO' => 'Pathao', 'REDX' => 'RedX', 'CARRYBEE' => 'Carrybee', 'PAPERFLY' => 'Paperfly'] as $type => $c) {
            $methodIds = \App\Models\CourierMethod::where('business_id', $biz)->where('courier_type', $type)->pluck('id');
            $cbase = Order::where('business_id', $biz)->where('customer_phone', $order->customer_phone)
                ->where(fn ($q) => $q->whereIn('courier_method_id', $methodIds)->orWhere('delivery_method', 'like', "{$c}%"));
            $delivered = (clone $cbase)->where('status', 'Delivered')->count();
            $returned = (clone $cbase)->where('status', 'Returned')->count();
            $cancelled = (clone $cbase)->where('status', 'Cancelled')->count();
            $perCourier[$c] = [
                'rate' => ($delivered + $returned) > 0 ? (int) round($delivered / ($delivered + $returned) * 100) : null,
                'total' => (clone $cbase)->count(),
                'success' => $delivered,
                'cancelled' => $cancelled,
                'source' => 'shop',
            ];
            $net = $networkByType->get($type);
            if ($net && ($net['rate'] ?? null) !== null) {
                $netDelivered = $net['delivered'] ?? null;
                $netReturned = $net['returned'] ?? null;
                $perCourier[$c] = [
                    'rate' => (int) round((float) $net['rate']),
                    // Counts only when the courier really gave them
                    // (Steadfast often answers rate-only) - never
                    // invented to fill the card.
                    'total' => $netDelivered !== null && $netReturned !== null ? (int) $netDelivered + (int) $netReturned : 0,
                    'success' => (int) ($netDelivered ?? 0),
                    'cancelled' => (int) ($netReturned ?? 0),
                    'label' => $net['label'] ?? null,
                    'source' => 'network',
                ];
            }
        }

        return Inertia::render('Orders/Show', [
            'order' => [
                ...$this->row($order, $rate, OrderSource::where('business_id', $biz)->pluck('label', 'code')->all(), null, null, null, $wooRawStatus, $wooOrderId),
                'email' => $order->customer_email,
                'district' => $order->district,
                'area' => $order->area,
                'subtotal' => (float) $order->subtotal,
                'discount' => (float) $order->discount,
                'delivery_charge' => (float) $order->delivery_charge,
                'advance' => (float) $order->advance,
                'advance_collected' => $advanceTxn !== null,
                'advance_amount' => $advanceTxn ? (float) $advanceTxn->amount : (float) $order->advance,
                'advance_method' => $advanceTxn?->account?->name ?? $order->payment_method,
                'advance_refunded' => $finService->advanceRefunded($order),
                'due' => $order->due,
                'txn_id' => $order->txn_id,
                'alt_phone' => $order->alt_phone,
                'delivery_method' => $order->delivery_method,
                'delivery_method_select' => $deliveryPresentation['select'],
                'booked_courier' => $deliveryPresentation['booked_with'],
                'delivery_note' => $order->delivery_note,
                'shipping_note' => $order->shipping_note,
                'processing_status' => $order->processing_status,
                'cancellation_reason' => $order->cancellation_reason,
                'payment_method' => $order->payment_method,
                'ip' => $order->ip,
                'device' => $order->device,
                'created_ago' => $order->created_at?->diffForHumans(),
                'updated_ago' => $order->updated_at?->diffForHumans(),
                'attachments' => $order->attachments ?? [],
                'approved_at' => DhakaTime::fmt($order->approved_at, 'd M Y, h:i A'),
                'is_woo' => $wooOrderId !== null,
                'woo_order_id' => $wooOrderId,
                'woo_status' => $wooStatus,
                'woo_status_label' => $wooStatusLabel,
                'courier_method_id' => $order->courier_method_id,
                'courier_label' => $order->courierMethod?->label(),
                // A terminal order status wins over a stale courier
                // status (Woo "completed" delivered OB2239 while the
                // courier field still said In Transit).
                'courier_status' => in_array($order->status, ['Delivered', 'Returned'], true) ? $order->status : $order->courier_status,
                'tracking_id' => $order->tracking_id,
                'consignment_id' => $order->consignment_id,
                'booking_status' => $order->booking_status,
                'pickup_store_name' => $order->pickupStore?->name,
                'shipped_at' => DhakaTime::fmt($order->shipped_at, 'd M Y, h:i A'),
                'history' => $order->history->map(fn ($h) => [
                    'text' => $h->note === 'Approved'
                        ? "Approved by {$h->actor_name} - {$h->from_status} → {$h->to_status}"
                        : ($h->from_status ? "Status: {$h->from_status} → {$h->to_status}" : "Order created").($h->note && $h->note !== 'Approved' ? " - {$h->note}" : ''),
                    'time' => DhakaTime::fmt($h->created_at, 'h:i A'),
                    'date' => DhakaTime::fmt($h->created_at, 'd M'),
                ]),
                'activities' => $order->activities->map(fn ($a) => [
                    'kind' => $a->kind, 'text' => $a->text,
                    'time' => DhakaTime::fmt($a->created_at, 'h:i A'), 'date' => DhakaTime::fmt($a->created_at, 'd M'),
                ]),
            ],
            'customer' => [
                'orders' => $rate['orders'], 'delivered' => $rate['delivered'], 'returned' => $rate['returned'],
                'cancelled' => Order::where('business_id', $biz)->where('customer_phone', $order->customer_phone)->where('status', 'Cancelled')->count(),
                'rate' => $rate['rate'], 'verdict' => $rate['verdict'], 'note' => $rate['note'],
                'per_courier' => $perCourier,
                'network' => $rate['network'] ?? [],
                'headline' => $rate['headline'] ?? 'history',
                'is_returning' => $rate['orders'] > 1,
                // "Our record" pills: this shop's real counts for the
                // phone, instead of the page guessing 1 for the
                // current status.
                'status_counts' => Order::where('business_id', $biz)
                    ->where('customer_phone', $order->customer_phone)
                    ->selectRaw('status, count(*) as c')->groupBy('status')
                    ->pluck('c', 'status')->map(fn ($c) => (int) $c)->all(),
            ],
            'couriers' => app(\App\Services\DeliveryMethodList::class)->forBusiness($biz),
            'courierMethods' => \App\Models\CourierMethod::where('business_id', $biz)->where('is_active', true)->with('pickupStores')->orderBy('name')->get()->map(function ($m) use ($order, $suggestion) {
                return ['id' => $m->id, 'name' => $m->name, 'label' => $m->label(), 'type' => $m->courier_type, 'courier_type' => $m->courier_type,
                    'class' => $m->courierClass(), 'booking_mode' => $m->bookingMode(),
                    'charge' => $m->chargeFor($order->effectiveDistrict()),
                    'is_default' => $m->is_default, 'is_preferred' => $m->is_preferred,
                    'suggested' => $suggestion && $suggestion['method']->id === $m->id,
                    'has_store_id' => ! empty($m->credentials['store_id']),
                    'suggested_reason' => $suggestion && $suggestion['method']->id === $m->id ? $suggestion['reason'] : null,
                    'stores' => $m->pickupStores->map(fn ($st) => ['id' => $st->id, 'store_id' => $st->store_id, 'name' => $st->name, 'is_default' => $st->is_default])->all()];
            })->all(),
            'unconnectedCouriers' => \App\Models\CourierMethod::unconnectedImplemented($biz),
            'sources' => OrderSource::where('business_id', $biz)->where('is_visible', true)->orderBy('sort')->get(['code', 'label']),
            'products' => $this->catalogue($biz),
            'processingStatuses' => Order::PROCESSING_STATUSES,
            // The Change Status set for THIS order, computed on the
            // server as a pure function of its status (Round 2
            // finding 9) — the page no longer assembles its own set.
            'changeStatusOptions' => $order->changeStatusOptions(),
            // Mark as Delivered shows only when the courier has no
            // status feed of its own (Round 2 finding 12) — the same
            // guard Scan To Delivery applies.
            // ...and only in a state the endpoint accepts (approved,
            // not finished/archived): the button used to sit on Pending
            // and Delivered orders too, where every click was refused.
            'deliverableByHand' => $order->deliverableByHand()
                && in_array($order->status, ['Processing', 'Ready to Ship', 'Shipped'], true)
                && $order->archived_at === null,
            'cancelReasons' => Order::CANCEL_REASONS,
            'pendingCount' => Order::where('business_id', $biz)->where('status', 'Pending')->count(),
        ]);
    }

    public function update(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        $data = $request->validate([
            'source' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'max:60'],
            'processing_status' => ['nullable', 'string', 'max:60'],
            'cancellation_reason' => ['nullable', 'in:'.implode(',', Order::CANCEL_REASONS)],
            'delivery_method' => ['nullable', 'string', 'max:120'],
            'delivery_note' => ['nullable', 'string', 'max:500'],
            'shipping_note' => ['nullable', 'string', 'max:350'],
            'tags' => ['nullable', 'array'],
            'note' => ['nullable', 'string', 'max:500'],
            'advance_payment' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'cross_sale' => ['nullable', 'boolean'],
            'is_preorder' => ['nullable', 'boolean'],
        ]);

        // Unified status handling (Notes 23 & 24): accept real lifecycle
        // statuses via `status` or `processing_status` so Order Details and
        // Order List share the exact same clean transitions & stock rules,
        // while still keeping legacy processing_status callers compatible.
        $requestedLifecycle = null;
        $rawStatus = $data['status'] ?? null;
        $rawProc = $data['processing_status'] ?? null;
        $lifecycleAllowed = array_merge(Order::STATUSES, Order::EXTRA_STATUSES);

        if ($rawStatus !== null && $rawStatus !== '') {
            if ($rawStatus === 'Cancel') {
                $rawStatus = 'Cancelled';
            }
            if (! in_array($rawStatus, $lifecycleAllowed, true)) {
                return back()->with('error', __('That is not a valid order status.'));
            }
            $requestedLifecycle = $rawStatus;
            $data['processing_status'] = in_array($rawStatus, ['Processing', 'Ready to Ship'], true) ? $rawStatus : null;
        } elseif ($rawProc !== null && $rawProc !== '') {
            if ($rawProc === $order->status) {
                $data['processing_status'] = null;
            } elseif ($rawProc === 'Cancel' || $rawProc === 'Cancelled') {
                $requestedLifecycle = 'Cancelled';
                $data['processing_status'] = null;
            } elseif (in_array($rawProc, $lifecycleAllowed, true)) {
                $requestedLifecycle = $rawProc;
                $data['processing_status'] = in_array($rawProc, ['Processing', 'Ready to Ship'], true) ? $rawProc : null;
            } elseif (! in_array($rawProc, Order::PROCESSING_STATUSES, true)) {
                return back()->with('error', __('That is not a valid order status.'));
            }
        }
        if (array_key_exists('source', $data)) {
            $data['source'] = $this->sourceCode($order->business_id, $data['source']);
        }

        if ($requestedLifecycle === 'Cancelled' && $order->status !== 'Cancelled') {
            try {
                $this->orders->changeStatus($order, 'Cancelled', $request->user(), $data['cancellation_reason'] ?? 'Customer Request');
            } catch (\Illuminate\Validation\ValidationException $e) {
                // e.g. M4: a Delivered order cannot be cancelled.
                return back()->with('error', collect($e->errors())->flatten()->first());
            }

            return back()->with('success', __('Order :invoice cancelled', ['invoice' => $order->invoice_no]));
        }

        if ($requestedLifecycle !== null && $requestedLifecycle !== $order->status) {
            try {
                $this->orders->changeStatus($order, $requestedLifecycle, $request->user(), 'Status updated from order details');
                $order->refresh();
            } catch (\Illuminate\Validation\ValidationException $e) {
                return back()->with('error', collect($e->errors())->flatten()->first());
            }
        }

        // Money edits are judged as ONE unit against the NEW totals,
        // before anything is mutated or logged: an advance payment
        // plus a discount/delivery edit in the same submit must still
        // leave 0 <= advance <= grand_total and discount <= subtotal.
        // (Judging the advance against the OLD grand total let a
        // discount edit in the same request push grand below the
        // advance already collected.) A finished order's money is
        // locked - Finance and courier settlement already booked it -
        // unless a platform admin is correcting it.
        // Two callers, two meanings of advance_payment, told apart by
        // the payload itself: the redesign order page always sends its
        // whole form and its Advance box holds the TOTAL advance (it
        // opens on the stored figure), while a partial caller sends a
        // new payment to add. Treating the redesign box as a new
        // payment doubled the advance on every ordinary save - and
        // refused every save once the advance passed half the bill.
        $fullForm = array_key_exists('cross_sale', $data) && array_key_exists('is_preorder', $data)
            && array_key_exists('tags', $data) && $request->has('processing_status');
        $newAdvance = $fullForm
            ? (isset($data['advance_payment']) && $data['advance_payment'] !== null
                ? round((float) $data['advance_payment'], 2) : (float) $order->advance)
            : (float) $order->advance + (float) ($data['advance_payment'] ?? 0);
        $advanceTouched = abs($newAdvance - (float) $order->advance) > 0.004;
        $moneyTouched = $advanceTouched
            || (isset($data['discount']) && $data['discount'] !== null && (float) $data['discount'] !== (float) $order->discount)
            || (isset($data['delivery_charge']) && $data['delivery_charge'] !== null && (float) $data['delivery_charge'] !== (float) $order->delivery_charge);
        if ($moneyTouched && in_array($order->status, ['Delivered', 'Returned', 'Cancelled'], true)
            && ! $request->user()?->is_platform_admin) {
            return back()->with('error', __('The money on a :status order is locked and cannot be edited.', ['status' => $order->status]));
        }
        $newDiscount = isset($data['discount']) && $data['discount'] !== null ? (float) $data['discount'] : (float) $order->discount;
        $newDelivery = isset($data['delivery_charge']) && $data['delivery_charge'] !== null ? (float) $data['delivery_charge'] : (float) $order->delivery_charge;
        $newGrand = round((float) $order->subtotal - $newDiscount + $newDelivery, 2);
        if ($moneyTouched) {
            if ($newDiscount > (float) $order->subtotal || $newGrand < 0) {
                return back()->with('error', __('The discount cannot be more than the subtotal.'));
            }
            if ($newAdvance > $newGrand) {
                return back()->with('error', __('The advance cannot be more than the order total.'));
            }
        }

        $oldSource = $order->source;
        // A field the form sent empty was CLEARED by the seller; only a
        // field that never arrived keeps its stored value. (Filtering
        // nulls out made a deleted shipping note come straight back.)
        $presentedNote = $order->activities()->where('kind', 'note')->latest('created_at')->value('text')
            ?? $order->shipping_note ?? $order->delivery_note;
        foreach (['delivery_method', 'delivery_note', 'shipping_note'] as $clearable) {
            if (array_key_exists($clearable, $data)) {
                $order->{$clearable} = $data[$clearable];
            }
        }
        $order->fill(array_filter([
            'source' => $data['source'] ?? null,
            'processing_status' => $data['processing_status'] ?? null,
            'tags' => $data['tags'] ?? null,
            'cross_sale' => array_key_exists('cross_sale', $data) ? (bool) $data['cross_sale'] : null,
            'is_preorder' => array_key_exists('is_preorder', $data) ? (bool) $data['is_preorder'] : null,
        ], fn ($v) => $v !== null));

        if ($advanceTouched) {
            $order->advance = $newAdvance;
            $order->logActivity('action', ($fullForm ? 'Advance set to: ৳' : 'Advance payment recorded: ৳')
                .number_format($fullForm ? $newAdvance : (float) $data['advance_payment'])
                ." by {$request->user()->name}", $request->user());
        }

        // Order-total edits from the detail page (the Discount and
        // Delivery Charge boxes): the grand total always follows the
        // one formula - subtotal - discount + delivery charge.
        $totalsTouched = $moneyTouched;
        if ($totalsTouched) {
            $order->discount = $newDiscount;
            $order->delivery_charge = $newDelivery;
            $order->grand_total = $newGrand;
            $order->logActivity('action', "Order totals edited by {$request->user()->name}: discount ৳{$order->discount}, delivery charge ৳{$order->delivery_charge}", $request->user());
        }
        $order->save();
        if ($advanceTouched) {
            app(\App\Services\FinanceService::class)->syncOrderAdvance($order, $request->user());
        }
        if (($advanceTouched || $totalsTouched) && $order->status === 'Delivered') {
            app(\App\Services\FinanceService::class)->syncOrderDeliveryMoney($order, $request->user());
        }

        if (! empty($data['processing_status'])) {
            $order->logActivity('action', "Processing status set to {$data['processing_status']} by {$request->user()->name}", $request->user());
        }
        if (! empty($data['source']) && $data['source'] !== $oldSource) {
            $order->logActivity('action', "Source changed from {$oldSource} to {$data['source']} by {$request->user()->name}", $request->user());
        }
        // The redesign note box opens on the note already shown, so an
        // unchanged box on an ordinary save is not a new note.
        if (! empty($data['note']) && trim($data['note']) !== trim((string) $presentedNote)) {
            $order->logActivity('note', $data['note'], $request->user());
        }

        return back()->with('success', __('Changes saved'));
    }

    /**
     * Call panel / floating dial pad inline order edit (`POST /orders/{order}`).
     * Accepts `{ address, delivery_area, delivery_charge, items }` from
     * CallPanel / PhoneHost / CallCenterShell without changing design JSX.
     * Prices for catalogue items and totals are always computed server-side.
     */
    public function callPanelUpdate(Request $request, Order $order): RedirectResponse
    {
        if (! $request->hasAny(['address', 'delivery_area', 'items'])) {
            return $this->update($request, $order);
        }
        $this->own($request, $order);
        $data = $request->validate([
            'address' => ['nullable', 'string', 'max:500'],
            'delivery_area' => ['nullable', 'string', 'max:80'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'items' => ['nullable', 'array'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.name' => ['nullable', 'string', 'max:160'],
            'items.*.qty' => ['required_with:items', 'integer', 'min:1', 'max:999'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (in_array($order->status, ['Delivered', 'Returned', 'Cancelled'], true)
            && ! $request->user()?->is_platform_admin) {
            return back()->with('error', __('This order is :status and cannot be edited.', ['status' => $order->status]));
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $data) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (in_array($locked->status, ['Delivered', 'Returned', 'Cancelled'], true)
                    && ! $request->user()?->is_platform_admin) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'status' => __('This order is :status and cannot be edited.', ['status' => $locked->status]),
                    ]);
                }

                if (array_key_exists('address', $data) && $data['address'] !== null) {
                    $locked->customer_address = trim((string) $data['address']);
                    if ($locked->customer) {
                        $locked->customer->update(['address' => $locked->customer_address]);
                    }
                }
                if (array_key_exists('delivery_area', $data) && $data['delivery_area'] !== null) {
                    $locked->area = trim((string) $data['delivery_area']);
                }
                if (array_key_exists('delivery_charge', $data) && $data['delivery_charge'] !== null) {
                    $locked->delivery_charge = max(0.0, (float) $data['delivery_charge']);
                }

                if (! empty($data['items']) && in_array($locked->status, ['Pending', 'Processing'], true)) {
                    $existingItems = $locked->items()->get()->keyBy('id');
                    if ($locked->status === 'Processing') {
                        $this->orders->releaseHeldReservations($locked, 'Released for call panel edit', $request->user());
                    }
                    $keptIds = [];
                    foreach ($data['items'] as $idx => $row) {
                        $line = ! empty($row['id']) ? $existingItems->get((int) $row['id']) : $locked->items()->orderBy('id')->skip($idx)->first();
                        if ($line) {
                            $price = (float) $line->price;
                            if ($line->product_id) {
                                $prod = Product::where('business_id', $locked->business_id)->find($line->product_id);
                                $var = ($prod && $line->variant_id) ? $prod->variants()->find($line->variant_id) : null;
                                if ($prod) {
                                    $price = $var ? (float) $var->effectivePrice() : (float) $prod->effectivePrice();
                                }
                            }
                            $line->update(['qty' => (int) $row['qty'], 'price' => $price]);
                            $keptIds[] = $line->id;
                        } else {
                            $prod = ! empty($row['product_id']) ? Product::where('business_id', $locked->business_id)->find((int) $row['product_id']) : null;
                            $created = $locked->items()->create([
                                'product_id' => $prod?->id,
                                'name' => $prod?->name ?? trim((string) ($row['name'] ?? 'Item')),
                                'sku' => $prod?->sku,
                                'qty' => (int) $row['qty'],
                                'price' => $prod ? (float) $prod->effectivePrice() : max(0.0, (float) ($row['price'] ?? 0)),
                                'cost' => $prod ? $this->orders->lineUnitCost($prod, null) : 0,
                            ]);
                            $keptIds[] = $created->id;
                        }
                    }
                    if ($keptIds !== []) {
                        $locked->items()->whereNotIn('id', $keptIds)->delete();
                    }
                    if ($locked->status === 'Processing') {
                        $fresh = $locked->fresh(['items']);
                        $short = $this->orders->shortagesForReserveMove($fresh);
                        if ($short) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => 'Not enough stock - '.implode('; ', $short),
                            ]);
                        }
                        $this->orders->ensureReserved($fresh, $request->user(), "Reserved after call panel edit on {$locked->invoice_no}");
                    }
                }

                $locked->save();
                $this->recomputeTotals($locked->fresh());
                $locked->logActivity('action', "Order updated from Call Panel by {$request->user()->name}", $request->user());
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            if (array_key_exists('status', $e->errors())) {
                return back()->with('error', collect($e->errors())->flatten()->first());
            }

            return back()->withErrors($e->errors());
        }

        return back()->with('success', __('Changes saved'));
    }

    public function addItem(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        if (! in_array($order->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
            return back()->withErrors(['items' => 'Products can only be added while the order is Pending, Processing, or Ready to Ship']);
        }
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $product = Product::where('business_id', $order->business_id)->where('is_active', true)->find($data['product_id']);
        if (! $product) {
            return back()->withErrors(['items' => 'Product not found']);
        }
        $variant = ! empty($data['variant_id']) ? $product->variants()->find($data['variant_id']) : null;
        if (! empty($data['variant_id']) && ! $variant) {
            return back()->withErrors(['items' => 'Product not found']);
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $product, $variant, $data) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Products can only be added while the order is Pending, Processing, or Ready to Ship',
                    ]);
                }
                // R5 + PREPROD-P0-01 + Note 24: on a reserved order (Processing / Ready to Ship),
                // shortage check, item write, and ensureReserved() run inside one transaction so
                // shortagesForTargets() holds row locks (lockForUpdate).
                $isReservedState = in_array($locked->status, ['Processing', 'Ready to Ship'], true);
                if ($isReservedState) {
                    $short = $this->orders->shortagesForAdditionalItems($locked, [
                        ['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => (int) $data['qty']],
                    ]);
                    if ($short) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => 'Not enough stock - '.implode('; ', $short),
                        ]);
                    }
                }

                $locked->items()->create([
                    'product_id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                    'variant_id' => $variant?->id, 'variant_name' => $variant?->name,
                    'qty' => $data['qty'], 'price' => $variant ? $variant->effectivePrice() : $product->effectivePrice(),
                    'cost' => $this->orders->lineUnitCost($product, $variant),
                ]);
                if ($isReservedState) {
                    $this->orders->ensureReserved($locked->fresh(['items']), $request->user(), "Reserved for product added to {$locked->invoice_no}");
                }
                $this->recomputeTotals($locked->fresh());
                $locked->logActivity('action', "Product added: {$product->name} ×{$data['qty']} by {$request->user()->name}", $request->user());
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', __('Product added to the order'));
    }

    /** The one totals formula, shared by the item line editors. */
    private function recomputeTotals(Order $order): void
    {
        $order->subtotal = max(0.0, round($order->items()->get()->sum(fn ($i) => max(0.0, (float) $i->price) * max(0, (int) $i->qty)), 2));
        $order->delivery_charge = max(0.0, (float) $order->delivery_charge);
        // Item edits shrink the bill under a discount/advance that was
        // legal when taken: clamp the discount first so the grand
        // total stays >= the advance already collected and >= 0, and
        // only if the bill itself fell below the advance cap the
        // advance to the new grand total (Finance re-syncs below).
        $advance = max(0.0, (float) $order->advance);
        $order->discount = min(
            max(0.0, (float) $order->discount),
            (float) $order->subtotal,
            max(0.0, (float) $order->subtotal + (float) $order->delivery_charge - $advance),
        );
        $order->grand_total = max(0.0, round((float) $order->subtotal - (float) $order->discount + (float) $order->delivery_charge, 2));
        $advanceCapped = $advance > (float) $order->grand_total;
        if ($advanceCapped) {
            $order->advance = (float) $order->grand_total;
        }
        $order->save();
        if ($advanceCapped) {
            app(\App\Services\FinanceService::class)->syncOrderAdvance($order->fresh());
        }
    }

    /**
     * Edit one item line's qty / price from the detail page. On a
     * Processing order the reservation is rebuilt around the change
     * with the same exactly-once release + reserve pair addItem uses,
     * inside one locked transaction so reserved stock can never drift.
     */
    public function updateItem(Request $request, Order $order, OrderItem $item): RedirectResponse
    {
        $this->own($request, $order);
        abort_unless($item->order_id === $order->id, 404);
        if (! in_array($order->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
            return back()->withErrors(['items' => 'Products can only be changed while the order is Pending, Processing, or Ready to Ship']);
        }
        $data = $request->validate([
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $item, $data) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $lockedItem = OrderItem::whereKey($item->id)->where('order_id', $locked->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Products can only be changed while the order is Pending, Processing, or Ready to Ship',
                    ]);
                }
                $isReservedState = in_array($locked->status, ['Processing', 'Ready to Ship'], true);
                $delta = (int) $data['qty'] - (int) $lockedItem->qty;
                if ($isReservedState && $delta > 0 && $lockedItem->product_id) {
                    $short = $this->orders->shortagesForAdditionalItems($locked, [
                        ['product_id' => $lockedItem->product_id, 'variant_id' => $lockedItem->variant_id, 'variant_name' => $lockedItem->variant_name, 'qty' => $delta],
                    ]);
                    if ($short) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => 'Not enough stock - '.implode('; ', $short),
                        ]);
                    }
                }
                if ($isReservedState && $delta !== 0) {
                    $this->orders->releaseHeldReservations($locked, 'Released for item edit', $request->user());
                    $lockedItem->update(['qty' => (int) $data['qty'], 'price' => (float) $data['price']]);
                    $this->orders->ensureReserved($locked->fresh(['items']), $request->user(), "Reserved after item edit on {$locked->invoice_no}");
                } else {
                    $lockedItem->update(['qty' => (int) $data['qty'], 'price' => (float) $data['price']]);
                }
                $this->recomputeTotals($locked->fresh());
                $locked->logActivity('action', "Item updated: {$lockedItem->name} ×{$data['qty']} by {$request->user()->name}", $request->user());
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', __('Item updated'));
    }

    /** Remove one item line from the detail page (never the last one). */
    public function destroyItem(Request $request, Order $order, OrderItem $item): RedirectResponse
    {
        $this->own($request, $order);
        abort_unless($item->order_id === $order->id, 404);
        if (! in_array($order->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
            return back()->withErrors(['items' => 'Products can only be removed while the order is Pending, Processing, or Ready to Ship']);
        }
        if ($order->items()->count() <= 1) {
            return back()->withErrors(['items' => 'An order must keep at least one product']);
        }

        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $item) {
                $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, ['Pending', 'Processing', 'Ready to Ship'], true)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'Products can only be removed while the order is Pending, Processing, or Ready to Ship',
                    ]);
                }
                if ($locked->items()->count() <= 1) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => 'An order must keep at least one product',
                    ]);
                }
                $lockedItem = OrderItem::whereKey($item->id)->where('order_id', $locked->id)->lockForUpdate()->firstOrFail();
                $name = $lockedItem->name;
                $isReservedState = in_array($locked->status, ['Processing', 'Ready to Ship'], true);
                if ($isReservedState) {
                    $this->orders->releaseHeldReservations($locked, 'Released for item removal', $request->user());
                    $lockedItem->delete();
                    $this->orders->ensureReserved($locked->fresh(['items']), $request->user(), "Reserved after item removal on {$locked->invoice_no}");
                } else {
                    $lockedItem->delete();
                }
                $this->recomputeTotals($locked->fresh());
                $locked->logActivity('action', "Item removed: {$name} by {$request->user()->name}", $request->user());
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', __('Item removed'));
    }

    public function approve(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        if (! in_array($order->status, ['Pending', 'Incomplete'], true)) {
            return back()->with('success', __('This order is already processed'));
        }
        try {
            $this->orders->approve($order, $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        if ($request->boolean('next')) {
            $nextQuery = Order::where('business_id', $order->business_id)->where('status', 'Pending')
                ->where(fn ($w) => $w->where('source', '!=', 'POS')->orWhereNull('source'));
            if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'archived_at')) {
                $nextQuery->whereNull('archived_at');
            }
            $next = $nextQuery->oldest()->first();
            if ($next) {
                return redirect()->route('orders.show', $next)->with('success', __('Order :invoice approved - next order loaded', ['invoice' => $order->invoice_no]));
            }

            return redirect()->route('orders.index')->with('success', __('Order :invoice approved - no pending orders left', ['invoice' => $order->invoice_no]));
        }

        return back()->with('success', __('Order :invoice approved', ['invoice' => $order->invoice_no]));
    }

    // Bulk status change from the orders list (owner order 2026-12-09):
    // tick several orders, pick a target status, move them all in one
    // go instead of opening each order one by one. Every order moves
    // through the same services the single-order buttons use - Confirm
    // is approve() itself, stock reservation and all - and a move the
    // single flow would refuse (backwards, or out of a settled state)
    // is skipped, never forced. The flash reports both counts.
    public function bulkStatus(Request $request): RedirectResponse
    {
        $biz = $this->businessId($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'status' => ['required', 'in:'.implode(',', array_merge(Order::STATUSES, Order::EXTRA_STATUSES))],
        ]);
        $to = $data['status'];
        // The list dropdown offers every status, but only the moves
        // below have an agreed stock/money meaning. The rest answer in
        // plain words the seller can see, never an invisible
        // validation bounce and never a silent success. (Pending /
        // Incomplete / Pending Return / Pending Cancel / Lost from
        // the list need the owner's transition rules first.)
        if (! in_array($to, Order::LIFECYCLE_STATUSES, true)) {
            return back()->with('error', __('Orders cannot be moved to :status from the order list yet.', ['status' => $to]));
        }
        $orders = Order::where('business_id', $biz)->whereIn('id', $data['ids'])->get();

        $moved = 0;
        $skipped = 0;
        $firstError = null;
        foreach ($orders as $order) {
            $from = $order->status;
            if ($from === $to) {
                $skipped++;
                continue;
            }
            try {
                if ($to === 'Processing' && in_array($from, ['Pending', 'Incomplete'], true)) {
                    $this->orders->approve($order, $request->user());
                } else {
                    $allowedFrom = [
                        'Pending' => ['Processing', 'Ready to Ship', 'Incomplete', 'Cancelled'],
                        'Incomplete' => ['Pending', 'Processing', 'Ready to Ship', 'Cancelled'],
                        'Processing' => ['Ready to Ship', 'Cancelled'],
                        'Ready to Ship' => ['Pending', 'Incomplete', 'Processing', 'Cancelled'],
                        'Shipped' => ['Processing', 'Ready to Ship'],
                        'Delivered' => ['Processing', 'Ready to Ship', 'Shipped'],
                        'Returned' => ['Shipped', 'Delivered'],
                        'Cancelled' => ['Pending', 'Incomplete', 'Processing', 'Ready to Ship', 'Shipped'],
                    ][$to] ?? [];
                    if (! in_array($from, $allowedFrom, true)) {
                        $skipped++;
                        continue;
                    }
                    $this->orders->changeStatus($order, $to, $request->user(), $to === 'Cancelled' ? 'Customer Request' : 'Bulk status change');
                }
                $moved++;
            } catch (\Illuminate\Validation\ValidationException $e) {
                $skipped++;
                $firstError ??= collect($e->errors())->flatten()->first();
            }
        }
        // Ids that are not this shop's orders count as skipped too.
        $skipped += count($data['ids']) - $orders->count();

        if ($moved === 0) {
            return back()->with('error', $firstError ?? __('None of the selected orders could be moved to :status.', ['status' => $to]));
        }

        $message = __(':moved orders moved to :status', ['moved' => $moved, 'status' => $to]);
        if ($skipped > 0) {
            $message .= ' · '.__(':skipped skipped', ['skipped' => $skipped]);
            if ($firstError) {
                $message .= ' ('.$firstError.')';
            }
        }

        return back()->with('success', $message);
    }

    public function sendSms(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        $type = $request->validate(['type' => ['required', 'in:reminder,advance,confirm']])['type'];
        $biz = $order->business_id;
        $label = ['reminder' => 'Reminder SMS', 'advance' => 'Advance SMS', 'confirm' => 'Confirmation SMS'][$type];

        $template = MessageTemplate::where('business_id', $biz)->where('key', $type)->first();
        // Substitute the FULL placeholder set the templates use - the
        // automation substitutes {phone} from the shop contact number,
        // and the seeded reminder/advance bodies also carry {phone} /
        // {number}; leaving them raw sent literal braces to customers
        // (who were charged for the send).
        $contact = $this->settings->shopContact($biz, 'mobile');
        // The order page's third button (Send Confirmation SMS) had no
        // backend type at all. A shop template keyed 'confirm' wins;
        // otherwise the automation defaults / this plain confirmation
        // body are used, so an empty template never sends a blank SMS.
        $body = $template?->body ?: (\App\Services\AutomationService::DEFAULT_BODIES[$type]
            ?? 'আপনার order {invoice} confirm হয়েছে। মোট ৳{amount}। ধন্যবাদ - {shop}');
        $rendered = strtr($body, [
            '{name}' => $order->customer_name, '{invoice}' => $order->invoice_no,
            '{amount}' => number_format((float) $order->grand_total), '{advance}' => number_format(max(100, (float) $order->due)),
            '{shop}' => $this->settings->shopName($biz),
            '{phone}' => $contact, '{number}' => $contact,
            '{courier}' => $order->delivery_method ?: 'Courier', '{cn}' => $order->consignment_id ?: $order->tracking_id ?: '',
            '{product}' => $order->items->first()?->name ?? '',
        ]);

        // A real send through the one SMS service, under the same flow keys
        // the automation uses — so the do-not-send list, the frequency caps
        // (reminder is a marketing flow) and the prepaid balance all apply,
        // and the attempt lands in sms_logs. The old code only wrote a
        // timeline note and sent nothing.
        $log = app(\App\Services\SmsService::class)->send($biz, $order->customer_phone, $rendered, [
            'type' => 'automation', 'key' => $type, 'label' => $label, 'ref' => $order->invoice_no,
        ], $order->customer_id);

        if ($log->status === 'sent') {
            $order->logActivity('sms', "{$label} sent to customer - \"{$rendered}\"", $request->user());

            return back()->with('success', __(':label sent', ['label' => $label]));
        }

        $reason = match ($log->status) {
            'skipped_dnd' => 'customer is on the do-not-send list',
            'skipped_cap' => 'SMS limit reached for this customer',
            default => $log->error ?: 'SMS could not be sent',
        };
        $order->logActivity('sms', "{$label} not sent - {$reason}", $request->user());

        return back()->with('error', __(':label not sent - :reason', ['label' => $label, 'reason' => $reason]));
    }

    public function block(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        $type = $request->validate(['type' => ['required', 'in:ip,phone,device']])['type'];
        $value = $type === 'phone' ? $order->customer_phone : ($type === 'ip' ? $order->ip : $order->device);
        if (! filled($value)) {
            // Blocking the literal word "unknown" protected nobody and
            // still flashed success.
            return back()->with('error', __('This order has no :type recorded, so there is nothing to block.', ['type' => $type === 'ip' ? 'IP address' : $type]));
        }
        \App\Models\IpPhoneBlock::firstOrCreate(
            ['business_id' => $order->business_id, 'type' => $type, 'value' => $value],
            ['reason' => "Blocked from order {$order->invoice_no}", 'added_by' => $request->user()->name]
        );
        if ($type === 'phone') {
            \App\Models\Customer::where('business_id', $order->business_id)->where('phone', $order->customer_phone)
                ->update(['is_blacklisted' => true]);
        }
        $order->logActivity('action', ucfirst($type)." blocked by {$request->user()->name}", $request->user());

        return back()->with('success', __(':type blocked', ['type' => ucfirst($type)]));
    }

    /**
     * Refund a cancelled or returned order's collected advance. The money
     * sat in Finance as ordinary income until now; this posts the one
     * reversing expense entry (FinanceService::refundOrderAdvance,
     * idempotent per order). Y3-F4: a RETURNED order's advance is the
     * customer's money in exactly the same way - forcing staff to
     * re-label the return as a cancellation first corrupted the
     * return-rate figures every report derives from order status.
     */
    public function refundAdvance(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        if (! in_array($order->status, ['Cancelled', 'Returned'], true)) {
            return back()->with('error', __('Only a cancelled or returned order can have its advance refunded.'));
        }
        try {
            $txn = app(\App\Services\FinanceService::class)->refundOrderAdvance($order, $request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\RuntimeException $e) {
            // Month-lock message from FinanceService is explicitly user-facing;
            // any unexpected runtime failure is masked via UserError (Q3-004).
            if (str_contains($e->getMessage(), 'month is already closed')) {
                return back()->with('error', $e->getMessage());
            }

            return back()->with('error', \App\Support\UserError::report(
                $e,
                'orders.refundAdvance',
                'অগ্রিম টাকা ফেরত সম্পন্ন করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।',
                ['order_id' => $order->id, 'business_id' => $order->business_id]
            ));
        } catch (\Throwable $e) {
            return back()->with('error', \App\Support\UserError::report(
                $e,
                'orders.refundAdvance',
                'অগ্রিম টাকা ফেরত সম্পন্ন করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।',
                ['order_id' => $order->id, 'business_id' => $order->business_id]
            ));
        }
        if ($txn->wasRecentlyCreated) {
            $order->logActivity('action', 'Advance refunded: ৳'.number_format((float) $txn->amount)." by {$request->user()->name}", $request->user());
        }

        return back()->with('success', __('Advance refunded for order :invoice', ['invoice' => $order->invoice_no]));
    }

    /** Manual archive: a Delivered order leaves the default list now. */
    public function archive(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        if ($order->status !== 'Delivered') {
            return back()->with('error', __('Only a Delivered order can be archived.'));
        }
        app(\App\Services\OrderArchiveService::class)->archive($order);

        return back()->with('success', __('Order :invoice archived', ['invoice' => $order->invoice_no]));
    }

    public function unarchive(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        app(\App\Services\OrderArchiveService::class)->unarchive($order);

        return back()->with('success', __('Order :invoice moved back to the order list', ['invoice' => $order->invoice_no]));
    }

    public function destroy(Request $request, Order $order): RedirectResponse
    {
        $this->own($request, $order);
        // S-F9: an order that has entered fulfilment or settled money
        // must not vanish - Finance revenue/cost/profit are computed
        // from the orders table, so deleting a Delivered order silently
        // rewrote reported history, and deleting a Shipped order erased
        // a parcel that is physically with the courier. Deletable:
        // Pending, Incomplete, Processing (Ready to Ship, not yet with
        // a courier) and Cancelled. A Processing order's stock
        // reservation is released below; points are never refunded
        // (owner rule - a point is gone once the order entered).
        // Deleting a WooCommerce order is local only: nothing is sent
        // to the seller's Woo site, and the external_orders row stays
        // as a tombstone so a later Woo update cannot resurrect it.
        if (! in_array($order->status, ['Pending', 'Incomplete', 'Processing', 'Cancelled'], true)
            || in_array($order->booking_status, ['booked', 'sending', 'queued'], true)) {
            return back()->with('error', __('This order cannot be deleted. Shipped, Delivered, Returned or courier-booked orders stay for the money and courier record.'));
        }
        $reason = (string) $request->input('reason', 'Deleted by staff');
        $order->load('items');
        $invoice = $order->invoice_no;
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $reason) {
            DeletionLog::create(['business_id' => $order->business_id, 'order_ref' => $order->invoice_no,
                'deleted_by' => $request->user()->name, 'reason' => $reason,
                // Snapshot so Settings -> Deletion Logs can restore the
                // order, its items and its Woo link.
                'snapshot' => ['order' => $order->getAttributes(),
                    'items' => $order->items->map->getAttributes()->all(),
                    'external_orders' => \Illuminate\Support\Facades\DB::table('external_orders')
                        ->where('order_id', $order->id)->get()->map(fn ($r) => (array) $r)->all()]]);
            $this->orders->releaseHeldReservations($order, 'Released on delete', $request->user());
            $fin = app(\App\Services\FinanceService::class);
            if ((float) $order->advance > 0 && ! $fin->advanceRefunded($order)) {
                $order->advance = 0;
                $fin->syncOrderAdvance($order, $request->user());
            }
            $order->delete();
        });

        return redirect()->route('orders.index')->with('success', __('Order :invoice deleted', ['invoice' => $invoice]));
    }

    /**
     * Standalone phone-number Fraud Check API (Central-First -> Authorized Seller Steadfast Fallback).
     * Completely independent of parcel booking, shipment tracking, or credential-owner history.
     * Never exposes credential-owner identity, keys, or raw upstream errors.
     */
    public function fraudCheck(Request $request): \Illuminate\Http\JsonResponse
    {
        $biz = $this->businessId($request);
        $rawPhone = (string) $request->input('phone', '');
        $fresh = $request->boolean('fresh', false);

        $fraudSvc = app(\App\Services\FraudCheckerService::class);
        $phoneCheck = $fraudSvc->validatePhoneNumber($rawPhone);
        if (! $phoneCheck['valid']) {
            return response()->json([
                'ok' => false,
                'status' => 'invalid_input',
                'error_code' => $phoneCheck['error_code'],
                'message' => $phoneCheck['message'],
            ], 422);
        }

        if ($fresh) {
            \Illuminate\Support\Facades\Cache::forget('fraudnet:central:' . $biz . ':' . $phoneCheck['normalized']);
        }

        $summary = $this->fraud->forPhone($biz, $phoneCheck['normalized'], deferNetwork: false);
        $unavailable = (bool) ($summary['fraud_unavailable'] ?? false);

        return response()->json([
            'ok' => ! $unavailable,
            'status' => $unavailable ? 'unavailable' : ($summary['rate'] !== null ? 'checked' : 'no_records'),
            'phone' => $phoneCheck['normalized'],
            'rate' => $summary['rate'],
            'verdict' => $summary['verdict'],
            'note' => $summary['note'],
            'orders' => $summary['orders'],
            'delivered' => $summary['delivered'],
            'returned' => $summary['returned'],
            'blocked' => (bool) ($summary['blocked'] ?? false),
            'network' => $summary['network'] ?? [],
            'headline' => $summary['headline'] ?? 'history',
            'unavailable' => $unavailable,
            'message' => $unavailable ? ($summary['fraud_unavailable_message'] ?? \App\Services\FraudCheckerService::UNAVAILABLE_MESSAGE) : null,
        ], $unavailable ? 503 : 200);
    }

    public function invoice(Request $request, Order $order): Response
    {
        $this->own($request, $order);
        $order->load('items');
        // Counter money on the receipt, net by method (a refund comes
        // off its method), so the printed lines foot to what was
        // actually collected. The design already draws order.payments;
        // nothing ever sent them, so split sales printed one label.
        $payments = \Illuminate\Support\Facades\Schema::hasTable('pos_payments')
            ? \App\Models\PosPayment::where('order_id', $order->id)->orderBy('id')->get()
                ->groupBy('method')
                ->map(fn ($lines, $m) => ['method' => $m,
                    'amount' => round($lines->sum(fn ($l) => $l->kind === 'refund' ? -(float) $l->amount : (float) $l->amount), 2),
                    'reference' => $lines->pluck('reference')->filter()->implode(', ') ?: null])
                ->filter(fn ($l) => $l['amount'] > 0)->values()->all()
            : [];
        // Settings stores t80/t58/thermal; the print screen's paper keys
        // are 80mm/58mm/label, so map them accurately.
        $template = (string) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.template", 'invoice.template', 'a4');
        $template = ['t80' => '80mm', 'thermal' => 'label', 't58' => '58mm'][$template] ?? $template;

        return Inertia::render('Orders/Invoice', [
            'order' => [...$this->row($order),
                'subtotal' => (float) $order->subtotal, 'discount' => (float) $order->discount,
                'delivery_charge' => (float) $order->delivery_charge, 'advance' => (float) $order->advance,
                'due' => $order->due, 'payment_method' => $order->payment_method, 'payments' => $payments],
            'business' => [
                'name' => $this->settings->shopName($order->business_id),
                'mobile' => $this->settings->shopContact($order->business_id, 'mobile'),
                'address' => $this->settings->shopContact($order->business_id, 'address'),
                'logo' => (string) $this->settings->bizGet($order->business_id, "business.{$order->business_id}.logo", 'business.logo', ''),
            ],
            'template' => $template,
            'showSku' => (bool) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.show_sku", 'invoice.show_sku', true),
            'templateOptions' => [
                'showLogo' => (bool) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.show_logo", 'invoice.show_logo', true),
                'showPhone' => (bool) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.show_phone", 'invoice.show_phone', true),
                'showBarcode' => (bool) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.show_barcode", 'invoice.show_barcode', true),
                'headerNote' => (string) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.header_note", 'invoice.header_note', ''),
                'footerNote' => (string) $this->settings->bizGet($order->business_id, "invoice.{$order->business_id}.footer_note", 'invoice.footer_note', ''),
            ],
        ]);
    }
}
