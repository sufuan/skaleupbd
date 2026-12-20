<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Role;
use App\Models\Shift;
use App\Models\Sop;
use App\Models\Storefront;
use App\Models\User;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HRM (not payroll): Dashboard, Attendance check-in/out/break/leaves/
 * report/export, Departments/SOPs/Shifts, HR Settings/Holidays.
 * Props and field names are exactly what resources/js/Pages/Hrm/*.jsx
 * sends and reads. Admin (own shop + view-as), seller owner, staff by
 * tick, cross-shop isolation.
 */
class HrmCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-21 10:00'); // Monday, Dhaka
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $dhaka): void
    {
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', $dhaka, 'Asia/Dhaka'));
    }

    /** @return array{Business, User} */
    private function shop(string $ownerRole = 'admin'): array
    {
        $biz = Business::create(['name' => 'HR Shop '.uniqid(), 'public_id' => 'hr-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::create(['business_id' => $biz->id, 'subdomain' => 'hr-'.uniqid(), 'status' => 'published']);
        $owner = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true, 'role' => $ownerRole, 'name' => 'Owner']);

        return [$biz, $owner];
    }

    private function staff(Business $biz, string $name, array $hrm = [], array $extra = []): User
    {
        $role = Role::create([
            'business_id' => $biz->id, 'name' => 'Role '.uniqid(),
            'permissions' => [
                'dashboard' => ['view' => true, 'edit' => false, 'delete' => false, 'export' => false],
                'hrm' => array_merge(['view' => false, 'edit' => false, 'delete' => false, 'export' => false], $hrm),
            ],
        ]);

        return User::factory()->create(array_merge([
            'business_id' => $biz->id, 'role' => 'staff', 'role_id' => $role->id,
            'name' => $name, 'staff_active' => true,
        ], $extra));
    }

    private function fullStaff(Business $biz, string $name, array $extra = []): User
    {
        return $this->staff($biz, $name, ['view' => true, 'edit' => true, 'delete' => true, 'export' => true], $extra);
    }

    // ---------------------------------------------------------- pages

    public function test_seller_pages_open_empty_with_the_exact_props_the_design_reads(): void
    {
        [$biz, $owner] = $this->shop();

        $this->actingAs($owner)->get('/hrm')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Hrm/Dashboard')
                ->where('stats', ['total' => 0, 'present' => 0, 'leave' => 0, 'late' => 0])
                ->where('today', [])->where('pending_leaves', [])->where('can_manage', true));

        // shifts must be an ARRAY on every tab: Attendance.jsx renders
        // shifts.length in the tab bar, so null crashed the whole page.
        foreach (['/hrm/attendance', '/hrm/attendance?tab=today', '/hrm/attendance?tab=report', '/hrm/attendance?tab=shifts', '/hrm/attendance?tab=bogus'] as $url) {
            $this->actingAs($owner)->get($url)->assertOk()
                ->assertInertia(fn ($p) => $p->component('Hrm/Attendance')
                    ->where('shifts', [])->where('today', [])->where('my_leaves', [])
                    ->where('pending_leaves', [])->where('my_record', null)
                    ->where('can_checkin', false)->where('can_manage', true)
                    ->has('staff_options'));
        }
        $this->actingAs($owner)->get('/hrm/attendance?tab=bogus')
            ->assertInertia(fn ($p) => $p->where('tab', 'today'));
        // A garbage / impossible month is not a 500.
        $this->actingAs($owner)->get('/hrm/attendance?tab=report&month=garbage')->assertOk()
            ->assertInertia(fn ($p) => $p->where('report.month', '2026-12'));
        $this->actingAs($owner)->get('/hrm/attendance?tab=report&month=2026-13')->assertOk()
            ->assertInertia(fn ($p) => $p->where('report.month', '2026-12'));
        $this->actingAs($owner)->get('/hrm/attendance/export?month=nope')->assertOk();

        $this->actingAs($owner)->get('/hrm/departments')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Hrm/Departments')
                ->where('departments', [])->where('sops', [])->where('can_manage', true)->has('staff_options'));
        $this->actingAs($owner)->get('/hrm/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Hrm/Settings')
                ->where('settings.late_grace', 15)->where('settings.max_break', 60)
                ->where('settings.weekly_off', 'Friday')->where('settings.require_checkin', false)
                ->where('settings.auto_checkout', true)->where('settings.payroll_enabled', false)
                ->where('holidays', [])->where('can_manage', true));
    }

    public function test_dashboard_rows_carry_salary_and_joining_for_managers_only(): void
    {
        [$biz, $owner] = $this->shop();
        $this->staff($biz, 'Amina', ['view' => true], ['monthly_salary' => 25000]);
        $viewer = $this->staff($biz, 'Zahid', ['view' => true]);

        $this->actingAs($owner)->get('/hrm')->assertOk()
            ->assertInertia(fn ($p) => $p->where('stats.total', 2)
                ->where('today.0.name', 'Amina')
                ->where('today.0.salary', fn ($v) => (float) $v === 25000.0)
                ->has('today.0.joining_date')->has('today.0.phone')->has('today.0.photo')
                ->where('today.0.status_key', 'absent')->where('today.0.shift', null));
        // A view-only staffer never receives anyone's salary.
        $this->actingAs($viewer)->get('/hrm')->assertOk()
            ->assertInertia(fn ($p) => $p->where('can_manage', false)->where('today.0.salary', null));
    }

    // ---------------------------------------------------------- admin

    public function test_platform_admin_own_shop_everything_works_and_checkin_is_not_a_crash(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        foreach (['/hrm', '/hrm/attendance', '/hrm/attendance?tab=report', '/hrm/attendance?tab=shifts', '/hrm/departments', '/hrm/settings'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
        $biz = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();

        // Admin logins are not counted in attendance (the design's own
        // words): no button, and a direct POST is an honest error,
        // never a business_id=0 crash.
        $this->actingAs($admin)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('can_checkin', false)->where('can_manage', true));
        $this->actingAs($admin)->post('/hrm/attendance/check-in')->assertSessionHas('error');
        $this->assertSame(0, AttendanceRecord::count());

        $this->actingAs($admin)->post('/hrm/departments', ['name' => 'Admin Team', 'head_user_id' => '', 'member_ids' => []])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post('/hrm/shifts', ['name' => 'Day', 'start_time' => '09:00', 'end_time' => '18:00'])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post('/hrm/holidays', ['date' => '2026-12-16', 'name' => 'Victory Day'])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post('/hrm/settings', [
            'late_grace' => '10', 'max_break' => '30', 'weekly_off' => 'Friday',
            'require_checkin' => false, 'auto_checkout' => true, 'payroll_enabled' => false,
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('departments', ['business_id' => $biz->id, 'name' => 'Admin Team']);
        $this->assertDatabaseHas('shifts', ['business_id' => $biz->id, 'name' => 'Day']);
        $this->assertDatabaseHas('holidays', ['business_id' => $biz->id, 'name' => 'Victory Day']);
        $this->actingAs($admin)->get('/hrm/settings')
            ->assertInertia(fn ($p) => $p->where('settings.late_grace', 10)->where('settings.max_break', 30)->has('holidays', 1));
        $this->actingAs($admin)->get('/hrm/attendance/export?month=2026-12')->assertOk();
    }

    public function test_platform_admin_view_as_has_full_power_and_points_untouched(): void
    {
        [$biz, $owner] = $this->shop();
        $worker = $this->staff($biz, 'Rahim');
        $admin = User::factory()->platformAdmin()->create();
        $session = [
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_ADMIN => $admin->id,
            ShopContext::SESSION_STARTED => now()->timestamp,
        ];

        foreach (['/hrm', '/hrm/attendance', '/hrm/departments', '/hrm/settings'] as $url) {
            $this->actingAs($admin)->withSession($session)->get($url)->assertOk();
        }
        $this->actingAs($admin)->withSession($session)
            ->post('/hrm/departments', ['name' => 'Packing', 'head_user_id' => (string) $worker->id, 'member_ids' => [$worker->id]])
            ->assertSessionHas('success');
        $leave = LeaveRequest::create(['business_id' => $biz->id, 'user_id' => $worker->id,
            'from_date' => '2026-12-23', 'to_date' => '2026-12-23', 'reason' => 'Family', 'status' => 'pending']);
        $this->actingAs($admin)->withSession($session)
            ->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'approved'])->assertSessionHas('success');

        $this->assertDatabaseHas('departments', ['business_id' => $biz->id, 'name' => 'Packing', 'head_user_id' => $worker->id]);
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame(500, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }

    public function test_owner_marked_is_owner_without_admin_role_string_can_still_manage(): void
    {
        [$biz, $owner] = $this->shop(ownerRole: 'staff');
        $this->actingAs($owner)->get('/hrm')->assertOk()
            ->assertInertia(fn ($p) => $p->where('can_manage', true));
        $this->actingAs($owner)->post('/hrm/departments', ['name' => 'Team', 'member_ids' => []])
            ->assertSessionHas('success');
        $this->actingAs($owner)->get('/hrm/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->where('can_manage', true));
    }

    // ---------------------------------------------------------- attendance

    public function test_checkin_break_checkout_persist_with_real_minutes(): void
    {
        [$biz, $owner] = $this->shop();
        $s = $this->staff($biz, 'Karim'); // no HRM tick: self-service only

        $this->at('2026-12-21 09:00');
        $this->actingAs($s)->post('/hrm/attendance/check-out')->assertSessionHas('error');
        $this->actingAs($s)->post('/hrm/attendance/break')->assertSessionHas('error');
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('error');
        $this->assertSame(1, AttendanceRecord::where('user_id', $s->id)->count());

        $this->at('2026-12-21 13:00');
        $this->actingAs($s)->post('/hrm/attendance/break')->assertSessionHas('success');
        $this->actingAs($s)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('my_record.on_break', true)->where('my_record.check_in', '09:00 AM'));
        // 90-minute break, max_break 60: counted break is capped at 60.
        $this->at('2026-12-21 14:30');
        $this->actingAs($s)->post('/hrm/attendance/break')->assertSessionHas('success');

        $this->at('2026-12-21 17:00');
        $this->actingAs($s)->post('/hrm/attendance/check-out')->assertSessionHas('success');
        $this->actingAs($s)->post('/hrm/attendance/check-out')->assertSessionHas('error');
        $this->actingAs($s)->post('/hrm/attendance/break')->assertSessionHas('error');

        $r = AttendanceRecord::where('user_id', $s->id)->firstOrFail();
        $this->assertSame('present', $r->status);
        $this->assertSame(60, (int) $r->break_minutes);
        $this->assertSame(420, $r->workMinutes()); // 8h - 60m
        $this->actingAs($s)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('my_record.check_out', '05:00 PM')
                ->where('my_record.break_minutes', 60)->where('my_record.work_minutes', 420)
                ->where('today.0.status_key', 'present'));
        $this->actingAs($owner)->get('/hrm')
            ->assertInertia(fn ($p) => $p->where('stats.present', 1)->where('stats.total', 1));
    }

    public function test_evening_checkin_without_shift_is_never_auto_closed_in_the_past(): void
    {
        [$biz] = $this->shop();
        $s = $this->staff($biz, 'Evening Worker');
        $late = $this->staff($biz, 'After Shift Worker');
        $shift = Shift::create(['business_id' => $biz->id, 'name' => 'Day', 'start_time' => '09:00', 'end_time' => '18:00']);
        $late->shifts()->attach($shift->id);

        // The simulation bug: no shift (18:00 fallback) or a check-in
        // after shift end was auto-closed at 18:00, BEFORE the check-in.
        $this->at('2026-12-21 19:30');
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->actingAs($late)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->at('2026-12-21 20:00');
        $this->actingAs($s)->get('/hrm/attendance')->assertOk()
            ->assertInertia(fn ($p) => $p->where('my_record.check_out', null)->where('my_record.status', 'present'));
        $this->assertNull(AttendanceRecord::where('user_id', $late->id)->value('check_out_at'));
        $this->actingAs($s)->post('/hrm/attendance/check-out')->assertSessionHas('success');
        $this->assertSame(30, AttendanceRecord::where('user_id', $s->id)->firstOrFail()->workMinutes());
    }

    public function test_grace_late_and_auto_checkout_against_the_own_shift(): void
    {
        [$biz, $owner] = $this->shop();
        $shift = Shift::create(['business_id' => $biz->id, 'name' => 'Day', 'start_time' => '09:00', 'end_time' => '18:00']);
        $a = $this->staff($biz, 'A Grace');
        $b = $this->staff($biz, 'B Late');
        $a->shifts()->attach($shift->id);
        $b->shifts()->attach($shift->id);

        $this->at('2026-12-21 09:10'); // within 15m grace
        $this->actingAs($a)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->at('2026-12-21 09:40');
        $this->actingAs($b)->post('/hrm/attendance/check-in')->assertSessionHas('success');

        $this->actingAs($owner)->get('/hrm')->assertInertia(fn ($p) => $p
            ->where('today.0.status_key', 'grace')->where('today.0.late_minutes', 10)->where('today.0.shift', 'Day')
            ->where('today.1.status_key', 'late')->where('today.1.late_minutes', 40)
            ->where('stats.present', 2)->where('stats.late', 1));

        // Auto check-out 10 minutes after shift end, closed AT the end.
        $this->at('2026-12-21 18:11');
        $this->actingAs($owner)->get('/hrm/attendance')->assertOk();
        $r = AttendanceRecord::where('user_id', $a->id)->firstOrFail();
        $this->assertTrue((bool) $r->auto_closed);
        $this->assertSame('18:00', $r->check_out_at->format('H:i'));
    }

    public function test_night_shift_stays_open_and_checks_out_after_midnight(): void
    {
        [$biz] = $this->shop();
        $shift = Shift::create(['business_id' => $biz->id, 'name' => 'Night Shift', 'start_time' => '22:00', 'end_time' => '06:00']);
        $s = $this->staff($biz, 'Night Worker');
        $s->shifts()->attach($shift->id);

        $this->at('2026-12-21 22:05');
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->at('2026-12-21 23:30');
        $this->actingAs($s)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('my_record.check_out', null));
        $this->at('2026-12-22 05:30');
        $this->actingAs($s)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('my_record.check_in', '10:05 PM')->where('my_record.check_out', null));
        $this->actingAs($s)->post('/hrm/attendance/check-out')->assertSessionHas('success');
        $this->assertSame(445, AttendanceRecord::where('user_id', $s->id)->firstOrFail()->workMinutes());
    }

    public function test_require_checkin_gate_holds_staff_but_never_admins(): void
    {
        [$biz, $owner] = $this->shop();
        $s = $this->staff($biz, 'Gated');
        $this->actingAs($owner)->post('/hrm/settings', [
            'late_grace' => 15, 'max_break' => 60, 'weekly_off' => 'Friday',
            'require_checkin' => true, 'auto_checkout' => true, 'payroll_enabled' => false,
        ])->assertSessionHas('success');

        $this->actingAs($s)->get('/dashboard')->assertRedirect('/hrm/attendance');
        $this->actingAs($owner)->get('/dashboard')->assertOk();
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('success');
        $this->actingAs($s)->get('/dashboard')->assertOk();
    }

    // ---------------------------------------------------------- leaves

    public function test_leave_apply_approve_reject_and_the_guards(): void
    {
        [$biz, $owner] = $this->shop();
        $s = $this->staff($biz, 'Leave Worker');
        $mgr = $this->fullStaff($biz, 'Manager Tick');

        $this->actingAs($s)->post('/hrm/leaves', ['from_date' => '2026-12-24', 'to_date' => '2026-12-23', 'reason' => 'x'])
            ->assertSessionHasErrors('to_date');
        $this->actingAs($s)->post('/hrm/leaves', ['from_date' => '2026-12-23', 'to_date' => '2026-12-24', 'reason' => 'Family work'])
            ->assertSessionHas('success');
        $leave = LeaveRequest::where('user_id', $s->id)->firstOrFail();
        $this->actingAs($s)->get('/hrm/attendance')
            ->assertInertia(fn ($p) => $p->where('my_leaves.0.days', 2)->where('my_leaves.0.status', 'pending')
                ->where('pending_leaves.0.name', 'Leave Worker')->where('pending_leaves.0.reason', 'Family work'));

        // Plain staff cannot decide (gate); owner approves; days materialise.
        $this->actingAs($s)->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'approved'])->assertForbidden();
        $this->actingAs($owner)->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'maybe'])->assertSessionHasErrors('decision');
        $this->actingAs($owner)->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'approved'])->assertSessionHas('success');
        $this->assertSame(2, AttendanceRecord::where('user_id', $s->id)->where('status', 'leave')->count());
        $this->actingAs($owner)->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'rejected'])->assertSessionHas('error');
        $this->assertSame('approved', $leave->fresh()->status);

        // Nobody decides their own leave, even with the edit tick.
        $this->actingAs($mgr)->post('/hrm/leaves', ['from_date' => '2026-12-28', 'to_date' => '2026-12-28', 'reason' => ''])
            ->assertSessionHas('success');
        $own = LeaveRequest::where('user_id', $mgr->id)->firstOrFail();
        $this->actingAs($mgr)->post("/hrm/leaves/{$own->id}/decide", ['decision' => 'approved'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/hrm/leaves/{$own->id}/decide", ['decision' => 'rejected'])->assertSessionHas('success');
        $this->assertSame('rejected', $own->fresh()->status);
        $this->assertSame(0, AttendanceRecord::where('user_id', $mgr->id)->count());

        // Approved leave today: no check-in, shown as leave.
        LeaveRequest::create(['business_id' => $biz->id, 'user_id' => $s->id, 'from_date' => '2026-12-21',
            'to_date' => '2026-12-21', 'status' => 'approved']);
        $this->actingAs($s)->post('/hrm/attendance/check-in')->assertSessionHas('error');
        $this->actingAs($owner)->get('/hrm')
            ->assertInertia(fn ($p) => $p->where('stats.leave', 1));
    }

    // ---------------------------------------------------------- report / export

    public function test_month_report_counts_late_as_came_in_and_csv_matches(): void
    {
        [$biz, $owner] = $this->shop();
        $s = $this->staff($biz, 'Report Worker');
        Holiday::create(['business_id' => $biz->id, 'date' => '2026-12-16', 'name' => 'Victory Day']);
        foreach ([['2026-12-01', 'present', '09:00', '17:00'], ['2026-12-02', 'late', '10:00', '18:00']] as [$d, $st, $in, $out]) {
            AttendanceRecord::create(['business_id' => $biz->id, 'user_id' => $s->id, 'date' => $d, 'status' => $st,
                'check_in_at' => "$d $in:00", 'check_out_at' => "$d $out:00", 'late_minutes' => $st === 'late' ? 60 : 0]);
        }
        AttendanceRecord::create(['business_id' => $biz->id, 'user_id' => $s->id, 'date' => '2026-12-03', 'status' => 'leave']);

        // Dec 2026: 31 days - 4 Fridays - 1 holiday = 26 working days.
        $this->actingAs($owner)->get('/hrm/attendance?tab=report&month=2026-12')->assertOk()
            ->assertInertia(fn ($p) => $p->where('report.working_days', 26)
                ->where('report.rows.0.name', 'Report Worker')->where('report.rows.0.present', 2)
                ->where('report.rows.0.late', 1)->where('report.rows.0.leave', 1)
                ->where('report.rows.0.hours', fn ($v) => (float) $v === 16.0)
                ->has('report.rows.0.absent'));

        $csv = $this->actingAs($owner)->get('/hrm/attendance/export?month=2026-12')->assertOk();
        $this->assertStringContainsString('attachment; filename=attendance-2026-12.csv', $csv->headers->get('content-disposition'));
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Name,Present,Late,Leave,Absent', $body);
        $this->assertStringContainsString('"Report Worker",2,1,1,', $body);
    }

    // ---------------------------------------------------------- departments / SOPs

    public function test_department_and_sop_full_crud_with_member_moves(): void
    {
        [$biz, $owner] = $this->shop();
        $a = $this->staff($biz, 'A Worker');
        $b = $this->staff($biz, 'B Worker');

        $this->actingAs($owner)->post('/hrm/departments', ['name' => '', 'member_ids' => []])->assertSessionHasErrors('name');
        $this->actingAs($owner)->post('/hrm/departments', ['name' => 'Delivery Team', 'head_user_id' => (string) $a->id, 'member_ids' => [$a->id, $b->id]])
            ->assertSessionHas('success');
        $dept = Department::where('business_id', $biz->id)->firstOrFail();
        $this->actingAs($owner)->get('/hrm/departments')
            ->assertInertia(fn ($p) => $p->where('departments.0.name', 'Delivery Team')
                ->where('departments.0.head.name', 'A Worker')->has('departments.0.members', 2));

        // Delete blocked while staffed; moving a member out is one-home.
        $this->actingAs($owner)->delete("/hrm/departments/{$dept->id}")->assertSessionHas('error');
        $this->actingAs($owner)->post('/hrm/departments', ['name' => 'Call Team', 'head_user_id' => '', 'member_ids' => [$b->id]])
            ->assertSessionHas('success');
        $this->assertSame(1, $dept->members()->count());

        $this->actingAs($owner)->patch("/hrm/departments/{$dept->id}", ['name' => 'Packing', 'head_user_id' => '', 'member_ids' => []])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('departments', ['id' => $dept->id, 'name' => 'Packing', 'head_user_id' => null]);

        $this->actingAs($owner)->post('/hrm/sops', ['title' => 'Refund rules', 'department_id' => (string) $dept->id,
            'steps_text' => "Check order\n\n Call customer \nPay back"])->assertSessionHas('success');
        $sop = Sop::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame(['Check order', 'Call customer', 'Pay back'], $sop->steps);
        $this->actingAs($owner)->get('/hrm/departments')
            ->assertInertia(fn ($p) => $p->where('sops.0.department_name', 'Packing')->where('sops.0.steps', ['Check order', 'Call customer', 'Pay back']));
        $this->actingAs($owner)->patch("/hrm/sops/{$sop->id}", ['title' => 'Refund v2', 'department_id' => '', 'steps_text' => 'Only step'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('sops', ['id' => $sop->id, 'title' => 'Refund v2', 'department_id' => null]);
        $this->actingAs($owner)->post('/hrm/sops', ['title' => 'X', 'steps_text' => ''])->assertSessionHasErrors('steps_text');
        $this->actingAs($owner)->delete("/hrm/sops/{$sop->id}")->assertSessionHas('success');
        $this->actingAs($owner)->delete("/hrm/departments/{$dept->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('sops', ['id' => $sop->id]);
        $this->assertDatabaseMissing('departments', ['id' => $dept->id]);
    }

    // ---------------------------------------------------------- shifts

    public function test_shift_full_crud_assign_move_and_delete_guard(): void
    {
        [$biz, $owner] = $this->shop();
        $a = $this->staff($biz, 'Shift Worker');

        $this->actingAs($owner)->post('/hrm/shifts', ['name' => 'Bad', 'start_time' => '25:00', 'end_time' => '18:00'])
            ->assertSessionHasErrors('start_time');
        $this->actingAs($owner)->post('/hrm/shifts', ['name' => 'Morning', 'start_time' => '09:00', 'end_time' => '18:00'])
            ->assertSessionHas('success');
        $this->actingAs($owner)->post('/hrm/shifts', ['name' => 'Night Shift', 'start_time' => '22:00', 'end_time' => '06:00'])
            ->assertSessionHas('success');
        [$morning, $night] = Shift::where('business_id', $biz->id)->orderBy('id')->get();

        $this->actingAs($owner)->post("/hrm/shifts/{$morning->id}/assign", ['member_ids' => [$a->id]])->assertSessionHas('success');
        $this->actingAs($owner)->delete("/hrm/shifts/{$morning->id}")->assertSessionHas('error');
        // One shift only: assigning to Night moves them out of Morning.
        $this->actingAs($owner)->post("/hrm/shifts/{$night->id}/assign", ['member_ids' => [$a->id]])->assertSessionHas('success');
        $this->assertSame(0, $morning->members()->count());
        $this->actingAs($owner)->get('/hrm/attendance?tab=shifts')
            ->assertInertia(fn ($p) => $p->has('shifts', 2));
        // The tab count on Today is the real count too.
        $this->actingAs($owner)->get('/hrm/attendance')->assertInertia(fn ($p) => $p->has('shifts', 2));

        $this->actingAs($owner)->patch("/hrm/shifts/{$morning->id}", ['name' => 'Day', 'start_time' => '10:00', 'end_time' => '19:00'])
            ->assertSessionHas('success');
        $this->assertSame('Day', $morning->fresh()->name);
        $this->actingAs($owner)->post("/hrm/shifts/{$night->id}/assign", ['member_ids' => []])->assertSessionHas('success');
        $this->actingAs($owner)->delete("/hrm/shifts/{$night->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('shifts', ['id' => $night->id]);
    }

    // ---------------------------------------------------------- settings / holidays

    public function test_settings_save_readback_exactly_and_holidays_crud(): void
    {
        [$biz, $owner] = $this->shop();
        $mgr = $this->fullStaff($biz, 'Tick Manager');

        // Exactly the JSX payload: numbers may arrive as strings.
        $this->actingAs($owner)->post('/hrm/settings', [
            'late_grace' => '20', 'max_break' => '45', 'weekly_off' => 'Saturday',
            'require_checkin' => false, 'auto_checkout' => false, 'payroll_enabled' => true,
        ])->assertSessionHas('success');
        $this->actingAs($owner)->get('/hrm/settings')
            ->assertInertia(fn ($p) => $p->where('settings', [
                'late_grace' => 20, 'max_break' => 45, 'weekly_off' => 'Saturday',
                'require_checkin' => false, 'auto_checkout' => false, 'payroll_enabled' => true,
            ]));
        $this->actingAs($owner)->post('/hrm/settings', [
            'late_grace' => 999, 'max_break' => 45, 'weekly_off' => 'Funday',
            'require_checkin' => false, 'auto_checkout' => false, 'payroll_enabled' => true,
        ])->assertSessionHasErrors(['late_grace', 'weekly_off']);

        // HR Settings is admin-only in the design, even with HRM ticks.
        $this->actingAs($mgr)->get('/hrm/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->where('can_manage', false));
        $this->actingAs($mgr)->post('/hrm/settings', [
            'late_grace' => 1, 'max_break' => 1, 'weekly_off' => 'Friday',
            'require_checkin' => false, 'auto_checkout' => true, 'payroll_enabled' => false,
        ])->assertSessionHas('error');
        $this->actingAs($owner)->get('/hrm/settings')->assertInertia(fn ($p) => $p->where('settings.late_grace', 20));

        $this->actingAs($owner)->post('/hrm/holidays', ['date' => '2026-12-16', 'name' => 'Victory Day'])->assertSessionHas('success');
        $this->actingAs($owner)->post('/hrm/holidays', ['date' => '2026-12-16', 'name' => 'Again'])->assertSessionHasErrors('date');
        $h = Holiday::where('business_id', $biz->id)->firstOrFail();
        $this->actingAs($owner)->get('/hrm/settings')
            ->assertInertia(fn ($p) => $p->where('holidays.0.date', '2026-12-16')->where('holidays.0.name', 'Victory Day'));
        $this->actingAs($owner)->delete("/hrm/holidays/{$h->id}")->assertSessionHas('success');
        $this->assertDatabaseMissing('holidays', ['id' => $h->id]);
    }

    // ---------------------------------------------------------- permissions / isolation

    public function test_staff_by_permission_tick(): void
    {
        [$biz, $owner] = $this->shop();
        $none = $this->staff($biz, 'No Tick');
        $viewer = $this->staff($biz, 'View Tick', ['view' => true]);
        $mgr = $this->fullStaff($biz, 'Edit Tick');

        // No tick: own attendance only.
        $this->actingAs($none)->get('/hrm/attendance')->assertOk();
        $this->actingAs($none)->get('/hrm')->assertForbidden();
        $this->actingAs($none)->get('/hrm/departments')->assertForbidden();
        $this->actingAs($none)->get('/hrm/settings')->assertForbidden();

        // View tick: reads, buttons hidden (can_manage false), writes refused.
        foreach (['/hrm', '/hrm/departments', '/hrm/settings'] as $url) {
            $this->actingAs($viewer)->get($url)->assertOk()
                ->assertInertia(fn ($p) => $p->where('can_manage', false));
        }
        $this->actingAs($viewer)->post('/hrm/departments', ['name' => 'Nope', 'member_ids' => []])->assertForbidden();
        $this->actingAs($viewer)->get('/hrm/attendance/export?month=2026-12')->assertForbidden();

        // Edit+delete+export ticks: the buttons show AND work.
        $this->actingAs($mgr)->get('/hrm/departments')->assertOk()
            ->assertInertia(fn ($p) => $p->where('can_manage', true));
        $this->actingAs($mgr)->post('/hrm/departments', ['name' => 'Tick Team', 'member_ids' => []])->assertSessionHas('success');
        $dept = Department::where('name', 'Tick Team')->firstOrFail();
        $this->actingAs($mgr)->post('/hrm/shifts', ['name' => 'Tick Shift', 'start_time' => '09:00', 'end_time' => '17:00'])->assertSessionHas('success');
        $this->actingAs($mgr)->get('/hrm/attendance/export?month=2026-12')->assertOk();
        $this->actingAs($mgr)->delete("/hrm/departments/{$dept->id}")->assertSessionHas('success');
    }

    public function test_cross_shop_isolation_everywhere(): void
    {
        [$biz, $owner] = $this->shop();
        [$other, $otherOwner] = $this->shop();
        $foreign = $this->staff($other, 'Foreign Worker');
        $dept = Department::create(['business_id' => $other->id, 'name' => 'Foreign Dept']);
        $sop = Sop::create(['business_id' => $other->id, 'title' => 'Foreign SOP', 'steps' => ['a']]);
        $shift = Shift::create(['business_id' => $other->id, 'name' => 'Foreign Shift', 'start_time' => '09:00', 'end_time' => '18:00']);
        $hol = Holiday::create(['business_id' => $other->id, 'date' => '2026-12-16', 'name' => 'Foreign Day']);
        $leave = LeaveRequest::create(['business_id' => $other->id, 'user_id' => $foreign->id,
            'from_date' => '2026-12-23', 'to_date' => '2026-12-23', 'status' => 'pending']);

        $this->actingAs($owner)->get('/hrm/departments')
            ->assertInertia(fn ($p) => $p->where('departments', [])->where('sops', []));
        $this->actingAs($owner)->get('/hrm')->assertInertia(fn ($p) => $p->where('today', [])->where('pending_leaves', []));

        $this->actingAs($owner)->patch("/hrm/departments/{$dept->id}", ['name' => 'Stolen', 'member_ids' => []])->assertSessionHas('error');
        $this->actingAs($owner)->delete("/hrm/departments/{$dept->id}")->assertSessionHas('error');
        $this->actingAs($owner)->patch("/hrm/sops/{$sop->id}", ['title' => 'Stolen', 'steps_text' => 'x'])->assertSessionHas('error');
        $this->actingAs($owner)->delete("/hrm/sops/{$sop->id}")->assertSessionHas('error');
        $this->actingAs($owner)->patch("/hrm/shifts/{$shift->id}", ['name' => 'Stolen', 'start_time' => '10:00', 'end_time' => '19:00'])->assertSessionHas('error');
        $this->actingAs($owner)->post("/hrm/shifts/{$shift->id}/assign", ['member_ids' => []])->assertSessionHas('error');
        $this->actingAs($owner)->delete("/hrm/shifts/{$shift->id}")->assertSessionHas('error');
        $this->actingAs($owner)->delete("/hrm/holidays/{$hol->id}")->assertSessionHas('error');
        $this->actingAs($owner)->post("/hrm/leaves/{$leave->id}/decide", ['decision' => 'approved'])->assertSessionHas('error');
        // Foreign people/departments cannot be pulled in by id either.
        $this->actingAs($owner)->post('/hrm/departments', ['name' => 'Mine', 'member_ids' => [$foreign->id]])
            ->assertSessionHasErrors('member_ids.0');
        $this->actingAs($owner)->post('/hrm/sops', ['title' => 'Mine', 'department_id' => (string) $dept->id, 'steps_text' => 'x'])
            ->assertSessionHasErrors('department_id');

        $this->assertDatabaseHas('departments', ['id' => $dept->id, 'name' => 'Foreign Dept']);
        $this->assertDatabaseHas('sops', ['id' => $sop->id, 'title' => 'Foreign SOP']);
        $this->assertDatabaseHas('shifts', ['id' => $shift->id, 'name' => 'Foreign Shift']);
        $this->assertDatabaseHas('holidays', ['id' => $hol->id]);
        $this->assertSame('pending', $leave->fresh()->status);
    }
}
