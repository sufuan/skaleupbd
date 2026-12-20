<?php

namespace App\Services\CallCenter;

use App\Models\CallAccount;
use App\Models\CallNumber;
use App\Models\CallStaff;
use App\Models\User;

/**
 * The ONE calculation for Call Center setup progress and sidebar menu gating.
 *
 * Setup is complete iff ALL 5 conditions hold:
 *  1. Approved call package exists on call_accounts
 *  2. Call number is ready (shared chosen, OR own number approved & assigned)
 *  3. At least 1 active call staff exists
 *  4. Minutes were approved at least once (`ever_had_minutes` — permanent even when balance = 0)
 *  5. Test call passed (`test_call_passed`)
 */
class SetupStateService
{
    public function __construct(
        private readonly CallBalanceService $balance,
        private readonly CallActor $actor,
    ) {}

    /** @return array{steps: array<int, bool>, current_step: int, done: bool, left: int, done_count: int} */
    public function forBusiness(int $businessId): array
    {
        if ($businessId <= 0) {
            return ['steps' => [false, false, false, false, false], 'current_step' => 1, 'done' => false, 'left' => 5, 'done_count' => 0];
        }

        $account = CallAccount::where('business_id', $businessId)->first();
        $hasPackage = $account?->call_package_id !== null
            && $account->package()->where('is_active', true)->exists();

        $hasOwnAssigned = $account
            && $account->number_mode === 'own'
            && $account->call_number_id !== null
            && CallNumber::whereKey($account->call_number_id)
                ->where('business_id', $businessId)
                ->where('status', CallNumber::ASSIGNED)
                ->exists();
        $hasNumber = $account && ($account->number_mode === 'shared' || $hasOwnAssigned);

        $hasStaff = CallStaff::where('business_id', $businessId)->where('is_active', true)->exists();
        $minutes = $this->balance->minutes($businessId);
        $hasMinutes = ($account && $account->ever_had_minutes) || $minutes > 0;
        $hasTested = (bool) ($account?->test_call_passed ?? false);

        $steps = [$hasPackage, $hasNumber, $hasStaff, $hasMinutes, $hasTested];
        $firstFalse = array_search(false, $steps, true);
        $doneCount = count(array_filter($steps));

        return [
            'steps' => $steps,
            'current_step' => $firstFalse === false ? 6 : ($firstFalse + 1),
            'done' => $doneCount === 5,
            'left' => 5 - $doneCount,
            'done_count' => $doneCount,
        ];
    }

    /** Step N (1..5) unlocks only when steps 1..N-1 are all done. */
    public function isStepUnlocked(int $businessId, int $stepNumber): bool
    {
        if ($stepNumber <= 1) {
            return true;
        }
        $steps = $this->forBusiness($businessId)['steps'];
        for ($i = 0; $i < min(5, $stepNumber - 1); $i++) {
            if (! $steps[$i]) {
                return false;
            }
        }

        return true;
    }

    public function isComplete(int $businessId): bool
    {
        return $this->forBusiness($businessId)['done'];
    }

    /**
     * Sidebar sub-items under Call Center for this user + shop, following Section 5:
     *  - Incomplete setup + Owner: ONLY "Call Setup"
     *  - Incomplete setup + Staff: empty list (sidebar shows "Menu opens after the owner finishes setup")
     *  - Complete setup + Owner: Call Dashboard, Order Calls, Missed Calls, Call History, Reports, Call Setup
     *  - Complete setup + Active CallStaff: Order Calls, Missed Calls, Call History, My Report
     *  - Removed / non-call staff: empty list
     *
     * @return array<int, array<string, mixed>>
     */
    public function sidebarChildren(User $user, int $businessId): array
    {
        $isOwner = $this->actor->isOwner($user, $businessId);
        $complete = $this->isComplete($businessId);

        if ($isOwner) {
            // Platform admin always gets the full menu (owner rule
            // 2026-12-20), even when the shop in scope has not
            // finished - or even started - Call Center setup.
            if (! $complete && ! $user->isPlatformAdmin()) {
                return [
                    ['label' => 'Call Setup', 'href' => '/call-center/setup'],
                ];
            }

            return [
                ['label' => 'Call Dashboard', 'href' => '/call-center/dashboard'],
                ['label' => 'Order Calls', 'href' => '/call-center/orders'],
                ['label' => 'Missed Calls', 'href' => '/call-center/missed', 'badgeKey' => 'callcenter_missed'],
                ['label' => 'Call History', 'href' => '/call-center/history'],
                ['label' => 'Reports', 'href' => '/call-center/report'],
                ['label' => 'Call Setup', 'href' => '/call-center/setup'],
            ];
        }

        if (! $complete || ! $this->actor->isActiveCallStaff($user, $businessId)) {
            return [];
        }

        return [
            ['label' => 'Order Calls', 'href' => '/call-center/orders'],
            ['label' => 'Missed Calls', 'href' => '/call-center/missed', 'badgeKey' => 'callcenter_missed'],
            ['label' => 'Call History', 'href' => '/call-center/history'],
            ['label' => 'My Report', 'href' => '/call-center/report'],
        ];
    }
}
