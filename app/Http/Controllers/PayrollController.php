<?php

namespace App\Http\Controllers;

use App\Models\FinanceAccount;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Payroll pages (M13). Built but DISABLED by default: every WRITE sits
 * behind the hr.{biz}.payroll_enabled switch in HR Settings. The page
 * itself always opens (owner rule: no 403/404/bounce for admin or
 * seller) - while off it is read-only, can_manage is false so the
 * design hides every build/edit/pay control, and payroll_enabled
 * tells the truth about the switch. Existing runs stay visible:
 * turning the switch off must not hide salary already paid.
 */
class PayrollController extends Controller
{
    public function __construct(private PayrollService $payroll) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function guard(Request $request): ?RedirectResponse
    {
        if (! $this->payroll->enabled($this->biz($request))) {
            return redirect('/hrm/payroll')->with('error', __('Payroll is off right now - go to HR Settings to turn it on.'));
        }

        return null;
    }

    private function canManage(Request $request): bool
    {
        $u = $request->user();

        // Owner-level, not just the legacy role string: an is_owner
        // seller whose role column is not 'admin' was locked out of
        // his own payroll. Accountant keeps the historic right; a
        // custom staff role's HRM edit tick alone still does NOT buy
        // payroll money (owner decision pending).
        return $u->is_platform_admin
            || \App\Support\RouteRegistry::isOwnerLevel($u)
            || $u->role === 'accountant';
    }

    public function index(Request $request): InertiaResponse|RedirectResponse
    {
        $biz = $this->biz($request);
        $enabled = $this->payroll->enabled($biz);
        // ?month=garbage / 2026-13 / month[]=x must not 500 or feed
        // the design a month it cannot parse - fall back to now.
        $month = $request->query('month');
        if (! is_string($month) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $month = now('Asia/Dhaka')->format('Y-m');
        }
        $run = PayrollRun::where('business_id', $biz)->where('month', $month)
            ->with('items.user.departments')->first();

        $bizRow = \App\Models\Business::whereKey($biz)->first(['id', 'name'])?->only(['id', 'name']);

        return Inertia::render('Hrm/Payroll', [
            'month' => $month,
            'payroll_enabled' => $enabled,
            // The design reads page.props.workspace/business for the
            // payslip shop name and falls back to a DEMO name - the
            // shared prop is auth.business, so alias the real shop.
            'business' => $bizRow,
            'workspace' => $bizRow,
            'run' => $run ? [
                'id' => $run->id,
                'month' => $run->month,
                'status' => $run->status,
                'total' => (float) $run->total,
                'items' => $run->items->map(fn (PayrollItem $i) => [
                    'id' => $i->id,
                    'user_id' => $i->user_id,
                    'name' => $i->user?->name,
                    'department' => $i->user?->departments->first()?->name,
                    'basic' => (float) $i->basic,
                    'working_days' => (int) $i->working_days,
                    'absent_days' => (int) $i->absent_days,
                    'absent_cut' => (float) $i->absent_cut,
                    'advance_cut' => (float) $i->advance_cut,
                    'other_adjust' => (float) $i->other_adjust,
                    'net' => (float) $i->net,
                ])->all(),
            ] : null,
            'runs' => PayrollRun::where('business_id', $biz)->orderByDesc('month')->limit(12)->get()
                ->map(fn (PayrollRun $r) => ['month' => $r->month, 'total' => (float) $r->total, 'status' => $r->status])->all(),
            'accounts' => FinanceAccount::where('business_id', $biz)->where('active', true)->orderBy('name')->get()
                ->map(fn (FinanceAccount $a) => ['id' => $a->id, 'name' => $a->name])->all(),
            'can_manage' => $enabled && $this->canManage($request),
        ]);
    }

    public function build(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! $this->canManage($request)) {
            return back()->with('error', __('You do not have permission for this action.'));
        }
        $data = $request->validate(['month' => 'required|date_format:Y-m']);
        try {
            $this->payroll->buildRun($this->biz($request), $data['month'], $request->user());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect('/hrm/payroll?month='.$data['month'])->with('success', __('This month\'s payroll has been generated.'));
    }

    public function updateItem(Request $request, PayrollItem $item): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $run = $item->run;
        // Z3-OBS3: another shop's item is a 404, not a 302 back-redirect
        // - the refusal shape every other cross-tenant route uses. The
        // caller's OWN staff without the manage right keep the friendly
        // back-with-error below (same tenant, a toast is the right UX).
        if (! $run || $run->business_id !== $this->biz($request)) {
            abort(404);
        }
        if (! $this->canManage($request)) {
            return back()->with('error', __('You do not have permission for this action.'));
        }
        if ($run->status === 'paid') {
            return back()->with('error', __('Salary has been paid - it cannot be changed anymore.'));
        }
        $data = $request->validate([
            'advance_cut' => 'nullable|numeric|min:0|max:9999999999.99',
            'other_adjust' => 'nullable|numeric|between:-9999999999.99,9999999999.99',
        ]);
        // Money floor (Hunt Y4 F8): an adjustment may never push this
        // item's net below zero - an unbounded negative other_adjust
        // once produced a negative run that was then PAID, posting a
        // negative expense into Finance. The bound depends on this
        // item's own basic and cuts, so it is checked per item here.
        // Partial edit: an ABSENT field keeps its stored value (it
        // used to be wiped to 0); a field sent empty means 0.
        $advance = array_key_exists('advance_cut', $data) ? (float) ($data['advance_cut'] ?? 0) : (float) $item->advance_cut;
        $adjust = array_key_exists('other_adjust', $data) ? (float) ($data['other_adjust'] ?? 0) : (float) $item->other_adjust;
        $net = round((float) $item->basic - (float) $item->absent_cut - $advance + $adjust, 2);
        if ($net < 0 || $net > 9999999999.99) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'other_adjust' => __('This adjustment would take the salary below zero.'),
            ]);
        }
        $item->advance_cut = $advance;
        $item->other_adjust = $adjust;
        $item->recomputeNet();
        $item->save();
        $this->payroll->refreshTotal($run);

        return back()->with('success', __('Calculation updated.'));
    }

    public function pay(Request $request, PayrollRun $run): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // Z3-OBS3: another shop's run is a 404 (see updateItem).
        if ($run->business_id !== $this->biz($request)) {
            abort(404);
        }
        if (! $this->canManage($request)) {
            return back()->with('error', __('You do not have permission for this action.'));
        }
        $data = $request->validate(['account_id' => 'required|integer']);
        $account = FinanceAccount::where('business_id', $this->biz($request))->where('active', true)->find($data['account_id']);
        if (! $account) {
            return back()->with('error', __('Account not found.'));
        }
        try {
            $this->payroll->markPaid($run, $account->id, $request->user());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Salary paid - an expense entry has been added in Finance.'));
    }

    public function void(Request $request, PayrollRun $run): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if ($run->business_id !== $this->biz($request)) {
            abort(404);
        }
        if (! $this->canManage($request)) {
            return back()->with('error', __('You do not have permission for this action.'));
        }
        try {
            $this->payroll->voidPaidRun($run, $request->user());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Salary payment voided - a reversal entry has been posted in Finance and the run is back in draft.'));
    }
}
