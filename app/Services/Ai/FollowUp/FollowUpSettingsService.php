<?php

namespace App\Services\Ai\FollowUp;

use App\Models\AiFollowUp;
use App\Models\SellerSetting;
use App\Models\User;
use App\Services\Ai\AiAuditService;
use App\Services\Ai\SchemaGuard;

/**
 * Phase 7 — Per-seller Automatic Follow-up configuration service.
 *
 * SAFETY DEFAULT: `enabled` is ALWAYS `false` unless explicitly opted in by the
 * seller or admin. Deploying/migrating never turns on automated follow-ups for
 * any existing real seller.
 */
class FollowUpSettingsService
{
    public const DEFAULT_TIMEZONE = 'Asia/Dhaka';

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'intervals_minutes' => [30, 1440, 4320], // 30m, 24h, 72h (configurable per seller)
            'max_per_conversation' => 2,
            'max_per_customer_7d' => 4,
            'daily_seller_limit' => 50,
            'min_interval_minutes' => 30,
            'max_attempts' => 3,
            'timezone' => self::DEFAULT_TIMEZONE,
            'quiet_hours' => [
                'enabled' => true,
                'start' => '22:00',
                'end' => '09:00',
            ],
            'allowed_triggers' => AiFollowUp::ALL_TRIGGERS,
            'allowed_channels' => ['facebook', 'whatsapp', 'tiktok', 'instagram'],
            'tone' => 'friendly',
            'language' => 'bn',
            'post_purchase_days' => 14,
            'pause_on_handoff' => true,
        ];
    }

    public function __construct(private readonly AiAuditService $audit) {}

    /** @return array<string, mixed> */
    public function forBusiness(int $businessId): array
    {
        $defaults = self::defaults();
        if ($businessId <= 0 || ! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'follow_up_settings_json')) {
            return $defaults;
        }

        $setting = SellerSetting::forBusiness($businessId)->first(['business_id', 'follow_up_settings_json', 'tone']);
        $raw = is_array($setting?->follow_up_settings_json) ? $setting->follow_up_settings_json : [];

        return $this->normalize(array_replace_recursive($defaults, $raw), $setting?->tone);
    }

    public function isEnabled(int $businessId): bool
    {
        return (bool) ($this->forBusiness($businessId)['enabled'] ?? false);
    }

    /**
     * Validate, normalize, persist, and audit-log seller follow-up configuration.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function updateForBusiness(int $businessId, array $input, ?User $actor = null): array
    {
        if ($businessId <= 0) {
            throw new \InvalidArgumentException('business_id must be positive');
        }

        $before = $this->forBusiness($businessId);
        $merged = array_replace_recursive($before, $input);
        // Replace list arrays verbatim if explicitly passed so sellers can shrink lists cleanly
        foreach (['intervals_minutes', 'allowed_triggers', 'allowed_channels'] as $listKey) {
            if (array_key_exists($listKey, $input) && is_array($input[$listKey])) {
                $merged[$listKey] = $input[$listKey];
            }
        }
        $normalized = $this->normalize($merged);

        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'follow_up_settings_json')) {
            SellerSetting::updateOrCreate(
                ['business_id' => $businessId],
                ['follow_up_settings_json' => $normalized]
            );
        }

        $this->audit->record(
            action: 'followup_settings_updated',
            actor: $actor,
            businessId: $businessId,
            targetType: 'seller_setting',
            targetId: $businessId,
            from: ['enabled' => $before['enabled'], 'intervals_minutes' => $before['intervals_minutes']],
            to: ['enabled' => $normalized['enabled'], 'intervals_minutes' => $normalized['intervals_minutes']],
            meta: ['quiet_hours' => $normalized['quiet_hours'], 'daily_seller_limit' => $normalized['daily_seller_limit']],
        );

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    private function normalize(array $cfg, ?string $fallbackTone = null): array
    {
        $intervals = array_values(array_filter(
            array_map(fn ($v) => is_numeric($v) ? max(1, min(43200, (int) $v)) : 0, (array) ($cfg['intervals_minutes'] ?? [30, 1440, 4320])),
            fn (int $m) => $m > 0
        ));
        if ($intervals === []) {
            $intervals = [30, 1440, 4320];
        }

        $tz = trim((string) ($cfg['timezone'] ?? self::DEFAULT_TIMEZONE));
        if ($tz === '' || ! in_array($tz, timezone_identifiers_list(), true)) {
            $tz = self::DEFAULT_TIMEZONE;
        }

        $qh = is_array($cfg['quiet_hours'] ?? null) ? $cfg['quiet_hours'] : [];
        $qStart = preg_match('/^\d{2}:\d{2}$/', (string) ($qh['start'] ?? '')) ? (string) $qh['start'] : '22:00';
        $qEnd = preg_match('/^\d{2}:\d{2}$/', (string) ($qh['end'] ?? '')) ? (string) $qh['end'] : '09:00';

        $allowedTriggers = array_values(array_intersect(
            AiFollowUp::ALL_TRIGGERS,
            array_map('strval', (array) ($cfg['allowed_triggers'] ?? AiFollowUp::ALL_TRIGGERS))
        ));

        $validChannels = ['facebook', 'whatsapp', 'tiktok', 'instagram'];
        $allowedChannels = array_values(array_intersect(
            $validChannels,
            array_map(fn ($c) => strtolower(trim((string) $c)), (array) ($cfg['allowed_channels'] ?? $validChannels))
        ));

        $tone = trim((string) ($cfg['tone'] ?? $fallbackTone ?? 'friendly')) ?: 'friendly';
        $lang = in_array((string) ($cfg['language'] ?? 'bn'), ['bn', 'banglish', 'en'], true) ? (string) $cfg['language'] : 'bn';

        return [
            'enabled' => (bool) ($cfg['enabled'] ?? false),
            'intervals_minutes' => array_slice($intervals, 0, 5),
            'max_per_conversation' => max(1, min(10, (int) ($cfg['max_per_conversation'] ?? 2))),
            'max_per_customer_7d' => max(1, min(30, (int) ($cfg['max_per_customer_7d'] ?? 4))),
            'daily_seller_limit' => max(1, min(5000, (int) ($cfg['daily_seller_limit'] ?? 50))),
            'min_interval_minutes' => max(5, min(10080, (int) ($cfg['min_interval_minutes'] ?? 30))),
            'max_attempts' => max(1, min(5, (int) ($cfg['max_attempts'] ?? 3))),
            'timezone' => $tz,
            'quiet_hours' => [
                'enabled' => (bool) ($qh['enabled'] ?? true),
                'start' => $qStart,
                'end' => $qEnd,
            ],
            'allowed_triggers' => $allowedTriggers,
            'allowed_channels' => $allowedChannels,
            'tone' => $tone,
            'language' => $lang,
            'post_purchase_days' => max(1, min(180, (int) ($cfg['post_purchase_days'] ?? 14))),
            'pause_on_handoff' => (bool) ($cfg['pause_on_handoff'] ?? true),
        ];
    }
}
