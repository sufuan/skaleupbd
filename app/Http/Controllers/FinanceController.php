<?php

namespace App\Http\Controllers;

use App\Models\DailyClosing;
use App\Models\FinanceAccount;
use App\Models\FinanceCategory;
use App\Models\FinanceSyncFailure;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Services\FinanceService;
use App\Support\CsvSafe;
use App\Support\DecimalMoney;
use App\Support\DhakaTime;
use App\Support\MoneyFormatter;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class FinanceController extends Controller
{
    public const STALE_PAYOUT_DAYS = 7;

    public function __construct(private FinanceService $fin)
    {
    }

    private function activeCourierMethods(int $biz): array
    {
        if (! Schema::hasTable('courier_methods')) {
            return [];
        }

        return \App\Models\CourierMethod::where('business_id', $biz)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'courier_type'])
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'type' => $m->courier_type])
            ->all();
    }

    private function recentExpenseCategoryIds(int $biz): array
    {
        return FinanceTransaction::where('business_id', $biz)
            ->where('type', 'expense')
            ->whereNotNull('category_id')
            ->whereNull('voided_at')
            ->whereNull('reversal_of')
            ->orderByDesc('id')
            ->limit(40)
            ->pluck('category_id')
            ->unique()
            ->take(5)
            ->values()
            ->all();
    }

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function requireFullAccess(Request $request): void
    {
        abort_unless($this->fin->canSeeBalances($request->user()), 403);
    }

    private function originUrl(FinanceTransaction $t): ?string
    {
        $src = $t->source ?: 'manual';
        if ($src === 'manual') {
            return null;
        }
        $refId = $t->ref_id;

        return match ($src) {
            'order' => $refId ? "/orders/{$refId}" : '/orders',
            'pos' => $refId ? "/orders/{$refId}" : '/pos',
            'courier' => '/delivery/ledger',
            'purchase' => $refId ? "/purchases/{$refId}" : '/purchases',
            'payroll' => '/hrm/payroll',
            'ads' => '/ads',
            'sms' => '/marketing/report',
            'warranty' => '/inventory/warranty',
            'damage' => '/inventory/stock',
            default => null,
        };
    }

    private function txnRow(FinanceTransaction $t): array
    {
        $src = $t->source ?: 'manual';

        return [
            'id' => $t->id,
            'date' => $t->txn_date->format('d M'),
            'date_full' => $t->txn_date->toDateString(),
            'note' => $t->note ?: $this->typeLabel($t),
            'type' => $t->type,
            'direction' => $t->direction,
            'amount' => (float) $t->amount,
            'amount_exact' => DecimalMoney::normalize($t->amount, 2),
            'account' => $t->account?->name,
            'account_id' => $t->account_id,
            'category' => $t->category?->name,
            'category_id' => $t->category_id,
            'source' => $src,
            'locked' => $src !== 'manual' || $t->reversal_of !== null,
            'origin_url' => $this->originUrl($t),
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
                'bank_name' => $a->bank_name, 'account_number' => $a->account_number,
                'branch_name' => $a->branch_name, 'routing_number' => $a->routing_number,
                'note' => $a->note,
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

        $wizardDismissed = (bool) $this->fin->setting($biz, 'wizard_dismissed', false);
        $hasCash = collect($accounts)->contains(fn ($a) => $a['type'] === 'cash');
        $hasMobile = collect($accounts)->contains(fn ($a) => $a['type'] === 'mobile');
        $hasBank = collect($accounts)->contains(fn ($a) => $a['type'] === 'bank');
        $wizardComplete = $wizardDismissed || ($hasCash && $hasMobile && $hasBank);

        $props = [
            'setupDone' => $setupDone,
            'wizardComplete' => $wizardComplete,
            'wizardSteps' => ['cash' => $hasCash, 'mobile' => $hasMobile, 'bank' => $hasBank],
            'canSee' => $canSee,
            'period' => $period,
            'accounts' => $canSee ? $accounts : $this->accountsPayload($biz, false),
            'categories' => $this->categoriesPayload($biz),
            'recentCategoryIds' => $this->recentExpenseCategoryIds($biz),
            'courierMethods' => $this->activeCourierMethods($biz),
            'dailyClosingOn' => (bool) $this->fin->setting($biz, 'daily_closing', false),
            'closedThrough' => $this->fin->closedThrough($biz),
            'moneyPrecision' => $this->fin->userMoneyPrecision($user),
            'stalePayoutDays' => self::STALE_PAYOUT_DAYS,
            'syncFailuresCount' => $canSee ? $this->fin->unresolvedSyncFailuresCount($biz) : 0,
            'syncFailures' => ($canSee && Schema::hasTable('finance_sync_failures'))
                ? FinanceSyncFailure::where('business_id', $biz)->whereNull('resolved_at')
                    ->orderByDesc('id')->limit(10)->get(['id', 'event_type', 'reference_type', 'reference_id', 'reason', 'attempts', 'created_at'])
                    ->map(fn ($f) => [
                        'id' => $f->id, 'event_type' => $f->event_type,
                        'reference_type' => $f->reference_type, 'reference_id' => $f->reference_id,
                        'reason' => $f->reason, 'attempts' => (int) $f->attempts,
                        'created_at' => $f->created_at?->setTimezone(DhakaTime::TZ)->format('d M Y, h:i A'),
                    ])->all()
                : [],
        ];
        if (! $setupDone || ! $canSee) {
            $props['recent'] = FinanceTransaction::where('business_id', $biz)->with(['account', 'category', 'creator'])
                ->when(! $canSee, fn ($q) => $q->where('created_by', $user->id))
                ->orderByDesc('txn_date')->orderByDesc('id')->limit(10)->get()->map(fn ($t) => $this->txnRow($t))->all();
            return Inertia::render('Finance/Dashboard', $props);
        }

        $figures = $this->fin->figures($biz, $from, $to);
        $bridge = $this->fin->bridge($biz);
        $dues = $this->fin->dues($biz);

        // Weekly payout check: delivered more than STALE_PAYOUT_DAYS ago and still not fully settled.
        $settlements = app(\App\Services\SettlementService::class);
        $stale = Order::where('business_id', $biz)->where('status', 'Delivered')
            ->where('is_history', false)
            ->whereNotNull('courier_method_id')
            ->whereRaw('COALESCE(delivered_at, updated_at) < ?', [$today->copy()->subDays(self::STALE_PAYOUT_DAYS)->setTimezone('UTC')])
            ->get()
            ->filter(fn (Order $o) => $settlements->settledNet($o) < $settlements->expectedNet($o) - 0.01);
        $staleAmount = round($stale->sum(fn (Order $o) => $settlements->expectedNet($o) - $settlements->settledNet($o)), 2);

        // Today's closing expectation for the default cash account.
        $cash = FinanceAccount::where('business_id', $biz)->where('type', 'cash')->where('active', true)->first();
        $closing = null;
        if ($cash) {
            $closing = DailyClosing::where('business_id', $biz)->where('account_id', $cash->id)
                ->whereDate('date', $today->toDateString())->first();
        }

        $invVal = app(\App\Services\InventoryValuationService::class)->valuation($biz);

        $props += [
            'figures' => $figures,
            'bridge' => $bridge,
            // The design prints dues and stalePayouts as plain numbers;
            // the old array shapes rendered as 0 / never showed.
            'dues' => $dues['total'],
            'duesCount' => $dues['count'],
            'totalCash' => $this->fin->totalCash($biz),
            'inventoryValue' => $invVal['total_value_float'],
            'inventoryZeroCostCount' => $invVal['zero_cost_count'],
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
        $today = DhakaTime::today();
        $canSee = $this->fin->canSeeBalances($request->user());
        $txnCounts = FinanceTransaction::where('business_id', $biz)
            ->selectRaw('account_id, COUNT(*) as c')->groupBy('account_id')->pluck('c', 'account_id');
        $closingCounts = DailyClosing::where('business_id', $biz)
            ->selectRaw('account_id, COUNT(*) as c')->groupBy('account_id')->pluck('c', 'account_id');

        $accounts = FinanceAccount::where('business_id', $biz)->orderBy('sort')->orderBy('id')->get()->map(function (FinanceAccount $a) use ($today, $canSee, $txnCounts, $closingCounts) {
            return [
                'id' => $a->id, 'name' => $a->name, 'type' => $a->type, 'active' => (bool) $a->active, 'system' => false,
                'bank_name' => $a->bank_name, 'account_number' => $a->account_number,
                'branch_name' => $a->branch_name, 'routing_number' => $a->routing_number, 'note' => $a->note,
                'opening' => $canSee ? (float) $a->opening_balance : null,
                'can_delete' => $canSee && ((int) ($txnCounts[$a->id] ?? 0) === 0) && ((int) ($closingCounts[$a->id] ?? 0) === 0),
                'balance' => $canSee ? $this->fin->accountBalance($a) : null,
                'today_in' => $canSee ? (float) DecimalMoney::normalize(FinanceTransaction::where('account_id', $a->id)->where('direction', 'in')->whereDate('txn_date', $today)->whereNull('voided_at')->whereNull('reversal_of')->sum('amount'), 2) : null,
                'today_out' => $canSee ? (float) DecimalMoney::normalize(FinanceTransaction::where('account_id', $a->id)->where('direction', 'out')->whereDate('txn_date', $today)->whereNull('voided_at')->whereNull('reversal_of')->sum('amount'), 2) : null,
            ];
        })->all();

        return Inertia::render('Finance/Accounts', [
            'accounts' => $accounts,
            'canSee' => $canSee,
            'closedThrough' => $this->fin->closedThrough($biz),
            'moneyPrecision' => $this->fin->userMoneyPrecision($request->user()),
            'categories' => $this->categoriesPayload($biz),
            'recentCategoryIds' => $this->recentExpenseCategoryIds($biz),
            'courierMethods' => $this->activeCourierMethods($biz),
        ]);
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:cash,bank,mobile',
            'opening_balance' => 'nullable|numeric|min:0',
            'bank_name' => 'nullable|string|max:120',
            'account_number' => 'nullable|string|max:80',
            'branch_name' => 'nullable|string|max:120',
            'routing_number' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:300',
        ]);
        $attrs = [
            'business_id' => $biz,
            'name' => trim($data['name']),
            'type' => $data['type'],
            'opening_balance' => DecimalMoney::normalize($data['opening_balance'] ?? 0, 2),
        ];
        if (Schema::hasColumn('finance_accounts', 'bank_name')) {
            $attrs['bank_name'] = $data['bank_name'] ?? null;
            $attrs['account_number'] = $data['account_number'] ?? null;
            $attrs['branch_name'] = $data['branch_name'] ?? null;
            $attrs['routing_number'] = $data['routing_number'] ?? null;
            $attrs['note'] = $data['note'] ?? null;
        }
        FinanceAccount::create($attrs);
        return back()->with('success', __('Account added.'));
    }

    public function updateAccount(Request $request, FinanceAccount $account): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        abort_unless($account->business_id === $biz, 404);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'type' => 'required|in:cash,bank,mobile',
            'active' => 'sometimes|boolean',
            'opening_balance' => 'sometimes|nullable|numeric|min:0',
            'bank_name' => 'sometimes|nullable|string|max:120',
            'account_number' => 'sometimes|nullable|string|max:80',
            'branch_name' => 'sometimes|nullable|string|max:120',
            'routing_number' => 'sometimes|nullable|string|max:60',
            'note' => 'sometimes|nullable|string|max:300',
        ]);
        if (array_key_exists('opening_balance', $data) && $data['opening_balance'] !== null) {
            $newOpening = DecimalMoney::normalize($data['opening_balance'], 2);
            $oldOpening = DecimalMoney::normalize($account->opening_balance, 2);
            if (DecimalMoney::compare($newOpening, $oldOpening, 2) !== 0) {
                if ($this->fin->closedThrough($biz) !== null) {
                    return back()->with('error', __('Opening balance cannot be changed after a month has been closed. Record an Owner Deposit or Withdrawal adjustment instead.'));
                }
                $data['opening_balance'] = $newOpening;
            } else {
                unset($data['opening_balance']);
            }
        } else {
            unset($data['opening_balance']);
        }
        $data['name'] = trim($data['name']);
        if (! Schema::hasColumn('finance_accounts', 'bank_name')) {
            unset($data['bank_name'], $data['account_number'], $data['branch_name'], $data['routing_number'], $data['note']);
        }
        $account->update($data);
        return back()->with('success', __('Account updated.'));
    }

    public function destroyAccount(Request $request, FinanceAccount $account): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        abort_unless($account->business_id === $biz, 404);

        $hasTxns = FinanceTransaction::where('business_id', $biz)->where('account_id', $account->id)->exists();
        $hasClosings = DailyClosing::where('business_id', $biz)->where('account_id', $account->id)->exists();
        if ($hasTxns || $hasClosings) {
            return back()->with('error', __('This account has transaction history and cannot be deleted. You can switch it off instead.'));
        }

        $account->delete();
        return back()->with('success', __('Account deleted.'));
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
            'courier_method_id' => 'nullable|integer',
            'note' => 'nullable|string|max:300',
            'txn_date' => 'nullable|date',
            'idempotency_key' => 'nullable|string|max:100',
        ]);
        $account = FinanceAccount::where('business_id', $biz)->findOrFail($data['account_id']);
        if (! $account->active) {
            return back()->with('error', __('This account is switched off - switch it on first.'));
        }
        $date = DhakaTime::date($data['txn_date'] ?? null);
        $amount = DecimalMoney::normalize($data['amount'], 2);
        $idem = ! empty($data['idempotency_key']) ? trim((string) $data['idempotency_key']) : null;

        try {
            // P0-3: transfer, deposit, and withdrawal are STRICTLY two-sided moves between
            // two different active accounts of the same shop — never one-sided creation/loss of money.
            if (in_array($data['kind'], ['transfer', 'deposit', 'withdrawal'], true)) {
                if (empty($data['to_account_id'])) {
                    return back()->with('error', __('Please choose a destination account.'));
                }
                $to = FinanceAccount::where('business_id', $biz)->findOrFail($data['to_account_id']);
                if ($to->id === $account->id) {
                    return back()->with('error', __('Transfer within the same account is not possible.'));
                }
                if (! $to->active) {
                    return back()->with('error', __('This account is switched off - switch it on first.'));
                }
                $this->fin->transfer($biz, $account->id, $to->id, $amount, $data['note'] ?? null, $request->user(), $date, $data['kind'], $idem);
            } elseif ($data['kind'] === 'courier_payout') {
                // Step 2.2 (P0-6): Prevent double counting between manual Finance courier_payout
                // and Courier Ledger settlements. When courier_method_id is given, route through
                // SettlementService::recordPayment() so Courier Ledger and Finance stay 1:1.
                // When active courier methods exist and no courier_method_id is chosen, refuse.
                if (! empty($data['courier_method_id'])) {
                    $method = \App\Models\CourierMethod::where('business_id', $biz)->findOrFail((int) $data['courier_method_id']);
                    $settle = app(\App\Services\SettlementService::class);
                    $proposal = $settle->proposeAllocation($method, (float) $amount);
                    $settle->recordPayment($method, (float) $amount, $date, $data['note'] ?? null, $account->name, $proposal['allocations'], $request->user());
                } elseif (\App\Models\CourierMethod::where('business_id', $biz)->where('is_active', true)->exists()) {
                    return back()->with('error', __('To prevent double counting courier money, record courier payouts from Delivery > Courier Ledger or select a courier method.'));
                } else {
                    $this->fin->post($biz, [
                        'account_id' => $account->id, 'direction' => 'in', 'type' => 'courier_payout',
                        'amount' => $amount, 'category_id' => null,
                        'note' => $data['note'] ?? null, 'txn_date' => $date,
                        'idempotency_key' => $idem,
                    ], $request->user());
                }
            } else {
                [$type, $direction] = match ($data['kind']) {
                    'income' => ['income', 'in'], 'expense' => ['expense', 'out'],
                    'owner_in' => ['owner_in', 'in'], 'owner_out' => ['owner_out', 'out'],
                    'courier_payout' => ['courier_payout', 'in'],
                };
                $categoryId = null;
                if (! empty($data['category_id'])) {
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
                    'amount' => $amount, 'category_id' => $categoryId,
                    'note' => $data['note'] ?? null, 'txn_date' => $date,
                    'idempotency_key' => $idem,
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
            return back()->with('error', __('This entry was created by another part of the shop (payroll, purchase, courier or an order) and is locked here - change it from there.'));
        }
        if ($transaction->reversal_of) {
            return back()->with('error', __('A reversal entry cannot be voided.'));
        }
        if ($this->fin->monthLocked($transaction->business_id, $transaction->txn_date->toDateString())) {
            return back()->with('error', __('This month is closed - it cannot be voided.'));
        }
        try {
            $this->fin->void($transaction, $request->user(), allowSystem: false);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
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
        DB::transaction(function () use ($transaction, $data, $categoryId) {
            $locked = FinanceTransaction::where('business_id', $transaction->business_id)
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->update([
                'amount' => DecimalMoney::normalize($data['amount'], 2),
                'txn_date' => $data['txn_date'],
                'category_id' => $categoryId,
                'note' => $data['note'] ?? null,
            ]);
        });

        return back()->with('success', __('Entry changed.'));
    }

    public function incomeExpense(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $this->fin->ensureCategories($biz);
        $user = $request->user();
        $canSee = $this->fin->canSeeBalances($user);
        $tab = $request->query('tab', 'overview');
        $catFilter = $request->query('category');
        $period = (string) $request->query('period', 'month');
        $today = DhakaTime::now();

        if ($request->filled('from') && $request->filled('to')) {
            $from = DhakaTime::date($request->query('from'));
            $to = DhakaTime::date($request->query('to'));
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            $period = 'custom';
        } else {
            [$from, $to] = match ($period) {
                'today' => [$today->toDateString(), $today->toDateString()],
                '7d' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
                'last_month' => [
                    $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                    $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
                ],
                default => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            };
        }

        $base = FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereNull('voided_at')->whereNull('reversal_of')
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to);

        $byCategory = $canSee
            ? (clone $base)
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))
                ->with('category')->get()
                ->groupBy(fn ($t) => $t->type . '|' . ($t->category_id ?? 0))
                ->map(fn ($rows) => [
                    'id' => $rows->first()->category_id,
                    'name' => $rows->first()->category?->name ?? __('Uncategorised'),
                    'kind' => $rows->first()->type,
                    'total' => (float) DecimalMoney::sum($rows->pluck('amount'), 2),
                    'income' => (float) DecimalMoney::sum($rows->where('type', 'income')->pluck('amount'), 2),
                    'expense' => (float) DecimalMoney::sum($rows->where('type', 'expense')->pluck('amount'), 2),
                ])->values()->sortByDesc('total')->values()->all()
            : [];

        $scoped = fn () => FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to)
            ->when(! $canSee, fn ($q) => $q->where('created_by', $user->id))
            ->when($tab === 'expense', fn ($q) => $q->where('type', 'expense')->where(fn ($s) => $s->whereNull('source')->orWhere('source', '!=', 'purchase')))
            ->when($tab === 'supplier', fn ($q) => $q->where('type', 'expense')->where('source', 'purchase'))
            ->when($tab === 'income', fn ($q) => $q->where('type', 'income'))
            ->when($catFilter, fn ($q) => $q->where('category_id', (int) $catFilter));

        $listTotal = $canSee
            ? (float) DecimalMoney::normalize($scoped()->whereNull('voided_at')->whereNull('reversal_of')
                ->selectRaw("SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) as s")->value('s'), 2)
            : null;

        $listPage = $scoped()->with(['account', 'category', 'creator'])
            ->orderByDesc('txn_date')->orderByDesc('id')->paginate(50);
        $list = $listPage->getCollection()->map(fn ($t) => $this->txnRow($t))->all();

        $operatingExpenseTotal = $canSee
            ? (float) DecimalMoney::normalize((clone $base)->where('type', 'expense')->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'purchase'))->sum('amount'), 2)
            : null;
        $supplierPaidTotal = $canSee
            ? (float) DecimalMoney::normalize((clone $base)->where('type', 'expense')->where('source', 'purchase')->sum('amount'), 2)
            : null;

        return Inertia::render('Finance/IncomeExpense', [
            'tab' => $tab,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'categoryFilter' => $catFilter ? (int) $catFilter : null,
            'byCategory' => $byCategory,
            'list' => $list,
            'listTotal' => $listTotal,
            'listPage' => [
                'current_page' => $listPage->currentPage(),
                'last_page' => $listPage->lastPage(),
                'total' => $listPage->total(),
            ],
            'totalIncome' => $canSee ? (float) DecimalMoney::normalize((clone $base)->where('type', 'income')->sum('amount'), 2) : null,
            'totalExpense' => $canSee ? (float) DecimalMoney::normalize((clone $base)->where('type', 'expense')->sum('amount'), 2) : null,
            'operatingExpenseTotal' => $operatingExpenseTotal,
            'supplierPaidTotal' => $supplierPaidTotal,
            'accounts' => $this->accountsPayload($biz, $canSee),
            'categories' => $this->categoriesPayload($biz),
            'recentCategoryIds' => $this->recentExpenseCategoryIds($biz),
            'courierMethods' => $this->activeCourierMethods($biz),
            'closedThrough' => $this->fin->closedThrough($biz),
            'moneyPrecision' => $this->fin->userMoneyPrecision($user),
            'canSee' => $canSee,
        ]);
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $data = $request->validate(['name' => 'required|string|max:60', 'kind' => 'required|in:income,expense']);
        FinanceCategory::firstOrCreate(['business_id' => $biz, 'name' => trim($data['name']), 'kind' => $data['kind']]);
        return back()->with('success', __('Category added.'));
    }

    public function updateCategory(Request $request, FinanceCategory $category): RedirectResponse
    {
        $this->requireFullAccess($request);
        abort_unless($category->business_id === $this->biz($request), 404);
        if ($category->is_system) {
            return back()->with('error', __('A system category cannot be changed.'));
        }
        $data = $request->validate(['name' => 'required|string|max:60']);
        $category->update(['name' => trim($data['name'])]);
        return back()->with('success', __('Category changed.'));
    }

    public function deleteCategory(Request $request, FinanceCategory $category): RedirectResponse
    {
        $this->requireFullAccess($request);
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
        $user = $request->user();
        $canSee = $this->fin->canSeeBalances($user);
        $tab = $request->query('tab', 'ledger');
        $accountId = $request->query('account') ? (int) $request->query('account') : null;
        $categoryId = $request->query('category') ? (int) $request->query('category') : null;
        $direction = $request->query('direction');
        $source = $request->query('source');
        $sourceQuery = $source === 'supplier' ? 'purchase' : $source;
        $fromDate = $request->filled('from') ? DhakaTime::date($request->query('from')) : null;
        $toDate = $request->filled('to') ? DhakaTime::date($request->query('to')) : null;
        $search = trim((string) $request->query('q', ''));
        $internalTypes = ['transfer', 'deposit', 'withdrawal'];

        $today = DhakaTime::now();
        $days = [];
        $internalTransfers7d = '0.00';
        if ($canSee) {
            for ($i = 0; $i < 7; $i++) {
                $d = $today->copy()->subDays($i);
                $q = FinanceTransaction::where('business_id', $biz)->whereDate('txn_date', $d->toDateString())
                    ->whereNull('voided_at')->whereNull('reversal_of');
                // P1-4: Exclude internal transfers/deposits/withdrawals from external Cash In / Cash Out!
                $extQ = (clone $q)->whereNotIn('type', $internalTypes);
                $inExact = DecimalMoney::normalize((clone $extQ)->where('direction', 'in')->sum('amount'), 2);
                $outExact = DecimalMoney::normalize((clone $extQ)->where('direction', 'out')->sum('amount'), 2);
                $netExact = DecimalMoney::sub($inExact, $outExact, 2);
                $xferExact = DecimalMoney::normalize((clone $q)->whereIn('type', $internalTypes)->where('direction', 'out')->sum('amount'), 2);
                $internalTransfers7d = DecimalMoney::add($internalTransfers7d, $xferExact, 2);
                $days[] = [
                    'label' => $i === 0 ? __('Today') : $d->format('d M'),
                    'date' => $d->toDateString(),
                    'in' => (float) $inExact,
                    'out' => (float) $outExact,
                    'net' => (float) $netExact,
                    'transfers' => (float) $xferExact,
                ];
            }
        }

        $rows = FinanceTransaction::where('business_id', $biz)->with(['account', 'category', 'creator'])
            ->when(! $canSee, fn ($q) => $q->where('created_by', $user->id))
            ->when($accountId, fn ($q) => $q->where('account_id', $accountId))
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->when($sourceQuery, fn ($q) => $q->where('source', $sourceQuery))
            ->when($fromDate, fn ($q) => $q->whereDate('txn_date', '>=', $fromDate))
            ->when($toDate, fn ($q) => $q->whereDate('txn_date', '<=', $toDate))
            ->when($search !== '', fn ($q) => $q->where(fn ($sq) => $sq->where('note', 'like', '%'.$search.'%')
                ->orWhereHas('account', fn ($aq) => $aq->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('category', fn ($cq) => $cq->where('name', 'like', '%'.$search.'%'))))
            ->orderByDesc('txn_date')->orderByDesc('id')->limit(300)->get();

        // P0-2: Every row (including voided originals AND their reversal rows) carries its signed
        // delta in accountBalance(), so stepping backwards across EVERY row produces exact
        // historical running balances and never corrupts rows prior to a void.
        $runningById = [];
        $reconciliation = null;
        if ($canSee) {
            if ($accountId) {
                $account = FinanceAccount::where('business_id', $biz)->find($accountId);
                if ($account) {
                    $running = $this->fin->accountBalanceExact($account);
                    $history = FinanceTransaction::where('business_id', $biz)->where('account_id', $account->id)
                        ->orderByDesc('txn_date')->orderByDesc('id')->get(['id', 'direction', 'amount']);
                    $sumIn = '0.00';
                    $sumOut = '0.00';
                    foreach ($history as $h) {
                        $runningById[$h->id] = (float) $running;
                        if ($h->direction === 'in') {
                            $sumIn = DecimalMoney::add($sumIn, $h->amount, 2);
                            $running = DecimalMoney::sub($running, $h->amount, 2);
                        } else {
                            $sumOut = DecimalMoney::add($sumOut, $h->amount, 2);
                            $running = DecimalMoney::add($running, $h->amount, 2);
                        }
                    }
                    $reconciliation = [
                        'scope' => $account->name,
                        'opening' => (float) DecimalMoney::normalize($account->opening_balance, 2),
                        'in' => (float) $sumIn,
                        'out' => (float) $sumOut,
                        'closing' => (float) $this->fin->accountBalanceExact($account),
                    ];
                }
            } else {
                $activeAccs = FinanceAccount::where('business_id', $biz)->where('active', true)->get();
                $openExact = DecimalMoney::sum($activeAccs->pluck('opening_balance'), 2);
                $accIds = $activeAccs->pluck('id')->all();
                $allIn = $accIds !== []
                    ? DecimalMoney::normalize(FinanceTransaction::where('business_id', $biz)->whereIn('account_id', $accIds)->where('direction', 'in')->sum('amount'), 2)
                    : '0.00';
                $allOut = $accIds !== []
                    ? DecimalMoney::normalize(FinanceTransaction::where('business_id', $biz)->whereIn('account_id', $accIds)->where('direction', 'out')->sum('amount'), 2)
                    : '0.00';
                $closingExact = DecimalMoney::sub(DecimalMoney::add($openExact, $allIn, 2), $allOut, 2);
                $reconciliation = [
                    'scope' => __('All active accounts'),
                    'opening' => (float) $openExact,
                    'in' => (float) $allIn,
                    'out' => (float) $allOut,
                    'closing' => (float) $closingExact,
                ];
            }
        }
        $list = [];
        foreach ($rows as $t) {
            $row = $this->txnRow($t);
            if (isset($runningById[$t->id]) && $canSee) {
                $row['running'] = $runningById[$t->id];
                $row['balance'] = $runningById[$t->id];
            }
            $list[] = $row;
        }

        return Inertia::render('Finance/CashFlow', [
            'tab' => $tab,
            'days' => $days,
            'internalTransfers7d' => $canSee ? (float) $internalTransfers7d : null,
            'reconciliation' => $reconciliation,
            'list' => $list,
            'filters' => [
                'account' => $accountId,
                'category' => $categoryId,
                'direction' => $direction,
                'source' => $source,
                'from' => $fromDate,
                'to' => $toDate,
                'q' => $search,
            ],
            'accounts' => $this->accountsPayload($biz, $canSee),
            'categories' => $this->categoriesPayload($biz),
            'recentCategoryIds' => $this->recentExpenseCategoryIds($biz),
            'courierMethods' => $this->activeCourierMethods($biz),
            'closedThrough' => $this->fin->closedThrough($biz),
            'moneyPrecision' => $this->fin->userMoneyPrecision($user),
            'canSee' => $canSee,
        ]);
    }

    public function dismissWizard(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        app(\App\Services\SettingsService::class)->set('finance.'.$biz.'.wizard_dismissed', true, $request->user()->id);

        return back()->with('success', __('Setup guide dismissed. You can add accounts anytime from Accounts & Bank.'));
    }

    public function closeMonth(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $month = DhakaTime::now()->subMonthNoOverflow()->format('Y-m');
        app(\App\Services\SettingsService::class)->set('finance.' . $biz . '.closed_through', $month, $request->user()->id);
        return back()->with('success', __('The previous month is closed - entries in that month can no longer be changed or voided.'));
    }

    public function dailyClose(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $data = $request->validate(['account_id' => 'required|integer', 'counted' => 'required|numeric|min:0']);
        $account = FinanceAccount::where('business_id', $biz)->findOrFail($data['account_id']);
        $expectedExact = $this->fin->accountBalanceExact($account);
        $countedExact = DecimalMoney::normalize($data['counted'], 2);
        $diffExact = DecimalMoney::sub($countedExact, $expectedExact, 2);
        $today = DhakaTime::today();

        $closing = DailyClosing::where('business_id', $biz)->where('account_id', $account->id)
            ->whereDate('date', $today)->first()
            ?? new DailyClosing(['business_id' => $biz, 'account_id' => $account->id, 'date' => $today]);
        $closing->fill(['expected' => $expectedExact, 'counted' => $countedExact, 'difference' => $diffExact, 'closed_by' => $request->user()->id])->save();
        if (abs((float) $diffExact) > 0.01) {
            $this->fin->raiseMismatchEvent($biz, __(':account - expected ৳:expected, counted ৳:counted (difference ৳:diff).', ['account' => $account->name, 'expected' => number_format((float) $expectedExact, 2), 'counted' => number_format((float) $countedExact, 2), 'diff' => number_format((float) $diffExact, 2)]));
            return back()->with('error', __('The accounts did not match - difference ৳:diff. A task has been raised in Work Inbox.', ['diff' => number_format((float) $diffExact, 2)]));
        }
        return back()->with('success', __("Today's accounts matched."));
    }

    public function raisePayoutTask(Request $request): RedirectResponse
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $this->fin->raiseMismatchEvent($biz, __('The courier payout for a delivered parcel older than 7 days has not arrived yet - please check it in the Courier Ledger.'));
        return back()->with('success', __('A task has been raised in Work Inbox.'));
    }

    public function setPrecisionPreference(Request $request): JsonResponse
    {
        $data = $request->validate(['mode' => 'required|in:whole,exact']);
        $mode = $this->fin->setUserMoneyPrecision($request->user(), $data['mode']);

        return response()->json(['ok' => true, 'mode' => $mode]);
    }

    public function exportCsv(Request $request)
    {
        $this->requireFullAccess($request);
        $biz = $this->biz($request);
        $mode = MoneyFormatter::normalizeMode($request->query('mode', $this->fin->userMoneyPrecision($request->user())));
        $today = DhakaTime::now();
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->toDateString();
        $rows = FinanceTransaction::where('business_id', $biz)->whereIn('type', ['income', 'expense'])
            ->whereDate('txn_date', '>=', $from)->whereDate('txn_date', '<=', $to)
            ->with(['account', 'category'])->orderByDesc('txn_date')->orderByDesc('id')->get();

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for clean Bangla rendering in Excel
        $headers = $mode === MoneyFormatter::MODE_EXACT
            ? ['Date', 'Description', 'Category', 'Account', 'Type', 'Amount', 'Status']
            : ['Date', 'Description', 'Category', 'Account', 'Type', 'Amount', 'Exact Amount', 'Status'];
        fputcsv($out, $headers);
        foreach ($rows as $t) {
            $status = $t->voided_at ? 'Voided' : ($t->reversal_of ? 'Reversal' : 'Active');
            $signedExact = $t->direction === 'in'
                ? DecimalMoney::normalize($t->amount, 2)
                : '-'.DecimalMoney::normalize($t->amount, 2);
            $row = [
                $t->txn_date->toDateString(),
                CsvSafe::cell($t->note ?: $this->typeLabel($t)),
                CsvSafe::cell($t->category?->name ?? ''),
                CsvSafe::cell($t->account?->name ?? ''),
                CsvSafe::cell($t->type),
                MoneyFormatter::exportNumber($signedExact, $mode),
            ];
            if ($mode !== MoneyFormatter::MODE_EXACT) {
                $row[] = $signedExact;
            }
            $row[] = $status;
            fputcsv($out, $row);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="income-expense_'.$mode.'.csv"',
        ]);
    }
}
