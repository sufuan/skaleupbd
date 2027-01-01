<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class AiApiConfiguration extends Model
{
    use SoftDeletes;

    public const HEALTH_HEALTHY = 'healthy';

    public const HEALTH_DEGRADED = 'degraded';

    public const HEALTH_RATE_LIMITED = 'rate_limited';

    public const HEALTH_QUOTA_EXHAUSTED = 'quota_exhausted';

    public const HEALTH_AUTH_FAILED = 'auth_failed';

    public const HEALTH_DISABLED = 'disabled';

    public const HEALTH_UNKNOWN = 'unknown';

    public const PROTOCOL_INTERACTIONS = 'interactions_v1beta';

    public const PROTOCOL_GENERATE_CONTENT = 'generate_content_v1beta';

    protected $table = 'ai_api_configurations';

    protected $guarded = [];

    protected $hidden = [
        'encrypted_api_key',
    ];

    protected $casts = [
        'priority' => 'integer',
        'enabled' => 'boolean',
        'supports_vision' => 'boolean',
        'daily_platform_cap' => 'integer',
        'monthly_platform_cap' => 'integer',
        'total_requests' => 'integer',
        'successful_requests' => 'integer',
        'failed_requests' => 'integer',
        'rate_limit_failures' => 'integer',
        'quota_exhausted_events' => 'integer',
        'avg_latency_ms' => 'integer',
        'last_test_http_status' => 'integer',
        'last_test_latency_ms' => 'integer',
        'cooldown_until' => 'datetime',
        'last_tested_at' => 'datetime',
        'last_used_at' => 'datetime',
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
        'last_quota_error_at' => 'datetime',
    ];

    public function decryptedApiKey(): ?string
    {
        if (empty($this->encrypted_api_key)) {
            return null;
        }
        try {
            $key = trim(Crypt::decryptString((string) $this->encrypted_api_key));

            return $key !== '' ? $key : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function setPlainApiKey(string $plainKey): void
    {
        $clean = trim($plainKey);
        $this->encrypted_api_key = Crypt::encryptString($clean);
        $this->key_last4 = strlen($clean) >= 4 ? substr($clean, -4) : '****';
    }

    public function maskedKey(): string
    {
        $last4 = trim((string) ($this->key_last4 ?? ''));

        return $last4 !== '' ? '••••••••'.$last4 : '••••••••';
    }

    public function effectiveHealthStatus(): string
    {
        if (! $this->enabled) {
            return self::HEALTH_DISABLED;
        }

        // Cooldown expired on temporary rate_limited / degraded / quota_exhausted -> eligible again as healthy/unknown
        if (
            in_array($this->health_status, [self::HEALTH_RATE_LIMITED, self::HEALTH_DEGRADED, self::HEALTH_QUOTA_EXHAUSTED], true)
            && $this->cooldown_until !== null
            && $this->cooldown_until->isPast()
        ) {
            return self::HEALTH_HEALTHY;
        }

        return (string) ($this->health_status ?: self::HEALTH_UNKNOWN);
    }

    public function isInActiveCooldown(): bool
    {
        return $this->cooldown_until !== null && $this->cooldown_until->isFuture();
    }
}
