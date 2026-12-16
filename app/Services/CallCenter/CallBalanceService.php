<?php

namespace App\Services\CallCenter;

use App\Services\Pbx\CallBalance as EngineCallBalance;
use App\Services\Pbx\PbxSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for a shop's minute balance.
 *
 * Backed by the production engine's `autocall.{biz}.balance` setting so real
 * SIP calls (which hold/settle through EngineCallBalance) and our new seller
 * UI always agree and never go negative.
 */
class CallBalanceService
{
    public function __construct(
        private readonly PbxSettings $pbx,
        private readonly EngineCallBalance $engineBalance,
        private readonly CallConfigService $config,
    ) {}

    public function minutes(int $businessId): int
    {
        if ($businessId <= 0) {
            return 0;
        }
        $rate = $this->config->perMinuteRate();
        $availableTaka = max(0.0, $this->engineBalance->available($businessId));

        return (int) floor(($availableTaka + 0.0001) / $rate);
    }

    public function isLow(int $businessId): bool
    {
        return $this->minutes($businessId) < 30;
    }

    /** Compute billable minutes for an answered outbound call: ceil(seconds / 60), min 1 when answered. */
    public static function billableMinutes(int $durationSeconds, bool $answered, string $direction): int
    {
        if (! $answered || $direction !== 'out') {
            return 0;
        }

        return max(1, (int) ceil(max(1, $durationSeconds) / 60));
    }

    /** Credit approved purchased minutes inside the shared money lock. */
    public function creditMinutes(int $businessId, int $minutes): int
    {
        if ($minutes <= 0) {
            return $this->minutes($businessId);
        }

        return $this->withMoneyLock(function () use ($businessId, $minutes) {
            return DB::transaction(function () use ($businessId, $minutes) {
                $rate = $this->config->perMinuteRate();
                $current = max(0.0, $this->pbx->balance($businessId));
                $this->pbx->setBalance($businessId, $current + round($minutes * $rate, 2));

                return $this->minutes($businessId);
            });
        });
    }

    /**
     * Debit minutes for a finished call that was NOT already settled via an engine hold.
     * Never lets balance go negative; returns the actual integer minutes deducted.
     */
    public function debitMinutes(int $businessId, int $requestedMinutes): int
    {
        if ($requestedMinutes <= 0) {
            return 0;
        }

        return $this->withMoneyLock(function () use ($businessId, $requestedMinutes) {
            return DB::transaction(function () use ($businessId, $requestedMinutes) {
                $rate = $this->config->perMinuteRate();
                $currentTaka = max(0.0, $this->pbx->balance($businessId));
                $availableMinutes = (int) floor(($currentTaka + 0.0001) / $rate);
                $chargedMinutes = min($availableMinutes, $requestedMinutes);
                $nextTaka = max(0.0, round($currentTaka - ($chargedMinutes * $rate), 2));
                $this->pbx->setBalance($businessId, $nextTaka);

                return $chargedMinutes;
            });
        });
    }

    private function withMoneyLock(callable $fn): mixed
    {
        return Cache::lock('pbx-money', 15)->block(8, $fn);
    }
}
