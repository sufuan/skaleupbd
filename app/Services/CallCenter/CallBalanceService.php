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
                // Money audit 10: credit on top of the RAW balance.
                // max(0, ...) here forgave a negative balance (debt
                // from settled calls) every time minutes were bought.
                $current = $this->pbx->balance($businessId);
                $this->pbx->setBalance($businessId, round($current + $minutes * $rate, 2));

                return $this->minutes($businessId);
            });
        });
    }

    /**
     * Credit exactly the taka amount the seller paid (money audit 11).
     * Converting a payment to whole minutes first and back
     * (minutes x rate) can credit more — or less — than was paid when
     * the pack price is not an exact multiple of the rate; the balance
     * is taka, so credit taka. Negative balance is not forgiven.
     */
    public function creditAmount(int $businessId, float $amountTaka): float
    {
        if ($amountTaka <= 0) {
            return $this->pbx->balance($businessId);
        }

        return $this->withMoneyLock(fn () => DB::transaction(function () use ($businessId, $amountTaka) {
            $next = round($this->pbx->balance($businessId) + $amountTaka, 2);
            $this->pbx->setBalance($businessId, $next);

            return $next;
        }));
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
                $currentTaka = $this->pbx->balance($businessId);
                // Money audit 10: respect live holds. The engine holds
                // money for in-flight calls; debiting against the raw
                // balance spent held money a second time and the later
                // settle drove the balance negative. Only the
                // available (balance - held) part may be debited, so
                // the floor after a debit is the held amount (>= 0).
                $availableTaka = $this->engineBalance->available($businessId);
                $availableMinutes = $availableTaka > 0
                    ? (int) floor(($availableTaka + 0.0001) / $rate)
                    : 0;
                $chargedMinutes = min($availableMinutes, $requestedMinutes);
                if ($chargedMinutes > 0) {
                    // No max(0, ...) clamp: a negative balance is debt
                    // and a zero-charge debit must not forgive it.
                    $this->pbx->setBalance($businessId, round($currentTaka - ($chargedMinutes * $rate), 2));
                }

                return $chargedMinutes;
            });
        });
    }

    private function withMoneyLock(callable $fn): mixed
    {
        return Cache::lock('pbx-money', 15)->block(8, $fn);
    }
}
