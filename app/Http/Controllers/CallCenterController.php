<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\DhakaTime;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Call Center module (M8 UI layer).
 *
 * The pages mirror the owner's Call Center prototype (v5) exactly; the
 * data is the shop's real call history - the CallLog rows written by
 * the Auto Call Center and by staff logging PBX call outcomes here.
 * "PBX configured" has ONE meaning everywhere (order list cell, setup
 * checklist, integration tab): a PBX number is saved for the shop.
 */
class CallCenterController extends Controller
{
    /** Outcomes where the customer did not talk to anyone. */
    public const MISSED = ['no_answer', 'phone_off'];

    public const OUTCOME_LABELS = [
        'verified' => 'Talked',
        'no_answer' => 'No answer',
        'phone_off' => 'Phone off',
        'wrong_number' => 'Wrong number',
        'failed' => 'Failed',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /** The shop's PBX configuration, read the same way by every page. */
    public function pbxConfig(int $biz): array
    {
        $number = trim((string) $this->settings->bizGet($biz, "pbx.{$biz}.number", 'pbx.number', ''));
        $staffId = $this->settings->bizGet($biz, "pbx.{$biz}.staff_id", 'pbx.staff_id', null);

        return [
            'configured' => $number !== '',
            'number' => $number,
            'staff_id' => $staffId !== null && $staffId !== '' ? (int) $staffId : null,
            'ring_mode' => (string) $this->settings->bizGet($biz, "pbx.{$biz}.ring_mode", 'pbx.ring_mode', 'one_by_one'),
            // One call balance for the whole shop - the same balance the Auto
            // Call Center tops up and spends (autocall.{biz}.balance).
            'balance' => (float) $this->settings->bizGet($biz, "autocall.{$biz}.balance", 'autocall.balance', 0),
        ];
    }

    /** The single "is PBX configured" test, shared with the order list. */
    public static function pbxConfigured(SettingsService $settings, int $biz): bool
    {
        return trim((string) $settings->bizGet($biz, "pbx.{$biz}.number", 'pbx.number', '')) !== '';
    }

    /**
     * Phones still waiting for a call back: the LATEST call on the
     * phone went unanswered and nobody has talked to them since.
     * Returns one row per phone, longest-waiting first.
     */
    public static function pendingCallbacks(int $biz, ?int $limit = null): array
    {
        $logs = CallLog::where('business_id', $biz)->latest('created_at')->limit(500)->get();
        $byPhone = [];
        foreach ($logs as $l) {
            $byPhone[$l->phone][] = $l;
        }
        $rows = [];
        foreach ($byPhone as $phone => $list) {
            $latest = $list[0];
            if (! in_array($latest->outcome, self::MISSED, true)) {
                continue;
            }
            $order = $latest->order_id
                ? Order::where('business_id', $biz)->find($latest->order_id)
                : Order::where('business_id', $biz)->where('customer_phone', $phone)->latest()->first();
            $rows[] = [
                'phone' => $phone,
                'name' => $order?->customer_name,
                'order_id' => $order?->id,
                'invoice' => $order?->invoice_no,
                'tries' => count($list),
                'last_try_at' => $latest->created_at,
                'last_try' => DhakaTime::fmt($latest->created_at, 'd M, h:i A'),
                'waiting' => $latest->created_at?->diffForHumans(),
            ];
        }
        usort($rows, fn ($a, $b) => $a['last_try_at'] <=> $b['last_try_at']);

        return $limit ? array_slice($rows, 0, $limit) : $rows;
    }

    /** Per-order call state for the order list's PBX Calls cell. */
    public static function orderCallStates(int $biz, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $logs = CallLog::where('business_id', $biz)->whereIn('order_id', $orderIds)
            ->latest('created_at')->get();
        $states = [];
        foreach ($logs as $l) {
            $s = $states[$l->order_id] ?? ['calls' => 0, 'missed' => 0, 'last_outcome' => null, 'pending_callback' => false];
            $s['calls']++;
            if (in_array($l->outcome, self::MISSED, true)) {
                $s['missed']++;
            }
            if ($s['last_outcome'] === null) {
                $s['last_outcome'] = $l->outcome;
            }
            $states[$l->order_id] = $s;
        }
        foreach ($states as $id => $s) {
            $states[$id]['pending_callback'] = in_array($s['last_outcome'], self::MISSED, true);
        }

        return $states;
    }

    public function dashboard(Request $request): Response
    {
        $biz = $this->biz($request);
        $week = CallLog::where('business_id', $biz)->where('created_at', '>=', now()->startOfWeek());
        $total = (clone $week)->count();
        $talked = (clone $week)->where('outcome', 'verified')->count();
        $missed = (clone $week)->whereIn('outcome', self::MISSED)->count();

        $byHour = [];
        $todayLogs = CallLog::where('business_id', $biz)->whereDate('created_at', today())->get();
        foreach ($todayLogs as $l) {
            $h = (int) $l->created_at->format('G');
            $byHour[$h] = ($byHour[$h] ?? 0) + 1;
        }
        $peak = $byHour !== [] ? max($byHour) : 0;
        $hours = [];
        for ($h = 8; $h <= 21; $h++) {
            $hours[] = [
                'label' => $h === 12 ? '12' : ($h < 12 ? $h.'am' : ($h - 12).'pm'),
                'count' => $byHour[$h] ?? 0,
                'peak' => $peak > 0 && ($byHour[$h] ?? 0) >= $peak * 0.85 && ($byHour[$h] ?? 0) > 0,
            ];
        }

        $pending = self::pendingCallbacks($biz);
        $config = $this->pbxConfig($biz);

        return Inertia::render('CallCenter/Dashboard', [
            'pbx' => $config,
            'stats' => [
                'calls_week' => $total,
                'answer_rate' => $total > 0 ? (int) round($talked / $total * 100) : 0,
                'missed' => $missed,
                'balance' => $config['balance'],
                'pending_callbacks' => count($pending),
            ],
            'hours' => $hours,
            'attention' => array_map(fn ($r) => [
                'phone' => $r['phone'], 'name' => $r['name'], 'invoice' => $r['invoice'],
                'order_id' => $r['order_id'], 'waiting' => $r['waiting'], 'last_try' => $r['last_try'],
            ], array_slice($pending, 0, 3)),
            'oldest_waiting' => $pending[0]['last_try'] ?? null,
        ]);
    }

    public function history(Request $request): Response
    {
        $biz = $this->biz($request);
        $page = CallLog::where('business_id', $biz)->latest('created_at')->paginate(20)->withQueryString();
        $orders = Order::where('business_id', $biz)
            ->whereIn('id', collect($page->items())->pluck('order_id')->filter()->unique())->get()->keyBy('id');

        return Inertia::render('CallCenter/History', [
            'pbx' => $this->pbxConfig($biz),
            'rows' => collect($page->items())->map(fn ($l) => [
                'id' => $l->id,
                'customer' => $l->order_id && isset($orders[$l->order_id]) ? $orders[$l->order_id]->customer_name : null,
                'phone' => $l->phone,
                'staff' => $l->staff_name,
                'type' => $l->order_id ? 'Order call' : 'Manual call',
                'invoice' => $l->order_id && isset($orders[$l->order_id]) ? $orders[$l->order_id]->invoice_no : null,
                'order_id' => $l->order_id,
                'time' => DhakaTime::fmt($l->created_at, 'd M, h:i A'),
                'duration' => (int) $l->minutes,
                'outcome' => $l->outcome,
                'outcome_label' => self::OUTCOME_LABELS[$l->outcome] ?? $l->outcome,
            ]),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function missed(Request $request): Response
    {
        $biz = $this->biz($request);
        $rows = self::pendingCallbacks($biz);

        return Inertia::render('CallCenter/Missed', [
            'pbx' => $this->pbxConfig($biz),
            'rows' => array_map(fn ($r) => [
                'phone' => $r['phone'], 'name' => $r['name'], 'order_id' => $r['order_id'],
                'invoice' => $r['invoice'], 'tries' => $r['tries'], 'last_try' => $r['last_try'],
                'waiting' => $r['waiting'],
            ], $rows),
        ]);
    }

    public function auto(Request $request): Response
    {
        $biz = $this->biz($request);
        $today = CallLog::where('business_id', $biz)->whereDate('created_at', today());
        $config = $this->pbxConfig($biz);

        return Inertia::render('CallCenter/AutoCall', [
            'pbx' => $config,
            'board' => [
                'total' => (clone $today)->count(),
                'success' => (clone $today)->where('outcome', 'verified')->count(),
                'confirmed' => Order::where('business_id', $biz)->where('auto_call_status', 'verified')->whereDate('updated_at', today())->count(),
                'in_progress' => Order::where('business_id', $biz)->where('status', 'Pending')->count(),
                'try_again' => (clone $today)->whereIn('outcome', self::MISSED)->count(),
                'processed' => (clone $today)->count(),
            ],
            'rate' => 1.0,
            'balance' => (float) $this->settings->bizGet($biz, "autocall.{$biz}.balance", 'autocall.balance', 1250),
            'rules' => [
                'key1_action' => (string) $this->settings->bizGet($biz, "autocall.{$biz}.key1_action", 'autocall.key1_action', 'confirm'),
                'key2_action' => (string) $this->settings->bizGet($biz, "autocall.{$biz}.key2_action", 'autocall.key2_action', 'tag'),
                'announcement' => (string) $this->settings->bizGet($biz, "autocall.{$biz}.announcement", 'autocall.announcement', ''),
                'voice_source' => (string) $this->settings->bizGet($biz, "autocall.{$biz}.voice_source", 'autocall.voice_source', 'text'),
            ],
            'runs' => CallLog::where('business_id', $biz)->latest('created_at')->limit(15)->get()
                ->map(fn ($l) => ['phone' => $l->phone, 'staff' => $l->staff_name, 'outcome' => $l->outcome,
                    'outcome_label' => self::OUTCOME_LABELS[$l->outcome] ?? $l->outcome,
                    'minutes' => (int) $l->minutes, 'time' => DhakaTime::fmt($l->created_at, 'h:i A')]),
            // The Manual Call Batches table: web orders waiting for a
            // confirmation call, with each order's attempt count.
            'waitingOrders' => (function () use ($biz) {
                $orders = Order::where('business_id', $biz)->whereIn('status', ['Pending', 'Processing'])
                    ->latest()->limit(50)->get();
                $states = self::orderCallStates($biz, $orders->pluck('id')->all());

                return $orders->map(fn ($o) => [
                    'id' => $o->id, 'invoice' => $o->invoice_no, 'name' => $o->customer_name,
                    'phone' => $o->customer_phone, 'status' => $o->status, 'source' => $o->source,
                    'auto_call' => $o->auto_call_status,
                    'attempts' => $states[$o->id]['calls'] ?? 0,
                    'created' => DhakaTime::fmt($o->created_at, 'd M Y, h:i A'),
                ]);
            })(),
        ]);
    }

    public function aiReview(Request $request): Response
    {
        $biz = $this->biz($request);
        $rules = $this->settings->bizGet($biz, "aireview.{$biz}.rules", 'aireview.rules', null);

        return Inertia::render('CallCenter/AiReview', [
            'pbx' => $this->pbxConfig($biz),
            'calls' => CallLog::where('business_id', $biz)->where('outcome', 'verified')
                ->latest('created_at')->limit(15)->get()
                ->map(fn ($l) => ['phone' => $l->phone, 'staff' => $l->staff_name, 'minutes' => (int) $l->minutes,
                    'time' => DhakaTime::fmt($l->created_at, 'd M, h:i A'), 'order_id' => $l->order_id]),
            'rules' => is_array($rules) ? $rules : [
                'greeting' => true, 'confirmed_order' => true, 'stated_total' => true,
                'delivery_time' => true, 'polite_close' => true, 'customer_concern_scored' => false,
            ],
        ]);
    }

    public function team(Request $request): Response
    {
        $biz = $this->biz($request);
        $logs = CallLog::where('business_id', $biz)->where('created_at', '>=', now()->subDays(30))->get();
        $byStaff = [];
        foreach ($logs as $l) {
            $name = $l->staff_name ?: 'Unknown';
            $s = $byStaff[$name] ?? ['agent' => $name, 'calls' => 0, 'talked' => 0, 'minutes' => 0];
            $s['calls']++;
            if ($l->outcome === 'verified') {
                $s['talked']++;
            }
            $s['minutes'] += (int) $l->minutes;
            $byStaff[$name] = $s;
        }
        $rows = array_values($byStaff);
        foreach ($rows as &$r) {
            $r['answer_rate'] = $r['calls'] > 0 ? (int) round($r['talked'] / $r['calls'] * 100) : 0;
        }
        usort($rows, fn ($a, $b) => $b['calls'] <=> $a['calls']);
        foreach ($rows as $i => &$r) {
            $r['rank'] = $i + 1;
        }

        return Inertia::render('CallCenter/Team', [
            'pbx' => $this->pbxConfig($biz),
            'rows' => $rows,
        ]);
    }

    public function setup(Request $request): Response
    {
        $biz = $this->biz($request);
        $config = $this->pbxConfig($biz);
        $staff = User::where('business_id', $biz)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name]);

        return Inertia::render('CallCenter/Setup', [
            'pbx' => $config,
            'staff' => $staff,
            'steps' => [
                'number' => $config['configured'],
                'staff' => $config['staff_id'] !== null,
                'balance' => $config['balance'] > 0,
                'test' => CallLog::where('business_id', $biz)->exists(),
            ],
        ]);
    }

    public function saveSetup(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'number' => ['nullable', 'string', 'max:30'],
            'staff_id' => ['nullable', 'integer'],
            'ring_mode' => ['required', 'in:together,one_by_one'],
        ]);
        if (! empty($data['staff_id'])) {
            abort_unless(User::where('business_id', $biz)->whereKey($data['staff_id'])->exists(), 422);
        }
        $actor = $request->user();
        $this->settings->setLogged("pbx.{$biz}.number", trim((string) ($data['number'] ?? '')), $actor);
        $this->settings->setLogged("pbx.{$biz}.staff_id", $data['staff_id'] ?? null, $actor);
        $this->settings->setLogged("pbx.{$biz}.ring_mode", $data['ring_mode'], $actor);

        return back()->with('success', __('PBX setup saved'));
    }

