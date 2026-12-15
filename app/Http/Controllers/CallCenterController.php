<?php

namespace App\Http\Controllers;

use App\Models\CallLog;
use App\Models\Order;
use App\Models\User;
use App\Services\Pbx\AutoCallService;
use App\Services\Pbx\BridgeClient;
use App\Services\Pbx\BridgeError;
use App\Services\Pbx\CallBalance;
use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxPhone;
use App\Services\Pbx\PbxRefused;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\SeatService;
use App\Services\SettingsService;
use App\Support\DhakaTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    public function __construct(
        private readonly SettingsService $settings,
        private readonly CallService $calls,
        private readonly SeatService $seats,
        private readonly BridgeClient $bridge,
        private readonly CallBalance $balance,
        private readonly PbxSettings $pbxSettings,
        private readonly AutoCallService $autoCalls,
        private readonly \App\Services\Pbx\PbxSync $sync,
    ) {}

    private function biz(Request $request): int
    {
        $id = \App\Support\ShopContext::id($request);
        if ($id <= 0 && $request->user()?->is_platform_admin) {
            // Admin dialling outside any shop: attach to the first
            // shop so the call log/seat have a real business.
            $id = (int) (\App\Models\Business::query()->min('id') ?? 0);
        }

        return $id;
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
    public static function pendingCallbacks(?int $biz, ?int $limit = null): array
    {
        $logs = CallLog::when($biz !== null, fn ($q) => $q->where('business_id', $biz))->finished()->latest('created_at')->latest('id')->limit(500)->get();
        $byPhone = [];
        foreach ($logs as $l) {
            $byPhone[$l->business_id.':'.$l->phone][] = $l;
        }
        $rows = [];
        foreach ($byPhone as $key => $list) {
            $phone = $list[0]->phone;
            $latest = $list[0];
            if (! in_array($latest->outcome, self::MISSED, true)) {
                continue;
            }
            $order = $latest->order_id
                ? Order::where('business_id', $latest->business_id)->find($latest->order_id)
                : Order::where('business_id', $latest->business_id)->where('customer_phone', $phone)->latest()->first();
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
        $logs = CallLog::where('business_id', $biz)->finished()->whereIn('order_id', $orderIds)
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
        $week = CallLog::where('business_id', $biz)->finished()->where('created_at', '>=', now()->startOfWeek());
        $total = (clone $week)->count();
        $talked = (clone $week)->where('outcome', 'verified')->count();
        $missed = (clone $week)->whereIn('outcome', self::MISSED)->count();

        $byHour = [];
        $todayLogs = CallLog::where('business_id', $biz)->finished()->whereDate('created_at', today())->get();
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
            'call_balance' => $this->callBalance($biz),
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
        $page = CallLog::where('business_id', $biz)->finished()->latest('created_at')->paginate(20)->withQueryString();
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
                'duration_sec' => (int) $l->duration_sec,
                'direction' => $l->direction,
                'has_recording' => (bool) $l->recording_path,
                'outcome' => $l->outcome,
                'outcome_label' => self::OUTCOME_LABELS[$l->outcome] ?? $l->outcome,
            ]),
            'pagination' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function missed(Request $request): Response
    {
        $biz = $this->biz($request);
        // Platform admin outside any shop: missed calls from EVERY
        // shop, plus unmatched incoming callers (no shop could be
        // attributed on the shared 096 number, so only the admin
        // sees them - a seller must never see another shop's or an
        // unknown caller's number). A seller sees only own shop.
        $adminAll = $request->user()?->is_platform_admin
            && \App\Support\ShopContext::id($request) <= 0;
        $rows = self::pendingCallbacks($adminAll ? null : $biz);
        if ($adminAll) {
            $unmatched = \App\Models\PbxUnmatchedCall::latest('created_at')->limit(200)->get()
                ->groupBy('phone');
            foreach ($unmatched as $phone => $list) {
                $latest = $list->first();
                $rows[] = [
                    'phone' => $phone, 'name' => 'Unknown caller', 'order_id' => null,
                    'invoice' => null, 'tries' => $list->count(),
                    'last_try_at' => $latest->created_at,
                    'last_try' => DhakaTime::fmt($latest->created_at, 'd M, h:i A'),
                    'waiting' => $latest->created_at?->diffForHumans(),
                ];
            }
            usort($rows, fn ($a, $b) => $a['last_try_at'] <=> $b['last_try_at']);
        }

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
        $today = CallLog::where('business_id', $biz)->finished()->whereDate('created_at', today());
        $config = $this->pbxConfig($biz);

        return Inertia::render('CallCenter/AutoCall', [
            'pbx' => $config,
            'call_balance' => $this->callBalance($biz),
            'auto_enabled' => $this->pbxSettings->autoEnabled($biz),
            'engine_ready' => $this->pbxSettings->bridgeConfigured(),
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
            'runs' => CallLog::where('business_id', $biz)->finished()->latest('created_at')->limit(15)->get()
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
        $logs = CallLog::where('business_id', $biz)->finished()->where('created_at', '>=', now()->startOfWeek())->get();
        $byStaff = [];
        foreach ($logs as $l) {
            $name = $l->staff_name ?: 'Unknown';
            $s = $byStaff[$name] ?? ['agent' => $name, 'calls' => 0, 'talked' => 0, 'missed' => 0, 'minutes' => 0];
            $s['calls']++;
            if ($l->outcome === 'verified') {
                $s['talked']++;
            }
            if (in_array($l->outcome, self::MISSED, true)) {
                $s['missed']++;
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
            'shared_number' => $this->pbxSettings->bridgeConfigured() ? $this->pbxSettings->trunkNumber() : '',
            'own_number' => $this->pbxSettings->dedicatedNumber($biz),
            'number_requested' => (bool) $this->settings->get("pbx.{$biz}.number_requested", false),
            'all_numbers' => $request->user()?->is_platform_admin ? \App\Models\Business::orderBy('id')->get(['id','name'])->map(fn($b)=>['id'=>$b->id,'name'=>$b->name,'number'=>$this->pbxSettings->dedicatedNumber($b->id),'requested'=>(bool)$this->settings->get("pbx.{$b->id}.number_requested",false)])->all() : [],
            'pbx' => $config,
            'call_balance' => $this->callBalance($biz),
            'engine_ready' => $this->pbxSettings->bridgeConfigured(),
            'call_packages' => app(\App\Services\PaymentClaimService::class)->callPackages(),
            'minutes_claim' => $this->minutesClaimView($biz),
            'platform_payment' => app(\App\Services\PaymentGatewayService::class)->enabledNumbers(null),
            'staff' => $staff,
            'steps' => [
                'number' => $config['configured'],
                'staff' => $config['staff_id'] !== null,
                'balance' => $config['balance'] > 0,
                'test' => CallLog::where('business_id', $biz)->exists(),
            ],
        ]);
    }

    /**
     * One-click self-serve connect (owner order 2026-12-08): the
     * seller connects the Call Center from the store setup page (or
     * the PBX Setup page) with ONE click - the shared platform number
     * is filled in for them, they become the calling staff, and their
     * browser-phone seat is created. Nothing to type, nothing to
     * configure. The pack-feature gate on the callcenter.* routes
     * means only sellers whose pack includes the Call Center can do
     * this at all.
     */
    public function requestNumber(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->settings->setLogged("pbx.{$biz}.number_requested", true, $request->user());
        return back()->with('success', 'Own number requested. We will assign one for your shop.');
    }
    public function connect(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $actor = $request->user();
        $owner = User::where('business_id', $biz)->where('is_owner', true)->first()
            ?? (isset($actor->business_id) && (int) $actor->business_id === $biz ? $actor : null);
        abort_unless($owner !== null, 422);

        $number = $this->pbxSettings->trunkNumber();
        $this->settings->setLogged("pbx.{$biz}.number", $number, $actor);
        $this->settings->setLogged("pbx.{$biz}.staff_id", $owner->id, $actor);
        if (trim((string) $this->settings->bizGet($biz, "pbx.{$biz}.ring_mode", 'pbx.ring_mode', '')) === '') {
            $this->settings->setLogged("pbx.{$biz}.ring_mode", 'one_by_one', $actor);
        }
        try {
            $this->seats->ensure($biz, (int) $owner->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Seat sync after one-click connect failed: '.$e->getMessage());
        }

        // A seller still inside the store setup gate goes back to the
        // setup page (the Call Center pages unlock with the store);
        // an operating seller lands on the PBX Setup page.
        $complete = app(\App\Services\StorefrontService::class)->storeSetupComplete($biz);

        return redirect()->route($complete ? 'callcenter.setup' : 'storefront.setup')
            ->with('success', __('Call Center connected'));
    }

    private function minutesClaimView(int $biz): ?array
    {
        $c = app(\App\Services\PaymentClaimService::class)
            ->openClaim($biz, \App\Models\SellerPaymentClaim::KIND_CALL_MINUTES);
        if (! $c) {
            return null;
        }

        return ['id' => $c->id, 'pack_name' => $c->pack_name, 'call_minutes' => (int) $c->call_minutes,
            'total_bdt' => (float) $c->total_bdt, 'status' => $c->status,
            'method' => $c->method, 'trx_id' => $c->trx_id, 'admin_note' => $c->admin_note];
    }

    /** Buy call minutes: pick a package, claim opens for payment. */
    public function buyMinutes(Request $request): RedirectResponse
    {
        $data = $request->validate(['package' => ['required', 'string', 'max:30']]);
        try {
            app(\App\Services\PaymentClaimService::class)
                ->createCallMinutesClaim($this->biz($request), $data['package']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment request created - pay the total and submit your TrxID below.'));
    }

    /** Submit offline payment (bKash/Nagad TrxID) for the minutes claim. */
    public function submitMinutesPayment(Request $request, \App\Models\SellerPaymentClaim $claim): RedirectResponse
    {
        abort_unless((int) $claim->business_id === $this->biz($request)
            && $claim->kind === \App\Models\SellerPaymentClaim::KIND_CALL_MINUTES, 404);
        $data = $request->validate([
            'method' => ['required', 'in:bKash,Nagad'],
            'sender_number' => ['required', 'string', 'max:30'],
            'trx_id' => ['required', 'string', 'max:60'],
        ]);
        try {
            app(\App\Services\PaymentClaimService::class)
                ->submitPayment($claim, $data['method'], $data['sender_number'], $data['trx_id']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment submitted - minutes will be added as soon as the admin confirms.'));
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

        // Keep the browser-phone seat in step with the saved calling staff:
        // a new holder rotates the seat credentials, clearing the staff
        // removes the seat. A sync failure never blocks the save.
        try {
            if (! empty($data['staff_id'])) {
                $this->seats->ensure($biz, (int) $data['staff_id']);
            } else {
                $this->seats->remove($biz);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Seat sync after PBX setup save failed: '.$e->getMessage());
        }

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

    // ------------------------------------------------- engine (live calls)

    /** Total / Hold / Available for the balance cards, from the ONE balance. */
    private function callBalance(int $biz): array
    {
        $rate = $this->balance->ratePaisa() / 100;
        $available = $this->balance->available($biz);
        $talked = fn ($from) => (int) ceil(CallLog::where('business_id', $biz)->finished()
            ->where('created_at', '>=', $from)->sum('duration_sec') / 60);

        return [
            'total' => $this->balance->balance($biz),
            'hold' => $this->balance->held($biz),
            'available' => $available,
            'rate_per_minute' => $rate,
            'minutes_remaining' => $rate > 0 ? (int) floor($available / $rate) : 0,
            'minutes_talked_today' => $talked(today()),
            'minutes_talked_week' => $talked(now()->startOfWeek()),
            'minutes_talked_month' => $talked(now()->startOfMonth()),
        ];
    }

    private function scopedLog(Request $request, int $id): CallLog
    {
        // Platform admin outside any shop sees calls across shops
        // (same rule as recent/pending); seller stays own-shop only.
        if ($request->user()?->is_platform_admin && \App\Support\ShopContext::id($request) <= 0) {
            return CallLog::findOrFail($id);
        }

        return CallLog::where('business_id', $this->biz($request))->findOrFail($id);
    }

    /**
     * The user a call is placed AS. Normally the signed-in user. A
     * platform admin inside view-as-seller (owner rule 2026-12-10)
     * works with the shop owner's authority: the call goes out on
     * the shop's existing seat, held by the shop's calling staff
     * member, so the seat check, the busy check and the call log all
     * key to that holder - no second seat is created and the real
     * holder's credentials never rotate. Null-safe: with no calling
     * staff set on the shop, the admin himself is returned and
     * startHuman refuses exactly as it would for the owner.
     */
    private function actingCaller(Request $request, int $biz): User
    {
        $user = $request->user();
        if (\App\Support\ShopContext::isViewMode($request)) {
            $seatUserId = $this->pbxSettings->seatUserId($biz);
            $seatUser = $seatUserId !== null ? User::find($seatUserId) : null;
            if ($seatUser !== null) {
                return $seatUser;
            }
        }

        return $user;
    }

    /** Everything the seat holder's browser phone needs (only theirs gets it). */
    public function phoneConfig(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $isSeat = $this->pbxSettings->seatUserId($biz) === (int) $user->id;
        $ready = $this->pbxSettings->bridgeConfigured();
        $config = $isSeat ? $this->seats->phoneConfig($biz, $user) : null;

        // View-as-seller (owner rule 2026-12-10): the admin is not
        // the seat holder, but he tests with the shop owner's
        // authority - hand him the shop's EXISTING seat config (no
        // rotation; see SeatService::phoneConfigForShop) so his
        // browser phone can register and dial like the holder's.
        if ($config === null && $user->is_platform_admin) {
            // Admin can call from any shop, seat or no seat.
            if ($this->pbxSettings->seatUserId($biz) === null) {
                $this->seats->ensure($biz, (int) $user->id);
            }
            $config = $this->seats->phoneConfigForShop($biz, (string) $user->name);
            $isSeat = $config !== null;
        }

        return response()->json([
            'enabled' => $isSeat && $ready,
            'is_seat' => $isSeat,
            'engine_ready' => $ready,
            'number' => $this->pbxConfig($biz)['number'],
            'config' => $config,
        ]);
    }

    /** Step 1 of a browser call: the app decides, holds the money, issues the token. */
    public function startCall(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:30'],
            'order_id' => ['nullable', 'integer'],
        ]);
        // Settle anything the bridge has already reported before the
        // busy check runs: a call the seller hung up a moment ago
        // must never refuse this dial as "already on a call" just
        // because its end event is still waiting for the per-minute
        // pull (owner hit exactly this, 2026-12-02).
        try {
            $this->sync->pullEvents();
        } catch (\Throwable) {
            // The bridge being unreachable must not block dialling;
            // startHuman's own checks still apply.
        }
        try {
            $start = $this->calls->startHuman($this->actingCaller($request, $biz), $biz, $data['phone'] ?? null, $data['order_id'] ?? null, (bool) $request->user()->is_platform_admin);
        } catch (PbxRefused $e) {
            return response()->json(['ok' => false, 'reason' => $e->reason, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['ok' => true] + $start);
    }

    public function callStatus(Request $request, int $id): JsonResponse
    {
        return response()->json($this->calls->statusPayload($this->scopedLog($request, $id)));
    }

    public function hangup(Request $request, int $id): JsonResponse
    {
        $log = $this->scopedLog($request, $id);
        if ($log->state !== 'done') {
            $log = $this->calls->endByUser($log);
        }

        return response()->json($this->calls->statusPayload($log->fresh()));
    }

    /** The incoming-call popup: this shop's own history with the caller's number. */
    public function incomingLookup(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $phone = PbxPhone::norm($request->query('phone'));
        if ($phone === null) {
            return response()->json(['match' => false]);
        }
        $orders = Order::with('items')->where('business_id', $biz)->where('customer_phone', $phone)->latest()->get();
        $logs = CallLog::where('business_id', $biz)->where('phone', $phone)->finished()->latest('created_at')->limit(20)->get();
        // Unresolved missed = missed outcomes since the last talked call.
        $missed = 0;
        foreach ($logs as $l) {
            if ($l->outcome === 'verified') break;
            if (in_array($l->outcome, self::MISSED, true)) $missed++;
        }
        $history = $logs->take(5)->map(fn ($l) => [
            'id' => $l->id,
            'outcome' => $l->outcome,
            'outcome_label' => $l->outcome === 'verified' ? 'COMPLETED' : strtoupper(self::OUTCOME_LABELS[$l->outcome] ?? $l->outcome),
            'staff' => $l->staff_name,
            'direction' => $l->direction ?? 'out',
            'time' => DhakaTime::fmt($l->created_at, 'd M, h:i A'),
            'duration_sec' => (int) ($l->duration_sec ?? ((int) $l->minutes * 60)),
            'has_recording' => (bool) $l->recording_path,
        ])->values();
        if ($orders->isEmpty()) {
            return response()->json(['match' => false, 'phone' => $phone, 'missed_count' => $missed, 'call_history' => $history]);
        }
        $delivered = $orders->where('status', 'Delivered')->count();
        $cancelled = $orders->whereIn('status', ['Cancelled', 'Returned'])->count();
        $decided = $delivered + $cancelled;
        $targetId = (int) $request->query('order_id');
        $focus = $orders->firstWhere('id', $targetId) ?? $orders->first();

        return response()->json([
            'match' => true,
            'phone' => $phone,
            'name' => $focus->customer_name,
            'address' => $focus->customer_address,
            'missed_count' => $missed,
            'call_history' => $history,
            'stats' => [
                'orders' => $orders->count(),
                'delivered' => $delivered,
                'cancelled' => $cancelled,
                'success_rate' => $decided > 0 ? (int) round($delivered / $decided * 100) : null,
            ],
            'order' => [
                'id' => $focus->id, 'invoice' => $focus->invoice_no, 'status' => $focus->status,
                'source' => $focus->source, 'date' => DhakaTime::fmt($focus->created_at, 'd M, h:i A'),
                'delivery_area' => $focus->area ?: $focus->district,
                'delivery_charge' => (float) $focus->delivery_charge,
                'total' => (float) $focus->grand_total,
                'items' => $focus->items->map(fn ($i) => [
                    'name' => $i->name, 'sku' => $i->sku, 'qty' => (int) $i->qty, 'price' => (float) $i->price,
                ])->values(),
            ],
            'orders' => $orders->take(5)->map(fn ($o) => [
                'id' => $o->id, 'invoice' => $o->invoice_no, 'status' => $o->status,
                'total' => (float) $o->grand_total, 'date' => DhakaTime::fmt($o->created_at, 'd M, h:i A'),
            ])->values(),
        ]);
    }

    /**
     * A ringing incoming call right now, for the browser popup.
     * Owner 2026-12-14: opening the browser must immediately show
     * the incoming call - not depend on tapping the push
     * notification. The seat registration drops while the tab is
     * minimized, so the SIP INVITE may not have landed yet even
     * though the caller is ringing (bridge retries the seat leg
     * for 25s); the frontend polls this every 2s while visible
     * and shows the popup from the row alone. Only fresh ringing
     * rows count - a stale row the reaper has not closed yet must
     * never resurrect a dead call on screen.
     */
    public function pendingIncoming(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $log = CallLog::query()
            ->when(! ($request->user()?->is_platform_admin && \App\Support\ShopContext::id($request) <= 0),
                fn ($q) => $q->where('business_id', $biz))
            ->where('direction', 'in')
            ->where('state', 'ringing')
            ->where('created_at', '>=', now()->subSeconds(60))
            ->latest('id')
            ->first();
        if ($log === null) {
            return response()->json(['call' => null]);
        }
        $name = Order::where('business_id', $log->business_id)
            ->where('customer_phone', $log->phone)->latest()->value('customer_name');

        return response()->json(['call' => [
            'id' => $log->id,
            'business_id' => (int) $log->business_id,
            'phone' => $log->phone,
            'name' => $name,
            'age_sec' => max(0, (int) $log->created_at->diffInSeconds(now())),
        ]]);
    }

    /** Recent numbers for the PBX Phone dial pad Recent tab. */
    public function recentCalls(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        // Admin outside any shop dials against the fallback shop, but
        // his calls inside a viewed shop belong to that shop - outside
        // a shop he sees recent numbers across shops (admin sees all).
        // 'ending' counts too: a just-hung-up call must appear at once,
        // not only after the bridge event sync finalises it.
        $logs = CallLog::query()
            ->when(! ($request->user()?->is_platform_admin && \App\Support\ShopContext::id($request) <= 0),
                fn ($q) => $q->where('business_id', $biz))
            ->whereIn('state', ['done', 'ending'])
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->latest('created_at')->limit(60)->get();
        $seen = [];
        $rows = [];
        foreach ($logs as $l) {
            if (isset($seen[$l->phone])) continue;
            $seen[$l->phone] = true;
            $order = Order::where('business_id', $l->business_id)->where('customer_phone', $l->phone)->latest()->first();
            $rows[] = [
                'phone' => $l->phone,
                'name' => $order?->customer_name,
                'order_id' => $order?->id,
                'time' => DhakaTime::fmt($l->created_at, 'd M, h:i A'),
            ];
            if (count($rows) >= 10) break;
        }
        return response()->json(['rows' => $rows]);
    }

    /** Play a call recording: proxied from the VPS bridge, never a public URL. */
    public function recording(Request $request, int $id): StreamedResponse
    {
        $log = $this->scopedLog($request, $id);
        abort_unless($log->recording_path, 404);
        try {
            $res = $this->bridge->recording($log->recording_path, $request->header('Range'));
        } catch (BridgeError) {
            abort(502, 'The recording could not be loaded.');
        }
        $psr = $res->toPsrResponse();
        $headers = ['Content-Type' => 'audio/wav', 'Accept-Ranges' => 'bytes'];
        foreach (['Content-Length', 'Content-Range'] as $h) {
            if ($psr->hasHeader($h)) {
                $headers[$h] = $psr->getHeaderLine($h);
            }
        }

        return response()->stream(function () use ($psr) {
            $body = $psr->getBody();
            while (! $body->eof()) {
                echo $body->read(16384);
                flush();
            }
        }, $psr->getStatusCode(), $headers);
    }

    /** Switch automatic confirmation calls on or off for the shop. */
    public function autoToggle(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $actor = $request->user();
        $enabled = $request->boolean('enabled');
        $this->settings->setLogged("autocall.{$biz}.enabled", $enabled, $actor);
        if ($enabled && ! $this->settings->bizGet($biz, "autocall.{$biz}.enabled_at", 'autocall.enabled_at', null)) {
            $this->settings->setLogged("autocall.{$biz}.enabled_at", now()->toDateTimeString(), $actor);
        }

        return back()->with('success', $enabled ? __('Auto calling is on') : __('Auto calling is off'));
    }

    /** "Start Auto Call" for the selected waiting orders. */
    public function autoStart(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $ids = array_map('intval', (array) $request->input('order_ids', []));
        if (! $this->pbxSettings->bridgeConfigured()) {
            return back()->with('success', __('Auto call is not ready yet: the calling engine is not configured.'));
        }
        $r = $this->autoCalls->start($biz, $ids, $request->user());

        return back()->with('success', __('Auto call: :queued queued, :dialed calling now', $r));
    }
}
