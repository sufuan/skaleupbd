<?php

namespace App\Http\Controllers;

use App\Models\DailyClosing;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Services\FinanceService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class FinanceController extends Controller
{
    public function __construct(private FinanceService $fin)
    {
    }

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function txnRow(FinanceTransaction $t): array
    {
        return [
            'id' => $t->id,
            'date' => $t->txn_date->format('d M'),
            'date_full' => $t->txn_date->toDateString(),
            'note' => $t->note ?: $this->typeLabel($t),
            'type' => $t->type,
            'direction' => $t->direction,
            'amount' => (float) $t->amount,
            'account' => $t->account?->name,
            'account_id' => $t->account_id,
            'category' => $t->category?->name,
            'category_id' => $t->category_id,
            'source' => $t->source,
            'note_raw' => $t->note,
            'voided' => $t->voided_at !== null,
            'is_reversal' => $t->reversal_of !== null,
            'by' => $t->creator?->name,
        ];
    }

    private function typeLabel(FinanceTransaction $t): string
    {
        return match ($t->type) {
            'income' => __('Income'), 'expense' => __('Expense'), 'transfer' => __('Transfer'),
            'owner_in' => __('Owner deposit'), 'owner_out' => __('Owner withdrawal'),
            'advance' => __('Order advance'), 'advance_refund' => __('Advance refund'), 'courier_payout' => __('Courier payout'),
            'deposit' => __('Deposit'), 'withdrawal' => __('Withdrawal'), 'cod_received' => __('Cash received on delivery'), default => $t->type,
        };
    }

    private function accountsPayload(int $biz, bool $canSee = true): array
    {
        // Entry-only staff still need the account LIST to record an entry
        // (the dashboard used to send them none, so the entry sheet had
        // no account to pick), but never a balance: balances were leaking
        // to them on Accounts / Income-Expense / Cash Flow while the
        // dashboard correctly hid them.
        return FinanceAccount::where('business_id', $biz)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (FinanceAccount $a) => [
                'id' => $a->id, 'name' => $a->name, 'type' => $a->type,
                'opening' => $canSee ? (float) $a->opening_balance : null, 'active' => (bool) $a->active,
                'balance' => $canSee ? $this->fin->accountBalance($a) : null, 'system' => false,
            ])->all();
    }

    private function categoriesPayload(int $biz): array
    {
        return FinanceCategory::where('business_id', $biz)->orderBy('kind')->orderBy('sort')->orderBy('id')->get()
            ->map(fn (FinanceCategory $c) => ['id' => $c->id, 'name' => $c->name, 'kind' => $c->kind, 'is_system' => (bool) $c->is_system, 'system' => (bool) $c->is_system])->all();
    }

    public function dashboard(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $this->fin->ensureCategories($biz);
        $user = $request->user();
        $canSee = $this->fin->canSeeBalances($user);
        $accounts = $this->accountsPayload($biz);
        $setupDone = count($accounts) > 0;

        $period = $request->query('period', 'month');
        $today = now('Asia/Dhaka');
        [$from, $to] = match ($period) {
            'today' => [$today->copy()->startOfDay(), $today->copy()->endOfDay()],
            'week' => [$today->copy()->startOfWeek(), $today->copy()->endOfDay()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            default => [$today->copy()->startOfMonth(), $today->copy()->endOfDay()],
        };

        $props = [
            'setupDone' => $setupDone,
            'canSee' => $canSee,
            'period' => $period,
            'accounts' => $canSee ? $accounts : $this->accountsPayload($biz, false),
            'categories' => $this->categoriesPayload($biz),
            'dailyClosingOn' => (bool) $this->fin->setting($biz, 'daily_closing', false),
            'closedThrough' => $this->fin->closedThrough($biz),
        ];
        if (! $setupDone || ! $canSee) {
            $props['recent'] = FinanceTransaction::where('business_id', $biz)->with(['account', 'category', 'creator'])
                ->orderByDesc('txn_date')->orderByDesc('id')->limit(10)->get()->map(fn ($t) => $this->txnRow($t))->all();
            return Inertia::render('Finance/Dashboard', $props);
        }

        $figures = $this->fin->figures($biz, $from, $to);
        $bridge = $this->fin->bridge($biz);
        $dues = $this->fin->dues($biz);

        // Weekly payout check: delivered more than 7 days ago and still not fully settled.
        $settlements = app(\App\Services\SettlementService::class);
        $stale = Order::where('business_id', $biz)->where('status', 'Delivered')
            ->whereNotNull('courier_method_id')
            ->where('updated_at', '<', $today->copy()->subDays(7))->get()
            ->filter(fn (Order $o) => $settlements->settledNet($o) < $settlements->expectedNet($o) - 0.01);
        $staleAmount = round($stale->sum(fn (Order $o) => $settlements->expectedNet($o) - $settlements->settledNet($o)), 2);

        // Today's closing expectation for the default cash account.
        $cash = FinanceAccount::where('business_id', $biz)->where('type', 'cash')->where('active', true)->first();
        $closing = null;
        if ($cash) {
            $closing = DailyClosing::where('business_id', $biz)->where('account_id', $cash->id)
                ->whereDate('date', $today->toDateString())->first();
        }

        $props += [
            'figures' => $figures,
            'bridge' => $bridge,
            // The design prints dues and stalePayouts as plain numbers;
            // the old array shapes rendered as 0 / never showed.
            'dues' => $dues['total'],
            'duesCount' => $dues['count'],
            'totalCash' => $this->fin->totalCash($biz),
            'inventoryValue' => round((float) \App\Models\Product::where('business_id', $biz)
                ->selectRaw('SUM(stock_qty * cost) as v')->value('v'), 2),
            // M5 hook: what the shop owes its suppliers (was hidden until
            // the Purchase module existed) — one figure, from M5's tables.
            'supplierDue' => \Illuminate\Support\Facades\Schema::hasTable('purchases')
                ? app(\App\Services\PurchaseService::class)->totalDue($biz)
                : 0,
            'stalePayouts' => $stale->count(),
            'stalePayoutAmount' => $staleAmount,
            'cashAccount' => $cash ? ['id' => $cash->id, 'name' => $cash->name, 'balance' => $this->fin->accountBalance($cash)] : null,
            'closingToday' => $closing ? ['counted' => (float) $closing->counted, 'expected' => (float) $closing->expected, 'difference' => (float) $closing->difference, 'diff' => (float) $closing->difference] : null,
            'recent' => FinanceTransaction::where('business_id', $biz)->with(['account', 'category', 'creator'])
                ->orderByDesc('txn_date')->orderByDesc('id')->limit(10)->get()->map(fn ($t) => $this->txnRow($t))->all(),
        ];
        return Inertia::render('Finance/Dashboard', $props);
    }

    public function accounts(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $this->fin->ensureCategories($biz);
        $today = now('Asia/Dhaka')->toDateString();
        $canSee = $this->fin->canSeeBalances($request->user());
        $accounts = FinanceAccount::where('business_id', $biz)->orderBy('sort')->orderBy('id')->get()->map(function (FinanceAccount $a) use ($today, $canSee) {
            return [
                'id' => $a->id, 'name' => $a->name, 'type' => $a->type, 'active' => (bool) $a->active, 'system' => false,
                'balance' => $canSee ? $this->fin->accountBalance($a) : null,
                'today_in' => $canSee ? round((float) FinanceTransaction::where('account_id', $a->id)->where('direction', 'in')->whereDate('txn_date', $today)->whereNull('voided_at')->whereNull('reversal_of')->sum('amount'), 2) : null,
                'today_out' => $canSee ? round((float) FinanceTransaction::where('account_id', $a->id)->where('direction', 'out')->whereDate('txn_date', $today)->whereNull('voided_at')->whereNull('reversal_of')->sum('amount'), 2) : null,
            ];
        })->all();

        return Inertia::render('Finance/Accounts', [
            'accounts' => $accounts,
            'canSee' => $canSee,
            'categories' => $this->categoriesPayload($biz),
        ]);
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:cash,bank,mobile',
            'opening_balance' => 'nullable|numeric|min:0',
        ]);
        FinanceAccount::create([
            'business_id' => $biz, 'name' => $data['name'], 'type' => $data['type'],
            'opening_balance' => $data['opening_balance'] ?? 0,
        ]);
        return back()->with('success', __('Account added.'));
    }

    public function updateAccount(Request $request, FinanceAccount $account): RedirectResponse
    {
        abort_unless($account->business_id === $this->biz($request), 404);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:cash,bank,mobile',
            'active' => 'sometimes|boolean',
        ]);
        $account->update($data);
        return back()->with('success', __('Account updated.'));
    }

    /** The one entry sheet: income / expense / deposit / withdrawal / transfer / owner / courier payout. */
    public function storeTransaction(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'kind' => 'required|in:income,expense,deposit,withdrawal,transfer,owner_in,owner_out,courier_payout',
            'amount' => 'required|numeric|min:0.01',
            'account_id' => 'required|integer',
            'to_account_id' => 'nullable|integer',
            'category_id' => 'nullable|integer',
            'note' => 'nullable|string|max:300',
            'txn_date' => 'nullable|date',
        ]);
        $account = FinanceAccount::where('business_id', $biz)->findOrFail($data['account_id']);
        if (! $account->active) {
            return back()->with('error', __('This account is switched off - switch it on first.'));
        }
        $date = $data['txn_date'] ?? now('Asia/Dhaka')->toDateString();

        try {
            // The redesign entry sheet asks From AND To for deposit and
            // withdrawal too (cash to bank, bank to cash). The old single
            // row CREATED money on a deposit (+in on the From account,
            // destination ignored) and destroyed it on a withdrawal.
            // With a different destination they are paired moves like a
            // transfer, keeping their own type; without one (old payload)
            // the original single-row behaviour stands.
            if ($data['kind'] === 'transfer'
                || (in_array($data['kind'], ['deposit', 'withdrawal'], true)
                    && ! empty($data['to_account_id']) && (int) $data['to_account_id'] !== $account->id)) {
                $to = FinanceAccount::where('business_id', $biz)->findOrFail($data['to_account_id']);
                if ($to->id === $account->id) {
                    return back()->with('error', __('Transfer within the same account is not possible.'));
                }
                if (! $to->active) {
                    return back()->with('error', __('This account is switched off - switch it on first.'));
                }
                $this->fin->transfer($biz, $account->id, $to->id, (float) $data['amount'], $data['note'] ?? null, $request->user(), $date, $data['kind']);
            } else {
                [$type, $direction] = match ($data['kind']) {
                    'income' => ['income', 'in'], 'expense' => ['expense', 'out'],
                    'deposit' => ['deposit', 'in'], 'withdrawal' => ['withdrawal', 'out'],
                    'owner_in' => ['owner_in', 'in'], 'owner_out' => ['owner_out', 'out'],
                    'courier_payout' => ['courier_payout', 'in'],
                };
                $categoryId = null;
                if (! empty($data['category_id'])) {
                    // Never another shop's category, never the wrong kind:
                    // the raw id used to be stored unchecked.
                    $cat = FinanceCategory::where('business_id', $biz)
                        ->when(in_array($type, ['income', 'expense'], true), fn ($q) => $q->where('kind', $type))
                        ->find((int) $data['category_id']);
                    if (! $cat) {
                        return back()->with('error', __('The category is invalid.'));
                    }
                    $categoryId = in_array($type, ['income', 'expense'], true) ? $cat->id : null;
                }
                $this->fin->post($biz, [
                    'account_id' => $account->id, 'direction' => $direction, 'type' => $type,
                    'amount' => $data['amount'], 'category_id' => $categoryId,
                    'note' => $data['note'] ?? null, 'txn_date' => $date,
                ], $request->user());
            }
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        return back()->with('success', __('Transaction added.'));
    }

    public function voidTransaction(Request $request, FinanceTransaction $transaction): RedirectResponse
    {
        abort_unless($transaction->business_id === $this->biz($request), 404);
        if ($transaction->voided_at) {
            return back()->with('error', __('This is already voided.'));
        }
        if ($transaction->source && $transaction->source !== 'manual') {
            // Locked system entry (Hunt Y4 F9, payroll first): the owning
            // module is the single source of truth for this money. Voiding
            // a supplier payment here left the supplier due paid in
            // Purchase and unpaid in Finance; same for courier payouts,
            // order advances and payroll runs.
            return back()->with('error', __('This entry was created by another part of the shop (payroll, purchase, courier or an order) and is locked here - change it from there.'));
        }
        if ($transaction->reversal_of) {
            return back()->with('error', __('A reversal entry cannot be voided.'));
        }
        if ($this->fin->monthLocked($transaction->business_id, $transaction->txn_date->toDateString())) {
            return back()->with('error', __('This month is closed - it cannot be voided.'));
        }
        $this->fin->void($transaction, $request->user());
        return back()->with('success', __('Entry voided - the account is kept right with a reversal entry.'));
    }

    /** In-place edit of a single income/expense entry (amount, date, category, note). */
    public function updateTransaction(Request $request, FinanceTransaction $transaction): RedirectResponse
    {
        abort_unless($transaction->business_id === $this->biz($request), 404);
        if ($transaction->voided_at) {
            return back()->with('error', __('A voided entry cannot be changed.'));
        }
        if ($transaction->reversal_of !== null) {
            return back()->with('error', __('A reversal entry cannot be changed.'));
        }
        if ($transaction->transfer_pair_id !== null) {
            return back()->with('error', __('A transfer entry cannot be changed directly.'));
        }
        if ($transaction->source && $transaction->source !== 'manual') {
            // Locked system entry (Hunt Y4 F9): editing a supplier
            // payment / payroll amount here made Finance and the owning
            // module disagree silently.
            return back()->with('error', __('This entry was created by another part of the shop (payroll, purchase, courier or an order) and is locked here - change it from there.'));
        }
        if (! in_array($transaction->type, ['income', 'expense'], true)) {
            return back()->with('error', __('This type of entry cannot be changed here.'));
        }
        // The design's edit form seeds txn_date from the DISPLAY date
        // ('20 Dec'), not date_full, and that fails the date rule - an
        // untouched edit could never save. Anchor it on the entry's own
        // year before validating, so the day stays the same day.
        if (is_string($request->input('txn_date')) && ! preg_match('/^\d{4}-\d{2}-\d{2}/', $request->input('txn_date'))) {
            try {
                $request->merge(['txn_date' => Carbon::parse($request->input('txn_date') . ' ' . $transaction->txn_date->year)->toDateString()]);
            } catch (\Throwable) {
                // leave it - validation below refuses it plainly
            }
        }
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'txn_date' => 'required|date',
            'category_id' => 'nullable|integer',
            'note' => 'nullable|string|max:300',
        ]);
        $data['txn_date'] = Carbon::parse($data['txn_date'])->toDateString();
        if ($this->fin->monthLocked($transaction->business_id, $transaction->txn_date->toDateString())
            || $this->fin->monthLocked($transaction->business_id, $data['txn_date'])) {
            return back()->with('error', __('This month is closed - it cannot be changed.'));
        }
        $categoryId = null;
        if (! empty($data['category_id'])) {
            $cat = FinanceCategory::where('business_id', $transaction->business_id)
                ->where('kind', $transaction->type)->find((int) $data['category_id']);
            if (! $cat) {
                return back()->with('error', __('The category is invalid.'));
            }
            $categoryId = $cat->id;
        }
        $transaction->update([
            'amount' => $data['amount'],
            'txn_date' => $data['txn_date'],
            'category_id' => $categoryId,
            'note' => $data['note'] ?? null,
        ]);

        return back()->with('success', __('Entry changed.'));
    }

    public function incomeExpense(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $this->fin->ensureCategories($biz);
        $tab = $request->query('tab', 'overview');
        $catFilter = $request->query('category');
        $today = now('Asia/Dhaka');
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->toDateString();

        // whereDate, not whereBetween on the raw column: txn_date can carry
        // a time part in storage, and a plain string between then drops the
        // month's boundary days (the "No entries this month" bug).
        $base = FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to);
        // One row per category AND kind with id/kind/total - the design
        // filters on c.kind, bars on c.total and clicks through c.id; the
        // old name/income/expense shape showed an empty breakdown.
        $byCategory = (clone $base)->with('category')->get()
            ->groupBy(fn ($t) => $t->type . '|' . ($t->category_id ?? 0))
            ->map(fn ($rows) => [
                'id' => $rows->first()->category_id,
                'name' => $rows->first()->category?->name ?? __('Uncategorised'),
                'kind' => $rows->first()->type,
                'total' => round($rows->sum('amount'), 2),
                'income' => round($rows->where('type', 'income')->sum('amount'), 2),
                'expense' => round($rows->where('type', 'expense')->sum('amount'), 2),
            ])->values()->sortByDesc('total')->values()->all();

        // The list must cover the SAME month as the totals above it — it
        // silently listed all time, so the page disagreed with itself.
        // It is also paginated (Hunt Z2-3): it silently stopped at 200
        // rows while the totals above it counted every row of the month.
        $scoped = fn () => FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to)
            ->when($tab === 'expense', fn ($q) => $q->where('type', 'expense'))
            ->when($tab === 'income', fn ($q) => $q->where('type', 'income'))
            ->when($catFilter, fn ($q) => $q->where('category_id', (int) $catFilter));

        // The footer total covers the FULL filtered list (not just the
        // visible page) under the same live-rows rule as the header
        // totals: a voided original AND its reversal row both drop out
        // (Hunt Z2-2 — counting the reversal leg added a phantom amount
        // the header never counted, so the footer disagreed with it).
        $listTotal = round((float) $scoped()->whereNull('voided_at')->whereNull('reversal_of')
            ->selectRaw("SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) as s")->value('s'), 2);

        $listPage = $scoped()->with(['account', 'category', 'creator'])
            ->orderByDesc('txn_date')->orderByDesc('id')->paginate(50);
        $list = $listPage->getCollection()->map(fn ($t) => $this->txnRow($t))->all();

        return Inertia::render('Finance/IncomeExpense', [
            'tab' => $tab,
            'categoryFilter' => $catFilter ? (int) $catFilter : null,
            'byCategory' => $byCategory,
            'list' => $list,
            'listTotal' => $listTotal,
            'listPage' => [
                'current_page' => $listPage->currentPage(),
                'last_page' => $listPage->lastPage(),
                'total' => $listPage->total(),
            ],
            'totalIncome' => round((float) (clone $base)->where('type', 'income')->sum('amount'), 2),
            'totalExpense' => round((float) (clone $base)->where('type', 'expense')->sum('amount'), 2),
            'accounts' => $this->accountsPayload($biz, $this->fin->canSeeBalances($request->user())),
            'categories' => $this->categoriesPayload($biz),
            'canSee' => $this->fin->canSeeBalances($request->user()),
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate(['name' => 'required|string|max:60', 'kind' => 'required|in:income,expense']);
        FinanceCategory::firstOrCreate(['business_id' => $biz, 'name' => $data['name'], 'kind' => $data['kind']]);
        return back()->with('success', __('Category added.'));
    }

    public function updateCategory(Request $request, FinanceCategory $category): RedirectResponse
    {
        abort_unless($category->business_id === $this->biz($request), 404);
        if ($category->is_system) {
            // Renaming বিক্রি broke the P&L rule that sales income is never
            // counted again as other income (it matches on that name).
            return back()->with('error', __('A system category cannot be changed.'));
        }
        $data = $request->validate(['name' => 'required|string|max:60']);
        $category->update(['name' => $data['name']]);
        return back()->with('success', __('Category changed.'));
    }

    public function deleteCategory(Request $request, FinanceCategory $category): RedirectResponse
    {
        abort_unless($category->business_id === $this->biz($request), 404);
        if ($category->is_system) {
            return back()->with('error', __('A system category cannot be deleted.'));
        }
        if (FinanceTransaction::where('category_id', $category->id)->exists()) {
            return back()->with('error', __('This category has entries - it cannot be deleted.'));
        }
        $category->delete();
        return back()->with('success', __('Category deleted.'));
    }

    public function cashflow(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $this->fin->ensureCategories($biz);
        $tab = $request->query('tab', 'ledger');
        $accountId = $request->query('account') ? (int) $request->query('account') : null;
        $categoryId = $request->query('category') ? (int) $request->query('category') : null;
        $direction = $request->query('direction');
        $source = $request->query('source');
        // The design's filter says 'supplier'; purchase payments post as
        // source 'purchase' - the filter matched nothing.
        $sourceQuery = $source === 'supplier' ? 'purchase' : $source;

        $today = now('Asia/Dhaka');
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $today->copy()->subDays($i);
            $q = FinanceTransaction::where('business_id', $biz)->whereDate('txn_date', $d->toDateString())
                ->whereNull('voided_at')->whereNull('reversal_of');
            $in = round((float) (clone $q)->where('direction', 'in')->sum('amount'), 2);
            $out = round((float) (clone $q)->where('direction', 'out')->sum('amount'), 2);
            $days[] = ['label' => $i === 0 ? __('Today') : $d->format('d M'), 'date' => $d->toDateString(), 'in' => $in, 'out' => $out, 'net' => round($in - $out, 2)];
        }

        $rows = FinanceTransaction::where('business_id', $biz)->with(['account', 'category', 'creator'])
            ->when($accountId, fn ($q) => $q->where('account_id', $accountId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->when($sourceQuery, fn ($q) => $q->where('source', $sourceQuery))
            ->orderByDesc('txn_date')->orderByDesc('id')->limit(300)->get();

        // A running balance is a property of the account's FULL history:
        // walk every row of the account backwards from its current balance
        // and remember each row's balance-after, then attach those values
        // to whichever rows the current filters display. (Anchoring the
        // walk at the full balance but stepping only over the FILTERED
        // rows corrupts every figure as soon as any filter is on.)
        $runningById = [];
        if ($accountId) {
            $account = FinanceAccount::where('business_id', $biz)->find($accountId);
            if ($account) {
                $running = $this->fin->accountBalance($account);
                $history = FinanceTransaction::where('business_id', $biz)->where('account_id', $account->id)
                    ->orderByDesc('txn_date')->orderByDesc('id')->get(['id', 'direction', 'amount', 'voided_at']);
                foreach ($history as $h) {
                    $runningById[$h->id] = $running;
                    if (! $h->voided_at) {
                        $running = round($running + ($h->direction === 'in' ? -(float) $h->amount : (float) $h->amount), 2);
                    }
                }
            }
        }
        $list = [];
        foreach ($rows as $t) {
            $row = $this->txnRow($t);
            if (isset($runningById[$t->id]) && $this->fin->canSeeBalances($request->user())) {
                $row['running'] = $runningById[$t->id];
                $row['balance'] = $runningById[$t->id]; // the design's column reads x.balance
            }
            $list[] = $row;
        }

        return Inertia::render('Finance/CashFlow', [
            'tab' => $tab,
            'days' => $days,
            'list' => $list,
            'filters' => ['account' => $accountId, 'category' => $categoryId, 'direction' => $direction, 'source' => $source],
            'accounts' => $this->accountsPayload($biz, $this->fin->canSeeBalances($request->user())),
            'categories' => $this->categoriesPayload($biz),
            'closedThrough' => $this->fin->closedThrough($biz),
            'canSee' => $this->fin->canSeeBalances($request->user()),
        ]);
    }

    public function closeMonth(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $month = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');
        app(\App\Services\SettingsService::class)->set('finance.' . $biz . '.closed_through', $month, $request->user()->id);
        return back()->with('success', __('The previous month is closed - entries in that month can no longer be changed or voided.'));
    }

    public function dailyClose(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate(['account_id' => 'required|integer', 'counted' => 'required|numeric|min:0']);
        $account = FinanceAccount::where('business_id', $biz)->findOrFail($data['account_id']);
        $expected = $this->fin->accountBalance($account);
        $diff = round((float) $data['counted'] - $expected, 2);
        // whereDate, not updateOrCreate on the raw column: the date cast
        // stores a time part, so a second close the same day never found
        // the first row and 500'd on the unique key.
        $closing = DailyClosing::where('business_id', $biz)->where('account_id', $account->id)
            ->whereDate('date', now('Asia/Dhaka')->toDateString())->first()
            ?? new DailyClosing(['business_id' => $biz, 'account_id' => $account->id, 'date' => now('Asia/Dhaka')->toDateString()]);
        $closing->fill(['expected' => $expected, 'counted' => $data['counted'], 'difference' => $diff, 'closed_by' => $request->user()->id])->save();
        if (abs($diff) > 0.01) {
            $this->fin->raiseMismatchEvent($biz, __(':account - expected ৳:expected, counted ৳:counted (difference ৳:diff).', ['account' => $account->name, 'expected' => number_format($expected), 'counted' => number_format((float) $data['counted']), 'diff' => number_format($diff)]));
            return back()->with('error', __('The accounts did not match - difference ৳:diff. A task has been raised in Work Inbox.', ['diff' => number_format($diff)]));
        }
        return back()->with('success', __("Today's accounts matched."));
    }

    public function raisePayoutTask(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $this->fin->raiseMismatchEvent($biz, __('The courier payout for a delivered parcel older than 7 days has not arrived yet - please check it in the Courier Ledger.'));
        return back()->with('success', __('A task has been raised in Work Inbox.'));
    }

    public function exportCsv(Request $request)
    {
        $biz = $this->biz($request);
        // The export belongs to the Income & Expense page, so it covers the
        // same window the page shows: this month (Asia/Dhaka). Exporting
        // all time made the file disagree with the page totals whenever a
        // prior-month row existed. whereDate for the same storage reason
        // as the page (txn_date can carry a time part).
        $today = now('Asia/Dhaka');
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->toDateString();
        $rows = FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to)
            ->with(['account', 'category'])->orderByDesc('txn_date')->orderByDesc('id')->limit(1000)->get();
        $csv = "Date,Description,Category,Account,Type,Amount,Status\n";
        foreach ($rows as $t) {
            // Voided originals and their reversals stay in the file (the pair
            // is part of the audit trail) but are marked, so the export foots
            // the same way the page does: sum the Active rows, or sum signed
            // values - both reach the page totals.
            $status = $t->voided_at ? 'Voided' : ($t->reversal_of ? 'Reversal' : 'Active');
            $csv .= implode(',', [
                $t->txn_date->toDateString(),
                '"' . str_replace('"', '""', $t->note ?: $this->typeLabel($t)) . '"',
                '"' . ($t->category?->name ?? '') . '"',
                '"' . ($t->account?->name ?? '') . '"',
                $t->type, ($t->direction === 'in' ? '' : '-') . $t->amount, $status,
            ]) . "\n";
        }
        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="income-expense.csv"',
        ]);
    }
}
