<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use App\Models\OrderActivity;
use App\Services\OrderService;
use App\Services\PhoneNormalizer;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Support\DhakaTime;

class OrderToolsController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly SettingsService $settings,
    ) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    // ---------- Auto Pick ----------

    /**
     * The ONE Auto Pick queue definition, counts and next-order alike
     * (they used to drift): this shop, Pending/Incomplete, never POS
     * counter sales, never archived, never imported history. No claim
     * lock yet - orders has no picked_by/picked_at column, and adding
     * one with expiry rules is a migration round of its own (documented
     * pending); two staff can still open the same order.
     */
    private function autopickQueue(int $biz, string $status)
    {
        $q = Order::where('business_id', $biz)->whereIn('status', ['Pending', 'Incomplete'])
            ->where(fn ($w) => $w->where('source', '!=', 'POS')->orWhereNull('source'));
        if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'archived_at')) {
            $q->whereNull('archived_at');
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('orders', 'is_history')) {
            $q->where(fn ($w) => $w->where('is_history', false)->orWhereNull('is_history'));
        }
        $status === 'Processing'
            ? $q->where(fn ($x) => $x->whereNull('processing_status')->orWhere('processing_status', 'Processing'))
            : $q->where('processing_status', $status);

        return $q;
    }

    public function autopick(Request $request): Response
    {
        $biz = $this->biz($request);
        $queues = [];
        foreach (Order::PROCESSING_STATUSES as $s) {
            $queues[] = ['status' => $s, 'count' => $this->autopickQueue($biz, $s)->count()];
        }
        // Approvals are counted from the status history — the one
        // canonical record of an approval since the duplicate activity
        // row was removed (Round 2 finding 8).
        $today = \App\Models\OrderStatusHistory::whereIn('order_id', Order::where('business_id', $biz)->select('id'))
            ->where('note', 'Approved')->where('to_status', 'Processing')->whereDate('created_at', today())
            // By user id (two staff can share a name); legacy rows with no
            // actor_id still count by their stamped name.
            ->where(fn ($w) => $w->where('actor_id', $request->user()->id)
                ->orWhere(fn ($x) => $x->whereNull('actor_id')->where('actor_name', $request->user()->name)))
            ->count();

        return Inertia::render('Orders/AutoPick', [
            'queues' => $queues,
            'autoOpen' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.autopick_auto_open", 'orders.autopick_auto_open', true),
            'myToday' => $today,
        ]);
    }

    public function autopickNext(Request $request, string $status): RedirectResponse
    {
        abort_unless(in_array($status, Order::PROCESSING_STATUSES, true), 404);
        $order = $this->autopickQueue($this->biz($request), $status)->oldest()->first();
        if (! $order) {
            return back()->with('success', __('That queue is empty'));
        }

        return redirect()->route('orders.show', $order);
    }

    public function autopickToggle(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->settings->set("orders.{$biz}.autopick_auto_open", $request->boolean('enabled'), $request->user()->id);

        return back();
    }

    // ---------- Auto Call Center ----------
    public function autocall(Request $request): Response
    {
        $biz = $this->biz($request);
        $today = CallLog::where('business_id', $biz)->whereDate('created_at', today());

        return Inertia::render('Orders/AutoCall', [
            'stats' => [
                'calls_today' => (clone $today)->count(),
                'verified' => (clone $today)->where('outcome', 'verified')->count(),
                'failed' => (clone $today)->whereIn('outcome', ['failed', 'no_answer', 'phone_off', 'wrong_number'])->count(),
                'minutes' => (int) (clone $today)->sum('minutes'),
                'waiting' => Order::where('business_id', $biz)->where('status', 'Pending')->count(),
                'balance' => (float) $this->settings->bizGet($biz, "autocall.{$biz}.balance", "autocall.{$biz}.balance", 0),
            ],
            'waitingOrders' => Order::where('business_id', $biz)->where('status', 'Pending')->oldest()
                ->get()->map(fn ($o) => ['id' => $o->id, 'invoice' => $o->invoice_no, 'name' => $o->customer_name, 'phone' => $o->customer_phone, 'total' => (float) $o->grand_total]),
            'logs' => CallLog::where('business_id', $biz)->latest('created_at')->limit(20)->get()
                ->map(fn ($l) => ['phone' => $l->phone, 'staff' => $l->staff_name, 'outcome' => $l->outcome, 'minutes' => $l->minutes, 'time' => DhakaTime::fmt($l->created_at, 'h:i A')]),
        ]);
    }

    public function autocallLog(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'order_id' => ['nullable', 'integer'],
            'phone' => ['required', 'string', 'max:25'],
            'outcome' => ['required', 'in:verified,no_answer,phone_off,wrong_number,failed'],
            'minutes' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);
        $biz = $this->biz($request);
        if (! empty($data['order_id'])) {
            abort_unless(Order::where('business_id', $biz)->whereKey($data['order_id'])->exists(), 404);
        }
        CallLog::create(['business_id' => $biz, 'order_id' => $data['order_id'] ?? null, 'source' => 'manual',
            'phone' => PhoneNormalizer::normalize($data['phone']), 'staff_name' => $request->user()->name,
            'outcome' => $data['outcome'], 'minutes' => $data['minutes'] ?? 1]);
        if (! empty($data['order_id'])) {
            $order = Order::where('business_id', $biz)->find($data['order_id']);
            if ($order) {
                $order->auto_call_status = $data['outcome'] === 'verified' ? 'verified' : 'failed';
                $order->save();
                $order->logActivity('action', "Call logged by {$request->user()->name} - outcome: {$data['outcome']}", $request->user());
            }
        }
        // Admin-logged calls never debit a shop's call balance.
        if (! $request->user()->isPlatformAdmin()) \Illuminate\Support\Facades\Cache::lock('pbx-money', 15)->block(8, function () use ($biz, $data, $request) {
            $balance = (float) $this->settings->bizGet($biz, "autocall.{$biz}.balance", "autocall.{$biz}.balance", 0);
            $this->settings->set("autocall.{$biz}.balance", max(0, $balance - (float) ($data['minutes'] ?? 1) * 1.0), $request->user()->id);
        });

        return back()->with('success', __('Call outcome logged'));
    }

    // ---------- Block List ----------
    public function blocklist(Request $request): Response
    {
        $biz = $this->biz($request);
        $blocks = IpPhoneBlock::where('business_id', $biz)->latest()->get()
            ->map(fn ($b) => ['id' => $b->id, 'type' => $b->type, 'value' => $b->value, 'reason' => $b->reason,
                'added_by' => $b->added_by, 'blocked_at' => DhakaTime::fmt($b->created_at, 'd M Y, h:i A'),
                'expires' => $b->expires_at?->format('d M Y'), 'expired' => $b->expires_at && $b->expires_at->isPast()]);

        return Inertia::render('Orders/BlockList', ['blocks' => $blocks]);
    }

    public function blockStore(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:ip,phone,device'],
            'value' => ['required', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:160'],
            'expires_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $value = $data['type'] === 'phone' ? PhoneNormalizer::normalize($data['value']) : $data['value'];
        IpPhoneBlock::firstOrCreate(
            ['business_id' => $this->biz($request), 'type' => $data['type'], 'value' => $value],
            ['reason' => $data['reason'] ?? null, 'added_by' => $request->user()->name,
                'expires_at' => ! empty($data['expires_days']) ? now()->addDays($data['expires_days']) : null]
        );

        return back()->with('success', __('Blocked'));
    }

    public function blockDestroy(Request $request, IpPhoneBlock $block): RedirectResponse
    {
        abort_unless($block->business_id === $this->biz($request), 404);
        if ($block->type === 'phone') {
            \App\Models\Customer::where('business_id', $block->business_id)->where('phone', $block->value)
                ->update(['is_blacklisted' => false]);
        }
        $block->delete();

        return back()->with('success', __('Unblocked'));
    }

    public function blockCleanup(Request $request): RedirectResponse
    {
        $n = IpPhoneBlock::where('business_id', $this->biz($request))
            ->whereNotNull('expires_at')->where('expires_at', '<', now())->delete();

        return back()->with('success', __(':count expired entries removed', ['count' => $n]));
    }

    // ---------- Preorders ----------
    public function preorders(Request $request): Response
    {
        $biz = $this->biz($request);
        $tab = $request->query('tab', 'all');
        $reason = (string) $request->query('reason', '');
        $code = trim((string) $request->query('code', ''));
        $q = Order::where('business_id', $biz)->where('is_preorder', true)->with('items')->latest();
        if ($tab === 'notified') {
            $q->where('preorder_notified', true);
        } elseif ($tab === 'pending') {
            $q->where('preorder_notified', false);
        }
        if ($reason !== '') {
            $q->where('preorder_reason', $reason);
        }
        if ($code !== '') {
            $q->whereHas('items', fn ($x) => $x->where('sku', 'like', "%{$code}%")->orWhere('name', 'like', "%{$code}%"));
        }
        $counts = [
            'all' => Order::where('business_id', $biz)->where('is_preorder', true)->count(),
            'notified' => Order::where('business_id', $biz)->where('is_preorder', true)->where('preorder_notified', true)->count(),
            'pending' => Order::where('business_id', $biz)->where('is_preorder', true)->where('preorder_notified', false)->count(),
        ];

        return Inertia::render('Orders/Preorders', [
            'orders' => $q->get()->map(fn ($o) => ['id' => $o->id, 'invoice' => $o->invoice_no, 'name' => $o->customer_name,
                'phone' => $o->customer_phone, 'items_text' => $o->items->map(fn ($i) => $i->name)->implode(', '),
                'reason' => $o->preorder_reason, 'notify_date' => $o->notify_date?->format('d M Y'),
                'notified' => (bool) $o->preorder_notified, 'status' => $o->status, 'total' => (float) $o->grand_total]),
            'counts' => $counts, 'tab' => $tab,
            'reasons' => Order::where('business_id', $biz)->where('is_preorder', true)
                ->whereNotNull('preorder_reason')->distinct()->pluck('preorder_reason')->filter()->values(),
            'filters' => ['reason' => $reason, 'code' => $code],
        ]);
    }

    public function preorderNotify(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->business_id === $this->biz($request), 404);
        $biz = $order->business_id;

        // A real send through the one SMS service, under the seller's own
        // gateway config and prepaid balance (SmsService::send never uses
        // the platform's OTP config for customer messages). There is no
        // dedicated preorder template, so the body is the standard order
        // notification template ('thankyou'), filled with the same
        // substitution the automation uses. The notified flag, the
        // activity line and the success flash are written ONLY when the
        // SMS actually goes out - the old code flipped the flag and
        // claimed a notification that was never sent.
        $automation = app(\App\Services\AutomationService::class);
        $contact = $this->settings->shopContact($biz, 'mobile');
        $body = $automation->fill($automation->body($biz, 'thankyou'), [
            'name' => $order->customer_name, 'invoice' => $order->invoice_no,
            'phone' => $contact, 'number' => $contact,
            'shop' => $this->settings->shopName($biz),
        ]);
        $log = app(\App\Services\SmsService::class)->send($biz, $order->customer_phone, $body, [
            'type' => 'automation', 'key' => 'preorder_notify', 'label' => 'Preorder notification', 'ref' => $order->invoice_no,
        ], $order->customer_id);

        if ($log->status !== 'sent') {
            $reason = match ($log->status) {
                'skipped_dnd' => 'customer is on the do-not-send list',
                'skipped_cap' => 'SMS limit reached for this customer',
                default => $log->error ?: 'SMS could not be sent',
            };
            $order->logActivity('sms', "Preorder notification not sent - {$reason}", $request->user());

            return back()->with('error', __('Notification SMS could not be sent - :reason', ['reason' => $reason]));
        }

        $order->preorder_notified = true;
        $order->notify_date = now()->toDateString();
        $order->save();
        $order->logActivity('sms', "Preorder notification sent to customer by {$request->user()->name}", $request->user());

        return back()->with('success', __('Customer notified'));
    }

    // ---------- Orders Dashboard (report) ----------
    public function dashboard(Request $request): Response
    {
        $biz = $this->biz($request);
        $f = $request->only(['source', 'status', 'from', 'to', 'search', 'district', 'taken_by',
            'product', 'courier', 'payment_status', 'processing_status', 'tag']);
        $hasFilter = collect($f)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
        $result = null;
        if ($hasFilter) {
            $q = Order::where('business_id', $biz);
            $this->applyDashboardFilters($q, $f);
            $orders = $q->get();
            $result = [
                'total' => $orders->count(),
                // Revenue is Delivered-only everywhere (Dashboard money(),
                // Finance) — one definition for the word. The booked value
                // of the same selection rides along under its own name.
                'revenue' => (float) $orders->where('status', 'Delivered')->sum('grand_total'),
                'booked' => (float) $orders->whereNotIn('status', ['Cancelled'])->sum('grand_total'),
                'breakdown' => $orders->groupBy('status')->map(fn ($g) => $g->count()),
            ];
        }

        return Inertia::render('Orders/Dashboard', [
            'filters' => $f, 'hasFilter' => $hasFilter, 'result' => $result,
            'sources' => \App\Models\OrderSource::where('business_id', $biz)->orderBy('sort')->get(['code', 'label']),
            'statuses' => array_merge(Order::STATUSES, Order::EXTRA_STATUSES),
            'couriers' => app(\App\Services\DeliveryMethodList::class)->forBusiness($biz),
            'processingStatuses' => Order::PROCESSING_STATUSES,
        ]);
    }

    private function applyDashboardFilters($q, array $f): void
    {
        if (! empty($f['source'])) $q->where('source', $f['source']);
        if (! empty($f['status'])) $q->where('status', $f['status']);
        if (! empty($f['from'])) $q->whereDate('created_at', '>=', $f['from']);
        if (! empty($f['to'])) $q->whereDate('created_at', '<=', $f['to']);
        if (! empty($f['search'])) $q->where('invoice_no', 'like', '%'.$f['search'].'%');
        if (! empty($f['district'])) $q->where('district', $f['district']);
        if (! empty($f['taken_by'])) $q->where('taken_by', $f['taken_by']);
        if (! empty($f['product'])) $q->whereHas('items', fn ($x) => $x->where('name', 'like', '%'.$f['product'].'%')->orWhere('sku', 'like', '%'.$f['product'].'%'));
        if (! empty($f['courier'])) $q->where('delivery_method', 'like', $f['courier'].'%');
        if (! empty($f['processing_status'])) $q->where('processing_status', $f['processing_status']);
        if (! empty($f['tag'])) $q->where('tags', 'like', '%"'.$f['tag'].'"%');
        if (($f['payment_status'] ?? '') === 'full') $q->whereRaw('advance >= grand_total')->where('grand_total', '>', 0);
        if (($f['payment_status'] ?? '') === 'partial') $q->whereRaw('advance > 0')->whereRaw('advance < grand_total');
        if (($f['payment_status'] ?? '') === 'none') $q->whereRaw('advance <= 0');
    }

    public function dashboardExport(Request $request)
    {
        $biz = $this->biz($request);
        $f = $request->only(['source', 'status', 'from', 'to', 'search', 'district', 'taken_by',
            'product', 'courier', 'payment_status', 'processing_status', 'tag']);
        $q = Order::where('business_id', $biz)->with(['items', 'processor'])->latest();
        $this->applyDashboardFilters($q, $f);
        $orders = $q->limit(5000)->get();

        return response()->streamDownload(function () use ($orders) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Invoice', 'Date', 'Customer', 'Phone', 'District', 'Source', 'Status', 'Delivery Method', 'Items', 'Advance', 'Due', 'Grand Total', 'Taken By', 'Processed By']);
            foreach ($orders as $o) {
                fputcsv($out, [$o->invoice_no, $o->created_at?->format('d M Y h:i A'), $o->customer_name, $o->customer_phone,
                    $o->district, $o->source, $o->status, $o->delivery_method,
                    $o->items->map(fn ($i) => $i->name.($i->qty > 1 ? " x{$i->qty}" : ''))->implode(', '),
                    $o->advance, $o->due, $o->grand_total, $o->taken_by, $o->processor?->name]);
            }
            fclose($out);
        }, 'orders-report.csv', ['Content-Type' => 'text/csv']);
    }

    // ---------- Super Edit ----------
    // Gate (ধাপ ১): the shop's owner, or the platform admin as a support
    // tool across shops. ধাপ ৪ turns this into the split orders.super_edit
    // permission tick; owner-or-platform is the gate until then.
    private function superEditGate(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && ($user->isPlatformAdmin() || $user->isShopOwner()), 403);
    }

    public function superEdit(Request $request): Response
    {
        $this->superEditGate($request);
        $user = $request->user();
        $biz = $this->biz($request);
        $order = null;
        if ($invoice = $request->query('invoice')) {
            $found = Order::where('invoice_no', strtoupper(trim($invoice)))
                ->when(! $user->isPlatformAdmin(), fn ($q) => $q->where('business_id', $biz))
                ->with('items')->first();
            if ($found) {
                $order = ['id' => $found->id, 'invoice' => $found->invoice_no, 'name' => $found->customer_name,
                    'phone' => $found->customer_phone, 'status' => $found->status, 'total' => (float) $found->grand_total,
                    'items_text' => $found->items->map(fn ($i) => $i->name)->implode(', ')];
            }
        }
        $recent = OrderActivity::where('kind', 'super_edit')
            ->when(! $user->isPlatformAdmin(), fn ($q) => $q->whereHas('order', fn ($o) => $o->where('business_id', $biz)))
            ->latest('created_at')->limit(15)->get()
            ->map(fn ($a) => ['text' => $a->text, 'time' => DhakaTime::fmt($a->created_at, 'd M, h:i A'), 'by' => $a->actor_name]);

        return Inertia::render('Orders/SuperEdit', [
            'order' => $order, 'searched' => $request->query('invoice'),
            'statuses' => array_merge(Order::STATUSES, Order::EXTRA_STATUSES), 'recent' => $recent,
        ]);
    }

    public function superEditSave(Request $request, Order $order): RedirectResponse
    {
        $this->superEditGate($request);
        abort_unless($request->user()->isPlatformAdmin() || $order->business_id === $this->biz($request), 404);
        // R9: only a real status may be written (OrderService::changeStatus
        // enforces the same list at the choke point for every caller).
        $to = $request->validate(['status' => ['required', 'string', Rule::in(array_merge(Order::STATUSES, Order::EXTRA_STATUSES))]])['status'];
        $from = $order->status;
        $this->orders->changeStatus($order, $to, $request->user(), 'Super Edit override');
        $order->logActivity('super_edit', "Super Edit by {$request->user()->name}: status {$from} → {$to} on {$order->invoice_no}", $request->user(),
            ['before' => $from, 'after' => $to]);

        return redirect()->route('orders.superedit', ['invoice' => $order->invoice_no])->with('success', __('Override saved'));
    }
}
