<?php

namespace App\Http\Controllers;

use App\Models\CallAccount;
use App\Models\CallEvidence;
use App\Models\CallLog;
use App\Models\CallPayment;
use App\Models\Order;
use App\Models\PbxUnmatchedCall;
use App\Models\SellerPaymentClaim;
use App\Models\User;
use App\Services\CallCenter\CallActor;
use App\Services\CallCenter\CallBalanceService;
use App\Services\CallCenter\CallBlockReason;
use App\Services\CallCenter\CallConfigService;
use App\Services\CallCenter\CallPaymentService;
use App\Services\CallCenter\CallReportService;
use App\Services\CallCenter\CallStaffService;
use App\Services\CallCenter\Contracts\TelephonyProvider;
use App\Services\CallCenter\OrderCallService;
use App\Services\CallCenter\SetupStateService;
use App\Services\PaymentClaimService;
use App\Services\Pbx\AutoCallService;
use App\Services\Pbx\BridgeClient;
use App\Services\Pbx\BridgeError;
use App\Services\Pbx\CallBalance;
use App\Services\Pbx\CallService;
use App\Services\Pbx\PbxPhone;
use App\Services\Pbx\PbxRefused;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\PbxSync;
use App\Services\Pbx\SeatService;
use App\Services\SettingsService;
use App\Services\StorefrontService;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Call Center module — Seller Side (Owner & Staff) + untouched production PBX transport endpoints.
 */
