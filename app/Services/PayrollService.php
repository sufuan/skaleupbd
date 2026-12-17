<?php

namespace App\Services;

use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Payroll engine (M13, built but DISABLED by default — the hr.{biz}.payroll_enabled
 * switch gates every route). A paid run posts exactly ONE Finance expense
 * (বেতন category) — Finance stays the money home, Payroll only calculates.
 */
class PayrollService
{
    public function __construct(
        private AttendanceService $attendance,
        private FinanceService $finance,
    ) {}

    public function enabled(int $businessId): bool
    {
        return (bool) $this->attendance->setting($businessId, 'payroll_enabled', false);
    }

    /** Build (or rebuild, while still draft) the run for a YYYY-MM month. */
    public function buildRun(int $businessId, string $month, ?User $actor = null): PayrollRun
    {
        // Money audit 7: no payroll for a future month — attendance
        // for it does not exist yet, so every figure would be fiction.
        // The current month may be built as a draft preview, but
        // markPaid() refuses it until the month has ended.
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new \RuntimeException('Invalid payroll month.');
        }
        if ($month > now('Asia/Dhaka')->format('Y-m')) {
            throw new \RuntimeException(__('Payroll cannot be generated for a future month.'));
        }

        $existing = PayrollRun::where('business_id', $businessId)->where('month', $month)->first();
        if ($existing && $existing->status === 'paid') {
            throw new \RuntimeException('এই মাসের বেতন ইতিমধ্যে দেওয়া হয়ে গেছে।');
        }

        $workingDays = count($this->attendance->workingDaysInMonth($businessId, $month));
        $staff = User::where('business_id', $businessId)
            ->where('staff_active', true)
            ->where('role', '!=', 'admin')
            ->where('monthly_salary', '>', 0)
            ->orderBy('name')
            ->get();

        return DB::transaction(function () use ($businessId, $month, $existing, $workingDays, $staff) {
            if ($existing) {
                // Re-check under the row lock: a run paid since the
                // read above must not have its items rebuilt away.
                $existing = PayrollRun::where('id', $existing->id)->lockForUpdate()->firstOrFail();
                if ($existing->status === 'paid') {
                    throw new \RuntimeException('এই মাসের বেতন ইতিমধ্যে দেওয়া হয়ে গেছে।');
                }
            }
            $run = $existing ?? PayrollRun::create(['business_id' => $businessId, 'month' => $month, 'status' => 'draft']);
            $run->items()->delete();

            $total = 0;
            foreach ($staff as $user) {
                $absent = $this->attendance->absentDaysInMonth($businessId, (int) $user->id, $month);
                $basic = (float) $user->monthly_salary;
                $absentCut = $workingDays > 0 ? round($basic / $workingDays * $absent, 2) : 0;

                $item = PayrollItem::create([
                    'run_id' => $run->id,
                    'user_id' => $user->id,
                    'basic' => $basic,
                    'working_days' => $workingDays,
                    'absent_days' => $absent,
                    'absent_cut' => $absentCut,
                    'advance_cut' => 0,
                    'other_adjust' => 0,
                    'net' => 0,
                ]);
                $item->recomputeNet();
                $item->save();
                $total += (float) $item->net;
            }

            $run->update(['total' => round($total, 2)]);

            return $run->fresh('items');
        });
    }

    public function refreshTotal(PayrollRun $run): void
    {
        $run->update(['total' => round((float) $run->items()->sum('net'), 2)]);
    }

    /** Mark a run paid and post the single Finance expense (idempotent). */
    public function markPaid(PayrollRun $run, int $accountId, User $actor): PayrollRun
    {
        // Money audit 8: one transaction, run row locked, totals
        // recomputed from the items at pay time. Previously the
        // status check, Finance post and status update were separate
        // steps (a crash/race between them could post the expense
        // without marking paid, or pay twice), and the amount came
        // from the stored run total, which item edits could leave
        // stale.
        return DB::transaction(function () use ($run, $accountId, $actor) {
            $run = PayrollRun::where('id', $run->id)->lockForUpdate()->firstOrFail();
            if ($run->status === 'paid') {
                throw new \RuntimeException('এই মাসের বেতন ইতিমধ্যে দেওয়া হয়ে গেছে।');
            }
            // Money audit 7: only a completed month can be paid. The
            // current month's attendance is still accruing — paying it
            // now pays full salary for absences that have not happened
            // yet and the paid lock then blocks any correction.
            if ((string) $run->month >= now('Asia/Dhaka')->format('Y-m')) {
                throw new \RuntimeException(__('Salary for the current month can be paid after the month ends.'));
            }

            $total = 0.0;
            foreach ($run->items()->lockForUpdate()->get() as $item) {
                $item->recomputeNet();
                if ((float) $item->net < 0) {
                    throw new \RuntimeException(__('This payroll total is negative - fix the adjustments before paying.'));
                }
                $item->save();
                $total += (float) $item->net;
            }
            $total = round($total, 2);
            // Money floor (Hunt Y4 F8): a negative total can never be
            // paid — it posted a NEGATIVE expense into Finance.
            if ($total < 0) {
                throw new \RuntimeException(__('This payroll total is negative - fix the adjustments before paying.'));
            }
            $run->total = $total;

            $businessId = (int) $run->business_id;
            $this->finance->ensureCategories($businessId);
            $category = FinanceCategory::where('business_id', $businessId)->where('name', 'বেতন')->first();

            $key = 'payroll-run-'.$run->id;
            $txn = FinanceTransaction::where('business_id', $businessId)->where('idempotency_key', $key)->first();
            if (! $txn) {
                $txn = $this->finance->post($businessId, [
                    'account_id' => $accountId,
                    'direction' => 'out',
                    'type' => 'expense',
                    'amount' => $total,
                    'category_id' => $category?->id,
                    'note' => 'Payroll - '.$run->month,
                    'source' => 'payroll',
                    'ref_type' => 'payroll_run',
                    'ref_id' => $run->id,
                    'idempotency_key' => $key,
                ], $actor);
            }

            $run->update([
                'total' => $total,
                'status' => 'paid',
                'finance_transaction_id' => $txn->id,
                'paid_by' => $actor->id,
                'paid_at' => now('Asia/Dhaka'),
            ]);

            return $run;
        });
    }
}
