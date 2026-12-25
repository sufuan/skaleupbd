<?php

namespace App\Services\Sms;

use App\Models\AiAuditLog;
use App\Models\Setting;
use App\Models\SmsWalletLedger;
use App\Models\User;
use App\Services\PlatformDynamicSettings;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Immutable integer-paisa SMS Wallet Ledger for "Scalenow SMS" (platform mode).
 *
 * Owner rules (Marketing M12 Section 2, 4, 8, 13.8):
 * - All money stored strictly as integer paisa (1 BDT = 100 paisa; zero floats).
 * - Ledger rows are append-only (never updated or deleted).
 * - Available balance = credit - capture - active_reserve (= credit - reserve + release).
 * - Own-provider mode NEVER touches this wallet.
 * - Platform SMS rate per part comes ONLY from Admin Panel (platform_settings.sms_otp.rate_paisa).
 *   There is NO ৳1.50 hardcoded placeholder; if unset (0), Scalenow SMS sending/buying is disabled.
 * - Self top-up is disabled; only Platform Admin credits balance (audit logged).
 */
class SmsWalletService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly PlatformDynamicSettings $platformSettings,
    ) {}

    /** Admin-configured Scalenow SMS rate per part in integer paisa (0 = not set / disabled). */
    public function platformRatePaisa(): int
    {
        try {
            $sec = $this->platformSettings->section('sms_otp');
            $paisa = (int) ($sec['rate_paisa'] ?? 0);
            if ($paisa > 0) {
                return $paisa;
            }
            if (isset($sec['rate_bdt']) && is_numeric($sec['rate_bdt']) && (float) $sec['rate_bdt'] > 0) {
                return (int) round((float) $sec['rate_bdt'] * 100);
            }
        } catch (\Throwable) {
            return 0;
        }

        return 0;
    }

    public function isPlatformRateConfigured(): bool
    {
        return $this->platformRatePaisa() > 0;
    }

    /** Ensure any pre-existing legacy marketing.{biz}.sms_balance is seeded once into the immutable ledger. */
    public function ensureLegacySeeded(int $biz): void
    {
        if (! Schema::hasTable('sms_wallet_ledger')) {
            return;
        }
        $seedKey = "legacy:opening:{$biz}";
        if (SmsWalletLedger::where('idempotency_key', $seedKey)->exists()) {
            return;
        }
        if (SmsWalletLedger::where('business_id', $biz)->exists()) {
            return;
        }

        $legacyBdt = (float) $this->settings->get("marketing.{$biz}.sms_balance", 0);
        $legacyPaisa = (int) round(max(0.0, $legacyBdt) * 100);
        if ($legacyPaisa <= 0) {
            return;
        }

        DB::transaction(function () use ($biz, $legacyPaisa, $seedKey) {
            if (SmsWalletLedger::where('idempotency_key', $seedKey)->exists()) {
                return;
            }
            SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'credit',
                'amount_paisa' => $legacyPaisa,
                'balance_after_paisa' => $legacyPaisa,
                'reference_type' => 'migration',
                'reference_id' => (string) $biz,
                'idempotency_key' => $seedKey,
                'note' => 'Opening balance migrated from legacy SMS settings',
                'actor_user_id' => null,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * Exact wallet breakdown in integer paisa:
     * available = credit - reserve + release (= credit - capture - active_reserve).
     *
     * @return array{credit_paisa: int, reserve_paisa: int, capture_paisa: int, release_paisa: int, active_reserve_paisa: int, available_paisa: int}
     */
    public function summary(int $biz): array
    {
        $this->ensureLegacySeeded($biz);

        if (! Schema::hasTable('sms_wallet_ledger')) {
            $bdt = (float) $this->settings->get("marketing.{$biz}.sms_balance", 0);
            $p = (int) round(max(0.0, $bdt) * 100);

            return [
                'credit_paisa' => $p,
                'reserve_paisa' => 0,
                'capture_paisa' => 0,
                'release_paisa' => 0,
                'active_reserve_paisa' => 0,
                'available_paisa' => $p,
            ];
        }

        $rows = SmsWalletLedger::where('business_id', $biz)
            ->selectRaw('type, COALESCE(SUM(amount_paisa), 0) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $credit = (int) ($rows['credit'] ?? 0);
        $reserve = (int) ($rows['reserve'] ?? 0);
        $capture = (int) ($rows['capture'] ?? 0);
        $release = (int) ($rows['release'] ?? 0);
        $refund = (int) ($rows['refund'] ?? 0);
        $activeReserve = max(0, $reserve - $capture - $release);
        $netCapture = max(0, $capture - $refund);
        $available = $credit - $netCapture - $activeReserve;

        return [
            'credit_paisa' => $credit,
            'reserve_paisa' => $reserve,
            'capture_paisa' => $capture,
            'release_paisa' => $release,
            'refund_paisa' => $refund,
            'active_reserve_paisa' => $activeReserve,
            'available_paisa' => max(0, $available),
        ];
    }

    public function availablePaisa(int $biz): int
    {
        return $this->summary($biz)['available_paisa'];
    }

    /** Admin-only SMS credit with atomic ledger write & audit log. */
    public function credit(
        int $biz,
        int $amountPaisa,
        string $note,
        ?User $actor,
        ?string $idempotencyKey = null,
        string $refType = 'admin_credit',
        ?string $refId = null,
    ): SmsWalletLedger {
        if ($amountPaisa <= 0) {
            throw new RuntimeException('Credit amount must be greater than zero.');
        }

        $this->ensureLegacySeeded($biz);

        return DB::transaction(function () use ($biz, $amountPaisa, $note, $actor, $idempotencyKey, $refType, $refId) {
            $this->lockShopWallet($biz);

            if ($idempotencyKey !== null) {
                $existing = SmsWalletLedger::where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
            }

            $before = $this->availablePaisaLocked($biz);
            $after = $before + $amountPaisa;

            $row = SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'credit',
                'amount_paisa' => $amountPaisa,
                'balance_after_paisa' => $after,
                'reference_type' => $refType,
                'reference_id' => $refId,
                'idempotency_key' => $idempotencyKey,
                'note' => mb_substr(trim($note), 0, 255) ?: 'Admin SMS balance credit',
                'actor_user_id' => $actor?->id,
                'created_at' => now(),
            ]);

            $this->syncLegacyBalanceMirror($biz, $after);
            $this->audit($biz, $actor, 'sms_wallet_credit', (string) $before, (string) $after, [
                'amount_paisa' => $amountPaisa,
                'note' => $note,
                'ledger_id' => $row->id,
            ]);

            return $row;
        });
    }

    /** Atomically reserve paisa before sending (refuses if insufficient; never goes negative). */
    public function reserve(
        int $biz,
        int $amountPaisa,
        string $refType,
        string|int $refId,
        string $idempotencyKey,
        ?User $actor = null,
        string $note = 'Reserved for SMS send',
    ): SmsWalletLedger {
        if ($amountPaisa <= 0) {
            throw new RuntimeException('Reserve amount must be positive.');
        }

        $this->ensureLegacySeeded($biz);

        return DB::transaction(function () use ($biz, $amountPaisa, $refType, $refId, $idempotencyKey, $actor, $note) {
            $this->lockShopWallet($biz);

            $existing = SmsWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $before = $this->availablePaisaLocked($biz);
            if ($before < $amountPaisa) {
                throw new RuntimeException('Not enough SMS balance.');
            }

            $after = $before - $amountPaisa;

            $row = SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'reserve',
                'amount_paisa' => $amountPaisa,
                'balance_after_paisa' => $after,
                'reference_type' => $refType,
                'reference_id' => (string) $refId,
                'idempotency_key' => $idempotencyKey,
                'note' => mb_substr($note, 0, 255),
                'actor_user_id' => $actor?->id,
                'created_at' => now(),
            ]);

            $this->syncLegacyBalanceMirror($biz, $after);

            return $row;
        });
    }

    /** Finalize (capture) previously reserved paisa after confirmed send. */
    public function capture(
        int $biz,
        int $amountPaisa,
        string $refType,
        string|int $refId,
        string $idempotencyKey,
        string $note = 'Captured for sent SMS',
    ): ?SmsWalletLedger {
        if ($amountPaisa <= 0) {
            return null;
        }

        return DB::transaction(function () use ($biz, $amountPaisa, $refType, $refId, $idempotencyKey, $note) {
            $this->lockShopWallet($biz);

            $existing = SmsWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $available = $this->availablePaisaLocked($biz);

            return SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'capture',
                'amount_paisa' => $amountPaisa,
                'balance_after_paisa' => $available,
                'reference_type' => $refType,
                'reference_id' => (string) $refId,
                'idempotency_key' => $idempotencyKey,
                'note' => mb_substr($note, 0, 255),
                'actor_user_id' => null,
                'created_at' => now(),
            ]);
        });
    }

    /** Release (refund) reserved paisa on confirmed failure or campaign cancel/stop. */
    public function release(
        int $biz,
        int $amountPaisa,
        string $refType,
        string|int $refId,
        string $idempotencyKey,
        string $note = 'Released unused SMS reserve',
    ): ?SmsWalletLedger {
        if ($amountPaisa <= 0) {
            return null;
        }

        return DB::transaction(function () use ($biz, $amountPaisa, $refType, $refId, $idempotencyKey, $note) {
            $this->lockShopWallet($biz);

            $existing = SmsWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $before = $this->availablePaisaLocked($biz);
            $after = $before + $amountPaisa;

            $row = SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'release',
                'amount_paisa' => $amountPaisa,
                'balance_after_paisa' => $after,
                'reference_type' => $refType,
                'reference_id' => (string) $refId,
                'idempotency_key' => $idempotencyKey,
                'note' => mb_substr($note, 0, 255),
                'actor_user_id' => null,
                'created_at' => now(),
            ]);

            $this->syncLegacyBalanceMirror($biz, $after);

            return $row;
        });
    }

    /** Refund already-captured paisa on confirmed post-send DLR failure (never double-refunds). */
    public function refund(
        int $biz,
        int $amountPaisa,
        string $refType,
        string|int $refId,
        string $idempotencyKey,
        string $note = 'Refunded confirmed DLR failure',
    ): ?SmsWalletLedger {
        if ($amountPaisa <= 0) {
            return null;
        }

        return DB::transaction(function () use ($biz, $amountPaisa, $refType, $refId, $idempotencyKey, $note) {
            $this->lockShopWallet($biz);

            $existing = SmsWalletLedger::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $before = $this->availablePaisaLocked($biz);
            $after = $before + $amountPaisa;

            $row = SmsWalletLedger::create([
                'business_id' => $biz,
                'type' => 'refund',
                'amount_paisa' => $amountPaisa,
                'balance_after_paisa' => $after,
                'reference_type' => $refType,
                'reference_id' => (string) $refId,
                'idempotency_key' => $idempotencyKey,
                'note' => mb_substr($note, 0, 255),
                'actor_user_id' => null,
                'created_at' => now(),
            ]);

            $this->syncLegacyBalanceMirror($biz, $after);

            return $row;
        });
    }

    /** Serialize concurrent wallet mutations for one business via a locked settings sentinel row. */
    private function lockShopWallet(int $biz): void
    {
        $key = "marketing.{$biz}.sms_balance";
        DB::table('settings')->insertOrIgnore([
            'key' => $key,
            'value' => '0',
            'type' => 'number',
            'group' => 'marketing',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Setting::where('key', $key)->lockForUpdate()->first();
    }

    private function availablePaisaLocked(int $biz): int
    {
        $rows = SmsWalletLedger::where('business_id', $biz)
            ->selectRaw('type, COALESCE(SUM(amount_paisa), 0) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $credit = (int) ($rows['credit'] ?? 0);
        $reserve = (int) ($rows['reserve'] ?? 0);
        $capture = (int) ($rows['capture'] ?? 0);
        $release = (int) ($rows['release'] ?? 0);
        $refund = (int) ($rows['refund'] ?? 0);
        $activeReserve = max(0, $reserve - $capture - $release);
        $netCapture = max(0, $capture - $refund);

        return max(0, $credit - $netCapture - $activeReserve);
    }

    private function syncLegacyBalanceMirror(int $biz, int $availablePaisa): void
    {
        $this->settings->set("marketing.{$biz}.sms_balance", round($availablePaisa / 100, 2));
    }

    private function audit(int $biz, ?User $actor, string $action, string $from, string $to, array $meta = []): void
    {
        try {
            if (Schema::hasTable('ai_audit_logs')) {
                AiAuditLog::create([
                    'business_id' => $biz,
                    'actor_user_id' => $actor?->id,
                    'actor_name' => $actor?->name ?? 'System',
                    'action' => $action,
                    'target_type' => 'sms_wallet',
                    'target_id' => (string) $biz,
                    'from_value' => $from,
                    'to_value' => $to,
                    'meta_json' => $meta,
                    'created_at' => now(),
                ]);
            }
        } catch (\Throwable) {
            // Audit log must never break ledger atomicity
        }
    }
}
