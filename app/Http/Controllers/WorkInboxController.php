<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WorkTask;
use App\Services\WorkInboxService;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WorkInboxController extends Controller
{
    public function __construct(private readonly WorkInboxService $wi) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function staff(int $biz)
    {
        return User::where('business_id', $biz)->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role])->all();
    }

    private function assigneeLabel(WorkTask $t): string
    {
        if ($t->assignee_user_id) {
            return $t->assignee?->name ?? 'Staff';
        }
        if ($t->assignee_role) {
            return __(WorkInboxService::ASSIGNEES[$t->assignee_role] ?? $t->assignee_role);
        }

        return __('Nobody (Pool)');
    }

    /** Age text in the current locale (Bangla units or English units). */
    private function age($from, $to = null): string
    {
        return app()->getLocale() === 'bn'
            ? WorkInboxService::bnAge($from, $to)
            : WorkInboxService::ageEn($from, $to);
    }

    private function createdLabel(WorkTask $t): string
    {
        // Read the instant as Dhaka wall-clock throughout: the "today"
        // check, the Yesterday branch and the formatted time must all
        // agree (the raw Carbon formats in UTC, six hours early).
        $c = $t->created_at->copy()->setTimezone(DhakaTime::TZ);
        if ($c->toDateString() === DhakaTime::today()) {
            $mins = (int) $c->diffInMinutes(now());
            if ($mins < 60) {
                return __(':count minutes ago', ['count' => $mins]);
            }

            return __(':count hours ago', ['count' => intdiv($mins, 60)]);
        }
        if ($c->isYesterday()) {
            return __('Yesterday :time', ['time' => $c->format('H:i')]);
        }

        return $c->format('d M H:i');
    }

    private function dueLabel(WorkTask $t): ?array
    {
        if (! in_array($t->status, WorkTask::OPEN_STATUSES, true) || ! $t->due_at) {
            return null;
        }
        if ($t->due_at->isPast()) {
            // A task can be born overdue (manual task with a past due time):
            // never claim it has been overdue longer than it has existed -
            // the card also shows "Created: X ago", and the two contradicted.
            $since = $t->due_at->greaterThan($t->created_at) ? $t->due_at : $t->created_at;

            return ['text' => __('Overdue · :age over', ['age' => $this->age($since)]), 'chip' => 'chip-red'];
        }
        if (DhakaTime::fmt($t->due_at, 'Y-m-d') === DhakaTime::today()) {
            return ['text' => __('Due today'), 'chip' => 'chip-amber'];
        }
        if ($t->due_at->lte(now()->addDay())) {
            return ['text' => __('Time left :age', ['age' => $this->age(now(), $t->due_at)]), 'chip' => 'chip-amber'];
        }

        return null;
    }

    private function linkLabel(WorkTask $t): string
    {
        $link = (string) $t->link;

        return match (true) {
            str_starts_with($link, '/messages/inbox') => __('Open chat'),
            str_starts_with($link, '/messages/comments') => __('Open comments'),
            str_starts_with($link, '/delivery/ready') => __('Open Ready to Ship'),
            str_starts_with($link, '/delivery/parcels') => __('Open courier page'),
            str_starts_with($link, '/delivery/ledger') => __('Open ledger'),
            str_starts_with($link, '/inventory/ledger') => __('Open ledger'),
            str_starts_with($link, '/inventory/products') => __('Open product'),
            str_starts_with($link, '/inventory/warranty') => __('Open warranty'),
            str_starts_with($link, '/orders/block-list') => __('Open Block List'),
            str_starts_with($link, '/orders/autocall') => __('Open Auto Call'),
            str_starts_with($link, '/orders') => __('Open order'),
            str_starts_with($link, '/finance') => __('Open finance'),
            str_starts_with($link, '/marketing') => __('Open SMS page'),
            default => __('Open'),
        };
    }

    private function present(WorkTask $t): array
    {
        $catalog = WorkInboxService::catalog();
        $rule = $t->rule_key ? ($catalog[$t->rule_key] ?? null) : null;

        return [
            'id' => $t->id,
            'title' => $t->title,
            'detail' => $t->detail,
            'status' => $t->status,
            'priority' => $t->priority,
            'priority_label' => WorkInboxService::PRIORITIES[$t->priority] ?? $t->priority,
            'source' => $t->source,
            'source_label' => $t->source_label,
            'link' => $t->link,
            'link_label' => $this->linkLabel($t),
            'rule_num' => $rule['num'] ?? null,
            'rule_name' => $rule['name'] ?? null,
            'note_required' => $this->wi->noteRequired($t),
            'assignee_id' => $t->assignee_user_id,
            'assignee_label' => $this->assigneeLabel($t),
            'created_label' => $this->createdLabel($t),
            'due' => $this->dueLabel($t),
            'is_overdue' => $t->isOverdue(),
            'escalated' => (bool) $t->escalated,
            'done_note' => $t->done_note,
            'done_by_label' => $t->doneBy?->name,
            'done_label' => DhakaTime::fmt($t->done_at, 'd M H:i'),
            'auto_close_reason' => $t->auto_close_reason,
            'closed_label' => DhakaTime::fmt($t->closed_at, 'd M H:i'),
        ];
    }

    private function presentMany($tasks): array
    {
        return $tasks->map(fn (WorkTask $t) => $this->present($t))->all();
    }

    // ---------- pages ----------

    public function control(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $filters = [
            'status' => (string) $request->query('status', 'open'),
            'source' => (string) $request->query('source', ''),
            'assignee' => (string) $request->query('assignee', ''),
            'due' => (string) $request->query('due', ''),
            'q' => (string) $request->query('q', ''),
            'rule' => (string) $request->query('rule', ''),
        ];

        // Dashboard stuck boxes link here with ?rule=<rule_key,...> so the box
        // opens pre-filtered to its own work. Unknown keys are ignored.
        $catalog = WorkInboxService::catalog();
        $ruleKeys = array_values(array_intersect(
            array_filter(explode(',', $filters['rule'])),
            array_keys($catalog),
        ));
        // Names are lang keys - the page translates each one with t().
        $ruleLabel = array_map(fn ($k) => $catalog[$k]['name'], $ruleKeys);

        $open = WorkTask::where('business_id', $biz)->open();
        // "Not assigned" means no PERSON holds the task — the same
        // definition the assignee filter below uses (whereNull user).
        // The old count also required assignee_mode='pool', so a task
        // queued for a role (user still null) showed in the Pool filter
        // while this counter read 0.
        $unassignedCount = (clone $open)->whereNull('assignee_user_id')->count();
        $kpis = [
            'open_total' => (clone $open)->count(),
            'critical' => (clone $open)->where('priority', 'critical')->count(),
            'unassigned' => $unassignedCount,
            'pool' => $unassignedCount,
            'overdue' => (clone $open)->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            'done_today' => WorkTask::where('business_id', $biz)->where('status', 'done')
                ->whereBetween('done_at', DhakaTime::dayBoundsUtc(DhakaTime::today()))->count(),
        ];

        $pool = WorkTask::where('business_id', $biz)->open()
            ->whereNull('assignee_user_id')
            ->when($ruleKeys !== [], fn ($q) => $q->whereIn('rule_key', $ruleKeys))
            ->with(['assignee', 'doneBy'])->orderByRaw("CASE priority WHEN 'critical' THEN 0 WHEN 'urgent' THEN 1 ELSE 2 END")
            ->oldest('due_at')->get();

        $q = WorkTask::where('business_id', $biz)->with(['assignee', 'doneBy']);
        match ($filters['status']) {
            'open' => $q->open(),
            'progress' => $q->where('status', 'in_progress'),
            'done' => $q->whereIn('status', ['done', 'auto_closed']),
            'all' => $q,
            default => $q->open(),
        };
        if ($filters['source'] !== '') {
            $q->where('source', $filters['source']);
        }
        if ($filters['assignee'] === 'pool') {
            $q->whereNull('assignee_user_id');
        } elseif ($filters['assignee'] !== '') {
            $q->where('assignee_user_id', (int) $filters['assignee']);
        }
        if ($filters['due'] === 'overdue') {
            $q->whereNotNull('due_at')->where('due_at', '<', now());
        } elseif ($filters['due'] === 'today') {
            $q->whereBetween('due_at', DhakaTime::dayBoundsUtc(DhakaTime::today()));
        }
        if ($filters['q'] !== '') {
            $needle = '%' . $filters['q'] . '%';
            $q->where(fn ($w) => $w->where('title', 'like', $needle)->orWhere('source_label', 'like', $needle));
        }
        if ($ruleKeys !== []) {
            $q->whereIn('rule_key', $ruleKeys);
        }
        $tasks = $q->orderByRaw("CASE WHEN status IN ('open','in_progress') THEN 0 ELSE 1 END")
            ->orderByRaw("CASE priority WHEN 'critical' THEN 0 WHEN 'urgent' THEN 1 ELSE 2 END")
            ->oldest('due_at')->latest('id')->limit(300)->get();

        return Inertia::render('WorkInbox/Control', [
            'kpis' => $kpis,
            'poolTasks' => $this->presentMany($pool),
            'tasks' => $this->presentMany($tasks),
            'staff' => $this->staff($biz),
            'filters' => $filters,
            'ruleLabel' => $ruleLabel,
            'sources' => WorkInboxService::GROUPS + ['manual' => 'Manual'],
        ]);
    }

    public function my(Request $request): InertiaResponse|RedirectResponse
    {
        $biz = $this->biz($request);
        if (! $this->wi->myWorkEnabled($biz)) {
            return redirect('/work-inbox/control')->with('error', __('My Work is off for now - all work runs from Work Control'));
        }
        $me = $request->user()->id;
        $mine = WorkTask::where('business_id', $biz)
            ->where(fn ($q) => $q->where('assignee_user_id', $me)
                ->orWhere(fn ($q2) => $q2->where('assignee_mode', 'pool')->whereNull('assignee_user_id')))
            ->where(fn ($q) => $q->open()->orWhereBetween('done_at', DhakaTime::dayBoundsUtc(DhakaTime::today())))
            ->with(['assignee', 'doneBy'])
            ->orderByRaw("CASE WHEN status IN ('open','in_progress') THEN 0 ELSE 1 END")
            ->oldest('due_at')->latest('id')->limit(300)->get();

        $openMine = $mine->filter(fn (WorkTask $t) => in_array($t->status, WorkTask::OPEN_STATUSES, true));
        $kpis = [
            'open' => $openMine->count(),
            'overdue' => $openMine->filter(fn (WorkTask $t) => $t->isOverdue())->count(),
            'due_today' => $openMine->filter(fn (WorkTask $t) => $t->due_at && DhakaTime::fmt($t->due_at, 'Y-m-d') === DhakaTime::today())->count(),
            'critical' => $openMine->filter(fn (WorkTask $t) => $t->priority === 'critical')->count(),
            'done_today' => WorkTask::where('business_id', $biz)->where('done_by', $me)
                ->whereBetween('done_at', DhakaTime::dayBoundsUtc(DhakaTime::today()))->count(),
        ];

        return Inertia::render('WorkInbox/MyWork', [
            'kpis' => $kpis,
            'tasks' => $this->presentMany($mine),
            'staff' => $this->staff($biz),
            'sources' => WorkInboxService::GROUPS + ['manual' => 'Manual'],
        ]);
    }

    public function settings(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $cfg = $this->wi->ruleSettings($biz);
        $groups = [];
        foreach (WorkInboxService::GROUPS as $gkey => $glabel) {
            $rules = [];
            foreach (WorkInboxService::catalog() as $key => $def) {
                if ($def['group'] !== $gkey) {
                    continue;
                }
                $c = $cfg[$key];
                $rules[] = [
                    'key' => $key, 'num' => $def['num'], 'name' => $def['name'], 'desc' => $def['desc'],
                    'enabled' => $c['enabled'], 'value' => $c['value'], 'unit' => $c['unit'],
                    'priority' => $c['priority'], 'push' => $c['push'], 'assign' => $c['assign'], 'assign_user' => $c['assign_user'],
                    'immediate' => $def['unit'] === 'immediate',
                    'has_evaluator' => $this->wi->hasEvaluator($key),
                ];
            }
            $groups[] = ['key' => $gkey, 'label' => $glabel, 'count' => count($rules), 'rules' => $rules];
        }

        return Inertia::render('WorkInbox/Settings', [
            'groups' => $groups,
            'toggles' => [
                'notify_new' => $this->wi->toggle($biz, 'notify_new'),
                'notify_overdue' => $this->wi->toggle($biz, 'notify_overdue'),
                'auto_close' => $this->wi->toggle($biz, 'auto_close'),
                'my_work_enabled' => $this->wi->myWorkEnabled($biz),
            ],
            'staff' => $this->staff($biz),
            'priorities' => WorkInboxService::PRIORITIES,
            'assignees' => WorkInboxService::ASSIGNEES,
        ]);
    }

    // ---------- actions ----------

    public function saveSettings(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'rules' => ['array'],
            'toggles' => ['array'],
        ]);
        $this->wi->saveRuleSettings($biz, (array) ($data['rules'] ?? []));
        foreach (['notify_new', 'notify_overdue', 'auto_close', 'my_work_enabled'] as $name) {
            if (isset($data['toggles'][$name])) {
                $this->wi->setToggle($biz, $name, (bool) $data['toggles'][$name]);
            }
        }

        return back()->with('success', __('Work Inbox settings saved'));
    }

    public function store(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'detail' => ['nullable', 'string', 'max:1000'],
            'assign' => ['nullable', 'string', 'in:self,pool,user'],
            'assign_user' => ['nullable', 'integer'],
            'priority' => ['nullable', 'string', 'in:normal,urgent,critical'],
            'due_at' => ['nullable', 'date'],
        ]);
        $this->wi->createManual($biz, $request->user(), $data);

        return back()->with('success', __('Task created'));
    }

    public function reopen(Request $request, WorkTask $task): RedirectResponse
    {
        abort_unless($task->business_id === $this->biz($request), 404);
        $this->wi->reopen($task);

        return back()->with('success', __('Task reopened'));
    }

    public function runNow(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $stats = $this->wi->evaluate($biz);

        return back()->with('success', __('Rules checked: :created new, :closed auto-closed', [
            'created' => $stats['created'] ?? 0,
            'closed' => $stats['auto_closed'] ?? 0,
        ]));
    }

    public function start(Request $request, WorkTask $task): RedirectResponse
    {
        abort_unless($task->business_id === $this->biz($request), 404);
        $this->wi->start($task, $request->user());

        return back();
    }

    public function done(Request $request, WorkTask $task): RedirectResponse
    {
        abort_unless($task->business_id === $this->biz($request), 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $this->wi->markDone($task, $request->user(), $data['note'] ?? null);

        return back()->with('success', __('Task done'));
    }

    public function reassign(Request $request, WorkTask $task): RedirectResponse
    {
        abort_unless($task->business_id === $this->biz($request), 404);
        $data = $request->validate(['user_id' => ['nullable', 'integer']]);
        $userId = null;
        if (! empty($data['user_id'])) {
            $u = User::where('business_id', $this->biz($request))->find((int) $data['user_id']);
            $userId = $u?->id;
        }
        $this->wi->reassign($task, $userId);

        return back();
    }

    public function bulkDone(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']]);
        $res = $this->wi->bulkDone($biz, $request->user(), $data['ids']);
        $msg = __(':count tasks marked done', ['count' => $res['done']]);
        if ($res['skipped'] > 0) {
            $msg .= ' · ' . __(':count note-required tasks were skipped (mark them Done one by one)', ['count' => $res['skipped']]);
        }

        return back()->with('success', $msg);
    }
}