class CallCenterController extends Controller
{
    /** Outcomes where the customer did not talk to anyone (used by Order list cell & engine). */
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
        private readonly PbxSync $sync,
        private readonly CallActor $callActor,
        private readonly CallConfigService $callConfig,
        private readonly CallBalanceService $callBalance,
        private readonly SetupStateService $setupState,
        private readonly CallBlockReason $callBlocker,
        private readonly CallPaymentService $callPayments,
        private readonly CallStaffService $callStaff,
        private readonly OrderCallService $orderCalls,
        private readonly CallReportService $callReports,
        private readonly TelephonyProvider $telephony,
    ) {}

    private function biz(Request $request): int
    {
        // ShopContext already resolves the platform admin to his OWN
        // shop outside view-as. The old fallback to the lowest
        // business id could silently put admin calls/settings inside
        // a real seller's shop - never do that.
        return ShopContext::id($request);
    }

    private function requireOwner(Request $request, int $biz): void
    {
        abort_unless($this->callActor->isOwner($request->user(), $biz), 403, __('You do not have permission to see this page.'));
    }

    /** Shared shell payload for every Call Center screen. */
    private function shellProps(Request $request, int $biz): array
    {
        $user = $request->user();
        $isOwner = $this->callActor->isOwner($user, $biz);
        $setup = $this->setupState->forBusiness($biz);
        $account = $biz > 0 ? CallAccount::forBusiness($biz) : null;
        $pkg = $account?->package;

        $pendingRenewal = $biz > 0
            ? CallPayment::where('business_id', $biz)->where('kind', 'renewal')->where('status', CallPayment::PENDING)->latest('id')->first()
            : null;

        // Owner rule 2026-12-20: the platform admin is super admin.
        // For HIM the shell never gates: dial pad shows and dials
        // with no call package, no setup, no minutes, fee overdue
        // or suspension notwithstanding - in his own shop and in a
        // seller's through view-as. This is access only: no package
        // row, balance or points are fabricated ('minutes' and
        // 'package_name' stay the shop's real values, the Setup
        // page's own 'setup'/'account' props stay real too, and
        // admin-placed calls simply take no hold and charge 0).
        // 'minutes_left' is deliberately not sent: the dial pad
        // reads it only as a 0-minutes gate, and the real balance
        // is 'minutes'.
        $isAdmin = $user->isPlatformAdmin();

        return [
            'is_owner' => $isOwner,
            'is_admin' => $isAdmin,
            'actor_id' => (int) $user->id,
            'actor_name' => $isOwner ? __('Owner') : (string) $user->name,
            'setup_done' => $isAdmin || $setup['done'],
            'has_package' => $isAdmin || $pkg !== null,
            'fee_overdue' => ! $isAdmin && (bool) ($account?->fee_overdue ?? false),
            'package_name' => $pkg?->name,
            'package_price' => $pkg && $pkg->price_monthly !== null ? (float) $pkg->price_monthly : null,
            'minutes' => $this->callBalance->minutes($biz),
            'low_balance' => ! $isAdmin && $this->callBalance->isLow($biz),
            'block_reason' => $isAdmin ? null : ($setup['done'] ? $this->callBlocker->messageForPostSetup($biz) : __('Finish call setup first')),
            'telephony_mode' => $this->telephony->mode(),
            'payment_numbers' => $this->callConfig->paymentNumbers(),
            'pending_renewal' => $pendingRenewal ? $this->formatPayment($pendingRenewal) : null,
        ];
    }

    private function formatPayment(CallPayment $p): array
    {
        $meta = $p->meta ?? [];

        return [
            'id' => (int) $p->id,
            'kind' => (string) $p->kind,
            'title' => (string) ($meta['title'] ?? ucfirst($p->kind)),
            'amount' => (float) $p->amount,
            'method' => (string) $p->method,
            'from_number' => (string) $p->from_number,
            'trx_id' => (string) $p->trx_id,
            'status' => (string) $p->status,
            'reject_reason' => $p->reject_reason,
            'meta' => $meta,
        ];
    }

    // ========================================================= Seller Pages

    public function setup(Request $request): Response
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $setup = $this->setupState->forBusiness($biz);
        $account = CallAccount::forBusiness($biz);
        $pkg = $account->package;
        $ownNum = $account->number;

        $pending = [];
        $rejected = [];
        foreach (CallPayment::KINDS as $kind) {
            $latest = CallPayment::where('business_id', $biz)->where('kind', $kind)->latest('id')->first();
            if (! $latest) {
                continue;
            }
            if ($latest->status === CallPayment::PENDING) {
                $pending[$kind] = $this->formatPayment($latest);
            } elseif ($latest->status === CallPayment::REJECTED) {
                // Only show rejection if the step hasn't subsequently succeeded.
                $stillRelevant = match ($kind) {
                    'package' => $account->call_package_id === null,
                    'number' => $account->call_number_id === null && $account->number_mode !== 'shared',
                    'minutes', 'renewal' => true,
                    default => false,
                };
                if ($stillRelevant) {
                    $rejected[$kind] = $this->formatPayment($latest);
                }
            }
        }

        $availableNumbers = \App\Models\CallNumber::available()
            ->orderBy('id')
            ->get(['id', 'number', 'fee'])
            ->map(fn ($n) => [
                'id' => (int) $n->id,
                'number' => (string) $n->number,
                'fee' => (float) $n->fee,
            ])->all();

        return Inertia::render('CallCenter/Setup', [
            'shell' => $this->shellProps($request, $biz),
            'setup' => $setup,
            'account' => [
                'package_id' => $pkg?->id,
                'package_key' => $pkg?->key,
                'package_name' => $pkg?->name,
                'package_price' => $pkg && $pkg->price_monthly !== null ? (float) $pkg->price_monthly : null,
                'staff_limit' => $this->callStaff->staffLimit($biz),
                'number_mode' => $account->number_mode,
                'own_number' => $ownNum && $ownNum->status === \App\Models\CallNumber::ASSIGNED ? $ownNum->number : null,
                'late_minutes' => max(5, (int) ($account->late_minutes ?: 30)),
                'fee_overdue' => (bool) $account->fee_overdue,
            ],
            'packages' => $this->callConfig->packages(),
            'available_numbers' => $availableNumbers,
            'install_fee' => $this->callConfig->installFee(),
            'shared_number' => $this->callConfig->sharedNumber(),
            'staff' => $staffList = $this->callStaff->activeList($biz),
            // The admin can add himself (his own shop has no HRM users).
            'hrm_candidates' => ($request->user()->isPlatformAdmin()
                    && ! collect($staffList)->contains('user_id', (int) $request->user()->id))
                ? [['id' => (int) $request->user()->id, 'name' => (string) $request->user()->name, 'role' => 'admin'],
                    ...$this->callStaff->hrmCandidates($biz)]
                : $this->callStaff->hrmCandidates($biz),
            'minute_packs' => $this->callConfig->minutePacks(),
            'rate' => $this->callConfig->perMinuteRate(),
            'pending_payments' => $pending,
            'rejected_payments' => $rejected,
            'just_done' => (bool) $request->session()->pull('cc_just_done', false),
        ]);
    }

    public function dashboard(Request $request): Response
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        return Inertia::render('CallCenter/Dashboard', [
            'shell' => $this->shellProps($request, $biz),
        ] + $this->callReports->dashboardData($biz, $request->user()));
    }

    public function orders(Request $request): Response
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $isOwner = $this->callActor->isOwner($user, $biz);
        $account = CallAccount::forBusiness($biz);

        $tab = ($isOwner && $request->query('tab') === 'auto') ? 'auto' : 'list';
        $filter = (string) $request->query('filter', 'all');
        if (! in_array($filter, ['all', 'nocall', 'late', 'owner', 'done'], true)) {
            $filter = 'all';
        }
        if (! $isOwner && $filter === 'owner') {
            $filter = 'all';
        }

        return Inertia::render('CallCenter/Orders', [
            'shell' => $this->shellProps($request, $biz),
            'initial_tab' => $tab,
            'initial_filter' => $filter,
            'orders' => $this->callReports->orderCallRows($biz, $user),
            'auto' => $isOwner ? [
                'enabled' => (bool) $account->auto_call_enabled,
                'key1_action' => (string) ($account->auto_key1_action ?: 'confirm'),
                'key2_action' => (string) ($account->auto_key2_action ?: 'tag'),
                'announcement' => (string) ($account->auto_announcement ?? $this->callConfig->defaultAnnouncement()),
                'today_report' => $this->callReports->todayAutoCallSummary($biz),
            ] : null,
        ]);
    }

    public function missed(Request $request): Response
    {
        $biz = $this->biz($request);
        $adminAll = $request->user()?->is_platform_admin && ! ShopContext::isViewMode($request);

        if ($adminAll) {
            // Owner decision 2026-12-20: Admin sees ALL shops' pending
            // missed callbacks (with real MissedCallback IDs so admin
            // can resolve them under each callback's own business),
            // while each shop's own CallReportService reports stay 100%
            // isolated to that business.
            $bizNames = \App\Models\Business::pluck('name', 'id');
            $openCallbacks = \App\Models\MissedCallback::whereNull('result')
                ->orderByDesc('last_missed_at')->orderByDesc('id')->limit(200)->get();
            $orderIds = $openCallbacks->pluck('order_id')->filter()->unique()->all();
            $ordersById = $orderIds !== []
                ? Order::whereIn('id', $orderIds)->get(['id', 'business_id', 'invoice_no', 'customer_name'])->keyBy('id')
                : collect();
            $now = now();
            $rows = [];
            foreach ($openCallbacks as $cb) {
                $order = $cb->order_id ? $ordersById->get($cb->order_id) : null;
                if ($order && (int) $order->business_id !== (int) $cb->business_id) {
                    $order = null;
                }
                $at = $cb->last_missed_at ?? $cb->created_at ?? $now;
                $rows[] = [
                    'id' => (int) $cb->id,
                    'business_id' => (int) $cb->business_id,
                    'shop_name' => (string) ($bizNames[$cb->business_id] ?? ''),
                    'phone' => (string) $cb->customer_phone,
                    'name' => (string) ($cb->name ?: ($order?->customer_name ?: __('Unknown caller'))),
                    'order_id' => $cb->order_id ? (int) $cb->order_id : null,
                    'invoice' => (string) ($order?->invoice_no ?? ''),
                    'tries' => max(1, (int) $cb->tries),
                    'ago_minutes' => max(0, (int) floor($at->diffInSeconds($now, false) / 60)),
                    'last_missed_iso' => $at->toIso8601String(),
                    'last_try_at' => $at,
                    'last_try' => DhakaTime::fmt($at, 'd M, h:i A'),
                    'waiting' => $at->diffForHumans(),
                ];
            }
            foreach (self::pendingCallbacks(null) as $legacy) {
                $rows[] = $legacy;
            }
            $unmatched = PbxUnmatchedCall::latest('created_at')->limit(200)->get()->groupBy('phone');
            foreach ($unmatched as $phone => $list) {
                $latest = $list->first();
                $rows[] = [
                    'id' => 0,
                    'phone' => (string) $phone,
                    'name' => 'Unknown caller',
                    'order_id' => null,
                    'invoice' => '',
                    'tries' => $list->count(),
                    'ago_minutes' => $latest->created_at ? max(0, (int) floor($latest->created_at->diffInSeconds(now(), false) / 60)) : 0,
                    'last_try_at' => $latest->created_at,
                    'last_try' => DhakaTime::fmt($latest->created_at, 'd M, h:i A'),
                    'waiting' => $latest->created_at?->diffForHumans(),
                ];
            }
        } else {
            $rows = $this->callReports->missedCallbackRows($biz);
        }

        return Inertia::render('CallCenter/Missed', [
            'shell' => $this->shellProps($request, $biz),
            'rows' => $rows,
        ]);
    }

    public function history(Request $request): Response
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $isOwner = $this->callActor->isOwner($user, $biz);

        $statusFilter = (string) $request->query('status', 'all');
        if (! in_array($statusFilter, ['all', 'answered', 'missed'], true)) {
            $statusFilter = 'all';
        }
        $staffFilter = $isOwner ? (string) $request->query('staff', 'all') : 'self';

        $query = CallEvidence::where('business_id', $biz);
        if (! $isOwner) {
            $query->where('user_id', $user->id);
        } elseif ($staffFilter !== 'all' && $staffFilter !== '') {
            if ($staffFilter === 'auto') {
                $query->whereNull('user_id');
            } elseif (ctype_digit($staffFilter)) {
                $query->where('user_id', (int) $staffFilter);
            }
        }

        if ($statusFilter === 'answered') {
            $query->where('status', 'answered');
        } elseif ($statusFilter === 'missed') {
            $query->whereIn('status', ['missed', 'no_answer']);
        }

        $perPage = 7;
        $page = $query->orderByDesc('started_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
        $items = collect($page->items());

        $userIds = $items->pluck('user_id')->filter()->unique()->all();
        $userNames = $userIds !== [] ? User::whereIn('id', $userIds)->pluck('name', 'id') : collect();
        $orderIds = $items->pluck('order_id')->filter()->unique()->all();
        $invoices = $orderIds !== []
            ? Order::where('business_id', $biz)->whereIn('id', $orderIds)->pluck('invoice_no', 'id')
            : collect();

        $staffOptions = [];
        if ($isOwner) {
            $distinctUids = CallEvidence::where('business_id', $biz)->whereNotNull('user_id')->distinct()->pluck('user_id')->all();
            if ($distinctUids !== []) {
                foreach (User::whereIn('id', $distinctUids)->orderBy('name')->get(['id', 'name']) as $u) {
                    $staffOptions[] = ['value' => (string) $u->id, 'label' => (string) $u->name];
                }
            }
            if (CallEvidence::where('business_id', $biz)->whereNull('user_id')->exists()) {
                $staffOptions[] = ['value' => 'auto', 'label' => __('Auto call')];
            }
        }

        $now = now();

        return Inertia::render('CallCenter/History', [
            'shell' => $this->shellProps($request, $biz),
            'filters' => [
                'status' => $statusFilter,
                'staff' => $isOwner ? $staffFilter : 'all',
            ],
            'staff_options' => $staffOptions,
            'rows' => $items->map(function (CallEvidence $ev) use ($userNames, $invoices, $now) {
                $at = $ev->started_at ?? $ev->created_at ?? $now;
                $answered = $ev->status === 'answered';

                return [
                    'id' => (int) $ev->id,
                    'customer_name' => (string) ($ev->customer_name ?: __('Unknown')),
                    'customer_phone' => (string) ($ev->customer_phone ?? ''),
                    'invoice' => $ev->order_id && isset($invoices[$ev->order_id]) ? (string) $invoices[$ev->order_id] : '',
                    'staff_name' => $ev->user_id ? (string) ($userNames[$ev->user_id] ?? ('Staff #'.$ev->user_id)) : __('Auto call'),
                    'direction' => (string) $ev->direction,
                    'ago_minutes' => max(0, (int) floor($at->diffInSeconds($now, false) / 60)),
                    'duration_seconds' => (int) $ev->duration_seconds,
                    'status' => $answered ? 'answered' : 'missed',
                    'recording_url' => $ev->recording_url,
                ];
            })->values()->all(),
            'pagination' => [
                'current' => $page->currentPage(),
                'last' => max(1, $page->lastPage()),
                'total' => $page->total(),
            ],
        ]);
    }

    public function report(Request $request): Response
    {
        $biz = $this->biz($request);

        return Inertia::render('CallCenter/Report', [
            'shell' => $this->shellProps($request, $biz),
            'report' => $this->callReports->staffReport($biz, $request->user()),
            'review_tags' => OrderCallService::REVIEW_TAGS,
            // The shop's saved rules, or null = the page's own defaults.
            // Rules only: no score is computed or invented here.
            'scoring_rules' => $biz > 0 ? $this->settings->get("callcenter.{$biz}.scoring_rules") : null,
        ]);
    }

    /**
     * Save the shop's AI scoring RULES (weights/on-off) as shop settings
     * JSON. Storing rules invents no scores: scoring itself stays
     * unbuilt until recording/transcription exist. NOTE: the redesign
     * Save button currently only toasts and never posts here (design
     * problems list) - the endpoint is ready for the fixed button.
     */
    public function saveScoringRules(Request $request): RedirectResponse
    {
        // ShopContext directly, not biz(): no admin fallback shop for a write.
        $biz = ShopContext::id($request);
        abort_unless($biz > 0, 403);
        $this->requireOwner($request, $biz);
        $data = $request->validate([
            'rules' => ['required', 'array', 'min:1', 'max:20'],
            'rules.*.id' => ['required', 'string', 'max:60'],
            'rules.*.label' => ['required', 'string', 'max:160'],
            'rules.*.desc' => ['nullable', 'string', 'max:300'],
            'rules.*.weight' => ['required', 'numeric', 'min:0', 'max:50'],
            'rules.*.enabled' => ['boolean'],
        ]);
        $rules = collect($data['rules'])->unique('id')->map(fn ($r) => [
            'id' => $r['id'], 'label' => $r['label'], 'desc' => $r['desc'] ?? '',
            'weight' => (float) $r['weight'], 'enabled' => (bool) ($r['enabled'] ?? false),
        ])->values()->all();
        $this->settings->set("callcenter.{$biz}.scoring_rules", $rules, $request->user()->id);

        return back()->with('success', __('Scoring rules updated'));
    }

    // Legacy URL redirects so old bookmarks resolve cleanly.
    public function auto(): RedirectResponse
    {
        return redirect()->to('/call-center/orders?tab=auto');
    }

    public function aiReview(): RedirectResponse
    {
        return redirect()->to('/call-center/report?tab=ai');
    }

    public function team(): RedirectResponse
    {
        return redirect()->route('callcenter.report');
    }

    // ========================================================= Seller Actions

    public function submitPayment(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $kind = (string) $request->input('kind', '');
        try {
            $this->callPayments->submitPayment($biz, $kind, $request->all(), $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment submitted'));
    }

    public function contactPackage(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $this->callPayments->createContactLead($biz, $request->input('phone'));

        return back()->with('success', __('We will contact you shortly'));
    }

    public function useSharedNumber(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        try {
            $this->callPayments->useSharedNumber($biz, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Shared number is on'));
    }

    public function addStaff(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'phone' => ['required', 'string', 'max:25'],
        ]);

        try {
            $this->callStaff->addStaff($biz, (int) $data['user_id'], $data['phone'], $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Staff added'));
    }

    public function removeStaff(Request $request, int $staff): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $this->callStaff->removeStaff($biz, $staff, $request->user());

        return back()->with('success', __('Staff removed'));
    }

    public function saveLateMinutes(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $data = $request->validate([
            'late_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
        ]);

        $account = CallAccount::forBusiness($biz);
        $account->update(['late_minutes' => max(5, (int) $data['late_minutes'])]);

        return back()->with('success', __('Saved'));
    }

    public function testCall(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        try {
            $this->telephony->testCall($biz, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $request->session()->put('cc_just_done', true);

        return back()->with('success', __('Test call worked!'));
    }

    public function saveAutoSettings(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $account = CallAccount::forBusiness($biz);
        $updates = [];

        if ($request->has('auto_call_enabled')) {
            $enabled = $request->boolean('auto_call_enabled');
            if ($enabled && ($block = $this->callBlocker->forBusiness($biz, $request->user())) !== null) {
                return back()->with('error', $block['message']);
            }
            $updates['auto_call_enabled'] = $enabled;
            $this->settings->setLogged("autocall.{$biz}.enabled", $enabled, $request->user());
            if ($enabled && ! $this->settings->bizGet($biz, "autocall.{$biz}.enabled_at", 'autocall.enabled_at', null)) {
                $this->settings->setLogged("autocall.{$biz}.enabled_at", now()->toDateTimeString(), $request->user());
            }
        }

        if ($request->has('auto_key1_action')) {
            $data = $request->validate([
                'auto_key1_action' => ['required', 'in:confirm,tag,agent,none'],
            ]);
            $updates['auto_key1_action'] = $data['auto_key1_action'];
            $this->settings->setLogged("autocall.{$biz}.key1_action", $data['auto_key1_action'] === 'agent' ? 'transfer' : $data['auto_key1_action'], $request->user());
        }

        if ($request->has('auto_key2_action')) {
            $data = $request->validate([
                'auto_key2_action' => ['required', 'in:confirm,tag,agent,none'],
            ]);
            $updates['auto_key2_action'] = $data['auto_key2_action'];
            $this->settings->setLogged("autocall.{$biz}.key2_action", $data['auto_key2_action'] === 'agent' ? 'transfer' : $data['auto_key2_action'], $request->user());
        }

        if ($request->has('auto_announcement')) {
            $data = $request->validate([
                'auto_announcement' => ['nullable', 'string', 'max:1000'],
            ]);
            $updates['auto_announcement'] = (string) ($data['auto_announcement'] ?? '');
            $this->settings->setLogged("autocall.{$biz}.announcement", $updates['auto_announcement'], $request->user());
        }

        if ($updates !== []) {
            $account->update($updates);
        }

        $toast = isset($updates['auto_call_enabled']) && count($updates) === 1
            ? ($updates['auto_call_enabled'] ? __('Auto call on') : __('Auto call off'))
            : __('Saved');

        return back()->with('success', $toast);
    }

    public function runAutoBatch(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:100'],
            'order_ids.*' => ['integer'],
        ]);

        $block = $this->callBlocker->forBusiness($biz, $request->user());
        if ($block !== null) {
            return back()->with('error', $block['message']);
        }

        $ids = array_values(array_unique(array_map('intval', $data['order_ids'])));
        $validCount = Order::where('business_id', $biz)->whereIn('id', $ids)->count();
        if ($validCount === 0) {
            return back()->with('error', __('No orders waiting'));
        }
        if (! $request->user()->isPlatformAdmin() && $this->callBalance->minutes($biz) < $validCount) {
            return back()->with('error', __('Not enough balance'));
        }

        try {
            $this->telephony->runAutoBatch($biz, $ids, $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Auto calls started'));
    }

    public function startSessionCall(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        abort_unless($this->callActor->canWorkInCallCenter($user, $biz), 403);

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'order_id' => ['nullable', 'integer'],
            'missed_callback_id' => ['nullable', 'integer'],
            'customer_name' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $res = $this->telephony->startOutboundCall($user, $biz, $data['phone'], [
                'order_id' => $data['order_id'] ?? null,
                'missed_callback_id' => $data['missed_callback_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
            ]);
        } catch (DomainException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true] + $res);
    }

    public function markSessionAnswered(Request $request, int $id): JsonResponse
    {
        $biz = $this->biz($request);
        abort_unless($this->callActor->canWorkInCallCenter($request->user(), $biz), 403);

        try {
            $res = $this->telephony->markAnswered($biz, $id);
        } catch (DomainException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true] + $res);
    }

    public function endSessionCall(Request $request, int $id): JsonResponse
    {
        $biz = $this->biz($request);
        abort_unless($this->callActor->canWorkInCallCenter($request->user(), $biz), 403);

        try {
            $res = $this->telephony->hangup($biz, $id, [
                'no_answer' => $request->boolean('no_answer'),
                'elapsed_hint_sec' => $request->input('elapsed_sec'),
            ]);
        } catch (DomainException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true] + $res);
    }

    public function saveOrderResult(Request $request, int $order): RedirectResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        abort_unless($this->callActor->canWorkInCallCenter($user, $biz), 403);

        $data = $request->validate([
            'evidence_id' => ['required', 'integer'],
            'confirmed' => ['required', 'boolean'],
        ]);

        try {
            $this->orderCalls->recordOrderResult($biz, $order, (int) $data['evidence_id'], (bool) $data['confirmed'], $user);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['confirmed'] ? __('Order confirmed') : __('Kept in list'));
    }

    public function saveMissedResult(Request $request, int $callback): RedirectResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        abort_unless($this->callActor->canWorkInCallCenter($user, $biz), 403);

        $result = $request->input('result');
        $targetBiz = $biz;
        if ($user->isPlatformAdmin() && ! ShopContext::isViewMode($request)) {
            $cb = \App\Models\MissedCallback::whereNull('result')->findOrFail($callback);
            $targetBiz = (int) $cb->business_id;
        }
        $this->orderCalls->recordMissedCallbackResult($targetBiz, $callback, is_string($result) ? $result : null);

        return back()->with('success', $result === 'later' ? __('Kept in the list') : __('Removed from the list'));
    }

    public function saveReview(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);

        $data = $request->validate([
            'call_evidence_id' => ['required', 'integer'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:80'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->orderCalls->saveReview(
            $biz,
            (int) $data['call_evidence_id'],
            (array) ($data['tags'] ?? []),
            $data['note'] ?? null,
            $request->user()
        );

        return back()->with('success', __('Review saved'));
    }

    // ========================================================= Shared Helpers & Production Engine Endpoints (Untouched)

    public function pbxConfig(int $biz): array
    {
        $number = trim((string) $this->settings->bizGet($biz, "pbx.{$biz}.number", 'pbx.number', ''));
        $staffId = $this->settings->bizGet($biz, "pbx.{$biz}.staff_id", 'pbx.staff_id', null);

        return [
            'configured' => $number !== '',
            'number' => $number,
            'staff_id' => $staffId !== null && $staffId !== '' ? (int) $staffId : null,
            'ring_mode' => (string) $this->settings->bizGet($biz, "pbx.{$biz}.ring_mode", 'pbx.ring_mode', 'one_by_one'),
            'balance' => (float) $this->settings->bizGet($biz, "autocall.{$biz}.balance", "autocall.{$biz}.balance", 0),
        ];
    }

    public static function pbxConfigured(SettingsService $settings, int $biz): bool
    {
        return trim((string) $settings->bizGet($biz, "pbx.{$biz}.number", 'pbx.number', '')) !== '';
    }

    public static function pendingCallbacks(?int $biz, ?int $limit = null): array
    {
        $logs = CallLog::when($biz !== null, fn ($q) => $q->where('business_id', $biz))->finished()->latest('created_at')->latest('id')->limit(500)->get();
        $byPhone = [];
        foreach ($logs as $l) {
            $byPhone[$l->business_id.':'.$l->phone][] = $l;
        }
        $rows = [];
        foreach ($byPhone as $list) {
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

    public function requestNumber(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $this->settings->setLogged("pbx.{$biz}.number_requested", true, $request->user());

        return back()->with('success', 'Own number requested. We will assign one for your shop.');
    }

    public function connect(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $actor = $request->user();
        $owner = User::where('business_id', $biz)->where('is_owner', true)->first()
            ?? (isset($actor->business_id) && (int) $actor->business_id === $biz ? $actor : null)
            // The admin's own shop has no owner user row; he is it.
            ?? ($actor->isPlatformAdmin() ? $actor : null);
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
            Log::warning('Seat sync after one-click connect failed: '.$e->getMessage());
        }

        $complete = app(StorefrontService::class)->storeSetupComplete($biz);

        return redirect()->route($complete ? 'callcenter.setup' : 'storefront.setup')
            ->with('success', __('Call Center connected'));
    }

    public function buyMinutes(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $data = $request->validate(['package' => ['required', 'string', 'max:30']]);
        try {
            app(PaymentClaimService::class)->createCallMinutesClaim($biz, $data['package'], $request->user());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment request created - pay the total and submit your TrxID below.'));
    }

    public function submitMinutesPayment(Request $request, SellerPaymentClaim $claim): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        abort_unless((int) $claim->business_id === $biz && $claim->kind === SellerPaymentClaim::KIND_CALL_MINUTES, 404);
        $data = $request->validate([
            'method' => ['required', 'in:bKash,Nagad'],
            'sender_number' => ['required', 'string', 'max:30'],
            'trx_id' => ['required', 'string', 'max:60'],
        ]);
        try {
            app(PaymentClaimService::class)->submitPayment($claim, $data['method'], $data['sender_number'], $data['trx_id']);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Payment submitted - minutes will be added as soon as the admin confirms.'));
    }

    public function saveSetup(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $data = $request->validate([
            'number' => ['nullable', 'string', 'max:30'],
            'staff_id' => ['nullable', 'integer'],
            'ring_mode' => ['required', 'in:together,one_by_one'],
        ]);
        if (! empty($data['staff_id'])) {
            abort_unless(
                ($request->user()->isPlatformAdmin() && (int) $data['staff_id'] === (int) $request->user()->id)
                || User::where('business_id', $biz)->whereKey($data['staff_id'])->exists(),
                422
            );
        }
        $number = trim((string) ($data['number'] ?? ''));
        if ($number !== '' && $number !== $this->pbxSettings->trunkNumber()) {
            abort_unless(\App\Models\CallNumber::where('number', $number)
                ->where('business_id', $biz)
                ->where('status', \App\Models\CallNumber::ASSIGNED)->exists(), 422);
        }
        $actor = $request->user();
        $this->settings->setLogged("pbx.{$biz}.number", trim((string) ($data['number'] ?? '')), $actor);
        $this->settings->setLogged("pbx.{$biz}.staff_id", $data['staff_id'] ?? null, $actor);
        $this->settings->setLogged("pbx.{$biz}.ring_mode", $data['ring_mode'], $actor);

        try {
            if (! empty($data['staff_id'])) {
                $this->seats->ensure($biz, (int) $data['staff_id']);
            } else {
                $this->seats->remove($biz);
            }
        } catch (\Throwable $e) {
            Log::warning('Seat sync after PBX setup save failed: '.$e->getMessage());
        }

        return back()->with('success', __('PBX setup saved'));
    }

    public function saveRules(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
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

        return back()->with('success', __('Rules saved'));
    }

    public function log(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless($this->callActor->canWorkInCallCenter($request->user(), $biz), 403);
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
            'source' => 'manual',
            'order_id' => $order?->id,
            'phone' => $data['phone'],
            'staff_id' => $request->user()->id,
            'staff_name' => $request->user()->name,
            'outcome' => $data['outcome'],
            'minutes' => (int) ($data['minutes'] ?? 0),
        ]);
        if ($order) {
            $order->logActivity('action', 'PBX call: '.(self::OUTCOME_LABELS[$data['outcome']] ?? $data['outcome'])." by {$request->user()->name}", $request->user());
        }

        return back()->with('success', __('Call saved'));
    }

    private function scopedLog(Request $request, int $id): CallLog
    {
        if ($request->user()?->is_platform_admin && ! ShopContext::isViewMode($request)) {
            return CallLog::findOrFail($id);
        }

        return CallLog::where('business_id', $this->biz($request))->findOrFail($id);
    }

    private function actingCaller(Request $request, int $biz): User
    {
        $user = $request->user();
        if (ShopContext::isViewMode($request)) {
            $seatUserId = $this->pbxSettings->seatUserId($biz);
            $seatUser = $seatUserId !== null ? User::find($seatUserId) : null;
            if ($seatUser !== null) {
                return $seatUser;
            }
        }

        return $user;
    }

    public function phoneConfig(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $isSeat = $this->pbxSettings->seatUserId($biz) === (int) $user->id;
        $ready = $this->pbxSettings->bridgeConfigured();
        $config = $isSeat ? $this->seats->phoneConfig($biz, $user) : null;

        if ($config === null && $user->is_platform_admin) {
            // Only create a seat when the shop has NONE. ensure() on a
            // seat row held by someone else ROTATES it - the admin
            // opening his phone must never break the seller's seat
            // credentials just because the staff_id setting is empty.
            if ($biz > 0 && ! \App\Models\PbxSeat::where('business_id', $biz)->exists()) {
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

    public function startCall(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'phone' => ['nullable', 'string', 'max:30'],
            'order_id' => ['nullable', 'integer'],
        ]);
        try {
            $this->sync->pullEvents();
        } catch (\Throwable) {
        }
        if (! $request->user()->is_platform_admin
            && ($block = app(\App\Services\CallCenter\CallBlockReason::class)->forBusiness($biz))
            && ! ($block['code'] === 'setup_incomplete'
                && ($this->pbxSettings->number($biz) !== '' && $this->pbxSettings->seatUserId($biz)))) {
            return response()->json(['ok' => false, 'reason' => $block['code'] === 'no_balance' ? 'balance' : $block['code'], 'message' => $block['message']], 422);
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

    public function incomingLookup(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $phone = PbxPhone::norm($request->query('phone'));
        if ($phone === null) {
            return response()->json(['match' => false]);
        }
        $variants = [$phone, '88'.$phone, '+88'.$phone];
        $orders = Order::with('items')->where('business_id', $biz)->whereIn('customer_phone', $variants)->latest()->get();
        $logs = CallLog::where('business_id', $biz)->where('phone', $phone)->finished()->latest('created_at')->limit(20)->get();
        $missed = 0;
        foreach ($logs as $l) {
            if ($l->outcome === 'verified') {
                break;
            }
            if (in_array($l->outcome, self::MISSED, true)) {
                $missed++;
            }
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

    public function pendingIncoming(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $log = CallLog::query()
            ->when(! ($request->user()?->is_platform_admin && ! ShopContext::isViewMode($request)),
                fn ($q) => $q->where('business_id', $biz))
            ->where('direction', 'in')
            ->where('state', 'ringing')
            ->where('created_at', '>=', now()->subSeconds(60))
            ->latest('id')
            ->first();
        if ($log === null) {
            return response()->json(['call' => null]);
        }
        $variants = [$log->phone, '88'.$log->phone, '+88'.$log->phone];
        $name = Order::where('business_id', $log->business_id)
            ->whereIn('customer_phone', $variants)->latest()->value('customer_name');

        return response()->json(['call' => [
            'id' => $log->id,
            'business_id' => (int) $log->business_id,
            'phone' => $log->phone,
            'name' => $name,
            'age_sec' => max(0, (int) $log->created_at->diffInSeconds(now())),
        ]]);
    }

    public function recentCalls(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $logs = CallLog::query()
            ->when(! ($request->user()?->is_platform_admin && ! ShopContext::isViewMode($request)),
                fn ($q) => $q->where('business_id', $biz))
            ->whereIn('state', ['done', 'ending'])
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->latest('created_at')->limit(60)->get();
        $seen = [];
        $rows = [];
        foreach ($logs as $l) {
            if (isset($seen[$l->phone])) {
                continue;
            }
            $seen[$l->phone] = true;
            $variants = [$l->phone, '88'.$l->phone, '+88'.$l->phone];
            $order = Order::where('business_id', $l->business_id)->whereIn('customer_phone', $variants)->latest()->first();
            $rows[] = [
                'phone' => $l->phone,
                'name' => $order?->customer_name,
                'order_id' => $order?->id,
                'time' => DhakaTime::fmt($l->created_at, 'd M, h:i A'),
            ];
            if (count($rows) >= 10) {
                break;
            }
        }

        return response()->json(['rows' => $rows]);
    }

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

    public function autoToggle(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $actor = $request->user();
        $enabled = $request->boolean('enabled');
        if ($enabled && ! $actor->is_platform_admin
            && ($block = app(\App\Services\CallCenter\CallBlockReason::class)->forBusiness($biz))) {
            return back()->with('error', $block['message']);
        }
        $this->settings->setLogged("autocall.{$biz}.enabled", $enabled, $actor);
        \App\Models\CallAccount::forBusiness($biz)->update(['auto_call_enabled' => $enabled]);
        if ($enabled) {
            $this->settings->setLogged("autocall.{$biz}.enabled_at", now()->toDateTimeString(), $actor);
        }

        return back()->with('success', $enabled ? __('Auto calling is on') : __('Auto calling is off'));
    }

    public function autoStart(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->requireOwner($request, $biz);
        $ids = array_map('intval', (array) $request->input('order_ids', []));
        if (! $request->user()->is_platform_admin
            && ($block = app(\App\Services\CallCenter\CallBlockReason::class)->forBusiness($biz))) {
            return back()->with('error', $block['message']);
        }
        if (! $this->pbxSettings->bridgeConfigured()) {
            return back()->with('error', __('Auto call is not ready yet: the calling engine is not configured.'));
        }
        $r = $this->autoCalls->start($biz, $ids, $request->user());

        return back()->with('success', __('Auto call: :queued queued, :dialed calling now', $r));
    }
}
