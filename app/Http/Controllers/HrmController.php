<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\Sop;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use App\Support\CsvSafe;
use App\Support\DhakaTime;

class HrmController extends Controller
{
    public function __construct(private AttendanceService $att) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    /**
     * Who may run HRM day to day. This must say exactly what the
     * RouteRegistry gate says, or the design shows buttons that 403
     * (a legacy 'manager' string carries view ticks only) and hides
     * buttons from people the owner ticked HRM edit for. So: platform
     * admin, the shop owner (is_owner counts even without the legacy
     * role string), or the HRM edit tick itself.
     */
    private function canManage(Request $request): bool
    {
        $u = $request->user();

        return $u->is_platform_admin || $u->isShopOwner()
            || ($u->business_id !== null && $u->role === 'admin')
            || ! empty(\App\Support\RolePermissions::ticksFor($u)['hrm']['edit']);
    }

    private function adminOnly(Request $request): bool
    {
        $u = $request->user();

        return $u->is_platform_admin || $u->isShopOwner()
            || ($u->business_id !== null && $u->role === 'admin');
    }

    /** A real Y-m month, or this month: ?month=garbage / 2026-13 is not a 500. */
    private function month(Request $request): string
    {
        $month = (string) $request->query('month', '');

        return preg_match('/^(\d{4})-(\d{2})$/', $month, $m) && checkdate((int) $m[2], 1, (int) $m[1])
            ? $month
            : substr($this->att->todayDate(), 0, 7);
    }

    private function deny(): RedirectResponse
    {
        return back()->with('error', __('You do not have permission for this action.'));
    }

    /** Shared "today" row shape for the dashboard and attendance pages. */
    private function todayRows(int $biz, bool $withSalary = false): array
    {
        $grace = (int) $this->att->setting($biz, 'late_grace', 15);

        return $this->att->todayList($biz)->map(function (array $row) use ($grace, $withSalary) {
            $u = $row['user'];
            $r = $row['record'];
            $dept = $u->department();
            if (! $r) {
                [$key, $label] = ['absent', 'আসেনি'];
            } elseif ($r->status === 'leave') {
                [$key, $label] = ['leave', 'ছুটি'];
            } elseif (! $r->check_in_at) {
                [$key, $label] = ['absent', 'আসেনি'];
            } elseif ($r->status === 'late') {
                [$key, $label] = ['late', 'দেরি'];
            } elseif ($r->late_minutes > 0) {
                [$key, $label] = ['grace', 'দেরি (grace-এর ভিতরে)'];
            } else {
                [$key, $label] = ['present', 'এসেছে'];
            }

            return [
                'user_id' => $u->id,
                'name' => $u->name,
                'department' => $dept?->name,
                // The staffer's shift, when one is assigned — the page
                // shows "No shift assigned" without one (Round 2
                // finding 22) instead of a bare dash that reads as a
                // loading gap.
                'shift' => $u->shift()?->name,
                // Attendance times are stored as Dhaka wall-clock
                // (AttendanceService::nowDhaka) - display as stored.
                'check_in' => DhakaTime::fmtWall($r?->check_in_at, 'h:i A'),
                'check_out' => DhakaTime::fmtWall($r?->check_out_at, 'h:i A'),
                'status_key' => $key,
                'status_label' => $label,
                'late_minutes' => (int) ($r?->late_minutes ?? 0),
                'in_grace' => $key === 'grace',
                // The dashboard table's Salary column and Joined line
                // (parts.jsx). Salary only for people who run HRM -
                // a view-only staffer never receives it in the payload.
                // Users carry no phone/photo columns, so those stay
                // null (the design falls back to initials).
                'salary' => $withSalary && (float) $u->monthly_salary > 0 ? (float) $u->monthly_salary : null,
                'joining_date' => $u->created_at?->format('d M Y'),
                'phone' => null,
                'photo' => null,
            ];
        })->all();
    }

    private function pendingLeaves(int $biz): array
    {
        return LeaveRequest::where('business_id', $biz)
            ->where('status', 'pending')
            ->with('user')
            ->orderBy('from_date')
            ->get()
            ->map(fn (LeaveRequest $l) => [
                'id' => $l->id,
                'name' => $l->user?->name,
                'from' => $l->from_date->format('d M'),
                'to' => $l->to_date->format('d M'),
                'days' => $l->days(),
                'reason' => $l->reason,
            ])->all();
    }

