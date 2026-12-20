<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Department;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\FinanceService;
use App\Services\SettingsService;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * HRM Payroll (Task B) against the exact Payroll.jsx contract:
 * props month/run{id,month,status,total,items[]}/runs/accounts/
 * can_manage (+ business alias for the payslip), routes build /
 * items.update / pay. Money is server-calculated, one Finance
 * expense per paid run, no current/future pay, no double pay.
 * "Today" is frozen at 2026-12-20 Dhaka; 2026-11 is the payable month.
 */
class HrmPayrollTest extends TestCase
{
    use RefreshDatabase;

    private Business $biz;

    private User $owner;

    private FinanceAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'Asia/Dhaka'));
        [$this->biz, $this->owner] = $this->shop('Payroll Shop');
        $this->cash = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function shop(string $name): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        DB::table('storefronts')->insert([
            'business_id' => $biz->id, 'subdomain' => 'sf-'.$biz->id.'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner = User::factory()->owner()->create(['business_id' => $biz->id, 'monthly_salary' => 99999]);

        return [$biz, $owner];
    }

    private function enable(int $biz, bool $on = true): void
    {
        app(SettingsService::class)->set("hr.{$biz}.payroll_enabled", $on);
    }

    /** Staff member; $absent = working days of 2026-11 left without a record. */
    private function staff(int $biz, string $name, float $salary, int $absent = 0, array $extra = []): User
    {
        $u = User::factory()->create(array_merge([
            'business_id' => $biz, 'name' => $name, 'role' => 'staff',
            'monthly_salary' => $salary, 'staff_active' => true,
        ], $extra));
        $days = app(AttendanceService::class)->workingDaysInMonth($biz, '2026-11');
        foreach (array_slice($days, $absent) as $d) {
            AttendanceRecord::create(['business_id' => $biz, 'user_id' => $u->id, 'date' => $d, 'status' => 'present']);
        }

        return $u;
    }

    private function props($response): array
    {
        return $response->viewData('page')['props'];
    }

    private function navHrefs(array $props): array
    {
        $hrefs = [];
        foreach ($props['nav']['sections'] ?? [] as $sec) {
            foreach ($sec['items'] ?? [] as $item) {
                $hrefs[] = $item['href'] ?? '';
                foreach ($item['children'] ?? [] as $c) {
                    if (is_array($c)) {
                        $hrefs[] = $c['href'] ?? '';
                    }
                }
            }
        }

        return $hrefs;
    }

    private function buildNovember(User $as): PayrollRun
    {
        $this->actingAs($as)->post('/hrm/payroll/build', ['month' => '2026-11'])
            ->assertRedirect('/hrm/payroll?month=2026-11')->assertSessionHas('success');

        return PayrollRun::where('month', '2026-11')->latest('id')->firstOrFail();
    }

    public function test_off_by_default_page_opens_read_only_for_seller_and_admin_writes_refused(): void
    {
        $this->staff($this->biz->id, 'Amina', 20000);
        // A run from when it was on must not vanish when switched off.
        PayrollRun::create(['business_id' => $this->biz->id, 'month' => '2026-10', 'status' => 'paid', 'total' => 20000]);

        $p = $this->props($this->actingAs($this->owner)->get('/hrm/payroll?month=2026-10')->assertOk());
        $this->assertFalse($p['payroll_enabled']);
        $this->assertFalse($p['can_manage']); // design hides build/edit/pay
        $this->assertSame('paid', $p['run']['status']);
        $this->assertSame('Payroll Shop', $p['business']['name']); // no demo payslip name
        $this->assertNotContains('/hrm/payroll', $this->navHrefs($p)); // Settings design: menu appears when on
        $this->assertContains('/hrm', $this->navHrefs($p));
        $this->assertContains('/hrm/settings', $this->navHrefs($p));

        $this->actingAs($this->owner)->post('/hrm/payroll/build', ['month' => '2026-11'])
            ->assertRedirect('/hrm/payroll')->assertSessionHas('error');
        $this->assertSame(1, PayrollRun::count());

        $admin = User::factory()->platformAdmin()->create();
        $p = $this->props($this->actingAs($admin)->get('/hrm/payroll')->assertOk());
        $this->assertFalse($p['payroll_enabled']);
        $this->assertFalse($p['can_manage']);
        $this->assertNull($p['run']);
        $this->assertContains('/hrm', $this->navHrefs($p)); // admin has HRM directly
    }

    public function test_build_math_salary_sources_and_props_contract(): void
    {
        $this->enable($this->biz->id);
        $wd = count(app(AttendanceService::class)->workingDaysInMonth($this->biz->id, '2026-11'));
        $amina = $this->staff($this->biz->id, 'Amina', 26000, absent: 2);
        $this->staff($this->biz->id, 'Babul', 15000);
        $this->staff($this->biz->id, 'No Salary', 0);
        $this->staff($this->biz->id, 'Inactive', 30000, 0, ['staff_active' => false]);
        $dept = Department::create(['business_id' => $this->biz->id, 'name' => 'Sales']);
        $amina->departments()->attach($dept->id);
        FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Old Bank', 'type' => 'bank', 'active' => false]);

        $run = $this->buildNovember($this->owner);
        $cut = round(26000 / $wd * 2, 2);
        $this->assertSame(2, $run->items()->count()); // owner/no-salary/inactive excluded
        $item = $run->items()->where('user_id', $amina->id)->firstOrFail();
        $this->assertSame($wd, (int) $item->working_days);
        $this->assertSame(2, (int) $item->absent_days);
        $this->assertSame($cut, (float) $item->absent_cut);
        $this->assertSame(round(26000 - $cut, 2), (float) $item->net);
        $this->assertSame(round(26000 - $cut + 15000, 2), (float) $run->total);

        $p = $this->props($this->actingAs($this->owner)->get('/hrm/payroll?month=2026-11')->assertOk());
        $this->assertTrue($p['payroll_enabled']);
        $this->assertTrue($p['can_manage']);
        $this->assertSame('2026-11', $p['run']['month']);
        $row = collect($p['run']['items'])->firstWhere('name', 'Amina');
        $this->assertSame('Sales', $row['department']);
        foreach (['id', 'basic', 'working_days', 'absent_days', 'absent_cut', 'advance_cut', 'other_adjust', 'net'] as $k) {
            $this->assertArrayHasKey($k, $row);
        }
        $this->assertSame([['month' => '2026-11', 'total' => (float) $run->total, 'status' => 'draft']], $p['runs']);
        $this->assertSame(['Cash'], collect($p['accounts'])->pluck('name')->all()); // inactive hidden
        $this->assertContains('/hrm/payroll', $this->navHrefs($p));

        // Garbage month falls back, never 500.
        $this->assertSame('2026-12', $this->props($this->actingAs($this->owner)->get('/hrm/payroll?month=2026-13')->assertOk())['month']);
        $this->actingAs($this->owner)->get('/hrm/payroll?month[]=x')->assertOk();
    }

    public function test_item_edit_server_math_partial_floor_and_rebuild_keeps_adjustments(): void
    {
        $this->enable($this->biz->id);
        $amina = $this->staff($this->biz->id, 'Amina', 20000);
        $run = $this->buildNovember($this->owner);
        $item = $run->items()->sole();

        // Frontend totals are ignored; server recomputes.
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", [
            'advance_cut' => 3000, 'other_adjust' => 500, 'net' => 1, 'total' => 1, 'basic' => 1,
        ])->assertSessionHas('success');
        $this->assertSame(17500.0, (float) $item->fresh()->net);
        $this->assertSame(17500.0, (float) $run->fresh()->total);

        // Partial edit keeps the other field.
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", ['other_adjust' => 1000]);
        $this->assertSame(3000.0, (float) $item->fresh()->advance_cut);
        $this->assertSame(18000.0, (float) $item->fresh()->net);

        // Below-zero and absurd money refused, DB untouched.
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", ['advance_cut' => 99999])
            ->assertSessionHasErrors('other_adjust');
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", ['other_adjust' => 99999999999])
            ->assertSessionHasErrors('other_adjust');
        $this->assertSame(18000.0, (float) $item->fresh()->net);

        // Salary changed in Staff & Roles, "Calculate again": new basic,
        // hand-entered advance/adjustment NOT wiped.
        $amina->update(['monthly_salary' => 22000]);
        $this->buildNovember($this->owner);
        $item = $run->fresh()->items()->sole();
        $this->assertSame(22000.0, (float) $item->basic);
        $this->assertSame(3000.0, (float) $item->advance_cut);
        $this->assertSame(20000.0, (float) $item->net);
        $this->assertSame(1, PayrollRun::count());
    }

    public function test_pay_posts_exactly_one_finance_expense_and_locks_everything(): void
    {
        $this->enable($this->biz->id);
        $this->staff($this->biz->id, 'Amina', 20000);
        $this->staff($this->biz->id, 'Babul', 15000);
        $run = $this->buildNovember($this->owner);
        $item = $run->items()->first();
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", ['advance_cut' => 2000, 'other_adjust' => 0]);
        // Stale stored total must not be what Finance gets.
        $run->update(['total' => 1]);

        $this->actingAs($this->owner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $this->cash->id, 'amount' => 1])
            ->assertSessionHas('success');
        $run = $run->fresh();
        $this->assertSame('paid', $run->status);
        $this->assertSame(33000.0, (float) $run->total);
        $txn = FinanceTransaction::sole();
        $this->assertSame(33000.0, (float) $txn->amount);
        $this->assertSame(['out', 'expense', 'payroll'], [$txn->direction, $txn->type, $txn->source]);
        $this->assertSame('বেতন', $txn->category->name);
        $this->assertSame($txn->id, (int) $run->finance_transaction_id);
        $this->assertSame($this->owner->id, (int) $run->paid_by);
        $this->assertSame(-33000.0, app(FinanceService::class)->accountBalance($this->cash));

        // Double pay, rebuild, item edit: all refused, still one expense.
        $this->actingAs($this->owner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $this->cash->id])->assertSessionHas('error');
        $this->actingAs($this->owner)->post('/hrm/payroll/build', ['month' => '2026-11'])->assertSessionHas('error');
        $this->actingAs($this->owner)->patch("/hrm/payroll/items/{$item->id}", ['advance_cut' => 0, 'other_adjust' => 0])->assertSessionHas('error');
        $this->assertSame(1, FinanceTransaction::count());
        $this->assertSame(33000.0, (float) $run->fresh()->total);

        // Readback on the page.
        $p = $this->props($this->actingAs($this->owner)->get('/hrm/payroll?month=2026-11')->assertOk());
        $this->assertSame('paid', $p['run']['status']);
        $this->assertSame(33000.0, $p['run']['total']);
    }

    public function test_current_future_empty_and_zero_never_pay(): void
    {
        $this->enable($this->biz->id);
        $this->staff($this->biz->id, 'Amina', 20000);

        $this->actingAs($this->owner)->post('/hrm/payroll/build', ['month' => '2027-01'])->assertSessionHas('error');
        $this->assertSame(0, PayrollRun::count());

        // Current month: backend draft preview exists (design disables
        // the button), but paying it is refused.
        $this->actingAs($this->owner)->post('/hrm/payroll/build', ['month' => '2026-12']);
        $current = PayrollRun::where('month', '2026-12')->firstOrFail();
        $this->actingAs($this->owner)->post("/hrm/payroll/{$current->id}/pay", ['account_id' => $this->cash->id])
            ->assertSessionHas('error');
        $this->assertSame('draft', $current->fresh()->status);
        $this->assertSame(0, FinanceTransaction::count());

        // Empty shop: honest empty run, pay refused, month not locked.
        [$empty, $emptyOwner] = $this->shop('Empty Shop');
        $this->enable($empty->id);
        $acct = FinanceAccount::create(['business_id' => $empty->id, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        $this->actingAs($emptyOwner)->post('/hrm/payroll/build', ['month' => '2026-11'])->assertSessionHas('success');
        $run = PayrollRun::where('business_id', $empty->id)->sole();
        $this->assertSame(0, $run->items()->count());
        $p = $this->props($this->actingAs($emptyOwner)->get('/hrm/payroll?month=2026-11')->assertOk());
        $this->assertSame([], $p['run']['items']);
        $this->actingAs($emptyOwner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $acct->id])->assertSessionHas('error');
        $this->assertSame('draft', $run->fresh()->status);

        // Staff with NO attendance records at all = every working day
        // absent = net 0; paying 0 must not lock the month either.
        User::factory()->create(['business_id' => $empty->id, 'role' => 'staff', 'monthly_salary' => 20000, 'staff_active' => true]);
        $this->actingAs($emptyOwner)->post('/hrm/payroll/build', ['month' => '2026-11']);
        $this->assertSame(0.0, (float) $run->fresh()->total);
        $this->actingAs($emptyOwner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $acct->id])->assertSessionHas('error');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame(0, FinanceTransaction::count());
    }

    public function test_cross_shop_isolation_and_account_scope(): void
    {
        $this->enable($this->biz->id);
        $this->staff($this->biz->id, 'Amina', 20000);
        $run = $this->buildNovember($this->owner);
        $item = $run->items()->sole();

        [$other, $otherOwner] = $this->shop('Other Shop');
        $this->enable($other->id);
        $otherCash = FinanceAccount::create(['business_id' => $other->id, 'name' => 'Cash', 'type' => 'cash', 'active' => true]);
        $inactive = FinanceAccount::create(['business_id' => $this->biz->id, 'name' => 'Closed', 'type' => 'bank', 'active' => false]);

        $p = $this->props($this->actingAs($otherOwner)->get('/hrm/payroll?month=2026-11')->assertOk());
        $this->assertNull($p['run']);
        $this->assertSame([], $p['runs']);
        $this->actingAs($otherOwner)->patch("/hrm/payroll/items/{$item->id}", ['advance_cut' => 1])->assertNotFound();
        $this->actingAs($otherOwner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $otherCash->id])->assertNotFound();
        // Own run, someone else's / inactive account: refused.
        $this->actingAs($this->owner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $otherCash->id])->assertSessionHas('error');
        $this->actingAs($this->owner)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $inactive->id])->assertSessionHas('error');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame(0, FinanceTransaction::count());
    }

    public function test_staff_permissions_view_edit_and_none(): void
    {
        $this->enable($this->biz->id);
        $this->staff($this->biz->id, 'Amina', 20000);
        $run = $this->buildNovember($this->owner);
        $item = $run->items()->sole();

        $mk = function (string $name, ?array $ticks, string $role = 'staff') {
            $roleId = $ticks === null ? null : Role::create([
                'business_id' => $this->biz->id, 'name' => $name.' role', 'permissions' => ['hrm' => $ticks],
            ])->id;

            return User::factory()->create(['business_id' => $this->biz->id, 'name' => $name, 'role' => $role, 'role_id' => $roleId, 'staff_active' => true]);
        };

        // No HRM tick: gate 403, salaries never shown.
        $none = $mk('None', ['view' => false]);
        $this->actingAs($none)->get('/hrm/payroll')->assertForbidden();

        // View tick: page opens read-only, writes gated.
        $viewer = $mk('Viewer', ['view' => true]);
        $p = $this->props($this->actingAs($viewer)->get('/hrm/payroll?month=2026-11')->assertOk());
        $this->assertFalse($p['can_manage']);
        $this->actingAs($viewer)->post('/hrm/payroll/build', ['month' => '2026-11'])->assertForbidden();
        $this->actingAs($viewer)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $this->cash->id])->assertForbidden();

        // HRM edit tick alone does NOT buy payroll money (current design).
        $editor = $mk('Editor', ['view' => true, 'edit' => true]);
        $this->assertFalse($this->props($this->actingAs($editor)->get('/hrm/payroll?month=2026-11')->assertOk())['can_manage']);
        $this->actingAs($editor)->patch("/hrm/payroll/items/{$item->id}", ['advance_cut' => 1])->assertSessionHas('error');
        $this->actingAs($editor)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $this->cash->id])->assertSessionHas('error');
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame(0, FinanceTransaction::count());

        // Accountant with HRM ticks keeps the historic manage right.
        $acct = $mk('Accountant', ['view' => true, 'edit' => true], 'accountant');
        $this->assertTrue($this->props($this->actingAs($acct)->get('/hrm/payroll?month=2026-11')->assertOk())['can_manage']);
    }

    public function test_admin_own_shop_full_cycle_menu_and_no_points(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get('/hrm/payroll')->assertOk(); // creates own shop
        $own = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();
        BusinessWallet::updateOrCreate(['business_id' => $own->id], ['balance' => 100, 'first_purchase_at' => now()]);
        $this->enable($own->id);
        $this->staff($own->id, 'Admin Staff', 18000);
        $acct = FinanceAccount::firstOrCreate(
            ['business_id' => $own->id, 'name' => 'Admin Cash'],
            ['type' => 'cash', 'active' => true],
        );
        $acct->update(['active' => true]);

        $p = $this->props($this->actingAs($admin)->get('/hrm/payroll')->assertOk());
        $this->assertTrue($p['can_manage']);
        $this->assertTrue($p['auth']['payroll_enabled']);
        // The Payroll child used to NEVER appear for the platform admin.
        $this->assertContains('/hrm/payroll', $this->navHrefs($p));
        foreach (['/hrm', '/hrm/attendance', '/hrm/departments', '/hrm/settings'] as $h) {
            $this->assertContains($h, $this->navHrefs($p));
        }

        $run = $this->buildNovember($admin);
        $this->assertSame($own->id, (int) $run->business_id);
        $this->actingAs($admin)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $acct->id])->assertSessionHas('success');
        $this->assertSame('paid', $run->fresh()->status);
        $this->assertSame(18000.0, (float) FinanceTransaction::sole()->amount);
        $this->assertSame(100, (int) BusinessWallet::where('business_id', $own->id)->value('balance')); // admin points never deducted
    }

    public function test_admin_view_as_seller_full_power_on_viewed_shop_only(): void
    {
        $this->enable($this->biz->id);
        $this->staff($this->biz->id, 'Amina', 20000);
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->post(route('platform.viewAs.enter', $this->biz))->assertRedirect('/dashboard');

        $p = $this->props($this->actingAs($admin)->get('/hrm/payroll')->assertOk());
        $this->assertTrue($p['can_manage']);
        $this->assertTrue($p['auth']['payroll_enabled']); // viewed shop's switch, not admin's
        $this->assertSame('Payroll Shop', $p['business']['name']);
        $this->assertContains('/hrm/payroll', $this->navHrefs($p));

        $run = $this->buildNovember($admin);
        $this->assertSame($this->biz->id, (int) $run->business_id);
        $this->actingAs($admin)->post("/hrm/payroll/{$run->id}/pay", ['account_id' => $this->cash->id])->assertSessionHas('success');
        $this->assertSame($this->biz->id, (int) FinanceTransaction::sole()->business_id);
        $this->assertSame($admin->id, (int) $run->fresh()->paid_by);
    }

    public function test_is_owner_seller_without_admin_role_string_can_manage_and_is_not_paid_staff(): void
    {
        [$biz, $legacy] = $this->shop('Legacy Shop');
        $legacy->update(['role' => 'staff']); // is_owner stays true
        $this->enable($biz->id);
        $this->staff($biz->id, 'Worker', 12000);

        $this->assertTrue($this->props($this->actingAs($legacy)->get('/hrm/payroll')->assertOk())['can_manage']);
        $this->actingAs($legacy)->post('/hrm/payroll/build', ['month' => '2026-11'])->assertSessionHas('success');
        $run = PayrollRun::where('business_id', $biz->id)->sole();
        $this->assertSame(['Worker'], $run->items->map(fn ($i) => $i->user->name)->all());
    }
}
