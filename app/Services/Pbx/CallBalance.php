<?php

namespace App\Services\Pbx;

use App\Models\CallBalanceHold;
use App\Models\CallLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Money. The ONE balance stays the setting autocall.{biz}.balance.
 *
 * Every figure is computed in whole paisa (integers), so there is no float drift:
 *   charge = ceil(duration_sec * rate_paisa_per_minute / 60)
 * A hold is placed BEFORE a call is originated and pays for the longest call that
 * balance allows; the bridge hard-stops the call at that length, so the settled charge
 * can never exceed the hold. Only answered outgoing calls are charged.
 */
class CallBalance
{
    public function __construct(private readonly PbxSettings $s, private readonly PbxTasks $tasks)
    {
    }

    private function paisa(float $taka): int
    {
        return (int) round($taka * 100);
    }

    public function ratePaisa(): int
    {
        return max(0, $this->paisa($this->s->rate()));
    }

    public function costPaisa(int $seconds): int
    {
        $r = $this->ratePaisa();

        return $r <= 0 ? 0 : intdiv($seconds * $r + 59, 60);
    }

    public function cost(int $seconds): float
    {
        return $this->costPaisa($seconds) / 100;
    }

    public function balance(int $biz): float
    {
        return $this->s->balance($biz);
    }

    public function held(int $biz): float
    {
        return $this->heldPaisa($biz) / 100;
    }

    public function available(int $biz): float
    {
        return $this->availablePaisa($biz) / 100;
    }

    private function heldPaisa(int $biz): int
    {
        return $this->paisa((float) CallBalanceHold::where('business_id', $biz)->where('state', 'held')->sum('amount'));
    }

    private function availablePaisa(int $biz): int
    {
        return $this->paisa($this->s->balance($biz)) - $this->heldPaisa($biz);
    }

    /** Longest call, in seconds, the shop can afford right now (capped by the platform max). */
    public function allowedSeconds(int $biz): int
    {
        $r = $this->ratePaisa();
        $cap = $this->s->maxCallSec();
        if ($r <= 0) {
            return $cap;
        }

        return max(0, min($cap, intdiv(max(0, $this->availablePaisa($biz)) * 60, $r)));
    }

    /** Taka spent today (settled charges + live holds); biz = null means the whole platform. */
    public function spentTodayPaisa(?int $biz): int
    {
        $q = CallBalanceHold::where('held_at', '>=', now()->startOfDay());
        if ($biz !== null) {
            $q->where('business_id', $biz);
        }
        $settled = (float) (clone $q)->where('state', 'settled')->sum('charge');
        $held = (float) (clone $q)->where('state', 'held')->sum('amount');

        return $this->paisa($settled + $held);
    }

    /**
     * Place the hold for a call. Refuses (PbxRefused) before anything is dialled when the
     * balance or a daily cap cannot cover it. Atomic across the whole platform.
     */
    public function hold(int $biz, CallLog $log, int $seconds): CallBalanceHold
    {
        return $this->locked(function () use ($biz, $log, $seconds) {
            $amountP = $this->costPaisa($seconds);

            if ($this->availablePaisa($biz) < $amountP) {
                throw new PbxRefused('balance', 'Your call balance is too low for this call. Please top up and try again.');
            }
            if ($this->spentTodayPaisa($biz) + $amountP > $this->paisa($this->s->shopDayCap())) {
                $this->tasks->raise("cap-shop-{$biz}", "Daily calling limit reached for shop #{$biz}", 'The shop hit its daily calling spend cap. Calls are refused until tomorrow.', $biz);
                throw new PbxRefused('cap_shop', 'Your daily calling limit has been reached. It resets tomorrow.');
            }
            if ($this->spentTodayPaisa(null) + $amountP > $this->paisa($this->s->platformDayCap())) {
                $this->tasks->raise('cap-platform', 'Platform daily calling limit reached', 'Total calling spend across all shops hit the platform daily cap. All new calls are refused until tomorrow.', null);
                throw new PbxRefused('cap_platform', 'Calling is paused for today. Please try again tomorrow.');
            }

            $hold = CallBalanceHold::create([
                'business_id' => $biz,
                'call_log_id' => $log->id,
                'amount' => $amountP / 100,
                'seconds' => $seconds,
                'state' => 'held',
                'held_at' => now(),
            ]);
            $log->forceFill(['hold_id' => $hold->id])->save();

            return $hold;
        });
    }

    /**
     * Settle a hold exactly once. Returns the charge in taka, or null when the hold was
     * already settled/released (a re-delivered end event changes nothing).
     */
    public function settle(CallLog $log, int $durationSec, bool $answered): ?float
    {
        return $this->locked(function () use ($log, $durationSec, $answered) {
            return DB::transaction(function () use ($log, $durationSec, $answered) {
                $hold = CallBalanceHold::where('call_log_id', $log->id)->lockForUpdate()->first();
                if (! $hold || $hold->state !== 'held') {
                    return null;
                }

                $holdP = $this->paisa((float) $hold->amount);
                $chargeP = ($answered && $durationSec > 0) ? min($this->costPaisa($durationSec), $holdP) : 0;

                if ($chargeP > 0) {
                    $newP = $this->paisa($this->s->balance((int) $hold->business_id)) - $chargeP;
                    $this->s->setBalance((int) $hold->business_id, $newP / 100);
                }

                $hold->forceFill([
                    'state' => $chargeP > 0 ? 'settled' : 'released',
                    'charge' => $chargeP / 100,
                    'settled_at' => now(),
                ])->save();
                $log->forceFill(['charge' => $chargeP / 100])->save();

                return $chargeP / 100;
            });
        });
    }

    /** Release a hold without charging (call never connected). Idempotent. */
    public function release(CallLog $log): void
    {
        $this->settle($log, 0, false);
    }

    private function locked(callable $fn): mixed
    {
        try {
            return Cache::lock('pbx-money', 15)->block(8, $fn);
        } catch (LockTimeoutException) {
            throw new PbxRefused('busy', 'The calling system is busy. Please try again in a moment.', 503);
        }
    }
}