    public function dashboard(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $rows = $this->todayRows($biz, $this->canManage($request));

        return Inertia::render('Hrm/Dashboard', [
            'stats' => [
                'total' => count($rows),
                'present' => collect($rows)->whereIn('status_key', ['present', 'late', 'grace'])->count(),
                'leave' => collect($rows)->where('status_key', 'leave')->count(),
                'late' => collect($rows)->where('status_key', 'late')->count(),
            ],
            'today' => $rows,
            'pending_leaves' => $this->pendingLeaves($biz),
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function attendance(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $user = $request->user();
        $tab = in_array($request->query('tab'), ['today', 'report', 'shifts'], true) ? $request->query('tab') : 'today';
        $month = $this->month($request);

        $mine = $this->att->currentRecord($user);
        $myRecord = $mine ? [
            'check_in' => DhakaTime::fmtWall($mine->check_in_at, 'h:i A'),
            'check_out' => DhakaTime::fmtWall($mine->check_out_at, 'h:i A'),
            'break_minutes' => (int) $mine->break_minutes,
            'on_break' => $mine->break_started_at !== null,
            'work_minutes' => $mine->workMinutes(),
            'status' => $mine->status,
        ] : null;

        $report = null;
        if ($tab === 'report') {
            $report = [
                'month' => $month,
                'working_days' => count($this->att->workingDaysInMonth($biz, $month)),
                'rows' => $this->att->monthSummary($biz, $month)->map(fn (array $r) => [
                    'name' => $r['user']->name,
                    'present' => $r['present'],
                    'late' => $r['late'],
                    'leave' => $r['leave'],
                    'absent' => $r['absent'],
                    'hours' => round($r['work_minutes'] / 60, 1),
                ])->all(),
            ];
        }

        // ALWAYS an array, on every tab: Attendance.jsx renders
        // shifts.length in the tab bar, and a default parameter does
        // not rescue an explicit null - null here crashed the whole
        // Attendance page on Today and Monthly Report.
        $shifts = Shift::where('business_id', $biz)->with('members')->orderBy('start_time')->get()
            ->map(fn (Shift $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'start' => substr((string) $s->start_time, 0, 5),
                'end' => substr((string) $s->end_time, 0, 5),
                'members' => $s->members->map(fn (User $m) => ['id' => $m->id, 'name' => $m->name])->all(),
            ])->all();

        return Inertia::render('Hrm/Attendance', [
            'tab' => $tab,
            'can_checkin' => ! $user->is_platform_admin && $user->business_id !== null && $user->role !== 'admin',
            'my_record' => $myRecord,
            'today' => $this->todayRows($biz),
            'pending_leaves' => $this->pendingLeaves($biz),
            'my_leaves' => LeaveRequest::where('business_id', $biz)->where('user_id', $user->id)
                ->latest()->limit(10)->get()
                ->map(fn (LeaveRequest $l) => [
                    'id' => $l->id,
                    'from' => $l->from_date->format('d M'),
                    'to' => $l->to_date->format('d M'),
                    'days' => $l->days(),
                    'reason' => $l->reason,
                    'status' => $l->status,
                ])->all(),
            'report' => $report,
            'shifts' => $shifts,
            'staff_options' => User::where('business_id', $biz)->where('staff_active', true)->orderBy('name')
                ->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function exportReport(Request $request)
    {
        $biz = $this->biz($request);
        $month = $this->month($request);
        $rows = $this->att->monthSummary($biz, $month);

        return response()->streamDownload(function () use ($rows) {
            echo "\xEF\xBB\xBF";
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Present', 'Late', 'Leave', 'Absent', 'Work hours']);
            foreach ($rows as $r) {
                fputcsv($out, [CsvSafe::cell($r['user']->name), $r['present'], $r['late'], $r['leave'], $r['absent'], round($r['work_minutes'] / 60, 1)]);
            }
            fclose($out);
        }, 'attendance-'.$month.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function checkIn(Request $request): RedirectResponse
    {
        // Admins are excluded from attendance by design - the today
        // list and the month report both skip role admin - so an owner
        // check-in would create a record nothing ever shows. Refuse it
        // here; the page does not offer the button either.
        // The platform admin too: he belongs to no shop, so his
        // check-in used to write business_id 0 and crash.
        $u = $request->user();
        if ($u->is_platform_admin || $u->business_id === null || $u->role === 'admin') {
            return back()->with('error', __('Admin logins are not counted in attendance.'));
        }
        try {
            $this->att->checkIn($request->user());

            return back()->with('success', __('Checked in.'));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function checkOut(Request $request): RedirectResponse
    {
        try {
            $this->att->checkOut($request->user());

            return back()->with('success', __('Checked out.'));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function breakToggle(Request $request): RedirectResponse
    {
        try {
            $record = $this->att->currentRecord($request->user());
            if ($record && $record->break_started_at) {
                $this->att->endBreak($request->user());

                return back()->with('success', __('Break ended - back to work.'));
            }
            $this->att->startBreak($request->user());

            return back()->with('success', __('Break started.'));
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function applyLeave(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
            'reason' => 'nullable|string|max:500',
        ]);
        LeaveRequest::create([
            'business_id' => $this->biz($request),
            'user_id' => $request->user()->id,
            ...$data,
        ]);

        return back()->with('success', __('Leave request sent.'));
    }

    public function decideLeave(Request $request, LeaveRequest $leave): RedirectResponse
    {
        if (! $this->canManage($request) || $leave->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        // A decision is final (Hunt W W4): re-deciding overwrote
        // decided_by/at and, on an approval -> rejection flip, left the
        // leave days the approval had written into attendance in place.
        if ($leave->status !== 'pending') {
            return back()->with('error', __('This leave request has already been decided.'));
        }
        // The applicant never decides their own leave (Hunt W W5): the
        // leave days feed payroll, so the decision needs a second person.
        if ((int) $leave->user_id === (int) $request->user()->id) {
            return back()->with('error', __('You cannot decide your own leave request.'));
        }
        $data = $request->validate(['decision' => 'required|in:approved,rejected']);
        $leave->update([
            'status' => $data['decision'],
            'decided_by' => $request->user()->id,
            'decided_at' => now('Asia/Dhaka'),
        ]);
        if ($data['decision'] === 'approved') {
            $cursor = $leave->from_date->copy();
            while ($cursor->lte($leave->to_date)) {
                $this->att->ensureLeaveRecords($leave->business_id, $cursor->toDateString());
                $cursor->addDay();
            }
        }

        return back()->with('success', $data['decision'] === 'approved' ? __('Leave approved.') : __('Leave request rejected.'));
    }

    // ---------- Departments & SOP ----------

    public function departments(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);

        return Inertia::render('Hrm/Departments', [
            'departments' => Department::where('business_id', $biz)->with(['head', 'members'])->orderBy('name')->get()
                ->map(fn (Department $d) => [
                    'id' => $d->id,
                    'name' => $d->name,
                    'head' => $d->head ? ['id' => $d->head->id, 'name' => $d->head->name] : null,
                    'members' => $d->members->map(fn (User $m) => ['id' => $m->id, 'name' => $m->name])->all(),
                ])->all(),
            'sops' => Sop::where('business_id', $biz)->with('department')->orderBy('title')->get()
                ->map(fn (Sop $s) => [
                    'id' => $s->id,
                    'title' => $s->title,
                    'department_id' => $s->department_id,
                    'department_name' => $s->department?->name,
                    'steps' => $s->steps ?? [],
                ])->all(),
            'staff_options' => User::where('business_id', $biz)->where('staff_active', true)->orderBy('name')
                ->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'can_manage' => $this->canManage($request),
        ]);
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        if (! $this->canManage($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'head_user_id' => ['nullable', Rule::exists('users', 'id')->where('business_id', $biz)],
            'member_ids' => 'array',
            'member_ids.*' => ['integer', Rule::exists('users', 'id')->where('business_id', $biz)],
        ]);
        $dept = Department::create(['business_id' => $biz, 'name' => $data['name'], 'head_user_id' => $data['head_user_id'] ?? null]);
        $this->syncMembers($dept, $data['member_ids'] ?? []);

        return back()->with('success', __('Department created.'));
    }

    public function updateDepartment(Request $request, Department $department): RedirectResponse
    {
        if (! $this->canManage($request) || $department->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'head_user_id' => ['nullable', Rule::exists('users', 'id')->where('business_id', $biz)],
            'member_ids' => 'array',
            'member_ids.*' => ['integer', Rule::exists('users', 'id')->where('business_id', $biz)],
        ]);
        $department->update(['name' => $data['name'], 'head_user_id' => $data['head_user_id'] ?? null]);
        $this->syncMembers($department, $data['member_ids'] ?? []);

        return back()->with('success', __('Department updated.'));
    }

    public function destroyDepartment(Request $request, Department $department): RedirectResponse
    {
        if (! $this->canManage($request) || $department->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        if ($department->members()->count() > 0) {
            return back()->with('error', __('This department still has staff - move them first, then delete it.'));
        }
        $department->delete();

        return back()->with('success', __('Department deleted.'));
    }

    /** One primary department per user: assigning here moves them out of any other. */
    private function syncMembers(Department $dept, array $memberIds): void
    {
        foreach ($memberIds as $uid) {
            $user = User::find($uid);
            $user?->departments()->detach();
        }
        $dept->members()->sync($memberIds);
    }

    public function storeSop(Request $request): RedirectResponse
    {
        if (! $this->canManage($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('business_id', $biz)],
            'steps_text' => 'required|string',
        ]);
        Sop::create([
            'business_id' => $biz,
            'title' => $data['title'],
            'department_id' => $data['department_id'] ?? null,
            'steps' => $this->parseSteps($data['steps_text']),
        ]);

        return back()->with('success', __('SOP created.'));
    }

    public function updateSop(Request $request, Sop $sop): RedirectResponse
    {
        if (! $this->canManage($request) || $sop->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('business_id', $biz)],
            'steps_text' => 'required|string',
        ]);
        $sop->update([
            'title' => $data['title'],
            'department_id' => $data['department_id'] ?? null,
            'steps' => $this->parseSteps($data['steps_text']),
        ]);

        return back()->with('success', __('SOP updated.'));
    }

    public function destroySop(Request $request, Sop $sop): RedirectResponse
    {
        if (! $this->canManage($request) || $sop->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $sop->delete();

        return back()->with('success', __('SOP deleted.'));
    }

    private function parseSteps(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text))));
    }

    // ---------- Shifts ----------

    public function storeShift(Request $request): RedirectResponse
    {
        if (! $this->canManage($request)) {
            return $this->deny();
        }
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
        ]);
        Shift::create(['business_id' => $this->biz($request), ...$data]);

        return back()->with('success', __('Shift created.'));
    }

    public function updateShift(Request $request, Shift $shift): RedirectResponse
    {
        if (! $this->canManage($request) || $shift->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
        ]);
        $shift->update($data);

        return back()->with('success', __('Shift updated.'));
    }

    public function destroyShift(Request $request, Shift $shift): RedirectResponse
    {
        if (! $this->canManage($request) || $shift->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        if ($shift->members()->count() > 0) {
            return back()->with('error', __('This shift still has staff - move them first, then delete it.'));
        }
        $shift->delete();

        return back()->with('success', __('Shift deleted.'));
    }

    public function assignShift(Request $request, Shift $shift): RedirectResponse
    {
        if (! $this->canManage($request) || $shift->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'member_ids' => 'array',
            'member_ids.*' => ['integer', Rule::exists('users', 'id')->where('business_id', $biz)],
        ]);
        foreach ($data['member_ids'] ?? [] as $uid) {
            User::find($uid)?->shifts()->detach();
        }
        $shift->members()->sync($data['member_ids'] ?? []);

        return back()->with('success', __('Shift staff assigned.'));
    }

    // Staff logins and roles live in Settings → Staff & Roles
    // (StaffRolesController) since ধাপ ৪ - the old User & Role
    // page was removed from HRM on purpose (single-home rule).

    // ---------- HR Settings ----------

    public function settings(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);

        return Inertia::render('Hrm/Settings', [
            'settings' => [
                'late_grace' => (int) $this->att->setting($biz, 'late_grace', 15),
                'max_break' => (int) $this->att->setting($biz, 'max_break', 60),
                'weekly_off' => (string) $this->att->setting($biz, 'weekly_off', 'Friday'),
                'require_checkin' => (bool) $this->att->setting($biz, 'require_checkin', false),
                'auto_checkout' => (bool) $this->att->setting($biz, 'auto_checkout', true),
                'payroll_enabled' => (bool) $this->att->setting($biz, 'payroll_enabled', false),
            ],
            'holidays' => Holiday::where('business_id', $biz)->orderBy('date')->get()
                ->map(fn (Holiday $h) => ['id' => $h->id, 'date' => $h->date->toDateString(), 'name' => $h->name])->all(),
            'can_manage' => $this->adminOnly($request),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        if (! $this->adminOnly($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'late_grace' => 'required|integer|min:0|max:120',
            'max_break' => 'required|integer|min:0|max:480',
            'weekly_off' => 'required|in:Saturday,Sunday,Monday,Tuesday,Wednesday,Thursday,Friday',
            'require_checkin' => 'boolean',
            'auto_checkout' => 'boolean',
            'payroll_enabled' => 'boolean',
        ]);
        foreach ($data as $name => $value) {
            if (in_array($name, ['require_checkin', 'auto_checkout', 'payroll_enabled'], true)) {
                $value = (bool) $value; // keep the change log's On/Off shape
            }
            $this->att->setSetting($biz, $name, $value, $request->user()->id, $request->user());
        }

        return back()->with('success', __('HR settings updated.'));
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        if (! $this->canManage($request)) {
            return $this->deny();
        }
        $biz = $this->biz($request);
        $data = $request->validate([
            'date' => ['required', 'date'],
            'name' => 'required|string|max:120',
        ]);
        if (Holiday::where('business_id', $biz)->whereDate('date', $data['date'])->exists()) {
            throw ValidationException::withMessages(['date' => __('A holiday already exists on this date.')]);
        }
        Holiday::create(['business_id' => $biz, ...$data]);

        return back()->with('success', __('Holiday added.'));
    }

    public function destroyHoliday(Request $request, Holiday $holiday): RedirectResponse
    {
        if (! $this->canManage($request) || $holiday->business_id !== $this->biz($request)) {
            return $this->deny();
        }
        $holiday->delete();

        return back()->with('success', __('Holiday deleted.'));
    }
}