    /** Save the Auto Call rules / AI scoring rules (settings only). */
    public function saveRules(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $actor = $request->user();
        if ($request->has('key1_action')) {
            $data = $request->validate([
                'key1_action' => ['required', 'string', 'in:confirm,tag,transfer,none'],
                'key2_action' => ['required', 'string', 'in:confirm,tag,transfer,none'],
                'announcement' => ['nullable', 'string', 'max:1000'],
                'voice_source' => ['required', 'string', 'in:text,upload,record'],
            ]);
            foreach ($data as $k => $v) {
                $this->settings->setLogged("autocall.{$biz}.{$k}", $v, $actor);
            }
        }
        if ($request->has('rules')) {
            $rules = $request->validate(['rules' => ['required', 'array']])['rules'];
            $clean = [];
            foreach (['greeting', 'confirmed_order', 'stated_total', 'delivery_time', 'polite_close', 'customer_concern_scored'] as $k) {
                $clean[$k] = ! empty($rules[$k]);
            }
            $this->settings->setLogged("aireview.{$biz}.rules", $clean, $actor);
        }

        return back()->with('success', __('Rules saved'));
    }

    /** Record one PBX call outcome (from the call panel or a quick action). */
    public function log(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'order_id' => ['nullable', 'integer'],
            'phone' => ['required', 'string', 'max:30'],
            'outcome' => ['required', 'in:'.implode(',', array_keys(self::OUTCOME_LABELS))],
            'minutes' => ['nullable', 'integer', 'min:0', 'max:600'],
        ]);
        $order = null;
        if (! empty($data['order_id'])) {
            $order = Order::where('business_id', $biz)->find($data['order_id']);
            abort_unless($order, 404);
        }
        CallLog::create([
            'business_id' => $biz,
            'order_id' => $order?->id,
            'phone' => $data['phone'],
            'staff_name' => $request->user()->name,
            'outcome' => $data['outcome'],
            'minutes' => (int) ($data['minutes'] ?? 0),
        ]);
        if ($order) {
            $order->logActivity('action', 'PBX call: '.(self::OUTCOME_LABELS[$data['outcome']] ?? $data['outcome'])." by {$request->user()->name}", $request->user());
        }

        return back()->with('success', __('Call saved'));
    }
}
