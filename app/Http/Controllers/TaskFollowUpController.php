<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\FollowUp;
use App\Models\Order;
use App\Models\TeamTask;
use App\Models\User;
use App\Models\WorkTask;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Task & Follow-up Module:
 * - Task Board (/tasks/board)
 * - Agent Cockpit (/tasks/cockpit)
 * - Follow-up Management (/tasks/follow-ups)
 * - My Follow-ups (/tasks/my-follow-ups)
 * - Follow-up Performance (/tasks/performance)
 */
class TaskFollowUpController extends Controller
{
    private function biz(Request $request): int
    {
        return ShopContext::id($request);
    }

    private function staffOptions(int $biz): array
    {
        return User::where('business_id', $biz)
            ->where(fn ($q) => $q->where('staff_active', true)->orWhere('is_owner', true))
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role])
            ->all();
    }

    private function formatTask(TeamTask $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
            'status' => $t->status,
            'priority' => $t->priority,
            'category' => $t->category ?: 'general',
            'assignee_user_id' => $t->assignee_user_id,
            'assignee_name' => $t->assignee?->name,
            'creator_name' => $t->creator?->name,
            'order_id' => $t->order_id,
            'order_invoice' => $t->order?->invoice_no,
            'customer_id' => $t->customer_id,
            'customer_name' => $t->customer?->name,
            'due_at' => $t->due_at ? DhakaTime::fmt($t->due_at, 'd M Y, h:i A') : null,
            'due_at_input' => $t->due_at ? $t->due_at->copy()->setTimezone(DhakaTime::TZ)->format('Y-m-d\TH:i') : '',
            'is_overdue' => $t->isOverdue(),
            'completed_at' => $t->completed_at ? DhakaTime::fmt($t->completed_at, 'd M Y, h:i A') : null,
            'completion_note' => $t->completion_note,
            'created_at' => DhakaTime::fmt($t->created_at, 'd M Y'),
        ];
    }

    private function formatFollowUp(FollowUp $f): array
    {
        return [
            'id' => $f->id,
            'customer_name' => $f->customer_name,
            'customer_phone' => $f->customer_phone,
            'customer_id' => $f->customer_id,
            'order_id' => $f->order_id,
            'order_invoice' => $f->order?->invoice_no,
            'type' => $f->type,
            'channel' => $f->channel,
            'priority' => $f->priority,
            'status' => $f->status,
            'outcome' => $f->outcome,
            'notes' => $f->notes,
            'outcome_note' => $f->outcome_note,
            'assignee_user_id' => $f->assignee_user_id,
            'assignee_name' => $f->assignee?->name,
            'scheduled_at' => DhakaTime::fmt($f->scheduled_at, 'd M Y, h:i A'),
            'scheduled_at_input' => $f->scheduled_at ? $f->scheduled_at->copy()->setTimezone(DhakaTime::TZ)->format('Y-m-d\TH:i') : '',
            'is_overdue' => $f->isOverdue(),
            'completed_at' => $f->completed_at ? DhakaTime::fmt($f->completed_at, 'd M Y, h:i A') : null,
            'next_follow_up_id' => $f->next_follow_up_id,
        ];
    }

    public function board(Request $request): Response
    {
        $biz = $this->biz($request);
        $filters = [
            'priority' => (string) $request->query('priority', ''),
            'assignee' => (string) $request->query('assignee', ''),
            'category' => (string) $request->query('category', ''),
            'q' => trim((string) $request->query('q', '')),
        ];

        $q = TeamTask::where('business_id', $biz)
            ->with(['assignee', 'creator', 'order', 'customer']);

        if ($filters['priority'] !== '' && in_array($filters['priority'], TeamTask::PRIORITIES, true)) {
            $q->where('priority', $filters['priority']);
        }
        if ($filters['assignee'] === 'unassigned') {
            $q->whereNull('assignee_user_id');
        } elseif ($filters['assignee'] !== '' && is_numeric($filters['assignee'])) {
            $q->where('assignee_user_id', (int) $filters['assignee']);
        }
        if ($filters['category'] !== '' && in_array($filters['category'], TeamTask::CATEGORIES, true)) {
            $q->where('category', $filters['category']);
        }
        if ($filters['q'] !== '') {
            $needle = '%'.$filters['q'].'%';
            $q->where(fn ($w) => $w->where('title', 'like', $needle)->orWhere('description', 'like', $needle));
        }

        $tasks = $q->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->oldest('due_at')
            ->latest('id')
            ->limit(300)
            ->get();

        $allCounts = TeamTask::where('business_id', $biz);
        $kpis = [
            'open_total' => (clone $allCounts)->open()->count(),
            'todo' => (clone $allCounts)->where('status', 'todo')->count(),
            'in_progress' => (clone $allCounts)->where('status', 'in_progress')->count(),
            'waiting' => (clone $allCounts)->where('status', 'waiting')->count(),
            'overdue' => (clone $allCounts)->open()->whereNotNull('due_at')->where('due_at', '<', now())->count(),
            'done_today' => (clone $allCounts)->where('status', 'done')
                ->whereBetween('completed_at', DhakaTime::dayBoundsUtc(DhakaTime::today()))->count(),
        ];

        $recentOrders = Order::where('business_id', $biz)->latest('id')->limit(30)
            ->get(['id', 'invoice_no', 'customer_name'])
            ->map(fn (Order $o) => ['id' => $o->id, 'label' => trim(($o->invoice_no ?: '#'.$o->id).' - '.($o->customer_name ?: ''))])
            ->all();

        return Inertia::render('Tasks/Board', [
            'kpis' => $kpis,
            'tasks' => $tasks->map(fn (TeamTask $t) => $this->formatTask($t))->all(),
            'staff' => $this->staffOptions($biz),
            'recentOrders' => $recentOrders,
            'filters' => $filters,
        ]);
    }

    public function cockpit(Request $request): Response
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $todayBounds = DhakaTime::dayBoundsUtc(DhakaTime::today());

        $myTasks = TeamTask::where('business_id', $biz)
            ->open()
            ->where(fn ($q) => $q->where('assignee_user_id', $user->id)->orWhereNull('assignee_user_id'))
            ->with(['assignee', 'creator', 'order', 'customer'])
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->oldest('due_at')
            ->limit(50)
            ->get();

        $myFollowUps = FollowUp::where('business_id', $biz)
            ->where('status', 'scheduled')
            ->where(fn ($q) => $q->where('assignee_user_id', $user->id)->orWhereNull('assignee_user_id'))
            ->with(['assignee', 'order', 'customer'])
            ->orderBy('scheduled_at')
            ->limit(50)
            ->get();

        $workInboxAlerts = Schema::hasTable('work_tasks')
            ? WorkTask::where('business_id', $biz)
                ->open()
                ->where(fn ($q) => $q->where('assignee_user_id', $user->id)->orWhereNull('assignee_user_id'))
                ->orderByRaw("CASE priority WHEN 'critical' THEN 0 WHEN 'urgent' THEN 1 ELSE 2 END")
                ->oldest('due_at')
                ->limit(15)
                ->get()
                ->map(fn (WorkTask $w) => [
                    'id' => $w->id,
                    'title' => $w->title,
                    'priority' => $w->priority,
                    'source_label' => $w->source_label,
                    'link' => $w->link,
                    'overdue' => $w->due_at && $w->due_at->isPast(),
                ])->all()
            : [];

        $kpis = [
            'due_followups' => $myFollowUps->filter(fn (FollowUp $f) => $f->scheduled_at <= $todayBounds[1])->count(),
            'overdue_followups' => $myFollowUps->filter(fn (FollowUp $f) => $f->isOverdue())->count(),
            'open_tasks' => $myTasks->count(),
            'completed_today' => FollowUp::where('business_id', $biz)
                ->where('assignee_user_id', $user->id)
                ->where('status', 'completed')
                ->whereBetween('completed_at', $todayBounds)->count()
                + TeamTask::where('business_id', $biz)
                    ->where('assignee_user_id', $user->id)
                    ->where('status', 'done')
                    ->whereBetween('completed_at', $todayBounds)->count(),
        ];

        return Inertia::render('Tasks/Cockpit', [
            'kpis' => $kpis,
            'tasks' => $myTasks->map(fn (TeamTask $t) => $this->formatTask($t))->all(),
            'followUps' => $myFollowUps->map(fn (FollowUp $f) => $this->formatFollowUp($f))->all(),
            'workInboxAlerts' => $workInboxAlerts,
            'staff' => $this->staffOptions($biz),
        ]);
    }

    public function followUps(Request $request): Response
    {
        $biz = $this->biz($request);
        $filters = [
            'status' => (string) $request->query('status', 'scheduled'),
            'assignee' => (string) $request->query('assignee', ''),
            'type' => (string) $request->query('type', ''),
            'q' => trim((string) $request->query('q', '')),
        ];

        $q = FollowUp::where('business_id', $biz)->with(['assignee', 'order', 'customer']);
        if ($filters['status'] === 'overdue') {
            $q->where('status', 'scheduled')->where('scheduled_at', '<', now());
        } elseif ($filters['status'] !== 'all' && in_array($filters['status'], FollowUp::STATUSES, true)) {
            $q->where('status', $filters['status']);
        }
        if ($filters['assignee'] === 'unassigned') {
            $q->whereNull('assignee_user_id');
        } elseif ($filters['assignee'] !== '' && is_numeric($filters['assignee'])) {
            $q->where('assignee_user_id', (int) $filters['assignee']);
        }
        if ($filters['type'] !== '' && in_array($filters['type'], FollowUp::TYPES, true)) {
            $q->where('type', $filters['type']);
        }
        if ($filters['q'] !== '') {
            $needle = '%'.$filters['q'].'%';
            $q->where(fn ($w) => $w->where('customer_name', 'like', $needle)
                ->orWhere('customer_phone', 'like', $needle)
                ->orWhere('notes', 'like', $needle));
        }

        $items = $q->orderByRaw("CASE WHEN status = 'scheduled' THEN 0 ELSE 1 END")
            ->orderBy('scheduled_at')
            ->limit(300)
            ->get();

        $todayBounds = DhakaTime::dayBoundsUtc(DhakaTime::today());
        $base = FollowUp::where('business_id', $biz);
        $kpis = [
            'scheduled' => (clone $base)->where('status', 'scheduled')->count(),
            'overdue' => (clone $base)->where('status', 'scheduled')->where('scheduled_at', '<', now())->count(),
            'due_today' => (clone $base)->where('status', 'scheduled')->whereBetween('scheduled_at', $todayBounds)->count(),
            'completed_today' => (clone $base)->where('status', 'completed')->whereBetween('completed_at', $todayBounds)->count(),
        ];

        $recentOrders = Order::where('business_id', $biz)->latest('id')->limit(30)
            ->get(['id', 'invoice_no', 'customer_name', 'customer_phone'])
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'invoice_no' => $o->invoice_no ?: '#'.$o->id,
                'customer_name' => $o->customer_name ?: '',
                'customer_phone' => $o->customer_phone ?: '',
            ])->all();

        return Inertia::render('Tasks/FollowUps', [
            'kpis' => $kpis,
            'followUps' => $items->map(fn (FollowUp $f) => $this->formatFollowUp($f))->all(),
            'staff' => $this->staffOptions($biz),
            'recentOrders' => $recentOrders,
            'filters' => $filters,
        ]);
    }

    public function myFollowUps(Request $request): Response
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $tab = (string) $request->query('status', 'scheduled');

        $q = FollowUp::where('business_id', $biz)
            ->where(fn ($w) => $w->where('assignee_user_id', $user->id)->orWhereNull('assignee_user_id'))
            ->with(['assignee', 'order', 'customer']);

        if ($tab === 'overdue') {
            $q->where('status', 'scheduled')->where('scheduled_at', '<', now());
        } elseif ($tab === 'completed') {
            $q->whereIn('status', ['completed', 'missed', 'cancelled']);
        } else {
            $q->where('status', 'scheduled');
        }

        $items = $q->orderBy('scheduled_at')->limit(200)->get();
        $todayBounds = DhakaTime::dayBoundsUtc(DhakaTime::today());
        $mine = FollowUp::where('business_id', $biz)
            ->where(fn ($w) => $w->where('assignee_user_id', $user->id)->orWhereNull('assignee_user_id'));

        $kpis = [
            'scheduled' => (clone $mine)->where('status', 'scheduled')->count(),
            'overdue' => (clone $mine)->where('status', 'scheduled')->where('scheduled_at', '<', now())->count(),
            'due_today' => (clone $mine)->where('status', 'scheduled')->whereBetween('scheduled_at', $todayBounds)->count(),
            'completed_today' => (clone $mine)->where('status', 'completed')->whereBetween('completed_at', $todayBounds)->count(),
        ];

        return Inertia::render('Tasks/MyFollowUps', [
            'kpis' => $kpis,
            'followUps' => $items->map(fn (FollowUp $f) => $this->formatFollowUp($f))->all(),
            'statusFilter' => $tab,
            'staff' => $this->staffOptions($biz),
        ]);
    }

    public function performance(Request $request): Response
    {
        $biz = $this->biz($request);
        $days = in_array((int) $request->query('days', 30), [7, 14, 30, 90], true) ? (int) $request->query('days', 30) : 30;
        $since = now()->subDays($days)->startOfDay();

        $followUps = FollowUp::where('business_id', $biz)
            ->where('created_at', '>=', $since)
            ->get();
        $tasks = TeamTask::where('business_id', $biz)
            ->where('created_at', '>=', $since)
            ->get();

        $staff = $this->staffOptions($biz);
        $agents = [];
        foreach ($staff as $s) {
            $uid = $s['id'];
            $fu = $followUps->where('assignee_user_id', $uid);
            $fuTotal = $fu->count();
            $fuDone = $fu->where('status', 'completed')->count();
            $fuOverdue = $fu->filter(fn (FollowUp $f) => $f->isOverdue())->count();
            $fuOnTime = $fu->filter(fn (FollowUp $f) => $f->status === 'completed' && $f->completed_at && $f->scheduled_at && $f->completed_at->lte($f->scheduled_at->copy()->addMinutes(30)))->count();
            $fuConfirmed = $fu->whereIn('outcome', ['confirmed', 'converted'])->count();

            $tk = $tasks->where('assignee_user_id', $uid);
            $tkTotal = $tk->count();
            $tkDone = $tk->where('status', 'done')->count();

            $agents[] = [
                'id' => $uid,
                'name' => $s['name'],
                'followups_total' => $fuTotal,
                'followups_completed' => $fuDone,
                'followups_overdue' => $fuOverdue,
                'completion_rate' => $fuTotal > 0 ? round(($fuDone / $fuTotal) * 100, 1) : 0.0,
                'on_time_rate' => $fuDone > 0 ? round(($fuOnTime / $fuDone) * 100, 1) : 0.0,
                'conversion_rate' => $fuDone > 0 ? round(($fuConfirmed / $fuDone) * 100, 1) : 0.0,
                'tasks_total' => $tkTotal,
                'tasks_done' => $tkDone,
            ];
        }

        usort($agents, fn ($a, $b) => ($b['followups_completed'] + $b['tasks_done']) <=> ($a['followups_completed'] + $a['tasks_done']));

        $totalFu = $followUps->count();
        $doneFu = $followUps->where('status', 'completed')->count();
        $confirmedFu = $followUps->whereIn('outcome', ['confirmed', 'converted'])->count();
        $overdueFu = $followUps->filter(fn (FollowUp $f) => $f->isOverdue())->count();

        return Inertia::render('Tasks/Performance', [
            'days' => $days,
            'summary' => [
                'followups_total' => $totalFu,
                'followups_completed' => $doneFu,
                'followups_overdue' => $overdueFu,
                'completion_rate' => $totalFu > 0 ? round(($doneFu / $totalFu) * 100, 1) : 0.0,
                'conversion_rate' => $doneFu > 0 ? round(($confirmedFu / $doneFu) * 100, 1) : 0.0,
                'tasks_total' => $tasks->count(),
                'tasks_done' => $tasks->where('status', 'done')->count(),
            ],
            'agents' => $agents,
        ]);
    }

    // ---------- Task CRUD ----------

    public function storeTask(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(TeamTask::STATUSES)],
            'priority' => ['nullable', Rule::in(TeamTask::PRIORITIES)],
            'category' => ['nullable', Rule::in(TeamTask::CATEGORIES)],
            'assignee_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $biz)],
            'order_id' => ['nullable', 'integer', Rule::exists('orders', 'id')->where('business_id', $biz)],
            'due_at' => ['nullable', 'date'],
        ]);

        TeamTask::create([
            'business_id' => $biz,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'todo',
            'priority' => $data['priority'] ?? 'normal',
            'category' => $data['category'] ?? 'general',
            'assignee_user_id' => $data['assignee_user_id'] ?? null,
            'created_by' => $request->user()?->id,
            'order_id' => $data['order_id'] ?? null,
            'due_at' => ! empty($data['due_at']) ? Carbon::parse($data['due_at'], DhakaTime::TZ)->utc() : null,
        ]);

        return back()->with('success', __('Task created.'));
    }

    public function updateTask(Request $request, TeamTask $task): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $task->business_id === $biz, 404);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(TeamTask::STATUSES)],
            'priority' => ['required', Rule::in(TeamTask::PRIORITIES)],
            'category' => ['nullable', Rule::in(TeamTask::CATEGORIES)],
            'assignee_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $biz)],
            'order_id' => ['nullable', 'integer', Rule::exists('orders', 'id')->where('business_id', $biz)],
            'due_at' => ['nullable', 'date'],
        ]);

        $wasDone = $task->status === 'done';
        $isDone = $data['status'] === 'done';

        $task->update([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'],
            'priority' => $data['priority'],
            'category' => $data['category'] ?? 'general',
            'assignee_user_id' => $data['assignee_user_id'] ?? null,
            'order_id' => $data['order_id'] ?? null,
            'due_at' => ! empty($data['due_at']) ? Carbon::parse($data['due_at'], DhakaTime::TZ)->utc() : null,
            'completed_at' => $isDone ? ($wasDone ? $task->completed_at : now()) : null,
        ]);

        return back()->with('success', __('Task updated.'));
    }

    public function updateTaskStatus(Request $request, TeamTask $task): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $task->business_id === $biz, 404);

        $data = $request->validate([
            'status' => ['required', Rule::in(TeamTask::STATUSES)],
            'completion_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $task->update([
            'status' => $data['status'],
            'completed_at' => $data['status'] === 'done' ? now() : null,
            'completion_note' => $data['completion_note'] ?? $task->completion_note,
        ]);

        return back()->with('success', __('Task status updated.'));
    }

    public function destroyTask(Request $request, TeamTask $task): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $task->business_id === $biz, 404);
        $task->delete();

        return back()->with('success', __('Task deleted.'));
    }

    // ---------- Follow-up CRUD & Outcome Logging ----------

    public function storeFollowUp(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:160'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'order_id' => ['nullable', 'integer', Rule::exists('orders', 'id')->where('business_id', $biz)],
            'type' => ['nullable', Rule::in(FollowUp::TYPES)],
            'channel' => ['nullable', Rule::in(FollowUp::CHANNELS)],
            'priority' => ['nullable', Rule::in(FollowUp::PRIORITIES)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assignee_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $biz)],
            'scheduled_at' => ['required', 'date'],
        ]);

        FollowUp::create([
            'business_id' => $biz,
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'] ?? null,
            'order_id' => $data['order_id'] ?? null,
            'type' => $data['type'] ?? 'callback',
            'channel' => $data['channel'] ?? 'phone',
            'priority' => $data['priority'] ?? 'normal',
            'status' => 'scheduled',
            'notes' => $data['notes'] ?? null,
            'assignee_user_id' => $data['assignee_user_id'] ?? $request->user()?->id,
            'created_by' => $request->user()?->id,
            'scheduled_at' => Carbon::parse($data['scheduled_at'], DhakaTime::TZ)->utc(),
        ]);

        return back()->with('success', __('Follow-up scheduled.'));
    }

    public function logFollowUpOutcome(Request $request, FollowUp $followUp): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $followUp->business_id === $biz, 404);

        $data = $request->validate([
            'outcome' => ['required', Rule::in(FollowUp::OUTCOMES)],
            'outcome_note' => ['nullable', 'string', 'max:1000'],
            'next_scheduled_at' => ['nullable', 'date'],
        ]);

        $nextId = null;
        if (! empty($data['next_scheduled_at'])) {
            $next = FollowUp::create([
                'business_id' => $biz,
                'customer_name' => $followUp->customer_name,
                'customer_phone' => $followUp->customer_phone,
                'customer_id' => $followUp->customer_id,
                'order_id' => $followUp->order_id,
                'type' => 'callback',
                'channel' => $followUp->channel,
                'priority' => $followUp->priority,
                'status' => 'scheduled',
                'notes' => $data['outcome_note'] ?: $followUp->notes,
                'assignee_user_id' => $followUp->assignee_user_id ?: $request->user()?->id,
                'created_by' => $request->user()?->id,
                'scheduled_at' => Carbon::parse($data['next_scheduled_at'], DhakaTime::TZ)->utc(),
            ]);
            $nextId = $next->id;
        }

        $followUp->update([
            'status' => $data['outcome'] === 'cancelled' ? 'cancelled' : 'completed',
            'outcome' => $data['outcome'],
            'outcome_note' => $data['outcome_note'] ?? null,
            'completed_at' => now(),
            'next_follow_up_id' => $nextId,
        ]);

        return back()->with('success', $nextId ? __('Outcome logged and next callback scheduled.') : __('Follow-up outcome logged.'));
    }

    public function bulkReassignFollowUps(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'assignee_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $biz)],
        ]);

        $count = FollowUp::where('business_id', $biz)
            ->whereIn('id', $data['ids'])
            ->update(['assignee_user_id' => $data['assignee_user_id'] ?? null]);

        return back()->with('success', __(':count follow-ups reassigned.', ['count' => $count]));
    }

    public function destroyFollowUp(Request $request, FollowUp $followUp): RedirectResponse
    {
        $biz = $this->biz($request);
        abort_unless((int) $followUp->business_id === $biz, 404);
        $followUp->delete();

        return back()->with('success', __('Follow-up deleted.'));
    }
}
