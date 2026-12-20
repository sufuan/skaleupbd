<?php

namespace App\Services\CallCenter;

use App\Models\CallAccount;
use App\Models\User;

/**
 * Single `callBlockReason` check shared by every UI screen and API endpoint.
 */
class CallBlockReason
{
    public function __construct(
        private readonly SetupStateService $setup,
        private readonly CallBalanceService $balance,
    ) {}

    /**
     * Returns null when calling is allowed, or a structured block reason.
     *
     * @return array{code: string, message: string}|null
     */
    public function forBusiness(int $businessId, ?User $actor = null): ?array
    {
        // Owner rule 2026-12-20: the platform admin is super admin -
        // no package, setup, fee, suspension or minutes gate ever
        // blocks HIS calls, in his own shop or inside a seller's
        // through view-as. Seller/staff checks below are unchanged,
        // and callers that pass no actor (scheduler, banners for a
        // shop) still get the shop's real state.
        if ($actor?->isPlatformAdmin()) {
            return null;
        }

        if (! $this->setup->isComplete($businessId)) {
            return [
                'code' => 'setup_incomplete',
                'message' => __('Finish call setup first'),
            ];
        }

        $account = CallAccount::where('business_id', $businessId)->first();
        if ($account && $account->suspended_at !== null) {
            return [
                'code' => 'suspended',
                'message' => __('Call Center suspended, contact support'),
            ];
        }
        if ($account && ($account->fee_overdue
            || ($account->package_renews_at && $account->package_renews_at->isPast()))) {
            return [
                'code' => 'fee_overdue',
                'message' => __('Monthly fee overdue, calls are off'),
            ];
        }

        if ($this->balance->minutes($businessId) <= 0) {
            return [
                'code' => 'no_balance',
                'message' => __('No balance, buy minutes'),
            ];
        }

        return null;
    }

    /** Block message for banners on post-setup pages (empty string when allowed). */
    public function messageForPostSetup(int $businessId): string
    {
        $account = CallAccount::where('business_id', $businessId)->first();
        if ($account && $account->suspended_at !== null) {
            return __('Call Center suspended, contact support');
        }
        if ($account && ($account->fee_overdue
            || ($account->package_renews_at && $account->package_renews_at->isPast()))) {
            return __('Monthly fee overdue, calls are off');
        }
        if ($this->balance->minutes($businessId) <= 0) {
            return __('No balance, buy minutes');
        }

        return '';
    }
}
