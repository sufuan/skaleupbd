<?php

namespace App\Services\Pbx;

use App\Services\SettingsService;
use Illuminate\Support\Facades\Crypt;

/**
 * The ONLY place the engine touches SettingsService, so any difference between this
 * code and the real service is fixed in one file.
 *
 * ASSUMPTION (verify): SettingsService::bizGet($biz, $bizKey, $platformKey, $default)
 * falls back to the platform key when the shop key is unset (the controller relies on
 * exactly that). Platform-only values are therefore read with a shop key that never
 * exists, so only the platform key can answer.
 */
class PbxSettings
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    // ---------------------------------------------------------------- platform

    public function platform(string $key, mixed $default = null): mixed
    {
        // Integration fix (assistant, 2026-12-01): SettingsService::bizGet() returns the
        // default untouched for business 0, so a bizGet(0, ...) read can never see a
        // stored platform value. Platform keys are global keys: read them directly.
        return $this->settings->get($key, $default);
    }

    public function setPlatform(string $key, mixed $value, $actor = null): void
    {
        $this->settings->setLogged($key, $value, $actor);
    }

    public function bridgeUrl(): string
    {
        return rtrim((string) $this->platform('pbx.bridge_url', ''), '/');
    }

    public function bridgeSecret(): string
    {
        $raw = (string) $this->platform('pbx.bridge_secret', '');
        if ($raw === '') {
            return '';
        }
        if (str_starts_with($raw, 'enc:')) {
            try {
                return Crypt::decryptString(substr($raw, 4));
            } catch (\Throwable) {
                return '';
            }
        }

        return $raw;
    }

    public function setBridgeSecret(string $plain, $actor = null): void
    {
        $this->setPlatform('pbx.bridge_secret', 'enc:'.Crypt::encryptString($plain), $actor);
    }

    public function bridgeConfigured(): bool
    {
        return $this->bridgeUrl() !== '' && $this->bridgeSecret() !== '';
    }

    public function wssUrl(): string
    {
        return (string) $this->platform('pbx.wss_url', 'wss://pbx.scalenowbd.com/ws');
    }

    public function sipDomain(): string
    {
        return (string) $this->platform('pbx.sip_domain', 'pbx.scalenowbd.com');
    }

    public function trunkNumber(): string
    {
        return (string) $this->platform('pbx.trunk_number', '09639224864');
    }

    public function stun(): string
    {
        return (string) $this->platform('pbx.stun', 'stun:stun.l.google.com:19302');
    }

    public function matchWindowHours(): int
    {
        return max(1, (int) $this->platform('pbx.match_window_hours', 72));
    }

    public function maxChannels(): int
    {
        return max(1, (int) $this->platform('pbx.max_channels', 2));
    }

    public function reserveChannels(): int
    {
        return max(0, (int) $this->platform('pbx.reserve_channels', 1));
    }

    public function maxCallSec(): int
    {
        return max(30, (int) $this->platform('pbx.cap.max_call_sec', 1800));
    }

    public function shopDayCap(): float
    {
        return (float) $this->platform('pbx.cap.shop_day_taka', 500);
    }

    public function platformDayCap(): float
    {
        return (float) $this->platform('pbx.cap.platform_day_taka', 5000);
    }

    public function minCallSec(): int
    {
        return max(10, (int) $this->platform('pbx.min_call_sec', 60));
    }

    public function autoMaxSec(): int
    {
        return max(30, (int) $this->platform('pbx.auto_max_sec', 120));
    }

    public function autoStartHour(): int
    {
        return (int) $this->platform('pbx.auto_call_start_hour', 9);
    }

    public function autoEndHour(): int
    {
        return (int) $this->platform('pbx.auto_call_end_hour', 21);
    }

    public function diskWarnPct(): int
    {
        return (int) $this->platform('pbx.disk_warn_pct', 70);
    }

    /** Taka per minute, outgoing answered calls only. */
    public function rate(): float
    {
        return (float) $this->platform('autocall.rate', 1.0);
    }

    // -------------------------------------------------------------------- shop

    public function shop(int $biz, string $key, mixed $default = null): mixed
    {
        return $this->settings->bizGet($biz, "autocall.{$biz}.{$key}", "autocall.{$key}", $default);
    }

    public function setShop(int $biz, string $key, mixed $value, $actor = null): void
    {
        $this->settings->setLogged("autocall.{$biz}.{$key}", $value, $actor);
    }

    public function pbxShop(int $biz, string $key, mixed $default = null): mixed
    {
        return $this->settings->bizGet($biz, "pbx.{$biz}.{$key}", "pbx.{$key}", $default);
    }

    public function number(int $biz): string
    {
        return trim((string) $this->pbxShop($biz, 'number', ''));
    }

    /** Shop's OWN bought number (not the shared trunk), '' if none. */
    public function dedicatedNumber(int $biz): string
    {
        $n = trim((string) $this->settings->get("pbx.{$biz}.number", ''));
        return $n !== '' && $n !== $this->trunkNumber() ? $n : '';
    }
    /** Normalize 096XXXXXXXX / 88096XXXXXXXX / +88096XXXXXXXX to 096XXXXXXXX. */
    public static function normalizeDid(?string $did): string
    {
        $d = preg_replace('/\D/', '', (string) $did);
        if (str_starts_with($d, '88096') && strlen($d) === 13) {
            return substr($d, 2);
        }

        return $d;
    }

    /** Shop owning a dialled DID, only when exactly one shop has it. */
    public function shopForDid(?string $did): ?int
    {
        $d = self::normalizeDid($did);
        if ($d === '' || $d === self::normalizeDid($this->trunkNumber())) {
            return null;
        }
        $hits = [];
        foreach (\App\Models\PbxSeat::where('business_id', '>', 0)->pluck('business_id')->unique() as $biz) {
            if (self::normalizeDid($this->dedicatedNumber((int) $biz)) === $d) {
                $hits[] = (int) $biz;
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }
    public function seatUserId(int $biz): ?int
    {
        $v = $this->pbxShop($biz, 'staff_id', null);

        return $v !== null && $v !== '' ? (int) $v : null;
    }

    public function balance(int $biz): float
    {
        // Money audit 12: NO legacy global fallback for money. shop()
        // falls back to the shared 'autocall.balance' key, so every
        // shop that had never bought minutes inherited whatever
        // balance that one global row held — one shop's money readable
        // (and spendable) by all. A shop's balance is its own
        // namespaced key or zero.
        if ($biz <= 0) {
            return 0.0;
        }

        return (float) $this->settings->get("autocall.{$biz}.balance", 0);
    }

    public function setBalance(int $biz, float $amount, $actor = null): void
    {
        $this->setShop($biz, 'balance', round($amount, 2), $actor);
    }

    public function autoEnabled(int $biz): bool
    {
        return (bool) $this->shop($biz, 'enabled', false);
    }

    /** @return string[] */
    public function autoSources(int $biz): array
    {
        $v = $this->shop($biz, 'sources', ['WEB', 'Facebook', 'Instagram']);

        return is_array($v) ? array_values($v) : ['WEB', 'Facebook', 'Instagram'];
    }

    public function autoMaxAttempts(int $biz): int
    {
        return max(1, min(5, (int) $this->shop($biz, 'max_attempts', 2)));
    }

    public function autoRetryGapMin(int $biz): int
    {
        return max(5, (int) $this->shop($biz, 'retry_gap_min', 15));
    }
}
